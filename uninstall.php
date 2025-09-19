<?php
/**
 * Se ejecuta cuando el plugin se desinstala completamente
 */

// Si este archivo es llamado directamente, abortar
if (!defined('WP_UNINSTALL_PLUGIN')) {
    die;
}

/**
 * Función de limpieza completa en desinstalación
 */
function stci_uninstall_cleanup() {
    // Limpiar datos de licencia
    delete_option('stci_license_data');
    
    // Limpiar configuraciones del plugin
    delete_option('stci_settings');
    
    // Limpiar cron jobs
    wp_clear_scheduled_hook('st_check_inventory_event');
    
    // Limpiar transients del plugin
    delete_transient('list_viewed_product');
    delete_transient('stci_silent_stock_update');
    
    // Limpiar otras opciones del plugin que puedas tener
    delete_option('st_check_inventory_settings'); // Si tienes opciones antiguas
    
    // Limpiar tablas personalizadas si las tienes (ejemplo para Push)
    global $wpdb;
    
    // Ejemplo para tablas de Push (crear solo si implementas Push)
    /*
    $table_queue = $wpdb->prefix . 'stci_push_queue';
    $table_logs = $wpdb->prefix . 'stci_logs';
    
    $wpdb->query("DROP TABLE IF EXISTS {$table_queue}");
    $wpdb->query("DROP TABLE IF EXISTS {$table_logs}");
    */
    
    // Log de desinstalación
    error_log('STCI: Plugin completamente desinstalado y limpiado');
}

// Ejecutar limpieza
stci_uninstall_cleanup();