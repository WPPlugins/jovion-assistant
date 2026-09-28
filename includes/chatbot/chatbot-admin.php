<?php
/**
 * JOVION Front-end Chatbot — admin settings tab (M6.14).
 *
 * "Chatbot" tab in the JOVION admin shell. Every field here is editable.
 * An add-on can append its own settings section through the
 * `jovion_assistant_chatbot_admin_appearance` action.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

final class Jovion_Assistant_Chatbot_Admin {

    const PAGE_SLUG = 'jovion-assistant-chatbot';

    public static function boot(): void {
        add_action('admin_menu', [__CLASS__, 'menu'], 25);
        add_action('admin_init', [__CLASS__, 'register_settings']);
    }

    public static function menu(): void {
        add_submenu_page(
            'jovion-assistant',
            __('Chatbot', 'jovion-assistant'),
            __('Chatbot', 'jovion-assistant'),
            'manage_options',
            self::PAGE_SLUG,
            [__CLASS__, 'render']
        );
    }

    public static function register_settings(): void {
        register_setting('jovion_assistant_chatbot_group', Jovion_Assistant_Chatbot::OPTION, [
            'type'              => 'array',
            'sanitize_callback' => ['Jovion_Assistant_Chatbot', 'sanitize_settings'],
        ]);
    }

    public static function render(): void {
        $s   = Jovion_Assistant_Chatbot::settings();
        $opt = Jovion_Assistant_Chatbot::OPTION;

        Jovion_Assistant_Admin_Shell::render(self::PAGE_SLUG, static function () use ($s, $opt) {
            ?>
            <form method="post" action="options.php">
                <?php settings_fields('jovion_assistant_chatbot_group'); ?>

                <div class="ja-section">
                    <div class="ja-step-label"><?php esc_html_e('01 / Enable', 'jovion-assistant'); ?></div>
                    <h2 class="ja-section-title"><?php esc_html_e('Front-end chatbot', 'jovion-assistant'); ?></h2>
                    <p class="ja-lede"><?php esc_html_e('A public chat widget for your visitors. It answers from the persona below using your active AI provider — it has no tools and cannot change anything on your site. Add it to any page with the [JOVION_chat] shortcode.', 'jovion-assistant'); ?></p>

                    <label style="display:inline-flex; align-items:center; gap:8px; font-weight:600; margin-top:10px;">
                        <input type="checkbox" name="<?php echo esc_attr($opt); ?>[enabled]" value="1" <?php checked(!empty($s['enabled'])); ?>>
                        <?php esc_html_e('Enable the chatbot', 'jovion-assistant'); ?>
                    </label>
                    <p class="description"><?php esc_html_e('Off by default. Visitor messages count toward your daily AI usage limit.', 'jovion-assistant'); ?></p>
                </div>

                <div class="ja-section">
                    <div class="ja-step-label"><?php esc_html_e('02 / Personality', 'jovion-assistant'); ?></div>
                    <h2 class="ja-section-title"><?php esc_html_e('Identity & persona', 'jovion-assistant'); ?></h2>
                    <table class="ja-form-table">
                        <tr>
                            <th><?php esc_html_e('Bot name', 'jovion-assistant'); ?></th>
                            <td><input type="text" name="<?php echo esc_attr($opt); ?>[name]" value="<?php echo esc_attr($s['name']); ?>" class="ja-mono-input" style="max-width:320px; padding:8px 12px;"></td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('Greeting', 'jovion-assistant'); ?></th>
                            <td><input type="text" name="<?php echo esc_attr($opt); ?>[greeting]" value="<?php echo esc_attr($s['greeting']); ?>" style="width:100%; max-width:520px; padding:8px 12px;"></td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('Persona & scope', 'jovion-assistant'); ?></th>
                            <td>
                                <textarea name="<?php echo esc_attr($opt); ?>[persona]" rows="5" style="width:100%; max-width:640px;"><?php echo esc_textarea($s['persona']); ?></textarea>
                                <p class="description"><?php esc_html_e('Tell the bot what your site offers and what it should help with. JOVION wraps this with safety rules (no tools, no fake actions, no prompt disclosure) automatically.', 'jovion-assistant'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('Accent color', 'jovion-assistant'); ?></th>
                            <td>
                                <input type="color" name="<?php echo esc_attr($opt); ?>[color]" value="<?php echo esc_attr($s['color']); ?>" class="ja-color-reset-target" data-default="#CA8459">
                                <button type="button" class="button-link ja-color-reset" style="margin-left:8px; font-size:12px; vertical-align:middle;"><?php esc_html_e('Reset to default', 'jovion-assistant'); ?></button>
                            </td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('Theme', 'jovion-assistant'); ?></th>
                            <td>
                                <select name="<?php echo esc_attr($opt); ?>[theme]">
                                    <option value="jovion" <?php selected(($s['theme'] ?? 'jovion'), 'jovion'); ?>><?php esc_html_e('JOVION theme (copper on black)', 'jovion-assistant'); ?></option>
                                    <option value="site" <?php selected(($s['theme'] ?? 'jovion'), 'site'); ?>><?php esc_html_e('Match my site theme (inherit fonts & light palette)', 'jovion-assistant'); ?></option>
                                </select>
                                <p class="description"><?php esc_html_e('The JOVION theme uses its own copper-on-black look. "Match my site theme" makes the widget inherit your theme\'s font family and size and use a neutral light palette so it blends in. The accent color above applies to both.', 'jovion-assistant'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('Credit link', 'jovion-assistant'); ?></th>
                            <td>
                                <label style="display:inline-flex; align-items:center; gap:8px;">
                                    <input type="checkbox" name="<?php echo esc_attr($opt); ?>[branding]" value="1" <?php checked(!empty($s['branding'])); ?>>
                                    <?php esc_html_e('Show a small "Powered by JOVION" link at the bottom of the chat panel', 'jovion-assistant'); ?>
                                </label>
                                <p class="description"><?php esc_html_e('Off by default, and entirely your call. If JOVION has been useful to you, ticking this box is a real help: a small credit link is how most people find the plugin, and it costs you almost nothing. Leave it off and the chat panel shows nothing but your own branding.', 'jovion-assistant'); ?></p>
                            </td>
                        </tr>
                    </table>
                </div>

                <div class="ja-section">
                    <div class="ja-step-label"><?php esc_html_e('03 / Limits', 'jovion-assistant'); ?></div>
                    <h2 class="ja-section-title"><?php esc_html_e('Rate limits', 'jovion-assistant'); ?></h2>
                    <table class="ja-form-table">
                        <tr>
                            <th><?php esc_html_e('Per visitor', 'jovion-assistant'); ?></th>
                            <td>
                                <input type="number" name="<?php echo esc_attr($opt); ?>[rate_per_ip]" value="<?php echo esc_attr($s['rate_per_ip']); ?>" min="1" max="60" style="width:90px;">
                                <?php esc_html_e('messages every 10 minutes', 'jovion-assistant'); ?>
                            </td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('Whole site', 'jovion-assistant'); ?></th>
                            <td>
                                <input type="number" name="<?php echo esc_attr($opt); ?>[rate_daily]" value="<?php echo esc_attr($s['rate_daily']); ?>" min="10" max="5000" style="width:90px;">
                                <?php esc_html_e('messages per day, all visitors together', 'jovion-assistant'); ?>
                                <p class="description"><?php esc_html_e('Every visitor message is paid for with your AI key. These limits stop one visitor, or a bot, from running up your bill. Defaults: 10 per visitor, 200 a day.', 'jovion-assistant'); ?></p>
                            </td>
                        </tr>
                    </table>
                </div>

                <?php
                /*
                 * Add-on settings. Empty when no add-on hooks in.
                 */
                do_action('jovion_assistant_chatbot_admin_appearance');
                ?>

                <?php submit_button(__('Save chatbot settings', 'jovion-assistant')); ?>
            </form>

            <div class="ja-section">
                <div class="ja-step-label"><?php esc_html_e('04 / Traffic', 'jovion-assistant'); ?></div>
                <h2 class="ja-section-title"><?php esc_html_e('Usage', 'jovion-assistant'); ?></h2>
                <?php
                $usage = get_option(Jovion_Assistant_Chatbot::USAGE, []);
                $today = is_array($usage) && ($usage['date'] ?? '') === gmdate('Y-m-d') ? (int) $usage['count'] : 0;
                ?>
                <p><?php echo esc_html(sprintf(
                    /* translators: 1: count 2: cap */
                    __('Visitor messages today: %1$d of %2$d.', 'jovion-assistant'),
                    $today,
                    Jovion_Assistant_Chatbot::rate_limits()['daily']
                )); ?></p>
                <p class="description"><?php esc_html_e('Embed anywhere with the [JOVION_chat] shortcode.', 'jovion-assistant'); ?></p>
            </div>
            <?php
            // M6.19.1: add-ons append panels here.
            do_action('jovion_assistant_chatbot_admin_after');
            ?>
            <?php
        });
    }
}
