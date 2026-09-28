<?php
/**
 * JOVION Hub Connect — REST surface (CLIENT side).
 *
 * Exposes the read-only endpoints a paired hub calls:
 *   GET jovion-assistant/v1/hub/ping    — liveness + site identity (any valid token)
 *   GET jovion-assistant/v1/hub/status  — aggregated status (requires scope status:read)
 *
 * Auth is the JOVION pairing token (bearer), NOT a WordPress login, so the
 * hub never needs a WP user on the client. Only this curated read data is
 * reachable — never the raw Abilities /run route, never any write tool.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 */

if (!defined('ABSPATH')) exit;

class Jovion_Assistant_Hub_Connect_REST {

    const NS = 'jovion-assistant/v1';

    /** Considered end-of-life below this (security support lapsed). Update as PHP ages. */
    const PHP_EOL_BELOW = '8.2';

    /** Brute-force hygiene: max failed token attempts per IP per window. */
    const FAIL_MAX    = 20;
    const FAIL_WINDOW = 600; // seconds

    public static function register_rest_routes() {
        register_rest_route(self::NS, '/hub/ping', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'ping'],
            'permission_callback' => [__CLASS__, 'authorize_ping'],
        ]);
        register_rest_route(self::NS, '/hub/status', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'status'],
            'permission_callback' => [__CLASS__, 'authorize_status'],
        ]);
    }

    public static function authorize_ping($request) {
        return self::authorize($request, null);
    }

    public static function authorize_status($request) {
        return self::authorize($request, 'status:read');
    }

    /**
     * Validate the bearer pairing token and (optionally) require a scope.
     * Returns true, or a WP_Error with the right HTTP status.
     *
     * @param string|null $scope Required scope, or null for "any valid token".
     * @return true|WP_Error
     */
    public static function authorize($request, $scope) {
        $ip = self::client_ip($request);
        if (self::too_many_failures($ip)) {
            return new WP_Error(
                'jovion_hub_rate_limited',
                __('Too many failed attempts. Try again later.', 'jovion-assistant'),
                ['status' => 429]
            );
        }

        $token = self::bearer($request);
        if ($token === '') {
            return self::unauthorized();
        }

        $pairing = (new Jovion_Assistant_Hub_Pairing())->validate($token);
        if (!$pairing) {
            self::note_failure($ip);
            return self::unauthorized();
        }

        if ($scope !== null
            && !(new Jovion_Assistant_Hub_Pairing())->has_scope($pairing, $scope)) {
            return new WP_Error(
                'jovion_hub_forbidden_scope',
                __('This connection is not authorized for that data.', 'jovion-assistant'),
                ['status' => 403]
            );
        }

        $GLOBALS['jovion_hub_pairing'] = $pairing; // available to the callback
        return true;
    }

    public static function ping($request) {
        return rest_ensure_response([
            'ok'             => true,
            'site_url'       => home_url(),
            'name'           => get_bloginfo('name'),
            'jovion_version' => defined('JOVION_ASSISTANT_VERSION') ? JOVION_ASSISTANT_VERSION : '',
            'time'           => gmdate('c'),
        ]);
    }

    public static function status($request) {
        return rest_ensure_response(self::build_status());
    }

    /**
     * Build the read-only status payload from WordPress' own update caches.
     * Uses site transients (no forced remote check) + plugin/theme headers
     * for names when available; degrades gracefully if admin helpers aren't
     * loaded.
     */
    public static function build_status(): array {
        // Core.
        $core_update = false; $core_latest = '';
        $core = get_site_transient('update_core');
        if ($core && !empty($core->updates) && is_array($core->updates)) {
            foreach ($core->updates as $u) {
                if (isset($u->response) && $u->response === 'upgrade') {
                    $core_update = true;
                    $core_latest = isset($u->current) ? (string) $u->current : '';
                    break;
                }
            }
        }

        // Plugins.
        $plugin_items = [];
        $pu = get_site_transient('update_plugins');
        if ($pu && !empty($pu->response) && is_array($pu->response)) {
            $names = self::plugin_names();
            foreach ($pu->response as $file => $data) {
                $plugin_items[] = [
                    'name' => $names[$file] ?? $file,
                    'from' => $names[$file . ':ver'] ?? '',
                    'to'   => isset($data->new_version) ? (string) $data->new_version : '',
                ];
            }
        }

        // Themes.
        $theme_items = [];
        $tu = get_site_transient('update_themes');
        if ($tu && !empty($tu->response) && is_array($tu->response)) {
            $tnames = self::theme_names();
            foreach ($tu->response as $stylesheet => $data) {
                $to = is_array($data) && isset($data['new_version']) ? (string) $data['new_version'] : '';
                $theme_items[] = [
                    'name' => $tnames[$stylesheet] ?? $stylesheet,
                    'from' => $tnames[$stylesheet . ':ver'] ?? '',
                    'to'   => $to,
                ];
            }
        }

        $php = phpversion();

        return [
            'core' => [
                'update_available' => $core_update,
                'current'          => get_bloginfo('version'),
                'latest'           => $core_latest,
            ],
            'plugins' => [
                'update_count' => count($plugin_items),
                'items'        => $plugin_items,
            ],
            'themes' => [
                'update_count' => count($theme_items),
                'items'        => $theme_items,
            ],
            'php'   => [
                'version' => $php,
                'eol'     => version_compare($php, self::PHP_EOL_BELOW, '<'),
            ],
            'https'   => (strpos((string) home_url(), 'https://') === 0),
            'checked' => gmdate('c'),
        ];
    }

    // ---- helpers --------------------------------------------------------

    /** Map plugin_file => display name, plus "file:ver" => current version. */
    private static function plugin_names(): array {
        if (!function_exists('get_plugins')) {
            $f = ABSPATH . 'wp-admin/includes/plugin.php';
            if (file_exists($f)) require_once $f;
        }
        $out = [];
        if (function_exists('get_plugins')) {
            foreach (get_plugins() as $file => $hdr) {
                $out[$file] = isset($hdr['Name']) ? $hdr['Name'] : $file;
                $out[$file . ':ver'] = isset($hdr['Version']) ? $hdr['Version'] : '';
            }
        }
        return $out;
    }

    /** Map stylesheet => display name, plus "stylesheet:ver" => current version. */
    private static function theme_names(): array {
        $out = [];
        if (function_exists('wp_get_themes')) {
            foreach (wp_get_themes() as $stylesheet => $theme) {
                $out[$stylesheet] = method_exists($theme, 'get') ? (string) $theme->get('Name') : $stylesheet;
                $out[$stylesheet . ':ver'] = method_exists($theme, 'get') ? (string) $theme->get('Version') : '';
            }
        }
        return $out;
    }

    /** Extract the bearer token from Authorization or X-Jovion-Hub-Token. */
    private static function bearer($request): string {
        $auth = '';
        if (is_object($request) && method_exists($request, 'get_header')) {
            $auth = (string) $request->get_header('authorization');
            if ($auth === '') {
                $auth = (string) $request->get_header('x_jovion_hub_token');
                if ($auth !== '') return trim($auth);
            }
        }
        if ($auth !== '' && preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) {
            return trim($m[1]);
        }
        return '';
    }

    private static function client_ip($request): string {
        // Validate rather than merely sanitize: this value is only ever an
        // IP, and a malformed one should fall back, not be stored as junk.
        $ip = 'unknown';
        if (isset($_SERVER['REMOTE_ADDR'])) {
            $ip = filter_var(wp_unslash($_SERVER['REMOTE_ADDR']), FILTER_VALIDATE_IP) ?: 'unknown';
        }
        return $ip;
    }

    private static function fail_key(string $ip): string {
        return 'jovion_hub_fail_' . md5($ip);
    }

    private static function too_many_failures(string $ip): bool {
        if (!function_exists('get_transient')) return false;
        $n = (int) get_transient(self::fail_key($ip));
        return $n >= self::FAIL_MAX;
    }

    private static function note_failure(string $ip): void {
        if (!function_exists('get_transient') || !function_exists('set_transient')) return;
        $n = (int) get_transient(self::fail_key($ip));
        set_transient(self::fail_key($ip), $n + 1, self::FAIL_WINDOW);
    }

    private static function unauthorized() {
        return new WP_Error(
            'jovion_hub_unauthorized',
            __('Invalid or missing hub pairing token.', 'jovion-assistant'),
            ['status' => 401]
        );
    }
}
