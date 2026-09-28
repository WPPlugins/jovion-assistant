<?php
/**
 * JOVION tool: install-plugin
 *
 * Installs a plugin from the WordPress.org repository by its slug.
 *
 * Limited to wp.org slugs ON PURPOSE — accepting arbitrary download URLs
 * would be a malware-injection vector if Gemini were tricked into accepting
 * a URL from chat input. WP.org plugins are pre-vetted by the review team.
 * If you need a non-wp.org plugin, install it manually via the dashboard.
 *
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/install-plugin', [
    'label'       => __('Install plugin', 'jovion-assistant'),
    'description' => __('Installs a plugin from the WordPress.org repository by its slug. Optionally activates after install. Only WP.org slugs are accepted (e.g. "akismet", "wordfence"). Custom-zip installs from arbitrary URLs are not supported through this tool — for those, the admin must use the WordPress dashboard directly.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-wordpress',
    'input_schema' => [
        'type'                 => 'object',
        // Either slug or name required.
        'additionalProperties' => false,
        'properties' => [
            'slug' => [
                'type'        => 'string',
                'minLength'   => 1,
                'description' => 'WordPress.org plugin slug (the URL fragment from wordpress.org/plugins/<slug>/).',
            ],
            'name' => [
                'type'        => 'string',
                'minLength'   => 1,
                'description' => 'Plugin display name (e.g. "Yoast SEO", "Wordfence Security") — JOVION searches WordPress.org and resolves to a slug. Use this OR slug.',
            ],
            'activate' => [
                'type'        => 'boolean',
                'default'     => false,
                'description' => 'Activate immediately after install.',
            ],
        ],
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'slug'        => ['type' => 'string'],
            'plugin_file' => ['type' => 'string'],
            'name'        => ['type' => 'string'],
            'version'     => ['type' => 'string'],
            'installed'   => ['type' => 'boolean'],
            'activated'   => ['type' => 'boolean'],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_InstallPlugin', 'run'],
    'permission_callback' => ['Jovion_Assistant_Tools', 'permission_check'],
    'meta' => [
        'show_in_rest' => true,
        'mcp'          => ['public' => true],
        'annotations'  => [
            'instructions' => 'Only WP.org slugs are accepted, never arbitrary URLs. install_plugins capability is required.',
            'readonly'    => false,
            'destructive' => false,
            'idempotent'  => false,
        ],
    ],
]);

class Jovion_Assistant_Tool_InstallPlugin {

    public static function run($input) {
        $slug     = (string) ($input['slug'] ?? '');
        $name     = (string) ($input['name'] ?? '');
        $activate = (bool)   ($input['activate'] ?? false);

        $denied = $activate
            ? Jovion_Assistant_Tools::require_caps('install_plugins', 'activate_plugins')
            : Jovion_Assistant_Tools::require_caps('install_plugins');
        if ($denied) return $denied;

        // If name was provided but no slug, search WP.org for the slug.
        if ($slug === '' && $name !== '') {
            $resolved = Jovion_Assistant_Resolvers::wp_org_plugin_slug($name);
            if (is_wp_error($resolved)) return $resolved;
            $slug = $resolved;
        }

        // Slug sanity: WP.org slugs are lowercase alphanumeric + hyphens only.
        if ($slug === '' || !preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug)) {
            return new WP_Error(
                'invalid_slug',
                __('slug or name is required, and the resolved slug must be valid (lowercase letters, numbers, hyphens).', 'jovion-assistant')
            );
        }


        // Pull in the upgrader stack.
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/misc.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        require_once ABSPATH . 'wp-admin/includes/plugin-install.php';

        // Ask the WP.org plugins API for the plugin's download URL + metadata.
        $api = plugins_api('plugin_information', [
            'slug'   => $slug,
            'fields' => ['sections' => false, 'short_description' => true],
        ]);
        if (is_wp_error($api)) {
            return new WP_Error(
                'wp_org_lookup_failed',
                /* translators: %1$s: plugin slug, %2$s: error message */
                sprintf(__('Could not find "%1$s" on WordPress.org: %2$s', 'jovion-assistant'), $slug, $api->get_error_message())
            );
        }

        // Run the upgrader. Use a silent skin — we don't have a UI here,
        // we just want the result back as data.
        WP_Filesystem();
        $upgrader = new Plugin_Upgrader(new WP_Ajax_Upgrader_Skin());
        $install  = $upgrader->install($api->download_link);

        if (is_wp_error($install)) {
            return $install;
        }
        if ($install !== true) {
            // Pull the upgrader skin's accumulated errors for a useful message.
            $errors = $upgrader->skin->get_errors();
            if (is_wp_error($errors) && $errors->has_errors()) {
                return $errors;
            }
            return new WP_Error('install_failed', __('Plugin install failed.', 'jovion-assistant'));
        }

        // Resolve the installed plugin's file slug — WP doesn't return it
        // directly, so we re-scan and find the file matching this slug's dir.
        $plugin_file = self::find_plugin_file($slug);

        $activated = false;
        if ($activate && $plugin_file !== null) {
            // Snapshot active_plugins for restore.
            $current_active = (array) get_option('active_plugins', []);
            do_action('jovion_assistant_pre_destructive', [
                'op_type'      => 'db_update',
                'target'       => 'wp_options:active_plugins',
                'before'       => ['option_name' => 'active_plugins', 'option_value' => $current_active],
                'context'      => sprintf(/* translators: %s: plugin file */ __('Auto-activate after install: %s', 'jovion-assistant'), $plugin_file),
                'payload_kind' => 'db_row',
            ]);
            $activate_result = activate_plugin($plugin_file, '', false, true);
            if (is_wp_error($activate_result)) {
                // Install succeeded but activation failed — that's a partial
                // success worth reporting clearly, not silently swallowing.
                return new WP_Error(
                    'installed_but_not_activated',
                    sprintf(
                        /* translators: 1: plugin file path, 2: error message */
                        __('Plugin installed (%1$s) but activation failed: %2$s', 'jovion-assistant'),
                        $plugin_file,
                        $activate_result->get_error_message()
                    )
                );
            }
            $activated = true;
        }

        return [
            'slug'        => $slug,
            'plugin_file' => (string) ($plugin_file ?? ''),
            'name'        => (string) ($api->name    ?? ''),
            'version'     => (string) ($api->version ?? ''),
            'installed'   => true,
            'activated'   => $activated,
        ];
    }

    /**
     * After install, find the plugin's "file" slug by scanning the plugins
     * dir for one whose directory name matches the install slug.
     */
    private static function find_plugin_file(string $slug): ?string {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        foreach (array_keys(get_plugins()) as $file) {
            // "akismet/akismet.php" → "akismet"
            $dir = strpos($file, '/') !== false ? substr($file, 0, strpos($file, '/')) : '';
            if ($dir === $slug) {
                return $file;
            }
        }
        return null;
    }
}
