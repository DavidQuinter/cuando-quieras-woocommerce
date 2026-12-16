<?php

namespace CQWC;

defined('ABSPATH') || exit;

const CONNECTION_OPTION = 'cqwc_connection';
const API_PATH = '/api/v1/integrations/woocommerce/';

/**
 * Dirección de UniPay: la constante de wp-config.php si existe; si no, la de desarrollo en un
 * entorno local y la de producción en cualquier otro. Así el comerciante no configura nada.
 */
function configured_url(string $setting, string $local_default, string $production_default): string
{
    $local = wp_get_environment_type() === 'local'
        || wp_parse_url(home_url(), PHP_URL_HOST) === 'tienda-demo.local';
    $url = defined($setting) ? constant($setting) : ($local ? $local_default : $production_default);
    if (!is_string($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
        return '';
    }

    $parts = wp_parse_url($url);
    if (!is_array($parts) || empty($parts['host'])
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
        return '';
    }

    $loopback = in_array(strtolower($parts['host']), ['localhost', '127.0.0.1', '[::1]'], true);
    if ($parts['scheme'] !== 'https' && !($local && $loopback && $parts['scheme'] === 'http')) {
        return '';
    }

    return rtrim($url, '/');
}

function api_url(): string
{
    return configured_url('CQWC_API_URL', 'http://localhost:3000', 'https://api.cuandoquieras.club-ti.com');
}

function dashboard_url(): string
{
    return configured_url('CQWC_DASHBOARD_URL', 'http://localhost:5173', 'https://cuandoquieras.club-ti.com');
}

function token_is_valid(mixed $value): bool
{
    return is_string($value) && preg_match('/\A[A-Za-z0-9_-]{43}\z/', $value) === 1;
}

function uuid_is_valid(mixed $value): bool
{
    return is_string($value)
        && preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $value) === 1;
}

function internal_order_id_is_valid(mixed $value): bool
{
    return is_string($value) && str_starts_with($value, 'ord_') && uuid_is_valid(substr($value, 4));
}

function saved_connection(): array
{
    $saved = get_option(CONNECTION_OPTION, []);
    return is_array($saved) ? $saved : [];
}

function connection(): array
{
    $saved = saved_connection();
    $api = api_url();
    if ($api === '' || ($saved['api_url'] ?? '') !== $api
        || !uuid_is_valid($saved['store_id'] ?? null) || !token_is_valid($saved['token'] ?? null)) {
        return [];
    }

    return $saved;
}

function api_post(string $operation, array $body, string $token = ''): array|\WP_Error
{
    $base = api_url();
    if ($base === '') {
        return new \WP_Error('cqwc_api_missing', 'Pide al responsable técnico que configure la URL de Cuando Quieras y vuelve a intentarlo.');
    }

    $headers = ['Accept' => 'application/json', 'Content-Type' => 'application/json'];
    if ($token !== '') {
        $headers['X-WooCommerce-Store-Token'] = $token;
    }

    $response = wp_remote_post($base . API_PATH . $operation, [
        'headers' => $headers,
        'body' => wp_json_encode($body),
        'timeout' => 12,
        'redirection' => 0,
        'sslverify' => true,
        'limit_response_size' => 32768,
    ]);
    if (is_wp_error($response)) {
        return new \WP_Error('cqwc_unreachable', 'No se pudo contactar a Cuando Quieras. Verifica que el servicio esté activo y reintenta.', ['retry' => true]);
    }

    $status = (int) wp_remote_retrieve_response_code($response);
    $payload = json_decode(wp_remote_retrieve_body($response), true);
    $code = is_array($payload) ? ($payload['code'] ?? '') : '';
    $expected = match (true) {
        $operation === 'payments/status' => [200 => 'WOOCOMMERCE_CODI_STATUS'],
        $operation === 'payments' => [202 => 'WOOCOMMERCE_CODI_REQUESTED'],
        $operation === 'pair' || str_ends_with($operation, '/plugin-pair') => [201 => 'WOOCOMMERCE_STORE_LINKED'],
        default => [200 => 'WOOCOMMERCE_ORDER_RETRIEVED', 201 => 'WOOCOMMERCE_ORDER_IMPORTED'],
    };
    if (isset($expected[$status]) && $code === $expected[$status] && ($payload['success'] ?? false) === true
        && is_array($payload['data'] ?? null)) {
        return $payload['data'];
    }

    $message = match (true) {
        $status === 401 && $operation === 'pair' => 'El código venció o ya se usó. Genera un código nuevo en Cuando Quieras y reintenta.',
        $status === 401 => 'La credencial de la tienda ya no es válida. Vuelve a conectar con un código nuevo y reintenta.',
        $status === 403 => 'El comercio no tiene permiso para esta operación. Revisa el comercio seleccionado en Cuando Quieras.',
        $status === 409 && $operation === 'pair' => 'La tienda ya está vinculada a otro comercio. Pide al responsable técnico que revise el vínculo.',
        $code === 'WOOCOMMERCE_ORDER_CHANGED' => 'El total cambió desde la importación. Revisa el pedido antes de cobrar.',
        $code === 'WOOCOMMERCE_ORDER_ALREADY_PAID' => 'WooCommerce ya registra este pedido como pagado.',
        $code === 'WOOCOMMERCE_ORDER_INELIGIBLE' => 'El pedido debe estar sin pagar, pendiente o en espera, con un total válido en MXN.',
        $status === 404 => 'Cuando Quieras no encontró el recurso. Verifica la API y que la tienda de prueba esté configurada en el backend.',
        $status === 422 => 'Cuando Quieras rechazó los datos. Verifica el código o el ID del pedido.',
        $status >= 500 => 'Cuando Quieras no pudo completar la operación. Verifica el servicio y su acceso de lectura a WooCommerce y reintenta.',
        default => 'Cuando Quieras devolvió una respuesta inesperada. Verifica la versión de la API y vuelve a intentarlo.',
    };

    return new \WP_Error('cqwc_api_error', $message, [
        'status' => $status,
        'retry' => $status >= 500 || in_array($status, [408, 429], true),
    ]);
}

function connect(string $code): true|\WP_Error
{
    if (!token_is_valid($code)) {
        return new \WP_Error('cqwc_invalid_code', 'Pega el código completo de 43 caracteres emitido en Cuando Quieras.');
    }

    // Serializa los canjes locales para guardar el último token que emitió NestJS.
    return with_lock('pair', static function () use ($code): true|\WP_Error {
        $data = api_post('pair', ['code' => $code]);
        if (is_wp_error($data)) {
            return $data;
        }

        return save_connection($data);
    });
}

function exchange_plugin_authorization(string $authorization, string $verifier): true|\WP_Error
{
    if (!uuid_is_valid($authorization) || !preg_match('/\A[a-f0-9]{64}\z/', $verifier)) {
        return new \WP_Error('cqwc_invalid_authorization', 'La conexión venció. Iníciala otra vez desde WordPress.');
    }
    return with_lock('pair', static function () use ($authorization, $verifier): true|\WP_Error {
        $data = api_post('authorizations/' . $authorization . '/plugin-pair', ['verifier' => $verifier]);
        if (is_wp_error($data)) return $data;
        if (signing_key($data['paymentWebhookSecret'] ?? null) === false) {
            return new \WP_Error('cqwc_invalid_pairing_response', 'La API devolvió una vinculación incompleta.');
        }
        return save_connection($data);
    });
}

function save_connection(array $data): true|\WP_Error
{
    if (!uuid_is_valid($data['storeId'] ?? null) || !token_is_valid($data['storeToken'] ?? null)) {
        return new \WP_Error('cqwc_invalid_pairing_response', 'La API devolvió una vinculación incompleta. Solicita un código nuevo después de revisar la API.');
    }

    $saved = [
        'api_url' => api_url(),
        'store_id' => $data['storeId'],
        'token' => $data['storeToken'],
    ];
    if (isset($data['paymentWebhookSecret']) && signing_key($data['paymentWebhookSecret']) !== false) {
        $saved['webhook_secret'] = $data['paymentWebhookSecret'];
    }

    update_option(CONNECTION_OPTION, $saved, false);
    if (saved_connection() !== $saved) {
        return new \WP_Error('cqwc_storage_failed', 'WordPress no pudo guardar la conexión. Revisa la base de datos y usa un código nuevo.');
    }

    return true;
}
