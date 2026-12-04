<?php
/**
 * Plugin Name: Vaporis · Difusores y Aroma Incluido
 * Description: Dropdown de aroma incluido en los difusores que lo traen (línea a precio 0 con control de stock, filtrado por tipo de aroma y capacidad) y círculos de color (swatches) para las variaciones.
 * Version:     1.12.0
 * Author:      Lucuma Agency
 * Text Domain: vaporis
 * Requires Plugins: woocommerce
 */

if ( ! defined('ABSPATH') ) exit;

/** Slugs de categoría — ajusta si en tu tienda difieren */
if ( ! defined('VAPORIS_CAT_BOX') )    define('VAPORIS_CAT_BOX', 'boxes');
if ( ! defined('VAPORIS_CAT_AROMAS') ) define('VAPORIS_CAT_AROMAS', 'aromas');

/** Nombre del meta ACF del box que define el tamaño del aroma incluido */
if ( ! defined('VAPORIS_META_INCLUIDO_SIZE') ) define('VAPORIS_META_INCLUIDO_SIZE', 'cantidad_de_aroma_de_regalo');

/** Meta con CUÁNTOS aromas incluye el producto (vacío = 1). Ej.: Dual Prestige = 2. */
if ( ! defined('VAPORIS_META_INCLUIDO_QTY') ) define('VAPORIS_META_INCLUIDO_QTY', 'cantidad_aromas_incluidos');
if ( ! defined('VAPORIS_MAX_AROMAS_INCLUIDOS') ) define('VAPORIS_MAX_AROMAS_INCLUIDOS', 6);

/** Taxonomía del atributo global de color de los boxes variables */
if ( ! defined('VAPORIS_ATTR_COLOR') ) define('VAPORIS_ATTR_COLOR', 'pa_color');

/** Taxonomía del atributo "Tipo de aroma" (familias: Todos / Solo Scent) */
if ( ! defined('VAPORIS_ATTR_TIPO') ) define('VAPORIS_ATTR_TIPO', 'pa_tipo-de-aroma');

/** Meta del aroma: '1' = se vende normal, pero no se puede elegir como aroma incluido (liquidación). */
if ( ! defined('VAPORIS_META_NO_INCLUIDO') ) define('VAPORIS_META_NO_INCLUIDO', '_vaporis_no_incluido');

/** Helper: ¿este aroma está excluido de la elección de aroma incluido? */
function vaporis_aroma_no_incluible($aroma_id) {
    return '1' === (string) get_post_meta($aroma_id, VAPORIS_META_NO_INCLUIDO, true);
}

/**
 * Helper: ¿este producto trae aroma incluido?
 *
 * Desde v1.9.0 ya no se decide por la categoría «boxes» (desaparece: todo el
 * catálogo se llama «Difusor <MODELO>»), sino por el meta ACF que fija la
 * capacidad del aroma incluido. Un difusor «solo equipo» lo tiene vacío, así
 * que no muestra el desplegable. La constante VAPORIS_CAT_BOX se mantiene como
 * respaldo para tiendas donde la categoría siga existiendo.
 */
function vaporis_es_box($product_id) {
    // v1.10.0: solo por el meta. Un producto de la categoría Boxes sin capacidad
    // de aroma incluido (p. ej. Road Trip, con aromas fijos) se compra normal.
    return '' !== trim( (string) get_post_meta($product_id, VAPORIS_META_INCLUIDO_SIZE, true) );
}

/** Helper: cuántos aromas incluye el producto (1 por defecto). */
function vaporis_box_incluido_qty($box_id) {
    $n = intval( get_post_meta($box_id, VAPORIS_META_INCLUIDO_QTY, true) );
    return max( 1, min( VAPORIS_MAX_AROMAS_INCLUIDOS, $n ? $n : 1 ) );
}

/** Helper: aromas elegidos en el POST (acepta el campo viejo de 1 aroma o la lista). */
function vaporis_post_aromas() {
    if ( ! isset($_POST['aroma_incluido']) ) return [];
    $raw = wp_unslash($_POST['aroma_incluido']);
    $raw = is_array($raw) ? $raw : [ $raw ];
    return array_values( array_map( 'intval', $raw ) );
}

/** Helper: aromas guardados en una línea del carrito (compatibilidad con carritos viejos). */
function vaporis_item_aromas($item) {
    if ( ! empty($item['aromas_incluidos']) && is_array($item['aromas_incluidos']) ) {
        return array_values( array_map( 'intval', $item['aromas_incluidos'] ) );
    }
    return ! empty($item['aroma_incluido']) ? [ intval($item['aroma_incluido']) ] : [];
}

/** Helper: tipos de aroma (slugs) que admite este box. Vacío = sin restricción. */
function vaporis_box_tipos($box_id) {
    $t = wp_get_post_terms($box_id, VAPORIS_ATTR_TIPO, ['fields' => 'slugs']);
    return is_wp_error($t) ? [] : $t;
}

/**
 * Helper: ¿el aroma encaja con el/los tipo(s) que admite el box?
 * - Si el box no tiene tipo asignado → sin restricción (muestra todos).
 * - Si lo tiene → el aroma debe compartir al menos un término de tipo.
 */
function vaporis_aroma_encaja_tipo($aroma_id, $box_tipos) {
    if ( empty($box_tipos) ) return true; // box sin tipo: sin filtro extra
    $a = wp_get_post_terms($aroma_id, VAPORIS_ATTR_TIPO, ['fields' => 'slugs']);
    if ( is_wp_error($a) || empty($a) ) return false;
    return (bool) array_intersect($box_tipos, $a);
}

/** Helper: ¿el box es variable y usa "tipo de aroma" como eje de variación? */
function vaporis_box_tipo_es_variacion($box_id) {
    $box = wc_get_product($box_id);
    if ( ! $box || ! $box->is_type('variable') ) return false;
    foreach ( array_keys( (array) $box->get_variation_attributes() ) as $akey ) {
        if ( false !== strpos( strtolower($akey), VAPORIS_ATTR_TIPO ) ) return true;
    }
    return false;
}

/**
 * Helper: tipo(s) de aroma que exige el box en ESTA operación.
 * - Box variable con tipo por variación → el término elegido en el POST.
 * - Box simple → el/los término(s) fijos del box.
 */
function vaporis_required_tipos($box_id) {
    if ( vaporis_box_tipo_es_variacion($box_id) ) {
        $key = 'attribute_' . VAPORIS_ATTR_TIPO;
        $sel = isset($_POST[$key]) ? sanitize_title( wp_unslash($_POST[$key]) ) : '';
        return ( '' !== $sel ) ? [ $sel ] : [];
    }
    return vaporis_box_tipos($box_id);
}

/** Helper: ¿este ID es un aroma válido (categoría correcta)? */
function vaporis_es_aroma($aroma_id) {
    return $aroma_id && has_term(VAPORIS_CAT_AROMAS, 'product_cat', $aroma_id);
}

/** Helper: normaliza un tamaño para comparar ("150 ML" = "150-ml" = "150ml") */
function vaporis_norm_size($s) {
    return preg_replace('/[^a-z0-9]/', '', strtolower((string) $s));
}

/** Helper: capacidad del aroma incluido de este box (valor del ACF, p. ej. "150 ML") */
function vaporis_box_incluido_size($box_id) {
    $size = get_post_meta($box_id, VAPORIS_META_INCLUIDO_SIZE, true);
    return is_string($size) ? trim($size) : '';
}

/**
 * Helper: mapa CACHEADO aroma → variaciones, para no cargar TODAS las variaciones
 * de TODOS los aromas en cada visita a la ficha del box (era el gran costo por
 * request). Se persiste en el object cache (Redis) y se invalida al guardar/borrar
 * productos. Se reconstruye una sola vez tras cada cambio.
 * Estructura: [ aroma_id => [ ['id'=>vid, 'norms'=>[...], 'tipo'=>slug, 'eje_tipo'=>bool], ... ] ]
 */
function vaporis_variation_map() {
    $map = get_transient('vaporis_variation_map');
    if ( false !== $map ) return $map;

    $map = [];
    foreach ( vaporis_get_aromas() as $aroma_id ) {
        $aroma = wc_get_product($aroma_id);
        if ( ! $aroma || ! $aroma->is_type('variable') ) continue; // aromas son variables

        $vars = [];
        foreach ( $aroma->get_children() as $variation_id ) {
            $variation = wc_get_product($variation_id);
            if ( ! $variation ) continue;

            $norms    = [];
            $vtipo    = '';
            $eje_tipo = false;
            foreach ( $variation->get_variation_attributes() as $akey => $aval ) {
                $norms[] = vaporis_norm_size($aval);                       // para casar capacidad
                if ( false !== strpos( strtolower($akey), VAPORIS_ATTR_TIPO ) ) {
                    $eje_tipo = true;
                    $vtipo    = sanitize_title($aval);
                }
            }
            $vars[] = [ 'id' => (int) $variation_id, 'norms' => $norms, 'tipo' => $vtipo, 'eje_tipo' => $eje_tipo ];
        }
        $map[ (int) $aroma_id ] = $vars;
    }

    set_transient('vaporis_variation_map', $map, DAY_IN_SECONDS);
    return $map;
}

/**
 * Helper: dado un aroma y la capacidad (y opcionalmente el tipo) que fija el box,
 * devuelve el ID de la variación que coincide, o 0. Usa el mapa cacheado: NO carga
 * productos, solo lee del cache.
 */
function vaporis_find_aroma_variation($aroma_id, $size, $tipo = '') {
    $target = vaporis_norm_size($size);
    if ( '' === $target ) return 0;

    $map      = vaporis_variation_map();
    $aroma_id = (int) $aroma_id;
    if ( empty($map[$aroma_id]) ) return 0;

    $tipo_slug = ( '' !== $tipo ) ? sanitize_title($tipo) : '';

    foreach ( $map[$aroma_id] as $v ) {
        $cap_ok = in_array($target, $v['norms'], true);
        // Si el tipo no es eje de variación de este aroma, no lo exigimos.
        $tipo_ok = ( '' === $tipo_slug ) || ! $v['eje_tipo'] || ( $v['tipo'] === $tipo_slug );
        if ( $cap_ok && $tipo_ok ) return $v['id'];
    }
    return 0;
}

/** Helper: lista de aromas (IDs, cacheada) */
function vaporis_get_aromas() {
    $cache = get_transient('vaporis_aromas_list');
    if ( false !== $cache ) return $cache;

    $aromas = get_posts([
        'post_type'      => 'product',
        'posts_per_page' => -1,
        'orderby'        => 'title',
        'order'          => 'ASC',
        'fields'         => 'ids',
        'tax_query'      => [[
            'taxonomy' => 'product_cat',
            'field'    => 'slug',
            'terms'    => VAPORIS_CAT_AROMAS,
        ]],
    ]);

    set_transient('vaporis_aromas_list', $aromas, HOUR_IN_SECONDS);
    return $aromas;
}

/** Invalidar caché cuando cambian los productos */
add_action('save_post_product', 'vaporis_clear_aromas_cache');
add_action('delete_post', 'vaporis_clear_aromas_cache');
function vaporis_clear_aromas_cache() {
    delete_transient('vaporis_aromas_list');
    delete_transient('vaporis_variation_map');
}


/* -------------------------------------------------------------------------
 * 1) Dropdown en la ficha del box (aromas con capacidad correcta y stock)
 *    Filtro por tipo de aroma: fijo (box simple) en servidor; o dinámico según
 *    la variación de tipo del box (JS) cuando el cliente lo elige.
 * ---------------------------------------------------------------------- */
add_action('woocommerce_before_add_to_cart_button', 'lucia_aroma_incluido_dropdown');
function lucia_aroma_incluido_dropdown() {
    global $product;
    if ( ! $product || ! vaporis_es_box($product->get_id()) ) return;

    $box_id = $product->get_id();

    // Capacidad del aroma incluido: la decide el box (ACF), no el cliente.
    $incluido_size = vaporis_box_incluido_size($box_id);
    if ( '' === $incluido_size ) return; // box sin capacidad configurada: no mostramos dropdown

    $aromas = vaporis_get_aromas();
    if ( empty($aromas) ) return;

    // ¿El tipo de aroma lo elige el cliente en la variación del box?
    $tipo_por_variacion = vaporis_box_tipo_es_variacion($box_id);
    // Filtro por tipo en servidor solo cuando es fijo (box simple).
    $box_tipos = $tipo_por_variacion ? [] : vaporis_box_tipos($box_id);

    // Aromas con la capacidad del box y en stock. data-tipo permite el filtro JS.
    $options = [];
    foreach ( $aromas as $aroma_id ) {
        if ( vaporis_aroma_no_incluible($aroma_id) ) continue; // liquidación: no se ofrece como incluido
        if ( ! $tipo_por_variacion && ! vaporis_aroma_encaja_tipo($aroma_id, $box_tipos) ) continue;
        $variation_id = vaporis_find_aroma_variation($aroma_id, $incluido_size);
        if ( ! $variation_id ) continue;
        $variation = wc_get_product($variation_id);
        // Solo medidas activas: una variación privada (p. ej. Lavanda 150 mL desactivada) no se ofrece.
        if ( ! $variation || 'publish' !== $variation->get_status() || ! $variation->is_in_stock() ) continue;

        $tipos = wp_get_post_terms($aroma_id, VAPORIS_ATTR_TIPO, ['fields' => 'slugs']);
        $options[$aroma_id] = [
            'name'  => get_the_title($aroma_id),
            'fondo' => get_post_meta($aroma_id, 'notas_de_fondo', true),
            'tipo'  => is_wp_error($tipos) ? '' : implode(' ', $tipos),
        ];
    }
    if ( empty($options) ) return;

    $n = vaporis_box_incluido_qty($box_id);
    echo '<div class="lucia-aroma-incluido" style="margin:1rem 0;">';
    for ( $i = 1; $i <= $n; $i++ ) {
        $sel_id = ( 1 === $n ) ? 'aroma_incluido' : 'aroma_incluido_' . $i;
        $label  = ( 1 === $n )
            ? __('Elige tu aroma incluido', 'vaporis')
            : sprintf( __('Elige tu aroma incluido %1$d de %2$d', 'vaporis'), $i, $n );
        echo '<div class="lucia-aroma-slot" style="margin:0 0 .8rem;">';
        echo '<label for="' . esc_attr($sel_id) . '" style="display:block;margin-bottom:.4rem;font-weight:600;">'
            . esc_html($label) . '</label>';
        echo '<select name="aroma_incluido' . ( 1 === $n ? '' : '[]' ) . '" id="' . esc_attr($sel_id) . '" class="lucia-aroma-select" required style="width:100%;padding:.6rem;">';
        echo '<option value="" data-fondo="" data-tipo="">' . esc_html__('— Selecciona un aroma —', 'vaporis') . '</option>';
        foreach ( $options as $aroma_id => $opt ) {
            echo '<option value="' . esc_attr($aroma_id) . '" data-fondo="' . esc_attr($opt['fondo']) . '" data-tipo="' . esc_attr($opt['tipo']) . '">'
                . esc_html($opt['name']) . '</option>';
        }
        echo '</select>';
        // Nota de fondo del aroma elegido en este desplegable.
        echo '<p class="lucia-aroma-fondo" style="margin:.5rem 0 0;font-size:.9em;color:#555;display:none;"></p>';
        echo '</div>';
    }
    echo '</div>';

    // JS: nota de fondo al elegir + filtrado por el tipo de aroma de la variación del box.
    $tipo_attr = 'attribute_' . VAPORIS_ATTR_TIPO;
    echo "<script>(function(){
        var sels=document.querySelectorAll('.lucia-aroma-select'); if(!sels.length) return;
        var fondoLabel=" . wp_json_encode(__('Notas de fondo:', 'vaporis')) . ";
        function showFondo(s){
            var fondoBox=s.parentNode.querySelector('.lucia-aroma-fondo'); if(!fondoBox) return;
            var o=s.options[s.selectedIndex], f=o?o.getAttribute('data-fondo'):'';
            if(f){ fondoBox.innerHTML='<strong>'+fondoLabel+'</strong> '+f; fondoBox.style.display='block'; }
            else { fondoBox.style.display='none'; fondoBox.textContent=''; }
        }
        Array.prototype.forEach.call(sels,function(s){ s.addEventListener('change',function(){ showFondo(s); }); });
        var tipoSel=document.querySelector('select[name=\"" . esc_js($tipo_attr) . "\"]');
        function filtrar(){
            var sel=tipoSel ? String(tipoSel.value||'').toLowerCase() : '';
            Array.prototype.forEach.call(sels,function(s){
                for(var i=0;i<s.options.length;i++){
                    var o=s.options[i]; if(o.value==='') continue;
                    var tipos=(o.getAttribute('data-tipo')||'').toLowerCase().split(' ');
                    var ok = sel==='' ? true : tipos.indexOf(sel)!==-1;
                    o.hidden=!ok; o.disabled=!ok;
                }
                if(s.selectedIndex>0 && s.options[s.selectedIndex].hidden){ s.value=''; showFondo(s); }
            });
        }
        if(tipoSel){ tipoSel.addEventListener('change', filtrar); filtrar(); }
    })();</script>";
}


/* -------------------------------------------------------------------------
 * 2) Validación: aroma elegido, de la categoría correcta y con stock
 * ---------------------------------------------------------------------- */
add_filter('woocommerce_add_to_cart_validation', 'lucia_validate_aroma_incluido', 10, 2);
function lucia_validate_aroma_incluido($passed, $product_id) {
    if ( ! vaporis_es_box($product_id) ) return $passed;

    $n      = vaporis_box_incluido_qty($product_id);
    $aromas = array_filter( vaporis_post_aromas() );
    if ( count($aromas) < $n ) {
        wc_add_notice( 1 === $n
            ? __('Por favor, elige un aroma incluido antes de añadir al carrito.', 'vaporis')
            : sprintf( __('Por favor, elige los %d aromas incluidos antes de añadir al carrito.', 'vaporis'), $n ), 'error');
        return false;
    }
    $aromas = array_slice( $aromas, 0, $n );

    $req_tipos     = vaporis_required_tipos($product_id);
    $incluido_tipo = $req_tipos ? reset($req_tipos) : '';
    $incluido_size = vaporis_box_incluido_size($product_id);
    $veces         = array_count_values($aromas); // el mismo aroma elegido 2 veces necesita 2 de stock

    foreach ( $veces as $aroma_id => $cuantos ) {
        if ( ! vaporis_es_aroma($aroma_id) ) {
            wc_add_notice(__('El aroma seleccionado no es válido.', 'vaporis'), 'error');
            return false;
        }
        // Liquidación: se compra aparte, nunca como aroma incluido (aunque manipulen el formulario).
        if ( vaporis_aroma_no_incluible($aroma_id) ) {
            wc_add_notice(__('Ese aroma no está disponible como aroma incluido. Elige otro, por favor.', 'vaporis'), 'error');
            return false;
        }
        // El aroma debe pertenecer al tipo que exige este box (fijo o el elegido en la variación).
        if ( ! vaporis_aroma_encaja_tipo($aroma_id, $req_tipos) ) {
            wc_add_notice(__('Ese aroma no está disponible para este box.', 'vaporis'), 'error');
            return false;
        }
        // La capacidad la fija el box; debe existir esa variación del aroma (capacidad + tipo).
        $variation_id = vaporis_find_aroma_variation($aroma_id, $incluido_size, $incluido_tipo);
        if ( ! $variation_id ) {
            wc_add_notice(__('Ese aroma no está disponible en la capacidad incluida de este box.', 'vaporis'), 'error');
            return false;
        }
        $variation = wc_get_product($variation_id);
        if ( $variation && 'publish' !== $variation->get_status() ) {
            wc_add_notice(__('Ese aroma no está disponible en la capacidad incluida de este box.', 'vaporis'), 'error');
            return false;
        }
        if ( ! $variation || ! $variation->is_in_stock() || ! $variation->has_enough_stock($cuantos) ) {
            wc_add_notice(__('El aroma seleccionado está agotado. Elige otro, por favor.', 'vaporis'), 'error');
            return false;
        }
    }

    return $passed;
}


/* -------------------------------------------------------------------------
 * 3) Guardar la elección en el item del box (revalidando la categoría)
 * ---------------------------------------------------------------------- */
add_filter('woocommerce_add_cart_item_data', 'lucia_add_aroma_to_cart_item', 10, 2);
function lucia_add_aroma_to_cart_item($cart_item_data, $product_id) {
    // Solo boxes; nunca tocar la propia línea del aroma incluido que añadimos luego.
    if ( ! vaporis_es_box($product_id) ) return $cart_item_data;
    $aromas = array_slice( array_filter( vaporis_post_aromas() ), 0, vaporis_box_incluido_qty($product_id) );
    if ( empty($aromas) ) return $cart_item_data;
    foreach ( $aromas as $aroma_id ) {
        if ( ! vaporis_es_aroma($aroma_id) ) return $cart_item_data; // no confiar en el cliente
    }

    $req_tipos = vaporis_required_tipos($product_id);
    $cart_item_data['aroma_incluido']      = $aromas[0];                 // compatibilidad (1er aroma)
    $cart_item_data['aromas_incluidos']    = $aromas;                    // todos los elegidos
    $cart_item_data['aroma_incluido_name'] = implode( ' + ', array_map( 'get_the_title', $aromas ) );
    $cart_item_data['aroma_incluido_size'] = vaporis_box_incluido_size($product_id);      // capacidad fijada por el box
    $cart_item_data['aroma_incluido_tipo'] = $req_tipos ? reset($req_tipos) : '';     // tipo (fijo o elegido en la variación)
    $cart_item_data['unique_key']      = md5(microtime(true) . implode('-', $aromas)); // evita agrupar boxes con aromas distintos

    return $cart_item_data;
}


/* -------------------------------------------------------------------------
 * 4) Línea del aroma incluido (precio 0) vinculada al box.
 *    OJO: NO se crea dentro de woocommerce_add_to_cart. Ahí, al añadir el PRIMER
 *    box del carrito, la sesión aún no está lista y el add_to_cart anidado se
 *    perdía (síntoma: el 1er box salía sin su aroma, el 2º sí). Se crea en la
 *    reconciliación (sección 7) al cargar el carrito, en un request limpio.
 * ---------------------------------------------------------------------- */
function vaporis_add_incluido_line_for_box($cart, $box_key, $box_item, $qty, $slot = 0) {
    $aromas   = vaporis_item_aromas($box_item);
    $aroma_id = isset($aromas[$slot]) ? intval($aromas[$slot]) : 0;
    if ( ! vaporis_es_aroma($aroma_id) ) return;

    // Resolver la VARIACIÓN por capacidad (y tipo) que incluye este box.
    $incluido_size = isset($box_item['aroma_incluido_size']) ? $box_item['aroma_incluido_size'] : '';
    $incluido_tipo = isset($box_item['aroma_incluido_tipo']) ? $box_item['aroma_incluido_tipo'] : '';
    $variation_id  = vaporis_find_aroma_variation($aroma_id, $incluido_size, $incluido_tipo);
    if ( ! $variation_id ) return;

    $variation = wc_get_product($variation_id);
    $var_attrs = ( $variation && $variation->is_type('variation') ) ? $variation->get_variation_attributes() : [];
    $parent_id = ( $variation && $variation->is_type('variation') ) ? $variation->get_parent_id() : $aroma_id;
    $real_variation_id = ( $variation_id !== $aroma_id ) ? $variation_id : 0;

    $cart->add_to_cart($parent_id, max(1, intval($qty)), $real_variation_id, $var_attrs, [
        '_is_aroma_incluido'  => true,
        '_incluido_for'       => $box_key,          // vínculo con la línea del box
        '_incluido_slot'      => intval($slot),     // qué aroma del box es (0, 1…)
        'aroma_incluido_size' => $incluido_size,
        // clave determinista: si se intentara crear dos veces, WC agrupa, no duplica.
        // El slot 0 conserva la clave de antes para no duplicar líneas de carritos viejos.
        'unique_key'          => md5('incluido' . $box_key . ( $slot ? $slot . '-' : '' ) . $aroma_id),
    ]);
}


/* -------------------------------------------------------------------------
 * 5) Precio 0 para la línea del aroma incluido
 * ---------------------------------------------------------------------- */
add_action('woocommerce_before_calculate_totals', 'vaporis_zero_incluido_price', 20, 1);
function vaporis_zero_incluido_price($cart) {
    if ( is_admin() && ! defined('DOING_AJAX') ) return;
    if ( did_action('woocommerce_before_calculate_totals') >= 2 ) return;

    foreach ( $cart->get_cart() as $item ) {
        if ( ! empty($item['_is_aroma_incluido']) && isset($item['data']) ) {
            $item['data']->set_price(0);
        }
    }
}


/* -------------------------------------------------------------------------
 * 6) UI del carrito: etiqueta "incluido", precio 0.00, cantidad = la del box, sin quitar
 * ---------------------------------------------------------------------- */
add_filter('woocommerce_cart_item_name', 'vaporis_incluido_label', 10, 3);
function vaporis_incluido_label($name, $cart_item, $cart_item_key) {
    if ( ! empty($cart_item['_is_aroma_incluido']) ) {
        $name .= ' <span class="aroma-incluido-badge" style="color:#c0392b;font-weight:600;">'
               . esc_html__('Aroma incluido', 'vaporis') . '</span>';
    }
    return $name;
}

add_filter('woocommerce_cart_item_price', 'vaporis_incluido_price_label', 10, 3);
add_filter('woocommerce_cart_item_subtotal', 'vaporis_incluido_price_label', 10, 3);
function vaporis_incluido_price_label($price, $cart_item, $cart_item_key) {
    if ( ! empty($cart_item['_is_aroma_incluido']) ) {
        return '<span class="aroma-incluido-free">' . wc_price(0) . '</span>';
    }
    return $price;
}

add_filter('woocommerce_cart_item_quantity', 'vaporis_lock_incluido_qty', 10, 3);
function vaporis_lock_incluido_qty($html, $cart_item_key, $cart_item) {
    if ( ! empty($cart_item['_is_aroma_incluido']) ) {
        // Cantidad de solo lectura: sigue a su box (1 aroma por box). Sin input
        // editable para que "Actualizar carrito" no la altere; la reconciliación manda.
        $qty = isset($cart_item['quantity']) ? intval($cart_item['quantity']) : 1;
        return '<span class="aroma-incluido-qty">' . esc_html($qty) . '</span>';
    }
    return $html;
}

add_filter('woocommerce_cart_item_remove_link', 'vaporis_hide_incluido_remove', 10, 2);
function vaporis_hide_incluido_remove($link, $cart_item_key) {
    $cart = WC()->cart ? WC()->cart->get_cart() : [];
    if ( ! empty($cart[$cart_item_key]['_is_aroma_incluido']) ) {
        return ''; // la línea del aroma incluido no se quita por sí sola
    }
    return $link;
}


/* -------------------------------------------------------------------------
 * 7) Reconciliación: cada box con aroma elegido tiene EXACTAMENTE una línea de
 *    aroma incluido, con su misma cantidad (1 aroma por box). Fuente de verdad.
 *    - Al CARGAR el carrito (cada request, sesión ya lista): crea las líneas que
 *      falten → arregla el bug del "primer box sin aroma".
 *    - Al ACTUALIZAR el carrito: solo sincroniza cantidades y quita huérfanos
 *      (no crea, para no volver a caer en el problema de sesión durante el add).
 * ---------------------------------------------------------------------- */
add_action('woocommerce_cart_loaded_from_session', 'vaporis_reconcile_incluido_full', 20);
function vaporis_reconcile_incluido_full($cart) { vaporis_reconcile_incluido($cart, true); }

add_action('woocommerce_cart_updated', 'vaporis_reconcile_incluido_sync', 20);
function vaporis_reconcile_incluido_sync() { vaporis_reconcile_incluido(null, false); }

function vaporis_reconcile_incluido($cart, $allow_create) {
    if ( ! ( $cart instanceof WC_Cart ) ) {
        $cart = ( function_exists('WC') && WC()->cart ) ? WC()->cart : null;
    }
    if ( ! $cart ) return;

    static $running = false;
    if ( $running ) return; // evita reentradas
    $running = true;

    // 1) Quitar aromas huérfanos (su box ya no está en el carrito).
    foreach ( $cart->get_cart() as $key => $item ) {
        if ( ! empty($item['_is_aroma_incluido']) && ! empty($item['_incluido_for']) ) {
            if ( ! $cart->get_cart_item($item['_incluido_for']) ) {
                $cart->remove_cart_item($key);
            }
        }
    }

    // 2) Cada box con aroma elegido: crear su línea si falta (solo si se permite)
    //    o igualar su cantidad a la del box.
    foreach ( $cart->get_cart() as $box_key => $box ) {
        if ( empty($box['aroma_incluido']) || ! empty($box['_is_aroma_incluido']) ) continue;

        $box_qty = intval($box['quantity']);
        $slots   = count( vaporis_item_aromas($box) );

        // Líneas de aroma de este box, por slot (líneas viejas sin slot = slot 0).
        $por_slot = [];
        foreach ( $cart->get_cart() as $k => $it ) {
            if ( ! empty($it['_incluido_for']) && $it['_incluido_for'] === $box_key ) {
                $slot = isset($it['_incluido_slot']) ? intval($it['_incluido_slot']) : 0;
                if ( $slot >= $slots || isset($por_slot[$slot]) ) { $cart->remove_cart_item($k); continue; }
                $por_slot[$slot] = $k;
            }
        }

        for ( $slot = 0; $slot < $slots; $slot++ ) {
            if ( ! isset($por_slot[$slot]) ) {
                if ( $allow_create ) {
                    vaporis_add_incluido_line_for_box($cart, $box_key, $box, $box_qty, $slot);
                }
            } else {
                $linea = $cart->get_cart_item($por_slot[$slot]);
                if ( $linea && intval($linea['quantity']) !== $box_qty ) {
                    $cart->set_quantity($por_slot[$slot], $box_qty, false);
                }
            }
        }
    }

    $running = false;
}


/* -------------------------------------------------------------------------
 * 11) Aviso claro de stock del aroma incluido en el carrito (antes del checkout)
 *     WooCommerce ya valida stock; esto añade un mensaje más claro y de marca.
 * ---------------------------------------------------------------------- */
add_action('woocommerce_check_cart_items', 'vaporis_check_incluido_stock');
function vaporis_check_incluido_stock() {
    $cart = ( function_exists('WC') && WC()->cart ) ? WC()->cart : null;
    if ( ! $cart ) return;

    // Sumar por variación: el mismo aroma puede venir en 2 líneas (Dual) o en 2 boxes.
    $agrupado = [];
    foreach ( $cart->get_cart() as $item ) {
        if ( empty($item['_is_aroma_incluido']) || empty($item['data']) ) continue;
        $pid = $item['data']->get_id();
        if ( ! isset($agrupado[$pid]) ) $agrupado[$pid] = [ 'data' => $item['data'], 'quantity' => 0 ];
        $agrupado[$pid]['quantity'] += intval($item['quantity']);
    }

    foreach ( $agrupado as $item ) {
        $product = $item['data'];
        $needed  = intval($item['quantity']);
        $nombre  = $product->get_name();

        if ( $product->managing_stock() && ! $product->backorders_allowed() ) {
            $disponible = $product->get_stock_quantity();
            if ( null !== $disponible && $disponible < $needed ) {
                wc_add_notice( sprintf(
                    /* translators: 1: nombre del aroma, 2: stock disponible, 3: cantidad necesaria */
                    __('El aroma incluido "%1$s" solo tiene %2$d en stock y tu pedido necesita %3$d. Reduce la cantidad del box o elige otro aroma.', 'vaporis'),
                    $nombre, intval($disponible), $needed
                ), 'error' );
            }
        } elseif ( ! $product->is_in_stock() ) {
            wc_add_notice( sprintf(
                /* translators: %s: nombre del aroma */
                __('El aroma incluido "%s" está agotado. Elige otro aroma en el box.', 'vaporis'),
                $nombre
            ), 'error' );
        }
    }
}


/* -------------------------------------------------------------------------
 * 8) Metadatos de trazabilidad
 *    - En la línea del box: qué aroma se incluyó (visible) + ID (oculto).
 *    - En la línea del aroma: marcarla como aroma incluido en el pedido.
 * ---------------------------------------------------------------------- */
add_filter('woocommerce_get_item_data', 'lucia_display_aroma_in_cart', 10, 2);
function lucia_display_aroma_in_cart($item_data, $cart_item) {
    if ( ! empty($cart_item['aroma_incluido_name']) ) {
        $value = $cart_item['aroma_incluido_name'];
        if ( ! empty($cart_item['aroma_incluido_size']) ) {
            $value .= ' (' . $cart_item['aroma_incluido_size'] . ')';
        }
        $item_data[] = [
            'key'   => __('Aroma incluido', 'vaporis'),
            'value' => $value,
        ];
    }
    return $item_data;
}

add_action('woocommerce_checkout_create_order_line_item', 'lucia_save_aroma_to_order', 10, 3);
function lucia_save_aroma_to_order($item, $cart_item_key, $values) {
    // Línea del box: referencia al aroma incluido.
    if ( ! empty($values['aroma_incluido_name']) ) {
        $item->add_meta_data(__('Aroma incluido', 'vaporis'), $values['aroma_incluido_name']);
    }
    if ( ! empty($values['aroma_incluido']) ) {
        $item->add_meta_data('_aroma_incluido_id', intval($values['aroma_incluido']), true);
        $todos = vaporis_item_aromas($values);
        if ( count($todos) > 1 ) {
            $item->add_meta_data('_aromas_incluidos_ids', implode(',', $todos), true);
        }
    }
    // Línea del aroma: marcarla como aroma incluido.
    if ( ! empty($values['_is_aroma_incluido']) ) {
        $item->add_meta_data(__('Tipo', 'vaporis'), __('Aroma incluido en el box', 'vaporis'));
    }
}


/* -------------------------------------------------------------------------
 * 9) Catálogo/tienda: el botón de boxes lleva a la ficha (el AJAX no
 *    envía el dropdown y la validación lo bloquearía).
 * ---------------------------------------------------------------------- */
add_filter('woocommerce_loop_add_to_cart_link', 'lucia_box_loop_button', 10, 2);
function lucia_box_loop_button($html, $product) {
    if ( $product && vaporis_es_box($product->get_id()) ) {
        $html = sprintf(
            '<a href="%s" class="button">%s</a>',
            esc_url($product->get_permalink()),
            esc_html__('Elegir aroma', 'vaporis')
        );
    }
    return $html;
}


/* -------------------------------------------------------------------------
 * 10) Círculos de color (swatches) para la variación de color de los boxes
 *     Reemplaza el <select> de pa_color por círculos clicables, manteniendo
 *     el select oculto para que la lógica de variaciones de WooCommerce siga
 *     funcionando intacta.
 * ---------------------------------------------------------------------- */

/** Mapa color → hex. Filtrable con 'vaporis_color_map' por si añades colores. */
function vaporis_color_map() {
    return apply_filters('vaporis_color_map', [
        'black'    => '#1a1a1a',
        'white'    => '#ffffff',
        'wood'     => '#9b6a3f',
        'gold'     => '#d4af37',
        'silver'   => '#c0c0c0',
        'beige'    => '#e7d8bd',
        // alias en español por si los términos están en español
        'negro'    => '#1a1a1a',
        'blanco'   => '#ffffff',
        'madera'   => '#9b6a3f',
        'dorado'   => '#d4af37',
        'plateado' => '#c0c0c0',
        'beis'     => '#e7d8bd',
    ]);
}

add_filter('woocommerce_dropdown_variation_attribute_options_html', 'vaporis_color_swatches', 20, 2);
function vaporis_color_swatches($html, $args) {
    $taxonomy = isset($args['attribute']) ? $args['attribute'] : '';
    if ( $taxonomy !== VAPORIS_ATTR_COLOR ) return $html; // solo el atributo de color

    $product  = isset($args['product']) ? $args['product'] : false;
    $options  = isset($args['options']) ? $args['options'] : [];
    $selected = isset($args['selected']) ? $args['selected'] : '';
    $name     = ! empty($args['name']) ? $args['name'] : 'attribute_' . sanitize_title($taxonomy);

    if ( $product && empty($options) ) {
        $attrs   = $product->get_variation_attributes();
        $options = isset($attrs[$taxonomy]) ? $attrs[$taxonomy] : [];
    }
    if ( empty($options) ) return $html;

    $map = vaporis_color_map();

    // Nombres legibles (label) desde los términos de la taxonomía.
    $labels = [];
    if ( $product && taxonomy_exists($taxonomy) ) {
        $terms = wc_get_product_terms($product->get_id(), $taxonomy, ['fields' => 'all']);
        foreach ( $terms as $t ) $labels[$t->slug] = $t->name;
    }

    // Solo los colores asignados al producto (igual que el <select> de WC). WC pasa
    // también los de variaciones privadas: así un color oculto no se dibuja.
    if ( $labels ) {
        $options = array_values( array_filter( $options, function ($slug) use ($labels) { return isset($labels[$slug]); } ) );
        if ( empty($options) ) return $html;
    }

    $sw = '<div class="vaporis-swatches" data-attribute_name="' . esc_attr($name) . '">';
    foreach ( $options as $slug ) {
        $label = isset($labels[$slug]) ? $labels[$slug] : $slug;
        $hex   = isset($map[strtolower($label)]) ? $map[strtolower($label)]
               : ( isset($map[strtolower($slug)]) ? $map[strtolower($slug)] : '#cccccc' );
        $is_sel = ( sanitize_title($selected) === $slug ) ? ' selected' : '';
        $sw .= '<span class="vaporis-swatch' . $is_sel . '" role="button" tabindex="0"'
             . ' data-value="' . esc_attr($slug) . '"'
             . ' title="' . esc_attr($label) . '"'
             . ' style="--swatch:' . esc_attr($hex) . '"></span>';
    }
    $sw .= '</div>';

    // Mantén el <select> original (lo ocultamos por CSS) para que WC siga operando.
    return '<div class="vaporis-swatches-wrap">' . $sw . $html . '</div>';
}

/** CSS + JS de los swatches, solo en fichas de producto. */
add_action('wp_enqueue_scripts', 'vaporis_swatches_assets');
function vaporis_swatches_assets() {
    if ( ! function_exists('is_product') || ! is_product() ) return;

    wp_register_style('vaporis-boxes', false);
    wp_enqueue_style('vaporis-boxes');
    wp_add_inline_style('vaporis-boxes',
        '.vaporis-swatches-wrap select{position:absolute!important;width:1px;height:1px;opacity:0;pointer-events:none;}'
      . '.vaporis-swatches{display:flex;gap:.55rem;flex-wrap:wrap;align-items:center;margin:.2rem 0;}'
      . '.vaporis-swatch{width:30px;height:30px;border-radius:50%;cursor:pointer;background:var(--swatch,#ccc);'
      . 'border:2px solid #fff;box-shadow:0 0 0 1px #bbb;transition:transform .12s,box-shadow .12s;}'
      . '.vaporis-swatch:hover{transform:scale(1.08);}'
      . '.vaporis-swatch.selected{box-shadow:0 0 0 2px #222;}'
    );

    wp_register_script('vaporis-boxes', false, ['jquery'], null, true);
    wp_enqueue_script('vaporis-boxes');
    wp_add_inline_script('vaporis-boxes',
        'jQuery(function($){'
      . '$(document).on("click keypress",".vaporis-swatch",function(e){'
      . 'if(e.type==="keypress"&&e.which!==13&&e.which!==32)return;'
      . 'var sw=$(this),val=String(sw.data("value"));'
      . 'var name=sw.closest(".vaporis-swatches").data("attribute_name");'
      . 'var sel=$(\'select[name="\'+name+\'"]\');'
      . 'if(sel.val()===val){sel.val("").trigger("change");}'        // reclic = deseleccionar
      . 'else{sel.val(val).trigger("change");}'
      . '});'
      . '$(document).on("change",".variations select",function(){'    // reflejar estado (incluye reset de WC)
      . 'var name=$(this).attr("name"),val=$(this).val();'
      . 'var wrap=$(\'.vaporis-swatches[data-attribute_name="\'+name+\'"]\');'
      . 'if(!wrap.length)return;'
      . 'wrap.find(".vaporis-swatch").removeClass("selected");'
      . 'if(val)wrap.find(\'.vaporis-swatch[data-value="\'+val+\'"]\').addClass("selected");'
      . '});'
      . '});'
    );
}


/* -------------------------------------------------------------------------
 * 12) [TEMPORAL · PRUEBA DE VELOCIDAD] Desactiva el refresco AJAX del mini-carrito
 *     (?wc-ajax=get_refreshed_fragments), que es lo que tarda ~8s al añadir.
 *     Para MEDIR: si con esto el "añadir" es instantáneo, el costo estaba en
 *     re-renderizar el mini-carrito (header Bricks); si sigue lento, es backend
 *     (BD / object cache / hosting). Trade-off: el contador del ícono del carrito
 *     NO se actualiza solo hasta recargar la página.
 *     Reactivar sin re-desplegar: en wp-config.php →
 *         define('VAPORIS_DISABLE_CART_FRAGMENTS', false);
 *     QUITAR este bloque cuando terminemos el diagnóstico.
 * ---------------------------------------------------------------------- */
if ( ! defined('VAPORIS_DISABLE_CART_FRAGMENTS') ) define('VAPORIS_DISABLE_CART_FRAGMENTS', true);
add_action('wp_enqueue_scripts', 'vaporis_maybe_disable_cart_fragments', 11);
function vaporis_maybe_disable_cart_fragments() {
    if ( VAPORIS_DISABLE_CART_FRAGMENTS ) {
        wp_dequeue_script('wc-cart-fragments');
    }
}


/* -------------------------------------------------------------------------
 * 13) [RENDIMIENTO] Quitar el bundle de WooCommerce Blocks (React ~1MB) FUERA de
 *     carrito/checkout. La tienda usa carrito/checkout CLÁSICOS (plantillas Bricks),
 *     así que ese bundle no se necesita en la ficha de producto ni en el resto del
 *     sitio, y era lo que más pesaba en el "añadir al carrito".
 *     - Solo quita handles de bloques (wc-blocks*, wc-cart-checkout*, *-block*);
 *       NO toca wc-cart-fragments ni scripts clásicos.
 *     - Al quitar los scripts de bloques, sus dependencias (react-dom, wp-*, etc.)
 *       dejan de imprimirse solas si nada más las usa.
 *     Apagar sin re-desplegar: en wp-config.php →
 *         define('VAPORIS_STRIP_WC_BLOCKS', false);
 * ---------------------------------------------------------------------- */
if ( ! defined('VAPORIS_STRIP_WC_BLOCKS') ) define('VAPORIS_STRIP_WC_BLOCKS', true);
add_action('wp_enqueue_scripts', 'vaporis_strip_wc_blocks_assets', 100);
function vaporis_strip_wc_blocks_assets() {
    if ( ! VAPORIS_STRIP_WC_BLOCKS || is_admin() ) return;

    // No tocar carrito/checkout/mi-cuenta (por si allí sí se necesitan).
    if ( ( function_exists('is_cart')         && is_cart() )
      || ( function_exists('is_checkout')     && is_checkout() )
      || ( function_exists('is_account_page') && is_account_page() ) ) {
        return;
    }

    // ¿El handle pertenece al bundle de bloques de WooCommerce? (no clásicos)
    $es_bloque = function ( $handle ) {
        $h = strtolower( (string) $handle );
        return ( 0 === strpos($h, 'wc-blocks')          // wc-blocks-*, data, registry, middleware, style…
              || 0 === strpos($h, 'wc-cart-checkout')    // wc-cart-checkout-base/vendors-frontend
              || 0 === strpos($h, 'wc-cart-block')
              || 0 === strpos($h, 'wc-checkout-block') );
    };

    foreach ( (array) wp_scripts()->queue as $handle ) {
        if ( $es_bloque($handle) ) wp_dequeue_script($handle);
    }
    foreach ( (array) wp_styles()->queue as $handle ) {
        if ( $es_bloque($handle) ) wp_dequeue_style($handle);
    }
}


/* -------------------------------------------------------------------------
 * 11) MODO CATÁLOGO (pausa de ventas) — v1.7.0
 *     Con el interruptor activo, la tienda sigue visible (SEO intacto) pero
 *     no se puede comprar: sin botón de carrito, precios ocultos (opcional),
 *     carrito/checkout redirigen a la tienda y se muestra un aviso con
 *     botones de WhatsApp. Los usuarios con permiso de gestionar la tienda
 *     siguen viendo todo normal para revisar los cambios antes de reabrir.
 *
 *     Interruptor: WooCommerce → Modo catálogo (admin), o vía REST:
 *       PUT /wp-json/wp/v2/settings  {"vaporis_catalogo_activo":"yes"}
 * ---------------------------------------------------------------------- */

function vaporis_catalogo_defaults() {
    return [
        'vaporis_catalogo_activo'   => 'no',
        'vaporis_catalogo_precios'  => 'yes', // ocultar precios
        'vaporis_catalogo_titulo'   => 'Estamos actualizando nuestro catálogo',
        'vaporis_catalogo_mensaje'  => 'Las compras en línea están pausadas por unos días mientras renovamos precios y stock. Escríbenos por WhatsApp y te atendemos al instante.',
        'vaporis_catalogo_barra'    => 'Catálogo en actualización: compras en línea pausadas temporalmente. Consúltanos por WhatsApp.',
        'vaporis_catalogo_wa1'      => '51960950308',
        'vaporis_catalogo_wa2'      => '51983122275',
        'vaporis_catalogo_offset'   => '100', // px de separación superior (header fijo)
    ];
}

add_action('init', 'vaporis_catalogo_register_settings');
function vaporis_catalogo_register_settings() {
    foreach ( vaporis_catalogo_defaults() as $key => $default ) {
        register_setting('vaporis_catalogo', $key, [
            'type'              => 'string',
            'default'           => $default,
            'show_in_rest'      => true,
            'sanitize_callback' => ( 'vaporis_catalogo_mensaje' === $key || 'vaporis_catalogo_barra' === $key )
                                   ? 'sanitize_textarea_field' : 'sanitize_text_field',
        ]);
    }
}

function vaporis_catalogo_opt($key) {
    $d = vaporis_catalogo_defaults();
    $v = get_option($key, $d[$key]);
    return ( '' === $v || null === $v ) ? $d[$key] : $v;
}

/** ¿Aplicar el modo catálogo a este visitante? */
function vaporis_catalogo_on() {
    static $on = null;
    if ( null !== $on ) return $on;
    $on = ( 'yes' === vaporis_catalogo_opt('vaporis_catalogo_activo') )
        && ! is_admin()
        && ! current_user_can('manage_woocommerce')
        && ! ( defined('REST_REQUEST') && REST_REQUEST );
    return $on;
}

function vaporis_catalogo_wa_links() {
    $out = [];
    foreach ( ['vaporis_catalogo_wa1', 'vaporis_catalogo_wa2'] as $k ) {
        $n = preg_replace('/\D+/', '', (string) vaporis_catalogo_opt($k));
        if ( $n ) $out[] = $n;
    }
    return $out;
}

/** Bloque de aviso + botones (ficha de producto y, si se pide, tienda). */
function vaporis_catalogo_aviso_html($con_titulo = true) {
    $html  = '<div class="vaporis-catalogo-aviso">';
    if ( $con_titulo ) $html .= '<strong>' . esc_html( vaporis_catalogo_opt('vaporis_catalogo_titulo') ) . '</strong>';
    $html .= '<p>' . esc_html( vaporis_catalogo_opt('vaporis_catalogo_mensaje') ) . '</p><div class="vaporis-catalogo-botones">';
    foreach ( vaporis_catalogo_wa_links() as $i => $n ) {
        $txt = ( 0 === $i ) ? 'Consultar por WhatsApp' : 'WhatsApp sede 2';
        $html .= sprintf('<a class="button vaporis-catalogo-wa" target="_blank" rel="noopener" href="https://wa.me/%s?text=%s">%s</a>',
            esc_attr($n), rawurlencode('Hola, quiero consultar por un producto de Vaporis'), esc_html($txt));
    }
    return $html . '</div></div>';
}

/* Ficha de producto: quitamos el formulario de compra (y con él el dropdown de aroma) y ponemos el aviso. */
add_action('wp', 'vaporis_catalogo_single', 20);
function vaporis_catalogo_single() {
    if ( ! vaporis_catalogo_on() ) return;
    remove_action('woocommerce_single_product_summary', 'woocommerce_template_single_add_to_cart', 30);
    add_action('woocommerce_single_product_summary', 'vaporis_catalogo_print_aviso', 30);
    // Bricks llama a woocommerce_template_single_add_to_cart() directamente, que a su vez
    // dispara woocommerce_{tipo}_add_to_cart. Ahí reemplazamos la plantilla por el aviso
    // (vale para simples y variables; la plantilla simple ni siquiera llega a sus ganchos
    // internos cuando el producto no es comprable).
    foreach ( ['simple', 'variable', 'grouped', 'external'] as $t ) {
        remove_action("woocommerce_{$t}_add_to_cart", "woocommerce_{$t}_add_to_cart", 30);
        add_action("woocommerce_{$t}_add_to_cart", 'vaporis_catalogo_print_aviso', 30);
    }
    if ( 'yes' === vaporis_catalogo_opt('vaporis_catalogo_precios') ) {
        remove_action('woocommerce_single_product_summary', 'woocommerce_template_single_price', 10);
    }
}

/** Imprime el aviso una sola vez por producto aunque lo pidan varios ganchos. */
function vaporis_catalogo_print_aviso() {
    static $done = [];
    $id = get_the_ID();
    if ( isset($done[$id]) ) return;
    $done[$id] = true;
    echo vaporis_catalogo_aviso_html();
}

/* Nada es comprable → Woo oculta botones en todas las plantillas (incluidas las de Bricks) y vacía el carrito. */
add_filter('woocommerce_is_purchasable',           'vaporis_catalogo_no_purchasable', 99);
add_filter('woocommerce_variation_is_purchasable', 'vaporis_catalogo_no_purchasable', 99);
function vaporis_catalogo_no_purchasable($purchasable) {
    return vaporis_catalogo_on() ? false : $purchasable;
}

/* Precios ocultos (opcional). */
add_filter('woocommerce_get_price_html', 'vaporis_catalogo_price_html', 99, 2);
function vaporis_catalogo_price_html($html, $product) {
    if ( ! vaporis_catalogo_on() || 'yes' !== vaporis_catalogo_opt('vaporis_catalogo_precios') ) return $html;
    return '<span class="vaporis-catalogo-precio">Precio en actualización</span>';
}

/* Botón del listado → "Consultar" a la ficha. */
add_filter('woocommerce_loop_add_to_cart_link', 'vaporis_catalogo_loop_button', 99, 2);
function vaporis_catalogo_loop_button($html, $product) {
    if ( ! vaporis_catalogo_on() || ! $product ) return $html;
    return sprintf('<a href="%s" class="button">%s</a>', esc_url($product->get_permalink()), esc_html__('Ver detalle', 'vaporis'));
}

/* Bloqueo defensivo del alta al carrito (POST/AJAX directos). */
add_filter('woocommerce_add_to_cart_validation', 'vaporis_catalogo_block_add', 1);
function vaporis_catalogo_block_add($passed) {
    if ( ! vaporis_catalogo_on() ) return $passed;
    wc_add_notice( vaporis_catalogo_opt('vaporis_catalogo_mensaje'), 'error' );
    return false;
}

/* Carrito y checkout → tienda. */
add_action('template_redirect', 'vaporis_catalogo_redirect', 5);
function vaporis_catalogo_redirect() {
    if ( ! vaporis_catalogo_on() ) return;
    if ( ( function_exists('is_cart') && is_cart() ) || ( function_exists('is_checkout') && is_checkout() && ! is_wc_endpoint_url('order-received') ) ) {
        wp_safe_redirect( wc_get_page_permalink('shop') ?: home_url('/') );
        exit;
    }
}

/* Barra superior en todo el sitio + estilos. */
add_action('wp_body_open', 'vaporis_catalogo_barra');
function vaporis_catalogo_barra() {
    if ( ! vaporis_catalogo_on() ) return;
    $wa = vaporis_catalogo_wa_links();
    echo '<div class="vaporis-catalogo-barra">' . esc_html( vaporis_catalogo_opt('vaporis_catalogo_barra') );
    if ( $wa ) printf(' <a target="_blank" rel="noopener" href="https://wa.me/%s">Escríbenos →</a>', esc_attr($wa[0]));
    echo '</div>';
}
add_action('wp_head', 'vaporis_catalogo_css', 99);
function vaporis_catalogo_css() {
    if ( ! vaporis_catalogo_on() ) return;
    echo '<style id="vaporis-catalogo">
.vaporis-catalogo-barra{margin-top:' . (int) vaporis_catalogo_opt('vaporis_catalogo_offset') . 'px;position:relative;z-index:1;background:#1a1a1a;color:#fff;text-align:center;font-size:14px;line-height:1.4;padding:10px 16px}
.vaporis-catalogo-barra a{color:#25D366;font-weight:600;text-decoration:none;margin-left:6px}
.vaporis-catalogo-aviso{border:1px solid #e5e5e5;border-radius:12px;padding:20px;margin:16px 0 24px;background:#fafafa}
.vaporis-catalogo-aviso strong{display:block;font-size:17px;margin-bottom:6px}
.vaporis-catalogo-aviso p{margin:0 0 14px;font-size:14px;line-height:1.5;color:#444}
.vaporis-catalogo-botones{display:flex;gap:10px;flex-wrap:wrap}
.vaporis-catalogo-aviso .button.vaporis-catalogo-wa{background:#25D366;color:#fff;border:0}
.vaporis-catalogo-aviso .button.vaporis-catalogo-wa:hover{background:#1ebe5a}
.vaporis-catalogo-precio{font-size:14px;color:#777;font-style:italic}
</style>';
}

/* Insignia Black Friday en /boxes/ (listado nativo de Woo, sin plantilla Bricks):
   la muestran solo los productos con la etiqueta `cyber friday`. */
add_action('wp_head', 'vaporis_insignia_boxes_css', 99);
function vaporis_insignia_boxes_css() {
    if ( ! function_exists('is_product_category') || ! is_product_category('boxes') ) return;
    $img = wp_get_attachment_url(1447);
    if ( ! $img ) return;
    echo '<style id="vaporis-insignia-boxes">
li.product.product_tag-cyber-friday{position:relative}
li.product.product_tag-cyber-friday::after{content:"";position:absolute;top:8px;right:8px;width:64px;height:64px;background:url("' . esc_url($img) . '") center/contain no-repeat;z-index:3;pointer-events:none}
@media(max-width:767px){li.product.product_tag-cyber-friday::after{width:48px;height:48px;top:6px;right:6px}}
</style>';
}

/* Página de ajustes: WooCommerce → Modo catálogo. */
add_action('admin_menu', function () {
    add_submenu_page('woocommerce', 'Modo catálogo', 'Modo catálogo', 'manage_woocommerce', 'vaporis-catalogo', 'vaporis_catalogo_admin_page');
});
function vaporis_catalogo_admin_page() {
    $activo = vaporis_catalogo_opt('vaporis_catalogo_activo');
    ?>
    <div class="wrap">
      <h1>Modo catálogo (pausa de ventas)</h1>
      <p>Estado actual: <strong style="color:<?php echo 'yes' === $activo ? '#b32d2e' : '#00a32a'; ?>"><?php echo 'yes' === $activo ? 'ACTIVO — la web no vende' : 'Inactivo — la web vende normal'; ?></strong>.
         Los administradores siempre ven la tienda normal; para ver cómo lo ve un cliente, abre el sitio en una ventana de incógnito.</p>
      <form method="post" action="options.php">
        <?php settings_fields('vaporis_catalogo'); ?>
        <table class="form-table">
          <tr><th>Pausar ventas</th><td><label><input type="checkbox" name="vaporis_catalogo_activo" value="yes" <?php checked('yes', $activo); ?>> Activar modo catálogo</label></td></tr>
          <tr><th>Ocultar precios</th><td><label><input type="checkbox" name="vaporis_catalogo_precios" value="yes" <?php checked('yes', vaporis_catalogo_opt('vaporis_catalogo_precios')); ?>> Mostrar "Precio en actualización" en lugar del precio</label></td></tr>
          <tr><th>Título del aviso</th><td><input type="text" class="regular-text" name="vaporis_catalogo_titulo" value="<?php echo esc_attr( vaporis_catalogo_opt('vaporis_catalogo_titulo') ); ?>"></td></tr>
          <tr><th>Mensaje en la ficha</th><td><textarea class="large-text" rows="3" name="vaporis_catalogo_mensaje"><?php echo esc_textarea( vaporis_catalogo_opt('vaporis_catalogo_mensaje') ); ?></textarea></td></tr>
          <tr><th>Texto de la barra superior</th><td><textarea class="large-text" rows="2" name="vaporis_catalogo_barra"><?php echo esc_textarea( vaporis_catalogo_opt('vaporis_catalogo_barra') ); ?></textarea></td></tr>
          <tr><th>WhatsApp 1 (con 51)</th><td><input type="text" name="vaporis_catalogo_wa1" value="<?php echo esc_attr( vaporis_catalogo_opt('vaporis_catalogo_wa1') ); ?>"></td></tr>
          <tr><th>Separación superior de la barra (px)</th><td><input type="number" min="0" name="vaporis_catalogo_offset" value="<?php echo esc_attr( vaporis_catalogo_opt('vaporis_catalogo_offset') ); ?>"> <span class="description">Para que el header fijo no la tape.</span></td></tr>
          <tr><th>WhatsApp 2 (con 51)</th><td><input type="text" name="vaporis_catalogo_wa2" value="<?php echo esc_attr( vaporis_catalogo_opt('vaporis_catalogo_wa2') ); ?>"></td></tr>
        </table>
        <?php submit_button('Guardar'); ?>
      </form>
    </div>
    <?php
}


/* -------------------------------------------------------------------------
 * 12) ENVÍO: cuando el envío gratuito está disponible (pedido ≥ mínimo de la
 *     zona), ocultar las tarifas pagadas para que el cliente no tenga que
 *     elegir. Zonas y mínimos se siguen configurando en WooCommerce → Envío.
 * ---------------------------------------------------------------------- */
add_filter('woocommerce_package_rates', 'vaporis_solo_envio_gratis', 100, 2);
function vaporis_solo_envio_gratis($rates, $package) {
    $gratis = [];
    foreach ( $rates as $id => $rate ) {
        if ( 'free_shipping' === $rate->get_method_id() ) $gratis[$id] = $rate;
    }
    return $gratis ? $gratis : $rates;
}


/* -------------------------------------------------------------------------
 * 13) ORDEN POR COBERTURA: difusores y boxes se listan de menor a mayor
 *     cobertura. El dato vive en `menu_order` de cada producto
 *     (= cobertura en m²; empates desempatados por precio). WooCommerce ya
 *     usa menu_order en categorías/tienda; aquí se fuerza también en los
 *     elementos "Products" de Bricks (que por defecto ordenan por fecha).
 *     Los elementos que listan aromas no se tocan.
 * ---------------------------------------------------------------------- */
add_filter('bricks/woocommerce/products_query_vars', 'vaporis_orden_cobertura_bricks', 10, 3);
function vaporis_orden_cobertura_bricks($query_vars, $settings, $element_id) {
    if ( stripos(wp_json_encode($settings), 'aroma') !== false ) return $query_vars;
    $query_vars['orderby'] = ['menu_order' => 'ASC', 'title' => 'ASC'];
    unset($query_vars['order']);
    return $query_vars;
}

/* -------------------------------------------------------------------------
 * 14) NAVIDAD PRIMERO (v1.11.0, 2026-12-04): en el listado de /promociones/
 *     (plantilla Bricks «Archivo Promociones», loop con ID de elemento
 *     `vnavpr`) los productos con la etiqueta `navidad` salen primero; el
 *     resto mantiene el orden del loop. Vale también para las peticiones
 *     AJAX de los filtros de Bricks, que pasan por el mismo filtro.
 *     Para usarlo en otro loop: agregar su ID a VAPORIS_NAVIDAD_LOOPS.
 * ---------------------------------------------------------------------- */
if ( ! defined('VAPORIS_NAVIDAD_LOOPS') ) define('VAPORIS_NAVIDAD_LOOPS', 'vnavpr');

add_filter('bricks/posts/query_vars', 'vaporis_navidad_primero_marca', 10, 3);
function vaporis_navidad_primero_marca($query_vars, $settings, $element_id) {
    if ( in_array($element_id, array_map('trim', explode(',', VAPORIS_NAVIDAD_LOOPS)), true) ) {
        $query_vars['vaporis_navidad_primero'] = 1;
    }
    return $query_vars;
}

add_filter('posts_clauses', 'vaporis_navidad_primero_orden', 10, 2);
function vaporis_navidad_primero_orden($clauses, $query) {
    if ( ! $query->get('vaporis_navidad_primero') ) return $clauses;
    $term = get_term_by('slug', 'navidad', 'product_tag');
    if ( ! $term || is_wp_error($term) ) return $clauses;
    global $wpdb;
    $tt = (int) $term->term_taxonomy_id;
    $clauses['join'] .= " LEFT JOIN {$wpdb->term_relationships} AS vnav ON (vnav.object_id = {$wpdb->posts}.ID AND vnav.term_taxonomy_id = {$tt})";
    $resto = trim($clauses['orderby']);
    $clauses['orderby'] = '(vnav.object_id IS NULL) ASC' . ($resto !== '' ? ', ' . $resto : '');
    return $clauses;
}

/* v1.11.1: la consulta principal de /promociones/ pagina igual que el loop
 * (12 por página); si no, /promociones/page/4/ daba 404 aunque el loop
 * tuviera 4 páginas. */
if ( ! defined('VAPORIS_PROMOS_POR_PAGINA') ) define('VAPORIS_PROMOS_POR_PAGINA', 12);
add_action('pre_get_posts', 'vaporis_promociones_por_pagina', 20);
function vaporis_promociones_por_pagina($q) {
    if ( is_admin() || ! $q->is_main_query() ) return;
    if ( $q->is_tax('product_cat', 'promociones') ) $q->set('posts_per_page', VAPORIS_PROMOS_POR_PAGINA);
}
add_filter('loop_shop_per_page', function ($n) {
    return is_tax('product_cat', 'promociones') ? VAPORIS_PROMOS_POR_PAGINA : $n;
}, 30);

/* -------------------------------------------------------------------------
 * 15) SOLO OPCIONES CON EXISTENCIAS (v1.12.0, 2026-12-04): en la ficha de
 *     un producto variable, el selector de medida (y los círculos de color,
 *     que leen las mismas opciones) muestra solo los valores que tienen al
 *     menos una variación visible (publicada) y en stock. Antes WooCommerce
 *     listaba todos los términos del atributo, también los de variaciones
 *     privadas o agotadas («no está disponible, elige otra combinación»).
 *     Si el producto no tiene ninguna variación con stock no se filtra:
 *     WooCommerce ya muestra «no quedan existencias».
 * ---------------------------------------------------------------------- */
add_filter('woocommerce_dropdown_variation_attribute_options_args', 'vaporis_opciones_con_stock', 10, 1);
function vaporis_opciones_con_stock($args) {
    $product = isset($args['product']) ? $args['product'] : null;
    if ( ! $product || ! is_a($product, 'WC_Product_Variable') || empty($args['attribute']) ) return $args;
    static $cache = [];
    $pid = $product->get_id();
    if ( ! isset($cache[$pid]) ) {
        $vals = [];
        foreach ( $product->get_children() as $vid ) {
            $v = wc_get_product($vid);
            if ( ! $v || $v->get_status() !== 'publish' || ! $v->is_in_stock() || ! $v->variation_is_visible() ) continue;
            foreach ( $v->get_variation_attributes() as $key => $val ) $vals[$key][] = $val; // $key = attribute_pa_x
        }
        $cache[$pid] = $vals;
    }
    $vals = $cache[$pid];
    if ( ! $vals ) return $args; // nada en stock: no tocar
    $key = 'attribute_' . sanitize_title($args['attribute']);
    if ( ! isset($vals[$key]) || in_array('', $vals[$key], true) ) return $args; // "cualquiera" o atributo sin datos
    $options = ! empty($args['options']) ? $args['options'] : (($a = $product->get_variation_attributes()) && isset($a[$args['attribute']]) ? $a[$args['attribute']] : []);
    $ok = array_map('strval', $vals[$key]);
    $filtradas = array_values(array_filter($options, function ($o) use ($ok) {
        return in_array((string) $o, $ok, true) || in_array(sanitize_title($o), $ok, true);
    }));
    if ( $filtradas ) $args['options'] = $filtradas;
    return $args;
}
