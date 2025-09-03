<?php
/**
 * Plugin Name: WP Meta Sync
 * Plugin URI: https://github.com/your-repo/wp-meta-sync
 * Description: High-performance synchronization of meta fields between post translations. Supports Polylang, WPML, qTranslate-X and other multilingual plugins. Optimized for large sites with 60,000+ posts and 2M+ meta records.
 * Version: 1.0.0
 * Author: Your Name
 * Text Domain: wp-meta-sync
 * Domain Path: /languages
 * Requires at least: 5.0
 * Tested up to: 6.4
 * Requires PHP: 7.4
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Define plugin constants
define('WPMS_VERSION', '1.0.0');
define('WPMS_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('WPMS_PLUGIN_URL', plugin_dir_url(__FILE__));
define('WPMS_PLUGIN_FILE', __FILE__);

/**
 * Main Plugin Class
 */
class WPMetaSyncPlugin {
    
    /**
     * Plugin instance
     */
    private static $instance = null;
    
    /**
     * Plugin settings
     */
    private $settings = [];
    
    /**
     * Default settings
     */
    private $default_settings = [
        'sync_meta_keys' => [
            '_thumbnail_id',
            'custom_field_1',
            'custom_field_2',
            'seo_title',
            'product_price'
        ],
        'sync_post_types' => [
            'post',
            'page',
            'product'
        ],
        'batch_size' => 50,
        'max_execution_time' => 25,
        'auto_sync' => true,
        'background_processing' => true,
        'cache_translations' => true,
        'debug_mode' => false,
        'multilingual_plugin' => 'auto'
    ];
    
    /**
     * Sync processor
     */
    private $sync_processor;
    
    /**
     * Multilingual plugin handler
     */
    private $multilingual_handler;
    
    /**
     * Get plugin instance
     */
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * Constructor
     */
    private function __construct() {
        $this->load_textdomain();
        $this->init_settings();
        $this->init_hooks();
        $this->detect_multilingual_plugin();
        
        // Initialize sync processor if multilingual plugin is active
        if ($this->multilingual_handler) {
            $this->init_sync_processor();
        }
    }
    
    /**
     * Load plugin textdomain
     */
    private function load_textdomain() {
        load_plugin_textdomain(
            'wp-meta-sync',
            false,
            dirname(plugin_basename(__FILE__)) . '/languages/'
        );
    }
    
    /**
     * Initialize settings
     */
    private function init_settings() {
        $this->settings = get_option('wpms_settings', $this->default_settings);
        $this->settings = array_merge($this->default_settings, $this->settings);
    }
    
    /**
     * Initialize hooks
     */
    private function init_hooks() {
        register_activation_hook(__FILE__, [$this, 'activate']);
        register_deactivation_hook(__FILE__, [$this, 'deactivate']);
        
        add_action('plugins_loaded', [$this, 'check_requirements']);
        add_action('admin_init', [$this, 'admin_init']);
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_enqueue_scripts', [$this, 'admin_enqueue_scripts']);
        
        // AJAX handlers
        add_action('wp_ajax_wpms_save_settings', [$this, 'ajax_save_settings']);
        add_action('wp_ajax_wpms_start_sync', [$this, 'ajax_start_sync']);
        add_action('wp_ajax_wpms_get_sync_status', [$this, 'ajax_get_sync_status']);
        add_action('wp_ajax_wpms_test_connection', [$this, 'ajax_test_connection']);
    }
    
    /**
     * Detect active multilingual plugin
     */
    private function detect_multilingual_plugin() {
        require_once WPMS_PLUGIN_DIR . 'includes/class-multilingual-handler.php';
        $this->multilingual_handler = new WPMS_Multilingual_Handler();
    }
    
    /**
     * Initialize sync processor
     */
    private function init_sync_processor() {
        require_once WPMS_PLUGIN_DIR . 'includes/class-sync-processor.php';
        $this->sync_processor = new WPMS_Sync_Processor($this->settings, $this->multilingual_handler);
    }
    
    /**
     * Plugin activation
     */
    public function activate() {
        // Create database tables if needed
        $this->create_tables();
        
        // Set default settings
        if (!get_option('wpms_settings')) {
            update_option('wpms_settings', $this->default_settings);
        }
        
        // Schedule cleanup event
        if (!wp_next_scheduled('wpms_cleanup_logs')) {
            wp_schedule_event(time(), 'daily', 'wpms_cleanup_logs');
        }
    }
    
    /**
     * Plugin deactivation
     */
    public function deactivate() {
        // Clear scheduled events
        wp_clear_scheduled_hook('wpms_cleanup_logs');
        wp_clear_scheduled_hook('wpms_process_queue');
        wp_clear_scheduled_hook('wpms_continue_bulk');
        
        // Clean up temporary options
        delete_option('wpms_sync_status');
        delete_option('wpms_background_queue');
    }
    
    /**
     * Create plugin tables
     */
    private function create_tables() {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'wpms_sync_log';
        
        $charset_collate = $wpdb->get_charset_collate();
        
        $sql = "CREATE TABLE $table_name (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            post_id bigint(20) NOT NULL,
            meta_key varchar(255) NOT NULL,
            action varchar(50) NOT NULL,
            status varchar(20) NOT NULL,
            message text,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY post_id (post_id),
            KEY meta_key (meta_key),
            KEY created_at (created_at)
        ) $charset_collate;";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
    }
    
    /**
     * Check plugin requirements
     */
    public function check_requirements() {
        if (!$this->multilingual_handler || !$this->multilingual_handler->is_active()) {
            add_action('admin_notices', [$this, 'multilingual_missing_notice']);
        }
    }
    
    /**
     * Admin initialization
     */
    public function admin_init() {
        // Register settings
        register_setting('wpms_settings', 'wpms_settings', [$this, 'validate_settings']);
    }
    
    /**
     * Add admin menu
     */
    public function add_admin_menu() {
        add_options_page(
            __('WP Meta Sync', 'wp-meta-sync'),
            __('WP Meta Sync', 'wp-meta-sync'),
            'manage_options',
            'wp-meta-sync',
            [$this, 'admin_page']
        );
    }
    
    /**
     * Enqueue admin scripts and styles
     */
    public function admin_enqueue_scripts($hook) {
        if ($hook !== 'settings_page_wp-meta-sync') {
            return;
        }
        
        wp_enqueue_script(
            'wpms-admin',
            WPMS_PLUGIN_URL . 'assets/js/admin.js',
            ['jquery'],
            WPMS_VERSION,
            true
        );
        
        wp_enqueue_style(
            'wpms-admin',
            WPMS_PLUGIN_URL . 'assets/css/admin.css',
            [],
            WPMS_VERSION
        );
        
        wp_localize_script('wpms-admin', 'wpms_ajax', [
            'url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('wpms_nonce'),
            'strings' => [
                'saving' => __('Saving...', 'wp-meta-sync'),
                'saved' => __('Settings saved!', 'wp-meta-sync'),
                'error' => __('Error occurred', 'wp-meta-sync'),
                'sync_started' => __('Sync started', 'wp-meta-sync'),
                'testing' => __('Testing...', 'wp-meta-sync'),
                'connection_ok' => __('Connection OK', 'wp-meta-sync'),
                'confirm_sync' => __('This will sync all posts. Continue?', 'wp-meta-sync')
            ]
        ]);
    }
    
    /**
     * Admin page
     */
    public function admin_page() {
        $active_plugin = $this->multilingual_handler ? $this->multilingual_handler->get_active_plugin() : null;
        ?>
        <div class="wrap" id="wpms-admin">
            <h1><?php _e('WP Meta Sync', 'wp-meta-sync'); ?></h1>
            
            <?php if (!$active_plugin): ?>
                <div class="notice notice-error">
                    <p><?php _e('A multilingual plugin is required for this plugin to work. Supported plugins: Polylang, WPML, qTranslate-X, MultilingualPress.', 'wp-meta-sync'); ?></p>
                </div>
            <?php else: ?>
                
                <div class="notice notice-info">
                    <p>
                        <?php printf(__('Active multilingual plugin: %s', 'wp-meta-sync'), '<strong>' . esc_html($active_plugin['name']) . '</strong>'); ?>
                    </p>
                </div>
                
                <div class="nav-tab-wrapper">
                    <a href="#general" class="nav-tab nav-tab-active"><?php _e('General Settings', 'wp-meta-sync'); ?></a>
                    <a href="#sync" class="nav-tab"><?php _e('Synchronization', 'wp-meta-sync'); ?></a>
                    <a href="#performance" class="nav-tab"><?php _e('Performance', 'wp-meta-sync'); ?></a>
                    <a href="#logs" class="nav-tab"><?php _e('Logs & Debug', 'wp-meta-sync'); ?></a>
                </div>
                
                <form method="post" action="" id="wpms-settings-form">
                    <?php wp_nonce_field('wpms_settings', 'wpms_nonce'); ?>
                    
                    <!-- General Settings Tab -->
                    <div id="general" class="tab-content tab-content-active">
                        <table class="form-table">
                            <tr>
                                <th scope="row"><?php _e('Meta Fields to Sync', 'wp-meta-sync'); ?></th>
                                <td>
                                    <textarea name="sync_meta_keys" id="sync_meta_keys" rows="8" cols="50" class="large-text"><?php echo esc_textarea(implode("\n", $this->settings['sync_meta_keys'])); ?></textarea>
                                    <p class="description">
                                        <?php _e('Enter one meta field key per line. These fields will be synchronized between post translations.', 'wp-meta-sync'); ?>
                                    </p>
                                    <p class="description">
                                        <strong><?php _e('Common fields:', 'wp-meta-sync'); ?></strong>
                                        <code>_thumbnail_id</code>, <code>_wp_page_template</code>, <code>custom_field_name</code>
                                    </p>
                                </td>
                            </tr>
                            
                            <tr>
                                <th scope="row"><?php _e('Post Types to Sync', 'wp-meta-sync'); ?></th>
                                <td>
                                    <?php
                                    $post_types = get_post_types(['public' => true], 'objects');
                                    foreach ($post_types as $post_type):
                                    ?>
                                        <label>
                                            <input type="checkbox" name="sync_post_types[]" value="<?php echo esc_attr($post_type->name); ?>" 
                                                   <?php checked(in_array($post_type->name, $this->settings['sync_post_types'])); ?>>
                                            <?php echo esc_html($post_type->label); ?> (<?php echo esc_html($post_type->name); ?>)
                                        </label><br>
                                    <?php endforeach; ?>
                                    <p class="description">
                                        <?php _e('Select which post types should have their meta fields synchronized.', 'wp-meta-sync'); ?>
                                    </p>
                                </td>
                            </tr>
                            
                            <tr>
                                <th scope="row"><?php _e('Auto Sync', 'wp-meta-sync'); ?></th>
                                <td>
                                    <label>
                                        <input type="checkbox" name="auto_sync" value="1" <?php checked($this->settings['auto_sync']); ?>>
                                        <?php _e('Automatically sync meta fields when posts are saved', 'wp-meta-sync'); ?>
                                    </label>
                                    <p class="description">
                                        <?php _e('When enabled, meta fields will be synchronized automatically when you save posts.', 'wp-meta-sync'); ?>
                                    </p>
                                </td>
                            </tr>
                        </table>
                    </div>
                    
                    <!-- Synchronization Tab -->
                    <div id="sync" class="tab-content">
                        <h2><?php _e('Manual Synchronization', 'wp-meta-sync'); ?></h2>
                        
                        <div class="wpms-sync-section">
                            <div class="wpms-sync-stats">
                                <div class="wpms-stat-box">
                                    <h3><?php _e('Statistics', 'wp-meta-sync'); ?></h3>
                                    <div id="sync-stats">
                                        <?php $this->display_sync_stats(); ?>
                                    </div>
                                </div>
                                
                                <div class="wpms-stat-box">
                                    <h3><?php _e('Current Status', 'wp-meta-sync'); ?></h3>
                                    <div id="sync-status">
                                        <p><?php _e('Ready', 'wp-meta-sync'); ?></p>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="wpms-sync-controls">
                                <button type="button" id="start-full-sync" class="button button-primary button-large">
                                    <?php _e('Start Full Synchronization', 'wp-meta-sync'); ?>
                                </button>
                                
                                <button type="button" id="test-connection" class="button button-secondary">
                                    <?php _e('Test Connection', 'wp-meta-sync'); ?>
                                </button>
                                
                                <div id="sync-progress" style="display:none;">
                                    <div class="wpms-progress-bar">
                                        <div class="wpms-progress-fill" id="progress-fill"></div>
                                    </div>
                                    <div class="wpms-progress-text" id="progress-text"></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Performance Tab -->
                    <div id="performance" class="tab-content">
                        <table class="form-table">
                            <tr>
                                <th scope="row"><?php _e('Batch Size', 'wp-meta-sync'); ?></th>
                                <td>
                                    <input type="number" name="batch_size" value="<?php echo esc_attr($this->settings['batch_size']); ?>" 
                                           min="10" max="200" step="10">
                                    <p class="description">
                                        <?php _e('Number of posts to process in each batch. Larger values = faster processing, but higher server load.', 'wp-meta-sync'); ?>
                                        <br>
                                        <strong><?php _e('Recommended:', 'wp-meta-sync'); ?></strong>
                                        <?php _e('50 for shared hosting, 100+ for VPS/dedicated servers', 'wp-meta-sync'); ?>
                                    </p>
                                </td>
                            </tr>
                            
                            <tr>
                                <th scope="row"><?php _e('Max Execution Time', 'wp-meta-sync'); ?></th>
                                <td>
                                    <input type="number" name="max_execution_time" value="<?php echo esc_attr($this->settings['max_execution_time']); ?>" 
                                           min="10" max="60" step="5">
                                    <span><?php _e('seconds', 'wp-meta-sync'); ?></span>
                                    <p class="description">
                                        <?php _e('Maximum time for each sync operation. Script will automatically continue in background if needed.', 'wp-meta-sync'); ?>
                                    </p>
                                </td>
                            </tr>
                            
                            <tr>
                                <th scope="row"><?php _e('Background Processing', 'wp-meta-sync'); ?></th>
                                <td>
                                    <label>
                                        <input type="checkbox" name="background_processing" value="1" <?php checked($this->settings['background_processing']); ?>>
                                        <?php _e('Enable background processing for large operations', 'wp-meta-sync'); ?>
                                    </label>
                                    <p class="description">
                                        <?php _e('Uses WordPress cron to process large sync operations in the background.', 'wp-meta-sync'); ?>
                                    </p>
                                </td>
                            </tr>
                            
                            <tr>
                                <th scope="row"><?php _e('Cache Translations', 'wp-meta-sync'); ?></th>
                                <td>
                                    <label>
                                        <input type="checkbox" name="cache_translations" value="1" <?php checked($this->settings['cache_translations']); ?>>
                                        <?php _e('Cache post translations to improve performance', 'wp-meta-sync'); ?>
                                    </label>
                                    <p class="description">
                                        <?php _e('Recommended for sites with many posts. Cache is automatically cleared every hour.', 'wp-meta-sync'); ?>
                                    </p>
                                </td>
                            </tr>
                        </table>
                    </div>
                    
                    <!-- Logs & Debug Tab -->
                    <div id="logs" class="tab-content">
                        <table class="form-table">
                            <tr>
                                <th scope="row"><?php _e('Debug Mode', 'wp-meta-sync'); ?></th>
                                <td>
                                    <label>
                                        <input type="checkbox" name="debug_mode" value="1" <?php checked($this->settings['debug_mode']); ?>>
                                        <?php _e('Enable debug logging', 'wp-meta-sync'); ?>
                                    </label>
                                    <p class="description">
                                        <?php _e('Log detailed information about sync operations. Logs are stored in database and cleaned up daily.', 'wp-meta-sync'); ?>
                                    </p>
                                </td>
                            </tr>
                        </table>
                        
                        <h3><?php _e('Recent Sync Log', 'wp-meta-sync'); ?></h3>
                        <div id="sync-log">
                            <?php $this->display_sync_log(); ?>
                        </div>
                        
                        <p>
                            <button type="button" id="clear-log" class="button button-secondary">
                                <?php _e('Clear Log', 'wp-meta-sync'); ?>
                            </button>
                            <button type="button" id="refresh-log" class="button button-secondary">
                                <?php _e('Refresh', 'wp-meta-sync'); ?>
                            </button>
                        </p>
                    </div>
                    
                    <p class="submit">
                        <input type="submit" name="submit" id="submit" class="button button-primary" 
                               value="<?php _e('Save Settings', 'wp-meta-sync'); ?>">
                    </p>
                </form>
                
            <?php endif; ?>
        </div>
        <?php
    }
    
    /**
     * Display sync statistics
     */
    private function display_sync_stats() {
        global $wpdb;
        
        $post_types_str = "'" . implode("', '", array_map('esc_sql', $this->settings['sync_post_types'])) . "'";
        
        $total_posts = $wpdb->get_var("
            SELECT COUNT(*) FROM {$wpdb->posts} 
            WHERE post_type IN ($post_types_str) 
            AND post_status IN ('publish', 'draft', 'private')
        ");
        
        $queue_size = count(get_option('wpms_background_queue', []));
        
        $last_sync = get_option('wpms_last_full_sync', __('Never', 'wp-meta-sync'));
        if ($last_sync !== __('Never', 'wp-meta-sync')) {
            $last_sync = date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $last_sync);
        }
        
        echo '<ul>';
        printf('<li><strong>%s:</strong> %s</li>', __('Total Posts', 'wp-meta-sync'), number_format($total_posts));
        printf('<li><strong>%s:</strong> %s</li>', __('Queue Size', 'wp-meta-sync'), number_format($queue_size));
        printf('<li><strong>%s:</strong> %s</li>', __('Last Full Sync', 'wp-meta-sync'), $last_sync);
        echo '</ul>';
    }
    
    /**
     * Display sync log
     */
    private function display_sync_log() {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'wpms_sync_log';
        $logs = $wpdb->get_results("
            SELECT * FROM $table_name 
            ORDER BY created_at DESC 
            LIMIT 50
        ");
        
        if (empty($logs)) {
            echo '<p>' . __('No log entries found.', 'wp-meta-sync') . '</p>';
            return;
        }
        
        echo '<table class="wp-list-table widefat fixed striped">';
        echo '<thead>';
        echo '<tr>';
        echo '<th>' . __('Date', 'wp-meta-sync') . '</th>';
        echo '<th>' . __('Post ID', 'wp-meta-sync') . '</th>';
        echo '<th>' . __('Meta Key', 'wp-meta-sync') . '</th>';
        echo '<th>' . __('Action', 'wp-meta-sync') . '</th>';
        echo '<th>' . __('Status', 'wp-meta-sync') . '</th>';
        echo '<th>' . __('Message', 'wp-meta-sync') . '</th>';
        echo '</tr>';
        echo '</thead>';
        echo '<tbody>';
        
        foreach ($logs as $log) {
            echo '<tr>';
            echo '<td>' . esc_html(date_i18n('Y-m-d H:i:s', strtotime($log->created_at))) . '</td>';
            echo '<td><a href="' . get_edit_post_link($log->post_id) . '">' . esc_html($log->post_id) . '</a></td>';
            echo '<td><code>' . esc_html($log->meta_key) . '</code></td>';
            echo '<td>' . esc_html($log->action) . '</td>';
            echo '<td><span class="status-' . esc_attr($log->status) . '">' . esc_html($log->status) . '</span></td>';
            echo '<td>' . esc_html($log->message) . '</td>';
            echo '</tr>';
        }
        
        echo '</tbody>';
        echo '</table>';
    }
    
    /**
     * Validate settings
     */
    public function validate_settings($input) {
        $validated = [];
        
        // Validate meta keys
        if (isset($input['sync_meta_keys'])) {
            $meta_keys = explode("\n", $input['sync_meta_keys']);
            $meta_keys = array_map('trim', $meta_keys);
            $meta_keys = array_filter($meta_keys);
            $validated['sync_meta_keys'] = $meta_keys;
        }
        
        // Validate post types
        $validated['sync_post_types'] = isset($input['sync_post_types']) ? (array)$input['sync_post_types'] : [];
        
        // Validate numeric values
        $validated['batch_size'] = max(10, min(200, intval($input['batch_size'] ?? 50)));
        $validated['max_execution_time'] = max(10, min(60, intval($input['max_execution_time'] ?? 25)));
        
        // Validate checkboxes
        $validated['auto_sync'] = !empty($input['auto_sync']);
        $validated['background_processing'] = !empty($input['background_processing']);
        $validated['cache_translations'] = !empty($input['cache_translations']);
        $validated['debug_mode'] = !empty($input['debug_mode']);
        
        // Keep multilingual plugin setting
        $validated['multilingual_plugin'] = $this->settings['multilingual_plugin'];
        
        return $validated;
    }
    
    /**
     * AJAX: Save settings
     */
    public function ajax_save_settings() {
        check_ajax_referer('wpms_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'wp-meta-sync'));
        }
        
        $settings = $this->validate_settings($_POST);
        update_option('wpms_settings', $settings);
        $this->settings = $settings;
        
        // Reinitialize sync processor with new settings
        if ($this->sync_processor) {
            $this->sync_processor->update_settings($settings);
        }
        
        wp_send_json_success(__('Settings saved successfully!', 'wp-meta-sync'));
    }
    
    /**
     * AJAX: Start sync
     */
    public function ajax_start_sync() {
        check_ajax_referer('wpms_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'wp-meta-sync'));
        }
        
        if (!$this->sync_processor) {
            wp_send_json_error(__('Sync processor not available', 'wp-meta-sync'));
        }
        
        $result = $this->sync_processor->start_bulk_sync();
        
        if ($result) {
            update_option('wpms_last_full_sync', time());
            wp_send_json_success([
                'message' => __('Synchronization started successfully!', 'wp-meta-sync'),
                'processed' => $result
            ]);
        } else {
            wp_send_json_error(__('Failed to start synchronization', 'wp-meta-sync'));
        }
    }
    
    /**
     * AJAX: Get sync status
     */
    public function ajax_get_sync_status() {
        check_ajax_referer('wpms_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'wp-meta-sync'));
        }
        
        $status = get_option('wpms_sync_status', []);
        $queue_size = count(get_option('wpms_background_queue', []));
        
        wp_send_json_success([
            'status' => $status,
            'queue_size' => $queue_size,
            'is_running' => !empty($status['total']) && $status['processed'] < $status['total']
        ]);
    }
    
    /**
     * AJAX: Test connection
     */
    public function ajax_test_connection() {
        check_ajax_referer('wpms_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'wp-meta-sync'));
        }
        
        $tests = [
            'multilingual' => $this->multilingual_handler && $this->multilingual_handler->is_active(),
            'database' => $this->test_database_connection(),
            'cron' => $this->test_cron_functionality()
        ];
        
        wp_send_json_success([
            'tests' => $tests,
            'overall' => !in_array(false, $tests, true)
        ]);
    }
    
    /**
     * Test database connection
     */
    private function test_database_connection() {
        global $wpdb;
        $result = $wpdb->get_var("SELECT 1");
        return $result === '1';
    }
    
    /**
     * Test cron functionality
     */
    private function test_cron_functionality() {
        return !defined('DISABLE_WP_CRON') || !DISABLE_WP_CRON;
    }
    
    /**
     * Multilingual plugin missing notice
     */
    public function multilingual_missing_notice() {
        ?>
        <div class="notice notice-error">
            <p>
                <strong><?php _e('WP Meta Sync', 'wp-meta-sync'); ?>:</strong>
                <?php _e('This plugin requires a multilingual plugin to be installed and activated. Supported: Polylang, WPML, qTranslate-X, MultilingualPress.', 'wp-meta-sync'); ?>
            </p>
        </div>
        <?php
    }
    
    /**
     * Get plugin settings
     */
    public function get_settings() {
        return $this->settings;
    }
    
    /**
     * Get sync processor
     */
    public function get_sync_processor() {
        return $this->sync_processor;
    }
    
    /**
     * Get multilingual handler
     */
    public function get_multilingual_handler() {
        return $this->multilingual_handler;
    }
}

// Initialize plugin
add_action('plugins_loaded', function() {
    WPMetaSyncPlugin::get_instance();
});

/**
 * API Functions
 */

/**
 * Add meta field for synchronization
 */
function wpms_add_sync_meta_key($meta_key) {
    $plugin = WPMetaSyncPlugin::get_instance();
    $processor = $plugin->get_sync_processor();
    if ($processor) {
        $processor->add_sync_meta_key($meta_key);
    }
}

/**
 * Remove meta field from synchronization
 */
function wpms_remove_sync_meta_key($meta_key) {
    $plugin = WPMetaSyncPlugin::get_instance();
    $processor = $plugin->get_sync_processor();
    if ($processor) {
        $processor->remove_sync_meta_key($meta_key);
    }
}

/**
 * Force sync post meta fields
 */
function wpms_sync_post_meta($post_id) {
    $plugin = WPMetaSyncPlugin::get_instance();
    $processor = $plugin->get_sync_processor();
    if ($processor) {
        return $processor->sync_post_meta_optimized($post_id);
    }
    return false;
}

/**
 * Get sync queue size
 */
function wpms_get_queue_size() {
    return count(get_option('wpms_background_queue', []));
}

/**
 * Uninstall hook to clean up data
 */
register_uninstall_hook(__FILE__, 'wpms_uninstall');

function wpms_uninstall() {
    // Remove options
    delete_option('wpms_settings');
    delete_option('wpms_sync_status');
    delete_option('wpms_background_queue');
    delete_option('wpms_last_full_sync');
    
    // Remove scheduled events
    wp_clear_scheduled_hook('wpms_cleanup_logs');
    wp_clear_scheduled_hook('wpms_process_queue');
    wp_clear_scheduled_hook('wpms_continue_bulk');
    
    // Remove log table (optional - uncomment if you want to remove logs on uninstall)
    
    global $wpdb;
    $table_name = $wpdb->prefix . 'wpms_sync_log';
    $wpdb->query("DROP TABLE IF EXISTS {$table_name}");
    
}

/**
 * Add settings link to plugins page
 */
add_filter('plugin_action_links_' . plugin_basename(__FILE__), function($links) {
    $settings_link = '<a href="' . admin_url('options-general.php?page=wp-meta-sync') . '">' . 
                     __('Settings', 'wp-meta-sync') . '</a>';
    array_unshift($links, $settings_link);
    return $links;
});