<?php
/**
 * JOVION tool: deactivate-plugin
 *
 * Deactivates a plugin via WordPress's real API — runs the plugin's
 * registered deactivation hooks (cron cleanup, transient cleanup, etc.) and
 * removes the slug from active_plugins. Snapshots the prior state so the
 * deactivation can be undone via the Backups tab.
 *
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/deactivate-plugin', [
    'label'       => __('Deactivate plugin', 'jovion-assistant'),
    'description' => __('Deactivates an active WordPress plugin using the real deactivation API. Runs the plugin\'s deactivation hooks (cleans up scheduled events, transients, etc.). The plugin_file argument is the slug returned by list-plugins (e.g. "akismet/akismet.php"). Always use this rather than renaming plugin files.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-wordpress',
    'input_schema' => [
        'type'                 => 'object',
        // Either plugin_file or plugin_name accepted; resolved at runtime.
        // 'required' intentionally omitted so Gemini can pass either form.
        'additionalProperties' => false,
        'properties' => [
            'plugin_file' => [
                'type'        => 'string',
                'minLength'   => 1,
                'description' => 'Plugin file slug, e.g. "akismet/akismet.php". Get this from list-plugins.',
            ],
            'plugin_name' => [
                'type'        => 'string',
                'minLength'   => 1,
                'description' => 'Plugin display name (e.g. "Akismet", "WooCommerce") — JOVION resolves to the file slug. Use this OR plugin_file.',
            ],
            'network_wide' => [
                'type'    => 'boolean',
                'default' => false,
            ],
        ],
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'plugin_file' => ['type' => 'string'],
            'name'        => ['type' => 'string'],
            'was_active'  => ['type' => 'boolean'],
            'now_active'  => ['type' => 'boolean'],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_DeactivatePlugin', 'run'],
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

class Jovion_Assistant_Tool_DeactivatePlugin {

    public static function run($input) {
        $denied = !empty($input['network_wide'])
            ? Jovion_Assistant_Tools::require_caps('activate_plugins', 'manage_network_plugins')
            : Jovion_Assistant_Tools::require_caps('activate_plugins');
        if ($denied) return $denied;

        if (!function_exists('deactivate_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        // Accept either plugin_file (canonical slug) or plugin_name (display
        // name). Resolver handles both transparently.
        $needle = (string) ($input['plugin_file'] ?? $input['plugin_name'] ?? '');
        if ($needle === '') {
            return new WP_Error('plugin_required', __('plugin_file or plugin_name is required.', 'jovion-assistant'));
        }
        $resolved = Jovion_Assistant_Resolvers::plugin_file($needle);
        if (is_wp_error($resolved)) return $resolved;
        $plugin_file  = $resolved;
        $network_wide = (bool) ($input['network_wide'] ?? false);

        // Plugin must exist on disk to deactivate sanely.
        $all = get_plugins();
        if (!isset($all[$plugin_file])) {
            return new WP_Error(
                'plugin_not_found',
                /* translators: %s: file or plugin path */
                sprintf(__('Plugin not installed: %s. Use list-plugins to see available plugins.', 'jovion-assistant'), $plugin_file)
            );
        }
        $plugin_data = $all[$plugin_file];
        $was_active  = is_plugin_active($plugin_file);

        // Snapshot active_plugins for restore.
        // A network-wide change lives in a network option this plugin does
        // not record, so it is not offered for undo rather than offering an
        // undo that would do nothing.
        if (!$network_wide) {
            $current_active = (array) get_option('active_plugins', []);
            do_action('jovion_assistant_pre_destructive', [
                'op_type'      => 'db_update',
                'target'       => 'wp_options:active_plugins',
                'before'       => ['option_name' => 'active_plugins', 'option_value' => $current_active],
                'context'      => sprintf(/* translators: 1: plugin name, 2: plugin file */ __('Deactivate plugin: %1$s (%2$s)', 'jovion-assistant'), $plugin_data['Name'] ?? $plugin_file, $plugin_file),
                'payload_kind' => 'db_row',
            ]);
        }

        // deactivate_plugins() returns void — silent on success/failure. We
        // verify by re-checking is_plugin_active afterwards.
        deactivate_plugins([$plugin_file], false, $network_wide);

        return [
            'plugin_file' => $plugin_file,
            'name'        => (string) ($plugin_data['Name'] ?? ''),
            'was_active'  => $was_active,
            'now_active'  => is_plugin_active($plugin_file),
        ];
    }
}
