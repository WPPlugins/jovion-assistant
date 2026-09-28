<?php
/**
 * JOVION tool: update-core
 *
 * Updates WordPress core to the latest stable release via the real
 * Core_Upgrader API. Same pattern as update-plugin / update-theme.
 *
 * Core updates are the riskiest of the three: a failed core update
 * can leave the site in maintenance mode or with mismatched core
 * files. WP's Core_Upgrader is well-tested and handles the atomic
 * dance reasonably (puts the site in maintenance mode, downloads,
 * verifies, extracts, switches), but if it fails mid-flight the
 * admin may need manual filesystem cleanup. We snapshot the pre-
 * update version as a recovery breadcrumb and surface upgrader errors
 * verbatim so the admin sees exactly what went wrong.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/update-core', [
    'label'       => __('Update WordPress core', 'jovion-assistant'),
    'description' => __('Updates WordPress core to the latest stable release. Records the current version before updating; an update replaces files, so rolling it back means restoring a full site backup. USE THIS instead of telling the admin to update from the WP dashboard — JOVION can run the update directly. Core updates are higher-risk than plugin/theme updates (a failed update can leave the site in maintenance mode), so verify a recent full-site backup exists before running. To update everything pending, use update-all instead.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-wordpress',
    'input_schema' => [
        'type'                 => 'object',
        'additionalProperties' => false,
        'properties' => new stdClass(), // no inputs
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'old_version' => ['type' => 'string'],
            'new_version' => ['type' => 'string'],
            'snapshot_id' => ['type' => ['integer', 'null']],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_UpdateCore', 'run'],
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

class Jovion_Assistant_Tool_UpdateCore {

    public static function run($input) {
        global $wp_version;

        $denied = Jovion_Assistant_Tools::require_caps('update_core');
        if ($denied) return $denied;

        $old_version = (string) $wp_version;

        // Refresh + check for an available update.
        if (class_exists('Jovion_Assistant_Updates_Helper')) {
            Jovion_Assistant_Updates_Helper::force_refresh(['core']);
        }
        if (!function_exists('get_core_updates')) {
            require_once ABSPATH . 'wp-admin/includes/update.php';
        }
        $updates = get_core_updates(['dismissed' => false]);
        if (!is_array($updates) || empty($updates) || !isset($updates[0])
            || ($updates[0]->response ?? '') !== 'upgrade') {
            return new WP_Error(
                'no_update_available',
                /* translators: %s: version number */
                sprintf(__('No core update is available. WordPress is at v%s, which is the latest stable release.', 'jovion-assistant'), $old_version)
            );
        }
        $update      = $updates[0];
        $new_version = (string) ($update->version ?? '');

        // Snapshot the pre-update version as a recovery breadcrumb.
        // Core can't be fully reverted by us — the admin would need to
        // restore wp-includes/wp-admin/index.php from a real backup — but
        // the snapshot row gives them what version to reinstall.
        $snapshot_id = null;
        do_action('jovion_assistant_pre_destructive', [
            'op_type'      => 'core_update',
            'target'       => 'wp_core',
            'before'       => ['version' => $old_version],
            'context'      => sprintf(/* translators: 1: old version, 2: new version */ __('Update WordPress core: %1$s → %2$s', 'jovion-assistant'), $old_version, $new_version),
            'payload_kind' => 'db_row',
        ]);

        // Run the core upgrader.
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/misc.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

        WP_Filesystem();
        $upgrader = new Core_Upgrader(new WP_Ajax_Upgrader_Skin());
        $result   = $upgrader->upgrade($update);

        if (is_wp_error($result)) return $result;

        // Core_Upgrader returns the new version string on success.
        $confirmed = is_string($result) ? $result : $new_version;

        return [
            'old_version' => $old_version,
            'new_version' => $confirmed,
            'snapshot_id' => $snapshot_id,
        ];
    }
}
