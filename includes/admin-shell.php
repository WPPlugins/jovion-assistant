<?php
/**
* JOVION AI Assistant — Admin UI Shell
 *
 * Renders the shared header, tab nav, and right sidebar that wraps every admin
 * page. Page-specific content is supplied via callback. This is what gives
 * every page the consistent Edge Rail / Perfect Pixels look.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Jovion_Assistant_Admin_Shell {

    /**
     * Render the full admin page chrome + body.
     *
     * @param string   $active_tab     Horizontal tab slug currently active (Free pages).
     * @param callable $body_callback  Function that echoes the page body content.
     * @param string   $active_rail    Vertical rail slug currently active (Pro pages).
     *                                 Empty when on a Free page (no rail item highlighted).
     */
    public static function render($active_tab, callable $body_callback, $active_rail = '') {
        if (!current_user_can('manage_options')) {
            return;
        }
        self::open($active_tab, $active_rail);
        call_user_func($body_callback);
        self::close();
    }

    /**
     * Open the shell: styles, header, tab nav, and the body/main containers.
     * Pair with close(). Lets add-on pages (Pro) bracket their existing markup
     * to gain the shared header + tab bar without restructuring into a closure.
     * Callers must have already confirmed the manage_options capability.
     *
     * @param string $active_tab  Active horizontal tab (Free page slug).
     * @param string $active_rail Active vertical rail item (Pro page slug), or ''.
     */
    public static function open($active_tab, $active_rail = '') {
        $rail       = self::rail_items();
        $has_rail   = !empty($rail);
        $body_class = 'ja-body' . ($has_rail ? ' has-rail' : '');
        ?>
        <div class="ja-wrap">
            <?php self::print_header(); ?>
            <?php self::print_tabs($active_tab); ?>

            <div class="<?php echo esc_attr($body_class); ?>">
                <?php if ($has_rail) self::print_rail($rail, $active_rail); ?>
                <div class="ja-main">
                    <?php self::print_save_banner(); ?>
        <?php
    }

    /** Close the shell opened by open(): sidebar, container close, unsaved-changes guard. */
    public static function close() {
        ?>
                </div>
                <aside class="ja-sidebar">
                    <?php self::print_sidebar(); ?>
                </aside>
            </div>
        </div>
        <?php
    }

    /**
     * Inline "saved" confirmation banner. Renders a small green strip at the
     * top of the page body if a save just happened. Replaces the floating
     * toast — clients read it more reliably and it doesn't disappear before
     * being noticed.
     *
     * Trigger sources:
     *   - the jovion_assistant_save_banner filter — an add-on's own save
     *     handlers report their message here
     *   - jovion_settings_toast — one-shot transient from options.php saves
     *     (Setup / Persona / Display); reading it deletes it
     *   - WP's own ?settings-updated=true  — fallback for vanilla options.php
     *     when the transient wasn't set (e.g. older save handlers)
     */
    private static function print_save_banner() {
        $msg = (string) apply_filters('jovion_assistant_save_banner', '');

        if ($msg === '') {
            $settings_msg = get_transient('jovion_settings_toast');
            if ($settings_msg) {
                delete_transient('jovion_settings_toast');
                $msg = (string) $settings_msg;
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only banner flag written by options.php; nothing is changed by reading it.
            } elseif (isset($_GET['settings-updated']) && sanitize_key(wp_unslash($_GET['settings-updated'])) === 'true') {
                $msg = __('Settings saved.', 'jovion-assistant');
            }
        }

        if ($msg === '') return;
        ?>
        <div class="ja-saved-banner" role="status" aria-live="polite">
            <span class="ja-saved-banner__check" aria-hidden="true">✓</span>
            <span class="ja-saved-banner__msg"><?php echo esc_html($msg); ?></span>
        </div>
        <?php
    }

    /**
     * Inline styles. Inline keeps the design self-contained; behavior lives in
     * admin.js and the brand webfonts are enqueued from the plugin's own
     * assets/ by Jovion_Assistant_Admin::enqueue_admin_assets() — never from
     * a third-party CDN.
     */

    private static function print_header() {
        $settings = get_option('jovion_assistant_settings', []);
        // M6.19.38 FIX: "configured" must check the ACTIVE provider's key
        // via the registry, not the legacy $settings['api_key'] field
        // (which only ever held Gemini's key in the pre-multi-provider
        // era). On Groq/OpenAI/Anthropic the key lives under the
        // per-provider option, so the old check wrongly read "Not
        // configured" — and the same flawed signal hid the chat bubble.
        $is_enabled = !empty($settings['enabled'])
            && Jovion_Assistant_AI_Provider_Registry::active_provider_has_key();
        $status_label = $is_enabled
            ? __('Connected', 'jovion-assistant')
            : __('Not configured', 'jovion-assistant');
        $dot_class = $is_enabled ? 'ja-status-dot--on' : 'ja-status-dot--off';
        ?>
        <div class="ja-header">
            <?php self::print_header_circuit(); ?>
            <div class="ja-header__logo" aria-hidden="true">
                <?php /* M6.29.15: admin header now carries the JOVION circuit-J
                         brand mark (assets/jovion-logo.png, 256x256 transparent
                         PNG). M6.29.21 moved the admin chat's rail glyph onto
                         the same file, so pp-glyph.png is no longer referenced
                         anywhere — it still ships, but only as a legacy asset. */ ?>
                <img src="<?php echo esc_url(Jovion_Assistant_Admin::asset_url('assets/jovion-logo.png')); ?>" alt="" />
            </div>
            <div>
                <div class="ja-header__title">JOVION AI Assistant</div>
                <div class="ja-header__sub"><?php echo esc_html(JOVION_ASSISTANT_VERSION); ?> · <?php esc_html_e('ai site manager', 'jovion-assistant'); ?></div>
            </div>
            <div class="ja-header__status">
                <span class="ja-status-dot <?php echo esc_attr($dot_class); ?>"></span>
                <span><?php echo esc_html($status_label); ?></span>
            </div>
        </div>
        <?php
    }

    /**
     * The animated circuit field that sits behind the header content.
     *
     * This is the horizontal counterpart of the JOVION page background:
     * the same copper trace / travelling-pulse language, rotated so the
     * runs read left to right across the header strip instead of top to
     * bottom down a page.
     *
     * Geometry notes:
     *   - The tile is 1200 wide x 120 tall. 120 is the header's natural
     *     height (22px padding x2 + the 76px logo), so the traces fill it
     *     edge to edge without any scaling.
     *   - Every trace both starts and ends at the same y. That is what
     *     makes the tile repeat seamlessly - trace 3 of tile N lines up
     *     exactly with trace 3 of tile N+1, so there is no visible seam
     *     every 1200px.
     *   - Diagonal jogs are all 40x40, i.e. true 45 degrees, matching the
     *     page background's chamfer angle.
     *   - Six tiles = 7200px of coverage, wider than any realistic admin
     *     viewport. The SVG carries no viewBox, so one user unit is one
     *     CSS pixel and the tiles never stretch: a wide screen simply
     *     shows more of the field at the same density.
     *
     * The flow paths are drawn from the same `d` strings as the static
     * traces (by index) so a pulse always rides exactly on top of a wire.
     *
     * @since 1.0.0
     */
    private static function print_header_circuit() {
        // Static copper traces. Index order matters: $flows references it.
        // M6.29.18: thinned from 14 runs to 10 (~70%) and re-spaced on an
        // even ~12px ladder from y=4 to y=114, rather than just deleting
        // four of the old runs — dropping them left 20px+ dead bands in
        // the middle while the edges stayed as busy as before.
        $traces = [
            'M0 4 H260 L300 44 H700 L740 4 H1200',
            'M0 16 H620 L660 56 H1020 L1060 16 H1200',
            'M0 28 H120 L160 68 H420 L460 28 H1200',
            'M0 40 H840 L880 80 H1080 L1120 40 H1200',
            'M0 52 H380 L420 12 H760 L800 52 H1200',
            'M0 64 H1200',
            'M0 76 H200 L240 36 H540 L580 76 H1200',
            'M0 88 H700 L740 48 H960 L1000 88 H1200',
            'M0 100 H460 L500 60 H820 L860 100 H1200',
            'M0 114 H300 L340 74 H640 L680 114 H1200',
        ];

        // trace index => animation-delay. Four lit wires now (was six),
        // spread top to bottom and evenly phased across the 9s cycle so
        // the header never has all its pulses bunched at the same x.
        $flows = [
            1 => '0s',
            3 => '-2.25s',
            6 => '-4.5s',
            9 => '-6.75s',
        ];

        // [cx, cy, r, lit] - junction pads, all sitting on a trace corner.
        $dots = [
            [300, 44, 2, true],
            [740, 4, 1.6, false],
            [660, 56, 2, true],
            [160, 68, 1.6, false],
            [880, 80, 2, true],
            [420, 12, 1.6, false],
            [240, 36, 1.6, false],
            [1000, 88, 1.6, false],
            [500, 60, 1.6, false],
            [340, 74, 2, true],
        ];

        $tile_width = 1200;
        $tile_count = 6;
        ?>
        <div class="ja-header__circuit" aria-hidden="true">
            <svg xmlns="http://www.w3.org/2000/svg" focusable="false" role="presentation">
                <defs>
                    <filter id="ja-hdr-glow" x="-60%" y="-60%" width="220%" height="220%" color-interpolation-filters="sRGB">
                        <feGaussianBlur stdDeviation="1.4" result="jahb" />
                        <feMerge>
                            <feMergeNode in="jahb" />
                            <feMergeNode in="SourceGraphic" />
                        </feMerge>
                    </filter>
                    <g id="ja-hdr-tile">
                        <?php foreach ($traces as $d) : ?>
                            <path class="jah-tr" d="<?php echo esc_attr($d); ?>" />
                        <?php endforeach; ?>
                        <?php foreach ($flows as $idx => $delay) : ?>
                            <path class="jah-flow"
                                  pathLength="100"
                                  style="animation-delay:<?php echo esc_attr($delay); ?>"
                                  d="<?php echo esc_attr($traces[$idx]); ?>" />
                        <?php endforeach; ?>
                        <?php foreach ($dots as $dot) : ?>
                            <circle class="jah-dot<?php echo $dot[3] ? ' lit' : ''; ?>"
                                    cx="<?php echo esc_attr($dot[0]); ?>"
                                    cy="<?php echo esc_attr($dot[1]); ?>"
                                    r="<?php echo esc_attr($dot[2]); ?>" />
                        <?php endforeach; ?>
                    </g>
                </defs>
                <?php for ($i = 0; $i < $tile_count; $i++) : ?>
                    <use href="#ja-hdr-tile" x="<?php echo esc_attr($i * $tile_width); ?>" />
                <?php endfor; ?>
            </svg>
        </div>
        <?php
    }

    /**
     * The admin tab strip as slug => label. Filterable so add-ons (e.g. the Pro
     * plugin) can register their own pages as tabs instead of separate WP
     * submenu items, keeping the menu to a single entry (Elementor-style).
     *
     * @return array<string,string>
     */
    public static function tabs() {
        $tabs = [
            'jovion-assistant'          => __('Setup', 'jovion-assistant'),
            'jovion-assistant-persona'  => __('Persona', 'jovion-assistant'),
            'jovion-assistant-activity' => __('Activity', 'jovion-assistant'),
            'jovion-assistant-backups'  => __('Backups', 'jovion-assistant'),
            'jovion-assistant-display'  => __('Display', 'jovion-assistant'),
            'jovion-assistant-chatbot'  => __('Chatbot', 'jovion-assistant'),
            'jovion-assistant-playground' => __('Playground', 'jovion-assistant'),
            'jovion-assistant-tools'    => __('Tools', 'jovion-assistant'),
        ];

        // Connections (hub-connect) is a page of this plugin: it lets a
        // dashboard that manages several sites read this site's status.
        //
        // Registered here AND, independently, via the jovion_assistant_admin_tabs
        // filter in includes/hub-connect/hub-connect.php. Either registration
        // alone is sufficient (the entry is keyed by slug, so the two can't
        // duplicate). The redundancy is deliberate: this belongs in tabs()
        // conceptually, while the filter keeps hub-connect self-contained
        // enough to lift into a companion plugin — and it means losing one file
        // can't silently hand the page to the add-on rail.
        if (class_exists('Jovion_Assistant_Hub_Connect_Admin')) {
            $tabs['jovion-assistant-connections'] = __('Connections', 'jovion-assistant');
        }

        $filtered = apply_filters('jovion_assistant_admin_tabs', $tabs);
        $tabs = is_array($filtered) ? $filtered : $tabs;

        // The upgrade tab is always LAST, appended after the filter so an
        // add-on cannot land beside or behind it, and re-appended rather than
        // sorted so its position does not depend on PHP array ordering.
        unset($tabs[self::UPGRADE_SLUG]);
        $tabs[self::UPGRADE_SLUG] = self::upgrade_label();

        return $tabs;
    }

    /**
     * Label for the plans page's menu entry and tab. An add-on that puts its
     * own section on that page may rename it through the filter.
     */
    public static function upgrade_label(): string {
        $label = (string) apply_filters('jovion_assistant_upgrade_tab_label', __('Upgrade', 'jovion-assistant'));
        return $label !== '' ? $label : __('Upgrade', 'jovion-assistant');
    }

    /** Slug of the plans page. Unchanged since add-ons link to it. */
    const UPGRADE_SLUG = 'jovion-assistant-license';

    /** True when the Pro plugin is loaded. */
    private static function pro_installed(): bool {
        return class_exists('Jovion_Assistant_Pro_Bridge')
            && Jovion_Assistant_Pro_Bridge::is_pro_plugin_loaded();
    }

    private static function print_tabs($active_tab) {
        $tabs = self::tabs();
        ?>
        <nav class="ja-tabs">
            <?php foreach ($tabs as $slug => $label): ?>
                <?php
                $classes = [];
                if ($active_tab === $slug) { $classes[] = 'is-active'; }
                // Highlighted only while no add-on is installed.
                if ($slug === self::UPGRADE_SLUG && !self::pro_installed()) { $classes[] = 'is-upgrade'; }
                ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=' . $slug)); ?>"
                   class="<?php echo esc_attr(implode(' ', $classes)); ?>">
                    <?php echo esc_html($label); ?>
                </a>
            <?php endforeach; ?>
        </nav>
        <?php
    }

    /**
     * The vertical in-page rail as slug => label. This is where add-on pages
     * live — analogous to Elementor's left section rail (Quick Start /
     * Settings / Tools / ...), while the horizontal tabs above hold this
     * plugin's own pages. Empty by default; add-ons populate it via the
     * `jovion_assistant_admin_rail_items` filter. When empty the shell renders
     * with no rail column.
     *
     * @return array<string,string>
     */
    public static function rail_items() {
        $items = apply_filters('jovion_assistant_admin_rail_items', array());
        return is_array($items) ? $items : array();
    }

    /**
     * Render the vertical rail (add-on pages). Mirrors print_tabs() but laid out
     * as a left column. The active item is highlighted with the copper marker.
     *
     * @param array<string,string> $rail        slug => label
     * @param string               $active_rail currently active add-on slug
     */
    private static function print_rail($rail, $active_rail) {
        ?>
        <?php
        // Heading over the add-on pages; the add-on that fills the rail may
        // name it.
        $rail_label = (string) apply_filters('jovion_assistant_admin_rail_label', __('Add-ons', 'jovion-assistant'));
        ?>
        <nav class="ja-rail" aria-label="<?php echo esc_attr($rail_label); ?>">
            <div class="ja-rail__label"><?php echo esc_html($rail_label); ?></div>
            <?php foreach ($rail as $slug => $label): ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=' . $slug)); ?>"
                   class="ja-rail__item <?php echo $active_rail === $slug ? 'is-active' : ''; ?>">
                    <?php echo esc_html($label); ?>
                </a>
            <?php endforeach; ?>
        </nav>
        <?php
    }

    private static function print_sidebar() {
        $settings = get_option('jovion_assistant_settings', []);
        $plan_label = Jovion_Assistant_Pro_Upsell::plan_label();
        $show_get   = !Jovion_Assistant_Pro_Upsell::pro_installed();

        $usage = Jovion_Assistant_Usage::get_today();

        // M4.52a: the MODEL badge reflects what's actually going to
        // answer the next message — provider's effective model when a
        // key is configured, "Not configured" when there's no key. This
        // is honest UX: pre-M4.52 we hard-coded "gemini-2.5-flash" even
        // for fresh installs that had no key. The active_model logic is
        // M4.53-ready too: when the model picker ships, it stores under
        // model_option_for() and get_active_model() returns the
        // admin's choice automatically.
        $provider     = Jovion_Assistant_AI_Provider_Registry::get_active();
        $has_key      = Jovion_Assistant_AI_Provider_Registry::active_provider_has_key();
        $model        = $has_key
            ? Jovion_Assistant_AI_Provider_Registry::get_active_model()
            : '';
        // M6.19.13: console / API-key deep links for every hosted provider,
        // so the sidebar lets you jump to whichever provider's dashboard you
        // need — not just the active one. The active provider's link is
        // marked so it reads naturally. M6.19.49: Local is intentionally
        // omitted — it has no hosted console, and its setup instructions live
        // in the collapsible panel on the Setup tab instead.
        $active_id     = $provider->id();
        $provider_consoles = [
            'gemini'    => ['label' => __('Gemini console', 'jovion-assistant'),    'url' => 'https://aistudio.google.com/'],
            'openai'    => ['label' => __('OpenAI console', 'jovion-assistant'),    'url' => 'https://platform.openai.com/api-keys'],
            'anthropic' => ['label' => __('Anthropic console', 'jovion-assistant'), 'url' => 'https://console.anthropic.com/settings/keys'],
            'groq'      => ['label' => __('Groq console', 'jovion-assistant'),      'url' => 'https://console.groq.com/keys'],
        ];
        ?>
        <?php
        /*
         * "Status" was a bare section heading — a label with nothing under it.
         * It now reports the one thing that decides whether JOVION can answer
         * anything at all, using the same two conditions the first-run notice
         * checks, so the two can never disagree: a provider with a key AND AI
         * switched on. Either missing and the plugin is inert, which is worth
         * saying plainly rather than leaving the admin to infer it from the
         * MODEL row.
         */
        $ja_connected = class_exists('Jovion_Assistant_Setup_Notice')
            ? (Jovion_Assistant_Setup_Notice::provider_connected() && Jovion_Assistant_Setup_Notice::ai_enabled())
            : $has_key;
        ?>
        <div class="ja-sidebar__label"><?php esc_html_e('Status', 'jovion-assistant'); ?></div>

        <div class="ja-sidebar__item">
            <div class="ja-sidebar__item-value ja-conn <?php echo $ja_connected ? 'is-on' : 'is-off'; ?>">
                <span class="ja-conn__dot" aria-hidden="true"></span>
                <?php
                echo $ja_connected
                    ? esc_html__('Connected', 'jovion-assistant')
                    : esc_html__('Disconnected', 'jovion-assistant');
                ?>
            </div>
        </div>

        <div class="ja-sidebar__item">
            <div class="ja-sidebar__item-label"><?php esc_html_e('Plan', 'jovion-assistant'); ?></div>
            <div class="ja-sidebar__item-value"><?php echo esc_html($plan_label); ?></div>
            <?php if ($show_get): ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=jovion-assistant-license')); ?>"><?php esc_html_e('About JOVION Pro →', 'jovion-assistant'); ?></a>
            <?php endif; ?>
        </div>

        <div class="ja-sidebar__item">
            <div class="ja-sidebar__item-label"><?php esc_html_e('Today', 'jovion-assistant'); ?></div>
            <?php /* The limit is the provider's; show the real count only. */ ?>
                <div class="ja-sidebar__item-value">
                    <?php
                    printf(
                        /* translators: %s: number of requests made today */
                        esc_html(_n('%s request', '%s requests', $usage, 'jovion-assistant')),
                        esc_html(number_format_i18n($usage))
                    );
                    ?>
                </div>
                <div class="ja-sidebar__item-hint" style="font-size:11px; color:#888; margin-top:3px;">
                    <?php esc_html_e('Limits depend on your provider plan', 'jovion-assistant'); ?>
                </div>
        </div>

        <div class="ja-sidebar__item">
            <div class="ja-sidebar__item-label"><?php esc_html_e('Model', 'jovion-assistant'); ?></div>
            <?php if ($has_key): ?>
                <div class="ja-sidebar__item-mono"><?php echo esc_html($model); ?></div>
            <?php else: ?>
                <div class="ja-sidebar__item-value" style="color:var(--ja-muted, #888); font-style:italic;">
                    <?php esc_html_e('Not configured', 'jovion-assistant'); ?>
                </div>
                <?php // The Setup screen's slug is plain 'jovion-assistant' (the main
                      // menu page); 'jovion-assistant-setup' was never registered, so
                      // this link greeted exactly the users it exists for — fresh
                      // installs with no key — with "Sorry, you are not allowed to
                      // access this page." Deep-linked to the Connect section. ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=jovion-assistant#ja-step-connect')); ?>" style="font-size:11px;">
                    <?php esc_html_e('Add API key →', 'jovion-assistant'); ?>
                </a>
            <?php endif; ?>
        </div>

        <div class="ja-sidebar__divider"></div>

        <div class="ja-sidebar__label"><?php esc_html_e('Quick actions', 'jovion-assistant'); ?></div>
        <div style="display:flex; flex-direction:column; gap:6px;">
            <a href="<?php echo esc_url(admin_url('admin.php?page=jovion-assistant-tools')); ?>" style="font-size:13px; color:var(--ja-fg); padding:6px 0; border-bottom:1px dotted #ddd;"><?php esc_html_e('View tools', 'jovion-assistant'); ?></a>
            <a href="<?php echo esc_url(admin_url('admin.php?page=jovion-assistant-persona')); ?>" style="font-size:13px; color:var(--ja-fg); padding:6px 0; border-bottom:1px dotted #ddd;"><?php esc_html_e('Edit persona', 'jovion-assistant'); ?></a>
        </div>

        <div class="ja-sidebar__label" style="margin-top:14px;"><?php esc_html_e('Provider consoles', 'jovion-assistant'); ?></div>
        <div style="display:flex; flex-direction:column; gap:6px;">
            <?php
            // Active provider first (marked), then the others.
            $ordered_ids = array_merge(
                isset($provider_consoles[$active_id]) ? [$active_id] : [],
                array_diff(array_keys($provider_consoles), [$active_id])
            );
            $last_index = count($ordered_ids) - 1;
            foreach ($ordered_ids as $i => $pid):
                $console     = $provider_consoles[$pid];
                $is_internal = !empty($console['internal']);
                $is_active   = ($pid === $active_id);
                $border      = $i < $last_index ? 'border-bottom:1px dotted #ddd;' : '';
                $arrow       = $is_internal ? ' →' : ' ↗';
            ?>
                <a href="<?php echo esc_url($console['url']); ?>"
                   <?php if (!$is_internal): ?>target="_blank" rel="noopener"<?php endif; ?>
                   style="font-size:13px; color:var(--ja-fg); padding:6px 0; <?php echo esc_attr($border); ?> <?php echo $is_active ? 'font-weight:600;' : ''; ?>">
                    <?php echo esc_html($console['label'] . $arrow); ?>
                    <?php if ($is_active): ?><span style="color:var(--pp-orange); font-weight:400; font-size:11px;"> &middot; <?php esc_html_e('active', 'jovion-assistant'); ?></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
        </div>
        <?php
    }
}
