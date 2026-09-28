<?php
/**
 * JOVION Hub Connect — bootstrap (CLIENT side).
 *
 * Loaded by the Free plugin. Wires up the pairing-token validator, the
 * read-only REST endpoints a paired hub calls, and the Connections admin
 * screen. Entirely self-contained under includes/hub-connect/ so it can be
 * lifted into a separate companion plugin later without code changes.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-hub-pairing.php';
require_once __DIR__ . '/class-hub-rest.php';

// REST endpoints (front + admin contexts both go through rest_api_init).
add_action('rest_api_init', ['Jovion_Assistant_Hub_Connect_REST', 'register_rest_routes']);

// Connections admin screen — only needed in wp-admin.
if (is_admin()) {
    require_once __DIR__ . '/hub-connect-admin.php';
    // Priority 20 so the JOVION parent menu (registered at default priority)
    // exists before we attach our submenu to it.
    add_action('admin_menu', ['Jovion_Assistant_Hub_Connect_Admin', 'menu'], 20);

    // M6.29.23: claim Connections as a FREE horizontal tab.
    //
    // Pairing is a client-side capability of this plugin: the site being
    // monitored needs nothing else installed. Until now this page was in
    // neither list: not in Admin_Shell::tabs(), so it rendered as a bare WP
    // page outside the shell; and because the add-on rail treats "registered
    // under our parent but not a tab" as its discovery rule, it could be
    // swept into that rail.
    //
    // Registering through the existing `jovion_assistant_admin_tabs` filter
    // rather than hardcoding the slug in the shell fixes both symptoms at
    // once (the add-on rail derives its exclusion list from tabs()) and keeps
    // hub-connect self-contained enough to lift into a companion plugin.
    add_filter('jovion_assistant_admin_tabs', ['Jovion_Assistant_Hub_Connect_Admin', 'register_tab']);
}
