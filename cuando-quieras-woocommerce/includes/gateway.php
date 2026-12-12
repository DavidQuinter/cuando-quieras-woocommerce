<?php

namespace CQWC;

defined('ABSPATH') || exit;

const CODI_GATEWAY = 'cuando_quieras';

function checkout_phone(string $selection, string $billing, string $alternate): ?string
{
    $phone = match ($selection) {
        'billing' => $billing,
        'alternate' => $alternate,
        default => '',
    };
    $phone = preg_replace('/[ ().-]/', '', trim($phone));
    return preg_match('/\A(?:\+?52)?([1-9]\d{9})\z/', $phone, $parts) ? '+52' . $parts[1] : null;
}

function can_offer_codi(): bool
{
    $link = connection();
    return get_woocommerce_currency() === 'MXN'
        && signing_key($link['webhook_secret'] ?? null) !== false;
}

final class Codi_Gateway extends \WC_Payment_Gateway
{
    public function __construct()
    {
        $this->id = CODI_GATEWAY;
        $this->method_title = 'Pago con CoDi';
        $this->method_description = 'Envía una solicitud de pago a la app bancaria del comprador.';
        $this->title = 'Pago con CoDi';
        $this->has_fields = true;
        $this->supports = ['products'];
        $this->init_form_fields();
        $this->init_settings();
        $this->enabled = $this->get_option('enabled', 'no');
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
    }

    public function init_form_fields()
    {
        $this->form_fields = [
            'enabled' => ['title' => 'Habilitar', 'type' => 'checkbox', 'label' => 'Mostrar Pago con CoDi en la tienda', 'default' => 'no'],
        ];
    }

    public function is_available()
    {
        return can_offer_codi() && parent::is_available();
    }

    public function payment_fields()
    {
        $billing = WC()->customer ? WC()->customer->get_billing_phone() : '';
        if (is_checkout_pay_page()) {
            $order = wc_get_order(absint(get_query_var('order-pay')));
            if ($order) $billing = $order->get_billing_phone();
        }
        ?>
        <fieldset>
            <legend>¿A qué número enviamos la solicitud de pago?</legend>
            <p><label><input type="radio" name="cqwc_phone_choice" value="billing" checked>
                Teléfono de facturación <span class="cqwc-billing-phone"><?php echo esc_html($billing); ?></span>
            </label></p>
            <p><label><input type="radio" name="cqwc_phone_choice" value="alternate"> Usar otro número</label></p>
            <p class="cqwc-alternate" hidden><label for="cqwc-phone">Teléfono para CoDi</label><br>
                <input type="tel" name="cqwc_phone_alternate" id="cqwc-phone" autocomplete="tel" maxlength="32">
            </p>
            <p>Al hacer tu pedido recibirás una solicitud para aprobar el pago en tu app bancaria.</p>
        </fieldset>
        <?php
    }

    public function process_payment($order_id)
    {
        $order = wc_get_order($order_id);
        if (!$order || $order->get_payment_method() !== CODI_GATEWAY || !$this->is_available()) {
            wc_add_notice('El pago con CoDi no está disponible para este pedido.', 'error');
            return ['result' => 'failure'];
        }
        if ($order->is_paid()) return $this->received($order);
        $phone = checkout_phone(
            posted_text('cqwc_phone_choice'),
            $order->get_billing_phone(),
            posted_text('cqwc_phone_alternate')
        );
        if ($phone === null) {
            wc_add_notice('Elige un teléfono válido de México de 10 dígitos para recibir el cobro CoDi.', 'error');
            return ['result' => 'failure'];
        }
        $linked = import_order((int) $order_id);
        if (is_wp_error($linked)) {
            wc_add_notice('No se pudo preparar el pedido para CoDi. Verifica los datos e inténtalo otra vez.', 'error');
            return ['result' => 'failure'];
        }
        $connection = connection();
        if ($connection === []) {
            wc_add_notice('El pago con CoDi no está disponible en este momento.', 'error');
            return ['result' => 'failure'];
        }
        $response = api_post('payments', ['externalOrderId' => (string) $order_id, 'phoneNumber' => $phone], $connection['token']);
        $uncertain = is_wp_error($response) && in_array($response->get_error_data()['status'] ?? 0, [0, 408, 500, 502, 504], true);
        if ((is_wp_error($response) && !$uncertain) || (!is_wp_error($response) && ($response['status'] ?? '') === 'FAILED')) {
            wc_add_notice('No se pudo solicitar el cobro CoDi. Si ya recibiste una solicitud en tu app bancaria, revisa tu pedido antes de intentar de nuevo.', 'error');
            return ['result' => 'failure'];
        }

        $result = with_lock('order:' . $order_id, static function () use ($order_id, $uncertain, $response) {
            $current = wc_get_order($order_id);
            if (!$current || !$current->has_status('pending') || $current->get_date_paid()) return;
            $unknown = $uncertain || ($response['status'] ?? '') === 'UNKNOWN';
            $message = match (true) {
                $unknown => 'Solicitud CoDi en verificación. No generes otro cobro para este pedido.',
                ($response['status'] ?? '') === 'QUEUED' => 'Solicitud CoDi programada. En espera de confirmación desde la app bancaria.',
                default => 'Solicitud CoDi enviada. En espera de confirmación desde la app bancaria.',
            };
            $current->update_status('on-hold', $message);
        });
        if (is_wp_error($result)) {
            // A delivered push must never be reported as a failed checkout that can create a new order.
            $order = wc_get_order($order_id) ?: $order;
        }
        return $this->received($order);
    }

    private function received(\WC_Order $order): array
    {
        if (WC()->cart) WC()->cart->empty_cart();
        return ['result' => 'success', 'redirect' => $this->get_return_url($order)];
    }
}

function display_codi_instructions(int $order_id): void
{
    $order = wc_get_order($order_id);
    if (!$order || $order->is_paid()) return;
    $connection = connection();
    $result = $connection === [] ? null : api_post('payments/status', ['externalOrderId' => (string) $order_id], $connection['token']);
    $status = is_array($result) ? ($result['status'] ?? '') : '';
    $message = match ($status) {
        'FAILED' => 'No se pudo enviar la solicitud CoDi. Pide a la tienda que revise este pedido antes de intentar otro cobro.',
        'PAID' => 'El pago ya fue confirmado. WooCommerce está actualizando el pedido.',
        default => 'La solicitud CoDi puede tardar unos segundos. Revisa tu app bancaria para aprobarla; el pedido se actualizará al confirmar el pago.',
    };
    echo '<p>' . esc_html($message) . '</p>';
}
