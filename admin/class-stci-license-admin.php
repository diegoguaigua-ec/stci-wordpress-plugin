<?php
if (!defined('ABSPATH')) exit;

/**
 * Interfaz de administración para licencias
 */
class STCI_License_Admin {
    
    public function __construct() {
        add_action('wp_ajax_stci_activate_license', [$this, 'ajax_activate_license']);
        add_action('wp_ajax_stci_deactivate_license', [$this, 'ajax_deactivate_license']);
        add_action('wp_ajax_stci_check_license', [$this, 'ajax_check_license']);
    }
    
    /**
     * Renderizar pestaña de licencia
     */
    public function render_license_tab() {
        $license_info = STCI_License::getInstance()->get_license_info();
        ?>
        <div id="tab-license" class="stci-tab">
            
            <?php if (isset($_GET['error']) && $_GET['error'] === 'no_license'): ?>
            <div class="notice notice-error">
                <p><strong>Licencia Requerida:</strong> Para usar STCI necesitas activar una licencia válida.</p>
            </div>
            <?php endif; ?>
            
            <?php if (!$license_info['has_license']): ?>
            <!-- Sin licencia -->
            <div class="stci-license-activate">
                <h3>Activar Licencia</h3>
                <p>Ingresa tu clave de licencia para acceder a todas las funcionalidades de STCI.</p>
                
                <table class="form-table">
                    <tr>
                        <th><label for="stci-license-key">Clave de Licencia</label></th>
                        <td>
                            <input type="text" id="stci-license-key" class="regular-text" 
                                   placeholder="STCI-XXXX-XXXX-XXXX" />
                            <button type="button" id="stci-activate-license" class="button button-primary">Activar Licencia</button>
                        </td>
                    </tr>
                    <tr>
                        <th><label>Dominio</label></th>
                        <td>
                            <code><?php echo esc_html($license_info['domain']); ?></code>
                            <p class="description">La licencia se activará para este dominio.</p>
                        </td>
                    </tr>
                </table>
            </div>
            
            <?php else: ?>
            <!-- Con licencia -->
            <div class="stci-license-active">
                <h3>Estado de Licencia</h3>
                
                <table class="form-table">
                    <tr>
                        <th>Estado</th>
                        <td>
                            <?php if ($license_info['is_valid']): ?>
                                <span class="stci-status stci-status-valid">✅ Licencia Válida</span>
                            <?php else: ?>
                                <span class="stci-status stci-status-invalid">❌ Licencia Inválida</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th>Clave de Licencia</th>
                        <td><code><?php echo esc_html($license_info['masked_key']); ?></code></td>
                    </tr>
                    <tr>
                        <th>Dominio Registrado</th>
                        <td><code><?php echo esc_html($license_info['domain']); ?></code></td>
                    </tr>
                    <tr>
                        <th>Activada</th>
                        <td><?php echo $license_info['activated_at'] ? date('d/m/Y H:i', strtotime($license_info['activated_at'])) : 'N/A'; ?></td>
                    </tr>
                    <tr>
                        <th>Última Verificación</th>
                        <td><?php echo $license_info['last_check'] ? date('d/m/Y H:i', $license_info['last_check']) : 'Nunca'; ?></td>
                    </tr>
                </table>
                
                <p class="submit">
                    <button type="button" id="stci-check-license" class="button">Verificar Ahora</button>
                    <button type="button" id="stci-deactivate-license" class="button">Desactivar Licencia</button>
                </p>
            </div>
            <?php endif; ?>
            
            <div id="stci-license-feedback" style="margin-top: 15px;"></div>
        </div>
        <?php
    }
    
    /**
     * AJAX: Activar licencia
     */
    public function ajax_activate_license() {
        check_ajax_referer('stci_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Sin permisos'], 403);
        }
        
        $license_key = sanitize_text_field($_POST['license_key'] ?? '');
        
        if (empty($license_key)) {
            wp_send_json_error(['message' => 'Clave de licencia requerida']);
        }
        
        $result = STCI_License::getInstance()->activate($license_key);
        
        if ($result['success']) {
            wp_send_json_success($result);
        } else {
            wp_send_json_error($result);
        }
    }
    
    /**
     * AJAX: Desactivar licencia
     */
    public function ajax_deactivate_license() {
        check_ajax_referer('stci_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Sin permisos'], 403);
        }
        
        $result = STCI_License::getInstance()->deactivate();
        wp_send_json_success($result);
    }
    
    /**
     * AJAX: Verificar licencia
     */
    public function ajax_check_license() {
        check_ajax_referer('stci_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Sin permisos'], 403);
        }
        
        $is_valid = STCI_License::getInstance()->validate_license();
        
        wp_send_json_success([
            'valid' => $is_valid,
            'message' => $is_valid ? 'Licencia verificada correctamente' : 'Licencia inválida o expirada'
        ]);
    }
}