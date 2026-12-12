<?php

namespace CQWC;

defined('ABSPATH') || exit;

function register_payment_route(): void
{
    register_rest_route('cuando-quieras/v1', '/payments', [
        'methods' => \WP_REST_Server::CREATABLE,
        'permission_callback' => __NAMESPACE__ . '\verify_payment_signature',
        'callback' => __NAMESPACE__ . '\receive_payment',
    ]);
}

function signing_key(mixed $secret): string|false
{
    if (!is_string($secret) || !str_starts_with($secret, 'whsec_')) {
        return false;
    }

    $encoded = substr($secret, 6);
    $key = base64_decode($encoded, true);
    return $key !== false && strlen($key) === 32 && base64_encode($key) === $encoded ? $key : false;
}

function verify_payment_signature(\WP_REST_Request $request, ?array $linked_store = null): true|\WP_Error
{
    $key = signing_key(($linked_store ?? connection())['webhook_secret'] ?? null);
    if ($key === false) {
        return new \WP_Error('cqwc_webhook_unavailable', 'La sincronización de pagos aún no está habilitada.', ['status' => 503]);
    }

    $id = (string) $request->get_header('webhook-id');
    $timestamp = (string) $request->get_header('webhook-timestamp');
    $signature = (string) $request->get_header('webhook-signature');
    $body = $request->get_body();

    if (strlen($body) > 16384 || strlen($signature) > 1024
        || !preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $id)
        || !preg_match('/\A[1-9][0-9]{0,11}\z/', $timestamp)
        || abs(time() - (int) $timestamp) > 300) {
        return new \WP_Error('cqwc_invalid_signature', 'Firma de pago inválida.', ['status' => 401]);
    }

    $expected = 'v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $body, $key, true));
    foreach (explode(' ', trim($signature)) as $candidate) {
        if (hash_equals($expected, $candidate)) {
            return true;
        }
    }

    return new \WP_Error('cqwc_invalid_signature', 'Firma de pago inválida.', ['status' => 401]);
}

function invalid_payment_event(): \WP_Error
{
    return new \WP_Error('cqwc_invalid_payment', 'La confirmación del pago tiene datos inválidos.', ['status' => 400]);
}

function receive_payment(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
{
    $event = json_decode($request->get_body(), true, 16);
    if (!is_array($event)) {
        return invalid_payment_event();
    }

    $external_id = $event['externalOrderId'] ?? null;
    $id = is_string($external_id) ? (int) $external_id : 0;
    $amount = $event['amount'] ?? null;
    $paid_at = $event['paidAt'] ?? null;
    if (($event['type'] ?? null) !== 'order.paid' || !uuid_is_valid($event['storeId'] ?? null)
        || $id < 1 || (string) $id !== $external_id
        || !internal_order_id_is_valid($event['orderId'] ?? null) || !uuid_is_valid($event['paymentRequestId'] ?? null)
        || !is_int($amount) || $amount < 1 || $amount > 100_000_000 || ($event['currency'] ?? null) !== 'MXN'
        || !is_string($paid_at) || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z\z/', $paid_at)) {
        return invalid_payment_event();
    }

    try {
        $date = new \DateTimeImmutable($paid_at);
        $date_errors = \DateTimeImmutable::getLastErrors();
    } catch (\Exception) {
        return invalid_payment_event();
    }
    $paid_at = $date->getTimestamp();
    if (!empty($date_errors['warning_count']) || !empty($date_errors['error_count']) || $paid_at <= 0 || $paid_at > time() + 300) {
        return invalid_payment_event();
    }

    return with_lock('order:' . $id, static function () use ($request, $event, $id, $amount, $paid_at): \WP_REST_Response|\WP_Error {
        // Recheck the current signing key after waiting for the lock, including a reconnect during delivery.
        $connection = connection();
        $verified = verify_payment_signature($request, $connection);
        if (is_wp_error($verified)) {
            return $verified;
        }
        if (($connection['store_id'] ?? '') !== $event['storeId']) {
            return new \WP_Error('cqwc_payment_store_mismatch', 'La confirmación no corresponde a esta tienda.', ['status' => 403]);
        }

        $order = wc_get_order($id);
        if (!$order instanceof \WC_Order || $order->get_type() !== 'shop_order') {
            return new \WP_Error('cqwc_payment_order_missing', 'El pedido de WooCommerce no existe.', ['status' => 404]);
        }

        $link = order_link($order);
        if (($link['order_id'] ?? '') !== $event['orderId'] || ($link['store_id'] ?? '') !== $event['storeId']
            || ($link['api_url'] ?? '') !== $connection['api_url']) {
            return new \WP_Error('cqwc_payment_order_mismatch', 'La confirmación no corresponde al pedido vinculado.', ['status' => 409]);
        }
        if ($order->get_currency() !== $event['currency'] || minor_amount($order) !== $amount) {
            return new \WP_Error('cqwc_payment_amount_mismatch', 'La moneda o el importe del pedido cambió. Revisa el pago.', ['status' => 409]);
        }

        $transaction = 'cq-' . $event['paymentRequestId'];
        if ($order->get_transaction_id() === $transaction && $order->get_date_paid()) {
            return new \WP_REST_Response(['status' => 'already_applied'], 200);
        }
        if (!can_import($order)) {
            return new \WP_Error('cqwc_payment_order_not_payable', 'El pedido ya registra otro pago o dejó de estar en espera.', ['status' => 409]);
        }

        $order->set_date_paid($paid_at);
        $order->set_payment_method('cuando_quieras');
        $order->set_payment_method_title('Cuando Quieras (CoDi)');
        $order->payment_complete($transaction);
        $saved = wc_get_order($id);
        if (!$saved instanceof \WC_Order || $saved->get_transaction_id() !== $transaction || !$saved->get_date_paid()) {
            return new \WP_Error('cqwc_payment_save_failed', 'WooCommerce no pudo registrar el pago. Reintenta la confirmación.', ['status' => 503]);
        }

        return new \WP_REST_Response(['status' => 'applied'], 200);
    });
}
