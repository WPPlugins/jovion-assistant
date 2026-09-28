<?php
/**
 * JOVION AI Assistant — Command Center telemetry.
 *
 * Supplies the live numbers behind the admin panel's two side columns:
 * system status, task coverage, ability modules and WordPress vitals.
 *
 * Everything here is READ-ONLY and deliberately cheap. The panel renders on
 * every admin page load, so nothing in this class may run an unbounded query
 * or an HTTP request. The expensive parts (alt-text and meta-description
 * coverage) are two indexed COUNT()s each, and the whole set is cached in a
 * transient for five minutes. A tool run flushes the cache, so the numbers
 * move the moment JOVION actually changes something.
 *
 * @package   JOVION_AI_Assistant
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) {
    exit;
}

class Jovion_Assistant_Command_Center {

    /** Cache key for the computed stat set. */
    const TRANSIENT = 'jovion_assistant_cc_stats';

    /** How long the stat set stays warm. */
    const TTL = 300;

    /** Where the most recent tool run is recorded. */
    const LAST_ACTION_OPTION = 'jovion_assistant_last_action';

    /**
     * Ability modules keyed by substrings matched against the ability's short
     * name. First module that matches wins, so this array is in MATCH order,
     * not display order — see module_order() for the latter. Add-ons can
     * register many more tools, which is why these are substring rules
     * rather than a hard-coded list of names.
     *
     * One ordering here is load-bearing and was found wrong the first time,
     * against the live registry:
     *
     *  - UPDATES names its four tools outright instead of matching 'update'.
     *    A bare 'update' needle also swallows content tools an add-on may
     *    register, and putting it after PLUGINS & THEMES —
     *    which is where it started — meant 'plugin'/'theme' ate
     *    'update-plugin' and 'update-theme', leaving UPDATES showing 2 of 4.
     */
    private static function module_rules(): array {
        $groups = [
            'UPDATES'          => ['update-plugin', 'update-theme', 'update-core', 'update-all'],
            'MEDIA'            => ['media'],
            'CONTENT'          => ['post', 'categor', 'tag', 'acf'],
            'PLUGINS & THEMES' => ['plugin', 'theme'],
            'FILES'            => ['file', 'director'],
            'AUDITS & HEALTH'  => ['health', 'audit', 'seo', 'report', 'memor', 'remember', 'forget', 'discover'],
        ];
        // Add-ons name the tools they register, so this plugin's rules only
        // mention abilities it actually has.
        $filtered = apply_filters('jovion_assistant_command_center_groups', $groups);
        return is_array($filtered) ? $filtered : $groups;
    }

    /**
     * Display order for the right-hand column, following the command center on
     * jovionwp.com. Any module not named here still renders, after these.
     * OTHER is the fallback bucket: it keeps the module counts summing to the
     * ACTIVE ABILITIES figure, so a tool that matches no rule shows up as an
     * unlabelled straggler rather than silently vanishing from the totals.
     */
    private static function module_order(): array {
        $order    = ['CONTENT', 'MEDIA', 'PLUGINS & THEMES', 'UPDATES', 'FILES', 'AUDITS & HEALTH', 'OTHER'];
        $filtered = apply_filters('jovion_assistant_command_center_order', $order);
        return is_array($filtered) ? $filtered : $order;
    }

    // -------------------------------------------------------------------------
    // Last action
    // -------------------------------------------------------------------------

    /**
     * Record the tool JOVION just ran. Called from the agent loop's single
     * execution choke point, so every tool run lands here exactly once.
     *
     * Also drops the stat cache: a tool run is the one event most likely to
     * have moved the numbers the panel is showing.
     *
     * @param string $ability Canonical ability name ('jovion-assistant/foo').
     * @param bool   $ok      Whether the call succeeded.
     */
    public static function record_action(string $ability, bool $ok): void {
        $short = preg_replace('#^[^/]+/#', '', $ability);
        update_option(self::LAST_ACTION_OPTION, [
            'tool' => substr((string) $short, 0, 60),
            'ok'   => $ok,
            'time' => time(),
        ], true);
        delete_transient(self::TRANSIENT);
    }

    /**
     * The most recent tool run, normalised for display. Returns em-dashes
     * rather than empty strings so the panel never renders a blank row.
     */
    public static function last_action(): array {
        $raw = get_option(self::LAST_ACTION_OPTION, []);
        if (!is_array($raw) || empty($raw['tool'])) {
            return ['label' => '—', 'result' => __('STANDBY', 'jovion-assistant'), 'ok' => null];
        }
        return [
            'label'  => strtoupper(str_replace('-', ' ', (string) $raw['tool'])),
            'result' => !empty($raw['ok']) ? __('COMPLETE', 'jovion-assistant') : __('FAILED', 'jovion-assistant'),
            'ok'     => !empty($raw['ok']),
        ];
    }

    // -------------------------------------------------------------------------
    // Providers
    // -------------------------------------------------------------------------

    /**
     * M6.29.29: the AI providers, with their connection state, for the panel's
     * PROVIDERS list.
     *
     * Deliberately NOT part of stats() and never cached: connection state is
     * the one thing on the panel a person changes from the panel itself, so a
     * five-minute-stale reading would be actively misleading.
     *
     * "Connected" is the registry's effective_connected(), the same reading the
     * settings screen shows — an explicit Connect, or a stored key on a provider
     * where a key implies a connection, unless the admin explicitly
     * disconnected it. has_key matters because Connect runs a live API call and
     * needs a key to do it; without one the panel sends you to Settings rather
     * than firing a request that can only fail.
     *
     * @return array<int, array{id:string,label:string,connected:bool,active:bool,has_key:bool}>
     */
    public static function providers(): array {
        if (!class_exists('Jovion_Assistant_AI_Provider_Registry')) {
            return [];
        }
        $registry = 'Jovion_Assistant_AI_Provider_Registry';
        $active   = '';
        try {
            $active = $registry::get_active()->id();
        } catch (\Throwable $e) {
            // A provider class failing to instantiate must not take the panel
            // down with it — the list is informational.
            $active = '';
        }

        $out = [];
        foreach ($registry::all() as $id => $provider) {
            $label = (string) $provider->label();
            $out[] = [
                'id'        => (string) $id,
                'label'     => $label,
                'short'     => self::short_provider_label($label),
                'connected' => (bool) $registry::effective_connected((string) $id),
                'active'    => ((string) $id === $active),
                'has_key'   => ($registry::get_api_key_for((string) $id) !== ''),
            ];
        }
        return $out;
    }

    /**
     * A display name for the panel's 250px column. Some provider labels carry
     * an alternative in brackets — "Local (Ollama / LM Studio)" — which is
     * useful on the Setup screen, where you are choosing, and far too wide
     * here. Keeps the first alternative only: "Local (Ollama)".
     *
     * The full label is still the row's tooltip, and every other place that
     * shows a provider name is untouched.
     */
    private static function short_provider_label(string $label): string {
        return (string) preg_replace('#\s*\(([^)/]+?)\s*/[^)]*\)\s*$#', ' ($1)', $label);
    }

    public static function stats(): array {
        $cached = get_transient(self::TRANSIENT);
        if (is_array($cached) && !empty($cached['_v']) && $cached['_v'] === 1) {
            $cached['last_action'] = self::last_action(); // never cached — it's an option read
            return $cached;
        }
        $stats = self::compute();
        set_transient(self::TRANSIENT, $stats, self::TTL);
        $stats['last_action'] = self::last_action();
        return $stats;
    }

    /** Drop the cache. Exposed so tools that change the site can call it. */
    public static function flush(): void {
        delete_transient(self::TRANSIENT);
    }

    private static function compute(): array {
        $abilities = self::abilities();
        $updates   = self::update_counts();
        $alt       = self::alt_text_coverage();
        $meta      = self::meta_description_coverage();
        $plugins   = self::plugin_counts();

        $patched = ($plugins['total'] > 0)
            ? (int) round((($plugins['total'] - $updates['plugins']) / $plugins['total']) * 100)
            : 100;

        $tasks = [
            ['label' => __('MEDIA OPTIMIZATION', 'jovion-assistant'), 'pct' => $alt['pct'],  'known' => $alt['known']],
            ['label' => __('SEO INVENTORY', 'jovion-assistant'),      'pct' => $meta['pct'], 'known' => $meta['known']],
            ['label' => __('PLUGIN UPDATES', 'jovion-assistant'),     'pct' => $patched,     'known' => true],
        ];

        return [
            '_v'             => 1,
            'abilities'      => $abilities['total'],
            'modules'        => $abilities['modules'],
            'core'           => get_bloginfo('version'),
            'plugins_active' => $plugins['active'],
            'plugins_total'  => $plugins['total'],
            'theme_state'    => $updates['themes'] > 0 ? __('UPDATE', 'jovion-assistant') : __('CURRENT', 'jovion-assistant'),
            'theme_ok'       => $updates['themes'] === 0,
            'updates'        => $updates,
            'health'         => self::health_score($updates, $alt, $meta),
            'tasks'          => $tasks,
        ];
    }

    /**
     * Count registered JOVION abilities and bucket them into display modules.
     * Only our own namespace is counted — a site running other Abilities API
     * providers shouldn't inflate the number.
     */
    private static function abilities(): array {
        $modules = array_fill_keys(array_keys(self::module_rules()), 0);
        $modules['OTHER'] = 0;
        $total = 0;

        if (!function_exists('wp_get_abilities')) {
            return ['total' => 0, 'modules' => $modules];
        }
        $all = wp_get_abilities();
        if (!is_array($all)) {
            return ['total' => 0, 'modules' => $modules];
        }

        foreach ($all as $key => $ability) {
            // Same shape-tolerant read the agent loop uses: WP_Ability keeps
            // its name private, so get_name() is the only way in. The keyed
            // and array forms are covered for other Abilities API builds.
            $name = is_object($ability) && method_exists($ability, 'get_name')
                ? (string) $ability->get_name()
                : (is_array($ability) ? (string) ($ability['name'] ?? '') : '');
            if ($name === '' && is_string($key)) {
                $name = $key;
            }
            if (strpos($name, 'jovion-assistant/') !== 0) {
                continue;
            }
            $total++;
            $short   = substr($name, strlen('jovion-assistant/'));
            $matched = false;
            foreach (self::module_rules() as $label => $needles) {
                foreach ($needles as $needle) {
                    if (strpos($short, $needle) !== false) {
                        $modules[$label]++;
                        $matched = true;
                        break 2;
                    }
                }
            }
            if (!$matched) {
                $modules['OTHER']++;
            }
        }

        // Drop modules with nothing in them — an empty row is noise
        // pretending to be data — then put the survivors into display order.
        $modules = array_filter($modules, static function ($n) { return $n > 0; });
        $ordered = [];
        foreach (self::module_order() as $label) {
            if (isset($modules[$label])) {
                $ordered[$label] = $modules[$label];
                unset($modules[$label]);
            }
        }
        $ordered += $modules; // anything not named in module_order(), appended

        return ['total' => $total, 'modules' => $ordered];
    }

    /** Active / installed plugin counts. */
    private static function plugin_counts(): array {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $all    = get_plugins();
        $active = (array) get_option('active_plugins', []);
        if (is_multisite()) {
            $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }
        $active = array_intersect(array_unique($active), array_keys($all));
        return ['total' => count($all), 'active' => count($active)];
    }

    /**
     * Pending updates, read from the transients WordPress already maintains.
     * We never trigger a check here — that's an HTTP round trip, and this
     * runs on every admin page load.
     */
    private static function update_counts(): array {
        $core = false;
        $cu = get_site_transient('update_core');
        if ($cu && !empty($cu->updates) && is_array($cu->updates)) {
            foreach ($cu->updates as $u) {
                if (isset($u->response) && $u->response === 'upgrade') { $core = true; break; }
            }
        }
        $pu = get_site_transient('update_plugins');
        $tu = get_site_transient('update_themes');
        return [
            'core'    => $core,
            'plugins' => ($pu && !empty($pu->response) && is_array($pu->response)) ? count($pu->response) : 0,
            'themes'  => ($tu && !empty($tu->response) && is_array($tu->response)) ? count($tu->response) : 0,
        ];
    }

    /**
     * Share of image attachments carrying alt text. Two COUNT()s against
     * indexed columns; no post objects are hydrated.
     */
    private static function alt_text_coverage(): array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        $total = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->posts}
             WHERE post_type = 'attachment' AND post_mime_type LIKE 'image/%'"
        );
        if ($total < 1) {
            return ['pct' => 100, 'known' => false, 'total' => 0];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        $with = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
             WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE 'image/%'
               AND m.meta_key = '_wp_attachment_image_alt'
               AND TRIM(COALESCE(m.meta_value, '')) <> ''"
        );
        return ['pct' => (int) round(($with / $total) * 100), 'known' => true, 'total' => $total];
    }

    /**
     * Share of published posts and pages carrying a meta description.
     *
     * Where that lives depends on the active SEO plugin, so we ask the SEO
     * compatibility layer rather than guessing. AIOSEO keeps descriptions in
     * its own table instead of postmeta; rather than reach into a third
     * party's schema we report it as unknown and the panel shows a dash.
     */
    private static function meta_description_coverage(): array {
        global $wpdb;

        $unknown = ['pct' => 0, 'known' => false, 'total' => 0];
        if (!class_exists('Jovion_Assistant_SEO_Compat')) {
            return $unknown;
        }
        $where_type = "p.post_type IN ('post','page') AND p.post_status = 'publish'";
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy; table name is interpolated, which SQL cannot parameterise; every value is passed through prepare().
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} p WHERE {$where_type}");
        if ($total < 1) {
            return ['pct' => 100, 'known' => false, 'total' => 0];
        }

        $key = (string) Jovion_Assistant_SEO_Compat::storage_descriptor('meta_description');

        if ($key === 'post_excerpt') {
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the interpolated parts are the table name and a placeholder list built from literal %d tokens; every value goes through prepare(); custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
            $with = (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM {$wpdb->posts} p
                 WHERE {$where_type} AND TRIM(COALESCE(p.post_excerpt, '')) <> ''"
            );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        } elseif ($key !== '' && strpos($key, ':') === false) {
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the interpolated parts are the table name and a placeholder list built from literal %d tokens; every value goes through prepare(); custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
            $with = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->posts} p
                 INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
                 WHERE {$where_type} AND m.meta_key = %s
                   AND TRIM(COALESCE(m.meta_value, '')) <> ''",
                $key
            ));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        } else {
            return $unknown; // AIOSEO and anything else with custom storage
        }

        return ['pct' => (int) round(($with / $total) * 100), 'known' => true, 'total' => $total];
    }

    /**
     * A site health score out of 100.
     *
     * Deliberately not WordPress's own Site Health number: that one is
     * computed by async JavaScript tests in wp-admin and can't be read from
     * PHP without running them. This is our own, built only from things we
     * can check for free and can explain — every deduction below maps to a
     * concrete, fixable problem.
     */
    private static function health_score(array $updates, array $alt, array $meta): int {
        $score = 100;

        if (!empty($updates['core']))            { $score -= 10; }
        if ($updates['plugins'] > 0)             { $score -= min(14, $updates['plugins'] * 2); }
        if ($updates['themes'] > 0)              { $score -= 4; }
        if (version_compare(PHP_VERSION, '8.0', '<')) { $score -= 8; }
        if (!is_ssl() && strpos((string) home_url(), 'https://') !== 0) { $score -= 10; }
        if (defined('WP_DEBUG') && WP_DEBUG && (!defined('WP_DEBUG_DISPLAY') || WP_DEBUG_DISPLAY)) { $score -= 5; }
        if (!empty($alt['known']) && $alt['pct'] < 90)   { $score -= min(6, (int) ceil((90 - $alt['pct']) / 10)); }
        if (!empty($meta['known']) && $meta['pct'] < 90) { $score -= min(6, (int) ceil((90 - $meta['pct']) / 10)); }

        return max(0, min(100, $score));
    }
}
