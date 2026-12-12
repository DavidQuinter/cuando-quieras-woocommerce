<?php

namespace CQWC;

defined('ABSPATH') || exit;

const IMPORT_HOOK = 'cqwc_import_order';
const IMPORT_GROUP = 'cuando-quieras-woocommerce';
const ORDER_LINK_META = '_cqwc_order_link';

function with_lock(string $resource, callable $operation): mixed
{
    global $wpdb;

    // Named locks work with both WooCommerce order stores, and release if the DB session closes.
    $scope = DB_NAME . ':' . $wpdb->prefix . ':' . $resource;
    $key = 'cqwc:' . substr(hash('sha256', $scope), 0, 59);
    if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 3)', $key)) !== '1') {
        return new \WP_Error('cqwc_busy', 'Hay otra operación en curso. Espera unos segundos y reintenta.', [
            'status' => 503,
            'retry' => true,
        ]);
    }

    try {
        return $operation();
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
    }
}

function minor_amount(\WC_Order $order): ?int
{
    if ($order->get_currency() !== 'MXN'
        || !preg_match('/\A(\d{1,7})(?:\.(\d{1,2}))?\z/', (string) $order->get_total(), $parts)) {
        return null;
    }

    $amount = (int) ($parts[1] . str_pad($parts[2] ?? '', 2, '0'));
    return $amount >= 1 && $amount <= 100_000_000 ? $amount : null;
}

function can_import(\WC_Order $order): bool
{
    return $order->has_status(['pending', 'on-hold'])
        && !$order->get_date_paid()
        && !$order->get_transaction_id()
        && minor_amount($order) !== null;
}

function order_link(\WC_Order $order): array
{
    $link = $order->get_meta(ORDER_LINK_META, true);
    return is_array($link) ? $link : [];
}

function import_order(int $id, bool $replay = false): string|\WP_Error
{
    return with_lock('order:' . $id, static function () use ($id, $replay): string|\WP_Error {
        $connection = connection();
        if ($connection === []) {
            return new \WP_Error('cqwc_not_connected', 'Conecta la tienda antes de importar pedidos.');
        }

        $order = wc_get_order($id);
        if (!$order instanceof \WC_Order || $order->get_type() !== 'shop_order') {
            return new \WP_Error('cqwc_order_not_found', 'No se encontró un pedido con ese ID en esta tienda.');
        }
        if (!can_import($order)) {
            return new \WP_Error('cqwc_order_ineligible', 'El pedido debe estar sin pagar, pendiente o en espera, con un total válido en MXN.');
        }

        $link = order_link($order);
        if ($link !== []) {
            if (($link['store_id'] ?? '') !== $connection['store_id']
                || !internal_order_id_is_valid($link['order_id'] ?? null)) {
                return new \WP_Error('cqwc_order_store_conflict', 'El pedido ya pertenece a otro vínculo. Pide al responsable técnico que lo revise.');
            }
            if (!$replay && ($link['api_url'] ?? '') === $connection['api_url']) {
                return $link['order_id'];
            }
        }

        $data = api_post('orders', ['externalOrderId' => (string) $id], $connection['token']);
        if (is_wp_error($data)) {
            return $data;
        }
        if (!internal_order_id_is_valid($data['id'] ?? null)
            || ($data['externalReference'] ?? null) !== (string) $id || ($data['currency'] ?? null) !== 'MXN'
            || ($link !== [] && $link['order_id'] !== $data['id'])) {
            return new \WP_Error('cqwc_invalid_import_response', 'La respuesta de Cuando Quieras no coincide con el pedido. Pide al responsable técnico que la revise.');
        }

        $order->update_meta_data(ORDER_LINK_META, [
            'order_id' => $data['id'],
            'store_id' => $connection['store_id'],
            'api_url' => $connection['api_url'],
        ]);
        $order->save_meta_data();
        $saved = wc_get_order($id);
        if (!$saved instanceof \WC_Order || (order_link($saved)['order_id'] ?? '') !== $data['id']) {
            return new \WP_Error('cqwc_link_failed', 'WordPress no pudo guardar el vínculo. Reintenta la importación.', ['retry' => true]);
        }

        return $data['id'];
    });
}

function queue_order(int $id): void
{
    if (connection() !== [] && function_exists('as_schedule_single_action')) {
        as_schedule_single_action(time() + 10, IMPORT_HOOK, [$id, 0], IMPORT_GROUP, true);
    }
}

function run_import(int $id, int $attempt): void
{
    $result = import_order($id);
    if (!is_wp_error($result) || in_array($result->get_error_code(), ['cqwc_order_ineligible', 'cqwc_order_not_found'], true)) {
        return;
    }

    $delays = [60, 300, 1800];
    $retry = $result->get_error_data()['retry'] ?? false;
    if ($retry && isset($delays[$attempt])) {
        as_schedule_single_action(time() + $delays[$attempt], IMPORT_HOOK, [$id, $attempt + 1], IMPORT_GROUP, true);
        return;
    }

    // Action Scheduler exposes failed actions to shop administrators for follow-up.
    if ($result->get_error_code() !== 'cqwc_not_connected') {
        throw new \RuntimeException($result->get_error_message());
    }
}
