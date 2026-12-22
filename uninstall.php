<?php
/**
 * JOVION AI Assistant — uninstall (M6.19.7).
 *
 * Runs when the plugin is DELETED from the Plugins screen. Honors the
 * "Remove all JOVION data when the plugin is deleted" toggle
 * (jovion_assistant_remove_data_on_uninstall, default OFF): when off,
 * nothing is touched, so a reinstall picks up exactly where the site
 * left off; when on, every trace of the Free plugin is removed.
 *
 * SELF-CONTAINED by necessity: WordPress does not load the plugin's
 * code during uninstall, so option/table/hook names are written out
 * here verbatim. The m6197 test suite cross-checks them against the
 * plugin source so they can't drift silently.
 *
 * What "everything" means for Free:
 *  - all options/settings with the jovion_assistant_ prefix (API
 *    keys, provider/model selection, persona, memory, chatbot,
 *    playground templates, usage counters, schema markers, this very
 *    toggle)
 *  - all jovion-prefixed transients (e.g. the chatbot's rate counters)
 *    incl. their timeout rows
 *  - the jovion_hub_pairings option (Connections screen)
 *  - the {prefix}jovion_assistant_chats,
 *    {prefix}jovion_assistant_snapshots and
 *    {prefix}jovion_assistant_activity tables
 *  - the per-user dismissal flags (jovion_pro_dismissed_* and
 *    jovion_assistant_setup_notice_hidden and
 *    jovion_assistant_review_answered user meta)
 *
 * The daily Activity clean-up event is unscheduled whatever the toggle
 * says: it is not data, and with the plugin gone nothing would handle it.
 *
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/**
 * Wipe one site's Free-plugin data. Split out so multisite can loop
 * and the test harness can call it directly.
 */
function jovion_assistant_uninstall_site() {
    global $wpdb;

    wp_clear_scheduled_hook('jovion_assistant_activity_prune');

    // Toggle check — default is KEEP data.
    if (!get_option('jovion_assistant_remove_data_on_uninstall', false)) {
        return false;
    }

    // Options: everything under the Free prefix, one statement.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
    $wpdb->query(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'jovion\\_assistant\\_%'"
    ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter

    // Transients (both value and timeout rows): jovion_cb_ip_* and any
    // other jovion-prefixed ones.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
    $wpdb->query(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_jovion%' OR option_name LIKE '\\_transient\\_timeout\\_jovion%'"
    ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter

    delete_option('jovion_hub_pairings');

    // Custom tables.
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}jovion_assistant_chats");     // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}jovion_assistant_snapshots"); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}jovion_assistant_activity");  // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter

    return true;
}

/**
 * Per-user flags live in the network-wide usermeta table, so they are
 * removed once, not per site.
 */
function jovion_assistant_uninstall_user_meta() {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup on uninstall; there is no core API to delete meta by key prefix.
    $wpdb->query(
        "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE 'jovion\\_pro\\_dismissed\\_%' OR meta_key IN ('jovion_assistant_setup_notice_hidden', 'jovion_assistant_review_answered')"
    );
}

// Multisite: each site keeps its own options/tables — honor each
// site's own toggle. Single site: straight through.
if (is_multisite() && function_exists('get_sites')) {
    // The per-user flags follow the main site's toggle. Read it before the
    // loop below, which deletes that option along with the rest.
    switch_to_blog(get_main_site_id());
    $jovion_remove_user_meta = (bool) get_option('jovion_assistant_remove_data_on_uninstall', false);
    restore_current_blog();

    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $jovion_site_id) {
        switch_to_blog((int) $jovion_site_id);
        jovion_assistant_uninstall_site();
        restore_current_blog();
    }
    if ($jovion_remove_user_meta) {
        jovion_assistant_uninstall_user_meta();
    }
} else {
    if (jovion_assistant_uninstall_site()) {
        jovion_assistant_uninstall_user_meta();
    }
}
