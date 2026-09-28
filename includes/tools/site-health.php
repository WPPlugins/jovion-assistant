<?php
/**
 * JOVION tool: site-health
 *
 * Read-only structured report of the site's overall health. Composes
 * WordPress core's WP_Site_Health checks (PHP version, WP updates,
 * etc) plus extras core doesn't cover (sitemap reachability,
 * robots.txt presence, debug log size, scheduled-event inventory).
 *
 * Sections:
 *   - environment  PHP/MySQL/WP versions, server software, memory limit
 *   - updates      core/plugin/theme update availability + which ones
 *   - cron         WP-Cron disabled?, scheduled-event count, next due
 *   - rest         REST API self-reachability
 *   - discovery    sitemap.xml + robots.txt presence
 *   - debug        WP_DEBUG, WP_DEBUG_DISPLAY, debug.log size
 *   - summary      overall status + flat list of actionable items
 *
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/site-health', [
    'label'       => __('Site Health', 'jovion-assistant'),
    'description' => __('Read-only structured health report for the site: PHP/WP/MySQL versions, available updates, WP-Cron status, REST API reachability, sitemap/robots presence, debug-log size. Returns a status (green/yellow/red) plus a flat list of actionable items so the admin can act on what matters. Use when the admin asks "how is my site doing?", "anything I should fix?", "what needs my attention?", or for the weekly maintenance routine.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-wordpress',
    'input_schema' => [
        'type'                 => 'object',
        'additionalProperties' => false,
        'properties' => [
            'sections' => [
                'type'        => 'array',
                'items'       => ['type' => 'string', 'enum' => ['environment', 'updates', 'cron', 'rest', 'discovery', 'debug', 'summary']],
                'description' => 'Optional. Restrict to specific sections. Default: all sections.',
            ],
        ],
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'success'      => ['type' => 'boolean'],
            'generated_at' => ['type' => 'string'],
            'environment'  => ['type' => 'object'],
            'updates'      => ['type' => 'object'],
            'cron'         => ['type' => 'object'],
            'rest'         => ['type' => 'object'],
            'discovery'    => ['type' => 'object'],
            'debug'        => ['type' => 'object'],
            'summary'      => ['type' => 'object'],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_SiteHealth', 'run'],
    'permission_callback' => ['Jovion_Assistant_Tools', 'permission_check'],
    'meta' => [
        'show_in_rest' => true,
        'mcp'          => ['public' => true],
        'annotations'  => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
    ],
]);

class Jovion_Assistant_Tool_SiteHealth {

    /**
     * Item severity → impact ranking for the summary.
     * Higher = more urgent. Used for sorting + status calculation.
     */
    const SEVERITY_INFO     = 0;
    const SEVERITY_WARNING  = 1;
    const SEVERITY_CRITICAL = 2;

    public static function run($input) {
        $requested = isset($input['sections']) && is_array($input['sections'])
            ? array_values(array_unique(array_map('strval', $input['sections'])))
            : ['environment', 'updates', 'cron', 'rest', 'discovery', 'debug', 'summary'];

        // Each section computes itself in isolation, accumulates findings
        // into the shared $items list (severity + label + suggestion),
        // and returns its own data block. The summary section reads
        // $items at the end to compute overall status.
        $items = [];
        $report = [
            'success'      => true,
            'generated_at' => gmdate('c'),
        ];

        if (in_array('environment', $requested, true)) {
            $report['environment'] = self::section_environment($items);
        }
        if (in_array('updates', $requested, true)) {
            $report['updates'] = self::section_updates($items);
        }
        if (in_array('cron', $requested, true)) {
            $report['cron'] = self::section_cron($items);
        }
        if (in_array('rest', $requested, true)) {
            $report['rest'] = self::section_rest($items);
        }
        if (in_array('discovery', $requested, true)) {
            $report['discovery'] = self::section_discovery($items);
        }
        if (in_array('debug', $requested, true)) {
            $report['debug'] = self::section_debug($items);
        }
        if (in_array('summary', $requested, true)) {
            $report['summary'] = self::section_summary($items);
        }

        return $report;
    }

    // ---------- environment ----------

    private static function section_environment(array &$items) {
        global $wpdb;

        $php_version = phpversion();
        $wp_version  = function_exists('get_bloginfo') ? get_bloginfo('version') : '';
        $db_version  = '';
        $db_kind     = 'mysql';
        if (isset($wpdb)) {
            $db_version = (string) $wpdb->db_version();
            // Heuristic: MariaDB reports a different server_info string.
            $server_info = method_exists($wpdb, 'db_server_info') ? (string) $wpdb->db_server_info() : '';
            if (stripos($server_info, 'mariadb') !== false) {
                $db_kind = 'mariadb';
            }
        }

        // PHP version warnings — minimum supported drives the severity.
        // WP 6.x officially supports PHP 7.4+, but 7.4 is EOL and 8.0 is too.
        // 8.1+ is the practical floor for new sites.
        if (version_compare($php_version, '8.1', '<')) {
            $items[] = [
                'severity'   => self::SEVERITY_WARNING,
                'category'   => 'environment',
                /* translators: %s: version number */
                'label'      => sprintf(__('PHP %s is end-of-life or near it', 'jovion-assistant'), $php_version),
                'suggestion' => __('Ask your host to upgrade to PHP 8.1 or newer for security and performance.', 'jovion-assistant'),
            ];
        }

        // Memory limit — 64M is technically WP minimum but tight; 128M+ is healthy.
        $memory_limit_raw = function_exists('ini_get') ? (string) ini_get('memory_limit') : '';
        $memory_bytes     = self::parse_size($memory_limit_raw);
        if ($memory_bytes > 0 && $memory_bytes < 134217728) {  // < 128MB
            $items[] = [
                'severity'   => self::SEVERITY_INFO,
                'category'   => 'environment',
                /* translators: %s: memory limit */
                'label'      => sprintf(__('PHP memory limit is %s', 'jovion-assistant'), $memory_limit_raw),
                'suggestion' => __('Consider raising to 128M or higher for plugin compatibility.', 'jovion-assistant'),
            ];
        }

        // HTTPS — we use is_ssl() for runtime check + the home_url scheme
        // for "is the site CONFIGURED for HTTPS?".
        $home_url     = function_exists('home_url') ? home_url() : '';
        $home_is_https = strpos($home_url, 'https://') === 0;
        if (!$home_is_https) {
            $items[] = [
                'severity'   => self::SEVERITY_CRITICAL,
                'category'   => 'environment',
                'label'      => __('Site is not configured for HTTPS', 'jovion-assistant'),
                'suggestion' => __('Most hosts offer free SSL via Let\'s Encrypt. HTTPS is now a baseline expectation for SEO, security, and modern browser features.', 'jovion-assistant'),
            ];
        }

        return [
            'php_version'        => $php_version,
            'wp_version'         => $wp_version,
            'db_kind'            => $db_kind,
            'db_version'         => $db_version,
            'server_software'    => isset($_SERVER['SERVER_SOFTWARE']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'])) : '',
            'memory_limit'       => $memory_limit_raw,
            'memory_limit_bytes' => $memory_bytes,
            'max_upload_size'    => function_exists('size_format') && function_exists('wp_max_upload_size')
                ? size_format(wp_max_upload_size())
                : '',
            'is_https'           => $home_is_https,
            'is_multisite'       => function_exists('is_multisite') ? is_multisite() : false,
            'home_url'           => $home_url,
        ];
    }

    // ---------- updates ----------

    private static function section_updates(array &$items) {
        // M5.03: WP caches update info for 12 hours; reading the transient
        // directly produces stale "no updates available" reports when the
        // admin can see updates in their dashboard. Force a refresh so
        // we always report ground truth.
        if (class_exists('Jovion_Assistant_Updates_Helper')) {
            Jovion_Assistant_Updates_Helper::force_refresh();
        }

        $core_update_available = false;
        $core_target_version   = '';
        if (function_exists('get_core_updates')) {
            $core_updates = get_core_updates(['dismissed' => false]);
            if (is_array($core_updates) && !empty($core_updates) && isset($core_updates[0]->response)
                && $core_updates[0]->response === 'upgrade') {
                $core_update_available = true;
                $core_target_version   = isset($core_updates[0]->version) ? (string) $core_updates[0]->version : '';
            }
        }
        if ($core_update_available) {
            $items[] = [
                'severity'   => self::SEVERITY_WARNING,
                'category'   => 'updates',
                /* translators: %s: version number */
                'label'      => sprintf(__('WordPress core update available (%s)', 'jovion-assistant'), $core_target_version),
                // M5.03: JOVION can update core directly. Suggestion text
                // names the tool so the agent knows what to call next.
                'suggestion' => __('Use the update-core tool to apply this update. Take a full site backup first: an update replaces files, so it can only be rolled back from a backup.', 'jovion-assistant'),
            ];
        }

        // Plugin updates.
        $plugin_updates = [];
        if (function_exists('get_plugin_updates')) {
            $plugin_updates = get_plugin_updates();
        }
        $plugin_update_count = is_array($plugin_updates) ? count($plugin_updates) : 0;
        $plugin_update_list  = [];
        foreach ((array) $plugin_updates as $file => $data) {
            $name = isset($data->Name) ? (string) $data->Name : (string) $file;
            $current = isset($data->Version) ? (string) $data->Version : '';
            $new = isset($data->update->new_version) ? (string) $data->update->new_version : '';
            $plugin_update_list[] = ['file' => (string) $file, 'name' => $name, 'current' => $current, 'new' => $new];
        }
        if ($plugin_update_count > 0) {
            $items[] = [
                'severity'   => $plugin_update_count >= 5 ? self::SEVERITY_WARNING : self::SEVERITY_INFO,
                'category'   => 'updates',
                /* translators: %d: number of plugins */
                'label'      => sprintf(_n('%d plugin update available', '%d plugin updates available', $plugin_update_count, 'jovion-assistant'), $plugin_update_count),
                'suggestion' => __('Use the update-plugin tool to apply individual updates, or update-all to run every pending update at once. JOVION records the version that was running before each update.', 'jovion-assistant'),
            ];
        }

        // Theme updates.
        $theme_updates = [];
        if (function_exists('get_theme_updates')) {
            $theme_updates = get_theme_updates();
        }
        $theme_update_count = is_array($theme_updates) ? count($theme_updates) : 0;
        $theme_update_list  = [];
        foreach ((array) $theme_updates as $stylesheet => $theme) {
            $name = method_exists($theme, 'get') ? (string) $theme->get('Name') : (string) $stylesheet;
            $current = method_exists($theme, 'get') ? (string) $theme->get('Version') : '';
            $new = isset($theme->update['new_version']) ? (string) $theme->update['new_version'] : '';
            $theme_update_list[] = ['stylesheet' => (string) $stylesheet, 'name' => $name, 'current' => $current, 'new' => $new];
        }
        if ($theme_update_count > 0) {
            $items[] = [
                'severity'   => self::SEVERITY_INFO,
                'category'   => 'updates',
                /* translators: %d: number of themes */
                'label'      => sprintf(_n('%d theme update available', '%d theme updates available', $theme_update_count, 'jovion-assistant'), $theme_update_count),
                'suggestion' => __('Use the update-theme tool to apply individual updates, or update-all to run every pending update at once. JOVION records the version that was running before each update.', 'jovion-assistant'),
            ];
        }

        return [
            'core_update_available' => $core_update_available,
            'core_target_version'   => $core_target_version,
            'plugin_updates_count'  => $plugin_update_count,
            'plugin_updates'        => $plugin_update_list,
            'theme_updates_count'   => $theme_update_count,
            'theme_updates'         => $theme_update_list,
        ];
    }

    // ---------- cron ----------

    private static function section_cron(array &$items) {
        $cron_disabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;

        // _get_cron_array() returns the raw cron table — keys are
        // unix timestamps, values are arrays of hooks at that timestamp.
        $cron = function_exists('_get_cron_array') ? _get_cron_array() : [];
        $event_count = 0;
        $overdue_count = 0;
        $next_due_ts = 0;
        $now = time();
        if (is_array($cron)) {
            foreach ($cron as $ts => $events) {
                if (!is_numeric($ts)) continue;
                $ts = (int) $ts;
                $count_at_ts = is_array($events) ? array_sum(array_map(function($e){ return is_array($e) ? count($e) : 0; }, $events)) : 0;
                $event_count += $count_at_ts;
                if ($ts < $now - 60) {
                    // 60s grace — events sometimes lag a few seconds.
                    $overdue_count += $count_at_ts;
                }
                if ($next_due_ts === 0 || $ts < $next_due_ts) {
                    $next_due_ts = $ts;
                }
            }
        }

        if ($cron_disabled) {
            $items[] = [
                'severity'   => self::SEVERITY_INFO,
                'category'   => 'cron',
                'label'      => __('WP-Cron is disabled (DISABLE_WP_CRON is true)', 'jovion-assistant'),
                'suggestion' => __('This is fine if you have a real server cron firing wp-cron.php. If not, scheduled tasks (publish-future-post, plugin maintenance) will not run.', 'jovion-assistant'),
            ];
        }
        if ($overdue_count > 5) {
            $items[] = [
                'severity'   => self::SEVERITY_WARNING,
                'category'   => 'cron',
                /* translators: %d: number of overdue events */
                'label'      => sprintf(__('%d scheduled events are overdue', 'jovion-assistant'), $overdue_count),
                'suggestion' => __('WP-Cron only fires when a visitor hits the site. On low-traffic sites, set up a real server cron pinging wp-cron.php every 5-15 minutes.', 'jovion-assistant'),
            ];
        }

        return [
            'cron_disabled'        => (bool) $cron_disabled,
            'scheduled_event_count' => (int) $event_count,
            'overdue_event_count'  => (int) $overdue_count,
            'next_event_ts'        => $next_due_ts > 0 ? (int) $next_due_ts : 0,
            'next_event_iso'       => $next_due_ts > 0 ? gmdate('c', $next_due_ts) : '',
        ];
    }

    // ---------- rest ----------

    private static function section_rest(array &$items) {
        // Self-ping the REST root. We don't measure latency; we just
        // want to know it's reachable from the WP server's network
        // perspective (catches misconfigured DNS, firewall, etc).
        $rest_url = function_exists('rest_url') ? rest_url() : '';
        $reachable = false;
        $http_code = 0;
        $error_msg = '';
        if ($rest_url !== '') {
            // A request to this site itself: verify SSL the way WordPress's own
            // loopback checks do, through https_local_ssl_verify.
            $response = wp_remote_get($rest_url, ['timeout' => 8]);
            if (is_wp_error($response)) {
                $error_msg = $response->get_error_message();
            } else {
                $http_code = (int) wp_remote_retrieve_response_code($response);
                $reachable = $http_code >= 200 && $http_code < 400;
            }
        }
        if (!$reachable) {
            $items[] = [
                'severity'   => self::SEVERITY_WARNING,
                'category'   => 'rest',
                'label'      => $http_code > 0
                    /* translators: %d: HTTP status code */
                    ? sprintf(__('REST API returned HTTP %d', 'jovion-assistant'), $http_code)
                    : __('REST API unreachable from server', 'jovion-assistant'),
                'suggestion' => __('The REST API powers Gutenberg, the block editor, and many plugins. Check security plugins or .htaccess rules that might be blocking /wp-json/.', 'jovion-assistant'),
            ];
        }
        return [
            'rest_url'      => $rest_url,
            'reachable'     => (bool) $reachable,
            'http_code'     => $http_code,
            'error_message' => $error_msg,
        ];
    }

    // ---------- discovery ----------

    private static function section_discovery(array &$items) {
        $home = function_exists('home_url') ? home_url() : '';
        $robots_url  = $home !== '' ? rtrim($home, '/') . '/robots.txt'    : '';

        // Detect maintenance mode FIRST. When a site is in maintenance,
        // most plugins return 503 for all non-admin requests — including
        // our self-fetch. Reporting a 503 sitemap as a warning when
        // the site is intentionally offline is just noise. We detect:
        //   1. .maintenance file (WP core's mechanism during updates)
        //   2. The "is in maintenance mode" filter set by maintenance plugins
        //   3. The wp_is_maintenance_mode() function (WP 5.5+)
        $maintenance = self::detect_maintenance_mode();

        // Build the sitemap candidate list. Core sitemap is /wp-sitemap.xml
        // BUT — Yoast, Rank Math, AIOSEO, and other SEO plugins disable
        // core's sitemap and serve their own at different URLs. If any
        // of them is active, prefer THEIR sitemap as the canonical one.
        // We check all candidates; the report says "you have a sitemap"
        // if at least one returns valid XML.
        $sitemap_candidates = self::sitemap_candidates($home);
        $sitemap_results    = [];
        $found_valid_sitemap = false;
        foreach ($sitemap_candidates as $cand) {
            $status = self::check_url($cand['url']);
            $is_html = $status['ok'] && self::looks_like_html($status['content_type'], $status['body_starts_with']);
            $cand_result = [
                'url'           => $cand['url'],
                'source'        => $cand['source'],
                'ok'            => $status['ok'],
                'code'          => $status['code'],
                'content_type'  => $status['content_type'],
                'is_html'       => $is_html,
                'is_valid_xml'  => $status['ok'] && !$is_html,
            ];
            $sitemap_results[] = $cand_result;
            if ($cand_result['is_valid_xml']) {
                $found_valid_sitemap = true;
            }
        }

        $robots_status = self::check_url($robots_url);

        // SITEMAP findings — only flag if NO valid sitemap was found
        // anywhere. If Yoast's sitemap_index.xml works, the fact that
        // /wp-sitemap.xml is 404 is normal (Yoast disables core).
        if (!$found_valid_sitemap) {
            // Pick the most informative result to surface — prefer one
            // that responded over one that didn't, prefer non-503 over
            // 503, prefer the core URL as the "fallback" message.
            $primary = $sitemap_results[0] ?? null;
            foreach ($sitemap_results as $r) {
                if ($r['code'] > 0 && $r['code'] !== 503) { $primary = $r; break; }
            }
            if ($primary !== null) {
                // Suppress only if EVERY candidate returned 503 AND
                // maintenance is on — that's the expected pattern.
                $all_503 = true;
                foreach ($sitemap_results as $r) {
                    if ($r['code'] !== 503) { $all_503 = false; break; }
                }
                if (!($maintenance['active'] && $all_503)) {
                    // Was the failure an HTML hijack on at least one URL?
                    $hijacked = false;
                    foreach ($sitemap_results as $r) {
                        if ($r['is_html']) { $hijacked = true; break; }
                    }
                    if ($hijacked) {
                        $items[] = [
                            'severity'   => self::SEVERITY_WARNING,
                            'category'   => 'discovery',
                            'label'      => __('Sitemap URL returns HTML, not XML', 'jovion-assistant'),
                            'suggestion' => __('A WordPress page or post with a sitemap-like slug is intercepting the URL. Search engines expect XML. Find the page (Pages → All Pages → search "sitemap") and rename or delete its slug.', 'jovion-assistant'),
                        ];
                    } else {
                        $items[] = [
                            'severity'   => self::SEVERITY_INFO,
                            'category'   => 'discovery',
                            'label'      => $primary['code'] > 0
                                /* translators: %1$s: provider name, %2$d: HTTP status code */
                                ? sprintf(__('No valid sitemap found (%1$s returned HTTP %2$d)', 'jovion-assistant'), $primary['source'], $primary['code'])
                                : __('No valid sitemap found', 'jovion-assistant'),
                            'suggestion' => self::discovery_suggestion('sitemap', $primary['code']),
                        ];
                    }
                }
            }
        }

        // ROBOTS findings
        if ($robots_status['ok'] === false) {
            if (!($maintenance['active'] && $robots_status['code'] === 503)) {
                $items[] = [
                    'severity'   => self::SEVERITY_INFO,
                    'category'   => 'discovery',
                    'label'      => $robots_status['code'] > 0
                        /* translators: %d: HTTP status code */
                        ? sprintf(__('robots.txt returned HTTP %d', 'jovion-assistant'), $robots_status['code'])
                        : __('robots.txt not reachable', 'jovion-assistant'),
                    'suggestion' => self::discovery_suggestion('robots', $robots_status['code']),
                ];
            }
        } elseif (self::looks_like_html($robots_status['content_type'], $robots_status['body_starts_with'])) {
            // robots.txt returns 200 but the body is HTML. This is
            // significant — most crawlers will treat the file as
            // missing/invalid and may handle it inconsistently. Higher
            // severity than just "not reachable" because it's silently
            // broken — the URL works, the content is wrong.
            $items[] = [
                'severity'   => self::SEVERITY_WARNING,
                'category'   => 'discovery',
                'label'      => __('robots.txt returns HTML, not plain text', 'jovion-assistant'),
                'suggestion' => __('A WordPress page or post with the slug "robots.txt" or "robots-txt" is being served at /robots.txt instead of the actual robots directives. Crawlers expect text/plain content. Find and rename or delete the page (Pages → All Pages → search for "robots") to let WordPress generate the proper virtual robots.txt.', 'jovion-assistant'),
            ];
        }

        // Surface maintenance mode separately (info, not warning) so the
        // admin sees we noticed it and didn't just falsely report success.
        if ($maintenance['active']) {
            $items[] = [
                'severity'   => self::SEVERITY_INFO,
                'category'   => 'discovery',
                /* translators: %s: status detail */
                'label'      => sprintf(__('Site is in maintenance mode (%s)', 'jovion-assistant'), $maintenance['source']),
                'suggestion' => __('While maintenance is on, visitors and search engines see a 503. Disable maintenance mode before publishing the site, and verify the sitemap and robots become reachable again.', 'jovion-assistant'),
            ];
        }

        return [
            'sitemap_candidates'   => $sitemap_results,
            'sitemap_found'        => (bool) $found_valid_sitemap,
            'robots_url'           => $robots_url,
            'robots_ok'            => $robots_status['ok'],
            'robots_code'          => $robots_status['code'],
            'robots_content_type'  => $robots_status['content_type'],
            'maintenance_mode'     => $maintenance,
        ];
    }

    /**
     * Build the sitemap candidate URL list. Always includes core's
     * /wp-sitemap.xml, then adds SEO-plugin-specific URLs if those
     * plugins are detected. Detection uses both is_plugin_active()
     * (canonical) and option-key heuristics (catches forks, dev
     * branches, unusual install paths).
     */
    private static function sitemap_candidates($home) {
        $home = rtrim((string) $home, '/');
        if ($home === '') return [];

        $candidates = [
            ['url' => $home . '/wp-sitemap.xml', 'source' => 'WordPress core'],
        ];

        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $detected = function($plugin_files, $option_keys) {
            // Either the plugin file is active in the canonical
            // wp-content/plugins layout, OR a known option key exists
            // (which means the plugin was installed at some point and
            // wrote settings — even if currently deactivated, it's
            // worth probing the URL).
            foreach ((array) $plugin_files as $f) {
                if (is_plugin_active($f)) return true;
            }
            foreach ((array) $option_keys as $k) {
                $val = get_option($k, null);
                if ($val !== null && $val !== false) return true;
            }
            return false;
        };

        // Yoast SEO + Premium: /sitemap_index.xml. Yoast writes
        // 'wpseo' / 'wpseo_titles' / 'wpseo_social' options.
        if ($detected(
            ['wordpress-seo/wp-seo.php', 'wordpress-seo-premium/wp-seo-premium.php'],
            ['wpseo', 'wpseo_titles']
        )) {
            $candidates[] = ['url' => $home . '/sitemap_index.xml', 'source' => 'Yoast SEO'];
        }
        // Rank Math: /sitemap_index.xml. Writes 'rank_math_*' options.
        if ($detected(
            ['seo-by-rank-math/rank-math.php', 'seo-by-rank-math-pro/rank-math-pro.php'],
            ['rank_math_modules', 'rank_math_options_general']
        )) {
            $candidates[] = ['url' => $home . '/sitemap_index.xml', 'source' => 'Rank Math'];
        }
        // All in One SEO: /sitemap.xml. Writes 'aioseo_options'.
        if ($detected(
            ['all-in-one-seo-pack/all_in_one_seo_pack.php', 'all-in-one-seo-pack-pro/all_in_one_seo_pack.php'],
            ['aioseo_options', 'aioseo_options_dynamic']
        )) {
            $candidates[] = ['url' => $home . '/sitemap.xml', 'source' => 'All in One SEO'];
        }
        // SEOPress: /sitemaps.xml.
        if ($detected(
            ['wp-seopress/seopress.php', 'wp-seopress-pro/seopress-pro.php'],
            ['seopress_xml_sitemap_general_enable', 'seopress_titles_option_name']
        )) {
            $candidates[] = ['url' => $home . '/sitemaps.xml', 'source' => 'SEOPress'];
        }
        // The SEO Framework: /sitemap.xml.
        if ($detected(
            ['autodescription/autodescription.php'],
            ['autodescription-site-settings']
        )) {
            $candidates[] = ['url' => $home . '/sitemap.xml', 'source' => 'The SEO Framework'];
        }

        // Dedup by URL (Yoast and Rank Math both target sitemap_index.xml)
        $seen = [];
        $out  = [];
        foreach ($candidates as $c) {
            if (isset($seen[$c['url']])) continue;
            $seen[$c['url']] = true;
            $out[] = $c;
        }
        return $out;
    }

    // ---------- debug ----------

    private static function section_debug(array &$items) {
        $debug_on   = defined('WP_DEBUG') && WP_DEBUG;
        $display_on = defined('WP_DEBUG_DISPLAY') && WP_DEBUG_DISPLAY;
        $log_on     = defined('WP_DEBUG_LOG') && WP_DEBUG_LOG;

        // WP_DEBUG_DISPLAY on its own means nothing. WordPress defines it
        // true by default and only acts on it inside wp_debug_mode() when
        // WP_DEBUG is also true — with WP_DEBUG off it never touches
        // display_errors at all. Reporting it alone made this check fire
        // CRITICAL on essentially every correctly-configured production
        // site, which is how a health report teaches people to ignore it.
        //
        // The question that actually matters is whether a visitor can see a
        // PHP error, so ask PHP. That also catches the case the old check
        // missed entirely: display_errors left on at the server level while
        // WP_DEBUG is off — genuinely dangerous, and previously silent.
        $errors_visible = filter_var((string) ini_get('display_errors'), FILTER_VALIDATE_BOOLEAN)
            || in_array(strtolower((string) ini_get('display_errors')), ['1', 'on', 'stdout'], true);

        if ($errors_visible) {
            $items[] = [
                'severity'   => self::SEVERITY_CRITICAL,
                'category'   => 'debug',
                'label'      => ($debug_on && $display_on)
                    ? __('WP_DEBUG and WP_DEBUG_DISPLAY are both on (PHP errors visible to visitors)', 'jovion-assistant')
                    : __('PHP display_errors is on (errors visible to visitors)', 'jovion-assistant'),
                'suggestion' => ($debug_on && $display_on)
                    ? __('Set `define(\'WP_DEBUG_DISPLAY\', false);` in wp-config.php, or turn WP_DEBUG off. Visible errors leak server paths and code structure.', 'jovion-assistant')
                    : __('Set display_errors = Off in php.ini or your host panel. Visible errors leak server paths and code structure.', 'jovion-assistant'),
            ];
        }

        // Debug log size — only useful if WP_DEBUG_LOG is on AND the log
        // is at the default location. Custom paths via WP_DEBUG_LOG = '/path'
        // are not introspected here.
        $log_path  = '';
        $log_bytes = 0;
        $log_exists = false;
        if (defined('WP_CONTENT_DIR')) {
            $log_path = trailingslashit(WP_CONTENT_DIR) . 'debug.log';
            if (file_exists($log_path)) {
                $log_exists = true;
                $log_bytes = (int) @filesize($log_path);
            }
        }
        if ($log_exists && $log_bytes > 50 * 1024 * 1024) {  // > 50MB
            $items[] = [
                'severity'   => self::SEVERITY_WARNING,
                'category'   => 'debug',
                /* translators: %s: file size */
                'label'      => sprintf(__('debug.log is %s', 'jovion-assistant'), function_exists('size_format') ? size_format($log_bytes) : ($log_bytes . ' bytes')),
                'suggestion' => __('A large debug.log can slow the site and fill disk. Truncate it or rotate after reviewing for recurring errors.', 'jovion-assistant'),
            ];
        }

        return [
            'wp_debug'           => (bool) $debug_on,
            'wp_debug_display'   => (bool) $display_on,
            'wp_debug_log'       => (bool) $log_on,
            'log_path'           => $log_path,
            'log_exists'         => (bool) $log_exists,
            'log_bytes'          => (int) $log_bytes,
            'log_size_human'     => $log_exists && function_exists('size_format') ? size_format($log_bytes) : '',
        ];
    }

    // ---------- summary ----------

    private static function section_summary(array &$items) {
        // Status: red if any CRITICAL, yellow if any WARNING, else green.
        $max_severity = self::SEVERITY_INFO;
        foreach ($items as $it) {
            if ((int) $it['severity'] > $max_severity) {
                $max_severity = (int) $it['severity'];
            }
        }
        $status = 'green';
        if ($max_severity === self::SEVERITY_CRITICAL) {
            $status = 'red';
        } elseif ($max_severity === self::SEVERITY_WARNING) {
            $status = 'yellow';
        }

        // Sort items by severity descending so the most urgent things
        // are at the top of the list — handy for chat output.
        usort($items, function($a, $b) {
            return (int) $b['severity'] - (int) $a['severity'];
        });

        // Convert severity ints to readable strings for the response.
        $items_out = array_map(function($it) {
            $sev_map = [
                self::SEVERITY_INFO     => 'info',
                self::SEVERITY_WARNING  => 'warning',
                self::SEVERITY_CRITICAL => 'critical',
            ];
            return [
                'severity'   => $sev_map[(int) $it['severity']] ?? 'info',
                'category'   => (string) $it['category'],
                'label'      => (string) $it['label'],
                'suggestion' => (string) $it['suggestion'],
            ];
        }, $items);

        return [
            'status'              => $status,
            'critical_count'      => count(array_filter($items, function($i){ return (int) $i['severity'] === self::SEVERITY_CRITICAL; })),
            'warning_count'       => count(array_filter($items, function($i){ return (int) $i['severity'] === self::SEVERITY_WARNING; })),
            'info_count'          => count(array_filter($items, function($i){ return (int) $i['severity'] === self::SEVERITY_INFO; })),
            'items'               => $items_out,
        ];
    }

    // ---------- helpers ----------

    /**
     * Detect maintenance mode from any of the three common signals.
     * Returns ['active' => bool, 'source' => string]. Source is a short
     * label so the report can tell the admin which mechanism is engaged.
     */
    private static function detect_maintenance_mode() {
        // 1. WordPress core maintenance file (created during core/plugin
        //    updates). Lives at ABSPATH/.maintenance and is auto-cleaned
        //    when updates finish — but a stuck file is a real failure
        //    mode, so detect it.
        if (defined('ABSPATH') && file_exists(ABSPATH . '.maintenance')) {
            return ['active' => true, 'source' => 'WP core .maintenance file'];
        }

        // 2. WP 5.5+ wp_is_maintenance_mode() — exposes core-level
        //    maintenance + lets plugins hook in via the
        //    `wp_is_maintenance_mode` filter. Most maintenance plugins
        //    (LightStart, SeedProd, WP Maintenance Mode) hook this.
        if (function_exists('wp_is_maintenance_mode') && wp_is_maintenance_mode()) {
            return ['active' => true, 'source' => 'wp_is_maintenance_mode filter'];
        }

        // 3. Elementor's maintenance mode. Stored as a single option
        //    'elementor_maintenance_mode_mode' set to either 'maintenance'
        //    or 'coming_soon' when active, empty string otherwise. Common
        //    on Elementor-built sites since it's bundled.
        $em_mode = function_exists('get_option') ? get_option('elementor_maintenance_mode_mode') : '';
        if (is_string($em_mode) && $em_mode !== '') {
            $label = $em_mode === 'coming_soon' ? 'Elementor Coming Soon' : 'Elementor Maintenance';
            return ['active' => true, 'source' => $label];
        }

        // 4. Direct check for other popular maintenance plugins by option
        //    key. LightStart / WP Maintenance Mode / SeedProd store config
        //    under specific options; fast spot-check without loading
        //    plugin code.
        $known_options = [
            'wpmm_settings'              => 'WP Maintenance Mode',
            'lightstart_settings'        => 'LightStart',
            'wpmm_general_settings'      => 'WP Maintenance Mode',
            'seed_csp4_settings_content' => 'SeedProd Coming Soon',
        ];
        foreach ($known_options as $option_name => $plugin_label) {
            $opt = function_exists('get_option') ? get_option($option_name) : false;
            if (is_array($opt) && !empty($opt['general']['status'])) {
                return ['active' => true, 'source' => $plugin_label];
            }
            if (is_array($opt) && !empty($opt['status'])) {
                return ['active' => true, 'source' => $plugin_label];
            }
        }

        return ['active' => false, 'source' => ''];
    }

    /**
     * Heuristic: does the response look like HTML when we expected
     * plain text or XML? Returns true if the content-type header
     * indicates HTML, OR if the body starts with HTML markers.
     * Used to detect WP pages hijacking /robots.txt or /wp-sitemap.xml.
     */
    private static function looks_like_html($content_type, $body_sample) {
        $ct = strtolower((string) $content_type);
        if (strpos($ct, 'text/html') !== false) {
            return true;
        }
        // Some servers strip content-type. Look for HTML markers in the
        // first 200 chars of the body. Match leading whitespace + opening
        // <!doctype, <html, or — generously — any HTML-looking tag at
        // the start.
        $sample = strtolower(ltrim((string) $body_sample));
        if ($sample === '') return false;
        if (strpos($sample, '<!doctype') === 0) return true;
        if (strpos($sample, '<html') === 0)      return true;
        // robots.txt should start with "User-agent:" or "#" comment;
        // wp-sitemap.xml should start with "<?xml". Anything else is
        // suspicious — but we only flag explicit HTML signals to avoid
        // false positives.
        if (strpos($sample, '<head') === 0)      return true;
        if (strpos($sample, '<body') === 0)      return true;
        return false;
    }

    /**
     * Pick an actionable suggestion based on what the discovery URL
     * actually returned. The cause is very different for 404 (missing
     * config) vs 503 (rate-limited / blocked) vs 5xx (server error)
     * vs 0 (unreachable). The suggestion text needs to match.
     */
    private static function discovery_suggestion($kind, $code) {
        $resource = ($kind === 'sitemap') ? 'sitemap (/wp-sitemap.xml)' : 'robots.txt';
        if ($code === 404) {
            return ($kind === 'sitemap')
                ? __('Returned 404. WordPress generates /wp-sitemap.xml by default — if missing, an SEO plugin may have replaced or disabled it. Check your SEO plugin\'s sitemap settings.', 'jovion-assistant')
                : __('Returned 404. WordPress generates a virtual robots.txt by default. A security plugin, .htaccess rule, or static robots.txt may be intercepting or blocking the request.', 'jovion-assistant');
        }
        if ($code === 503) {
            /* translators: %s: endpoint name */
            return sprintf(__('Returned 503 (Service Unavailable). The %s might be reachable to public visitors, but the WP server can\'t self-fetch it — usually because a security plugin (Wordfence, iThemes Security) or CDN (Cloudflare) is rate-limiting or blocking the WP server\'s own IP. Try opening the URL in a browser to confirm it works for visitors.', 'jovion-assistant'), $resource);
        }
        if ($code >= 500) {
            /* translators: %1$d: HTTP status code, %2$s: endpoint name */
            return sprintf(__('Returned HTTP %1$d. Server error — check error logs for the %2$s endpoint. Could be a fatal in an SEO plugin\'s sitemap handler or a server misconfiguration.', 'jovion-assistant'), $code, $resource);
        }
        if ($code >= 400) {
            /* translators: %1$d: HTTP status code, %2$s: name */
            return sprintf(__('Returned HTTP %1$d. The endpoint is being blocked. Check security plugin rules and .htaccess for blocks on /%2$s.', 'jovion-assistant'), $code, ($kind === 'sitemap' ? 'wp-sitemap.xml' : 'robots.txt'));
        }
        /* translators: %s: URL */
        return sprintf(__('Could not reach %1$s. Check your network and DNS settings.', 'jovion-assistant'), $resource);
    }

    /**
     * GET a URL with a tight timeout. Returns:
     *   ['ok' => bool, 'code' => int, 'content_type' => string, 'body_starts_with' => string]
     * Used for sitemap/robots reachability — we want to know if a public
     * crawler would find them AND get the right content type. body_starts_with
     * is a 200-char sample so callers can detect HTML where text/plain or XML
     * was expected (which is what happens when a WP page hijacks the URL).
     * Only ever called with this site's own URLs, so SSL is verified the way
     * WordPress's own loopback requests are (https_local_ssl_verify).
     */
    private static function check_url($url) {
        if ($url === '') return ['ok' => false, 'code' => 0, 'content_type' => '', 'body_starts_with' => ''];
        $response = wp_remote_get($url, ['timeout' => 6, 'redirection' => 2]);
        if (is_wp_error($response)) {
            return ['ok' => false, 'code' => 0, 'content_type' => '', 'body_starts_with' => ''];
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $ct   = (string) wp_remote_retrieve_header($response, 'content-type');
        $body = (string) wp_remote_retrieve_body($response);
        return [
            'ok'               => $code >= 200 && $code < 400,
            'code'             => $code,
            'content_type'     => $ct,
            'body_starts_with' => substr(ltrim($body), 0, 200),
        ];
    }

    /**
     * Parse a php.ini-style size string (e.g. "256M", "1G") to bytes.
     * Returns 0 if input is empty or unparseable. Mirrors WP's
     * wp_convert_hr_to_bytes() but doesn't depend on it being loaded.
     */
    private static function parse_size($size) {
        $size = trim((string) $size);
        if ($size === '' || $size === '-1') return 0;
        $num = (float) $size;
        $suffix = strtolower(substr($size, -1));
        switch ($suffix) {
            case 'g': return (int) ($num * 1024 * 1024 * 1024);
            case 'm': return (int) ($num * 1024 * 1024);
            case 'k': return (int) ($num * 1024);
            default:  return (int) $num;
        }
    }
}
