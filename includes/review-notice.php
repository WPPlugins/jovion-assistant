<?php
/**
 * JOVION review request.
 *
 * One small notice that asks an admin who has been using JOVION for a while
 * whether they would leave a review on WordPress.org. It is asked once:
 *
 *   - It waits until JOVION has been installed for MIN_DAYS and has completed
 *     at least MIN_ACTIONS actions, so it only reaches people who have
 *     actually used the plugin. Nobody is asked on day one.
 *   - "Leave a review" and "Don't ask again" both retire it for good, for
 *     that admin. There is no "remind me later": it is never repeated.
 *   - It offers nothing in return and never suggests a rating
 *     (WordPress.org plugin guideline 11).
 *   - It appears only on the Dashboard, the Plugins screen and JOVION's own
 *     screens, never while the first-run setup notice still has work for the
 *     admin to do.
 *
 * PHP 7.4-safe — this file loads on every admin request.
 *
 * @since 1.0.11
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

final class Jovion_Assistant_Review_Notice {

    /** Site option: when JOVION was first seen on this site (unix time). */
    const OPTION_SINCE = 'jovion_assistant_review_since';

    /** Per-user: set once the admin has answered, so it is never asked again. */
    const ANSWERED_META = 'jovion_assistant_review_answered';

    /** Cached count of successful actions, so the notice costs no query per page. */
    const COUNT_TRANSIENT = 'jovion_assistant_review_actions';

    const MIN_DAYS    = 14;
    const MIN_ACTIONS = 5;

    const REVIEW_URL = 'https://wordpress.org/support/plugin/jovion-assistant/reviews/#new-post';

    public static function boot(): void {
        // Existing installs start counting from the update that added this,
        // so nobody is asked the moment they update.
        if (false === get_option(self::OPTION_SINCE)) {
            add_option(self::OPTION_SINCE, time(), '', false);
        }
        add_action('admin_notices', [__CLASS__, 'render']);
        add_action('admin_init', [__CLASS__, 'handle_answer']);
    }

    /** Called from the activation hook as well, for a fresh install. */
    public static function mark_installed(): void {
        if (false === get_option(self::OPTION_SINCE)) {
            add_option(self::OPTION_SINCE, time(), '', false);
        }
    }

    /**
     * Both choices come back here: record the answer, then either go to
     * WordPress.org (Leave a review) or back to the screen (Don't ask again).
     */
    public static function handle_answer(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check only; the nonce is verified below.
        if (!isset($_GET['jovion_review'])) return;
        if (!current_user_can('manage_options')) return;
        check_admin_referer('jovion_review_answer');

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified by check_admin_referer() above.
        $answer = sanitize_key(wp_unslash($_GET['jovion_review']));
        update_user_meta(get_current_user_id(), self::ANSWERED_META, $answer === 'review' ? 'reviewed' : 'declined');

        if ($answer === 'review') {
            // A fixed WordPress.org address, never a value from the request.
            // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- constant external URL, see above.
            wp_redirect(self::REVIEW_URL);
            exit;
        }
        wp_safe_redirect(remove_query_arg(['jovion_review', '_wpnonce']));
        exit;
    }

    // ---------------------------------------------------------------------
    // When to ask
    // ---------------------------------------------------------------------

    private static function on_allowed_screen(): bool {
        if (!function_exists('get_current_screen')) return false;
        $screen = get_current_screen();
        if (!$screen) return false;

        $id = (string) $screen->id;
        if ($id === 'dashboard' || $id === 'plugins' || $id === 'plugins-network') return true;
        return strpos($id, 'jovion-assistant') !== false;
    }

    /** Successful actions recorded in the Activity trail, cached for 12 hours. */
    private static function successful_actions(): int {
        $cached = get_transient(self::COUNT_TRANSIENT);
        if ($cached !== false) return (int) $cached;

        $count = 0;
        if (class_exists('Jovion_Assistant_Activity') && Jovion_Assistant_Activity::ready()) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; cached in a transient above; the table name is interpolated, which SQL cannot parameterise, and the query takes no input.
            $count = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Jovion_Assistant_Activity::table() . " WHERE status = 'ok'");
        }
        // Once the bar is met it stays met, so cache that for longer.
        set_transient(self::COUNT_TRANSIENT, $count, $count >= self::MIN_ACTIONS ? WEEK_IN_SECONDS : 12 * HOUR_IN_SECONDS);
        return $count;
    }

    public static function should_ask(): bool {
        if (!current_user_can('manage_options')) return false;
        if (get_user_meta(get_current_user_id(), self::ANSWERED_META, true) !== '') return false;

        $since = (int) get_option(self::OPTION_SINCE, 0);
        if ($since <= 0 || (time() - $since) < self::MIN_DAYS * DAY_IN_SECONDS) return false;

        // Never alongside the first-run notice: a plugin that is not set up
        // yet has nothing to be reviewed for.
        if (class_exists('Jovion_Assistant_Setup_Notice')
            && !(Jovion_Assistant_Setup_Notice::provider_connected() && Jovion_Assistant_Setup_Notice::ai_enabled())) {
            return false;
        }

        return self::successful_actions() >= self::MIN_ACTIONS;
    }

    // ---------------------------------------------------------------------
    // Rendering
    // ---------------------------------------------------------------------

    public static function render(): void {
        if (!self::on_allowed_screen() || !self::should_ask()) return;

        $review_url  = wp_nonce_url(add_query_arg('jovion_review', 'review'), 'jovion_review_answer');
        $decline_url = wp_nonce_url(add_query_arg('jovion_review', 'declined'), 'jovion_review_answer');
        ?>
        <div class="notice notice-info jovion-review-notice" style="border-left-color:#CA8459;">
            <p style="font-size:14px;margin:11px 0 6px;">
                <strong><?php esc_html_e('Is JOVION helping?', 'jovion-assistant'); ?></strong>
                <?php esc_html_e('A short review on WordPress.org helps other site owners find it.', 'jovion-assistant'); ?>
            </p>
            <p style="margin:0 0 11px;">
                <a href="<?php echo esc_url($review_url); ?>" class="button button-primary" target="_blank" rel="noopener noreferrer"
                   style="background:#CA8459;border-color:#b8734a;color:#fff;box-shadow:none;text-shadow:none;vertical-align:baseline;">
                    <?php esc_html_e('Leave a review', 'jovion-assistant'); ?>
                    <span class="screen-reader-text"><?php esc_html_e('(opens in a new tab)', 'jovion-assistant'); ?></span>
                </a>
                <a href="<?php echo esc_url($decline_url); ?>" style="margin-left:12px;vertical-align:baseline;"><?php esc_html_e("Don't ask again", 'jovion-assistant'); ?></a>
            </p>
        </div>
        <?php
    }
}
