<?php
if ( ! defined('ABSPATH') ) exit;

/**
 * Admin UI – STCI (Contífico ↔ Woo)
 */
if ( ! class_exists( 'St_Check_Inventory_Admin' ) ) {

class St_Check_Inventory_Admin {

    private $plugin_name;
    private $version;
    private $license_admin; // AGREGADO PARA LICENCIAS

    public function __construct( $plugin_name = 'st-check-inventory', $version = '1.0.0' ) {
        $this->plugin_name = $plugin_name;
        $this->version     = $version;

        // AGREGADO: Inicializar admin de licencias
        if (class_exists('STCI_License_Admin')) {
            $this->license_admin = new STCI_License_Admin();
        }

        // Hooks directos (si tu loader también los añade, el guard evita duplicado)
        add_action( 'admin_menu',               [ $this, 'register_menu' ] );
        add_action( 'admin_enqueue_scripts',    [ $this, 'enqueue_admin_assets' ] );

        // Compat con loader del boilerplate (que suele llamar a estos):
        add_action( 'admin_enqueue_scripts',    [ $this, 'enqueue_styles' ] );
        add_action( 'admin_enqueue_scripts',    [ $this, 'enqueue_scripts' ] );

        // Settings
        add_action( 'admin_init',               [ $this, 'register_settings' ] );

        // AJAX - Existentes
        add_action( 'wp_ajax_stci_test_connection', [ $this, 'ajax_test_connection' ] );
        add_action( 'wp_ajax_stci_list_warehouses', [ $this, 'ajax_list_warehouses' ] );
        add_action('wp_ajax_stci_count_products_with_sku', [$this, 'ajax_count_products_with_sku']);
        
        // AJAX - Nuevos para herramientas
        add_action( 'wp_ajax_stci_force_pull', [ $this, 'ajax_force_pull' ] );
        add_action( 'wp_ajax_stci_test_push', [ $this, 'ajax_test_push' ] );
        add_action( 'wp_ajax_stci_view_queue', [ $this, 'ajax_view_queue' ] );

    }

    /** ===== Menú con guard anti-duplicado ===== */
    public function register_menu() {
        if ( defined('STCI_MENU_ADDED') && STCI_MENU_ADDED ) return;
        define('STCI_MENU_ADDED', true);

        add_menu_page(
            __( 'Sync Contífico', 'st-check-inventory' ),
            __( 'Sync Contífico', 'st-check-inventory' ),
            'manage_woocommerce',
            'stci',
            [ $this, 'render_settings_page' ],
            'dashicons-update',
            56
        );
    }

    /** ===== Settings ===== */
    public function register_settings() {
        register_setting( 'stci_group', 'stci_settings', [
            'type'              => 'array',
            'sanitize_callback' => [ $this, 'sanitize_settings' ],
            'default'           => [],
        ] );
        add_settings_section( 'stci_general',    __( 'General', 'st-check-inventory' ),     '__return_false', 'stci' );
        add_settings_section( 'stci_warehouses', __( 'Bodegas', 'st-check-inventory' ),     '__return_false', 'stci' );
        add_settings_section( 'stci_sync',       __( 'Sincronización', 'st-check-inventory' ), '__return_false', 'stci' );
    }

    public function sanitize_settings( $input ) {
        if ( ! function_exists('stci_get_settings') ) {
            $out = [
                'env' => 'test',
                'api_keys' => ['test' => '', 'prod' => ''], // Cambio: API Keys separadas por entorno
                'warehouse_primary' => '',
                'warehouse_tokens' => [],
                'pull' => ['enabled'=>true,'interval'=>'5min','strategy'=>'visited_only','full_daily_time'=>'02:00'],
                'push' => ['enabled'=>false,'mode'=>'delta','events'=>['orders','manual'],'debounce_seconds'=>10,'batch_size'=>50,'retries'=>3,'verify_with_pull'=>true,'verify_delay'=>30],
                'advanced' => ['timeout'=>15,'log_level'=>'info'],
                'version'=>1
            ];
        } else {
            $out = stci_get_settings();
        }

        // Detectar cambio de entorno
        $old_env = $out['env'];
        $new_env = in_array( $input['env'] ?? 'test', ['test','prod'], true ) ? $input['env'] : 'test';
        
        // Migrar de estructura antigua a nueva si es necesario
        if (isset($out['api_key']) && !isset($out['api_keys'])) {
            $out['api_keys'] = [
                'test' => ($old_env === 'test') ? $out['api_key'] : '',
                'prod' => ($old_env === 'prod') ? $out['api_key'] : ''
            ];
            unset($out['api_key']); // Eliminar estructura antigua
        }
        
        // Asegurar estructura de API Keys por entorno
        if (!isset($out['api_keys']) || !is_array($out['api_keys'])) {
            $out['api_keys'] = ['test' => '', 'prod' => ''];
        }
        
        // General
        $out['env'] = $new_env;
        
        // API Key: guardar en el entorno correspondiente SIN borrar el otro
        if (isset($input['api_key'])) {
            $out['api_keys'][$new_env] = trim((string)$input['api_key']);
        }

        // Bodegas: mantener configuración o limpiar solo si cambió entorno
        if ( $old_env !== $new_env ) {
            // Solo mostrar aviso si realmente cambió el entorno
            add_settings_error(
                'stci_settings',
                'env_changed',
                sprintf( 
                    'Entorno cambiado de "%s" a "%s". Revisa la configuración de bodegas para este entorno.',
                    $old_env === 'test' ? 'Pruebas' : 'Producción',
                    $new_env === 'test' ? 'Pruebas' : 'Producción'
                ),
                'updated'
            );
            // NO limpiar warehouse_primary ni warehouse_tokens automáticamente
            // El usuario puede tener configuraciones diferentes por entorno
        }
        
        // Actualizar configuración de bodegas
        $out['warehouse_primary'] = sanitize_text_field( $input['warehouse_primary'] ?? '' );
        $out['warehouse_tokens']  = is_array( $input['warehouse_tokens'] ?? null )
            ? array_map( 'sanitize_text_field', $input['warehouse_tokens'] )
            : [];

        // Pull
        $pull = $out['pull'];
        $pull['enabled']  = ! empty( $input['pull']['enabled'] );
        $interval         = $input['pull']['interval'] ?? '5min';
        $pull['interval'] = in_array( $interval, ['1min','5min','15min','daily'], true ) ? $interval : '5min';
        $pull['strategy'] = in_array( ($input['pull']['strategy'] ?? 'visited_only'), ['visited_only','full_daily'], true )
            ? $input['pull']['strategy'] : 'visited_only';
        $pull['full_daily_time'] = preg_match( '/^\d{2}:\d{2}$/', $input['pull']['full_daily_time'] ?? '' )
            ? $input['pull']['full_daily_time'] : '02:00';
        $out['pull'] = $pull;

        // Push
        $push = $out['push'];
        $push['enabled']          = ! empty( $input['push']['enabled'] );
        $push['mode']             = in_array( ($input['push']['mode'] ?? 'delta'), ['delta','set'], true ) ? $input['push']['mode'] : 'delta';
        $events                   = $input['push']['events'] ?? ['orders','manual'];
        $push['events']           = array_values( array_intersect( $events, ['orders','manual'] ) );
        $push['debounce_seconds'] = max( 0, (int) ( $input['push']['debounce_seconds'] ?? 10 ) );
        $push['batch_size']       = max( 1, (int) ( $input['push']['batch_size'] ?? 50 ) );
        $push['retries'] = max( 0, (int) ( $input['push']['retries'] ?? 3 ) );
        $push['verify_with_pull'] = ! empty( $input['push']['verify_with_pull'] );
        $push['verify_delay'] = max( 10, min( 300, (int) ( $input['push']['verify_delay'] ?? 30 ) ) );
        $out['push'] = $push;

        // Avanzado
        $adv = $out['advanced'];
        $adv['timeout']   = max( 5, (int) ( $input['advanced']['timeout'] ?? 15 ) );
        $adv['log_level'] = in_array( ($input['advanced']['log_level'] ?? 'info'), ['error','info','debug'], true )
            ? $input['advanced']['log_level'] : 'info';
        $out['advanced']  = $adv;

        // Reprogramar cron del Pull
        $this->maybe_reschedule_pull_cron( $out );

        return $out;
    }  

    private function maybe_reschedule_pull_cron( $settings ) {
        wp_clear_scheduled_hook( 'st_check_inventory_event' );

        add_filter( 'cron_schedules', function( $s ) {
            $s['1min']  = [ 'interval' => 60,   'display' => __( 'Cada minuto', 'st-check-inventory' ) ];
            $s['5min']  = [ 'interval' => 300,  'display' => __( 'Cada 5 minutos', 'st-check-inventory' ) ];
            $s['15min'] = [ 'interval' => 900,  'display' => __( 'Cada 15 minutos', 'st-check-inventory' ) ];
            return $s;
        } );

        if ( empty( $settings['pull']['enabled'] ) ) return;

        $interval = $settings['pull']['interval'] ?? '5min';

        if ( in_array( $interval, ['1min','5min','15min'], true ) ) {
            if ( ! wp_next_scheduled( 'st_check_inventory_event' ) ) {
                wp_schedule_event( time() + 60, $interval, 'st_check_inventory_event' );
            }
        } else {
            $time = $settings['pull']['full_daily_time'] ?? '02:00';
            @list($h,$m) = array_map('intval', explode(':', $time));
            $ts = strtotime( 'today ' . sprintf('%02d:%02d:00', (int)$h, (int)$m ) );
            if ( $ts <= time() ) $ts = strtotime( '+1 day', $ts );
            wp_schedule_event( $ts, 'daily', 'st_check_inventory_event' );
        }
    }

    /** ===== Shims para compatibilidad con loaders antiguos ===== */
    public function enqueue_styles( $hook = '' )  { $this->enqueue_admin_assets( $hook ); }
    public function enqueue_scripts( $hook = '' ) { $this->enqueue_admin_assets( $hook ); }

    /** ===== Carga de assets (condicional por página) ===== */
    public function enqueue_admin_assets( $hook ) {
        if ( $hook !== 'toplevel_page_stci' ) return;

        $base_url = defined('PLUGIN_FILE') ? plugin_dir_url( PLUGIN_FILE ) : plugin_dir_url( __FILE__ );
        
        // CSS existente
        wp_enqueue_style( 'stci-admin', $base_url . 'admin/css/stci-admin.css', [], $this->version );
        
        // AGREGADO: CSS de licencias
        wp_enqueue_style( 'stci-license', $base_url . 'admin/css/stci-license.css', [], $this->version );
        
        // JS existente
        wp_enqueue_script( 'stci-admin', $base_url . 'admin/js/stci-admin.js', ['jquery'], $this->version, true );
        
        // AGREGADO: JS de licencias
        wp_enqueue_script( 'stci-license', $base_url . 'admin/js/stci-license.js', ['jquery'], $this->version, true );
        
        wp_localize_script( 'stci-admin', 'STCI', [
            'ajax'  => admin_url( 'admin-ajax.php' ),
            'nonce' => wp_create_nonce( 'stci_nonce' ),
        ] );
    }

    /** ===== Render ===== */
    public function render_settings_page() {
        if ( ! function_exists( 'stci_get_settings' ) ) {
            echo '<div class="notice notice-error"><p><strong>Faltan helpers del plugin.</strong> Asegúrate de tener stci_get_settings() y stci_request() en includes/function.php.</p></div>';
            return;
        }

        // AGREGADO: Verificar licencia antes de mostrar contenido
        $license_valid = class_exists('STCI_License') ? STCI_License::getInstance()->is_valid() : true; // fallback para desarrollo

        // Aviso nativo de WordPress luego de guardar opciones
        if ( isset($_GET['settings-updated']) && $_GET['settings-updated'] ) {
            echo '<div class="notice notice-success is-dismissible"><p>Ajustes guardados.</p></div>';
        }

        $s = stci_get_settings();
        $body_class = $license_valid ? 'stci-license-valid' : 'stci-license-invalid';
        ?>
        <div class="wrap stci-wrap <?php echo $body_class; ?>" id="stci-wrap">
            <h1>Sync Contífico</h1>

            <!-- MODIFICADO: Nav tabs condicional según licencia -->
            <h2 class="nav-tab-wrapper">
                <?php if (!$license_valid): ?>
                    <!-- Solo mostrar pestaña de licencia si no hay licencia válida -->
                    <a href="#license" class="nav-tab nav-tab-active" data-tab="license">Licencia</a>
                <?php else: ?>
                    <!-- Mostrar todas las pestañas si hay licencia válida -->
                    <a href="#general" class="nav-tab nav-tab-active" data-tab="general">General</a>
                    <a href="#warehouses" class="nav-tab" data-tab="warehouses">Bodegas</a>
                    <a href="#sync" class="nav-tab" data-tab="sync">Sincronización</a>
                    <a href="#tools" class="nav-tab" data-tab="tools">Herramientas</a>
                    <a href="#license" class="nav-tab" data-tab="license">Licencia</a>
                <?php endif; ?>
            </h2>

            <?php if (!$license_valid): ?>
                <!-- AGREGADO: Solo mostrar pestaña de licencia -->
                <?php 
                if ($this->license_admin) {
                    $this->license_admin->render_license_tab(); 
                } else {
                    echo '<div class="notice notice-error"><p>Sistema de licencias no disponible.</p></div>';
                }
                ?>
            <?php else: ?>
                <!-- Mostrar formulario normal solo si hay licencia válida -->
                <form method="post" action="options.php" id="stci-form">
                    <?php settings_fields( 'stci_group' ); ?>

                    <!-- TAB: GENERAL -->
                    <div id="tab-general" class="stci-tab active">
                        <table class="form-table"><tbody>
                            <tr>
                                <th><label>Entorno</label></th>
                                <td>
                                    <select name="stci_settings[env]" id="stci-env-select">
                                        <option value="test" <?php selected( $s['env'], 'test' ); ?>>Pruebas</option>
                                        <option value="prod" <?php selected( $s['env'], 'prod' ); ?>>Producción</option>
                                    </select>
                                    <p class="description">Al cambiar de entorno, se mantienen las API Keys de ambos entornos.</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label>API Key</label></th>
                                <td>
                                    <div style="display:flex; align-items:center; gap:8px;">
                                        <input type="password" id="stci-api-key" name="stci_settings[api_key]" 
                                               value="<?php echo esc_attr( $s['api_keys'][$s['env']] ?? '' ); ?>" 
                                               class="regular-text" 
                                               placeholder="Pega tu API Key para <?php echo $s['env'] === 'test' ? 'Pruebas' : 'Producción'; ?>" />
                                        <button type="button" id="stci-toggle-api-key" class="button" title="Mostrar API Key">Mostrar</button>
                                        <button type="button" class="button" id="stci-test-conn">Probar conexión</button>
                                    </div>
                                    <p class="description">
                                        <strong class="stci-env-current">Entorno actual: <?php echo $s['env'] === 'test' ? 'Pruebas' : 'Producción'; ?></strong><br>
                                        La API Key se envía en el header Authorization y autoriza todas las consultas.
                                        <?php 
                                        $other_env = $s['env'] === 'test' ? 'prod' : 'test';
                                        $other_env_name = $other_env === 'test' ? 'Pruebas' : 'Producción';
                                        if (!empty($s['api_keys'][$other_env])) {
                                            echo "<br><em>También tienes API Key configurada para $other_env_name.</em>";
                                        }
                                        ?>
                                    </p>
                                    
                                    <!-- Campos hidden para cache de JavaScript -->
                                    <input type="hidden" data-env="test" value="<?php echo esc_attr($s['api_keys']['test'] ?? ''); ?>" />
                                    <input type="hidden" data-env="prod" value="<?php echo esc_attr($s['api_keys']['prod'] ?? ''); ?>" />
                                    
                                </td>
                            </tr>
                        </tbody></table>
                        <div id="stci-ajax-feedback" style="margin-top:8px;"></div>
                    </div>

                    <!-- TAB: BODEGAS -->
                    <div id="tab-warehouses" class="stci-tab">
                        <p><button type="button" class="button" id="stci-list-warehouses">Listar bodegas</button></p>
                        <table class="widefat fixed striped" id="stci-warehouse-table">
                            <thead><tr><th style="width:160px">ID</th><th>Nombre</th><th style="width:360px">API Token (producción)</th></tr></thead>
                            <tbody>
                            <?php
                            if ( ! empty( $s['warehouse_tokens'] ) ) {
                                foreach ( $s['warehouse_tokens'] as $bid => $tok ) {
                                    echo '<tr data-bid="' . esc_attr( $bid ) . '">'
                                        . '<td>' . esc_html( $bid ) . '</td>'
                                        . '<td><em>(cargar con "Listar bodegas")</em></td>'
                                        . '<td><input type="password" name="stci_settings[warehouse_tokens][' . esc_attr( $bid ) . ']" value="' . esc_attr( $tok ) . '" class="regular-text" placeholder="Pega API Token de esta bodega" /></td>'
                                        . '</tr>';
                                }
                            }
                            ?>
                            </tbody>
                        </table>

                        <p style="margin-top:12px">
                            <label><strong>Bodega principal</strong></label>
                            <select name="stci_settings[warehouse_primary]" id="stci-warehouse-primary">
                                <option value="">– Seleccionar –</option>
                                <?php
                                if ( ! empty( $s['warehouse_tokens'] ) ) {
                                    foreach ( array_keys( $s['warehouse_tokens'] ) as $bid ) {
                                        echo '<option value="' . esc_attr( $bid ) . '" ' . selected( $s['warehouse_primary'], $bid, false ) . '>' . esc_html( $bid ) . '</option>';
                                    }
                                }
                                ?>
                            </select>
                        </p>
                        <p class="description">Los tokens por bodega se usan para <strong>Push</strong> (Woo → Contífico). El Pull actual usa solo la API Key.</p>
                    </div>

                    <!-- TAB: SINCRONIZACIÓN -->
                    <div id="tab-sync" class="stci-tab">
                        <h3>Contífico → Woo (Pull)</h3>
                        <table class="form-table"><tbody>
                            <tr>
                                <th>Activar</th>
                                <td><label><input type="checkbox" name="stci_settings[pull][enabled]" <?php checked( $s['pull']['enabled'] ); ?>> Sí</label></td>
                            </tr>
                            <tr>
                                <th>Frecuencia</th>
                                <td>
                                    <select name="stci_settings[pull][interval]">
                                        <option value="1min"  <?php selected( $s['pull']['interval'], '1min' ); ?>>Cada 1 minuto</option>
                                        <option value="5min"  <?php selected( $s['pull']['interval'], '5min' ); ?>>Cada 5 minutos</option>
                                        <option value="15min" <?php selected( $s['pull']['interval'], '15min' ); ?>>Cada 15 minutos</option>
                                        <option value="daily" <?php selected( $s['pull']['interval'], 'daily' ); ?>>Solo resync diario</option>
                                    </select>
                                </td>
                            </tr>
                            <tr>
                                <th>Estrategia</th>
                                <td>
                                    <select name="stci_settings[pull][strategy]">
                                        <option value="visited_only" <?php selected( $s['pull']['strategy'], 'visited_only' ); ?>>Solo productos vistos</option>
                                        <option value="full_daily"   <?php selected( $s['pull']['strategy'], 'full_daily' ); ?>>Resync completo diario</option>
                                    </select>
                                </td>
                            </tr>
                            <tr>
                                <th>Hora resync diario</th>
                                <td><input type="time" name="stci_settings[pull][full_daily_time]" value="<?php echo esc_attr( $s['pull']['full_daily_time'] ); ?>"></td>
                            </tr>
                        </tbody></table>

                        <hr />
                        
                        <!-- PUSH AHORA HABILITADO -->
                        <h3>Woo → Contífico (Push)</h3>
                        <table class="form-table"><tbody>
                            <tr>
                                <th>Activar</th>
                                <td>
                                    <label><input type="checkbox" name="stci_settings[push][enabled]" <?php checked( $s['push']['enabled'] ); ?>> Sí</label>
                                    <p class="description">Envía movimientos de inventario a Contífico cuando ocurren ventas o cambios de stock en WooCommerce.</p>
                                </td>
                            </tr>
                            <tr>
                                <th>Modo</th>
                                <td>
                                    <select name="stci_settings[push][mode]">
                                        <option value="delta" <?php selected( $s['push']['mode'], 'delta' ); ?>>Delta (movimientos)</option>
                                        <option value="set" <?php selected( $s['push']['mode'], 'set' ); ?>>Set absoluto</option>
                                    </select>
                                    <p class="description">Delta registra movimientos (ING/EGR). Set envía cantidad total.</p>
                                </td>
                            </tr>
                            <tr>
                                <th>Eventos</th>
                                <td>
                                    <label><input type="checkbox" name="stci_settings[push][events][]" value="orders" <?php checked(in_array('orders',$s['push']['events'],true)); ?>> Ventas</label>
                                    &nbsp; &nbsp;
                                    <label><input type="checkbox" name="stci_settings[push][events][]" value="manual" <?php checked(in_array('manual',$s['push']['events'],true)); ?>> Ajustes manuales</label>
                                    <p class="description">Selecciona qué eventos deben disparar el Push.</p>
                                </td>
                            </tr>
                            <tr>
                                <th>Debounce (seg)</th>
                                <td>
                                    <input type="number" min="0" name="stci_settings[push][debounce_seconds]" value="<?php echo (int)$s['push']['debounce_seconds']; ?>" />
                                    <p class="description">Tiempo de espera antes de procesar cambios agrupados.</p>
                                </td>
                            </tr>
                            <tr>
                                <th>Lote (batch)</th>
                                <td>
                                    <input type="number" min="1" max="100" name="stci_settings[push][batch_size]" value="<?php echo (int)$s['push']['batch_size']; ?>" />
                                    <p class="description">Cantidad de items procesados por lote (recomendado: 20-50).</p>
                                </td>
                            </tr>
                            <tr>
                                <th>Reintentos</th>
                                <td>
                                    <input type="number" min="0" max="10" name="stci_settings[push][retries]" value="<?php echo (int)$s['push']['retries']; ?>" />
                                    <p class="description">Número máximo de reintentos en caso de error.</p>
                                </td>
            </tr>
                            <tr>
                                <th>Verificación Pull</th>
                                <td>
                                    <label><input type="checkbox" name="stci_settings[push][verify_with_pull]" <?php checked(!empty($s['push']['verify_with_pull'])); ?>> Verificar con Pull automático</label>
                                    <p class="description">Después del Push, hace Pull de los mismos productos para confirmar sincronización.</p>
                                </td>
                            </tr>
                            <tr>
                                <th>Delay verificación (seg)</th>
                                <td>
                                    <input type="number" min="10" max="300" name="stci_settings[push][verify_delay]" value="<?php echo (int)($s['push']['verify_delay'] ?? 30); ?>" />
                                    <p class="description">Tiempo de espera antes del Pull de verificación (para que Contífico procese el Push).</p>
                                </td>
                            </tr>
                        </tbody></table>
                        
                        <?php if ( empty( $s['warehouse_primary'] ) && $s['push']['enabled'] ): ?>
                        <div class="notice notice-warning inline">
                            <p><strong>Advertencia:</strong> Para que el Push funcione correctamente, debes configurar una bodega principal en la pestaña Bodegas.</p>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- TAB: HERRAMIENTAS MODIFICADO -->
                    <div id="tab-tools" class="stci-tab">
                        <h3>Herramientas de Sincronización</h3>
                        
                        <table class="form-table">
                            <tr>
                                <th>Sincronización Completa</th>
                                <td>
                                    <button type="button" class="button button-primary" id="stci-force-pull">
                                        Forzar Pull Completo (Con Variaciones)
                                    </button>
                                    <p class="description">
                                        <strong>Sincroniza TODOS los productos activos</strong> (simples, variables y variaciones individuales) 
                                        desde Contífico hacia WooCommerce. <br>
                                        <em>Incluye productos con SKU en variaciones individuales.</em>
                                        Puede tomar varios minutos dependiendo del número de productos.
                                    </p>
                                    <div id="stci-pull-progress" style="display: none; margin-top: 10px;">
                                        <div style="background: #f1f1f1; border-radius: 3px; padding: 5px;">
                                            <div id="stci-pull-progress-bar" style="background: #0073aa; height: 20px; border-radius: 3px; width: 0%; transition: width 0.3s;"></div>
                                        </div>
                                        <p id="stci-pull-progress-text" style="margin: 5px 0; font-size: 12px; color: #666;"></p>
                                    </div>
                                </td>
                            </tr>
                            <tr>
                                <th>Información del Sistema</th>
                                <td>
                                    <p><strong>Productos con SKU detectados:</strong> <span id="stci-sku-count">Calculando...</span></p>
                                    <button type="button" class="button" id="stci-count-skus">Actualizar Conteo</button>
                                    <p class="description">
                                        Incluye productos simples, variables con SKU padre, y variaciones individuales con SKU.
                                    </p>
                                </td>
                            </tr>
                        </table>
                        
                        <hr>
                        
                        <h3>Diagnóstico</h3>
                        <table class="form-table">
                            <tr>
                                <th>Estado de Configuración</th>
                                <td>
                                    <div id="stci-config-status">
                                        <p>🔄 Verificando configuración...</p>
                                    </div>
                                    <button type="button" class="button" id="stci-check-config">Verificar Configuración</button>
                                </td>
                            </tr>
                        </table>
                        
                        <div class="notice notice-info inline">
                            <p>
                                <strong>💡 Consejos importantes:</strong>
                            </p>
                            <ul>
                                <li>Los productos deben tener <strong>SKU válido</strong> para sincronizarse con Contífico.</li>
                                <li>Las <strong>variaciones</strong> con SKU individual se sincronizan independientemente.</li>
                                <li>Verifica que la <strong>bodega primaria</strong> esté configurada correctamente.</li>
                                <li>La sincronización respeta la configuración de licencia y API Keys por entorno.</li>
                            </ul>
                        </div>
                    </div>
                    
                    <!-- AGREGADO: Pestaña de licencia -->
                    <?php 
                    if ($this->license_admin) {
                        $this->license_admin->render_license_tab(); 
                    }
                    ?>

                    <?php submit_button( __( 'Guardar cambios', 'st-check-inventory' ) ); ?>
                </form>
            <?php endif; ?>

        </div>
        <?php
    }

    /** ===== MÉTODOS AJAX ===== */
    
    /** Forzar Pull manual - MODIFICADO PARA PULL COMPLETO */

    public function ajax_force_pull() {
    check_ajax_referer('stci_nonce', 'nonce');
    
    if (!current_user_can('manage_woocommerce')) {
        wp_send_json_error(['message' => 'No autorizado'], 403);
    }
    
    // Verificación de licencia (si está implementada)
    if (class_exists('STCI_License') && !STCI_License::getInstance()->is_valid()) {
        wp_send_json_error(['message' => 'Licencia requerida', 'code' => 'NO_LICENSE'], 403);
    }
    
    if (!function_exists('stci_force_full_sync_with_variations')) {
        wp_send_json_error(['message' => 'Función de sincronización con variaciones no disponible'], 500);
    }
    
    // Log inicio del proceso
    stci_log('force_pull_initiated', [
        'user_id' => get_current_user_id(),
        'timestamp' => current_time('mysql'),
        'includes_variations' => true
    ]);
    
    // Ejecutar sincronización completa CON variaciones
    $stats = stci_force_full_sync_with_variations();
    
    // Verificar si hubo error crítico
    if (isset($stats['error_message'])) {
        wp_send_json_error([
            'message' => $stats['error_message'],
            'stats' => $stats
        ]);
        return;
    }
    
    // Preparar mensaje de respuesta detallado
    $message_parts = [];
    $message_parts[] = sprintf('%d productos procesados', $stats['processed']);
    
    if ($stats['updated'] > 0) {
        $message_parts[] = sprintf('%d actualizados', $stats['updated']);
    }
    
    if ($stats['errors'] > 0) {
        $message_parts[] = sprintf('%d errores', $stats['errors']);
    }
    
    if ($stats['skipped'] > 0) {
        $message_parts[] = sprintf('%d omitidos', $stats['skipped']);
    }
    
    // Breakdown por tipo de producto
    $type_breakdown = [];
    if ($stats['simple'] > 0) {
        $type_breakdown[] = sprintf('%d simples', $stats['simple']);
    }
    if ($stats['variable_parents'] > 0) {
        $type_breakdown[] = sprintf('%d variables', $stats['variable_parents']);
    }
    if ($stats['variations'] > 0) {
        $type_breakdown[] = sprintf('%d variaciones', $stats['variations']);
    }
    
    $detailed_message = implode(', ', $message_parts);
    if (!empty($type_breakdown)) {
        $detailed_message .= ' (' . implode(', ', $type_breakdown) . ')';
    }
    
    $detailed_message .= sprintf(' en %d segundos', $stats['duration']);
    
    // Determinar el nivel de éxito
    $success_level = 'success';
    if ($stats['errors'] > 0) {
        if ($stats['updated'] === 0) {
            $success_level = 'error';
        } else {
            $success_level = 'warning';
        }
    }
    
    wp_send_json_success([
        'message' => $detailed_message,
        'stats' => $stats,
        'has_errors' => $stats['errors'] > 0,
        'has_variations' => $stats['variations'] > 0,
        'success_level' => $success_level,
        'summary' => [
            'total_processed' => $stats['processed'],
            'successful_updates' => $stats['updated'],
            'errors' => $stats['errors'],
            'variations_processed' => $stats['variations'],
            'duration_seconds' => $stats['duration']
        ]
    ]);
    }

    /**
 * AJAX: Contar productos con SKU (incluyendo variaciones)
 */
public function ajax_count_products_with_sku() {
    check_ajax_referer('stci_nonce', 'nonce');
    
    if (!current_user_can('manage_woocommerce')) {
        wp_send_json_error(['message' => 'No autorizado'], 403);
    }
    
    // Verificación de licencia
    if (class_exists('STCI_License') && !STCI_License::getInstance()->is_valid()) {
        wp_send_json_error([
            'message' => 'Licencia requerida para contar productos',
            'code' => 'NO_LICENSE'
        ], 403);
    }
    
    if (!function_exists('stci_count_products_by_type')) {
        wp_send_json_error(['message' => 'Función de conteo no disponible'], 500);
    }
    
    $count_data = stci_count_products_by_type();
    
    if (isset($count_data['error'])) {
        wp_send_json_error([
            'message' => $count_data['error'],
            'data' => $count_data
        ]);
        return;
    }
    
    wp_send_json_success([
        'total' => $count_data['total'],
        'breakdown' => $count_data['breakdown'],
        'message' => sprintf(
            '%d productos detectados (%d simples, %d variables, %d variaciones)',
            $count_data['total'],
            $count_data['breakdown']['simple'],
            $count_data['breakdown']['variable_parents'],
            $count_data['breakdown']['variations']
        )
    ]);
}

    /** NUEVA FUNCIÓN: Sincronización completa de todos los productos */
    private function stci_force_full_sync() {
        $start_time = microtime(true);
        $stats = [
            'processed' => 0,
            'updated' => 0,
            'errors' => 0,
            'skipped' => 0,
            'products' => []
        ];
        
        // Obtener TODOS los productos activos con SKU
        $products = $this->stci_get_all_active_products_with_sku();
        
        if (empty($products)) {
            return [
                'success' => false,
                'message' => 'No se encontraron productos activos con SKU válido'
            ];
        }
        
        $this->stci_log('force_full_sync_start', [
            'total_products' => count($products),
            'trigger' => 'manual_button'
        ]);
        
        // Procesar cada producto
        foreach ($products as $product) {
            $stats['processed']++;
            
            try {
                $result = $this->stci_sync_single_product($product);
                
                if ($result['updated']) {
                    $stats['updated']++;
                    $stats['products'][] = [
                        'id' => $product->get_id(),
                        'sku' => $product->get_sku(),
                        'old_stock' => $result['old_stock'],
                        'new_stock' => $result['new_stock']
                    ];
                } elseif ($result['error']) {
                    $stats['errors']++;
                    $this->stci_log('sync_error', [
                        'product_id' => $product->get_id(),
                        'sku' => $product->get_sku(),
                        'error' => $result['error']
                    ]);
                } else {
                    $stats['skipped']++;
                }
                
            } catch (Exception $e) {
                $stats['errors']++;
                $this->stci_log('sync_exception', [
                    'product_id' => $product->get_id(),
                    'sku' => $product->get_sku(),
                    'exception' => $e->getMessage()
                ]);
            }
            
            // Pausa breve para evitar saturar la API
            usleep(100000); // 0.1 segundos
        }
        
        $execution_time = round(microtime(true) - $start_time, 2);
        
        $this->stci_log('force_full_sync_completed', [
            'stats' => $stats,
            'execution_time' => $execution_time
        ]);
        
        return [
            'success' => true,
            'processed' => $stats['processed'],
            'updated' => $stats['updated'],
            'errors' => $stats['errors'],
            'skipped' => $stats['skipped'],
            'execution_time' => $execution_time,
            'products_updated' => $stats['products']
        ];
    }

    /** NUEVA FUNCIÓN: Obtener productos activos con SKU */
    private function stci_get_all_active_products_with_sku() {
        $args = [
            'status' => 'publish',
            'type' => ['simple', 'variable'],
            'meta_query' => [
                [
                    'key' => '_sku',
                    'value' => '',
                    'compare' => '!='
                ]
            ],
            'limit' => -1, // Sin límite
            'return' => 'objects'
        ];
        
        $products = wc_get_products($args);
        
        // Filtrar productos que realmente tengan SKU válido
        return array_filter($products, function($product) {
            $sku = $product->get_sku();
            return !empty($sku) && strlen(trim($sku)) > 0;
        });
    }

    /** NUEVA FUNCIÓN: Sincronizar un producto individual */
    private function stci_sync_single_product($product) {
        $sku = $product->get_sku();
        $product_id = $product->get_id();
        $current_stock = (int) $product->get_stock_quantity();
        
        // Consultar stock en Contífico usando la función helper existente
        if (!function_exists('stci_request')) {
            return [
                'updated' => false,
                'error' => 'Función stci_request no disponible'
            ];
        }
        
        $api_response = stci_request('GET', 'sistema/api/v1/producto?codigo=' . rawurlencode($sku));
        
        if ($api_response['code'] < 200 || $api_response['code'] >= 300) {
            return [
                'updated' => false,
                'error' => 'API Error: ' . $api_response['code']
            ];
        }
        
        $api_data = $api_response['body'];
        
        if (empty($api_data) || !is_array($api_data)) {
            return [
                'updated' => false,
                'error' => 'Producto no encontrado en Contífico'
            ];
        }
        
        // Calcular stock total de todas las bodegas configuradas
        $total_stock = 0;
        $settings = function_exists('stci_get_settings') ? stci_get_settings() : [];
        $configured_warehouses = array_keys($settings['warehouse_tokens'] ?? []);
        
        foreach ($api_data as $producto) {
            if (isset($producto['bodegas']) && is_array($producto['bodegas'])) {
                foreach ($producto['bodegas'] as $bodega) {
                    $bodega_id = $bodega['bodega'] ?? $bodega['id'] ?? '';
                    
                    // Solo contar bodegas configuradas (si hay configuración específica)
                    if (empty($configured_warehouses) || in_array($bodega_id, $configured_warehouses)) {
                        $total_stock += (int) ($bodega['stock'] ?? 0);
                    }
                }
            }
        }
        
        // Comparar y actualizar si hay diferencia
        if ($total_stock !== $current_stock) {
            wc_update_product_stock($product_id, $total_stock);
            
            $this->stci_log('stock_updated', [
                'product_id' => $product_id,
                'sku' => $sku,
                'old_stock' => $current_stock,
                'new_stock' => $total_stock,
                'source' => 'force_full_sync'
            ]);
            
            return [
                'updated' => true,
                'old_stock' => $current_stock,
                'new_stock' => $total_stock,
                'error' => false
            ];
        }
        
        return [
            'updated' => false,
            'old_stock' => $current_stock,
            'new_stock' => $total_stock,
            'error' => false
        ];
    }

    /** NUEVA FUNCIÓN: Logging básico */
    private function stci_log($action, $data = []) {
        if (function_exists('stci_log')) {
            stci_log($action, $data);
        } else {
            // Fallback básico si no existe la función de logging
            error_log('STCI: ' . $action . ' - ' . json_encode($data));
        }
    }

    /** Probar Push con un movimiento ficticio */
    public function ajax_test_push() {
        check_ajax_referer( 'stci_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => 'No autorizado' ], 403 );
        }
        
        // AGREGADO: Verificación de licencia
        if (class_exists('STCI_License') && !STCI_License::getInstance()->is_valid()) {
            wp_send_json_error(['message' => 'Licencia requerida', 'code' => 'NO_LICENSE'], 403);
        }
        
        if ( ! class_exists('STCI_Push') ) {
            wp_send_json_error( [ 'message' => 'Clase STCI_Push no disponible' ] );
        }
        
        $settings = function_exists('stci_get_settings') ? stci_get_settings() : [];
        if ( empty( $settings['push']['enabled'] ) ) {
            wp_send_json_error( [ 'message' => 'Push no está habilitado' ] );
        }
        
        if ( empty( $settings['warehouse_primary'] ) ) {
            wp_send_json_error( [ 'message' => 'No hay bodega principal configurada' ] );
        }
        
        // Encolar un movimiento de prueba
        $test_rows = [[
            'sku' => 'TEST-SKU-' . time(),
            'qty' => 1,
            'bodega_id' => $settings['warehouse_primary'],
            'product_name' => 'Producto de prueba Push',
            'sku_humano' => 'TEST-SKU',
            'before_qty' => 10,
            'after_qty' => 9,
        ]];
        
        STCI_Push::enqueue( $test_rows, 'EGR', 'manual', 'test-' . time() );
        
        wp_send_json_success( [ 'message' => 'Movimiento de prueba encolado' ] );
    }

    /** Ver estado de la cola Push */
    public function ajax_view_queue() {
        check_ajax_referer( 'stci_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => 'No autorizado' ], 403 );
        }
        
        // AGREGADO: Verificación de licencia
        if (class_exists('STCI_License') && !STCI_License::getInstance()->is_valid()) {
            wp_send_json_error(['message' => 'Licencia requerida', 'code' => 'NO_LICENSE'], 403);
        }
        
        if ( ! class_exists('STCI_Push') ) {
            wp_send_json_error( [ 'message' => 'Clase STCI_Push no disponible' ] );
        }
        
        global $wpdb;
        $table = $wpdb->prefix . STCI_Push::TABLE_QUEUE;
        
        $stats = $wpdb->get_results( "
            SELECT status, COUNT(*) as count 
            FROM {$table} 
            GROUP BY status
        ", ARRAY_A );
        
        $result = [
            'pending' => 0,
            'sending' => 0,
            'sent' => 0,
            'failed' => 0
        ];
        
        foreach ( $stats as $stat ) {
            $result[ $stat['status'] ] = (int) $stat['count'];
        }
        
        wp_send_json_success( $result );
    }

    /** Probar conexión API */
    public function ajax_test_connection() {
        check_ajax_referer('stci_nonce', 'nonce');
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => 'No autorizado'], 403);
        }
        
        // AGREGADO: Verificación de licencia
        if (class_exists('STCI_License') && !STCI_License::getInstance()->is_valid()) {
            wp_send_json_error(['message' => 'Licencia requerida', 'code' => 'NO_LICENSE'], 403);
        }
        
        // Obtener API Key del POST en lugar de la BD
        $api_key = trim($_POST['api_key'] ?? '');
        
        if (empty($api_key)) {
            wp_send_json_error(['message' => 'Ingresa una API Key para probar']);
        }
        
        // Test directo con la API Key proporcionada
        $response = wp_remote_get('https://api.contifico.com/sistema/api/v1/bodega/', [
            'headers' => [
                'Authorization' => $api_key,
                'Content-Type' => 'application/json'
            ],
            'timeout' => 15
        ]);
        
        $code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        
        if ($code >= 200 && $code < 300) {
            wp_send_json_success(['message' => 'Conexión exitosa', 'code' => $code]);
        } else {
            $error_msg = "Error $code";
            if ($code === 401) {
                $error_msg .= " - API Key inválida o sin permisos";
            }
            wp_send_json_error(['message' => $error_msg, 'body' => substr($body, 0, 200)]);
        }
    }

    /** Listar bodegas desde API */
    public function ajax_list_warehouses() {
        check_ajax_referer( 'stci_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => 'No autorizado' ], 403 );
        }
        
        // AGREGADO: Verificación de licencia
        if (class_exists('STCI_License') && !STCI_License::getInstance()->is_valid()) {
            wp_send_json_error(['message' => 'Licencia requerida', 'code' => 'NO_LICENSE'], 403);
        }
        
        if ( ! function_exists('stci_request') ) {
            wp_send_json_error( [ 'message' => 'Faltan helpers (stci_request)' ], 500 );
        }
        $res = stci_request( 'GET', 'sistema/api/v1/bodega/' );
        if ( $res['code'] >= 200 && $res['code'] < 300 && is_array( $res['body'] ) ) {
            wp_send_json_success( $res['body'] );
        }
        wp_send_json_error( [ 'message' => 'Error: ' . $res['code'], 'raw' => $res['raw'] ] );
    }

}

}