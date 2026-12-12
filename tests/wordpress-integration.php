<?php
/**
 * Run in the local demo with wp eval-file. Uses temporary WooCommerce orders and
 * a simulated NestJS HTTP response, bound only to this WP-CLI process.
 */

namespace CQWC\Tests;

use WP_Error;
use WP_REST_Request;

if (!defined('WP_CLI') || !WP_CLI || wp_parse_url(home_url(), PHP_URL_HOST) !== 'tienda-demo.local') {
    throw new \RuntimeException('Run this suite via WP-CLI on tienda-demo.local.');
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

$code = str_repeat('A', 43);
$token = str_repeat('B', 43);
$store_id = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
$internal_id = 'ord_bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
$payment = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
$raw_key = random_bytes(32);
$option = [];
$order_id = 0;
$requests = [];
$simulated_api = static function ($pre, $args, $url) use (&$requests, &$order_id, $code, $token, $store_id, $internal_id, $raw_key) {
    $operation = basename($url);
    $body = json_decode($args['body'], true);
    $requests[$operation] = ($requests[$operation] ?? 0) + 1;
    check($args['redirection'] === 0 && $args['sslverify'] === true, 'Transport security options.');

    if ($operation === 'pair') {
        check($body === ['code' => $code] && !isset($args['headers']['X-WooCommerce-Store-Token']), 'Pair sends only the code.');
        $status = $requests['pair'] === 1 ? 201 : 401;
        $payload = $status === 201
            ? ['success' => true, 'code' => 'WOOCOMMERCE_STORE_LINKED', 'data' => ['storeId' => $store_id, 'storeToken' => $token]]
            : ['code' => 'UNAUTHORIZED'];
    } elseif ($operation === 'plugin-pair') {
        check($body === ['verifier' => str_repeat('f', 64)], 'Plugin sends its verifier from WordPress.');
        $status = 201;
        $payload = ['success' => true, 'code' => 'WOOCOMMERCE_STORE_LINKED', 'data' => [
            'storeId' => $store_id, 'storeToken' => $token, 'paymentWebhookSecret' => 'whsec_' . base64_encode($raw_key),
        ]];
    } elseif ($operation === 'payments') {
        check($body === ['externalOrderId' => (string) $order_id, 'phoneNumber' => '+525512345678'], 'Checkout sends the billing phone from the order.');
        check($args['headers']['X-WooCommerce-Store-Token'] === $token, 'Checkout authenticates the store.');
        $status = 202;
        $payload = ['success' => true, 'code' => 'WOOCOMMERCE_CODI_REQUESTED', 'data' => ['status' => 'QUEUED']];
    } elseif ($operation === 'orders') {
        check($body === ['externalOrderId' => (string) $order_id], 'Only the external order ID may be sent.');
        check($args['headers']['X-WooCommerce-Store-Token'] === $token, 'Use the stored token.');
        $status = $requests['orders'] === 1 ? 201 : 200;
        $payload = [
            'success' => true,
            'code' => $status === 201 ? 'WOOCOMMERCE_ORDER_IMPORTED' : 'WOOCOMMERCE_ORDER_RETRIEVED',
            'data' => ['id' => $internal_id, 'externalReference' => (string) $order_id, 'currency' => 'MXN'],
        ];
    } else {
        throw new \RuntimeException('Unexpected HTTP operation.');
    }

    return ['response' => ['code' => $status], 'body' => wp_json_encode($payload)];
};
add_filter('pre_http_request', $simulated_api, 10, 3);
add_filter('pre_wp_mail', '__return_true');
$read_fixture = static function ($pre) use (&$option) {
    return $option;
};

// Keep the real connection option untouched but exercise connect() and its storage check.
$test_order = null;
$test_status_changes = 0;
$payment_hook = static function ($id) use (&$order_id, &$test_status_changes): void {
    if ($id === $order_id) {
        ++$test_status_changes;
    }
};
add_action('woocommerce_payment_complete', $payment_hook);
try {
    $test_order = wc_create_order(['status' => 'on-hold', 'created_via' => 'cqwc-integration-test']);
    check($test_order instanceof \WC_Order, 'Test order can be created.');
    $test_order->set_currency('MXN');
    $test_order->set_total('0.01');
    $order_id = $test_order->save();

    // In-process option access lets the suite test persistence semantics without replacing credentials.
    add_filter('pre_option_' . \CQWC\CONNECTION_OPTION, $read_fixture);
    $observe_update = static function ($value, $old) use (&$option) {
        $option = $value;
        return $old; // Prevent the real write.
    };
    add_filter('pre_update_option_' . \CQWC\CONNECTION_OPTION, $observe_update, 10, 2);

    $admins = get_users(['role' => 'administrator', 'number' => 1]);
    check($admins !== [], 'Local administrator exists.');
    wp_set_current_user($admins[0]->ID);
    $screen = static function (): string {
        ob_start();
        \CQWC\render_admin_page();
        return (string) ob_get_clean();
    };
    check(str_contains($screen(), 'Conectar tienda'), 'Pre-pairing screen offers connection.');

    check(\CQWC\connect($code) === true, 'Pair succeeds.');
    $connected = $screen();
    check(str_contains($connected, 'Tienda conectada')
        && str_contains($connected, 'Ver pedidos en Cuando Quieras')
        && str_contains($connected, 'Importar o reenviar un pedido'), 'Connected screen offers dashboard and import.');
    check(\CQWC\connection()['store_id'] === $store_id && \CQWC\connection()['token'] === $token, 'Pair stores the token.');
    check(is_wp_error(\CQWC\connect($code)), 'Reused code fails.');
    check(\CQWC\connection()['token'] === $token, 'Pairing failure preserves the current token.');

    do_action('woocommerce_checkout_order_processed', $order_id);
    do_action('woocommerce_store_api_checkout_order_processed', wc_get_order($order_id));
    check(as_has_scheduled_action(\CQWC\IMPORT_HOOK, [$order_id, 0], \CQWC\IMPORT_GROUP), 'Checkout schedules an import.');
    as_unschedule_action(\CQWC\IMPORT_HOOK, [$order_id, 0], \CQWC\IMPORT_GROUP);

    check(\CQWC\import_order($order_id, true) === $internal_id, 'First import succeeds.');
    check(\CQWC\import_order($order_id, true) === $internal_id, 'Resend returns the same order.');
    check(\CQWC\import_order($order_id) === $internal_id && $requests['orders'] === 2, 'An automatic duplicate skips a known order.');
    check(\CQWC\order_link(wc_get_order($order_id))['order_id'] === $internal_id, 'WooCommerce stores the link.');

    $event = [
        'type' => 'order.paid',
        'storeId' => $store_id,
        'externalOrderId' => (string) $order_id,
        'orderId' => $internal_id,
        'paymentRequestId' => $payment,
        'amount' => 1,
        'currency' => 'MXN',
        'paidAt' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
    $deliver = static function (array $payload, string $id, bool $valid = true, ?int $timestamp = null) use ($raw_key) {
        $timestamp ??= time();
        $body = wp_json_encode($payload);
        $signature = base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $body, $raw_key, true));
        $request = new WP_REST_Request('POST', '/cuando-quieras/v1/payments');
        $request->set_header('Content-Type', 'application/json');
        $request->set_header('webhook-id', $id);
        $request->set_header('webhook-timestamp', (string) $timestamp);
        $request->set_header('webhook-signature', 'v1,' . ($valid ? $signature : 'invalid'));
        $request->set_body($body);
        return rest_do_request($request);
    };
    $assert_unpaid = static function () use ($order_id, &$test_status_changes): void {
        $order = wc_get_order($order_id);
        check($order->has_status('on-hold') && !$order->get_date_paid() && !$order->get_transaction_id(), 'Rejected event leaves order unpaid.');
        check($test_status_changes === 0, 'Rejected event does not trigger payment effects.');
    };

    check($deliver($event, 'unconfigured')->get_status() === 503, 'Receiver stays disabled without a pairing secret.');
    $option['webhook_secret'] = 'whsec_' . base64_encode($raw_key);
    check($deliver($event, 'bad-signature', false)->get_status() === 401, 'Invalid signature is rejected.');
    $assert_unpaid();
    check($deliver($event, 'expired', true, time() - 301)->get_status() === 401, 'Expired signature is rejected.');
    $assert_unpaid();
    check($deliver(['amount' => 2] + $event, 'bad-amount')->get_status() === 409, 'Wrong amount is rejected.');
    $assert_unpaid();
    check($deliver(['storeId' => '00000000-0000-4000-8000-000000000000'] + $event, 'bad-store')->get_status() === 403, 'Wrong store is rejected.');
    check($deliver(['orderId' => 'ord_00000000-0000-4000-8000-000000000000'] + $event, 'bad-order')->get_status() === 409, 'Wrong internal order is rejected.');
    check($deliver(['currency' => 'USD'] + $event, 'bad-currency')->get_status() === 400, 'Unsupported currency is rejected.');
    $assert_unpaid();

    $challenge = hash('sha256', str_repeat('f', 64));
    $lookup = new WP_REST_Request('GET', '/cuando-quieras/v1/connection-attempts/' . $challenge);
    check(rest_do_request($lookup)->get_status() === 404, 'Unknown challenge is rejected.');
    set_transient('cqwc_attempt_' . $challenge, 'active', 60);
    try {
        check(rest_do_request($lookup)->get_data() === ['challenge' => $challenge], 'WordPress proves just the pending challenge.');
    } finally {
        delete_transient('cqwc_attempt_' . $challenge);
    }
    check(\CQWC\exchange_plugin_authorization($payment, str_repeat('f', 64)) === true, 'Plugin exchanges authorization without a manual code.');
    check(\CQWC\connection()['webhook_secret'] === 'whsec_' . base64_encode($raw_key), 'Plugin pairs with the webhook secret.');

    check(\CQWC\checkout_phone('alternate', '55 1234 5678', '55 8765 4321') === '+525587654321', 'Alternate phone overrides billing for CoDi.');
    check(\CQWC\checkout_phone('', '55 1234 5678', '') === null, 'Checkout requires the phone choice.');
    check(\CQWC\checkout_phone('alternate', '55 1234 5678', '1') === null, 'Invalid alternate phone does not fall back to billing.');
    $checkout = wc_get_order($order_id);
    $checkout->set_payment_method(\CQWC\CODI_GATEWAY);
    $checkout->set_billing_phone('55 1234 5678');
    $checkout->set_status('pending');
    $checkout->save();
    $gateway = new \CQWC\Codi_Gateway();
    $gateway->enabled = 'yes';
    $posted = $_POST;
    $_POST = ['cqwc_phone_choice' => 'billing', 'cqwc_phone_alternate' => '5587654321'];
    try {
        check($gateway->process_payment($order_id)['result'] === 'success', 'CoDi checkout returns the order receipt.');
    } finally {
        $_POST = $posted;
    }
    check(($requests['payments'] ?? 0) === 1, 'Checkout only requests one CoDi push.');
    $assert_unpaid();

    $first = $deliver($event, 'confirmation');
    $duplicate = $deliver($event, 'confirmation');
    $same_payment = $deliver($event, 'confirmation-redelivered');
    check($first->get_status() === 200 && $first->get_data()['status'] === 'applied', 'Valid payment is applied.');
    check($duplicate->get_status() === 200 && $duplicate->get_data()['status'] === 'already_applied', 'Duplicate delivery is acknowledged.');
    check($same_payment->get_status() === 200 && $same_payment->get_data()['status'] === 'already_applied', 'Same payment with a different event ID is safe.');
    check($test_status_changes === 1, 'WooCommerce payment hook runs once.');
    $order = wc_get_order($order_id);
    check($order->is_paid() && $order->get_transaction_id() === 'cq-' . $payment, 'WooCommerce records the payment reference.');
    check($deliver(['paymentRequestId' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd'] + $event, 'other-payment')->get_status() === 409, 'Conflicting payment is rejected.');

    \WP_CLI::success('Vinculación, reenvío, firma inválida, importe distinto y pago duplicado verificados.');
} finally {
    remove_filter('pre_option_' . \CQWC\CONNECTION_OPTION, $read_fixture);
    if (isset($observe_update)) {
        remove_filter('pre_update_option_' . \CQWC\CONNECTION_OPTION, $observe_update, 10);
    }
    if ($order_id > 0) {
        as_unschedule_action(\CQWC\IMPORT_HOOK, [$order_id, 0], \CQWC\IMPORT_GROUP);
        $fixture = wc_get_order($order_id);
        if ($fixture instanceof \WC_Order && $fixture->get_created_via() === 'cqwc-integration-test') {
            $fixture->delete(true);
        }
    }
}
