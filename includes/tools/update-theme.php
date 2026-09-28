<?php
/**
 * JOVION tool: update-theme
 *
 * Updates a single installed theme to its latest WP.org version via
 * the real Theme_Upgrader API. Same pattern as update-plugin: refresh
 * the update transient first, validate the update is actually
 * available, snapshot a recovery breadcrumb, then run the upgrader.
 *
 * Themes don't have an "active" pair like plugins — there's exactly
 * one active theme at a time (the parent) plus optionally one child.
 * Updating the active theme is safe: WP doesn't deactivate it, it
 * just rewrites the files in place.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/update-theme', [
    'label'       => __('Update theme', 'jovion-assistant'),
    'description' => __('Updates an installed theme to its latest version from WordPress.org. Records the current theme version before updating; an update replaces files, so rolling it back means reinstalling that version. Returns the old and new version numbers on success. The stylesheet argument is the directory slug returned by list-themes (e.g. "astra", "twentytwentyfour"). USE THIS instead of telling the admin to update from the WP dashboard — JOVION can run the update directly. To update everything pending, use update-all instead.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-wordpress',
    'input_schema' => [
        'type'                 => 'object',
        'additionalProperties' => false,
        'properties' => [
            'stylesheet' => [
                'type'        => 'string',
                'minLength'   => 1,
                'description' => 'Theme directory slug, e.g. "astra", "twentytwentyfour". Get this from list-themes. Use this OR theme_name.',
            ],
            'theme_name' => [
                'type'        => 'string',
                'minLength'   => 1,
                'description' => 'Theme display name (e.g. "Astra", "Twenty Twenty-Four") — JOVION resolves to the stylesheet slug. Use this OR stylesheet.',
            ],
        ],
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'stylesheet'  => ['type' => 'string'],
            'name'        => ['type' => 'string'],
            'old_version' => ['type' => 'string'],
            'new_version' => ['type' => 'string'],
            'is_active'   => ['type' => 'boolean'],
            'snapshot_id' => ['type' => ['integer', 'null']],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_UpdateTheme', 'run'],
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

class Jovion_Assistant_Tool_UpdateTheme {

    public static function run($input) {
        $denied = Jovion_Assistant_Tools::require_caps('update_themes');
        if ($denied) return $denied;

        // Resolve theme (accepts stylesheet OR display name).
        $needle = (string) ($input['stylesheet'] ?? $input['theme_name'] ?? '');
        if ($needle === '') {
            return new WP_Error('theme_required', __('stylesheet or theme_name is required.', 'jovion-assistant'));
        }

        // Try to resolve via the existing theme resolver if it exists;
        // otherwise scan wp_get_themes() and match by name or slug.
        $stylesheet = self::resolve_theme($needle);
        if (is_wp_error($stylesheet)) return $stylesheet;

        $theme = wp_get_theme($stylesheet);
        if (!$theme->exists()) {
            return new WP_Error(
                'theme_not_found',
                /* translators: %s: file or plugin path */
                sprintf(__('Theme not installed: %s. Use list-themes to see available themes.', 'jovion-assistant'), $stylesheet)
            );
        }
        $old_version = (string) $theme->get('Version');
        $name        = (string) $theme->get('Name');
        $is_active   = (get_stylesheet() === $stylesheet) || (get_template() === $stylesheet);

        // Refresh update info so we see ground truth.
        if (class_exists('Jovion_Assistant_Updates_Helper')) {
            Jovion_Assistant_Updates_Helper::force_refresh(['themes']);
        }
        $update_transient = get_site_transient('update_themes');
        if (!is_object($update_transient) || empty($update_transient->response[$stylesheet])) {
            return new WP_Error(
                'no_update_available',
                /* translators: %1$s: search term */
                sprintf(__('No update is available for %1$s (currently at v%2$s). The theme is already at the latest version on WordPress.org.', 'jovion-assistant'), $name, $old_version)
            );
        }
        $new_version = (string) ($update_transient->response[$stylesheet]['new_version'] ?? '');

        // Snapshot pre-update version as recovery breadcrumb.
        $snapshot_id = null;
        do_action('jovion_assistant_pre_destructive', [
            'op_type'      => 'theme_update',
            'target'       => 'theme:' . $stylesheet,
            'before'       => [
                'stylesheet' => $stylesheet,
                'name'       => $name,
                'version'    => $old_version,
                'is_active'  => $is_active,
            ],
            'context'      => sprintf(/* translators: 1: theme name, 2: old version, 3: new version */ __('Update theme: %1$s (%2$s → %3$s)', 'jovion-assistant'), $name, $old_version, $new_version),
            'payload_kind' => 'db_row',
        ]);

        // Run the upgrader.
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/misc.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

        WP_Filesystem();
        $upgrader = new Theme_Upgrader(new WP_Ajax_Upgrader_Skin());
        $result   = $upgrader->upgrade($stylesheet);

        if (is_wp_error($result)) return $result;
        if ($result !== true) {
            $errors = $upgrader->skin->get_errors();
            if (is_wp_error($errors) && $errors->has_errors()) return $errors;
            /* translators: %s: theme name */
            return new WP_Error('update_failed', sprintf(__('Update failed for theme %s.', 'jovion-assistant'), $name));
        }

        // Re-read for confirmed new version.
        $theme_after = wp_get_theme($stylesheet);
        $confirmed   = $theme_after->exists() ? (string) $theme_after->get('Version') : $new_version;

        return [
            'stylesheet'  => $stylesheet,
            'name'        => $name,
            'old_version' => $old_version,
            'new_version' => $confirmed,
            'is_active'   => $is_active,
            'snapshot_id' => $snapshot_id,
        ];
    }

    /**
     * Resolve a stylesheet or theme name to a canonical stylesheet slug.
     * Themes are easier than plugins — there's no /plugin.php suffix —
     * so we can scan wp_get_themes() and match by either key (slug) or
     * display name. Case-insensitive on the name match.
     */
    private static function resolve_theme(string $needle) {
        $themes = wp_get_themes();
        // Exact slug match first.
        if (isset($themes[$needle])) {
            return $needle;
        }
        // Case-insensitive display-name match.
        $needle_lower = strtolower(trim($needle));
        foreach ($themes as $slug => $theme) {
            if (strtolower((string) $theme->get('Name')) === $needle_lower) {
                return (string) $slug;
            }
        }
        // Substring fallback so "twenty four" finds "twentytwentyfour".
        $needle_norm = preg_replace('/[^a-z0-9]/i', '', $needle_lower);
        foreach ($themes as $slug => $theme) {
            $slug_norm = preg_replace('/[^a-z0-9]/i', '', strtolower((string) $slug));
            $name_norm = preg_replace('/[^a-z0-9]/i', '', strtolower((string) $theme->get('Name')));
            if ($needle_norm !== '' && ($slug_norm === $needle_norm || $name_norm === $needle_norm)) {
                return (string) $slug;
            }
        }
        /* translators: %s: search term */
        return new WP_Error('theme_not_found', sprintf(__('Could not resolve "%s" to an installed theme. Use list-themes to see what\'s available.', 'jovion-assistant'), $needle));
    }
}
