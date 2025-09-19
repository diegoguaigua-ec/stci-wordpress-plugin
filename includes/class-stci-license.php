<?php
if (!defined('ABSPATH')) exit;

/**
 * Manager principal del sistema de licencias STCI
 */
class STCI_License {
    
    const OPTION_NAME = 'stci_license_data';
    const SERVER_URL = 'https://stci-license-server.onrender.com/api/';
    const CHECK_INTERVAL = DAY_IN_SECONDS; // 24 horas
    
    private static $instance = null;
    private $license_data = null;
    
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        $this->license_data = get_option(self::OPTION_NAME, []);
        add_action('init', [$this, 'maybe_check_license']);
    }
    
    /**
     * Verifica si hay una licencia válida
     */
    public function is_valid() {
        $data = $this->get_license_data();
        
        // Sin datos de licencia
        if (empty($data['license_key']) || empty($data['domain'])) {
            return false;
        }
        
        // Licencia marcada como inválida
        if (isset($data['valid']) && !$data['valid']) {
            return false;
        }
        
        // Si hace más de 48h que no valida, considerar inválida
        $last_check = $data['last_check'] ?? 0;
        if ((time() - $last_check) > (self::CHECK_INTERVAL * 2)) {
            return false;
        }
        
        return true;
    }
    
    /**
     * Activar licencia
     */
    public function activate($license_key, $domain = null) {
        if (!$domain) {
            $domain = $this->get_current_domain();
        }
        
        $response = $this->api_request('activate', [
            'license_key' => sanitize_text_field($license_key),
            'domain' => sanitize_text_field($domain),
            'plugin_version' => defined('STCI_VERSION') ? STCI_VERSION : '1.0.0'
        ]);
        
        if ($response && $response['success']) {
            $this->save_license_data([
                'license_key' => $license_key,
                'domain' => $domain,
                'valid' => true,
                'activated_at' => current_time('mysql'),
                'last_check' => time()
            ]);
            
            return ['success' => true, 'message' => 'Licencia activada correctamente'];
        }
        
        return [
            'success' => false, 
            'message' => $response['message'] ?? 'Error al activar licencia'
        ];
    }
    
    /**
     * Desactivar licencia
     */
    public function deactivate() {
        $data = $this->get_license_data();
        
        if (!empty($data['license_key'])) {
            $this->api_request('deactivate', [
                'license_key' => $data['license_key'],
                'domain' => $data['domain'] ?? $this->get_current_domain()
            ]);
        }
        
        delete_option(self::OPTION_NAME);
        $this->license_data = [];
        
        return ['success' => true, 'message' => 'Licencia desactivada'];
    }
    
    /**
     * Verificación periódica automática
     */
    public function maybe_check_license() {
        $data = $this->get_license_data();
        
        if (empty($data['license_key'])) {
            return;
        }
        
        $last_check = $data['last_check'] ?? 0;
        if ((time() - $last_check) < self::CHECK_INTERVAL) {
            return; // Aún no toca verificar
        }
        
        $this->validate_license();
    }
    
    /**
     * Validar licencia con el servidor
     */
    public function validate_license() {
        $data = $this->get_license_data();
        
        if (empty($data['license_key'])) {
            return false;
        }
        
        $response = $this->api_request('validate', [
            'license_key' => $data['license_key'],
            'domain' => $data['domain'] ?? $this->get_current_domain()
        ]);
        
        if ($response && $response['success'] && $response['valid']) {
            $data['valid'] = true;
            $data['last_check'] = time();
            $this->save_license_data($data);
            return true;
        } else {
            $data['valid'] = false;
            $data['last_check'] = time();
            $this->save_license_data($data);
            return false;
        }
    }
    
    /**
     * Obtener datos de licencia
     */
    public function get_license_data() {
        return $this->license_data;
    }
    
    /**
     * Obtener información para mostrar en admin
     */
    public function get_license_info() {
        $data = $this->get_license_data();
        
        return [
            'has_license' => !empty($data['license_key']),
            'license_key' => $data['license_key'] ?? '',
            'domain' => $data['domain'] ?? $this->get_current_domain(),
            'is_valid' => $this->is_valid(),
            'activated_at' => $data['activated_at'] ?? '',
            'last_check' => $data['last_check'] ?? 0,
            'masked_key' => $this->mask_license_key($data['license_key'] ?? '')
        ];
    }
    
    /**
     * Helpers privados
     */
    private function api_request($endpoint, $data) {
        $url = self::SERVER_URL . $endpoint;
        
        $response = wp_remote_post($url, [
            'headers' => ['Content-Type' => 'application/json'],
            'body' => wp_json_encode($data),
            'timeout' => 15
        ]);
        
        if (is_wp_error($response)) {
            error_log('STCI License API Error: ' . $response->get_error_message());
            return null;
        }
        
        $body = wp_remote_retrieve_body($response);
        return json_decode($body, true);
    }
    
    private function get_current_domain() {
        return str_replace(['http://', 'https://', 'www.'], '', home_url());
    }
    
    private function save_license_data($data) {
        $this->license_data = $data;
        update_option(self::OPTION_NAME, $data, false); // autoload=false
    }
    
    private function mask_license_key($key) {
        if (strlen($key) < 8) return $key;
        return substr($key, 0, 4) . str_repeat('*', strlen($key) - 8) . substr($key, -4);
    }
}