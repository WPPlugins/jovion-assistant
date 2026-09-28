<?php
/**
* JOVION AI Assistant Bubble Renderer.
 *
 * Injects the chat bubble HTML + assets into admin and/or frontend pages
 * when an admin is logged in and the plugin is enabled.
 *
 * UI: "Edge Rail" — vertical orange rail on the left edge with the Perfect
 * Pixels logomark, asymmetric layout, drag-to-resize from all 8 handles,
 * size persisted in localStorage.
 *
 * Drop-in replacement for the original bubble-renderer.php. All public
 * methods, hooks, REST endpoints, and message formats are unchanged.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Jovion_Assistant_Bubble_Renderer {

    /**
     * Render the chat bubble in the page footer.
     *
     * Called from both admin_footer and wp_footer hooks. Decides whether
     * to render based on user capability and plugin settings.
     */
    public static function render_bubble() {
        // Admin only.
        if (!current_user_can('manage_options')) {
            return;
        }

        $settings = get_option('jovion_assistant_settings', []);
        if (empty($settings['enabled'])) {
            return;
        }
        // M6.19.38 FIX: gate on the ACTIVE provider's key via the registry,
        // not the legacy $settings['api_key'] (Gemini-only) field. On
        // Groq/OpenAI/Anthropic the key lives under a per-provider option,
        // so the old check hid the chat bubble entirely.
        if (!Jovion_Assistant_AI_Provider_Registry::active_provider_has_key()) {
            return;
        }

        // Decide based on context.
        $is_admin_page = is_admin();
        if ($is_admin_page && empty($settings['show_in_admin'])) {
            return;
        }
        if (!$is_admin_page && empty($settings['show_on_frontend'])) {
            return;
        }

        // Don't render on Jovion's own settings pages (would be redundant).
        if ($is_admin_page) {
            $screen = function_exists('get_current_screen') ? get_current_screen() : null;
            if ($screen && strpos((string) $screen->id, 'jovion-assistant') !== false) {
                return;
            }
        }

        // Render assets + HTML.
        self::render_styles($settings);
        self::render_html($settings);
        self::render_script($settings);
    }

    private static function render_styles($settings) {
        $position = $settings['position'] ?? 'bottom-right';
        $theme    = $settings['theme'] ?? 'light';

        // Position CSS — applied to BOTH the launcher and the panel so they
        // share the same anchor point. The horizontal portion lives in a CSS
        // variable (--jv-pos-x) so it composes cleanly with hover/animation
        // transforms downstream — otherwise hovering the centered launcher
        // would lose the translateX(-50%) and snap rightward.
        if ($position === 'bottom-left') {
            $pos_css = 'left: 24px; right: auto; --jv-pos-x: 0;';
        } elseif ($position === 'bottom-center') {
            $pos_css = 'left: 50%; right: auto; --jv-pos-x: -50%; transform: translateX(var(--jv-pos-x));';
        } else {
            $pos_css = 'right: 24px; left: auto; --jv-pos-x: 0;';
        }

        // The Edge Rail design supports both light and dark via a body-level
        // attribute on the panel itself (data-theme). We just emit the chosen
        // default; both palettes are defined as CSS rules.
        $is_dark = ($theme === 'dark');
        // The bulk of this lives in assets/bubble.css. Only the handful of
        // declarations that depend on the admin's chosen position and theme
        // are emitted here, appended to that stylesheet.
        //
        // Appending is safe against the mobile rules at the foot of the file:
        // those carry !important and still win.
        wp_enqueue_style(
            'jovion-bubble',
            JOVION_ASSISTANT_URL . 'assets/bubble.css',
            [],
            JOVION_ASSISTANT_VERSION
        );

        $gradient = $is_dark
            ? 'radial-gradient(circle at 30% 30%, #1a1a1a 0%, #050505 70%)'
            : 'radial-gradient(circle at 30% 30%, #ffffff 0%, #f3f1ec 70%)';
        if ($position === 'bottom-left') {
            $origin = 'left';
        } elseif ($position === 'bottom-center') {
            $origin = 'center';
        } else {
            $origin = 'right';
        }

        wp_add_inline_style('jovion-bubble',
              '#jovion-bubble-toggle{' . $pos_css . 'background:' . $gradient . ';}'
            . '#jovion-bubble-window{' . $pos_css . 'transform-origin: bottom ' . $origin . ';}'
        );
    }

    /**
     * M6.19.18: admin-chat voice availability — used by both render_html
     * (to show the buttons) and render_script (to wire them). Controlled by
     * its own setting. Centralized so the two render
     * passes can't disagree (the cause of the M6.19.15 undefined-variable
     * warning).
     */
    private static function voice_enabled($settings): bool {
        // The voice UI is the browser's own Web Speech API; it is available
        // whenever the setting is on.
        return !empty($settings['admin_voice_enabled']);
    }

    /**
     * M6.29.22: whether the paperclip (image attachment) affordance should be
     * shown. Delegates to the chat handler so the UI and the REST endpoint can
     * never disagree about whether attaching is possible: the active provider
     * has to support images. Otherwise the paperclip and the paste/drop
     * intake are hidden.
     */
    private static function vision_enabled(): bool {
        if (!class_exists('Jovion_Assistant_Chat_Handler')
            || !method_exists('Jovion_Assistant_Chat_Handler', 'attachments_enabled')) {
            return false;
        }
        return (bool) Jovion_Assistant_Chat_Handler::attachments_enabled();
    }

    private static function render_html($settings) {
        // Brand assets:
        //   - jovion-logo.png = the title-bar mark, and the admin shell
        //                     header. M6.29.21 moved this off pp-glyph.png so
        //                     the admin chat carries the same circuit-J mark
        //                     the rest of the admin does. 256x256 with a
        //                     transparent ground, so it needs no plate behind
        //                     it in either theme.
        //   - The launcher bubble uses jovion-bubble.png (see the button
        //     below).
        $glyph_url = Jovion_Assistant_Admin::asset_url('assets/jovion-logo.png');
        $theme    = ($settings['theme'] ?? 'light') === 'dark' ? 'dark' : 'light';
        $position = $settings['position'] ?? 'bottom-right';
        $voice_enabled = self::voice_enabled($settings); // M6.19.18
        // M6.29.22: paperclip only renders when the active provider has vision.
        $vision_enabled = self::vision_enabled();
        // M6.29.22: surface the real limit in the tooltip rather than a number
        // baked into a translated string that could drift from the constant.
        $attach_max_label = size_format(Jovion_Assistant_Chat_Handler::max_attachment_bytes());

        // <img> markup for the glyph, used in the rail and the title row. The
        // PNG ships with the plugin.
        $glyph_img = '<img src="' . esc_url($glyph_url) . '" alt="" class="jv-glyph-img" />';
        // M6.29.29: live telemetry for the two side columns. Cached for five
        // minutes and flushed whenever a tool runs, so opening the panel never
        // costs more than a couple of indexed COUNT()s.
        $cc   = Jovion_Assistant_Command_Center::stats();
        $last = $cc['last_action'];
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        // M6.29.29: provider connection state — read live, never cached, since
        // it is the one thing on this panel you change FROM this panel.
        $providers = Jovion_Assistant_Command_Center::providers();
        // M6.29.29: footer links. A "Get JOVION Pro" link while Pro is not
        // installed; once it is, whatever Pro supplies (possibly nothing).
        $upgrade_links = class_exists('Jovion_Assistant_Pro_Upsell')
            ? Jovion_Assistant_Pro_Upsell::upgrade_links()
            : [];
        ?>
        <button id="jovion-bubble-toggle" type="button" class="has-launcher-img"
                aria-label="<?php esc_attr_e('Open JOVION AI Assistant', 'jovion-assistant'); ?>">
            <span class="jv-pulse"></span>
            <?php /* M6.19.21: the Jovion circuit-bubble PNG (ships with the
                     plugin) is the launcher icon. */ ?>
            <img class="jv-launcher-img"
                 src="<?php echo esc_url(Jovion_Assistant_Admin::asset_url('assets/jovion-bubble.png')); ?>"
                 alt="" />
        </button>

        <div id="jovion-bubble-window"
             role="dialog"
             aria-label="<?php esc_attr_e('JOVION Command Center', 'jovion-assistant'); ?>"
             data-theme="<?php echo esc_attr($theme); ?>"
             data-position="<?php echo esc_attr($position); ?>"
             hidden>

            <!-- Resize handles (8 directions) -->
            <div class="jv-resize jv-resize-n"  data-jv-dir="n"></div>
            <div class="jv-resize jv-resize-s"  data-jv-dir="s"></div>
            <div class="jv-resize jv-resize-w"  data-jv-dir="w"></div>
            <div class="jv-resize jv-resize-e"  data-jv-dir="e"></div>
            <div class="jv-resize jv-resize-nw" data-jv-dir="nw"></div>
            <div class="jv-resize jv-resize-ne" data-jv-dir="ne"></div>
            <div class="jv-resize jv-resize-sw" data-jv-dir="sw"></div>
            <div class="jv-resize jv-resize-se" data-jv-dir="se"></div>

            <!-- Title bar. Also the drag handle (see .jv-header in JS). -->
            <header class="jv-header">
                <div class="jv-brand">
                    <span class="jv-brand-glyph"><?php echo $glyph_img; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed <img> tag around an esc_url() value. ?></span>
                    <span class="jv-brand-name"><?php esc_html_e('JOVION COMMAND CENTER', 'jovion-assistant'); ?></span>
                </div>
                <div class="jv-drag-hint" aria-hidden="true"><?php esc_html_e('Drag to reposition', 'jovion-assistant'); echo '<br>'; esc_html_e('Double-click to re-dock', 'jovion-assistant'); ?></div>
                <?php /* M6.29.34: the site being worked on, then the session
                         controls. The status chips that used to sit here said
                         nothing the left column did not already say in full —
                         they now appear only where that column cannot, which
                         is a tablet (see the 1024px block). */ ?>
                <div class="jv-header-actions">
                    <div class="jv-meta">
                        <?php
                        printf(
                            /* translators: %s: site host */
                            esc_html__('Working on %s', 'jovion-assistant'),
                            '<span class="jv-domain">' . esc_html($host) . '</span>'
                        );
                        ?>
                    </div>
                    <div class="jv-rail-actions">
                        <?php /* Focus mode. Sits before the session controls
                                 because it changes what you are looking at,
                                 not what the conversation is. Hidden wherever
                                 the columns are already gone — see the .jv-w1
                                 rule and the touch block. */ ?>
                        <button id="jovion-bubble-cols" type="button"
                                aria-expanded="true" aria-controls="jovion-bubble-grid"
                                title="<?php esc_attr_e('Hide side columns', 'jovion-assistant'); ?>"
                                aria-label="<?php esc_attr_e('Hide side columns', 'jovion-assistant'); ?>"><svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><rect x="1.5" y="2.5" width="13" height="11" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.3"/><path d="M5.5 2.5v11M10.5 2.5v11" stroke="currentColor" stroke-width="1.3"/></svg></button>
                        <button id="jovion-bubble-reset" type="button"
                                title="<?php esc_attr_e('New chat', 'jovion-assistant'); ?>"
                                aria-label="<?php esc_attr_e('New chat', 'jovion-assistant'); ?>"><svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M11.7 4.3A5.2 5.2 0 1 1 4.3 4.3"/><path d="M11.7 1.4V4.3H8.8"/></svg></button>
                        <button id="jovion-bubble-trash" type="button"
                                title="<?php esc_attr_e('Delete conversation', 'jovion-assistant'); ?>"
                                aria-label="<?php esc_attr_e('Delete conversation', 'jovion-assistant'); ?>"><svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M2.7 4.3h10.6"/><path d="M6.3 4.3V3a1 1 0 0 1 1-1h1.4a1 1 0 0 1 1 1v1.3"/><path d="M4 4.3l.6 8.5A1.2 1.2 0 0 0 5.8 14h4.4a1.2 1.2 0 0 0 1.2-1.2l.6-8.5"/><path d="M6.5 7.4v1.7h3v1.7"/><circle class="jv-node" cx="6.5" cy="6.9" r=".75"/><circle class="jv-node" cx="9.5" cy="11.6" r=".75"/></svg></button>
                        <button id="jovion-bubble-close" class="jv-close" type="button"
                                title="<?php esc_attr_e('Close', 'jovion-assistant'); ?>"
                                aria-label="<?php esc_attr_e('Close', 'jovion-assistant'); ?>"><svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M4.2 4.2l7.6 7.6M11.8 4.2l-7.6 7.6"/></svg></button>
                    </div>
                </div>
            </header>

            <div class="jv-grid" id="jovion-bubble-grid">

                <!-- Left column: system status + task coverage -->
                <aside class="jv-col jv-col-left">
                    <p class="jv-h"><?php esc_html_e('SYSTEM STATUS', 'jovion-assistant'); ?></p>
                    <ul class="jv-stats">
                        <li><span><?php esc_html_e('STATUS', 'jovion-assistant'); ?></span><b class="ok"><?php esc_html_e('ONLINE', 'jovion-assistant'); ?></b></li>
                        <li><span><?php esc_html_e('WORDPRESS', 'jovion-assistant'); ?></span><b class="ok"><?php esc_html_e('CONNECTED', 'jovion-assistant'); ?></b></li>
                        <li><span><?php esc_html_e('ACTIVE ABILITIES', 'jovion-assistant'); ?></span><b><?php echo (int) $cc['abilities']; ?></b></li>
                        <li><span><?php esc_html_e('LAST ACTION', 'jovion-assistant'); ?></span><b title="<?php echo esc_attr($last['label']); ?>"><?php echo esc_html($last['label']); ?></b></li>
                        <li><span><?php esc_html_e('RESULT', 'jovion-assistant'); ?></span><b class="<?php echo $last['ok'] === null ? '' : ($last['ok'] ? 'ok' : 'warn'); ?>"><?php echo esc_html($last['result']); ?></b></li>
                        <?php // M6.30: LAST ACTION says what ran; this says where the rest of them are. ?>
                        <li><span><?php esc_html_e('ACTIVITY', 'jovion-assistant'); ?></span><b><a class="jv-stat-link" href="<?php echo esc_url(admin_url('admin.php?page=jovion-assistant-activity')); ?>"><?php esc_html_e('VIEW LOG', 'jovion-assistant'); ?></a></b></li>
                    </ul>

                    <p class="jv-h"><?php esc_html_e('TASKS', 'jovion-assistant'); ?></p>
                    <ul class="jv-tasks">
                        <?php foreach ($cc['tasks'] as $task): ?>
                            <?php $known = !empty($task['known']); $pct = max(0, min(100, (int) $task['pct'])); ?>
                            <li>
                                <span class="jv-task-top">
                                    <span><?php echo esc_html($task['label']); ?></span>
                                    <em><?php echo $known ? esc_html($pct . '%') : '&mdash;'; ?></em>
                                </span>
                                <i class="jv-bar"><b style="--w:<?php echo $known ? (int) $pct : 0; ?>%"></b></i>
                            </li>
                        <?php endforeach; ?>
                    </ul>

                    <?php if ($providers): ?>
                        <p class="jv-h"><?php esc_html_e('PROVIDERS', 'jovion-assistant'); ?></p>
                        <ul class="jv-providers" id="jovion-cc-providers">
                            <?php foreach ($providers as $prov): ?>
                                <li data-provider="<?php echo esc_attr($prov['id']); ?>"
                                    data-has-key="<?php echo $prov['has_key'] ? '1' : '0'; ?>"
                                    class="<?php echo $prov['connected'] ? 'is-connected' : ''; ?>">
                                    <?php /* The text needs its own box: .jv-prov-name is a
                                             flex container, and text-overflow does not apply
                                             to a flex container's anonymous text — which is
                                             what let a long name push the column sideways. */ ?>
                                    <span class="jv-prov-name" title="<?php echo esc_attr($prov['label']); ?>">
                                        <span class="jv-prov-label"><?php echo esc_html($prov['short']); ?></span>
                                        <?php if ($prov['active']): ?><i class="jv-prov-active" title="<?php esc_attr_e('Active for chat', 'jovion-assistant'); ?>"></i><?php endif; ?>
                                    </span>
                                    <button type="button" class="jv-prov-btn"
                                            data-connect="<?php esc_attr_e('Connect', 'jovion-assistant'); ?>"
                                            data-disconnect="<?php esc_attr_e('Disconnect', 'jovion-assistant'); ?>"><?php
                                        echo $prov['connected']
                                            ? esc_html__('Disconnect', 'jovion-assistant')
                                            : esc_html__('Connect', 'jovion-assistant');
                                    ?></button>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </aside>

                <!-- Centre column: the conversation, as an activity stream -->
                <section class="jv-main">
                    <div class="jv-section-label" aria-hidden="true">
                        <span><?php esc_html_e('ACTIVITY STREAM', 'jovion-assistant'); ?></span>
                        <span class="jv-live"><?php esc_html_e('LIVE', 'jovion-assistant'); ?></span>
                    </div>

                    <div id="jovion-bubble-messages" class="jv-convo" role="log" aria-live="polite"></div>

                    <?php /* M6.19.28: ephemeral, auto-dismissing voice-status toast.
                             Shown briefly for transient feedback (e.g. "voice mode
                             off — tap the mic to talk again") instead of cluttering
                             the chat log. */ ?>
                    <div id="jovion-bubble-toast" class="jv-toast" role="status" aria-live="polite" hidden></div>

                    <div class="jv-input-wrap">
                        <?php /* M6.29.22: staged screenshot thumbnails live here until sent. */ ?>
                        <div id="jovion-bubble-attachments" class="jv-attach-strip" hidden></div>
                        <div class="jv-input-row">
                            <textarea id="jovion-bubble-input"
                                      rows="1"
                                      placeholder="<?php esc_attr_e('Ask JOVION to do something…', 'jovion-assistant'); ?>"
                                      aria-label="<?php esc_attr_e('Message JOVION', 'jovion-assistant'); ?>"></textarea>
                            <?php /* M6.29.29: SEND became RUN and moved inside the
                                     prompt box, matching the command center on the
                                     site. The id is unchanged — the whole send
                                     pipeline hangs off it. */ ?>
                            <button id="jovion-bubble-send" type="button"
                                    aria-label="<?php esc_attr_e('Run', 'jovion-assistant'); ?>" disabled><?php echo esc_html_x('RUN', 'command bar button', 'jovion-assistant'); ?></button>
                        </div>
                        <div class="jv-button-row">
                            <div class="jv-hint"><?php
                                esc_html_e('↵ run · ⇧↵ new line', 'jovion-assistant');
                                if ($vision_enabled) {
                                    echo ' · ';
                                    esc_html_e('paste or drop a screenshot', 'jovion-assistant');
                                }
                            ?></div>
                            <div id="jovion-bubble-voiceviz" class="jv-voice-viz" aria-hidden="true" hidden><span></span><span></span><span></span><span></span><span></span><span></span><span></span></div>
                            <div class="jv-media-btns">
                                <?php if ($vision_enabled): ?>
                                    <input type="file" id="jovion-bubble-file"
                                           accept="image/png,image/jpeg"
                                           multiple
                                           style="display:none"
                                           aria-hidden="true" tabindex="-1">
                                    <button id="jovion-bubble-attach" type="button"
                                            aria-label="<?php esc_attr_e('Attach a screenshot (JPG or PNG)', 'jovion-assistant'); ?>"
                                            title="<?php echo esc_attr(sprintf(
                                                /* translators: %s: per-attachment size limit, e.g. "10 MB" */
                                                __('Attach a screenshot — JPG or PNG, up to %s each. You can also paste or drop one here.', 'jovion-assistant'),
                                                $attach_max_label
                                            )); ?>"><svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M11.9 7.6L7.3 12.2a2.6 2.6 0 0 1-3.7-3.7L9.2 2.9a1.8 1.8 0 0 1 2.5 2.5L6.2 11a.9.9 0 0 1-1.3-1.3l4.4-4.4"/></svg></button>
                                <?php endif; ?>
                                <?php if ($voice_enabled): ?>
                                    <button id="jovion-bubble-mic" type="button" aria-label="<?php esc_attr_e('Tap for voice mode, or press and hold to talk', 'jovion-assistant'); ?>" title="<?php esc_attr_e('Tap for voice mode, or press and hold to talk', 'jovion-assistant'); ?>"><svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M8 2.2a1.9 1.9 0 0 1 1.9 1.9v3.6a1.9 1.9 0 0 1-3.8 0V4.1A1.9 1.9 0 0 1 8 2.2z"/><path d="M4.4 7.4v.4a3.6 3.6 0 0 0 7.2 0v-.4"/><path d="M8 11.4v2.2"/><path d="M5.9 13.6h4.2"/></svg></button>
                                    <button id="jovion-bubble-speak" type="button" aria-label="<?php esc_attr_e('Read replies aloud', 'jovion-assistant'); ?>" title="<?php esc_attr_e('Read replies aloud', 'jovion-assistant'); ?>"><svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M7.4 3.6L4.6 6H2.6v4h2l2.8 2.4z"/><path d="M10.2 6.1a2.6 2.6 0 0 1 0 3.8"/><path d="M12.1 4.2a5.2 5.2 0 0 1 0 7.6"/></svg></button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- Right column: ability modules + WordPress vitals -->
                <aside class="jv-col jv-col-right">
                    <p class="jv-h"><?php esc_html_e('ABILITY MODULES', 'jovion-assistant'); ?></p>
                    <ul class="jv-mods">
                        <?php foreach ($cc['modules'] as $label => $count): ?>
                            <li><span><?php echo esc_html($label); ?></span><b><?php echo (int) $count; ?></b></li>
                        <?php endforeach; ?>
                    </ul>

                    <p class="jv-h"><?php esc_html_e('WORDPRESS', 'jovion-assistant'); ?></p>
                    <?php /* data-cc keys let the refresh below rewrite these in
                             place, so the panel updates without a reload. */ ?>
                    <ul class="jv-stats" id="jovion-cc-wp">
                        <li><span><?php esc_html_e('CORE', 'jovion-assistant'); ?></span><b data-cc="core" class="<?php echo empty($cc['updates']['core']) ? '' : 'warn'; ?>"><?php echo esc_html($cc['core']); ?></b></li>
                        <li><span><?php esc_html_e('PLUGINS', 'jovion-assistant'); ?></span><b data-cc="plugins"><?php
                            /* translators: %d: number of active plugins */
                            printf(esc_html__('%d ACTIVE', 'jovion-assistant'), (int) $cc['plugins_active']);
                        ?></b></li>
                        <li><span><?php esc_html_e('THEME', 'jovion-assistant'); ?></span><b data-cc="theme" class="<?php echo $cc['theme_ok'] ? 'ok' : 'warn'; ?>"><?php echo esc_html($cc['theme_state']); ?></b></li>
                        <li><span><?php esc_html_e('HEALTH', 'jovion-assistant'); ?></span><b data-cc="health" class="<?php echo $cc['health'] >= 80 ? 'ok' : 'warn'; ?>"><?php echo esc_html($cc['health'] . ' / 100'); ?></b></li>
                    </ul>

                    <?php /* These numbers are cached for five minutes, and
                             WordPress caches its own update checks for longer
                             still — so a theme updated from wp-admin showed
                             here as stale with no way to correct it. */ ?>
                    <p class="jv-refresh-row">
                        <button type="button" class="jv-refresh-btn" id="jovion-cc-refresh"
                                title="<?php esc_attr_e('Re-check WordPress core, plugins, theme and health', 'jovion-assistant'); ?>">
                            <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                                <path d="M21 12a9 9 0 1 1-2.64-6.36" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                                <path d="M21 3v6h-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                            <span class="jv-refresh-label"><?php esc_html_e('REFRESH', 'jovion-assistant'); ?></span>
                        </button>
                    </p>
                </aside>
            </div>

            <?php /* M6.29.29: session controls sit bottom-left, laid out
                     horizontally; the site being worked on sits opposite. */ ?>
            <?php /* With no links to show the chips are hidden on desktop,
                     which would leave an empty 46px strip below the composer.
                     It is only empty on desktop though: the chips return at
                     1024px, so the footer is hidden in CSS rather than
                     dropped from the markup. */ ?>
            <footer class="jv-footer<?php echo $upgrade_links ? '' : ' is-bare'; ?>">
                <?php /* M6.29.34: these repeat what the left column already
                         states, so they are hidden until that column is gone —
                         at 1024px and below, where they are the only place this
                         status survives. Decorative for screen readers either
                         way: the column carries the same state as real text. */ ?>
                <div class="jv-chips" aria-hidden="true">
                    <span class="jv-chip on"><?php esc_html_e('SYSTEM ONLINE', 'jovion-assistant'); ?></span>
                    <span class="jv-chip on"><?php esc_html_e('WORDPRESS CONNECTED', 'jovion-assistant'); ?></span>
                    <span class="jv-chip" data-jv-abilities><?php esc_html_e('ABILITIES', 'jovion-assistant'); ?> <span class="jv-chip-n"><?php echo (int) $cc['abilities']; ?></span></span>
                </div>

                <div class="jv-upgrade">
                    <?php foreach ($upgrade_links as $link): ?>
                        <a class="jv-upgrade-btn<?php echo $link['primary'] ? ' is-primary' : ''; ?>" href="<?php echo esc_url($link['url']); ?>"><?php echo esc_html($link['label']); ?></a>
                    <?php endforeach; ?>
                </div>
            </footer>
        </div>
        <?php
    }

    private static function render_script($settings) {
        $rest_url = esc_url_raw(rest_url('jovion-assistant/v1/chat'));
        // Sibling endpoint base for chat history persistence (M4.20).
        // We append /latest, /<id>, etc. as needed in JS.
        $chats_url = esc_url_raw(rest_url('jovion-assistant/v1/chats'));
        $nonce    = wp_create_nonce('wp_rest');
        $position = $settings['position'] ?? 'bottom-right';

        // M6.19.18: voice availability via the shared helper (was an
        // inline computation that didn't exist in render_html — the
        // cause of the undefined-variable warning).
        $voice_enabled  = self::voice_enabled($settings);
        $vision_enabled = self::vision_enabled(); // M6.29.22
        // M6.29.22: attachment limits are owned by the chat handler.
        $attach_max_bytes = (int) Jovion_Assistant_Chat_Handler::max_attachment_bytes();
        $attach_max_label = size_format($attach_max_bytes); // "10 MB", "512 KB" — never rounds up
        $attach_max_count = (int) Jovion_Assistant_Chat_Handler::MAX_IMAGES_PER_MESSAGE;

        // Personalize welcome / reset strings with the admin's friendly name
        // (M4.21). Resolved server-side so the same name is also available
        // to Gemini in the system prompt — see Persona::build_system_prompt.
        // If no name is resolvable (rare — would mean no signed-in user),
        // we fall back to the impersonal versions from M4.15.
        $admin_name = Jovion_Assistant_Persona::get_admin_friendly_name();
        if ($admin_name !== '') {
            /* translators: %s is the admin's first or display name */
            $welcome_msg = sprintf(__("Hi %s — ready to help with your site.", 'jovion-assistant'), $admin_name);
            /* translators: %s is the admin's first or display name */
            $reset_msg   = sprintf(__("Fresh start, %s — what's next?", 'jovion-assistant'), $admin_name);
        } else {
            $welcome_msg = __("Hi, I'm JOVION. Ready to help with your site.", 'jovion-assistant');
            $reset_msg   = __("Fresh start — what's next?", 'jovion-assistant');
        }
        // The script itself is assets/bubble.js. Everything it needs from PHP
        // — endpoints, a nonce, the attachment limits and 25 translated
        // strings — travels in this one object rather than being interpolated
        // into the script body, which is what let it become a static file.
        wp_enqueue_script(
            'jovion-bubble',
            JOVION_ASSISTANT_URL . 'assets/bubble.js',
            // Scripts an add-on needs loaded first (see window.jovionServerVoice in bubble.js).
            (array) apply_filters('jovion_assistant_bubble_script_deps', []),
            JOVION_ASSISTANT_VERSION,
            true
        );
        // wp_add_inline_script rather than wp_localize_script: the latter casts
        // every scalar to a string, which would turn the two attachment limits
        // into "10485760"-style strings and the booleans into "1"/"". The
        // original inline block emitted real JS literals via wp_json_encode, and
        // this preserves that exactly.
        $jv_data = [
            'urlChat'                   => $rest_url,
            'urlChatStream'             => esc_url_raw(rest_url('jovion-assistant/v1/chat-stream')),
            'urlChats'                  => $chats_url,
            'nonce'                     => $nonce,
            'urlV1Connect'              => esc_url_raw(rest_url('jovion-assistant/v1/connect')),
            'urlV1Disconnect'           => esc_url_raw(rest_url('jovion-assistant/v1/disconnect')),
            'urlCcRefresh'              => esc_url_raw(rest_url('jovion-assistant/v1/cc-refresh')),
            'urlSetup'                  => esc_url_raw(admin_url('admin.php?page=jovion-assistant')),
            'position'                  => $position,
            'voiceEnabled'              => (bool) $voice_enabled,
            'voiceName'                 => isset($settings['admin_voice_name']) ? (string) $settings['admin_voice_name'] : '',
            'visionEnabled'             => (bool) $vision_enabled,
            'attachMaxCount'            => (int) $attach_max_count,
            'attachMaxBytes'            => (int) $attach_max_bytes,
            'txtWelcome'                => $welcome_msg,
            'txtReset'                  => $reset_msg,
            'txtShowSideColumns'        => __('Show side columns', 'jovion-assistant'),
            'txtHideSideColumns'        => __('Hide side columns', 'jovion-assistant'),
            'txtScreenshotAttached'     => __('[screenshot attached]', 'jovion-assistant'),
            'txtDeleteThisConversation' => __('Delete this conversation? This cannot be undone.', 'jovion-assistant'),
            'txtAnyAttachedScreenshots' => __('Any attached screenshots are removed too.', 'jovion-assistant'),
            'txtOnlyJpgAnd'             => __('Only JPG and PNG images can be attached.', 'jovion-assistant'),
            'txtThatImageIs'            => sprintf( /* translators: %s: per-attachment size limit, e.g. "10 MB" */ __('That image is too large. Keep attachments under %s each.', 'jovion-assistant'), $attach_max_label ),
            'txtImageUnreadable'        => __("That image couldn't be read.", 'jovion-assistant'),
            'txtRemoveAttachment'       => __('Remove attachment', 'jovion-assistant'),
            'txtAttachMaxCount'         => sprintf( /* translators: %d: maximum images per message */ _n('You can attach %d image per message.', 'You can attach %d images per message.', $attach_max_count, 'jovion-assistant'), $attach_max_count ),
            'txtOnlyTheFirst'           => sprintf( /* translators: %d: maximum images per message */ __('Only the first %d images were attached.', 'jovion-assistant'), $attach_max_count ),
            'txtImageNotAttached'       => __("That image couldn't be attached.", 'jovion-assistant'),
            'txtServerUnreachable'      => __("I couldn't reach the server. Check your internet connection and try again.", 'jovion-assistant'),
            'txtSomethingWentWrong'     => __('Something went wrong.', 'jovion-assistant'),
            'txtTheConnectionDropped'   => __('The connection dropped mid-response. Please try again.', 'jovion-assistant'),
            'txtAttachedScreenshot'     => __('Attached screenshot', 'jovion-assistant'),
            'txtOpenFullSize'           => __('Open full size', 'jovion-assistant'),
            'txtNoApiKey'               => __('No API key for this provider yet — opening Setup.', 'jovion-assistant'),
            'txtWait'                   => __('Wait…', 'jovion-assistant'),
            'txtTesting'                => __('Testing…', 'jovion-assistant'),
            'txtConnected'              => __('Connected.', 'jovion-assistant'),
            'txtDisconnectedTheSaved'   => __('Disconnected. The saved key is kept.', 'jovion-assistant'),
            'txtThatDidNot'             => __('That did not work.', 'jovion-assistant'),
            'txtNetworkErrorTry'        => __('Network error — try again.', 'jovion-assistant'),
            'txtCouldNotRefresh'        => __('Could not refresh.', 'jovion-assistant'),
            'txtRefreshed'              => __('Refreshed.', 'jovion-assistant'),
            'txtMicBlocked'             => __('Microphone access is blocked for this site. To enable it: click the padlock (or tune) icon in your browser\'s address bar → Site settings → set Microphone to "Allow", then reload the page and try again.', 'jovion-assistant'),
            'txtMicFirefox'             => __('Voice input is off by default in Firefox. Open about:config, search for media.webspeech.recognition.enable and media.webspeech.recognition.force_enable, set both to true, then reload. Or use Chrome, Edge, or Safari, where it works out of the box.', 'jovion-assistant'),
            'txtMicUnsupported'         => __('Voice input is not supported in this browser. Try Chrome, Edge, or Safari.', 'jovion-assistant'),
            /* translators: %s: the browser's speech error code */
            'txtSpeechNetwork'          => __('Voice input couldn\'t reach the browser\'s speech service (%s). This engine transcribes online — check your connection and try again.', 'jovion-assistant'),
            'txtMicNotFound'            => __('No microphone found, or it\'s in use by another tab or app. Close anything else using the mic and try again.', 'jovion-assistant'),
            /* translators: %s: the browser's speech error code */
            'txtMicUnavailableCode'     => __('Microphone unavailable (%s). Check your browser settings.', 'jovion-assistant'),
            'txtNeedsHttps'             => __('Voice input needs a secure (HTTPS) connection. This page must be served over https:// for the microphone to work.', 'jovion-assistant'),
            'txtMicUnavailable'         => __('Microphone unavailable. Check that a microphone is connected and not in use by another app.', 'jovion-assistant'),
            'txtVoiceOff'               => __('Voice mode off — tap the mic to talk again.', 'jovion-assistant'),
            /* translators: %s: HTTP status code */
            'txtRequestFailed'          => __('Request failed (HTTP %s)', 'jovion-assistant'),
            /* translators: %s: tool name */
            'txtRunningTool'            => __('running %s…', 'jovion-assistant'),
            'txtTool'                   => __('tool', 'jovion-assistant'),
            'txtYou'                    => _x('YOU', 'chat message label', 'jovion-assistant'),
            'txtNow'                    => _x('NOW', 'chat message time', 'jovion-assistant'),
            'txtError'                  => _x('ERROR', 'chat message label', 'jovion-assistant'),
            'txtUsed'                   => __('Used:', 'jovion-assistant'),
            'txtToolNoError'            => __('Tool returned no error message.', 'jovion-assistant'),
        ];
        wp_add_inline_script(
            'jovion-bubble',
            'window.jovionBubble = ' . wp_json_encode($jv_data) . ';',
            'before'
        );
    }
}
