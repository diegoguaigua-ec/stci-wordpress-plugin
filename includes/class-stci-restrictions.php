<?php
if (!defined('ABSPATH')) exit;

/**
 * Control de acceso a funcionalidades basado en licencia
 */
class STCI_Restrictions {
    
    public static function init() {
        add_action('admin_init', [__CLASS__, 'check_license_access']);
        add_action('wp_ajax_stci_test_connection', [__CLASS__, 'validate_ajax_access'], 1);
        add_action('wp_ajax_stci_list_warehouses', [__CLASS__, 'validate_ajax_access'], 1);
        add_action('wp_ajax_stci_force_pull', [__CLASS__, 'validate_ajax_access'], 1);
        add_action('wp_ajax_stci_test_push', [__CLASS__, 'validate_ajax_access'], 1);
    }
    
    /**
     * Verificar acceso en páginas de admin
     */
    public static function check_license_access() {
        if (!is_admin()) return;
        
        $screen = get_current_screen();
        if (!$screen || $screen->id !== 'toplevel_page_stci') return;
        
        // Permitir acceso a pestaña de licencia
        if (isset($_GET['tab']) && $_GET['tab'] === 'license') return;
        
        // Sin licencia válida, redirigir a pestaña de licencia
        if (!STCI_License::getInstance()->is_valid()) {
            wp_redirect(admin_url('admin.php?page=stci&tab=license&error=no_license'));
            exit;
        }
    }
    
    /**
     * Validar acceso en llamadas AJAX
     */
    public static function validate_ajax_access() {
        if (class_exists('STCI_License') && !STCI_License::getInstance()->is_valid()) {
            wp_send_json_error([
                'message' => 'Funcionalidad requiere licencia válida',
                'code' => 'NO_LICENSE'
            ], 403);
        }
    }
    
    /**
     * Verificar si una funcionalidad específica está disponible
     */
    public static function can_access($feature) {
        // Con el modelo de licencia única, todo o nada
        return STCI_License::getInstance()->is_valid();
    }
    
    /**
     * Mostrar mensaje de restricción
     */
    public static function show_restriction_notice($feature) {
        echo '<div class="notice notice-warning">';
        echo '<p><strong>Licencia Requerida:</strong> Esta funcionalidad requiere una licencia válida. ';
        echo '<a href="' . admin_url('admin.php?page=stci&tab=license') . '">Activar licencia</a></p>';
        echo '</div>';
    }
    
    /**
     * Obtener URL de pestaña de licencias
     */
    public static function get_license_url() {
        return admin_url('admin.php?page=stci&tab=license');
    }
}

// Inicializar restricciones
STCI_Restrictions::init();