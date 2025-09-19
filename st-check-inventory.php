<?php
/*
Plugin Name: Sync Contífico Integration (STCI)
Plugin URI:  https://tusitio.example
Description: Sincroniza inventario entre WooCommerce y Contífico (Pull y Push).
Version:     1.0.0
Author:      G4 E-Commerce
Author URI:  https://tusitio.example
Text Domain: st-check-inventory
Domain Path: /languages
Requires PHP: 7.4
Requires at least: 6.0
*/

if ( ! defined('ABSPATH') ) exit;

// ====== Constantes básicas ======
if ( ! defined('ST_CHECK_INVENTORY_VERSION') ) define('ST_CHECK_INVENTORY_VERSION', '1.0.0');
if ( ! defined('PLUGIN_FILE') ) define('PLUGIN_FILE', __FILE__);
if ( ! defined('BASE_URL') ) define('BASE_URL', 'https://api.contifico.com/');

// NUEVO: Definir la versión del plugin para el sistema de licencias
if (!defined('STCI_VERSION')) {
    define('STCI_VERSION', ST_CHECK_INVENTORY_VERSION);
}

// Ya no usamos credenciales hardcodeadas:
// if ( ! defined('API_KEY') )   define('API_KEY',   '');
// if ( ! defined('API_TOKEN') ) define('API_TOKEN', '');

// ====== Cargas del plugin ======
require_once plugin_dir_path(__FILE__) . 'includes/function.php';
require_once plugin_dir_path(__FILE__) . 'admin/class-st-check-inventory-admin.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-stci-push.php';

// NUEVO: Incluir sistema de licencias
require_once plugin_dir_path(__FILE__) . 'includes/class-stci-license.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-stci-restrictions.php';
require_once plugin_dir_path(__FILE__) . 'admin/class-stci-license-admin.php';

// ====== Instanciar la UI de Admin (una vez) ======
add_action('plugins_loaded', function () {
    // NUEVO: Inicializar el sistema de licencias
    if (class_exists('STCI_License')) {
        STCI_License::getInstance();
    }
    
    // Inicializar restricciones
    if (class_exists('STCI_Restrictions')) {
        STCI_Restrictions::init();
    }
    
    if ( is_admin() && class_exists('St_Check_Inventory_Admin') ) {
        // Evitar múltiples instancias
        if ( ! isset($GLOBALS['stci_admin_instance']) ) {
            $GLOBALS['stci_admin_instance'] = new St_Check_Inventory_Admin('st-check-inventory', ST_CHECK_INVENTORY_VERSION);
        }
    }
}, 10);

// ====== Hooks de activación/desactivación ======
register_activation_hook(__FILE__, function () {
    // Asegurar que las clases estén cargadas
    require_once plugin_dir_path(__FILE__) . 'includes/class-stci-push.php';
    
    if (class_exists('STCI_Push')) {
        STCI_Push::install();
        STCI_Push::ensure_cron();
    }
    
    // NUEVO: No programar cron automáticamente en activación
    // El cron se programará solo si hay licencia válida y Pull está habilitado
    
    // Log para confirmar activación
    error_log('STCI Plugin activated - tables created');
    
    // NUEVO: Log de activación con sistema de licencias
    if (function_exists('stci_log')) {
        stci_log('plugin_activated', ['version' => STCI_VERSION]);
    }
});

register_deactivation_hook(__FILE__, function () {
    // Limpia cron Pull y Push
    wp_clear_scheduled_hook('st_check_inventory_event');
    if (class_exists('STCI_Push')) {
        wp_clear_scheduled_hook(STCI_Push::EVENT_HOOK);
    }
    
    // NUEVO: Log de desactivación
    if (function_exists('stci_log')) {
        stci_log('plugin_deactivated', []);
    }
});

// Failsafe de cron al iniciar (si está activo en settings)
// NUEVO: Solo si hay licencia válida
add_action('init', function(){
    // Verificar licencia antes de asegurar cron
    if (function_exists('stci_can_sync') && !stci_can_sync()) {
        return;
    }
    
    if (class_exists('STCI_Push')) {
        STCI_Push::ensure_cron();
    }
});

// NUEVO: Verificar compatibilidad y mostrar avisos si es necesario
add_action('admin_notices', function() {
    // Verificar que WooCommerce esté activo
    if (!class_exists('WooCommerce')) {
        echo '<div class="notice notice-error"><p>';
        echo '<strong>Sync Contífico:</strong> Este plugin requiere WooCommerce para funcionar.';
        echo '</p></div>';
        return;
    }
    
    // Verificar versión de PHP
    if (version_compare(PHP_VERSION, '7.4', '<')) {
        echo '<div class="notice notice-warning"><p>';
        echo '<strong>Sync Contífico:</strong> Se recomienda PHP 7.4 o superior para un mejor rendimiento.';
        echo '</p></div>';
    }
    
    // Mostrar aviso si no hay licencia (solo en la página del plugin)
    $screen = get_current_screen();
    if ($screen && $screen->id === 'toplevel_page_stci') {
        if (class_exists('STCI_License') && !STCI_License::getInstance()->is_valid()) {
            echo '<div class="notice notice-info"><p>';
            echo '<strong>Sync Contífico:</strong> ';
            echo '<a href="' . admin_url('admin.php?page=stci&tab=license') . '">Activa tu licencia</a> para acceder a todas las funcionalidades.';
            echo '</p></div>';
        }
    }
});

// NUEVO: Hook de desinstalación (se ejecuta desde uninstall.php)
register_uninstall_hook(__FILE__, 'stci_uninstall_cleanup');

/**
 * NUEVO: Función de limpieza en desinstalación
 */
function stci_uninstall_cleanup() {
    // Limpiar datos de licencia
    delete_option('stci_license_data');
    
    // Limpiar configuraciones
    delete_option('stci_settings');
    
    // Limpiar cron jobs
    wp_clear_scheduled_hook('st_check_inventory_event');
    if (class_exists('STCI_Push')) {
        wp_clear_scheduled_hook(STCI_Push::EVENT_HOOK);
    }
    
    // Limpiar transients
    delete_transient('list_viewed_product');
    delete_transient('stci_silent_stock_update');
    
    // Limpiar otras opciones del plugin si las tienes
    delete_option('st_check_inventory_settings'); // Si tienes opciones antiguas
    
    // Log de desinstalación
    error_log('STCI: Plugin completamente desinstalado');
}