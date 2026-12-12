<?php

namespace CQWC;

defined('ABSPATH') || exit;

const ADMIN_PAGE = 'cuando-quieras-woocommerce';

function register_admin_page(): void
{
    add_submenu_page('woocommerce', 'Cuando Quieras', 'Cuando Quieras', 'manage_woocommerce', ADMIN_PAGE, __NAMESPACE__ . '\render_admin_page');
}

function authorize_admin_action(string $action): void
{
    if (!current_user_can('manage_woocommerce')) {
        wp_die('No tienes permiso para administrar WooCommerce.', '', ['response' => 403]);
    }
    check_admin_referer($action);
}

function posted_text(string $field): string
{
    $posted = $_POST[$field] ?? '';
    return is_string($posted) ? trim(wp_unslash($posted)) : '';
}

function redirect_with_notice(bool $success, string $message, string $action): never
{
    set_transient('cqwc_admin_notice_' . get_current_user_id(), compact('success', 'message', 'action'), 60);
    wp_safe_redirect(admin_url('admin.php?page=' . ADMIN_PAGE));
    exit;
}

function handle_connect(): void
{
    authorize_admin_action('cqwc_connect');
    $result = dashboard_url() === ''
        ? new \WP_Error('cqwc_dashboard_missing', 'Pide al responsable técnico que configure el enlace a Cuando Quieras y vuelve a intentarlo.')
        : connect(posted_text('pairing_code'));
    redirect_with_notice(!is_wp_error($result), is_wp_error($result) ? $result->get_error_message() : 'Tienda conectada.', 'connect');
}

function start_plugin_connection(): void
{
    authorize_admin_action('cqwc_start_connection');
    $dashboard = dashboard_url();
    $store = untrailingslashit(home_url('/', 'https'));
    if ($dashboard === '' || api_url() === '' || !is_ssl()) {
        redirect_with_notice(false, 'Abre el administrador de WordPress por HTTPS y vuelve a intentarlo.', 'connect');
    }
    $key = 'cqwc_verifier_' . get_current_user_id();
    $previous = get_transient($key);
    if (is_string($previous)) delete_transient('cqwc_attempt_' . hash('sha256', $previous));
    $verifier = bin2hex(random_bytes(32));
    $challenge = hash('sha256', $verifier);
    set_transient($key, $verifier, 15 * MINUTE_IN_SECONDS);
    set_transient('cqwc_attempt_' . $challenge, 'active', 15 * MINUTE_IN_SECONDS);
    nocache_headers();
    wp_redirect(add_query_arg(['connectWoo' => $store, 'pluginChallenge' => $challenge], $dashboard . '/integrations'));
    exit;
}

function register_connection_attempt_route(): void
{
    register_rest_route('cuando-quieras/v1', '/connection-attempts/(?P<challenge>[a-f0-9]{64})', [
        'methods' => \WP_REST_Server::READABLE,
        'permission_callback' => '__return_true',
        'callback' => static function (\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
            $challenge = $request['challenge'];
            if (get_transient('cqwc_attempt_' . $challenge) !== 'active') {
                return new \WP_Error('cqwc_attempt_missing', 'La conexión venció.', ['status' => 404]);
            }
            return new \WP_REST_Response(['challenge' => $challenge], 200, ['Cache-Control' => 'no-store']);
        },
    ]);
}

function finish_plugin_connection(): void
{
    if (($_GET['page'] ?? '') !== ADMIN_PAGE || !isset($_GET['cqwc_challenge'])) return;
    if (!current_user_can('manage_woocommerce')) return;
    nocache_headers();
    $challenge = $_GET['cqwc_challenge'];
    $authorization = $_GET['authorizationId'] ?? '';
    $key = 'cqwc_verifier_' . get_current_user_id();
    $verifier = get_transient($key);
    if (!is_string($challenge) || !is_string($verifier) || !hash_equals(hash('sha256', $verifier), $challenge) || !uuid_is_valid($authorization)) {
        redirect_with_notice(false, 'La conexión venció. Iníciala otra vez desde WordPress.', 'connect');
    }
    if (($_GET['success'] ?? '') !== '1') {
        delete_transient($key);
        delete_transient('cqwc_attempt_' . $challenge);
        redirect_with_notice(false, 'Se canceló la autorización. Puedes volver a conectar cuando quieras.', 'connect');
    }
    $dashboard = dashboard_url();
    if ($dashboard === '') redirect_with_notice(false, 'El enlace a Cuando Quieras no está configurado.', 'connect');
    $result = exchange_plugin_authorization($authorization, $verifier);
    if (is_wp_error($result)) redirect_with_notice(false, 'No se pudo completar la conexión. Vuelve a iniciarla desde WordPress.', 'connect');
    delete_transient($key);
    delete_transient('cqwc_attempt_' . $challenge);
    wp_redirect($dashboard . '/integrations');
    exit;
}

function handle_import(): void
{
    authorize_admin_action('cqwc_import');
    $value = posted_text('order_id');
    $id = (int) $value;
    if ($id < 1 || (string) $id !== $value) {
        redirect_with_notice(false, 'Escribe el ID numérico del pedido de WooCommerce.', 'import');
    }

    $result = import_order($id, true);
    redirect_with_notice(
        !is_wp_error($result),
        is_wp_error($result) ? $result->get_error_message() : sprintf('Pedido #%d disponible en Cuando Quieras (%s).', $id, $result),
        'import'
    );
}

function render_admin_page(): void
{
    if (!current_user_can('manage_woocommerce')) {
        return;
    }

    nocache_headers();
    $notice_key = 'cqwc_admin_notice_' . get_current_user_id();
    $notice = get_transient($notice_key);
    if (is_array($notice)) {
        delete_transient($notice_key);
    }

    $connected = connection() !== [];
    $dashboard = dashboard_url();
    $configured = api_url() !== '' && $dashboard !== '';
    ?>
    <div class="wrap">
        <h1>Cuando Quieras</h1>
        <?php if (is_array($notice)) : ?>
            <div class="notice notice-<?php echo $notice['success'] ? 'success' : 'error'; ?>" role="status">
                <p><?php echo esc_html($notice['message']); ?></p>
            </div>
        <?php endif; ?>

        <?php if ($connected) : ?>
            <?php if (($notice['action'] ?? '') !== 'connect' || empty($notice['success'])) : ?>
                <p><strong>Tienda conectada</strong></p>
            <?php endif; ?>
            <?php if ($dashboard !== '') : ?>
                <p><a class="button button-primary" href="<?php echo esc_url($dashboard . '/orders'); ?>">Ver pedidos en Cuando Quieras</a></p>
            <?php endif; ?>
        <?php else : ?>
            <p><strong>Tienda sin conectar</strong></p>
        <?php endif; ?>

        <?php if (!$configured) : ?>
            <div class="notice notice-warning"><p>Pide al responsable técnico que configure las direcciones de Cuando Quieras. Después recarga esta pantalla para conectar.</p></div>
        <?php else : ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="cqwc_start_connection">
                <?php wp_nonce_field('cqwc_start_connection'); ?>
                <?php submit_button($connected ? 'Reconectar con Cuando Quieras' : 'Conectar con Cuando Quieras'); ?>
            </form>
            <details<?php echo ($notice['action'] ?? '') === 'connect' && empty($notice['success']) ? ' open' : ''; ?>>
                <summary>Conectar con un código</summary>
            <p>Pega el código de un solo uso de Cuando Quieras. Vence en 10 minutos.</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="cqwc_connect">
                <?php wp_nonce_field('cqwc_connect'); ?>
                <p><label for="cqwc-pairing-code">Código de vinculación</label><br>
                    <input class="regular-text" id="cqwc-pairing-code" name="pairing_code" type="password"
                           maxlength="43" minlength="43" pattern="[A-Za-z0-9_\-]{43}"
                           required autocomplete="off" spellcheck="false"></p>
                <?php submit_button(
                    ($notice['action'] ?? '') === 'connect' && empty($notice['success']) ? 'Reintentar conexión' : 'Conectar tienda',
                    $connected ? 'secondary' : 'primary'
                ); ?>
            </form>
            </details>
        <?php endif; ?>

        <?php if ($connected) : ?>
            <hr>
            <h2>Importar o reenviar un pedido</h2>
            <p>Usa esta opción para un pedido que ya estaba en WooCommerce o cuya importación quieras repetir.</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="cqwc_import">
                <?php wp_nonce_field('cqwc_import'); ?>
                <p><label for="cqwc-order-id">ID del pedido de WooCommerce</label><br>
                    <input id="cqwc-order-id" name="order_id" type="text" inputmode="numeric" pattern="[1-9][0-9]*" required></p>
                <?php submit_button('Importar pedido', 'secondary'); ?>
            </form>
        <?php endif; ?>
    </div>
    <?php
}
