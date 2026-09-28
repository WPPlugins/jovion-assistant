<?php
/**
 * JOVION first-run setup notice.
 *
 * A freshly activated JOVION does nothing at all until two separate things
 * are true: a provider is connected, and AI is switched on. Either one alone
 * leaves the plugin inert, and neither is obvious from the outside — the
 * plugin looks installed and the chat bubble simply never appears. This
 * notice names whichever step is still outstanding and links straight to it.
 *
 * HIDING IT
 *     It clears itself the moment setup is complete. Until then, each user
 *     can hide it with the "Hide this notice" link (stored per user in
 *     HIDDEN_META).
 *
 * WHY IT IS PURELY STATE-BASED
 *     It shows whenever either half is missing, full stop — including on a
 *     site where setup was finished once and later undone.
 *
 *     M6.29.31 recorded a permanent "completed" flag instead, on the argument
 *     that switching AI off is a deliberate parking action and nagging about
 *     it would be wrong. That was the wrong trade: it also means a provider
 *     that quietly stops being connected, or a key that gets cleared, leaves
 *     JOVION inert with nothing to say so — the exact failure this notice
 *     exists to prevent, made invisible. A plugin doing nothing should always
 *     be able to explain why.
 *
 * PHP 7.4-safe — this file loads on every admin request.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

final class Jovion_Assistant_Setup_Notice {

    /**
     * Left behind by M6.29.31, which used it to retire this notice for good.
     * Nothing reads it now — see the file docblock — and it is swept by the
     * uninstall routine along with every other jovion_assistant_ option.
     */
    const OPTION_DONE_LEGACY = 'jovion_assistant_setup_completed';

    /** Per-user: the setup state this admin chose to hide the notice for. */
    const HIDDEN_META = 'jovion_assistant_setup_notice_hidden';

    public static function boot(): void {
        add_action('admin_notices', [__CLASS__, 'render']);
        add_action('admin_init', [__CLASS__, 'handle_hide']);
    }

    /** Which steps are still open, e.g. "provider,ai". */
    private static function state(): string {
        $open = [];
        if (!self::provider_connected()) $open[] = 'provider';
        if (!self::ai_enabled())         $open[] = 'ai';
        return implode(',', $open);
    }

    /**
     * "Hide this notice" on the Dashboard and Plugins screens. An admin who
     * switched AI off on purpose should not be reminded on every visit. It is
     * hidden for the current state only: if setup changes (a provider is
     * disconnected, say), the notice speaks up again. JOVION's own screens
     * always show it.
     */
    public static function handle_hide(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check only; the nonce is verified below.
        if (!isset($_GET['jovion_hide_setup_notice'])) return;
        if (!current_user_can('manage_options')) return;
        check_admin_referer('jovion_hide_setup_notice');
        update_user_meta(get_current_user_id(), self::HIDDEN_META, self::state());
        wp_safe_redirect(remove_query_arg(['jovion_hide_setup_notice', '_wpnonce']));
        exit;
    }

    // ---------------------------------------------------------------------
    // State
    // ---------------------------------------------------------------------

    /**
     * Is any provider connected?
     *
     * Deliberately `effective_connected()` rather than "has a key saved":
     * that helper already encodes the distinctions this notice would
     * otherwise get wrong — a local model needs a successful connect,
     * because a key says nothing about whether the endpoint answers, and a
     * provider the admin explicitly disconnected stays disconnected even
     * though its key is kept for easy reconnection.
     */
    public static function provider_connected(): bool {
        if (!class_exists('Jovion_Assistant_AI_Provider_Registry')) return false;
        foreach (array_keys(Jovion_Assistant_AI_Provider_Registry::all()) as $id) {
            if (Jovion_Assistant_AI_Provider_Registry::effective_connected((string) $id)) {
                return true;
            }
        }
        return false;
    }

    /** Is the AI switch on? */
    public static function ai_enabled(): bool {
        $settings = get_option('jovion_assistant_settings', []);
        return is_array($settings) && !empty($settings['enabled']);
    }

    // ---------------------------------------------------------------------
    // Rendering
    // ---------------------------------------------------------------------

    /**
     * Where the notice may appear. The Plugins screen matters most — it is
     * where you land immediately after activating — plus the Dashboard and
     * JOVION's own pages, so the prompt is still there when you come back to
     * finish. Everywhere else in wp-admin is left alone.
     */
    private static function on_allowed_screen(): bool {
        if (!function_exists('get_current_screen')) return false;
        $screen = get_current_screen();
        if (!$screen) return false;

        $id = (string) $screen->id;
        if ($id === 'dashboard' || $id === 'plugins' || $id === 'plugins-network') return true;
        return strpos($id, 'jovion-assistant') !== false;
    }

    public static function render(): void {
        if (!current_user_can('manage_options')) return;

        $provider = self::provider_connected();
        $enabled  = self::ai_enabled();

        // Both done — nothing to say. Not recorded: if either half stops
        // being true later, this must speak up again.
        if ($provider && $enabled) return;

        if (!self::on_allowed_screen()) return;

        $screen      = function_exists('get_current_screen') ? get_current_screen() : null;
        $own_screen  = $screen && strpos((string) $screen->id, 'jovion-assistant') !== false;
        if (!$own_screen && get_user_meta(get_current_user_id(), self::HIDDEN_META, true) === self::state()) return;
        $hide_url = $own_screen ? '' : wp_nonce_url(add_query_arg('jovion_hide_setup_notice', '1'), 'jovion_hide_setup_notice');

        $setup   = admin_url('admin.php?page=jovion-assistant');
        $connect = $setup . '#ja-step-connect';
        $enable  = $setup . '#ja-step-enable';

        // One outstanding step reads very differently from two. Saying
        // "finish setting up" to someone who has done half the work, without
        // acknowledging it, invites them to redo what they already did.
        if (!$provider && !$enabled) {
            $headline = __('JOVION is installed but not switched on yet.', 'jovion-assistant');
            $body     = __('Two quick steps: connect an AI provider, then turn AI on. JOVION stays inactive until both are done.', 'jovion-assistant');
            $cta_url  = $connect;
            $cta      = __('Finish setup', 'jovion-assistant');
        } elseif ($provider && !$enabled) {
            $headline = __('Almost there — AI is still switched off.', 'jovion-assistant');
            $body     = __('Your AI provider is connected. Turn AI on and JOVION starts working.', 'jovion-assistant');
            $cta_url  = $enable;
            $cta      = __('Turn AI on', 'jovion-assistant');
        } else {
            $headline = __('Almost there — no AI provider is connected.', 'jovion-assistant');
            $body     = __('AI is switched on, but JOVION has no model to think with. Connect a provider — Gemini has a free tier and needs no card.', 'jovion-assistant');
            $cta_url  = $connect;
            $cta      = __('Connect a provider', 'jovion-assistant');
        }

        $step = function ($done, $label) {
            return '<span style="display:inline-flex;align-items:center;gap:6px;margin-right:16px;font-size:13px;color:'
                . ($done ? '#1a7f37' : '#646970') . ';">'
                . '<span aria-hidden="true">' . ($done ? '&#10003;' : '&#9675;') . '</span>'
                . esc_html($label) . '</span>';
        };
        ?>
        <div class="notice notice-warning jovion-setup-notice" style="border-left-color:#CA8459;">
            <p style="font-size:14px;margin:11px 0 6px;">
                <strong><?php echo esc_html($headline); ?></strong>
                <?php echo esc_html($body); ?>
            </p>
            <p style="margin:0 0 11px;">
                <?php
                // Deliberately shows both steps, ticked or not, so the state
                // is legible at a glance rather than inferred from the prose.
                echo $step(self::provider_connected(), __('AI provider connected', 'jovion-assistant')); // phpcs:ignore WordPress.Security.EscapeOutput
                echo $step(self::ai_enabled(), __('AI enabled', 'jovion-assistant')); // phpcs:ignore WordPress.Security.EscapeOutput
                ?>
                <a href="<?php echo esc_url($cta_url); ?>" class="button button-primary"
                   style="background:#CA8459;border-color:#b8734a;color:#fff;box-shadow:none;text-shadow:none;vertical-align:baseline;">
                    <?php echo esc_html($cta); ?>
                </a>
                <?php if ($hide_url !== ''): ?>
                    <a href="<?php echo esc_url($hide_url); ?>" style="margin-left:12px;vertical-align:baseline;"><?php esc_html_e('Hide this notice', 'jovion-assistant'); ?></a>
                <?php endif; ?>
            </p>
        </div>
        <?php
    }
}
