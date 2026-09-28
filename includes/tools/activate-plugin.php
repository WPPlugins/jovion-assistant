<?php
/**
 * JOVION tool: activate-plugin
 *
 * Activates a plugin via WordPress's real API — runs activation hooks,
 * updates the active_plugins option, and surfaces validation errors
 * verbatim if WP rejects activation. Snapshots the previous active_plugins
 * state so the activation can be undone via the Backups tab.
 *
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/activate-plugin', [
    'label'       => __('Activate plugin', 'jovion-assistant'),
    'description' => __('Activates an installed WordPress plugin using the real activation API. Runs the plugin\'s activation hooks. The plugin_file argument is the slug returned by list-plugins (e.g. "akismet/akismet.php"). Returns an error if the plugin throws during activation. Always use this rather than renaming plugin files.', 'jovion-assistant'),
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
                'type'        => 'boolean',
                'default'     => false,
                'description' => 'Multisite only: activate network-wide. Ignored on single-site installs.',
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
    'execute_callback'    => ['Jovion_Assistant_Tool_ActivatePlugin', 'run'],
    'permission_callback' => ['Jovion_Assistant_Tools', 'permission_check'],
    'meta' => [
        'show_in_rest' => true,
        'mcp'          => ['public' => true],
        'annotations'  => [
            'readonly'    => false,
            'destructive' => false,
            'idempotent'  => true,
        ],
    ],
]);

class Jovion_Assistant_Tool_ActivatePlugin {

    public static function run($input) {
        $denied = !empty($input['network_wide'])
            ? Jovion_Assistant_Tools::require_caps('activate_plugins', 'manage_network_plugins')
            : Jovion_Assistant_Tools::require_caps('activate_plugins');
        if ($denied) return $denied;

        if (!function_exists('activate_plugin')) {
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

        // Validate the plugin actually exists on disk before trying to activate.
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

        // Snapshot the current active_plugins option so this activation can
        // be undone from the Backups tab. Capture the option's full prior
        // value as a JSON payload — that's what restore replays.
        // A network-wide change lives in a network option this plugin does
        // not record, so it is not offered for undo rather than offering an
        // undo that would do nothing.
        if (!$network_wide) {
            $current_active = (array) get_option('active_plugins', []);
            do_action('jovion_assistant_pre_destructive', [
                'op_type'      => 'db_update',
                'target'       => 'wp_options:active_plugins',
                'before'       => ['option_name' => 'active_plugins', 'option_value' => $current_active],
                'context'      => sprintf(/* translators: 1: plugin name, 2: plugin file */ __('Activate plugin: %1$s (%2$s)', 'jovion-assistant'), $plugin_data['Name'] ?? $plugin_file, $plugin_file),
                'payload_kind' => 'db_row',
            ]);
        }

        // activate_plugin() can return a WP_Error if the plugin file errors
        // during the include. We surface that verbatim — the admin needs
        // to see the actual fatal so they can fix it.
        $result = activate_plugin($plugin_file, '', $network_wide, true);
        if (is_wp_error($result)) {
            return $result;
        }

        return [
            'plugin_file' => $plugin_file,
            'name'        => (string) ($plugin_data['Name'] ?? ''),
            'was_active'  => $was_active,
            'now_active'  => is_plugin_active($plugin_file),
        ];
    }
}
