<?php
/**
 * Plugin Name: SyncFluently – Connector for Printful with FluentCart
 * Description: Connect Printful to FluentCart, import products and submit paid orders for fulfillment.
 * Version: 1.0.5
 * Requires at least: 6.5
 * Requires PHP: 8.0
 * Author: SyncFluently
 * Author URI: https://printfluently.com/
 * License: GPL-2.0-or-later
 * Text Domain: syncfluently
 * Requires Plugins: fluent-cart
 */
if (!defined('ABSPATH')) exit;
// Refuse activation if the commercial edition is already active.
register_activation_hook(__FILE__, static function($network_wide){
    if ($network_wide || is_multisite()) wp_die(esc_html__('SyncFluently supports single-site installations only.', 'syncfluently'));
    if (defined('FCPF_VERSION') || class_exists('FCPF_Plugin') || in_array('printful-for-fluentcart/printful-for-fluentcart.php', (array)get_option('active_plugins', []), true)) wp_die(esc_html__('Please deactivate the other connector edition before activating SyncFluently. Do not delete or reset either edition.', 'syncfluently') . '<p><a href="' . esc_url(self_admin_url('plugins.php')) . '">' . esc_html__('Return to Installed Plugins', 'syncfluently') . '</a></p>', '', ['back_link' => false ]);
    // Activation creates local storage only. It does not connect to a supplier,
    // migrate credentials, submit orders, or start a remote request.
    foreach (['schema','order-store','audit','logger'] as $part) {
        require_once plugin_dir_path(__FILE__).'includes/class-fcpf-'.$part.'.php';
    }
    $orders = FCPF_Order_Store::install();
    $audit = FCPF_Audit::install();
    $logs = FCPF_Logger::install();
    if (!$orders || !$audit || !$logs) {
        wp_die(esc_html__('SyncFluently could not initialize its database tables. Check database permissions and try activation again. Existing data has not been deleted.', 'syncfluently'), '', ['back_link' => true]);
    }
    require_once plugin_dir_path(__FILE__).'includes/class-fcpf-free-maintenance.php';
    FCPF_Free_Maintenance::boot();
});
// Load after the commercial plugin so shared identifiers cannot collide.
add_action('plugins_loaded', static function(){
    if (defined('FCPF_VERSION') || class_exists('FCPF_Plugin') || is_multisite()) {
        add_action('admin_notices', static function(){echo '<div class="notice notice-warning"><p>'.esc_html__('SyncFluently is not running while another connector edition is loaded. Deactivate that edition before using SyncFluently. Do not delete or reset either edition.', 'syncfluently').'</p></div>';});
        return;
    }
    define('FCPF_VERSION','1.0.5'); define('FCPF_FILE',__FILE__); define('FCPF_DIR',plugin_dir_path(__FILE__));
    foreach (['schema','security','logger','api','oauth','mapping','checkout-safety','products','shipping-orchestrator','shipping-provider-collector','shipping','audit','order-store','orders','scheduler','webhooks','carrier-registry-adapter'] as $part) require_once FCPF_DIR.'includes/class-fcpf-'.$part.'.php';
    if (!class_exists('FluentCart\App\Models\Order')) {add_action('admin_notices',static function(){echo '<div class="notice notice-error"><p>'.esc_html__('SyncFluently requires FluentCart to be active.', 'syncfluently').'</p></div>';});return;}
    FCPF_Checkout_Safety::boot();
    $sodium = function_exists('sodium_crypto_secretbox') && function_exists('sodium_crypto_secretbox_open');
    $openssl = function_exists('openssl_encrypt') && function_exists('openssl_decrypt')
        && function_exists('openssl_get_cipher_methods') && in_array('aes-256-gcm',openssl_get_cipher_methods(),true);
    if (!$sodium && !$openssl) {
        add_action('admin_notices',static function(){echo '<div class="notice notice-error"><p>'.esc_html__('SyncFluently needs PHP Sodium or OpenSSL to securely store connection credentials.', 'syncfluently').'</p></div>';});
        return;
    }
    if (!get_option('fcpf_webhook_secret')) add_option('fcpf_webhook_secret',wp_generate_password(48,false,false),'',false);
    if (!FCPF_Security::migrate_legacy_credentials()) {add_action('admin_notices',static function(){echo '<div class="notice notice-error"><p>'.esc_html__('SyncFluently credential migration failed. Check encryption support.', 'syncfluently').'</p></div>';});return;}
    $orders = FCPF_Order_Store::ensure();
    $audit = FCPF_Audit::ensure();
    $logs = $orders && $audit && FCPF_Logger::ensure();
    if (!$orders || !$audit || !$logs) {
        add_action('admin_notices',static function(){echo '<div class="notice notice-error"><p>'.esc_html__('SyncFluently could not initialize its database tables or migrate its stored logs. Fulfillment is unavailable until storage is repaired. Pause checkout and check database permissions; initialization will retry on the next request.', 'syncfluently').'</p></div>';});
        return;
    }
    require_once FCPF_DIR.'includes/class-fcpf-free-maintenance.php';
    FCPF_Free_Maintenance::boot();
    FCPF_OAuth::instance(); FCPF_Products::instance();
    $bridge=class_exists('FluentCart\App\Modules\Shipping\Carriers\Core\AbstractShippingCarrier') && class_exists('FluentCart\App\Modules\Shipping\Carriers\Core\BaseCarrierSettings');
    if ($bridge) require_once FCPF_DIR.'includes/class-fcpf-shipping-bridge-v3.php';
    FCPF_Checkout_Safety::ready();
    FCPF_Shipping::instance(); if ($bridge) FCPF_Shipping_Bridge_V3::boot();
    FCPF_Orders::instance(); FCPF_Scheduler::instance(); FCPF_Webhooks::instance();
    require_once FCPF_DIR.'includes/free-tracking.php'; FCPF_Free_Tracking::instance();
    require_once FCPF_DIR.'includes/free-admin.php';
},21);
register_deactivation_hook(__FILE__,static function(){if (defined('FCPF_FILE') && FCPF_FILE===__FILE__) {wp_clear_scheduled_hook('fcpf_daily_cleanup');delete_transient('fcpf_broker_access');}});
