<?php
/**
 * JOVION updates helper.
 *
 * WordPress caches plugin/theme/core update availability in transients
 * (`update_plugins`, `update_themes`, plus a separate core check). The
 * cache is refreshed only every 12 hours, or when the admin visits the
 * Updates dashboard page.
 *
 * Pre-M5.03, our site-health and list-plugins/themes tools read those
 * transients directly. That caused the M5.02 bug where JOVION reported
 * "no theme updates" while the admin's dashboard clearly showed Astra
 * 4.13.2 available — the dashboard had refreshed the transient on
 * page load, but the transient was stale by the time our tool was
 * called from chat in a subsequent request.
 *
 * This helper forces a fresh fetch from WP.org's update APIs before
 * the calling tool reads the data, so the agent always sees ground
 * truth. Adds 1-3 seconds of latency on the first call per request
 * cycle (network round-trip + WP processing), but eliminates the
 * "stale data is a lie" failure mode.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

class Jovion_Assistant_Updates_Helper {

    /**
     * Force WP to refresh ALL update transients. Three separate WP
     * functions, each hits a different WP.org endpoint:
     *
     *   - wp_update_plugins() → checks /update-check/1.1/ for plugins
     *   - wp_update_themes()  → checks /themes/update-check/1.1/ for themes
     *   - wp_version_check()  → checks /core/version-check/1.7/ for core
     *
     * Each respects WP's HTTP transport (timeouts, proxies, certs), so
     * if the site has no outbound network access, these are no-ops that
     * just preserve the existing (possibly empty) transient data.
     *
     * @param array $only Subset of ['plugins', 'themes', 'core']. Default all.
     */
    public static function force_refresh(array $only = ['plugins', 'themes', 'core']) {
        // Required files. The update-check helpers live in wp-admin which
        // isn't always loaded for AJAX/REST contexts where our tools run.
        if (!function_exists('wp_update_plugins')) {
            require_once ABSPATH . 'wp-includes/update.php';
        }
        if (in_array('plugins', $only, true) && function_exists('wp_update_plugins')) {
            wp_update_plugins();
        }
        if (in_array('themes', $only, true) && function_exists('wp_update_themes')) {
            wp_update_themes();
        }
        if (in_array('core', $only, true) && function_exists('wp_version_check')) {
            wp_version_check();
        }
    }
}
