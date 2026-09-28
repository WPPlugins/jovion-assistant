<?php
/**
 * JOVION tool: list-plugins
 *
 * Returns every installed plugin in /wp-content/plugins/ with name, version,
 * description, author, and current active state. Read-only — no risk.
 *
 * Critical companion to activate-plugin / deactivate-plugin: those need the
 * plugin's "file" string (e.g. "akismet/akismet.php") which is hard to
 * guess — list-plugins surfaces it.
 *
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/list-plugins', [
    'label'       => __('List plugins', 'jovion-assistant'),
    'description' => __('Lists every plugin installed under wp-content/plugins/, with name, version, description, author, the WP plugin file slug needed by activate/deactivate, and whether each plugin is currently active.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-wordpress',
    'input_schema' => [
        'type'                 => 'object',
        'additionalProperties' => false,
        'properties'           => new stdClass(),
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'count'   => ['type' => 'integer'],
            'plugins' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'file'           => ['type' => 'string', 'description' => 'Plugin file slug (e.g. akismet/akismet.php) — pass this to activate/deactivate.'],
                        'name'           => ['type' => 'string'],
                        'version'        => ['type' => 'string'],
                        'description'    => ['type' => 'string'],
                        'author'         => ['type' => 'string'],
                        'plugin_uri'     => ['type' => 'string'],
                        'active'         => ['type' => 'boolean'],
                        'network_active' => ['type' => 'boolean'],
                    ],
                ],
            ],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_ListPlugins', 'run'],
    'permission_callback' => ['Jovion_Assistant_Tools', 'permission_check'],
    'meta' => [
        'show_in_rest' => true,
        'mcp'          => ['public' => true],
        'annotations'  => [
            'readonly'    => true,
            'destructive' => false,
            'idempotent'  => true,
        ],
    ],
]);

class Jovion_Assistant_Tool_ListPlugins {

    public static function run($input) {
        // get_plugins() / is_plugin_active() live in admin includes —
        // not autoloaded outside the dashboard.
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        // M5.03: force-refresh the update transient before reading it.
        // Same fix as in list-themes (the M5.02 stale-update bug). Adds
        // 1-3s of latency on first call per chat turn; eliminates the
        // "tool says no update available, dashboard says yes" lie.
        if (class_exists('Jovion_Assistant_Updates_Helper')) {
            Jovion_Assistant_Updates_Helper::force_refresh(['plugins']);
        }
        $update_resp  = [];
        $update_trans = get_site_transient('update_plugins');
        if (is_object($update_trans) && !empty($update_trans->response)) {
            $update_resp = (array) $update_trans->response;
        }

        $all = get_plugins();
        $out = [];
        foreach ($all as $file => $data) {
            $has_update  = isset($update_resp[$file]);
            $new_version = $has_update ? (string) ($update_resp[$file]->new_version ?? '') : '';
            $out[] = [
                'file'             => $file,
                'name'             => (string) ($data['Name']        ?? ''),
                'version'          => (string) ($data['Version']     ?? ''),
                'description'      => (string) ($data['Description'] ?? ''),
                'author'           => (string) ($data['Author']      ?? ''),
                'plugin_uri'       => (string) ($data['PluginURI']   ?? ''),
                'active'           => (bool)   is_plugin_active($file),
                'network_active'   => (bool)   (function_exists('is_plugin_active_for_network') && is_plugin_active_for_network($file)),
                // M5.03: per-plugin update availability.
                'update_available' => $has_update,
                'new_version'      => $new_version,
            ];
        }

        // Sort: active plugins first, then alphabetical by name.
        usort($out, function($a, $b) {
            if ($a['active'] !== $b['active']) {
                return $a['active'] ? -1 : 1;
            }
            return strcasecmp($a['name'], $b['name']);
        });

        return ['count' => count($out), 'plugins' => $out];
    }
}
