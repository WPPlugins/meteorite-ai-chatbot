<?php
/*
Plugin Name: Meteorite AI Chatbot
Description: AI shopping assistant widget for WooCommerce stores, with product catalog sync. Requires a Meteorite (SpaceXplorer.ai) account.
Version: 5.5
Requires at least: 6.5
Requires PHP: 8.0
Requires Plugins: woocommerce
Author: SpaceXplorer
Author URI: https://spacexplorer.ai
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Text Domain: shop-chat-ai
*/

if (!defined('ABSPATH')) exit;

// Se usa como cache-buster del JS del widget. Subirla SIEMPRE que cambie el
// contrato con el backend: si no, los navegadores siguen sirviendo el JS
// cacheado y el chat falla en silencio para los visitantes recurrentes.
//
// 5.2 — y aquí no es por el contrato, sino por seguridad: el esc() de
// chat-widget-v2.js no escapaba las comillas y la respuesta del LLM se pinta
// con innerHTML (V-B). Sin subir la versión, los visitantes con el JS de la 5.1
// cacheado se quedarían con el widget vulnerable aunque el servidor ya sirva el
// corregido. Compatible con la 5.1: no cambia ninguna llamada al backend.
//
// 5.3 — rebranding: el producto pasa a llamarse "Meteorite" (antes "Asistente
// virtual"/"Shop Chat AI"). Solo texto visible (widget, panel de admin,
// emails, API); slugs, rutas REST y nombres de carpeta/fichero no cambian.
//
// 5.5 — preparación para WordPress.org: prefijo `mtrt_` (antes `sw_`) con
// migración automática de opciones y tareas programadas; el JS se encola con
// wp_enqueue_script (antes un <script> impreso con echo); fuentes empaquetadas
// en assets/fonts (antes Google Fonts); enlace "Powered by" opt-in y apagado
// por defecto. El JS cambia (ids, clases CSS y config): hay que subir la
// versión para que nadie se quede con el 5.4 cacheado.
define('MTRT_VERSION', '5.5');

// Versión del esquema de opciones. Sube cuando haya que migrar algo más.
const MTRT_DB_VERSION = '1';

/**
 * Registro de depuración: solo con WP_DEBUG activo. Lo que le importa al
 * administrador ya se guarda en opciones (mtrt_last_sync_error, etc.) y se
 * muestra en el panel, así que no hace falta escribir siempre en el log.
 */
function mtrt_log(string $message): void {
    if (defined('WP_DEBUG') && WP_DEBUG) {
        error_log('[Meteorite] ' . $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
    }
}

/** Nombres (sin prefijo) de todas las opciones que guarda el plugin. */
function mtrt_option_suffixes(): array {
    return [
        'shop_id', 'api_key', 'api_url', 'sync_secret',
        'plan_info', 'account_email', 'last_sync', 'last_sync_count',
        'last_sync_error', 'validation_error', 'link_error',
        'cron_error', 'status_error', 'plan_checked_at', 'topic_info',
        'show_branding',
    ];
}

/**
 * Migración desde versiones <= 5.4, que guardaban todo con el prefijo `sw_`.
 *
 * Es crítica para `shop_id` y `sync_secret`: son la identidad de la tienda ante
 * el backend (se registraron en /link-shop y /register-shop-cron). Si se
 * perdieran, cada cliente existente tendría que volver a vincular su tienda.
 * Por eso se COPIAN con su valor tal cual, y las tareas programadas con el
 * nombre antiguo se sustituyen por las nuevas.
 */
function mtrt_maybe_migrate(): void {
    if (get_option('mtrt_db_version') === MTRT_DB_VERSION) {
        return;
    }

    foreach (mtrt_option_suffixes() as $suffix) {
        $old = get_option('sw_' . $suffix, null);
        if ($old === null) {
            continue;
        }
        if (get_option('mtrt_' . $suffix, null) === null) {
            update_option('mtrt_' . $suffix, $old);
        }
        delete_option('sw_' . $suffix);
    }
    delete_transient('sw_status_refresh_lock');

    foreach (['sw_catalog_sync', 'sw_status_check', 'sw_catalog_sync_once'] as $hook) {
        wp_clear_scheduled_hook($hook);
    }
    if (!wp_next_scheduled('mtrt_catalog_sync')) {
        wp_schedule_event(time(), 'weekly', 'mtrt_catalog_sync');
    }
    if (!wp_next_scheduled('mtrt_status_check')) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'mtrt_status_check');
    }

    update_option('mtrt_db_version', MTRT_DB_VERSION);
}
add_action('plugins_loaded', 'mtrt_maybe_migrate');


// ─────────────────────────────────────────
// Activación / Desactivación
// ─────────────────────────────────────────

register_activation_hook(__FILE__, function () {
    // Si el cliente desactiva la 5.4 y activa la 5.5, plugins_loaded ya pasó:
    // sin esto se generaría un shop_id nuevo ignorando el `sw_shop_id` antiguo.
    mtrt_maybe_migrate();

    if (!get_option('mtrt_shop_id')) {
        update_option('mtrt_shop_id', 'shop_' . bin2hex(random_bytes(16)));
    }
    // Generar sync secret para el cron externo (si no existe)
    if (!get_option('mtrt_sync_secret')) {
        update_option('mtrt_sync_secret', bin2hex(random_bytes(32)));
    }
    if (!wp_next_scheduled('mtrt_catalog_sync')) {
        wp_schedule_event(time(), 'weekly', 'mtrt_catalog_sync');
    }
    // El estado de la suscripción puede cambiar sin que el sitio se entere
    // (cancelación, impago). Se refresca a diario contra el backend.
    if (!wp_next_scheduled('mtrt_status_check')) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'mtrt_status_check');
    }
});

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('mtrt_catalog_sync');
    wp_clear_scheduled_hook('mtrt_status_check');
});

/**
 * Desinstalación: borrar TODO lo que el plugin guardó, `mtrt_shop_id` incluido.
 *
 * Sin esto, desinstalar y reinstalar no era una salida para nadie: el shop_id
 * sobrevivía en wp_options y seguía apuntando a la cuenta vieja, así que un
 * cliente bloqueado (N1) no tenía forma de arreglarlo él mismo — hacía falta que
 * alguien le tocara la base de datos a mano. Con esto, reinstalar genera un
 * shop_id nuevo y limpio.
 *
 * Solo se ejecuta al BORRAR el plugin desde el panel, no al desactivarlo, así
 * que desactivar temporalmente sigue sin perder nada.
 */
register_uninstall_hook(__FILE__, 'mtrt_uninstall');

function mtrt_uninstall() {
    foreach (mtrt_option_suffixes() as $suffix) {
        delete_option('mtrt_' . $suffix);
        delete_option('sw_' . $suffix); // restos de versiones <= 5.4
    }
    delete_option('mtrt_db_version');
    delete_transient('mtrt_status_refresh_lock');
    delete_transient('sw_status_refresh_lock');
    wp_clear_scheduled_hook('sw_catalog_sync');
    wp_clear_scheduled_hook('sw_status_check');
    wp_clear_scheduled_hook('sw_catalog_sync_once');
    wp_clear_scheduled_hook('mtrt_catalog_sync');
    wp_clear_scheduled_hook('mtrt_status_check');
    wp_clear_scheduled_hook('mtrt_catalog_sync_once');
}


// ─────────────────────────────────────────
// REST API: trigger de sync externo
// Llamado por cron_sync.py del servidor SaaS
// POST /wp-json/shop-chat-ai/v1/trigger-sync
// Header: X-Sync-Secret: <secreto compartido>
// ─────────────────────────────────────────

add_action('rest_api_init', function () {
    register_rest_route('shop-chat-ai/v1', '/trigger-sync', [
        'methods'             => 'POST',
        'callback'            => 'mtrt_rest_trigger_sync',
        'permission_callback' => 'mtrt_rest_verify_secret',
    ]);

    // Endpoint de estado: permite al servidor saber si el plugin está activo
    register_rest_route('shop-chat-ai/v1', '/status', [
        'methods'             => 'GET',
        'callback'            => 'mtrt_rest_status',
        'permission_callback' => 'mtrt_rest_verify_secret',
    ]);

    // Proxy del widget — públicos a propósito (los usa cualquier visitante).
    // La autenticación contra el backend la pone PHP, no el navegador.
    register_rest_route('shop-chat-ai/v1', '/chat', [
        'methods'             => 'POST',
        'callback'            => 'mtrt_rest_chat',
        'permission_callback' => '__return_true',
    ]);

    register_rest_route('shop-chat-ai/v1', '/click', [
        'methods'             => 'POST',
        'callback'            => 'mtrt_rest_click',
        'permission_callback' => '__return_true',
    ]);
});


// ─────────────────────────────────────────
// Proxy del widget
//
// El navegador NUNCA ve la API key. Antes se imprimía en `mtrtConfig` dentro del
// HTML de todas las páginas públicas, con lo que cualquier visitante podía
// leerla y usarla contra el backend (borrar el catálogo vía /sync-catalog,
// quemar la cuota, tocar el checkout de Stripe). Ahora el widget llama a este
// WordPress — mismo origen, sin credencial — y es PHP quien añade la cabecera
// X-Api-Key y reenvía al backend SaaS.
//
// Contrapartida: cada mensaje pasa por aquí (+50-150 ms sobre los 1-3 s que ya
// tarda el LLM), y estos endpoints son públicos, así que llevan su propio
// límite de abuso.
//
// OJO: nada de wp_create_nonce para visitantes anónimos. Con caché de página
// el nonce se sirve cacheado, caduca, y el chat empieza a fallar de forma
// intermitente e imposible de diagnosticar.
// ─────────────────────────────────────────

function mtrt_client_ip(): string {
    $raw = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
    $ip  = filter_var($raw, FILTER_VALIDATE_IP);
    return $ip !== false ? $ip : '0.0.0.0';
}

/**
 * Límite de peticiones por IP con transients. Ventana fija: el TTL se fija en
 * la primera petición de la ventana y no se renueva en las siguientes (si se
 * renovara, un atacante constante quedaría bloqueado para siempre).
 */
function mtrt_rate_limit_ok(string $bucket, int $max, int $window): bool {
    $key  = 'mtrt_rl_' . $bucket . '_' . md5(mtrt_client_ip());
    $now  = time();
    $data = get_transient($key);

    if (!is_array($data) || ($data['reset'] ?? 0) <= $now) {
        $data = ['count' => 0, 'reset' => $now + $window];
    }
    if ($data['count'] >= $max) {
        return false;
    }

    $data['count']++;
    set_transient($key, $data, max(1, $data['reset'] - $now));
    return true;
}

/**
 * Reenvía una petición del widget al backend SaaS añadiendo la API key.
 * El `shop_id` lo pone el servidor: el navegador no lo envía ni puede cambiarlo.
 */
function mtrt_widget_proxy(string $path, array $payload, int $timeout): WP_REST_Response {
    $api_key = get_option('mtrt_api_key', '');
    $api_url = get_option('mtrt_api_url', 'https://widget.spacexplorer.ai');
    $shop_id = get_option('mtrt_shop_id', '');

    if (!$api_key || !$shop_id || !mtrt_is_subscription_active()) {
        return new WP_REST_Response(['detail' => 'Asistente no disponible'], 503);
    }

    $payload['shop_id'] = $shop_id;

    $res = wp_remote_post(rtrim($api_url, '/') . $path, [
        'timeout' => $timeout,
        'headers' => [
            'Content-Type' => 'application/json',
            'X-Api-Key'    => $api_key,
        ],
        'body' => wp_json_encode($payload),
    ]);

    if (is_wp_error($res)) {
        mtrt_log('proxy ' . $path . ': ' . $res->get_error_message());
        return new WP_REST_Response(['detail' => 'Asistente no disponible'], 502);
    }

    $code = wp_remote_retrieve_response_code($res);

    // Los `detail` del backend (suscripción cancelada, impago, cuota agotada)
    // son cosa del dueño de la tienda, no del visitante: al log, no a la
    // respuesta. El widget solo necesita el código de estado.
    if ($code !== 200) {
        mtrt_log("proxy {$path} -> HTTP {$code}: " . wp_remote_retrieve_body($res));
        return new WP_REST_Response(['detail' => 'Asistente no disponible'], $code);
    }

    $body = json_decode(wp_remote_retrieve_body($res), true);
    return new WP_REST_Response(is_array($body) ? $body : [], 200);
}

/** Mismo saneado que _sanitize_history() en backend_widget/main.py. */
function mtrt_sanitize_history($raw): array {
    if (!is_array($raw)) return [];

    $clean = [];
    foreach ($raw as $entry) {
        if (!is_array($entry)) continue;
        $role    = $entry['role']    ?? '';
        $content = $entry['content'] ?? '';
        if (!is_string($role) || !is_string($content)) continue;
        if (!in_array($role, ['user', 'assistant'], true)) continue;
        if (trim($content) === '') continue;
        $clean[] = ['role' => $role, 'content' => mb_substr($content, 0, 300)];
    }

    return array_slice($clean, -6);
}

function mtrt_rest_chat(WP_REST_Request $request): WP_REST_Response {
    if (!mtrt_rate_limit_ok('chat', 20, MINUTE_IN_SECONDS)) {
        return new WP_REST_Response(['detail' => 'Demasiadas consultas'], 429);
    }

    $message = trim((string) $request->get_param('message'));
    if ($message === '') {
        return new WP_REST_Response(['detail' => 'Mensaje vacío'], 400);
    }

    return mtrt_widget_proxy('/widget-query', [
        'message'              => mb_substr($message, 0, 1000),
        'conversation_history' => mtrt_sanitize_history($request->get_param('conversation_history')),
    ], 60);
}

function mtrt_rest_click(WP_REST_Request $request): WP_REST_Response {
    if (!mtrt_rate_limit_ok('click', 60, MINUTE_IN_SECONDS)) {
        return new WP_REST_Response(['status' => 'rate_limited'], 429);
    }

    $url = esc_url_raw((string) $request->get_param('url'));
    if (!$url) {
        return new WP_REST_Response(['detail' => 'url requerida'], 400);
    }

    return mtrt_widget_proxy('/widget-click', [
        'url'  => mb_substr($url, 0, 2000),
        'text' => mb_substr(sanitize_text_field((string) $request->get_param('text')), 0, 300),
    ], 10);
}

/**
 * URL pública del endpoint de sync: la que se registra en el backend
 * (/register-shop-cron) y la que se muestra en el panel de ajustes.
 *
 * rest_url() y NO `get_option('siteurl') . '/wp-json/...'`, que es lo que había
 * antes: con permalinks simples — que muchas tiendas tienen — `/wp-json/` no
 * está reescrito, así que WordPress devuelve la PORTADA con HTTP 200. El backend
 * veía ese 200, apuntaba `sync_log = 'ok'` y la sincronización no se ejecutaba
 * nunca: un fallo silencioso que además se reportaba como éxito.
 *
 * rest_url() devuelve la forma correcta en los dos casos: `?rest_route=...` con
 * permalinks simples y `/wp-json/...` con permalinks bonitos.
 */
function mtrt_trigger_url(): string {
    return rest_url('shop-chat-ai/v1/trigger-sync');
}

function mtrt_rest_verify_secret(WP_REST_Request $request): bool|WP_Error {
    $sync_secret  = get_option('mtrt_sync_secret', '');
    $header_secret = $request->get_header('X-Sync-Secret');

    if (empty($sync_secret)) {
        // Si no hay secret configurado aún, rechazar
        return new WP_Error('no_secret', 'Sync secret no configurado', ['status' => 403]);
    }
    if (!hash_equals($sync_secret, (string) $header_secret)) {
        return new WP_Error('forbidden', 'Secret inválido', ['status' => 403]);
    }
    return true;
}

function mtrt_rest_trigger_sync(WP_REST_Request $request): WP_REST_Response {
    // Ejecutar sync en background con wp_schedule_single_event para no bloquear la respuesta
    // (la sync puede tardar 30-90s en tiendas grandes)
    $scheduled = wp_schedule_single_event(time() + 5, 'mtrt_catalog_sync_once');

    if ($scheduled === false) {
        // Ya hay una en cola, no programar otra
        return new WP_REST_Response([
            'status'  => 'already_queued',
            'message' => 'Sync ya programada',
        ], 200);
    }

    return new WP_REST_Response([
        'status'    => 'queued',
        'message'   => 'Sync programada, se ejecutará en la próxima petición al sitio',
        'shop_id'   => get_option('mtrt_shop_id', ''),
        'last_sync' => get_option('mtrt_last_sync', null),
    ], 200);
}

// ─────────────────────────────────────────
// Estado de la suscripción
//
// mtrt_plan_info es una caché local de lo que dice el backend. La escribe
// /link-shop al guardar la key y la refresca mtrt_refresh_plan_info() contra
// /usage — que responde igual con la suscripción cancelada, y es por eso la
// única fuente fiable para enterarse de una baja o un impago.
// ─────────────────────────────────────────

// Estados que cuentan como suscripción viva. Debe coincidir exactamente con
// ACTIVE_SUBSCRIPTION_STATUSES en backend_widget/main.py y en
// spacexplorer_new/site_common.py: son tres copias de la misma regla, en tres
// lenguajes, porque el plugin no comparte código con el backend.
//
// `trialing` está aquí porque los dos checkouts crean la suscripción con
// trial_period_days=14 y la landing vende esos 14 días: TODOS los clientes
// nacen en ese estado. Cuando esta función solo aceptaba 'active', el widget
// se apagaba en el mismo clic de "Guardar y verificar" —mtrt_save_and_verify
// llama a mtrt_refresh_plan_info(), que trae el `trialing` de /usage— y el
// cliente no llegaba a ver el asistente encendido ni una vez.
// Ver V-A en dev-meta-plugin-sx/planes/006b-segunda-auditoria-seguridad.md.
const MTRT_ACTIVE_STATUSES = ['active', 'trialing'];

function mtrt_is_subscription_active(?array $plan_info = null): bool {
    $plan_info = $plan_info === null ? get_option('mtrt_plan_info', []) : $plan_info;
    if (empty($plan_info) || empty($plan_info['plan'])) {
        return false;
    }
    // Sin subscription_status es que viene de un /link-shop recién hecho, y
    // ese endpoint ya rechaza las suscripciones que no están activas.
    $status = $plan_info['subscription_status'] ?? 'active';
    return in_array($status, MTRT_ACTIVE_STATUSES, true);
}

function mtrt_subscription_status(?array $plan_info = null): string {
    $plan_info = $plan_info === null ? get_option('mtrt_plan_info', []) : $plan_info;
    if (empty($plan_info) || empty($plan_info['plan'])) {
        return 'none';
    }
    return $plan_info['subscription_status'] ?? 'active';
}

/**
 * Refresca mtrt_plan_info contra GET /usage. Nunca borra el estado que ya
 * había: si la llamada falla (red caída, backend en mantenimiento) deja lo
 * anterior y guarda el motivo, para no apagar el widget de una tienda que
 * en realidad está al corriente de pago.
 */
function mtrt_refresh_plan_info(): bool {
    $api_key = get_option('mtrt_api_key', '');
    $api_url = get_option('mtrt_api_url', 'https://widget.spacexplorer.ai');
    $shop_id = get_option('mtrt_shop_id', '');

    if (!$api_key || !$shop_id) {
        return false;
    }

    $res = wp_remote_get(rtrim($api_url, '/') . '/usage', [
        'headers' => ['X-Api-Key' => $api_key],
        'timeout' => 10,
    ]);

    update_option('mtrt_plan_checked_at', current_time('mysql'));

    if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) {
        $msg = is_wp_error($res) ? $res->get_error_message() : wp_remote_retrieve_body($res);
        update_option('mtrt_status_error', $msg);
        mtrt_log('No se pudo refrescar el estado: ' . $msg);
        return false;
    }

    delete_option('mtrt_status_error');
    $body  = json_decode(wp_remote_retrieve_body($res), true);
    $shops = $body['shops'] ?? [];

    $mine = null;
    foreach ($shops as $shop) {
        if (($shop['shop_id'] ?? '') === $shop_id) {
            $mine = $shop;
            break;
        }
    }

    $plan_info = get_option('mtrt_plan_info', []);
    if (!is_array($plan_info)) {
        $plan_info = [];
    }

    if ($mine === null) {
        // La tienda no aparece: ya no hay suscripción vinculada a este shop_id.
        $plan_info['subscription_status'] = 'unlinked';
        update_option('mtrt_plan_info', $plan_info);
        return true;
    }

    update_option('mtrt_plan_info', array_merge($plan_info, [
        'plan'                => $mine['plan_slug'] ?? ($plan_info['plan'] ?? null),
        'plan_name'           => $mine['plan_name'] ?? ($plan_info['plan_name'] ?? ''),
        'max_skus'            => $mine['max_skus'] ?? ($plan_info['max_skus'] ?? null),
        'max_queries_month'   => $mine['max_queries_month'] ?? ($plan_info['max_queries_month'] ?? null),
        'subscription_status' => $mine['subscription_status'] ?? 'active',
        'indexed_products'    => $mine['indexed_products'] ?? 0,
        'queries_this_month'  => $mine['queries_this_month'] ?? 0,
    ]));

    return true;
}

add_action('mtrt_status_check', 'mtrt_refresh_plan_info');


/**
 * Refresca mtrt_topic_info (temática detectada + override) contra
 * GET /shops/{shop_id}/topic. Mismo patrón que mtrt_refresh_plan_info: si la
 * llamada falla, deja lo que ya había guardado. Ver planes/008a-tematica-tienda.md.
 */
function mtrt_refresh_topic_info(): bool {
    $api_key = get_option('mtrt_api_key', '');
    $api_url = get_option('mtrt_api_url', 'https://widget.spacexplorer.ai');
    $shop_id = get_option('mtrt_shop_id', '');

    if (!$api_key || !$shop_id) {
        return false;
    }

    $res = wp_remote_get(rtrim($api_url, '/') . '/shops/' . rawurlencode($shop_id) . '/topic', [
        'headers' => ['X-Api-Key' => $api_key],
        'timeout' => 10,
    ]);

    if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) {
        return false;
    }

    $body = json_decode(wp_remote_retrieve_body($res), true);
    update_option('mtrt_topic_info', [
        'detected_topic' => $body['detected_topic'] ?? null,
        'topic_override' => $body['topic_override'] ?? null,
    ]);
    return true;
}


function mtrt_rest_status(WP_REST_Request $request): WP_REST_Response {
    $plan_info  = get_option('mtrt_plan_info', []);
    $is_active  = mtrt_is_subscription_active($plan_info);

    return new WP_REST_Response([
        'plugin_version' => MTRT_VERSION,
        'shop_id'        => get_option('mtrt_shop_id', ''),
        'api_configured' => !empty(get_option('mtrt_api_key', '')),
        'subscription'   => $is_active ? 'active' : 'inactive',
        'plan'           => $plan_info['plan'] ?? null,
        'last_sync'      => get_option('mtrt_last_sync', null),
        'last_sync_count'=> get_option('mtrt_last_sync_count', null),
        'woocommerce'    => class_exists('WooCommerce'),
    ], 200);
}

// Hook para el evento de sync puntual (disparado por REST)
add_action('mtrt_catalog_sync_once', 'mtrt_do_catalog_sync');


// ─────────────────────────────────────────
// Panel de administración
// ─────────────────────────────────────────

add_action('admin_menu', function () {
    add_options_page('Meteorite', 'Meteorite', 'manage_options', 'shop-chat-ai', 'mtrt_render_settings_page');
});

// Enlace "Ajustes" en la lista de plugins instalados
add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
    $settings_link = '<a href="' . esc_url(admin_url('options-general.php?page=shop-chat-ai')) . '">Ajustes</a>';
    array_unshift($links, $settings_link);
    return $links;
});

// Guardar API key + vincular shop
add_action('admin_post_mtrt_save_and_verify', function () {
    if (!current_user_can('manage_options')) wp_die('No autorizado');
    check_admin_referer('mtrt_save_and_verify');

    $api_key = isset($_POST['mtrt_api_key']) ? sanitize_text_field(wp_unslash($_POST['mtrt_api_key'])) : '';
    // La URL del backend ya no se edita desde el panel: se conserva la guardada.
    $api_url = esc_url_raw(get_option('mtrt_api_url', 'https://widget.spacexplorer.ai'));
    if ($api_url === '') {
        $api_url = 'https://widget.spacexplorer.ai';
    }
    update_option('mtrt_api_key', $api_key);
    update_option('mtrt_api_url', $api_url);
    // Opt-in: el enlace "Powered by" solo se muestra si el administrador lo marca.
    update_option('mtrt_show_branding', empty($_POST['mtrt_show_branding']) ? 0 : 1);

    if (!$api_key) {
        wp_safe_redirect(add_query_arg('mtrt_error', 'no_key', admin_url('options-general.php?page=shop-chat-ai')));
        exit;
    }

    $shop_id     = get_option('mtrt_shop_id');
    $site_url    = get_option('siteurl');
    $name        = get_option('blogname');
    $sync_secret = get_option('mtrt_sync_secret', '');

    // 1. Validar que la API key es correcta. Ya no trae el plan: con varias
    // tiendas posibles por cliente, el plan concreto se resuelve recién al
    // vincular (paso 2), según a qué suscripción le toque este dominio.
    $validate = wp_remote_get(rtrim($api_url, '/') . '/validate-key', [
        'headers' => ['X-Api-Key' => $api_key],
        'timeout' => 10,
    ]);

    if (is_wp_error($validate) || wp_remote_retrieve_response_code($validate) !== 200) {
        $msg = is_wp_error($validate) ? $validate->get_error_message() : wp_remote_retrieve_body($validate);
        update_option('mtrt_validation_error', $msg);
        wp_safe_redirect(add_query_arg('mtrt_error', 'invalid_key', admin_url('options-general.php?page=shop-chat-ai')));
        exit;
    }

    $identity = json_decode(wp_remote_retrieve_body($validate), true);
    update_option('mtrt_account_email', $identity['email'] ?? '');
    delete_option('mtrt_validation_error');

    // 2. Vincular shop_id. El backend decide, por el dominio de este sitio,
    // a qué plan contratado corresponde (la 1ª tienda del cliente se
    // vincula sola; a partir de la 2ª hace falta declarar el dominio en el
    // portal antes de este paso) y devuelve el plan resultante.
    $link = wp_remote_post(rtrim($api_url, '/') . '/link-shop', [
        'headers' => [
            'Content-Type' => 'application/json',
            'X-Api-Key'    => $api_key,
        ],
        'body'    => wp_json_encode(['shop_id' => $shop_id, 'site_url' => $site_url, 'name' => $name]),
        'timeout' => 10,
    ]);

    if (is_wp_error($link) || wp_remote_retrieve_response_code($link) !== 200) {
        $body = json_decode(wp_remote_retrieve_body($link), true);
        $msg  = is_wp_error($link) ? $link->get_error_message() : ($body['detail'] ?? wp_remote_retrieve_body($link));
        update_option('mtrt_link_error', $msg);
        // No se borra mtrt_plan_info: un error al teclear la key no puede
        // apagar el widget de una tienda que estaba funcionando. Quien baja
        // el estado a rojo es mtrt_refresh_plan_info(), que pregunta al backend.
        wp_safe_redirect(add_query_arg('mtrt_error', 'link_failed', admin_url('options-general.php?page=shop-chat-ai')));
        exit;
    }

    $plan_info = json_decode(wp_remote_retrieve_body($link), true);
    update_option('mtrt_plan_info', $plan_info);
    delete_option('mtrt_link_error');

    // 3. Registrar credenciales del cron externo
    $trigger_url = mtrt_trigger_url();
    $cron = wp_remote_post(rtrim($api_url, '/') . '/register-shop-cron', [
        'headers' => [
            'Content-Type' => 'application/json',
            'X-Api-Key'    => $api_key,
        ],
        'body'    => wp_json_encode([
            'shop_id'     => $shop_id,
            'sync_secret' => $sync_secret,
            'trigger_url' => $trigger_url,
        ]),
        'timeout' => 10,
    ]);

    if (is_wp_error($cron) || wp_remote_retrieve_response_code($cron) !== 200) {
        $body = json_decode(wp_remote_retrieve_body($cron), true);
        $msg  = is_wp_error($cron) ? $cron->get_error_message() : ($body['detail'] ?? wp_remote_retrieve_body($cron));
        update_option('mtrt_cron_error', $msg);
        mtrt_log('register-shop-cron falló: ' . $msg);
    } else {
        delete_option('mtrt_cron_error');
    }

    // El backend acaba de confirmar el plan; dejar el estado fresco para que
    // el panel no dependa del próximo cron diario.
    mtrt_refresh_plan_info();

    wp_safe_redirect(add_query_arg('mtrt_saved', '1', admin_url('options-general.php?page=shop-chat-ai')));
    exit;
});

// Sincronizar manualmente
add_action('admin_post_mtrt_manual_sync', function () {
    if (!current_user_can('manage_options')) wp_die('No autorizado');
    check_admin_referer('mtrt_manual_sync');
    $result = mtrt_do_catalog_sync();
    $redirect = admin_url('options-general.php?page=shop-chat-ai');
    if ($result === false) {
        $redirect = add_query_arg('mtrt_sync_error', '1', $redirect);
    } else {
        $redirect = add_query_arg('mtrt_synced', '1', $redirect);
    }
    wp_safe_redirect($redirect);
    exit;
});

// Fijar/borrar la temática manual (topic_override). Ver planes/008a-tematica-tienda.md.
add_action('admin_post_mtrt_save_topic', function () {
    if (!current_user_can('manage_options')) wp_die('No autorizado');
    check_admin_referer('mtrt_save_topic');

    $api_key  = get_option('mtrt_api_key', '');
    $api_url  = get_option('mtrt_api_url', 'https://widget.spacexplorer.ai');
    $shop_id  = get_option('mtrt_shop_id', '');
    $override = isset($_POST['mtrt_topic_override']) ? sanitize_text_field(wp_unslash($_POST['mtrt_topic_override'])) : '';
    $redirect = admin_url('options-general.php?page=shop-chat-ai');

    $res = wp_remote_post(rtrim($api_url, '/') . '/shops/' . rawurlencode($shop_id) . '/topic', [
        'headers' => [
            'Content-Type' => 'application/json',
            'X-Api-Key'    => $api_key,
        ],
        'body'    => wp_json_encode(['topic_override' => $override]),
        'timeout' => 10,
    ]);

    if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) {
        wp_safe_redirect(add_query_arg('mtrt_topic_error', '1', $redirect));
        exit;
    }

    mtrt_refresh_topic_info();
    wp_safe_redirect(add_query_arg('mtrt_topic_saved', '1', $redirect));
    exit;
});

function mtrt_render_settings_page() {
    // Refresco perezoso: como mucho una llamada cada 5 minutos, para que el
    // admin nunca vea un estado rancio sin castigar cada recarga.
    if (get_option('mtrt_api_key', '') && !get_transient('mtrt_status_refresh_lock')) {
        set_transient('mtrt_status_refresh_lock', 1, 5 * MINUTE_IN_SECONDS);
        mtrt_refresh_plan_info();
        mtrt_refresh_topic_info();
    }

    // Avisos tras la redirección (?mtrt_saved=1 ...). Son de solo lectura —no
    // cambian ningún estado—, así que no llevan nonce.
    $flag = static function (string $key): bool {
        return isset($_GET[$key]); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    };
    $error_key = isset($_GET['mtrt_error']) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        ? sanitize_key(wp_unslash($_GET['mtrt_error'])) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        : '';

    $api_key     = get_option('mtrt_api_key', '');
    $api_url     = get_option('mtrt_api_url', 'https://widget.spacexplorer.ai');
    $shop_id     = get_option('mtrt_shop_id', '');
    $sync_secret = get_option('mtrt_sync_secret', '');
    $plan_info    = get_option('mtrt_plan_info', []);
    $topic_info      = get_option('mtrt_topic_info', []);
    $detected_topic  = $topic_info['detected_topic'] ?? '';
    $topic_override  = $topic_info['topic_override'] ?? '';
    $account_email = get_option('mtrt_account_email', '');
    $last_sync    = get_option('mtrt_last_sync', '—');
    $last_count   = get_option('mtrt_last_sync_count', '—');
    $last_error   = get_option('mtrt_last_sync_error', '');
    $next_sync    = wp_next_scheduled('mtrt_catalog_sync');
    $val_error    = get_option('mtrt_validation_error', '');
    $link_error   = get_option('mtrt_link_error', '');
    $trigger_url  = mtrt_trigger_url();

    $status       = mtrt_subscription_status($plan_info);
    $is_active    = mtrt_is_subscription_active($plan_info);
    $cron_error   = get_option('mtrt_cron_error', '');
    $checked_at   = get_option('mtrt_plan_checked_at', '');
    $indexed      = $plan_info['indexed_products'] ?? null;

    // El catálogo vacío no bloquea nada, pero deja al asistente contestando
    // "no encontré productos" a todo. Hay que decirlo alto.
    $catalog_empty = $is_active && ($indexed === 0 || $last_sync === '—');

    $status_labels = [
        'active'    => ['🟢', '#00a32a', '✅ Activa — ' . ($plan_info['plan_name'] ?? '')],
        // En verde a propósito: durante la prueba gratuita el servicio está
        // dado de alta y funcionando. Sin esta entrada, el panel caía en el
        // texto por defecto y le decía al cliente "Suscripción no activa
        // (trialing)" justo mientras disfruta de los 14 días que le vendimos.
        'trialing'  => ['🟢', '#00a32a', '✅ Prueba gratuita — ' . ($plan_info['plan_name'] ?? '')],
        'past_due'  => ['🟡', '#dba617', '⚠️ Pago pendiente — el asistente está detenido'],
        'cancelled' => ['🔴', '#d63638', '❌ Suscripción cancelada'],
        'unlinked'  => ['🔴', '#d63638', '❌ Esta tienda ya no está vinculada a ningún plan'],
        'none'      => ['🔴', '#d63638', '❌ Sin suscripción activa'],
    ];
    [$status_icon, $status_color, $status_text] =
        $status_labels[$status] ?? ['🔴', '#d63638', '❌ Suscripción no activa (' . $status . ')'];
    ?>
    <div class="wrap">
        <h1 style="display:flex;align-items:center;gap:10px;">
            <span>🤖</span> Meteorite
        </h1>

        <?php if ($flag('mtrt_saved')): ?>
            <div class="notice notice-success is-dismissible"><p>✅ API key guardada y verificada correctamente.</p></div>
        <?php endif; ?>
        <?php if ($flag('mtrt_synced')): ?>
            <div class="notice notice-success is-dismissible"><p>✅ Catálogo sincronizado e indexación iniciada (puede tardar unos minutos).</p></div>
        <?php endif; ?>
        <?php if ($flag('mtrt_sync_error')): ?>
            <div class="notice notice-error is-dismissible"><p>❌ Error durante la sincronización. <?php echo esc_html($last_error); ?></p></div>
        <?php endif; ?>
        <?php if ($flag('mtrt_topic_saved')): ?>
            <div class="notice notice-success is-dismissible"><p>✅ Temática guardada.</p></div>
        <?php endif; ?>
        <?php if ($flag('mtrt_topic_error')): ?>
            <div class="notice notice-error is-dismissible"><p>❌ No se pudo guardar la temática. Inténtalo de nuevo.</p></div>
        <?php endif; ?>
        <?php if ($flag('mtrt_error')): ?>
            <div class="notice notice-error is-dismissible">
                <p>❌ <?php
                    $errors = [
                        'invalid_key'  => 'API key inválida. ' . $val_error,
                        'no_key'       => 'Introduce una API key antes de guardar.',
                        'link_failed'  => 'No se pudo vincular esta tienda: ' . $link_error,
                    ];
                    echo esc_html($errors[$error_key] ?? 'Error desconocido.');
                ?></p>
            </div>
        <?php endif; ?>

        <?php if ($catalog_empty): ?>
            <div class="notice notice-warning">
                <p><strong>⚠️ Catálogo sin sincronizar.</strong>
                   El asistente está activo pero no tiene productos indexados, así que
                   responderá <em>"no encontré productos"</em> a cualquier consulta.
                   Pulsa <strong>Sincronizar catálogo ahora</strong> más abajo.</p>
            </div>
        <?php endif; ?>
        <?php if ($cron_error): ?>
            <div class="notice notice-warning is-dismissible">
                <p>⚠️ No se pudo registrar la sincronización automática en el servidor:
                   <?php echo esc_html($cron_error); ?></p>
            </div>
        <?php endif; ?>

        <?php // Una sync fallida del cron no la ve nadie: no hay redirección con
              // ?mtrt_sync_error, así que sin este aviso el error quedaba escrito en
              // wp_options y en el log de PHP, donde no mira ningún cliente. No es
              // is-dismissible a propósito: mientras el último intento siga
              // fallando, tiene que seguir viéndose. ?>
        <?php if ($last_error && !$flag('mtrt_sync_error')): ?>
            <div class="notice notice-error">
                <p><strong>❌ La última sincronización falló.</strong>
                   <?php echo esc_html($last_error); ?></p>
                <p>El asistente sigue respondiendo con el catálogo de la última sincronización
                   correcta<?php echo esc_html($last_sync !== '—' ? ' (' . $last_sync . ')' : ''); ?>.</p>
            </div>
        <?php endif; ?>

        <!-- Estado suscripción -->
        <div style="background:#fff;border:1px solid #c3c4c7;border-radius:4px;padding:16px 20px;margin:16px 0;display:flex;align-items:center;gap:16px;">
            <div style="font-size:32px;"><?php echo esc_html($status_icon); ?></div>
            <div>
                <strong style="font-size:15px;color:<?php echo esc_attr($status_color); ?>">
                    <?php echo esc_html($status_text); ?>
                </strong>
                <?php if ($is_active): ?>
                    <div style="margin-top:4px;color:#646970;font-size:13px;">
                        Máx. SKUs: <strong><?php $max_skus = (int) ($plan_info['max_skus'] ?? 0); echo esc_html($max_skus === -1 ? '∞' : number_format($max_skus)); ?></strong>
                        &nbsp;·&nbsp;
                        Consultas/mes: <strong><?php echo esc_html($plan_info['max_queries_month'] ?? '∞'); ?></strong>
                        &nbsp;·&nbsp;
                        <?php echo esc_html($account_email); ?>
                    </div>
                <?php else: ?>
                    <div style="margin-top:4px;color:#646970;font-size:13px;">
                        El widget no se muestra en la tienda mientras la suscripción no esté activa.
                        <a href="https://spacexplorer.ai/portal/login" target="_blank" rel="noopener noreferrer">Gestiona tu suscripción en el portal →</a>
                    </div>
                <?php endif; ?>
                <?php if ($checked_at): ?>
                    <div style="margin-top:4px;color:#8c8f94;font-size:12px;">
                        Estado comprobado: <?php echo esc_html($checked_at); ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Configuración -->
        <h2>Configuración</h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="mtrt_save_and_verify"/>
            <?php wp_nonce_field('mtrt_save_and_verify'); ?>
            <table class="form-table">
                <tr>
                    <th scope="row">API Key</th>
                    <td>
                        <input type="password" name="mtrt_api_key" class="regular-text"
                               value="<?php echo esc_attr($api_key); ?>"
                               placeholder="Pega aquí tu API key"/>
                        <p class="description">
                            La recibirás por email al suscribirte en
                            <a href="https://spacexplorer.ai" target="_blank" rel="noopener noreferrer">spacexplorer.ai</a>.
                            Si la perdiste, la tienes en tu <a href="https://spacexplorer.ai/portal/login" target="_blank" rel="noopener noreferrer">portal de cliente</a>.
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Shop ID</th>
                    <td>
                        <code><?php echo esc_html($shop_id); ?></code>
                        <p class="description">Identificador único de esta instalación. Se genera automáticamente.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Enlace «Powered by»</th>
                    <td>
                        <label>
                            <input type="checkbox" name="mtrt_show_branding" value="1" <?php checked((int) get_option('mtrt_show_branding', 0), 1); ?>/>
                            Mostrar «Powered by spacexplorer.ai» al pie del chat
                        </label>
                        <p class="description">Desactivado por defecto. Si lo activas, el chat muestra un pequeño enlace a spacexplorer.ai.</p>
                    </td>
                </tr>
            </table>
            <?php submit_button('Guardar y verificar API key', 'primary'); ?>
        </form>

        <!-- Sincronización -->
        <?php if ($is_active): ?>
            <hr/>
            <h2>Sincronización de catálogo</h2>
            <table class="form-table">
                <tr><th>Última sincronización</th><td><?php echo esc_html($last_sync); ?></td></tr>
                <tr><th>Productos enviados</th><td><?php echo esc_html($last_count); ?></td></tr>
                <tr>
                    <th>Próxima sync automática</th>
                    <td><?php echo $next_sync ? esc_html(wp_date('d/m/Y H:i', $next_sync)) : '—'; ?></td>
                </tr>
            </table>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="mtrt_manual_sync"/>
                <?php wp_nonce_field('mtrt_manual_sync'); ?>
                <?php submit_button('🔄 Sincronizar catálogo ahora', 'secondary'); ?>
            </form>
            <p class="description">
                La sincronización semanal es automática. Úsala manualmente tras añadir productos.
                La indexación semántica ocurre en background tras cada sync.
            </p>

            <!-- Temática de la tienda -->
            <hr/>
            <h2>🎯 Temática de la tienda</h2>
            <p style="color:#646970;font-size:13px;margin-bottom:12px;">
                El asistente detecta automáticamente a qué se dedica tu tienda a partir del
                catálogo sincronizado, y solo habla de esa temática. Si la detección no es
                correcta o quieres que sea más específica, puedes fijarla tú mismo.
            </p>
            <table class="form-table">
                <tr>
                    <th>Detectada automáticamente</th>
                    <td>
                        <?php echo esc_html($detected_topic ?: '— aún sin detectar (se calcula tras la primera sincronización del catálogo) —'); ?>
                    </td>
                </tr>
            </table>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="mtrt_save_topic"/>
                <?php wp_nonce_field('mtrt_save_topic'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row">Fijar temática manualmente</th>
                        <td>
                            <input type="text" name="mtrt_topic_override" class="regular-text"
                                   value="<?php echo esc_attr($topic_override); ?>"
                                   placeholder="Ej: moda infantil y puericultura"/>
                            <p class="description">Déjalo vacío para usar la detección automática.</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button('Guardar temática', 'secondary'); ?>
            </form>

            <!-- Sincronización externa (cron del servidor) -->
            <hr/>
            <h2>🔗 Sincronización externa (avanzado)</h2>
            <p style="color:#646970;font-size:13px;margin-bottom:12px;">
                El servidor SaaS puede disparar la sync directamente, sin depender de visitas al sitio.
                Proporciona estos datos al soporte o al panel de administración de tu cuenta.
            </p>
            <table class="form-table">
                <tr>
                    <th>URL del trigger</th>
                    <td>
                        <code style="font-size:12px;word-break:break-all;"><?php echo esc_html($trigger_url); ?></code>
                        <p class="description">Endpoint REST que acepta el cron externo.</p>
                    </td>
                </tr>
                <tr>
                    <th>Sync Secret</th>
                    <td>
                        <code style="font-size:12px;word-break:break-all;"><?php echo esc_html($sync_secret); ?></code>
                        <p class="description">
                            Token de autenticación para el cron externo.
                            Se generó automáticamente al activar el plugin.<br/>
                            <strong>No compartir públicamente.</strong>
                            El servidor SaaS lo necesita para configurar <code>SYNC_SECRET</code>.
                        </p>
                    </td>
                </tr>
            </table>

            <!-- Portal de cliente -->
            <hr/>
            <h2>📊 Portal de cliente</h2>
            <p style="color:#646970;font-size:13px;margin-bottom:12px;">
                Consulta desde tu email y contraseña cuántas consultas IA has usado este mes
                frente a tu cuota, y cuántos clics reciben los enlaces de producto que recomienda el chatbot.
            </p>
            <p>
                <a href="https://spacexplorer.ai/portal/login" target="_blank" rel="noopener noreferrer" class="button button-secondary">
                    Accede a tu panel de cliente →
                </a>
            </p>
        <?php else: ?>
            <div style="background:#f0f6fc;border-left:4px solid #72aee6;padding:12px 16px;margin-top:16px;">
                <strong>Para usar el widget:</strong> Introduce tu API key y guarda. Si aún no tienes una,
                <a href="https://spacexplorer.ai" target="_blank" rel="noopener noreferrer">suscríbete aquí</a>.
            </div>
        <?php endif; ?>
    </div>
    <?php
}


// ─────────────────────────────────────────
// Helpers para extraer datos de producto
// ─────────────────────────────────────────

/**
 * Obtiene la marca de un producto.
 * Compatible con Perfect Brands, YITH Brands, WooCommerce Brands y meta custom.
 */
function mtrt_get_product_brand(WC_Product $product): string {
    // WooCommerce Brands (plugin oficial)
    $terms = wp_get_post_terms($product->get_id(), 'product_brand', ['fields' => 'names']);
    if (!is_wp_error($terms) && !empty($terms)) {
        return implode(', ', $terms);
    }
    // YITH Brands
    $terms = wp_get_post_terms($product->get_id(), 'yith_product_brand', ['fields' => 'names']);
    if (!is_wp_error($terms) && !empty($terms)) {
        return implode(', ', $terms);
    }
    // Meta field genérico
    $meta = get_post_meta($product->get_id(), '_brand', true)
         ?: get_post_meta($product->get_id(), 'brand', true);
    return $meta ?: '';
}

/**
 * Construye el payload de un producto simple o variable.
 */
function mtrt_build_product_payload(WC_Product $product): array {
    $image_id   = $product->get_image_id();
    $image_url  = $image_id ? wp_get_attachment_url($image_id) : '';
    $categories = wp_get_post_terms($product->get_id(), 'product_cat', ['fields' => 'names']);
    $brand      = mtrt_get_product_brand($product);

    // Descripción: usar la larga si la corta está vacía
    $short_desc = wp_strip_all_tags($product->get_short_description());
    $long_desc  = wp_strip_all_tags($product->get_description());
    $description = $short_desc ?: mb_substr($long_desc, 0, 500);

    $base = [
        'id'                => $product->get_id(),
        'name'              => $product->get_name(),
        'sku'               => $product->get_sku(),
        'price'             => $product->get_price(),
        'regular_price'     => $product->get_regular_price(),
        'sale_price'        => $product->get_sale_price(),
        'permalink'         => get_permalink($product->get_id()),
        'images'            => $image_url ? [['src' => $image_url]] : [],
        'short_description' => $description,
        'description'       => mb_substr($long_desc, 0, 800),
        'categories'        => array_map(fn($c) => ['name' => $c], (array)$categories),
        'brand'             => $brand,
        'type'              => $product->get_type(),
        'stock_status'      => $product->get_stock_status(),  // 'instock' | 'outofstock'
    ];

    // Para productos variables: añadir resumen de variantes.
    //
    // NO usar get_available_variations(): hidrata TODAS las variantes del
    // producto (precio formateado, disponibilidad, imágenes...) y ceba la
    // meta-cache de todos esos posts antes de que nos quedemos solo con las
    // 10 primeras — con un producto de muchas combinaciones de atributos
    // agota el memory_limit de PHP (visto en producción: fatal error en
    // WC_Product_Variable->get_available_variations() vía _prime_post_caches()).
    // get_children() da los IDs sin cargar nada, así que cortamos a 10 ANTES
    // de instanciar ninguna variante.
    if ($product->is_type('variable')) {
        /** @var WC_Product_Variable $product */
        $variation_ids   = array_slice($product->get_children(), 0, 10);
        $variant_summary = [];
        foreach ($variation_ids as $variation_id) {
            $variation = wc_get_product($variation_id);
            if (!$variation) continue;
            // Atributos de esta variante: color, talla, etc.
            $attrs = [];
            foreach ($variation->get_variation_attributes() as $attr_key => $attr_val) {
                $label   = wc_attribute_label(str_replace('attribute_', '', $attr_key));
                $attrs[] = "$label: $attr_val";
            }
            $variant_summary[] = implode(', ', $attrs) . ' — ' . $variation->get_price() . '€';
        }
        $base['variants']      = $variant_summary;
        $base['price_range']   = $product->get_price_html();  // "Desde X€"
    }

    return $base;
}


// ─────────────────────────────────────────
// Cron semanal — sincronizar catálogo
// ─────────────────────────────────────────

add_action('mtrt_catalog_sync', 'mtrt_do_catalog_sync');

function mtrt_do_catalog_sync(): bool {
    $api_key = get_option('mtrt_api_key', '');
    $api_url = get_option('mtrt_api_url', 'https://widget.spacexplorer.ai');
    $shop_id = get_option('mtrt_shop_id', '');

    if (!$api_key) {
        mtrt_log('Sin API key — sync cancelado');
        return false;
    }
    if (!class_exists('WooCommerce')) {
        mtrt_log('WooCommerce no activo — sync cancelado');
        return false;
    }

    $page         = 1;
    $all_products = [];

    do {
        $products = wc_get_products([
            'status'   => 'publish',
            'limit'    => 100,
            'page'     => $page,
            'paginate' => false,
        ]);
        if (empty($products)) break;

        foreach ($products as $product) {
            $all_products[] = mtrt_build_product_payload($product);
        }

        // Sin esto, la meta-cache de WordPress (post/postmeta de cada
        // producto y sus variantes) se queda acumulada en memoria durante
        // TODO el bucle, página tras página, hasta agotar memory_limit — es
        // justo lo que revienta en catálogos reales aunque cada producto
        // individual sea liviano (visto en producción: fatal error en
        // wc_get_product() al llegar a la siguiente página).
        // Solo la caché en memoria de ESTA petición (WP 6.0+). `wp_cache_flush()`
        // vaciaría también la caché de objetos persistente (Redis, Memcached) de
        // todo el sitio, y WordPress.org no admite que un plugin haga eso.
        if (function_exists('wp_cache_supports') && wp_cache_supports('flush_runtime')) {
            wp_cache_flush_runtime();
        }

        $page++;
    } while (count($products) === 100);

    if (empty($all_products)) {
        mtrt_log('No hay productos publicados');
        return false;
    }

    $response = wp_remote_post(rtrim($api_url, '/') . '/sync-catalog', [
        'method'  => 'POST',
        'timeout' => 90,   // más tiempo para catálogos grandes
        'headers' => [
            'Content-Type' => 'application/json',
            'X-Api-Key'    => $api_key,
        ],
        'body' => wp_json_encode([
            'shop_id'  => $shop_id,
            'site_url' => get_option('siteurl'),
            'products' => $all_products,
        ]),
    ]);

    if (is_wp_error($response)) {
        $error = $response->get_error_message();
        mtrt_log('Error sync: ' . $error);
        update_option('mtrt_last_sync_error', $error);
        return false;
    }

    $code = wp_remote_retrieve_response_code($response);
    $body = json_decode(wp_remote_retrieve_body($response), true);

    // El código de estado se leía y NO se comprobaba: lo único que se miraba era
    // is_wp_error(), que solo cubre los fallos de red del lado de PHP. Un 413
    // (catálogo más grande que el client_max_body_size del servidor), un 504, un
    // 402 por suscripción cancelada o un 401 por API key rotada acababan todos
    // escribiendo `mtrt_last_sync = ahora` y `mtrt_last_sync_error = ''`.
    //
    // O sea: el panel decía "Última sincronización: hace 2 minutos" con el
    // catálogo sin tocar desde hacía semanas. Un fallo reportado como éxito, que
    // es la peor forma de fallar. Ver P6 en
    // dev-meta-plugin-sx/planes/006b-segunda-auditoria-seguridad.md.
    if ($code !== 200) {
        $detalle = is_array($body) && !empty($body['detail'])
            ? (string) $body['detail']
            : mb_substr(wp_remote_retrieve_body($response), 0, 300);

        // El 413 no se explica solo: el mensaje del servidor no dice que el
        // problema es el tamaño del catálogo, y es el fallo más probable en las
        // tiendas grandes.
        $mensaje = $code === 413
            ? sprintf('El catálogo es demasiado grande para el servidor (HTTP 413, %d productos). Avisa al soporte.', count($all_products))
            : sprintf('El servidor rechazó la sincronización (HTTP %d): %s', $code, $detalle);

        mtrt_log('Sync FALLIDA — ' . $mensaje);
        update_option('mtrt_last_sync_error', $mensaje);
        return false;
    }

    $synced = $body['synced'] ?? '?';
    mtrt_log("Sync OK — HTTP {$code} — {$synced} productos");
    update_option('mtrt_last_sync',       current_time('mysql'));
    update_option('mtrt_last_sync_count', $synced);
    update_option('mtrt_last_sync_error', '');
    return true;
}


// ─────────────────────────────────────────
// Widget en el footer
// ─────────────────────────────────────────

add_action('wp_enqueue_scripts', function () {
    $api_key   = get_option('mtrt_api_key', '');
    $plan_info = get_option('mtrt_plan_info', []);

    // Sin suscripción activa el widget no se inyecta siquiera: mejor que
    // aparezca y luego falle con un 402 delante del visitante.
    if (!$api_key || !mtrt_is_subscription_active($plan_info)) return;

    wp_enqueue_script(
        'mtrt-chat-widget',
        plugins_url('assets/chat-widget-v2.js', __FILE__),
        [],
        MTRT_VERSION,
        true
    );

    // Solo la URL REST de este mismo WordPress y la carpeta de fuentes local.
    // Ni la API key ni la URL del backend llegan al navegador: el widget habla
    // con /wp-json/shop-chat-ai/v1 y es PHP quien autentica contra el backend
    // (ver mtrt_widget_proxy).
    wp_add_inline_script(
        'mtrt-chat-widget',
        'var mtrtConfig = ' . wp_json_encode([
            'restUrl'      => esc_url_raw(rest_url('shop-chat-ai/v1')),
            'fontsUrl'     => esc_url_raw(plugins_url('assets/fonts', __FILE__)),
            'showBranding' => (bool) get_option('mtrt_show_branding', 0),
        ]) . ';',
        'before'
    );
}, 100);
