<?php
/**
 * STCI - helpers, HTTP wrapper, Pull (Contífico → WooCommerce)
 * VERSIÓN CON SISTEMA DE LICENCIAS INTEGRADO
 */

// ---------------------------------------------------------
// Utilidades de settings
// ---------------------------------------------------------

if (!function_exists('stci_get_settings')) {
  function stci_get_settings() {
    $defaults = [
      'env'               => 'test',
      'api_keys'          => ['test' => '', 'prod' => ''],
      'warehouse_primary' => '',
      'warehouse_tokens'  => [],
      'pull' => [
        'enabled'         => true,
        'interval'        => '5min',
        'strategy'        => 'visited_only',
        'full_daily_time' => '02:00'
      ],
      'push' => [
        'enabled'          => true,
        'mode'             => 'delta',
        'events'           => ['orders','manual'],
        'debounce_seconds' => 10,
        'batch_size'       => 20,
        'retries'          => 3,
        'verify_with_pull' => true,    
        'verify_delay'     => 30,      
      ],
      'advanced' => [
        'timeout'   => 15,
        'log_level' => 'info',
      ],
      'version' => 1,
    ];

    $settings = wp_parse_args(get_option('stci_settings', []), $defaults);
    
    // Migración automática de estructura antigua
    if (isset($settings['api_key']) && !isset($settings['api_keys'])) {
      $current_env = $settings['env'] ?? 'test';
      $settings['api_keys'] = [
        'test' => ($current_env === 'test') ? $settings['api_key'] : '',
        'prod' => ($current_env === 'prod') ? $settings['api_key'] : ''
      ];
      unset($settings['api_key']);
      // Guardar la migración
      update_option('stci_settings', $settings);
    }
    
    return $settings;
  }
}

if (!function_exists('stci_get_api_key')) {
  function stci_get_api_key() {
    $s = stci_get_settings();
    $current_env = $s['env'] ?? 'test';
    
    // Usar API Key del entorno actual
    if (!empty($s['api_keys'][$current_env])) {
      return $s['api_keys'][$current_env];
    }
    
    // Fallback para estructura antigua (compatibilidad)
    if (!empty($s['api_key'])) {
      return $s['api_key'];
    }
    
    // Fallback opcional para DX (p.ej. definida en wp-config.php)
    return defined('API_KEY') ? API_KEY : '';
  }
}

if (!function_exists('stci_get_primary_warehouse')) {
  function stci_get_primary_warehouse() {
    $s = stci_get_settings();
    return trim((string)($s['warehouse_primary'] ?? ''));
  }
}

if (!function_exists('stci_get_warehouse_token')) {
  function stci_get_warehouse_token($warehouse_id) {
    $s = stci_get_settings();
    return $s['warehouse_tokens'][$warehouse_id] ?? '';
  }
}

// ---------------------------------------------------------
// NUEVO: Funciones de verificación de licencia
// ---------------------------------------------------------

/**
 * Verificar si se puede ejecutar operaciones de sincronización
 */
if (!function_exists('stci_can_sync')) {
  function stci_can_sync() {
    if (class_exists('STCI_License') && !STCI_License::getInstance()->is_valid()) {
      stci_log('sync_blocked', ['reason' => 'Sin licencia válida']);
      return false;
    }
    
    $settings = stci_get_settings();
    if (empty(stci_get_api_key())) {
      stci_log('sync_blocked', ['reason' => 'API Key no configurada']);
      return false;
    }
    
    return true;
  }
}

/**
 * Log básico para eventos de licencia y sistema
 */
if (!function_exists('stci_log')) {
  function stci_log($context, $data = []) {
    $payload = is_array($context) ? $context : [$context => $data];
    
    // Solo loggear si el nivel lo permite
    $settings = stci_get_settings();
    $log_level = $settings['advanced']['log_level'] ?? 'info';
    
    // Niveles: error, info, debug
    $levels = ['error' => 1, 'info' => 2, 'debug' => 3];
    $current_level = $levels[$log_level] ?? 2;
    
    // Determinar nivel del mensaje
    $message_level = 2; // default: info
    if (isset($payload['pull_blocked']) || isset($payload['sync_blocked']) || $context === 'error') {
      $message_level = 1; // error
    } elseif ($context === 'debug' || $context === 'http') {
      $message_level = 3; // debug
    }
    
    // Solo loggear si el nivel lo permite
    if ($message_level > $current_level) {
      return;
    }
    
    if (function_exists('wc_get_logger')) {
      wc_get_logger()->info(wp_json_encode($payload, JSON_UNESCAPED_UNICODE), ['source' => 'stci']);
    } else {
      error_log('[STCI] ' . wp_json_encode($payload, JSON_UNESCAPED_UNICODE));
    }
  }
}

/**
 * === Anti-loop Push helpers ===
 * Usar cuando el Pull (Contífico → Woo) actualiza stock en Woo,
 * para que los hooks del Push no encolen eco del mismo cambio.
 */
function stci_push_silence_begin( $ttl_seconds = 60 ) {
    // Runtime flag (rápido) + transient (fallback multi-request)
    global $stci_push_silenced_until;
    $stci_push_silenced_until = time() + max(10, (int)$ttl_seconds);
    set_transient('stci_silent_stock_update', 1, max(10, (int)$ttl_seconds));
}

function stci_push_silence_end() {
    global $stci_push_silenced_until;
    $stci_push_silenced_until = 0;
    delete_transient('stci_silent_stock_update');
}

/** ¿El Push está silenciado en este momento? */
function stci_push_is_silenced() {
    global $stci_push_silenced_until;
    if (!empty($stci_push_silenced_until) && time() < $stci_push_silenced_until) {
        return true;
    }
    return (bool) get_transient('stci_silent_stock_update');
}

/** Ejecuta un bloque de código silenciando el Push */
function stci_with_silent_push( callable $fn, $ttl_seconds = 60 ) {
    stci_push_silence_begin($ttl_seconds);
    try {
        return $fn();
    } finally {
        stci_push_silence_end();
    }
}

// ---------------------------------------------------------
// HTTP wrapper (sin doble-encoding) - PROTEGIDO POR LICENCIA
// ---------------------------------------------------------

if (!function_exists('stci_request')) {
  function stci_request($method, $endpoint, $query = [], $body = null, $headers = []) {
    // NUEVO: Verificar licencia antes de hacer requests
    if (class_exists('STCI_License') && !STCI_License::getInstance()->is_valid()) {
      stci_log('http_blocked', ['reason' => 'Sin licencia válida', 'endpoint' => $endpoint]);
      return ['code' => 403, 'body' => null, 'raw' => 'Licencia requerida', 'url' => $endpoint, 'method' => $method];
    }

    $base = 'https://api.contifico.com/';
    $url  = rtrim($base, '/') . '/' . ltrim($endpoint, '/');

    if (!empty($query) && is_array($query)) {
      $url = add_query_arg($query, $url);
    }

    $api_key = stci_get_api_key();
    if (empty($api_key)) {
      return ['code' => 0, 'body' => null, 'raw' => 'API Key vacía', 'url' => $url, 'method' => $method];
    }

    $args = [
      'method'  => strtoupper($method),
      'headers' => array_merge([
        'Authorization' => $api_key, // Contífico espera la API Key directa (sin "Bearer")
        'Content-Type'  => 'application/json',
      ], $headers),
      'timeout' => max(5, (int)(stci_get_settings()['advanced']['timeout'] ?? 15)),
    ];

    if (!is_null($body)) {
      $args['body'] = wp_json_encode($body);
    }

    $res  = wp_remote_request($url, $args);
    $code = wp_remote_retrieve_response_code($res);
    $raw  = wp_remote_retrieve_body($res);
    $json = json_decode($raw, true);

    // Traza corta del request (sin exponer la API Key completa)
    stci_log('http', [
      'method' => $args['method'], 
      'url' => $url, 
      'code' => (int)$code,
      'api_key_present' => !empty($api_key),
      'api_key_length' => strlen($api_key)
    ]);

    return ['code' => (int)$code, 'body' => $json, 'raw' => $raw, 'url' => $url, 'method' => $args['method']];
  }
}

// ---------------------------------------------------------
// Helpers de parsing Contífico
// ---------------------------------------------------------

if (!function_exists('stci_array_is_list_polyfill')) {
  function stci_array_is_list_polyfill($arr) {
    if (!is_array($arr)) return false;
    if (function_exists('array_is_list')) return array_is_list($arr);
    $i = 0;
    foreach ($arr as $k => $_) {
      if ($k !== $i++) return false;
    }
    return true;
  }
}

/**
 * Busca producto por SKU en Contífico y devuelve el item de producto (array)
 * La API devuelve un ARREGLO; se elige el item cuyo `codigo` == $sku
 */
if (!function_exists('stci_fetch_product_item_by_sku')) {
  function stci_fetch_product_item_by_sku($sku) {
    $sku = trim((string)$sku);
    if ($sku === '') return [null, ['reason' => 'SKU vacío']];

    $res = stci_request('GET', 'sistema/api/v1/producto/', ['codigo' => $sku]);
    if ($res['code'] < 200 || $res['code'] >= 300) {
      return [null, ['reason' => 'HTTP ' . $res['code'], 'raw' => $res['raw']]];
    }

    $body = $res['body'];

    if (is_array($body) && stci_array_is_list_polyfill($body) && !empty($body)) {
      // Buscar match exacto con el SKU en el campo 'codigo'
      foreach ($body as $item) {
        $code = $item['codigo'] ?? $item['sku'] ?? null;
        if ($code !== null && (string)$code === $sku) {
          return [$item, null];
        }
      }
      // Fallback: tomar el primero y avisar
      return [$body[0], ['warning' => 'No hubo match exacto por codigo; se tomó el primer item']];
    }

    // Sin resultados o cuerpo no esperado
    return [null, ['reason' => 'Sin resultados', 'body' => $body]];
  }
}

/**
 * Resuelve stock del producto:
 * - Si NO hay bodega configurada: usa `cantidad_stock` global del item.
 * - Si hay bodega primaria: consulta /producto/<ID>/stock/ y toma `cantidad` de esa bodega.
 */
if (!function_exists('stci_resolve_stock_for_item')) {
  function stci_resolve_stock_for_item($product_item) {
    if (!is_array($product_item)) return [null, ['reason' => 'Item inválido']];

    $primary_wh = stci_get_primary_warehouse();

    // Sin bodega -> usar stock global del producto
    if ($primary_wh === '') {
      $stock = $product_item['cantidad_stock'] ?? $product_item['stock'] ?? null;
      if ($stock === null) return [null, ['reason' => 'Sin campo cantidad_stock en item']];
      return [floatval($stock), null];
    }

    // Con bodega -> /producto/<ID>/stock/
    $pid = $product_item['id'] ?? $product_item['_id'] ?? null;
    if (!$pid) return [null, ['reason' => 'Item sin id para consulta de bodega']];

    $endpoint = sprintf('sistema/api/v1/producto/%s/stock/', urlencode((string)$pid));
    $res = stci_request('GET', $endpoint);

    if ($res['code'] < 200 || $res['code'] >= 300) {
      return [null, ['reason' => 'HTTP ' . $res['code'] . ' en /stock/', 'raw' => $res['raw']]];
    }

    $rows = $res['body'];
    if (!is_array($rows) || empty($rows)) return [null, ['reason' => 'Sin filas de stock por bodega', 'body' => $rows]];

    foreach ($rows as $r) {
      $bid = (string)($r['bodega_id'] ?? $r['id'] ?? '');
      if ($bid === (string)$primary_wh) {
        $qty = $r['cantidad'] ?? $r['stock'] ?? null;
        if ($qty === null) return [null, ['reason' => 'Bodega encontrada pero sin campo cantidad']];
        return [floatval($qty), null];
      }
    }

    return [null, ['reason' => 'No se encontró la bodega primaria en /stock/', 'warehouse' => $primary_wh, 'rows' => $rows]];
  }
}

// ---------------------------------------------------------
// Cola simple de candidatos y runner Pull - PROTEGIDO POR LICENCIA
// ---------------------------------------------------------

/**
 * Encola un product_id para Pull.
 * Estructura simple con transient; si ya tienes otra, reemplaza internamente aquí.
 */
if (!function_exists('stci_enqueue_candidate')) {
  function stci_enqueue_candidate($product_id) {
    // NUEVO: Solo encolar si hay licencia válida
    if (!stci_can_sync()) {
      return;
    }

    $product_id = (int)$product_id;
    if ($product_id <= 0) return;

    $list = get_transient('list_viewed_product');
    if (!is_array($list)) $list = [];
    $list[] = $product_id;

    set_transient('list_viewed_product', $list, HOUR_IN_SECONDS);

    $product = wc_get_product($product_id);
    $sku = $product ? $product->get_sku() : null;
    stci_log('enqueue_candidate', ['id' => $product_id, 'sku' => $sku]);
  }
}

/**
 * Sincroniza UN producto (pull) usando SKU → Contífico - PROTEGIDO POR LICENCIA
 */
if (!function_exists('stci_pull_sync_one')) {
  function stci_pull_sync_one($product_id) {
    // NUEVO: Verificar licencia antes de sincronizar
    if (!stci_can_sync()) {
      return;
    }

    $product = wc_get_product($product_id);
    if (!$product) {
      stci_log('pull_skip', ['reason' => 'Producto Woo no existe', 'product_id' => $product_id]);
      return;
    }

    $sku = $product->get_sku();
    if (!$sku) {
      stci_log('pull_skip', ['reason' => 'SKU vacío', 'product_id' => $product_id]);
      return;
    }

    [$item, $err] = stci_fetch_product_item_by_sku($sku);
    if (!$item) {
      stci_log('warning', ['msg' => 'No se encontró producto en Contífico', 'sku' => $sku, 'error' => $err]);
      return;
    }

    [$stock, $err2] = stci_resolve_stock_for_item($item);
    if ($stock === null) {
      stci_log('warning', ['msg' => 'No se pudo resolver stock', 'sku' => $sku, 'error' => $err2, 'item' => $item]);
      return;
    }

    // Actualización de stock del Pull con protección anti-loop:
    stci_with_silent_push(function() use ($product_id, $stock) {
      wc_update_product_stock($product_id, $stock, 'set');
    }, 60); // 60s es suficiente

    stci_log('pull_updated', [
      'product_id' => $product_id,
      'sku'        => $sku,
      'stock_set'  => $stock,
      'warehouse'  => stci_get_primary_warehouse() ?: '(global)'
    ]);
  }
}

/**
 * NUEVO: Wrapper protegido para actualización de stock
 */
if (!function_exists('stci_update_product_stock_protected')) {
  function stci_update_product_stock_protected($product_id, $new_stock, $source = 'contifico') {
    if (!stci_can_sync()) {
      return false;
    }
    
    $product = wc_get_product($product_id);
    if (!$product) {
      stci_log('stock_update_failed', ['product_id' => $product_id, 'reason' => 'Producto no encontrado']);
      return false;
    }
    
    $old_stock = $product->get_stock_quantity();
    $product->set_stock_quantity($new_stock);
    $product->save();
    
    stci_log('stock_updated', [
      'product_id' => $product_id,
      'old_stock' => $old_stock,
      'new_stock' => $new_stock,
      'source' => $source
    ]);
    
    return true;
  }
}

/**
 * Runner del Pull: procesa la cola - PROTEGIDO POR LICENCIA
 * Hookeado a: st_check_inventory_event (cron)
 */
if (!function_exists('st_syn_inventory')) {
  function st_syn_inventory() {
    // Verificar licencia antes de ejecutar
    if (!stci_can_sync()) {
      stci_log('pull_blocked', ['reason' => 'Sin licencia válida o configuración incompleta']);
      return false;
    }

    $settings = stci_get_settings();
    if (!$settings['pull']['enabled']) {
      stci_log('pull_skipped', ['reason' => 'Pull deshabilitado en configuración']);
      return false;
    }

    $list = get_transient('list_viewed_product') ?: [];
    $ids = array_values(array_unique(array_map('intval', $list)));
    
    stci_log('pull_start', [
      'candidates_count' => count($ids),
      'supports_variations' => true
    ]);

    if (empty($ids)) {
      stci_log('info', 'Cron de Pull: sin candidatos, fin');
      return true;
    }

    // NUEVO: Usar función que soporta variaciones
    foreach ($ids as $product_id) {
      $product = wc_get_product($product_id);
      if (!$product) {
        stci_log('pull_skip', ['reason' => 'Producto no existe', 'product_id' => $product_id]);
        continue;
      }
      
      // Determinar tipo de producto para logging
      $type = $product->get_type();
      $item_data = [
        'id' => $product_id,
        'sku' => $product->get_sku(),
        'type' => $type === 'variation' ? 'variation' : ($type === 'variable' ? 'variable_parent' : 'simple'),
        'name' => $product->get_name()
      ];
      
      if (empty($item_data['sku'])) {
        stci_log('pull_skip', ['reason' => 'SKU vacío', 'product_id' => $product_id, 'type' => $type]);
        continue;
      }
      
      // Usar la función mejorada que soporta variaciones
      $result = stci_sync_product_or_variation($item_data);
      
      if ($result['updated']) {
        stci_log('pull_success', [
          'product_id' => $product_id,
          'sku' => $item_data['sku'],
          'type' => $item_data['type'],
          'old_stock' => $result['old_stock'],
          'new_stock' => $result['new_stock'],
          'source' => 'cron'
        ]);
      } elseif (isset($result['error'])) {
        stci_log('pull_error', [
          'product_id' => $product_id,
          'sku' => $item_data['sku'],
          'type' => $item_data['type'],
          'error' => $result['error'],
          'source' => 'cron'
        ]);
      }
    }

    // Limpiar cola
    set_transient('list_viewed_product', [], HOUR_IN_SECONDS);
    stci_log('info', 'Cron de Pull con soporte variaciones: fin');
    return true;
  }
}

/**
 * NUEVO: Hook de cron protegido
 */
if (!function_exists('stci_cron_pull_inventory')) {
  function stci_cron_pull_inventory() {
    if (!stci_can_sync()) {
      // Desactivar cron si no hay licencia válida
      wp_clear_scheduled_hook('st_check_inventory_event');
      stci_log('cron_disabled', ['reason' => 'Sin licencia válida']);
      return;
    }
    
    st_syn_inventory();
  }
}

// Reemplazar el hook de cron existente
add_action('st_check_inventory_event', 'stci_cron_pull_inventory');

/**
 * Obtener TODOS los productos con SKU, incluyendo variaciones individuales
 */
if (!function_exists('stci_get_all_products_with_sku_including_variations')) {
    function stci_get_all_products_with_sku_including_variations() {
        $products_with_sku = [];
        
        // 1. Productos simples con SKU
        $simple_products = wc_get_products([
            'status' => 'publish',
            'type' => 'simple',
            'meta_query' => [
                ['key' => '_sku', 'value' => '', 'compare' => '!=']
            ],
            'limit' => -1
        ]);
        
        foreach ($simple_products as $product) {
            $sku = trim($product->get_sku());
            if (!empty($sku)) {
                $products_with_sku[] = [
                    'id' => $product->get_id(),
                    'sku' => $sku,
                    'type' => 'simple',
                    'name' => $product->get_name()
                ];
            }
        }
        
        // 2. Productos variables - verificar padre y variaciones
        $variable_products = wc_get_products([
            'status' => 'publish',
            'type' => 'variable',
            'limit' => -1
        ]);
        
        foreach ($variable_products as $variable_product) {
            // SKU del producto padre (si existe)
            $parent_sku = trim($variable_product->get_sku());
            if (!empty($parent_sku)) {
                $products_with_sku[] = [
                    'id' => $variable_product->get_id(),
                    'sku' => $parent_sku,
                    'type' => 'variable_parent',
                    'name' => $variable_product->get_name()
                ];
            }
            
            // SKUs de las variaciones individuales
            $variations = $variable_product->get_children();
            foreach ($variations as $variation_id) {
                $variation = wc_get_product($variation_id);
                if ($variation && $variation->get_status() === 'publish') {
                    $variation_sku = trim($variation->get_sku());
                    if (!empty($variation_sku)) {
                        $products_with_sku[] = [
                            'id' => $variation_id,
                            'sku' => $variation_sku,
                            'type' => 'variation',
                            'name' => $variation->get_name(),
                            'parent_id' => $variable_product->get_id()
                        ];
                    }
                }
            }
        }
        
        return $products_with_sku;
    }
}

/**
 * Sincronizar producto o variación específica (usa funciones existentes)
 */
if (!function_exists('stci_sync_product_or_variation')) {
    function stci_sync_product_or_variation($item) {
        $product_id = $item['id'];
        $sku = $item['sku'];
        $type = $item['type'];
        
        // Obtener el objeto producto/variación
        $product = wc_get_product($product_id);
        if (!$product) {
            return ['updated' => false, 'error' => 'Producto no encontrado en WooCommerce'];
        }
        
        // Buscar en Contífico usando las funciones existentes
        [$contifico_item, $error] = stci_fetch_product_item_by_sku($sku);
        if ($error) {
            return ['updated' => false, 'error' => $error['reason'] ?? 'Error al buscar en Contífico'];
        }
        
        // Resolver stock usando funciones existentes
        [$contifico_stock, $stock_error] = stci_resolve_stock_for_item($contifico_item);
        if ($stock_error) {
            return ['updated' => false, 'error' => $stock_error['reason'] ?? 'Error al obtener stock'];
        }
        
        // Obtener stock actual en WooCommerce
        $current_stock = (int) $product->get_stock_quantity();
        $new_stock = (int) $contifico_stock;
        
        // Actualizar si hay diferencia
        if ($current_stock !== $new_stock) {
            // Usar la función protegida existente
            stci_with_silent_push(function() use ($product, $new_stock) {
                $product->set_manage_stock(true);
                $product->set_stock_quantity($new_stock);
                $product->save();
            }, 60);
            
            return [
                'updated' => true,
                'old_stock' => $current_stock,
                'new_stock' => $new_stock,
                'sku' => $sku,
                'type' => $type,
                'name' => $item['name'] ?? ''
            ];
        }
        
        return [
            'updated' => false,
            'reason' => 'Stock ya sincronizado',
            'stock' => $current_stock,
            'sku' => $sku,
            'type' => $type
        ];
    }
}

/**
 * Pull completo mejorado que incluye variaciones
 */
if (!function_exists('stci_force_full_sync_with_variations')) {
    function stci_force_full_sync_with_variations() {
        // Verificar licencia y configuración
        if (!stci_can_sync()) {
            return [
                'processed' => 0,
                'updated' => 0,
                'errors' => 1,
                'error_message' => 'Sin licencia válida o configuración incompleta'
            ];
        }
        
        $start_time = time();
        
        $stats = [
            'processed' => 0,
            'updated' => 0,
            'errors' => 0,
            'simple' => 0,
            'variations' => 0,
            'variable_parents' => 0,
            'skipped' => 0,
            'start_time' => $start_time
        ];
        
        // Obtener todos los productos con SKU (incluyendo variaciones)
        $all_products = stci_get_all_products_with_sku_including_variations();
        
        stci_log('pull_variations_start', [
            'total_products' => count($all_products),
            'types_breakdown' => array_count_values(array_column($all_products, 'type'))
        ]);
        
        foreach ($all_products as $item) {
            $result = stci_sync_product_or_variation($item);
            
            $stats['processed']++;
            $stats[$item['type']]++;
            
            if ($result['updated']) {
                $stats['updated']++;
                stci_log('pull_success', [
                    'sku' => $item['sku'],
                    'type' => $item['type'],
                    'name' => $item['name'] ?? '',
                    'old_stock' => $result['old_stock'] ?? 0,
                    'new_stock' => $result['new_stock'] ?? 0
                ]);
            } elseif (isset($result['error'])) {
                $stats['errors']++;
                stci_log('pull_error', [
                    'sku' => $item['sku'],
                    'type' => $item['type'],
                    'name' => $item['name'] ?? '',
                    'error' => $result['error']
                ]);
            } else {
                $stats['skipped']++;
            }
            
            // Pausa para no saturar la API
            usleep(150000); // 0.15 segundos entre productos
            
            // Reportar progreso cada 25 productos
            if ($stats['processed'] % 25 === 0) {
                stci_log('pull_progress', [
                    'processed' => $stats['processed'],
                    'total' => count($all_products),
                    'updated' => $stats['updated'],
                    'errors' => $stats['errors'],
                    'percentage' => round(($stats['processed'] / count($all_products)) * 100, 1)
                ]);
            }
        }
        
        $stats['duration'] = time() - $start_time;
        stci_log('pull_variations_complete', $stats);
        
        return $stats;
    }
}

// ---------------------------------------------------------
// Eventos que alimentan la cola de Pull - PROTEGIDOS POR LICENCIA
// ---------------------------------------------------------

// 1) Visita a ficha de producto (frontend)
add_action('woocommerce_before_single_product', function() {
  global $product;
  if ($product && is_a($product, 'WC_Product')) {
    stci_enqueue_candidate($product->get_id());
    
    // NUEVO: Si es un producto variable, también encolar sus variaciones con SKU
    if ($product->get_type() === 'variable') {
      $variations = $product->get_children();
      foreach ($variations as $variation_id) {
        $variation = wc_get_product($variation_id);
        if ($variation && !empty($variation->get_sku()) && $variation->get_status() === 'publish') {
          stci_enqueue_candidate($variation_id);
          stci_log('enqueue_variation_from_parent', [
            'parent_id' => $product->get_id(),
            'variation_id' => $variation_id,
            'sku' => $variation->get_sku()
          ]);
        }
      }
    }
  }
}, 99);

// 2) Guardado de producto (admin)
add_action('save_post_product', function($post_id, $post, $update) {
  if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
  if (!current_user_can('manage_woocommerce')) return;
  stci_enqueue_candidate($post_id);
}, 10, 3);

// 3) Guardado de variación (admin)
add_action('woocommerce_save_product_variation', function($variation_id, $i) {
  stci_enqueue_candidate($variation_id);
}, 10, 2);

// 4) Al establecer stock manualmente en Woo
add_action('woocommerce_product_set_stock', function($product) {
  if ($product && is_a($product, 'WC_Product')) {
    stci_enqueue_candidate($product->get_id());
  }
});

// ==========================================================
// HOOKS ADICIONALES PARA VARIACIONES
// ==========================================================

/**
 * Helper para encolar variaciones en el sistema Pull/Push
 */
if (!function_exists('stci_enqueue_variation_stock_update')) {
    function stci_enqueue_variation_stock_update($variation_id, $qty = null) {
        $variation = wc_get_product($variation_id);
        if (!$variation || $variation->get_type() !== 'variation') {
            return false;
        }
        
        $sku = $variation->get_sku();
        if (empty($sku)) {
            stci_log('enqueue_skip_variation', [
                'variation_id' => $variation_id,
                'reason' => 'Sin SKU'
            ]);
            return false;
        }
        
        // Encolar para Pull
        stci_enqueue_candidate($variation_id);
        
        stci_log('enqueue_variation', [
            'variation_id' => $variation_id,
            'sku' => $sku,
            'qty' => $qty
        ]);
        
        return true;
    }
}

// 5) Hook específico para cambios de stock en variaciones
add_action('woocommerce_variation_set_stock', function($variation) {
    if ($variation && is_a($variation, 'WC_Product_Variation')) {
        stci_enqueue_variation_stock_update($variation->get_id());
    }
});

// 6) Hook para cuando se actualiza stock de variación manualmente
add_action('woocommerce_product_set_stock', function($product) {
    if ($product && is_a($product, 'WC_Product')) {
        // Ya existe para productos simples, agregar soporte para variaciones
        if ($product->get_type() === 'variation') {
            stci_enqueue_variation_stock_update($product->get_id());
        } else {
            stci_enqueue_candidate($product->get_id());
        }
    }
});

/**
 * Inicializar hooks para capturar cambios en variaciones (para futuro Push)
 */
function stci_init_variation_push_hooks() {
    // Solo si Push está habilitado
    $settings = stci_get_settings();
    if (!empty($settings['push']['enabled'])) {
        
        // Hook para cuando se reduce stock por órdenes (incluye variaciones)
        add_action('woocommerce_reduce_order_stock', 'stci_handle_order_stock_reduction', 10, 1);
    }
}

/**
 * Manejar reducción de stock por órdenes (incluye variaciones)
 */
function stci_handle_order_stock_reduction($order_id) {
    if (!stci_can_sync()) return;
    
    $order = wc_get_order($order_id);
    if (!$order) return;
    
    foreach ($order->get_items() as $item) {
        $product_id = $item->get_product_id();
        $variation_id = $item->get_variation_id();
        $quantity = $item->get_quantity();
        
        // Si es una variación, usar el variation_id
        $target_id = $variation_id > 0 ? $variation_id : $product_id;
        
        $product = wc_get_product($target_id);
        if ($product && !empty($product->get_sku())) {
            stci_log('order_stock_reduction', [
                'order_id' => $order_id,
                'product_id' => $target_id,
                'sku' => $product->get_sku(),
                'quantity' => $quantity,
                'type' => $variation_id > 0 ? 'variation' : 'simple'
            ]);
            
            // Encolar para sincronización
            if ($variation_id > 0) {
                stci_enqueue_variation_stock_update($target_id, $quantity);
            } else {
                stci_enqueue_candidate($target_id);
            }
        }
    }
}

// Inicializar hooks al cargar el plugin
add_action('init', 'stci_init_variation_push_hooks', 20);

// ---------------------------------------------------------
// NUEVO: Funciones helper para verificación de conexión protegidas
// ---------------------------------------------------------

/**
 * Wrapper para probar conexión - protegido por licencia
 */
if (!function_exists('stci_test_connection_protected')) {
  function stci_test_connection_protected() {
    if (class_exists('STCI_License') && !STCI_License::getInstance()->is_valid()) {
      return [
        'success' => false,
        'message' => 'Licencia requerida para probar conexión'
      ];
    }
    
    $api_key = stci_get_api_key();
    if (empty($api_key)) {
      return [
        'success' => false,
        'message' => 'API Key no configurada'
      ];
    }
    
    $response = stci_request('GET', 'sistema/api/v1/bodega/');
    
    if ($response['code'] >= 200 && $response['code'] < 300) {
      return [
        'success' => true,
        'message' => 'Conexión exitosa'
      ];
    }
    
    return [
      'success' => false,
      'message' => 'Error de conexión: ' . $response['code']
    ];
  }
}

/**
 * Wrapper para listar bodegas - protegido por licencia
 */
if (!function_exists('stci_list_warehouses_protected')) {
  function stci_list_warehouses_protected() {
    if (class_exists('STCI_License') && !STCI_License::getInstance()->is_valid()) {
      return [
        'success' => false,
        'message' => 'Licencia requerida para listar bodegas'
      ];
    }
    
    $response = stci_request('GET', 'sistema/api/v1/bodega/');
    
    if ($response['code'] >= 200 && $response['code'] < 300 && is_array($response['body'])) {
      return [
        'success' => true,
        'data' => $response['body']
      ];
    }
    
    return [
      'success' => false,
      'message' => 'Error al obtener bodegas: ' . $response['code']
    ];
  }
}

// ---------------------------------------------------------
// (Opcional) Schedules personalizados para cron (si no los define el Admin)
// El re-agendamiento se hace en la clase Admin; esto es un seguro de vida.
// ---------------------------------------------------------

add_filter('cron_schedules', function($s){
  $s['1min']  = ['interval' => 60,  'display' => __('Cada minuto','st-check-inventory')];
  $s['5min']  = ['interval' => 300, 'display' => __('Cada 5 minutos','st-check-inventory')];
  $s['15min'] = ['interval' => 900, 'display' => __('Cada 15 minutos','st-check-inventory')];
  return $s;
});

// Si no hay evento programado pero Pull está activado, agenda uno (failsafe)
// NUEVO: Solo si hay licencia válida
add_action('init', function(){
  if (!stci_can_sync()) {
    return;
  }
  
  $s = stci_get_settings();
  if (!empty($s['pull']['enabled']) && !wp_next_scheduled('st_check_inventory_event')) {
    $interval = in_array(($s['pull']['interval'] ?? '5min'), ['1min','5min','15min'], true) ? $s['pull']['interval'] : '5min';
    wp_schedule_event(time()+60, $interval, 'st_check_inventory_event');
    stci_log('cron_scheduled', ['interval' => $interval]);
  }

  // ==========================================================
// FUNCIONES HELPER ADICIONALES PARA VARIACIONES
// ==========================================================

/**
 * Obtener conteo rápido de productos con SKU por tipo
 */
if (!function_exists('stci_count_products_by_type')) {
    function stci_count_products_by_type() {
        if (!stci_can_sync()) {
            return [
                'total' => 0,
                'simple' => 0,
                'variable_parents' => 0,
                'variations' => 0,
                'error' => 'Sin licencia válida'
            ];
        }
        
        $all_products = stci_get_all_products_with_sku_including_variations();
        
        $breakdown = [
            'simple' => 0,
            'variable_parents' => 0,
            'variations' => 0
        ];
        
        foreach ($all_products as $product) {
            if (isset($breakdown[$product['type']])) {
                $breakdown[$product['type']]++;
            }
        }
        
        return [
            'total' => count($all_products),
            'breakdown' => $breakdown
        ];
    }
}

/**
 * Función mejorada para usar en lugar de st_syn_inventory cuando se requiera variaciones
 */
if (!function_exists('stci_pull_sync_with_variations_support')) {
    function stci_pull_sync_with_variations_support($product_ids = null) {
        if (!stci_can_sync()) {
            stci_log('pull_blocked_variations', ['reason' => 'Sin licencia válida o configuración incompleta']);
            return false;
        }

        if ($product_ids === null) {
            // Usar cola existente
            $list = get_transient('list_viewed_product') ?: [];
            $product_ids = array_values(array_unique(array_map('intval', $list)));
        }

        if (empty($product_ids)) {
            stci_log('pull_variations_empty', ['reason' => 'Sin productos para sincronizar']);
            return true;
        }

        stci_log('pull_variations_start', ['products_count' => count($product_ids)]);
        
        foreach ($product_ids as $product_id) {
            $product = wc_get_product($product_id);
            if (!$product) {
                stci_log('pull_skip', ['reason' => 'Producto no existe', 'product_id' => $product_id]);
                continue;
            }
            
            // Determinar tipo de producto
            $type = $product->get_type();
            $item_data = [
                'id' => $product_id,
                'sku' => $product->get_sku(),
                'type' => $type === 'variation' ? 'variation' : ($type === 'variable' ? 'variable_parent' : 'simple'),
                'name' => $product->get_name()
            ];
            
            if (empty($item_data['sku'])) {
                stci_log('pull_skip', ['reason' => 'SKU vacío', 'product_id' => $product_id, 'type' => $type]);
                continue;
            }
            
            // Usar la función de sincronización mejorada
            $result = stci_sync_product_or_variation($item_data);
            
            if ($result['updated']) {
                stci_log('pull_success_variation', [
                    'product_id' => $product_id,
                    'sku' => $item_data['sku'],
                    'type' => $item_data['type'],
                    'old_stock' => $result['old_stock'],
                    'new_stock' => $result['new_stock']
                ]);
            } elseif (isset($result['error'])) {
                stci_log('pull_error_variation', [
                    'product_id' => $product_id,
                    'sku' => $item_data['sku'],
                    'type' => $item_data['type'],
                    'error' => $result['error']
                ]);
            }
        }
        
        // Limpiar cola si se usó
        if ($product_ids === null) {
            set_transient('list_viewed_product', [], HOUR_IN_SECONDS);
        }
        
        stci_log('pull_variations_complete', ['processed' => count($product_ids)]);
        return true;
    }
}

});