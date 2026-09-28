<?php
/**
 * JOVION uninstall data-removal setting (M6.19.7).
 *
 * One toggle, default OFF: "Remove all JOVION data when the plugin is
 * deleted." uninstall.php reads this option and only wipes when it's
 * enabled — so an accidental Delete never destroys API keys, memories,
 * chat history, or snapshots. Add-ons may read the same option for
 * their own data.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

final class Jovion_Assistant_Uninstall_Setting {

    const OPTION = 'jovion_assistant_remove_data_on_uninstall';
    const NONCE  = 'jovion_uninstall_setting';

    public static function boot(): void {
        add_action('admin_init', [__CLASS__, 'handle_save']);
    }

    public static function enabled(): bool {
        return (bool) get_option(self::OPTION, false);
    }

    public static function handle_save(): void {
        if (!isset($_POST['jovion_uninstall_setting_save']) || !current_user_can('manage_options')) return;
        check_admin_referer(self::NONCE);
        update_option(self::OPTION, !empty($_POST['remove_on_uninstall']), false);
        wp_safe_redirect(add_query_arg(['page' => 'jovion-assistant', 'uninstall_saved' => 1], admin_url('admin.php')));
        exit;
    }

    /** Rendered at the bottom of the Setup tab. */
    public static function render_section(): void {
        $enabled = self::enabled();
        ?>
        <div class="ja-section" style="border-color:#b32d2e;">
            <div class="ja-step-label"><?php esc_html_e('Data', 'jovion-assistant'); ?></div>
            <h2 class="ja-section-title"><?php esc_html_e('Uninstall & data removal', 'jovion-assistant'); ?></h2>
            <?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only banner flag; nothing is changed by reading it.
        if (!empty($_GET['uninstall_saved'])): ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Saved.', 'jovion-assistant'); ?></p></div>
            <?php endif; ?>
            <p class="ja-lede"><?php esc_html_e('By default, deleting JOVION keeps its data (API keys, persona, memories, chat history, snapshots, settings) so you can reinstall without losing anything. Enable this to wipe everything on delete instead.', 'jovion-assistant'); ?></p>
            <form method="post">
                <?php wp_nonce_field(self::NONCE); ?>
                <input type="hidden" name="jovion_uninstall_setting_save" value="1">
                <label style="display:inline-flex; align-items:center; gap:8px; font-weight:600;">
                    <input type="checkbox" name="remove_on_uninstall" value="1" <?php checked($enabled); ?>>
                    <?php esc_html_e('Remove ALL JOVION data when the plugin is deleted', 'jovion-assistant'); ?>
                </label>
                <p class="description"><?php esc_html_e('Covers this plugin\'s settings, API keys, memory, Connections pairings, cached data, and its chat history, snapshot and activity tables. This cannot be undone.', 'jovion-assistant'); ?></p>
                <p><button class="button <?php echo $enabled ? '' : 'button-primary'; ?>"><?php esc_html_e('Save', 'jovion-assistant'); ?></button></p>
            </form>
        </div>
        <?php
    }
}
