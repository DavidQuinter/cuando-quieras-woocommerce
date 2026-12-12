<?php

namespace CQWC;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

defined('ABSPATH') || exit;

final class Codi_Blocks extends AbstractPaymentMethodType
{
    protected $name = CODI_GATEWAY;

    public function initialize()
    {
        $this->settings = get_option('woocommerce_' . CODI_GATEWAY . '_settings', []);
    }

    public function is_active()
    {
        return ($this->settings['enabled'] ?? 'no') === 'yes' && can_offer_codi();
    }

    public function get_payment_method_script_handles()
    {
        wp_register_script('cqwc-codi-blocks', plugins_url('assets/codi-blocks.js', CQWC_PLUGIN_FILE),
            ['wc-blocks-registry', 'wp-element'], CQWC_PLUGIN_VERSION, true);
        return ['cqwc-codi-blocks'];
    }
}
