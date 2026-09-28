<?php
/**
 * JOVION tool: update-all
 *
 * Runs every pending plugin, theme, and core update in a single call.
 * Order: plugins → themes → core (plugins first because they're the
 * most common AND most likely to fail; if a plugin update breaks the
 * site we haven't also touched themes/core, making recovery simpler.
 * Core last because a core update reshuffles WP internals that the
 * upgrader uses).
 *
 * Each individual update goes through the same snapshot + run pattern
 * as the dedicated update-plugin / update-theme / update-core tools.
 * If one update fails, the orchestrator stops and returns a partial-
 * success report rather than blindly continuing. This lets the admin
 * see exactly which updates ran cleanly + which one broke + which
 * ones never got attempted, instead of a confusing "did everything
 * update or not?" outcome.
 *
 * Returns a structured per-item report so the agent can summarize for
 * the admin: "I updated 4 of 5 plugins; the 5th (FooBar 2.1.0) failed
 * with [error]. Themes and core weren't attempted because of the
 * plugin failure. Want me to retry that plugin or skip it?"
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/update-all', [
    'label'       => __('Update everything', 'jovion-assistant'),
    'description' => __('Runs all pending plugin, theme, and core updates in one call. Order: plugins first, then themes, then core. Records the previous version before each individual update. If any update fails, stops and returns a partial-success report — does NOT blindly continue. Returns a per-item list so you can summarize for the admin. USE THIS when the admin asks to "update everything" or "run all updates"; use the individual update-plugin / update-theme / update-core tools when they want one specific update.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-wordpress',
    'input_schema' => [
        'type'                 => 'object',
        'additionalProperties' => false,
        'properties' => [
            'skip_core' => [
                'type'        => 'boolean',
                'default'     => false,
                'description' => 'If true, run plugin + theme updates but skip core. Use this when the admin explicitly wants to leave core alone (e.g. they have hosting that auto-manages core, or they\'re waiting on a paid plugin compatibility check).',
            ],
            'continue_on_failure' => [
                'type'        => 'boolean',
                'default'     => false,
                'description' => 'If true, continue running subsequent updates even when one fails. Default is false (stop at first failure) — safer for the admin to see one failure at a time than a cascade.',
            ],
        ],
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'attempted'      => ['type' => 'integer'],
            'succeeded'      => ['type' => 'integer'],
            'failed'         => ['type' => 'integer'],
            'skipped'        => ['type' => 'integer'],
            'stopped_early'  => ['type' => 'boolean'],
            'results'        => ['type' => 'array'],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_UpdateAll', 'run'],
    'permission_callback' => ['Jovion_Assistant_Tools', 'permission_check'],
    'meta' => [
        'show_in_rest' => true,
        'mcp'          => ['public' => true],
        'annotations'  => [
            'readonly'    => false,
            'destructive' => true,
            'idempotent'  => true,
        ],
    ],
]);

class Jovion_Assistant_Tool_UpdateAll {

    public static function run($input) {
        $skip_core           = (bool) ($input['skip_core'] ?? false);
        $continue_on_failure = (bool) ($input['continue_on_failure'] ?? false);

        $denied = $skip_core
            ? Jovion_Assistant_Tools::require_caps('update_plugins', 'update_themes')
            : Jovion_Assistant_Tools::require_caps('update_plugins', 'update_themes', 'update_core');
        if ($denied) return $denied;

        // Refresh ALL update transients up front so we know what's pending.
        if (class_exists('Jovion_Assistant_Updates_Helper')) {
            Jovion_Assistant_Updates_Helper::force_refresh();
        }
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if (!function_exists('get_core_updates')) {
            require_once ABSPATH . 'wp-admin/includes/update.php';
        }

        $results       = [];
        $attempted     = 0;
        $succeeded     = 0;
        $failed        = 0;
        $skipped       = 0;
        $stopped_early = false;

        // ---- Plugin updates ----
        $plugin_transient = get_site_transient('update_plugins');
        $pending_plugins  = (is_object($plugin_transient) && !empty($plugin_transient->response))
            ? array_keys((array) $plugin_transient->response)
            : [];

        foreach ($pending_plugins as $plugin_file) {
            $attempted++;
            $r = Jovion_Assistant_Tool_UpdatePlugin::run(['plugin_file' => $plugin_file]);
            if (is_wp_error($r)) {
                $failed++;
                $results[] = [
                    'kind'    => 'plugin',
                    'target'  => $plugin_file,
                    'success' => false,
                    'error'   => $r->get_error_message(),
                ];
                if (!$continue_on_failure) {
                    $skipped       = self::count_remaining($pending_plugins, $plugin_file, $skip_core);
                    $stopped_early = true;
                    return self::build_report($attempted, $succeeded, $failed, $skipped, $stopped_early, $results);
                }
            } else {
                $succeeded++;
                $results[] = [
                    'kind'        => 'plugin',
                    'target'      => $plugin_file,
                    'name'        => $r['name'] ?? '',
                    'success'     => true,
                    'old_version' => $r['old_version'] ?? '',
                    'new_version' => $r['new_version'] ?? '',
                ];
            }
        }

        // ---- Theme updates ----
        $theme_transient = get_site_transient('update_themes');
        $pending_themes  = (is_object($theme_transient) && !empty($theme_transient->response))
            ? array_keys((array) $theme_transient->response)
            : [];

        foreach ($pending_themes as $stylesheet) {
            $attempted++;
            $r = Jovion_Assistant_Tool_UpdateTheme::run(['stylesheet' => $stylesheet]);
            if (is_wp_error($r)) {
                $failed++;
                $results[] = [
                    'kind'    => 'theme',
                    'target'  => $stylesheet,
                    'success' => false,
                    'error'   => $r->get_error_message(),
                ];
                if (!$continue_on_failure) {
                    // Estimate remaining work for the report. We've finished
                    // all plugins, so what's left = unprocessed themes after
                    // this one, plus core if applicable.
                    $idx        = array_search($stylesheet, $pending_themes, true);
                    $remaining  = ($idx === false) ? 0 : (count($pending_themes) - $idx - 1);
                    if (!$skip_core && self::has_core_update()) $remaining++;
                    $skipped       = $remaining;
                    $stopped_early = true;
                    return self::build_report($attempted, $succeeded, $failed, $skipped, $stopped_early, $results);
                }
            } else {
                $succeeded++;
                $results[] = [
                    'kind'        => 'theme',
                    'target'      => $stylesheet,
                    'name'        => $r['name'] ?? '',
                    'success'     => true,
                    'old_version' => $r['old_version'] ?? '',
                    'new_version' => $r['new_version'] ?? '',
                ];
            }
        }

        // ---- Core update (last) ----
        if (!$skip_core && self::has_core_update()) {
            $attempted++;
            $r = Jovion_Assistant_Tool_UpdateCore::run([]);
            if (is_wp_error($r)) {
                $failed++;
                $results[] = [
                    'kind'    => 'core',
                    'target'  => 'wp_core',
                    'success' => false,
                    'error'   => $r->get_error_message(),
                ];
            } else {
                $succeeded++;
                $results[] = [
                    'kind'        => 'core',
                    'target'      => 'wp_core',
                    'success'     => true,
                    'old_version' => $r['old_version'] ?? '',
                    'new_version' => $r['new_version'] ?? '',
                ];
            }
        }

        return self::build_report($attempted, $succeeded, $failed, $skipped, $stopped_early, $results);
    }

    private static function has_core_update(): bool {
        $updates = function_exists('get_core_updates') ? get_core_updates(['dismissed' => false]) : [];
        return is_array($updates) && !empty($updates) && isset($updates[0])
            && ($updates[0]->response ?? '') === 'upgrade';
    }

    /**
     * Count what's left to do if we stop in the middle of plugin updates.
     * Includes unprocessed plugins after this one, plus all themes, plus
     * core if applicable.
     */
    private static function count_remaining(array $pending_plugins, string $current_plugin, bool $skip_core): int {
        $idx = array_search($current_plugin, $pending_plugins, true);
        if ($idx === false) return 0;
        $remaining_plugins = count($pending_plugins) - $idx - 1;
        $theme_transient   = get_site_transient('update_themes');
        $remaining_themes  = (is_object($theme_transient) && !empty($theme_transient->response))
            ? count((array) $theme_transient->response)
            : 0;
        $remaining_core = (!$skip_core && self::has_core_update()) ? 1 : 0;
        return $remaining_plugins + $remaining_themes + $remaining_core;
    }

    private static function build_report(int $attempted, int $succeeded, int $failed, int $skipped, bool $stopped_early, array $results): array {
        if ($attempted === 0) {
            return [
                'attempted'     => 0,
                'succeeded'     => 0,
                'failed'        => 0,
                'skipped'       => 0,
                'stopped_early' => false,
                'results'       => [],
                'message'       => __('No updates were pending. Everything is already at the latest version.', 'jovion-assistant'),
            ];
        }
        return [
            'attempted'     => $attempted,
            'succeeded'     => $succeeded,
            'failed'        => $failed,
            'skipped'       => $skipped,
            'stopped_early' => $stopped_early,
            'results'       => $results,
        ];
    }
}
