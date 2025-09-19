<?php
if (!defined('ABSPATH')) exit;

if (!class_exists('STCI_Push')) {

class STCI_Push {

  const TABLE_QUEUE = 'stci_queue';
  const TABLE_LOG   = 'stci_queue_logs';
  const EVENT_HOOK  = 'stci_push_worker_event';

  /** Crear/actualizar tablas cola+logs */
  public static function install() {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $charset = $wpdb->get_charset_collate();

    $q = $wpdb->prefix . self::TABLE_QUEUE;
    $l = $wpdb->prefix . self::TABLE_LOG;

    // Incluimos columnas para metadatos de descripción
    $sql_queue = "CREATE TABLE {$q} (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME NULL,
      status VARCHAR(16) NOT NULL DEFAULT 'pending',         -- pending|sending|sent|failed
      attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
      next_attempt_at DATETIME NULL,
      type VARCHAR(3) NOT NULL,                              -- ING|EGR
      sku VARCHAR(200) NOT NULL,
      qty DECIMAL(18,6) NOT NULL,
      bodega_id VARCHAR(32) NOT NULL,
      source VARCHAR(16) NOT NULL,                           -- order|manual|restock
      source_ref VARCHAR(64) NULL,                           -- p.ej. order:1234
      product_name TEXT NULL,
      sku_humano VARCHAR(255) NULL,                          -- ej. SLILI25 AZU.T10
      before_qty DECIMAL(18,6) NULL,
      after_qty DECIMAL(18,6) NULL,
      payload LONGTEXT NULL,                                 -- JSON enviado
      error_last TEXT NULL,
      UNIQUE KEY uq_source (source, source_ref, sku, type),
      PRIMARY KEY (id),
      KEY idx_status (status),
      KEY idx_next (next_attempt_at),
      KEY idx_bodega (bodega_id)
    ) $charset;";

    $sql_log = "CREATE TABLE {$l} (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      queue_id BIGINT UNSIGNED NOT NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      level VARCHAR(16) NOT NULL,                             -- info|warning|error
      message TEXT NOT NULL,
      context LONGTEXT NULL,
      PRIMARY KEY (id),
      KEY idx_q (queue_id)
    ) $charset;";

    dbDelta($sql_queue);
    dbDelta($sql_log);
  }

  /** Programa cron del worker si Push está activado */
  public static function ensure_cron() {
    if (!function_exists('stci_get_settings')) return;
    $s = stci_get_settings();
    if (empty($s['push']['enabled'])) return;

    // Reutilizamos el schedule más frecuente disponible
    if (!wp_next_scheduled(self::EVENT_HOOK)) {
      wp_schedule_event(time()+60, '1min', self::EVENT_HOOK);
    }
  }

  // ========= Hooks Woo =========

  /** Venta: reduce stock → EGR */
  public static function on_reduce_order_stock($order) {
    if (function_exists('stci_push_is_silenced') && stci_push_is_silenced()) return;

    if (is_numeric($order)) { $order = wc_get_order($order); }
    if (!$order instanceof WC_Order) return;

    $bodega = function_exists('stci_get_primary_warehouse') ? stci_get_primary_warehouse() : '';
    if (!$bodega) { self::log_wc('error', 'Push EGR: missing bodega_id'); return; }

    $rows = [];
    foreach ($order->get_items() as $item) {
      $product = $item->get_product();
      if (!$product) continue;

      $sku = (string)$product->get_sku();
      if ($sku === '') continue;

      $qty = floatval($item->get_quantity());
      if ($qty <= 0) continue;

      // El hook se dispara DESPUÉS de reducir stock: after = stock actual
      $after = is_null($product->get_stock_quantity()) ? null : (float)$product->get_stock_quantity();
      $before = is_null($after) ? null : $after + $qty;

      $rows[] = [
        'sku'         => $sku,
        'qty'         => $qty,
        'bodega_id'   => $bodega,
        'product_name'=> $product->get_name(),
        'sku_humano'  => $sku, // si tienes un "código legible", colócalo aquí
        'before_qty'  => $before,
        'after_qty'   => $after,
      ];
    }
    if ($rows) {
      self::enqueue($rows, 'EGR', 'order', 'order:'.$order->get_id());
    }
  }

  /** Reposición: restore stock → ING */
  public static function on_restore_order_stock($order) {
    if (function_exists('stci_push_is_silenced') && stci_push_is_silenced()) return;

    if (is_numeric($order)) { $order = wc_get_order($order); }
    if (!$order instanceof WC_Order) return;

    $bodega = function_exists('stci_get_primary_warehouse') ? stci_get_primary_warehouse() : '';
    if (!$bodega) { self::log_wc('error', 'Push ING: missing bodega_id'); return; }

    $rows = [];
    foreach ($order->get_items() as $item) {
      $product = $item->get_product();
      if (!$product) continue;

      $sku = (string)$product->get_sku();
      if ($sku === '') continue;

      $qty = floatval($item->get_quantity());
      if ($qty <= 0) continue;

      // El hook se dispara DESPUÉS de reponer stock: after = stock actual
      $after  = is_null($product->get_stock_quantity()) ? null : (float)$product->get_stock_quantity();
      $before = is_null($after) ? null : $after - $qty;

      $rows[] = [
        'sku'         => $sku,
        'qty'         => $qty,
        'bodega_id'   => $bodega,
        'product_name'=> $product->get_name(),
        'sku_humano'  => $sku,
        'before_qty'  => $before,
        'after_qty'   => $after,
      ];
    }
    if ($rows) {
      self::enqueue($rows, 'ING', 'restock', 'order:'.$order->get_id());
    }
  }

  // (Opcional) Si tu flujo de cancelación no ejecuta restore, puedes enganchar aquí:
  public static function on_order_cancelled($order_id) {
    // En muchos sitios Woo ya hace restore → disparará on_restore_order_stock.
    // Si en tu flujo NO restaura, aquí podrías calcular cantidades y llamar self::enqueue(..., 'ING', ...)
  }

  // ========= Cola / Worker =========

  /** Encola filas (consolida por SKU y bodega para no duplicar, pero conserva metadatos para la descripción) */
  public static function enqueue(array $rows, string $type, string $source, ?string $source_ref=null) {
    global $wpdb;
    $table = $wpdb->prefix . self::TABLE_QUEUE;
    $now   = current_time('mysql');

    foreach ($rows as $r) {
      $sku = trim((string)($r['sku'] ?? ''));
      $qty = (float)($r['qty'] ?? 0);
      $bod = trim((string)($r['bodega_id'] ?? ''));
      if ($sku === '' || $qty <= 0 || $bod === '') continue;

      // Idempotencia simple por (source, ref, sku, type)
      if ($source_ref) {
        $exists = $wpdb->get_var($wpdb->prepare(
          "SELECT id FROM {$table} WHERE source=%s AND source_ref=%s AND sku=%s AND type=%s LIMIT 1",
          $source, $source_ref, $sku, $type
        ));
        if ($exists) continue;
      }

      $wpdb->insert($table, [
        'created_at'   => $now,
        'status'       => 'pending',
        'attempts'     => 0,
        'next_attempt_at'=> $now,
        'type'         => $type,
        'sku'          => $sku,
        'qty'          => $qty,
        'bodega_id'    => $bod,
        'source'       => $source,
        'source_ref'   => $source_ref,
        'product_name' => isset($r['product_name']) ? (string)$r['product_name'] : null,
        'sku_humano'   => isset($r['sku_humano']) ? (string)$r['sku_humano'] : $sku,
        'before_qty'   => isset($r['before_qty']) ? (string)$r['before_qty'] : null,
        'after_qty'    => isset($r['after_qty']) ? (string)$r['after_qty'] : null,
        'payload'      => null,
        'error_last'   => null,
      ], [
        '%s','%s','%d','%s','%s','%s','%f','%s','%s','%s','%s','%s','%s','%s','%s','%s'
      ]);
    }
  }

  /** Cron worker */
  public static function worker() {
    if (!function_exists('stci_get_settings')) return;
    $s = stci_get_settings();
    if (empty($s['push']['enabled'])) return;

    $batch = max(1, (int)($s['push']['batch_size'] ?? 20)); // prudente
    $maxRetries = max(0, (int)($s['push']['retries'] ?? 3));

    $rows = self::claim_batch($batch);
    if (!$rows) return;

    // Agrupa por bodega + tipo
    $groups = [];
    foreach ($rows as $r) {
      $gk = $r->bodega_id.'|'.$r->type;
      $groups[$gk][] = $r;
    }

    foreach ($groups as $gk => $items) {
      [$bodega, $type] = explode('|', $gk, 2);
      self::send_group($bodega, $type, $items, $maxRetries);
      // Protección extra contra ráfagas (descomentar si necesitas más margen):
      // sleep(1);
    }
  }

  /** Reclama lote y marca sending */
  private static function claim_batch(int $limit) {
    global $wpdb;
    $table = $wpdb->prefix . self::TABLE_QUEUE;
    $now   = current_time('mysql');

    $candidates = $wpdb->get_results($wpdb->prepare(
      "SELECT * FROM {$table}
       WHERE status='pending' AND (next_attempt_at IS NULL OR next_attempt_at <= %s)
       ORDER BY id ASC
       LIMIT %d",
      $now, $limit
    ));
    if (!$candidates) return [];

    $ids = implode(',', array_map('intval', wp_list_pluck($candidates, 'id')));
    $wpdb->query("UPDATE {$table} SET status='sending', updated_at='{$now}' WHERE id IN ({$ids})");

    return $candidates;
  }

  /** Envía un grupo (misma bodega+tipo) en 1 movimiento a Contífico */
  private static function send_group(string $bodega_id, string $type, array $items, int $maxRetries) {

    // 1) Consolidar qty por SKU y a la vez mantener metadatos para la descripción
    $bySku = [];
    foreach ($items as $r) {
      $key = $r->sku;
      if (!isset($bySku[$key])) {
        $bySku[$key] = [
          'qty'  => 0.0,
          'meta' => $r, // guardamos el primer registro para nombre / before / after
        ];
      }
      $bySku[$key]['qty'] += (float)$r->qty;
    }

    // 2) Resolver producto_id por SKU
    $detalles = [];
    $desc_parts = [];
    foreach ($bySku as $sku => $pack) {
      $qty   = $pack['qty'];
      $meta  = $pack['meta'];

      [$prod, $err] = function_exists('stci_fetch_product_item_by_sku')
        ? stci_fetch_product_item_by_sku($sku)
        : [null, ['reason'=>'helper_missing']];

      if (!$prod || empty($prod['id'])) {
        self::fail_items($items, "Producto no encontrado en Contífico (sku={$sku})", $maxRetries);
        return false;
      }

      $det = [
        'producto_id' => $prod['id'],
        'cantidad'    => (string)$qty,
      ];
      
      // SOLO para ING el precio es obligatorio según documentación
      if ($type === 'ING') {
        // Determinar precio en orden de prioridad
        $precio = '0.0'; // fallback
        
        // 1. PVP del producto en Contífico
        if (isset($prod['pvp1']) && (float)$prod['pvp1'] > 0) {
          $precio = (string)$prod['pvp1'];
        }
        // 2. Costo promedio del producto  
        elseif (isset($prod['costo_promedio']) && (float)$prod['costo_promedio'] > 0) {
          $precio = (string)$prod['costo_promedio'];
        }
        // 3. Si viene de WooCommerce, podríamos obtener el precio real de la orden
        // (esto requeriría modificar la estructura para pasar el precio desde el hook)
        
        $det['precio'] = $precio;
      }
      // Para EGR no se incluye precio (no es necesario)
      
      $detalles[] = $det;

      // Descripción por ítem: "Nombre — (SKU) before→after"
      $name = $meta->product_name ?: $sku;
      $sku_hum = $meta->sku_humano ?: $sku;
      $before = isset($meta->before_qty) ? (string)(float)$meta->before_qty : '?';
      $after  = isset($meta->after_qty)  ? (string)(float)$meta->after_qty  : '?';
      $desc_parts[] = "{$name} — ({$sku_hum}) {$before}→{$after}";
    }

    // 3) Descripción global
    $prefix = ($type === 'EGR')
      ? 'Niveles de inventario reducidos: '
      : 'Niveles de inventario repuestos: ';
    $descripcion = $prefix . implode(', ', $desc_parts);

    // 4) Cuerpo de la petición (campos mínimos requeridos)
    $body = [
      'tipo'        => $type,              // ING | EGR (obligatorio)
      'fecha'       => date_i18n('d/m/Y'), // obligatorio
      'bodega_id'   => $bodega_id,         // obligatorio
      'detalles'    => $detalles,          // obligatorio
      'descripcion' => $descripcion,       // obligatorio
    ];
    
    // pos solo es obligatorio para TRA, opcional para ING/EGR
    // No lo incluimos para mantener simplicidad

    // 5) Llamada a API (header Authorization con API Key)
    $res = function_exists('stci_request')
      ? stci_request('POST', 'sistema/api/v1/movimiento-inventario/', [], $body)
      : ['code'=>500,'raw'=>'helper_missing'];

    if ($res['code'] >= 200 && $res['code'] < 300) {
      self::mark_sent($items, wp_json_encode($body));
      return true;
    }

    $desc = 'HTTP ' . $res['code'];
    if (!empty($res['raw'])) $desc .= ' ' . wp_json_encode($res['raw']);
    self::retry_items($items, $desc, $maxRetries);
    return false;
  }

  /** Marca enviados */
private static function mark_sent(array $items, $payload_json) {
  global $wpdb;
  $table = $wpdb->prefix . self::TABLE_QUEUE;
  $log   = $wpdb->prefix . self::TABLE_LOG;
  $now   = current_time('mysql');
  $ids   = implode(',', array_map(function($r){ return intval($r->id); }, $items));

  $wpdb->query("UPDATE {$table}
                SET status='sent', updated_at='{$now}', error_last=NULL, payload=" . $wpdb->prepare('%s', $payload_json) . "
                WHERE id IN ({$ids})");

  foreach ($items as $r) {
    $wpdb->insert($log, [
      'queue_id' => $r->id,
      'level'    => 'info',
      'message'  => 'sent',
      'context'  => $payload_json,
    ], ['%d','%s','%s','%s']);
  }
  
  // NUEVO: Programar Pull de verificación
  self::schedule_verification_pull($items);
  
  if (function_exists('stci_log')) stci_log('push_sent', ['count'=>count($items)]);
}

/** Programa Pull de verificación para los productos enviados */
private static function schedule_verification_pull(array $items) {
  if (!function_exists('stci_get_settings') || !function_exists('stci_enqueue_candidate')) return;
  
  $settings = stci_get_settings();
  
  // Solo si la verificación está habilitada
  if (empty($settings['push']['verify_with_pull'])) return;
  
  // Delay configurable (default: 30 segundos para que Contífico procese)
  $delay = max(10, (int)($settings['push']['verify_delay'] ?? 30));
  
  // Agrupar product_ids únicos
  $product_ids = [];
  foreach ($items as $item) {
    if (!empty($item->sku)) {
      // Buscar product_id en WooCommerce por SKU
      global $wpdb;
      $product_id = $wpdb->get_var($wpdb->prepare(
        "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_sku' AND meta_value=%s LIMIT 1",
        $item->sku
      ));
      if ($product_id) {
        $product_ids[] = (int)$product_id;
      }
    }
  }
  
  if (empty($product_ids)) return;
  
  // Programar Pull con delay usando cron único
  $hook_name = 'stci_verification_pull';
  $timestamp = time() + $delay;
  
  // Evitar duplicados
  $scheduled_args = wp_get_scheduled_event($hook_name, [$product_ids]);
  if (!$scheduled_args) {
    wp_schedule_single_event($timestamp, $hook_name, [$product_ids]);
    
    if (function_exists('stci_log')) {
      stci_log('verification_pull_scheduled', [
        'product_ids' => $product_ids,
        'delay_seconds' => $delay,
        'scheduled_at' => date('Y-m-d H:i:s', $timestamp)
      ]);
    }
  }
}

/** Ejecuta Pull de verificación (hook del cron) */
public static function execute_verification_pull($product_ids) {
  if (!function_exists('stci_pull_sync_one')) return;
  
  if (function_exists('stci_log')) {
    stci_log('verification_pull_start', ['product_ids' => $product_ids]);
  }
  
  // Silenciar Push durante la verificación para evitar loops
  if (function_exists('stci_push_silence_begin')) {
    stci_push_silence_begin(120); // 2 minutos de silencio
  }
  
  try {
    foreach ($product_ids as $product_id) {
      stci_pull_sync_one((int)$product_id);
      // Pausa pequeña entre productos
      usleep(500000); // 0.5 segundos
    }
  } finally {
    if (function_exists('stci_push_silence_end')) {
      stci_push_silence_end();
    }
  }
  
  if (function_exists('stci_log')) {
    stci_log('verification_pull_completed', ['product_ids' => $product_ids]);
  }
}

  /** Reintentos con backoff */
  private static function retry_items(array $items, string $reason, int $maxRetries) {
    global $wpdb;
    $table = $wpdb->prefix . self::TABLE_QUEUE;
    $log   = $wpdb->prefix . self::TABLE_LOG;
    $nowTs = current_time('timestamp');

    foreach ($items as $r) {
      $attempts = intval($r->attempts) + 1;
      $when = $nowTs + self::backoff_seconds($attempts);
      $status = ($attempts > $maxRetries) ? 'failed' : 'pending';

      $wpdb->update($table, [
        'status'          => $status,
        'attempts'        => $attempts,
        'next_attempt_at' => date_i18n('Y-m-d H:i:s', $when),
        'updated_at'      => date_i18n('Y-m-d H:i:s', $nowTs),
        'error_last'      => $reason,
      ], ['id'=>$r->id], ['%s','%d','%s','%s','%s'], ['%d']);

      $wpdb->insert($log, [
        'queue_id' => $r->id,
        'level'    => ($status==='failed'?'error':'warning'),
        'message'  => $status==='failed' ? 'failed' : 'retry',
        'context'  => $reason,
      ], ['%d','%s','%s','%s']);
    }

    if (function_exists('stci_log')) stci_log('push_retry', [
      'reason'=>$reason, 'count'=>count($items)
    ]);
  }

  private static function fail_items(array $items, string $reason, int $maxRetries) {
    // marca failed inmediato
    self::retry_items($items, $reason, 0);
  }

  private static function backoff_seconds(int $attempt) {
    // prudente
    return match(true) {
      $attempt <= 1 => 60,     // 1 min
      $attempt === 2 => 300,   // 5 min
      $attempt === 3 => 900,   // 15 min
      $attempt === 4 => 3600,  // 60 min
      default => 7200,         // 120 min
    };
  }

  /** Logging */
  private static function log_wc($level, $msg, $ctx=[]) {
    if (function_exists('wc_get_logger')) {
      wc_get_logger()->{$level}($msg . ( $ctx ? ' ' . wp_json_encode($ctx) : '' ), ['source'=>'stci']);
    } else {
      error_log("[STCI][$level] {$msg}");
    }
  }
}

// ====== Bootstrap: registra hooks ======
add_action('plugins_loaded', function(){
  // IMPORTANTE: Verificar que Push esté habilitado antes de registrar hooks
  if (!function_exists('stci_get_settings')) return;
  
  $settings = stci_get_settings();
  
  // Siempre registrar el worker (el worker interno verifica si Push está activo)
  add_action(STCI_Push::EVENT_HOOK, [STCI_Push::class, 'worker']);
  
  // NUEVO: Registrar hook de verificación Pull
  add_action('stci_verification_pull', [STCI_Push::class, 'execute_verification_pull'], 10, 1);

  // Solo registrar hooks de WooCommerce si Push está habilitado
  if (!empty($settings['push']['enabled'])) {
    // Hooks principales de WooCommerce
    add_action('woocommerce_reduce_order_stock',   [STCI_Push::class, 'on_reduce_order_stock'], 10, 1);
    add_action('woocommerce_restore_order_stock',  [STCI_Push::class, 'on_restore_order_stock'], 10, 1);
    
    // Hook opcional para cancelaciones
    add_action('woocommerce_order_status_cancelled', [STCI_Push::class, 'on_order_cancelled'], 10, 1);
    
    // Hooks adicionales para asegurar que el stock se reduce/restaura
    add_action('woocommerce_order_status_processing', function($order_id){
        if (function_exists('wc_maybe_reduce_stock_levels')) {
            wc_maybe_reduce_stock_levels($order_id);
        }
    }, 9); // Prioridad 9 para ejecutar antes que el hook del Push
    
    add_action('woocommerce_order_status_completed', function($order_id){
        if (function_exists('wc_maybe_reduce_stock_levels')) {
            wc_maybe_reduce_stock_levels($order_id);
        }
    }, 9);
    
    // Para cancelaciones desde el admin
    add_action('woocommerce_order_status_cancelled', function($order_id){
        if (function_exists('wc_maybe_increase_stock_levels')) {
            wc_maybe_increase_stock_levels($order_id);
        }
    }, 9);
  }
});

// Hook para re-registrar cuando se actualiza la configuración
add_action('updated_option_stci_settings', function($old_value, $value, $option) {
  // Re-registrar hooks si Push se acaba de habilitar
  if (empty($old_value['push']['enabled']) && !empty($value['push']['enabled'])) {
    // Aquí podrías forzar el re-registro, pero WordPress ya maneja esto bien
    // con plugins_loaded en la próxima carga de página
  }
}, 10, 3);

}
