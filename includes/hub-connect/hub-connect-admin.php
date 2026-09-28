<?php
/**
 * JOVION Hub Connect — Connections admin screen (CLIENT side).
 *
 * Lets the site owner mint a one-time pairing code to hand to an agency
 * hub, see which hubs are paired, and revoke any of them instantly.
 * Registers its own submenu under the JOVION parent menu so it stays
 * self-contained.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 */

if (!defined('ABSPATH')) exit;

class Jovion_Assistant_Hub_Connect_Admin {

    const SLUG  = 'jovion-assistant-connections';
    const NONCE = 'jovion_hub_connect';

    public static function menu() {
        add_submenu_page(
            'jovion-assistant',
            __('Connections', 'jovion-assistant'),
            __('Connections', 'jovion-assistant'),
            'manage_options',
            self::SLUG,
            [__CLASS__, 'render']
        );
    }

    /**
     * Filter callback for `jovion_assistant_admin_tabs`: append Connections to
     * the Free horizontal tab strip.
     *
     * Appending (rather than splicing) puts it last, after Tools — it's an
     * integration concern, not part of the setup sequence. Guarded against a
     * non-array filter value and against double-registration.
     *
     * @param array<string,string> $tabs slug => label
     * @return array<string,string>
     */
    public static function register_tab($tabs) {
        if (!is_array($tabs)) {
            return $tabs;
        }
        if (!isset($tabs[self::SLUG])) {
            $tabs[self::SLUG] = __('Connections', 'jovion-assistant');
        }
        return $tabs;
    }

    public static function render() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage connections.', 'jovion-assistant'));
        }

        $pairing   = new Jovion_Assistant_Hub_Pairing();
        $new_token = '';
        $notice    = '';

        // Handle actions.
        if (!empty($_POST['jovion_hub_action'])) {
            check_admin_referer(self::NONCE);
            $action = sanitize_key(wp_unslash($_POST['jovion_hub_action']));

            if ($action === 'generate') {
                $label  = isset($_POST['label']) ? sanitize_text_field(wp_unslash($_POST['label'])) : '';
                $result = $pairing->generate($label, ['status:read']);
                $new_token = $result['token']; // shown once, below
                $notice = __('Pairing code generated. Copy it now — it will not be shown again.', 'jovion-assistant');
            } elseif ($action === 'revoke' && !empty($_POST['id'])) {
                $pairing->revoke(sanitize_text_field(wp_unslash($_POST['id'])));
                $notice = __('Connection revoked.', 'jovion-assistant');
            }
        }

        $pairings = $pairing->listing();
        $is_https = (strpos((string) home_url(), 'https://') === 0);

        // M6.29.23: render inside the JOVION shell so Connections sits in the
        // Free horizontal tab strip like every other Free page.
        if (class_exists('Jovion_Assistant_Admin_Shell')
            && method_exists('Jovion_Assistant_Admin_Shell', 'render')) {
            Jovion_Assistant_Admin_Shell::render(self::SLUG, static function () use ($pairings, $new_token, $notice, $is_https) {
                self::render_body($pairings, $new_token, $notice, $is_https);
            });
            return;
        }

        // Standalone fallback: no JOVION shell present — hub-connect is designed
        // to be liftable into a separate companion plugin, so it must still
        // render on its own. Plain WP wrap plus the copper buttons the shell
        // would otherwise have supplied.
        ?>
        <div class="wrap jovion-hub-wrap">
            <?php self::render_body($pairings, $new_token, $notice, $is_https); ?>
        </div>
        <?php
    }

    /**
     * The Connections page body, without any outer container. Called inside the
     * JOVION shell when it's available, and inside a plain WP wrap when it
     * isn't. Section markup follows the Free tab convention (.ja-section /
     * .ja-step-label / .ja-section-title / .ja-lede) used by Chatbot and
     * Playground.
     *
     * @param array  $pairings  rows from Jovion_Assistant_Hub_Pairing::listing()
     * @param string $new_token a just-minted token to show once, or ''
     * @param string $notice    a success notice to show, or ''
     * @param bool   $is_https  whether this site is served over HTTPS
     */
    private static function render_body(array $pairings, string $new_token, string $notice, bool $is_https) {
        ?>
        <div class="ja-section">
            <div class="ja-step-label"><?php esc_html_e('Hub Link', 'jovion-assistant'); ?></div>
            <h1 class="ja-section-title"><?php echo esc_html__('JOVION Connections', 'jovion-assistant'); ?></h1>
            <p class="ja-lede">
                <?php echo esc_html__(
                    'This screen is here to facilitate clients running an Agency Hub. It connects this site to a JOVION Agency Hub (part of JOVION Agency, a paid product) for read-only monitoring. Generate a pairing code here, then paste it (with this site\'s URL) into the hub. The hub can read this site\'s update and health status — nothing else — and you can revoke access at any time.',
                    'jovion-assistant'
                ); ?>
            </p>

            <?php if (!$is_https) : ?>
                <div class="notice notice-warning"><p>
                    <?php echo esc_html__('This site does not appear to be served over HTTPS. Pairing tokens are sent as bearer credentials, so connect over HTTPS only.', 'jovion-assistant'); ?>
                </p></div>
            <?php endif; ?>

            <?php if ($notice) : ?>
                <div class="notice notice-success"><p><?php echo esc_html($notice); ?></p></div>
            <?php endif; ?>

            <?php if ($new_token !== '') : ?>
                <div class="notice notice-info" style="padding:12px">
                    <p style="margin-top:0"><strong><?php echo esc_html__('Your pairing code (copy now):', 'jovion-assistant'); ?></strong></p>
                    <code style="display:block;padding:10px;background:#000;color:#fff;font-size:14px;word-break:break-all;border-radius:4px">
                        <?php echo esc_html($new_token); ?>
                    </code>
                    <p class="description"><?php echo esc_html__('This code is stored only as a hash. If you lose it, generate a new one.', 'jovion-assistant'); ?></p>
                </div>
            <?php endif; ?>
        </div>

        <div class="ja-section">
            <div class="ja-step-label"><?php esc_html_e('01 / Pair', 'jovion-assistant'); ?></div>
            <h2 class="ja-section-title"><?php echo esc_html__('Generate a pairing code', 'jovion-assistant'); ?></h2>
            <form method="post">
                <?php wp_nonce_field(self::NONCE); ?>
                <input type="hidden" name="jovion_hub_action" value="generate">
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="jovion-hub-label"><?php echo esc_html__('Hub label', 'jovion-assistant'); ?></label></th>
                        <td>
                            <input name="label" id="jovion-hub-label" type="text" class="regular-text"
                                   placeholder="<?php echo esc_attr__('e.g. My Agency Hub', 'jovion-assistant'); ?>">
                            <p class="description"><?php echo esc_html__('Just a name to help you recognize this connection later.', 'jovion-assistant'); ?></p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(__('Generate pairing code', 'jovion-assistant')); ?>
            </form>
        </div>

        <div class="ja-section">
            <div class="ja-step-label"><?php esc_html_e('02 / Linked', 'jovion-assistant'); ?></div>
            <h2 class="ja-section-title"><?php echo esc_html__('Connected hubs', 'jovion-assistant'); ?></h2>
            <?php if (empty($pairings)) : ?>
                <p><?php echo esc_html__('No hubs are connected yet.', 'jovion-assistant'); ?></p>
            <?php else : ?>
                <table class="widefat striped" style="max-width:760px">
                    <thead><tr>
                        <th><?php echo esc_html__('Hub', 'jovion-assistant'); ?></th>
                        <th><?php echo esc_html__('Scope', 'jovion-assistant'); ?></th>
                        <th><?php echo esc_html__('Created', 'jovion-assistant'); ?></th>
                        <th><?php echo esc_html__('Last seen', 'jovion-assistant'); ?></th>
                        <th></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($pairings as $row) : ?>
                        <tr>
                            <td><?php echo esc_html($row['label'] ?? 'Hub'); ?></td>
                            <td><code><?php echo esc_html(implode(', ', $row['scopes'] ?? [])); ?></code></td>
                            <td><?php echo esc_html(self::ago($row['created'] ?? 0)); ?></td>
                            <td><?php echo esc_html(($row['last_seen'] ?? 0) ? self::ago($row['last_seen']) : __('never', 'jovion-assistant')); ?></td>
                            <td>
                                <form method="post" data-jovion-confirm="<?php echo esc_attr(__('Revoke this connection? The hub will lose access immediately.', 'jovion-assistant')); ?>">
                                    <?php wp_nonce_field(self::NONCE); ?>
                                    <input type="hidden" name="jovion_hub_action" value="revoke">
                                    <input type="hidden" name="id" value="<?php echo esc_attr($row['id'] ?? ''); ?>">
                                    <button type="submit" class="button button-link-delete"><?php echo esc_html__('Revoke', 'jovion-assistant'); ?></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    private static function ago($ts): string {
        $ts = (int) $ts;
        if ($ts <= 0) return '—';
        if (function_exists('human_time_diff') && function_exists('current_time')) {
            /* translators: %s: human-readable time difference */
            return sprintf(__('%s ago', 'jovion-assistant'), human_time_diff($ts, time()));
        }
        return gmdate('Y-m-d H:i', $ts);
    }
}
