<?php
/**
 * Plugin Name: Cuando Quieras para WooCommerce
 * Description: Conecta la tienda, importa pedidos y registra pagos confirmados por Cuando Quieras.
 * Version: 0.3.1
 * Requires at least: 6.7
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * Text Domain: cuando-quieras-woocommerce
 */

namespace CQWC;

defined('ABSPATH') || exit;

const CQWC_PLUGIN_FILE = __FILE__;
const CQWC_PLUGIN_VERSION = '0.3.1';

require_once __DIR__ . '/includes/api.php';
require_once __DIR__ . '/includes/admin.php';
require_once __DIR__ . '/includes/orders.php';
require_once __DIR__ . '/includes/payments.php';

add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            __FILE__,
            true
        );
    }
});

add_action('plugins_loaded', static function (): void {
    if (!class_exists(\WooCommerce::class)) {
        return;
    }

    require_once __DIR__ . '/includes/gateway.php';
    add_filter('woocommerce_payment_gateways', static function (array $gateways): array {
        $gateways[] = Codi_Gateway::class;
        return $gateways;
    });
    add_action('woocommerce_blocks_payment_method_type_registration', static function ($registry): void {
        require_once __DIR__ . '/includes/gateway-blocks.php';
        $registry->register(new Codi_Blocks());
    });
    add_action('wp_enqueue_scripts', static function (): void {
        if (is_checkout()) {
            wp_enqueue_script('cqwc-codi-classic', plugins_url('assets/codi-classic.js', CQWC_PLUGIN_FILE),
                ['jquery'], CQWC_PLUGIN_VERSION, true);
        }
    });
    add_action('woocommerce_thankyou_' . CODI_GATEWAY, __NAMESPACE__ . '\display_codi_instructions');

    add_action('admin_menu', __NAMESPACE__ . '\register_admin_page');
    add_action('admin_post_cqwc_start_connection', __NAMESPACE__ . '\start_plugin_connection');
    add_action('admin_init', __NAMESPACE__ . '\finish_plugin_connection');
    add_action('rest_api_init', __NAMESPACE__ . '\register_connection_attempt_route');
    add_action('admin_post_cqwc_connect', __NAMESPACE__ . '\handle_connect');
    add_action('admin_post_cqwc_import', __NAMESPACE__ . '\handle_import');
    add_action('woocommerce_checkout_order_processed', __NAMESPACE__ . '\queue_order');
    add_action('woocommerce_store_api_checkout_order_processed', static function (\WC_Order $order): void {
        queue_order($order->get_id());
    });
    add_action(IMPORT_HOOK, __NAMESPACE__ . '\run_import', 10, 2);
    add_action('rest_api_init', __NAMESPACE__ . '\register_payment_route');
});
