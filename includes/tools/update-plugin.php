<?php
/**
 * JOVION tool: update-plugin
 *
 * Updates a single installed plugin to its latest WP.org version via
 * the real Plugin_Upgrader API. Forces a fresh check against WP.org
 * before reading the update transient (so admins see ground truth even
 * if WP's 12-hour cache is stale). Snapshots active_plugins + a marker
 * row of the pre-update plugin version before pulling the new code, so
 * the admin can restore the previous state from the Backups tab if the
 * update breaks the plugin.
 *
 * If the plugin is currently active and the update completes, WP
 * preserves its active state automatically (the upgrader writes the
 * new files in place; active_plugins doesn't change).
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/update-plugin', [
    'label'       => __('Update plugin', 'jovion-assistant'),
    'description' => __('Updates an installed plugin to its latest version from WordPress.org. Records the current plugin version before updating; an update replaces files, so rolling it back means reinstalling that version. Returns the old and new version numbers on success. The plugin_file argument is the slug returned by list-plugins (e.g. "akismet/akismet.php"). USE THIS instead of telling the admin to update from the WP dashboard — JOVION can run the update directly. To update everything pending, use update-all instead.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-wordpress',
    'input_schema' => [
        'type'                 => 'object',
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
        ],
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'plugin_file'   => ['type' => 'string'],
            'name'          => ['type' => 'string'],
            'old_version'   => ['type' => 'string'],
            'new_version'   => ['type' => 'string'],
            'was_active'    => ['type' => 'boolean'],
            'still_active'  => ['type' => 'boolean'],
            'reactivation_error' => ['type' => ['string', 'null'], 'description' => 'Set when the plugin was active before the update but could not be reactivated after it — usually the new version failing activation. The admin must be told.'],
            'snapshot_id'   => ['type' => ['integer', 'null']],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_UpdatePlugin', 'run'],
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

class Jovion_Assistant_Tool_UpdatePlugin {

    public static function run($input) {
        $denied = Jovion_Assistant_Tools::require_caps('update_plugins');
        if ($denied) return $denied;

        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        // Resolve plugin (accepts file slug OR display name).
        $needle = (string) ($input['plugin_file'] ?? $input['plugin_name'] ?? '');
        if ($needle === '') {
            return new WP_Error('plugin_required', __('plugin_file or plugin_name is required.', 'jovion-assistant'));
        }
        $resolved = Jovion_Assistant_Resolvers::plugin_file($needle);
        if (is_wp_error($resolved)) return $resolved;
        $plugin_file = $resolved;

        $all = get_plugins();
        if (!isset($all[$plugin_file])) {
            return new WP_Error(
                'plugin_not_found',
                /* translators: %s: file or plugin path */
                sprintf(__('Plugin not installed: %s. Use list-plugins to see available plugins.', 'jovion-assistant'), $plugin_file)
            );
        }
        $plugin_data = $all[$plugin_file];
        $old_version = (string) ($plugin_data['Version'] ?? '');
        $was_active  = is_plugin_active($plugin_file);

        // Force WP to refresh update info before checking. Without this,
        // we'd read a stale transient and tell the admin "no update
        // available" even when one is — the M5.02 bug.
        if (class_exists('Jovion_Assistant_Updates_Helper')) {
            Jovion_Assistant_Updates_Helper::force_refresh(['plugins']);
        }
        $update_transient = get_site_transient('update_plugins');
        if (!is_object($update_transient) || empty($update_transient->response[$plugin_file])) {
            return new WP_Error(
                'no_update_available',
                /* translators: %1$s: search term */
                sprintf(__('No update is available for %1$s (currently at v%2$s). The plugin is already at the latest version on WordPress.org.', 'jovion-assistant'), $plugin_data['Name'] ?? $plugin_file, $old_version)
            );
        }
        $new_version = (string) ($update_transient->response[$plugin_file]->new_version ?? '');

        // Snapshot the pre-update plugin file as a recovery breadcrumb.
        // The Backups tab can't fully restore plugin files (the new code
        // gets written in place), but the marker tells the admin what
        // version was running so they can manually re-install from
        // WP.org's plugin history if needed.
        $snapshot_id = null;
        do_action('jovion_assistant_pre_destructive', [
            'op_type'      => 'plugin_update',
            'target'       => 'plugin:' . $plugin_file,
            'before'       => [
                'plugin_file' => $plugin_file,
                'name'        => $plugin_data['Name'] ?? '',
                'version'     => $old_version,
                'was_active'  => $was_active,
            ],
            'context'      => sprintf(/* translators: 1: plugin name, 2: old version, 3: new version */ __('Update plugin: %1$s (%2$s → %3$s)', 'jovion-assistant'), $plugin_data['Name'] ?? $plugin_file, $old_version, $new_version),
            'payload_kind' => 'db_row',
        ]);

        // Pull in upgrader stack.
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/misc.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

        WP_Filesystem();
        $upgrader = new Plugin_Upgrader(new WP_Ajax_Upgrader_Skin());
        $result   = $upgrader->upgrade($plugin_file);

        if (is_wp_error($result)) {
            return $result;
        }
        if ($result !== true) {
            // Surface upgrader skin errors verbatim.
            $errors = $upgrader->skin->get_errors();
            if (is_wp_error($errors) && $errors->has_errors()) {
                return $errors;
            }
            /* translators: %s: search term */
            return new WP_Error('update_failed', sprintf(__('Update failed for %s.', 'jovion-assistant'), $plugin_data['Name'] ?? $plugin_file));
        }

        // Core's Plugin_Upgrader::upgrade() deactivates an active plugin
        // before replacing its files and does NOT reactivate it — in
        // wp-admin that's a separate step the update screens perform, which
        // this tool never had. Discovered 2026-08-31 when updating JOVION
        // itself on jovionwp.com left the plugin (and the MCP endpoint
        // serving this very tool) silently deactivated. Put the plugin back
        // the way we found it, and report honestly if that fails: an
        // activation error here usually means the NEW version fatals, which
        // the admin must hear about, not discover.
        $reactivation_error = null;
        if ($was_active && !is_plugin_active($plugin_file)) {
            $activated = activate_plugin($plugin_file);
            if (is_wp_error($activated)) {
                $reactivation_error = $activated->get_error_message();
            }
        }

        // Re-read the plugin data to get the actual installed version
        // (in case the new_version transient was wrong).
        $all_after  = get_plugins();
        $new_data   = $all_after[$plugin_file] ?? null;
        $confirmed  = $new_data ? (string) ($new_data['Version'] ?? $new_version) : $new_version;

        return [
            'plugin_file'        => $plugin_file,
            'name'               => (string) ($plugin_data['Name'] ?? ''),
            'old_version'        => $old_version,
            'new_version'        => $confirmed,
            'was_active'         => $was_active,
            'still_active'       => is_plugin_active($plugin_file),
            'reactivation_error' => $reactivation_error,
            'snapshot_id'        => $snapshot_id,
        ];
    }
}
