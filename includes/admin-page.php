<?php
/**
 * JOVION AI Assistant — Admin Pages.
 *
 * All admin pages render through Jovion_Assistant_Admin_Shell::render() to
 * preserve the consistent design.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Jovion_Assistant_Admin {

    /**
     * Build a plugin asset URL with a cache-busting query string.
     *
     * WordPress versions enqueued scripts/CSS automatically, but bare <img>
     * tags and add_menu_page() icon URLs don't get that treatment. Browsers
     * happily cache the old PNG even after the file on disk changes, leaving
     * users staring at a stale logo. Appending the file's mtime to the URL
     * forces a re-fetch the moment the PNG is re-saved.
     *
     * Falls back to the plugin version constant if filemtime() fails (e.g.
     * the file is missing — admin will see a broken image, but URL is sane).
     *
     * @param string $relative Path under the plugin folder, e.g. 'assets/pp-glyph.png'.
     */
    public static function asset_url(string $relative): string {
        $abs_path = JOVION_ASSISTANT_DIR . ltrim($relative, '/');
        $mtime    = @filemtime($abs_path);
        $version  = $mtime !== false ? (string) $mtime : JOVION_ASSISTANT_VERSION;
        return JOVION_ASSISTANT_URL . ltrim($relative, '/') . '?v=' . rawurlencode($version);
    }

    /**
     * Register the admin menu and submenus.
     */
    public static function register_menu() {
        // M5.07: sidebar icon is now an inline SVG data URI so WordPress
        // can automatically recolor it per admin color scheme. When you
        // pass `data:image/svg+xml;base64,...` to add_menu_page(), WP
        // adds the `.svg` class to `.wp-menu-image` and its color-scheme
        // CSS recolors the icon via mask-image. fill="currentColor" in
        // the SVG itself is the magic that ties it to the menu item's
        // text color, so the icon dims with idle state and brightens
        // on hover/active without us needing any custom CSS.
        $icon = self::menu_icon_data_uri();
        // M6.30: actions parked for approval are the one thing in JOVION that
        // needs the admin rather than merely informing them. The submenu
        // flyout is suppressed (see print_submenu_css), so a badge on the
        // Activity item would never be seen — it rides on the top-level entry
        // instead, the way WordPress badges pending comments and updates.

        // Position 58 sits below the whole core content block — Posts (5),
        // Media (10), Pages (20), Comments (25) — and just above the separator
        // before Appearance (60). It was 3, which put JOVION above Posts and
        // effectively at the top of the admin; the wordpress.org review called
        // that out, and fairly: a plugin should join the established hierarchy
        // rather than compete with core for the first slot.
        add_menu_page('JOVION AI Assistant', self::menu_title_with_badge(), 'manage_options', 'jovion-assistant',         [__CLASS__, 'render_setup'],   $icon, 58);
        add_submenu_page('jovion-assistant', __('Setup', 'jovion-assistant'), __('Setup', 'jovion-assistant'), 'manage_options', 'jovion-assistant',          [__CLASS__, 'render_setup']);
        add_submenu_page('jovion-assistant', __('Persona', 'jovion-assistant'), __('Persona', 'jovion-assistant'), 'manage_options', 'jovion-assistant-persona',  [__CLASS__, 'render_persona']);
        add_submenu_page('jovion-assistant', __('Activity', 'jovion-assistant'), __('Activity', 'jovion-assistant'), 'manage_options', 'jovion-assistant-activity', [__CLASS__, 'render_activity']);
        add_submenu_page('jovion-assistant', __('Backups', 'jovion-assistant'), __('Backups', 'jovion-assistant'), 'manage_options', 'jovion-assistant-backups',  [__CLASS__, 'render_backups']);
        add_submenu_page('jovion-assistant', __('Display', 'jovion-assistant'), __('Display', 'jovion-assistant'), 'manage_options', 'jovion-assistant-display',  [__CLASS__, 'render_display']);
        add_submenu_page('jovion-assistant', __('Tools', 'jovion-assistant'), __('Tools', 'jovion-assistant'), 'manage_options', 'jovion-assistant-tools',    [__CLASS__, 'render_tools']);
        // Upgrade sits LAST in the menu. An add-on that adds its own section
        // to this page may rename it (Jovion_Assistant_Admin_Shell::upgrade_label()).
        $upgrade_label = Jovion_Assistant_Admin_Shell::upgrade_label();
        add_submenu_page('jovion-assistant', $upgrade_label, $upgrade_label, 'manage_options', 'jovion-assistant-license',  [__CLASS__, 'render_plans']);
    }

    /**
     * The menu title, carrying a count of actions waiting for approval.
     *
     * Uses WordPress's own `awaiting-mod` bubble so it matches Comments and
     * Updates exactly — an admin already knows what an orange number in the
     * menu means, and inventing a different one would only make it easier to
     * ignore. Nothing renders when nothing is waiting.
     *
     * @since 1.0.0
     */
    private static function menu_title_with_badge(): string {
        $base = 'JOVION AI Assistant';

        // Add-ons report anything waiting on the admin (e.g. actions parked
        // for approval); nothing renders when the count is zero.
        $n = (int) apply_filters('jovion_assistant_menu_badge_count', 0);
        if ($n < 1) return $base;

        return $base . ' <span class="awaiting-mod"><span class="pending-count">'
            . (int) $n . '</span></span>';
    }

    /**
     * Visually collapse the left submenu, Elementor-style, WITHOUT removing any
     * page. Removing a submenu page via remove_submenu_page() also breaks
     * get_admin_page_parent() for that page, which makes WordPress deny access to
     * it ("Sorry, you are not allowed to access this page") — so the tab links
     * would 403. Instead we keep every page registered and accessible, and hide
     * the tabbed pages' menu links with scoped CSS. Non-tab pages stay visible in
     * the flyout until they're migrated to tabs. The top-level link still resolves
     * to Setup (the first submenu item) and opens the tabbed shell.
     */
    public static function print_submenu_css() {
        if (!class_exists('Jovion_Assistant_Admin_Shell')) {
            return;
        }
        // M6.28.10: hide BOTH the Free tab slugs (now horizontal tabs) AND the
        // Pro page slugs (now the in-page vertical rail) from the WP submenu
        // flyout, so the left admin menu collapses to a single "JOVION AI
        // Assistant" entry — Elementor-style. Every page stays registered and
        // accessible (we only hide the links, never remove_submenu_page), so
        // get_admin_page_parent() still resolves and no tab/rail link 403s.
        $slugs = array_merge(
            array_keys(Jovion_Assistant_Admin_Shell::tabs()),
            array_keys(Jovion_Assistant_Admin_Shell::rail_items())
        );
        $slugs = array_values(array_unique($slugs));
        if (empty($slugs)) {
            return;
        }
        $selectors = array();
        foreach ($slugs as $slug) {
            $slug = preg_replace('/[^a-z0-9_-]/i', '', (string) $slug);
            if ($slug === '') {
                continue;
            }
            // Hide the link itself (works everywhere) and, where :has() is
            // supported, the whole <li>. Ends-with match avoids the
            // "jovion-assistant" vs "jovion-assistant-license" substring clash.
            $selectors[] = '#toplevel_page_jovion-assistant .wp-submenu li > a[href$="page=' . $slug . '"]';
            $selectors[] = '#toplevel_page_jovion-assistant .wp-submenu li:has(> a[href$="page=' . $slug . '"])';
        }
        if (empty($selectors)) {
            return;
        }
        // M6.28.11: the per-slug rules above hide every LINK in the flyout, but
        // WordPress still renders the (now-empty) .wp-submenu container — on
        // hover, and in collapsed/folded mode, that shows as an empty dark
        // popup. Since every page now lives in the in-app shell (horizontal
        // tabs + vertical Pro rail), the flyout has nothing to show, so we
        // suppress the whole container too. The top-level entry still clicks
        // through to Setup, and its current/active highlight is unaffected
        // (that lives on the top-level <a>, not the submenu).
        $css = implode(',', $selectors) . '{display:none!important;}'
             . '#toplevel_page_jovion-assistant .wp-submenu{display:none!important;}';

        // Attached to core's `common` stylesheet rather than printed as a
        // <style> tag. The .org review asked for styles to go through the
        // enqueue API, and this rule has to apply on EVERY admin screen — the
        // flyout opens from the menu wherever you are — so it cannot ride on
        // this plugin's own stylesheet, which loads on JOVION pages only.
        // `common` is enqueued by core on every admin page.
        wp_add_inline_style('common', $css);
    }

    /**
     * Build the inline SVG data URI for the sidebar menu icon.
     *
     * Path data traced from the prior pp-glyph-menu.png raster (M5.04
     * design) via marching-squares contour extraction + Ramer-Douglas-
     * Peucker simplification — three subpaths: the chamfered top
     * serif, the main J stem with hook, and the disconnected lower-
     * left serif stub.
     *
     * fill="currentColor" is what makes WP's color-scheme recoloring
     * work — WP adds `.svg` class to `.wp-menu-image` when the icon URL
     * is a data URI, then its CSS sets the right color per scheme.
     *
     * @since 1.0.0
     */
    private static function menu_icon_data_uri(): string {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><path d="M45 13.5L34 13.5L30.5 9L27.5 3L55 2.5L55.5 3L45 13.5Z M47 60.5L22 60.5L21.5 49L25 48.5L26 49.5L39 49.5L40 48.5L44 47.5L47.5 44L47.5 20L60 6.5L60.5 47L57.5 53L53 57.5L47 60.5Z M15 60.5L7 56.5L4.5 53L2.5 49L2.5 44L1.5 43L3 41.5L6 41.5L7 40.5L10 40.5L11 39.5L14 39.5L15 38.5L16.5 39L16.5 51L15.5 52L15 60.5Z" fill="currentColor"/></svg>';
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    public static function register_settings() {
        register_setting('jovion_assistant_settings_group', 'jovion_assistant_settings', [
            'type'              => 'array',
            'sanitize_callback' => [__CLASS__, 'sanitize_settings'],
        ]);
        // M6.19.22: the main settings blob is ALSO registered in the
        // provider group, because the Setup form (which posts the
        // provider group) carries the "Enable AI" checkbox, which lives
        // in jovion_assistant_settings. Same sanitize callback, so the
        // owned-keys mechanism keeps it scoped correctly.
        register_setting('jovion_assistant_provider_group', 'jovion_assistant_settings', [
            'type'              => 'array',
            'sanitize_callback' => [__CLASS__, 'sanitize_settings'],
        ]);

        // M6.19.22: provider settings (active provider, per-provider API
        // keys, models, Local base URL) now live in their OWN settings
        // group — 'jovion_assistant_provider_group' — submitted ONLY by
        // the Setup form. Previously they shared the main settings group,
        // so saving Persona/Display ran their sanitizers with no
        // POST data, which reset active_provider back to the default
        // (Gemini) and dropped the working connection. Separate groups
        // make it physically impossible for one tab's save to touch
        // another tab's options.
        register_setting('jovion_assistant_provider_group', Jovion_Assistant_AI_Provider_Local::OPTION_BASE_URL, [
            'type'              => 'string',
            'sanitize_callback' => static function($input) {
                $url = esc_url_raw(trim((string) $input), ['http', 'https']);
                return $url !== '' ? untrailingslashit($url) : '';
            },
        ]);
        register_setting('jovion_assistant_provider_group', 'jovion_assistant_active_provider', [
            'type'              => 'string',
            'sanitize_callback' => [__CLASS__, 'sanitize_active_provider'],
        ]);
        foreach (Jovion_Assistant_AI_Provider_Registry::all() as $provider) {
            register_setting('jovion_assistant_provider_group', Jovion_Assistant_AI_Provider_Registry::api_key_option_for($provider->id()), [
                'type'              => 'string',
                'sanitize_callback' => 'sanitize_text_field',
            ]);
            register_setting('jovion_assistant_provider_group', Jovion_Assistant_AI_Provider_Registry::model_option_for($provider->id()), [
                'type'              => 'string',
                'sanitize_callback' => [__CLASS__, 'make_model_sanitizer']($provider->id()),
            ]);
            // M6.22.2: per-provider tool cap (Advanced section). Blank = use
            // the provider's built-in default; a code filter still overrides.
            register_setting('jovion_assistant_provider_group', 'jovion_assistant_tool_cap_' . $provider->id(), [
                'type'              => 'string',
                'sanitize_callback' => [__CLASS__, 'sanitize_cap_value'],
            ]);
        }

        // M6.22.2: local-only iteration cap (Advanced section).
        register_setting('jovion_assistant_provider_group', 'jovion_assistant_iter_cap_local', [
            'type'              => 'string',
            'sanitize_callback' => [__CLASS__, 'sanitize_cap_value'],
        ]);
    }

    /**
     * Sanitize an Advanced cap field. Empty string is preserved (means
     * "use the built-in default"); otherwise it's clamped to a sane
     * non-negative integer and stored as a string so blank stays
     * distinguishable from an explicit 0 (which disables the cap).
     */
    public static function sanitize_cap_value($input) {
        if ($input === '' || $input === null) {
            return '';
        }
        $n = (int) $input;
        if ($n < 0)   { $n = 0; }
        if ($n > 200) { $n = 200; }
        return (string) $n;
    }

    /**
     * Ensure the active-provider option only stores a registered id.
     * Falls back to Gemini if someone POSTs an unknown value.
     */
    public static function sanitize_active_provider($input) {
        $id = sanitize_key((string) $input);
        $all = Jovion_Assistant_AI_Provider_Registry::all();
        return isset($all[$id]) ? $id : Jovion_Assistant_AI_Provider_Registry::DEFAULT_PROVIDER;
    }

    /**
     * Returns a sanitizer closure for a provider's model option.
     * Validates the submitted model is in that provider's
     * supported_models() list; otherwise falls back to default_model().
     * This prevents a stale option from a prior JOVION version from
     * surfacing a deprecated model id.
     */
    public static function make_model_sanitizer(string $provider_id) {
        return function($input) use ($provider_id) {
            $all = Jovion_Assistant_AI_Provider_Registry::all();
            if (!isset($all[$provider_id])) return '';
            $provider = $all[$provider_id];
            $model    = sanitize_text_field((string) $input);
            // M6.10: the Local provider accepts any model string (its
            // catalog is whatever the admin pulled into Ollama / LM
            // Studio). Everyone else stays strictly in-list.
            if ($provider->allows_custom_models()) {
                return $model !== '' ? $model : $provider->default_model();
            }
            // M6.34: validate against available_models() — curated merged
            // with the cached live catalogue — so a model the dropdown just
            // learned about survives Save, and a retired one cannot be
            // written back even by a stale form.
            if ($model === '' || !in_array($model, $provider->available_models(), true)) {
                return $provider->effective_default_model();
            }
            return $model;
        };
    }

    public static function sanitize_settings($input) {
        $input   = is_array($input) ? $input : [];
        $current = get_option('jovion_assistant_settings', []);
        $current = is_array($current) ? $current : [];
        // options.php has already unslashed $input; saved values were never
        // slashed. So nothing here calls wp_unslash().

        // The saved array is rebuilt from this list, key by key. Anything not
        // named here — including keys an old version stored, or a crafted
        // extra field — is dropped rather than carried through.
        //
        // Each form on the admin screens posts only some of these keys, so a
        // key missing from $input keeps its saved value (sanitized again).
        // Checkboxes are the exception: an unchecked box is absent from the
        // POST, so each form lists the checkboxes it owns in `_ja_owned_keys`,
        // and an owned checkbox that is absent means "off".
        $owned = array_filter(array_map('trim', explode(',', sanitize_text_field((string) ($input['_ja_owned_keys'] ?? '')))));

        $pick = static function (string $key) use ($input, $current) {
            return array_key_exists($key, $input) ? $input[$key] : ($current[$key] ?? null);
        };

        $out = [];

        foreach (['enabled', 'show_in_admin', 'show_on_frontend', 'admin_voice_enabled'] as $key) {
            $out[$key] = in_array($key, $owned, true)
                ? !empty($input[$key])
                : !empty($current[$key]);
        }

        // Legacy single API key (provider keys now have their own options).
        $api_key = $pick('api_key');
        if ($api_key !== null && $api_key !== '') {
            $out['api_key'] = sanitize_text_field(trim((string) $api_key));
        }

        // M6.28.5: spoken voice for the admin chat ('' = browser default).
        $out['admin_voice_name'] = sanitize_text_field((string) ($pick('admin_voice_name') ?? ''));

        $theme = sanitize_key((string) ($pick('theme') ?? ''));
        $out['theme'] = in_array($theme, ['light', 'dark'], true) ? $theme : 'light';

        $position = sanitize_key((string) ($pick('position') ?? ''));
        $out['position'] = in_array($position, ['bottom-right', 'bottom-center', 'bottom-left'], true) ? $position : 'bottom-right';

        // Persona text. sanitize_textarea_field() strips tags and invalid
        // UTF-8 while keeping the newlines a persona needs.
        $out['persona'] = sanitize_textarea_field((string) ($pick('persona') ?? ''));

        // One-shot toast flag for the next admin page load. It does not
        // depend on ?settings-updated=true surviving the redirect (some admin
        // themes strip it); enqueue_admin_assets() reads and deletes it.
        set_transient('jovion_settings_toast', __('Updated', 'jovion-assistant'), 30);

        /**
         * Lets an add-on keep settings it adds to these screens. Receives the
         * rebuilt array, the submitted input and the saved array.
         */
        $filtered = apply_filters('jovion_assistant_sanitize_settings', $out, $input, $current);
        return is_array($filtered) ? $filtered : $out;
    }

    public static function enqueue_admin_assets($hook) {
        if (strpos($hook, 'jovion-assistant') === false) return;

        // Brand faces, served from the plugin. These used to come from
        // Google's font CDN via a raw <link> in the admin shell, which is
        // two problems at once: wordpress.org disallows loading assets from a
        // remote service, and every admin page view told Google who was
        // looking at it. Only Space Grotesk (headings) and JetBrains Mono
        // (code/labels) are bundled — body text was Inter, which is close
        // enough to the system UI stack behind it that the 396 KB it cost was
        // not buying anything.
        wp_enqueue_style(
            'jovion-assistant-fonts',
            JOVION_ASSISTANT_URL . 'assets/jovion-fonts.css',
            [],
            JOVION_ASSISTANT_VERSION
        );

        // The admin shell's stylesheet. Was 41 KB printed inline from
        // Admin_Shell::print_styles() on every page load; the .org review
        // asked for static assets to be enqueued, and as a real file it is
        // cacheable between page views as well.
        wp_enqueue_style(
            'jovion-assistant-shell',
            JOVION_ASSISTANT_URL . 'assets/admin-shell.css',
            ['jovion-assistant-fonts'],
            JOVION_ASSISTANT_VERSION
        );

        wp_enqueue_script(
            'jovion-assistant-admin',
            JOVION_ASSISTANT_URL . 'assets/admin.js',
            ['jquery'],
            JOVION_ASSISTANT_VERSION,
            true
        );

        wp_localize_script('jovion-assistant-admin', 'jovionAssistantAdmin', [
            'restUrl'    => esc_url_raw(rest_url('jovion-assistant/v1/')),
            'nonce'      => wp_create_nonce('wp_rest'),
            // M4.16: justSaved/savedLabel + the floating toast are deprecated.
            // The "saved" confirmation is now an inline green banner rendered
            // by the admin shell at the top of the page body. We pass `false`
            // so any leftover JS code branches no-op cleanly.
            // Confirm text for the unsaved-changes guard in admin.js.
            'unsavedWarning' => __('You have unsaved changes on this tab. Leave without saving? Your changes will be lost.', 'jovion-assistant'),
            // Label for the empty option in the spoken-voice picker (admin.js).
            'browserDefaultVoice' => __('Browser default', 'jovion-assistant'),
            'justSaved'  => false,
            'savedLabel' => '',
            'i18n'       => [
                'testing'  => __('Testing…', 'jovion-assistant'),
                /* translators: %s: provider name */
                'success'  => __('Connection works! %s replied: ', 'jovion-assistant'),
                'successFallback' => __('The AI provider', 'jovion-assistant'),
                'failed'   => __('Connection failed: ', 'jovion-assistant'),
                'enterKey' => __('Please enter an API key first.', 'jovion-assistant'),
                'updated'  => __('Updated', 'jovion-assistant'),
                // M6.19.39: connect/disconnect flow
                'connect'      => __('Connect', 'jovion-assistant'),
                'disconnect'   => __('Disconnect', 'jovion-assistant'),
                'connecting'   => __('Connecting…', 'jovion-assistant'),
                'disconnecting'=> __('Disconnecting…', 'jovion-assistant'),
                'connected'    => __('Connected! ', 'jovion-assistant'),
                'connectedDot' => __('● Connected', 'jovion-assistant'),
                'test'         => __('Test', 'jovion-assistant'),
                'unknownError' => __('Unknown error', 'jovion-assistant'),
                'streaming'    => __('Streaming…', 'jovion-assistant'),
                'openingStream'=> __('Opening stream…', 'jovion-assistant'),
                /* translators: %s: number of tokens received so far */
                'streamingTokens' => __('Streaming… %s tokens', 'jovion-assistant'),
                'noTokens'     => __('No tokens received.', 'jovion-assistant'),
                /* translators: 1: number of chunks, 2: seconds */
                'noNativeStream' => __('This provider has no native streaming, so replies arrive in one block (%1$s chunk(s) in %2$ss). Everything works normally.', 'jovion-assistant'),
                /* translators: 1: number of tokens, 2: seconds */
                'streamVerified' => __('Streaming verified — %1$s tokens in %2$ss, and this host passes live streams through.', 'jovion-assistant'),
                /* translators: 1: number of tokens, 2: seconds */
                'oneBlock'     => __('Connected and replied (%1$s tokens in %2$ss). This host delivers replies in one piece rather than progressively — purely cosmetic, chat works normally.', 'jovion-assistant'),
                'noStreamReader' => __('This browser can\'t read streams — use the curl test instead.', 'jovion-assistant'),
                'streamUnsupported' => __('Streaming not supported by this browser/host.', 'jovion-assistant'),
                'streamFailed' => __('Stream failed.', 'jovion-assistant'),
                'refreshing'   => __('Refreshing…', 'jovion-assistant'),
                'contacting'   => __('Contacting server…', 'jovion-assistant'),
                'noLocalModels'=> __('Connected, but no models are installed. Pull one (e.g. `ollama pull llama3.1:8b`), then refresh.', 'jovion-assistant'),
                'recommended'  => __('(recommended)', 'jovion-assistant'),
                'noModelList'  => __('Could not list models.', 'jovion-assistant'),
                /* translators: %s: number of models */
                'modelsFound'  => __('Models found: %s.', 'jovion-assistant'),
                'emptyReply'   => __('(empty)', 'jovion-assistant'),
            ],
        ]);
    }

    // =========================================================================
    // PAGE RENDERERS
    // =========================================================================

    public static function render_setup() {
        Jovion_Assistant_Admin_Shell::render('jovion-assistant', function() {
            $settings = get_option('jovion_assistant_settings', []);

            // M5.00: provider state for the picker + per-provider fields.
            $providers = Jovion_Assistant_AI_Provider_Registry::all();
            $active_id = (string) get_option(
                Jovion_Assistant_AI_Provider_Registry::OPTION_ACTIVE_PROVIDER,
                Jovion_Assistant_AI_Provider_Registry::DEFAULT_PROVIDER
            );
            // Defensive: stored id may be unknown if a provider was
            // removed in a downgrade.
            if (!isset($providers[$active_id])) {
                $active_id = Jovion_Assistant_AI_Provider_Registry::DEFAULT_PROVIDER;
            }
            ?>
            <form method="post" action="options.php">
                <?php settings_fields('jovion_assistant_provider_group'); ?>
                <input type="hidden" name="jovion_assistant_settings[_ja_owned_keys]" value="enabled" />

                <!-- STEP 01 — Provider picker -->
                <div class="ja-section">
                    <div class="ja-step-label"><?php esc_html_e('01 / Choose AI', 'jovion-assistant'); ?></div>
                    <h2 class="ja-section-title"><?php esc_html_e('Pick your AI provider', 'jovion-assistant'); ?></h2>
                    <p class="ja-lede"><?php esc_html_e('JOVION works with Gemini, OpenAI, Anthropic Claude, Groq, or a fully local model via Ollama / LM Studio. Choose whichever you already have a key for — or start with Gemini Flash on the free tier.', 'jovion-assistant'); ?></p>

                    <div class="ja-provider-grid" style="display:grid; grid-template-columns:repeat(3,1fr); gap:12px; max-width:720px; margin-top:16px;">
                        <?php foreach ($providers as $pid => $p):
                            $is_active = ($pid === $active_id);
                            $has_key   = Jovion_Assistant_AI_Provider_Registry::get_api_key_for($pid) !== '';
                            // M6.19.50: card status badge reflects BOTH key state and
                            // connection state. effective_connected() matches the
                            // Connect/Disconnect toggle (explicitly connected OR has a
                            // key, unless explicitly disconnected). The keyless-but-
                            // connected branch covers Local, which can connect with no
                            // API key — so the badge never contradicts the toggle.
                            $connected = Jovion_Assistant_AI_Provider_Registry::effective_connected($pid);
                            if ($has_key && $connected) {
                                $badge_text  = __('Key set + Connected', 'jovion-assistant');
                                $badge_color = 'var(--ja-success,#0a7d2c)';
                                $badge_icon  = '✓ ';
                            } elseif ($has_key && !$connected) {
                                $badge_text  = __('Key set', 'jovion-assistant');
                                $badge_color = '#9a6a00';
                                $badge_icon  = '';
                            } elseif (!$has_key && $connected) {
                                // Keyless but connected — e.g. Local connected with no API key.
                                $badge_text  = __('Connected', 'jovion-assistant');
                                $badge_color = 'var(--ja-success,#0a7d2c)';
                                $badge_icon  = '✓ ';
                            } else {
                                $badge_text  = __('No key + Disconnected', 'jovion-assistant');
                                $badge_color = '#888';
                                $badge_icon  = '';
                            }
                            // Per-provider one-line tagline shown on the
                            // picker card. Pricing/availability changes,
                            // so the wording is the kind that should
                            // age well: characteristic, not absolute.
                            $tagline = '';
                            switch ($pid) {
                                case 'gemini':    $tagline = __('Free tier to try it; add billing for regular use.', 'jovion-assistant'); break;
                                case 'openai':    $tagline = __('Pay-as-you-go from first request.', 'jovion-assistant'); break;
                                case 'anthropic': $tagline = __('Pay-as-you-go from first request.', 'jovion-assistant'); break;
                                case 'groq':      $tagline = __('Open-weight models, very fast. Note: Groq\'s free tier has a low per-minute token limit that JOVION\'s tools exceed — a paid Groq plan (or another provider) is recommended for chat.', 'jovion-assistant'); break;
                                case 'local':     $tagline = __('Ollama or LM Studio installed on your own computer (or a server you run), not a cloud service. No key, no cost, and your site\'s data never goes to a third party.', 'jovion-assistant'); break;
                            }
                            ?>
                            <label class="ja-provider-card" style="display:block; padding:14px; border:2px solid <?php echo $is_active ? 'var(--ja-accent,#2563eb)' : '#e5e5e5'; ?>; border-radius:8px; cursor:pointer; background:<?php echo $is_active ? '#f0f6ff' : '#fff'; ?>;">
                                <input type="radio" name="jovion_assistant_active_provider" value="<?php echo esc_attr($pid); ?>"
                                       <?php checked($is_active); ?>
                                       style="margin-right:8px;" />
                                <strong style="font-size:14px;"><?php echo esc_html($p->label()); ?></strong>
                                <span style="font-size:11px; color:<?php echo esc_attr($badge_color); ?>; margin-left:6px; font-weight:600;"><?php echo esc_html($badge_icon . $badge_text); ?></span>
                                <div style="margin-top:6px; font-size:12px; color:#666;">
                                    <?php echo esc_html($tagline); ?>
                                    <?php if ($pid === 'local'): ?>
                                        <br>
                                        <a href="https://github.com/ollama/ollama#readme" target="_blank" rel="noopener noreferrer" style="display:inline-block; margin-top:4px; color:var(--ja-accent,#2563eb); font-weight:600; text-decoration:none;">
                                            <?php esc_html_e('Check Ollama\'s system requirements ↗', 'jovion-assistant'); ?>
                                        </a>
                                        <span style="display:block; margin-top:3px; color:#999;">
                                            <?php esc_html_e('Rough guide: 8 GB RAM for 7B models, 16 GB for 13B, 32 GB for larger.', 'jovion-assistant'); ?>
                                        </span>
                                        <span style="display:block; margin-top:3px; color:#999;">
                                            <?php esc_html_e('Response speed is set by your own hardware and the model size — not by JOVION. A GPU is fast; CPU-only still works but is slow, so pick a smaller model (e.g. a 3B) for responsive chat.', 'jovion-assistant'); ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <hr class="ja-divider">

                <!-- STEP 02 — Per-provider API key + model picker.
                     Each provider gets its own block; only the active one
                     is visible. We render ALL of them as hidden so prior
                     keys for inactive providers stay editable when the
                     admin switches back. -->
                <div class="ja-section" id="ja-step-connect">
                    <div class="ja-step-label"><?php esc_html_e('02 / Paste key', 'jovion-assistant'); ?></div>
                    <h2 class="ja-section-title"><?php esc_html_e('Connect JOVION', 'jovion-assistant'); ?></h2>

                    <?php foreach ($providers as $pid => $p):
                        $is_active        = ($pid === $active_id);
                        $key_option       = Jovion_Assistant_AI_Provider_Registry::api_key_option_for($pid);
                        $model_option     = Jovion_Assistant_AI_Provider_Registry::model_option_for($pid);
                        $stored_key       = Jovion_Assistant_AI_Provider_Registry::get_api_key_for($pid);
                        // M6.34: refresh the cached LIVE model catalogue if it is
                        // due (12h TTL, keyed providers only, failures remembered
                        // for 15 min so an outage can't stall this page). Only
                        // this settings screen fetches; everything else reads
                        // the cache.
                        if (method_exists($p, 'maybe_refresh_live_models')) {
                            $p->maybe_refresh_live_models();
                        }
                        $available_models = method_exists($p, 'available_models') ? $p->available_models() : $p->supported_models();
                        $default_model    = method_exists($p, 'effective_default_model') ? $p->effective_default_model() : $p->default_model();
                        $stored_model_raw = (string) get_option($model_option, '');
                        $stored_model     = ($stored_model_raw !== '' && ($p->allows_custom_models() || in_array($stored_model_raw, $available_models, true)))
                            ? $stored_model_raw
                            : $default_model;
                        // Per-provider "Get your key" links. Better than
                        // a generic "see provider docs" — admins are most
                        // likely to need this exact URL right now.
                        $key_url       = '';
                        $key_url_label = '';
                        $key_placeholder = '';
                        switch ($pid) {
                            case 'gemini':
                                $key_url         = 'https://aistudio.google.com/app/apikey';
                                $key_url_label   = __('Get key from Google AI Studio', 'jovion-assistant');
                                $key_placeholder = 'AIza...';
                                break;
                            case 'openai':
                                $key_url         = 'https://platform.openai.com/api-keys';
                                $key_url_label   = __('Get key from OpenAI Platform', 'jovion-assistant');
                                $key_placeholder = 'sk-...';
                                break;
                            case 'anthropic':
                                $key_url         = 'https://console.anthropic.com/settings/keys';
                                $key_url_label   = __('Get key from Anthropic Console', 'jovion-assistant');
                                $key_placeholder = 'sk-ant-...';
                                break;
                            case 'groq':
                                $key_url         = 'https://console.groq.com/keys';
                                $key_url_label   = __('Get key from Groq Console', 'jovion-assistant');
                                $key_placeholder = 'gsk_...';
                                break;
                            case 'local':
                                $key_url         = 'https://ollama.com/download';
                                $key_url_label   = __('Get Ollama (or LM Studio) — runs on your server', 'jovion-assistant');
                                $key_placeholder = __('optional — only if a proxy enforces one', 'jovion-assistant');
                                break;
                        }
                        ?>
                        <div class="ja-provider-block" data-provider="<?php echo esc_attr($pid); ?>"
                             style="<?php echo $is_active ? '' : 'display:none;'; ?>">
                            <div style="margin: 0 0 12px;">
                                <a href="<?php echo esc_url($key_url); ?>" target="_blank" rel="noopener" class="ja-btn-ghost">
                                    <?php echo esc_html($key_url_label); ?> ↗
                                </a>
                            </div>

                            <table class="ja-form-table">
                                <tr>
                                    <th><?php /* translators: %s: provider name */ echo esc_html(sprintf(__('%s API key', 'jovion-assistant'), $p->label())); ?></th>
                                    <td>
                                        <div style="display:flex; gap:8px; max-width:600px; flex-wrap:wrap;">
                                            <input type="password"
                                                   id="jovion_api_key_<?php echo esc_attr($pid); ?>"
                                                   name="<?php echo esc_attr($key_option); ?>"
                                                   value="<?php echo esc_attr($stored_key); ?>"
                                                   class="ja-mono-input jovion-api-key-input"
                                                   data-provider="<?php echo esc_attr($pid); ?>"
                                                   autocomplete="new-password"
                                                   placeholder="<?php echo esc_attr($key_placeholder); ?>"
                                                   style="flex:1 1 160px; padding: 9px 12px;" />
                                            <button type="button" class="ja-btn-secondary jovion-test-connection"
                                                    data-provider="<?php echo esc_attr($pid); ?>">
                                                <?php esc_html_e('Test', 'jovion-assistant'); ?>
                                            </button>
                                            <?php
                                            // M6.19.39: Connect/Disconnect toggle. Connect runs a
                                            // live test and, on success, marks the provider connected.
                                            // Disconnect marks it inactive but keeps the key.
                                            // M6.19.41: connected for display
                                            // = explicitly connected OR has a
                                            // key, unless explicitly disconnected.
                                            $is_connected = Jovion_Assistant_AI_Provider_Registry::effective_connected($pid);
                                            ?>
                                            <button type="button"
                                                    class="ja-btn-primary jovion-connect-toggle<?php echo $is_connected ? ' is-connected' : ''; ?>"
                                                    data-provider="<?php echo esc_attr($pid); ?>"
                                                    data-connected="<?php echo $is_connected ? '1' : '0'; ?>">
                                                <?php echo $is_connected ? esc_html__('Disconnect', 'jovion-assistant') : esc_html__('Connect', 'jovion-assistant'); ?>
                                            </button>
                                            <button type="button"
                                                    class="ja-btn-secondary jovion-test-streaming"
                                                    data-provider="<?php echo esc_attr($pid); ?>">
                                                <?php esc_html_e('Test streaming', 'jovion-assistant'); ?>
                                            </button>
                                            <?php
                                            // M6.26.0: a Save submit button right in the connect row.
                                            // Connect stores the key via AJAX, but the active-provider
                                            // and model choices only persist on a real form save — and
                                            // people forget to scroll to the Save bar at the bottom.
                                            // This submits the very same settings form.
                                            ?>
                                            <button type="submit"
                                                    class="ja-btn-primary jovion-inline-save"
                                                    title="<?php esc_attr_e('Save your provider, key, and model selection so they persist', 'jovion-assistant'); ?>">
                                                <?php esc_html_e('Save settings', 'jovion-assistant'); ?>
                                            </button>
                                        </div>
                                        <p class="jovion-stream-status description" data-provider="<?php echo esc_attr($pid); ?>" style="margin-top:6px;"></p>
                                        <p class="jovion-connect-status description" data-provider="<?php echo esc_attr($pid); ?>" style="<?php echo $is_connected ? '' : 'display:none;'; ?> margin-top:6px; color:#1a7f37; font-weight:600;">
                                            <?php echo $is_connected ? esc_html__('● Connected', 'jovion-assistant') : ''; ?>
                                        </p>
                                        <p class="description"><?php esc_html_e('Stored in your WordPress database. Never shown to visitors.', 'jovion-assistant'); ?></p>
                                    </td>
                                </tr>
                                <?php if ($pid === 'local'): ?>
                                <tr>
                                    <th><?php esc_html_e('Server URL', 'jovion-assistant'); ?></th>
                                    <td>
                                        <input type="text"
                                               id="jovion-local-base-url"
                                               name="<?php echo esc_attr(Jovion_Assistant_AI_Provider_Local::OPTION_BASE_URL); ?>"
                                               value="<?php echo esc_attr((string) get_option(Jovion_Assistant_AI_Provider_Local::OPTION_BASE_URL, '')); ?>"
                                               class="ja-mono-input"
                                               placeholder="<?php echo esc_attr(Jovion_Assistant_AI_Provider_Local::DEFAULT_BASE); ?>"
                                               style="max-width:520px; width:100%; padding: 9px 12px;" />
                                        <p class="description"><?php esc_html_e('Local means Ollama or LM Studio is installed on your own computer. Your website\'s server has to be able to reach that computer, not just your browser. Use http://localhost:11434/v1 (Ollama) or http://localhost:1234/v1 (LM Studio) only when they run on the same server as WordPress. On shared hosting, localhost will not work: connect your computer through a secured tunnel (for example Cloudflare Tunnel) and enter the tunnel\'s address, or use a VPS. Set the API key above if the tunnel asks for one. Leave empty for the Ollama default.', 'jovion-assistant'); ?></p>
                                    </td>
                                </tr>
                                <?php endif; ?>
                                <tr>
                                    <th><?php esc_html_e('Model', 'jovion-assistant'); ?></th>
                                    <td>
                                        <?php if ($p->allows_custom_models()): ?>
                                            <input type="text"
                                                   id="jovion-model-input-<?php echo esc_attr($pid); ?>"
                                                   name="<?php echo esc_attr($model_option); ?>"
                                                   value="<?php echo esc_attr($stored_model); ?>"
                                                   class="ja-mono-input"
                                                   list="jovion-model-suggestions-<?php echo esc_attr($pid); ?>"
                                                   placeholder="<?php echo esc_attr($p->default_model()); ?>"
                                                   style="max-width:320px; width:100%; padding: 8px 12px;" />
                                            <datalist id="jovion-model-suggestions-<?php echo esc_attr($pid); ?>">
                                                <?php foreach ($p->supported_models() as $m): ?>
                                                    <option value="<?php echo esc_attr($m); ?>"></option>
                                                <?php endforeach; ?>
                                            </datalist>
                                            <?php if ($pid === 'local'): ?>
                                                <button type="button"
                                                        class="ja-btn-secondary jovion-refresh-models"
                                                        data-provider="<?php echo esc_attr($pid); ?>"
                                                        style="margin-top:6px;">
                                                    <?php esc_html_e('Refresh models', 'jovion-assistant'); ?>
                                                </button>
                                                <span class="jovion-refresh-status description"
                                                      data-provider="<?php echo esc_attr($pid); ?>"
                                                      style="margin-left:8px;"></span>
                                            <?php endif; ?>
                                            <p class="description"><?php esc_html_e('Type any model ID you have pulled locally (see `ollama list`), or click Refresh models to pull the list straight from your server. Tool calling works best with Llama 3.1+, Qwen 2.5+, or Mistral.', 'jovion-assistant'); ?></p>
                                        <?php else: ?>
                                        <select id="jovion-model-select-<?php echo esc_attr($pid); ?>" name="<?php echo esc_attr($model_option); ?>" style="max-width:320px; padding: 8px 12px;">
                                            <?php foreach ($available_models as $m): ?>
                                                <option value="<?php echo esc_attr($m); ?>" <?php selected($m, $stored_model); ?>>
                                                    <?php echo esc_html($m); ?>
                                                    <?php if ($m === $default_model): ?>
                                                        <?php esc_html_e(' (recommended)', 'jovion-assistant'); ?>
                                                    <?php endif; ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <?php if (method_exists($p, 'retrieve_models')): ?>
                                            <button type="button"
                                                    class="ja-btn-secondary jovion-refresh-models"
                                                    data-provider="<?php echo esc_attr($pid); ?>"
                                                    style="margin-left:8px; vertical-align:middle;">
                                                <?php esc_html_e('Refresh models', 'jovion-assistant'); ?>
                                            </button>
                                            <span class="jovion-refresh-status description"
                                                  data-provider="<?php echo esc_attr($pid); ?>"
                                                  style="margin-left:8px;"></span>
                                        <?php endif; ?>
                                        <p class="description"><?php esc_html_e('Cheaper models use fewer tokens but may follow complex multi-step instructions less reliably. Recommended is a good starting point. The list refreshes from the provider automatically, so retired models drop out and new ones appear.', 'jovion-assistant'); ?></p>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            </table>
                            <div id="jovion-test-result-<?php echo esc_attr($pid); ?>" class="jovion-test-result"></div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <?php // M6.19.49: standalone Local setup guide. Shown contextually
                      // when Local is the selected provider (toggled by the picker
                      // JS below). Collapsible <details>; styles scoped under
                      // .ja-local-guide. Static instructional markup. ?>
                <details class="ja-local-guide" id="ja-local-setup" style="<?php echo ($active_id === 'local') ? '' : 'display:none;'; ?>">
                    <summary><span class="ja-chev">&#9656;</span> <?php esc_html_e('Local provider setup — install & connect', 'jovion-assistant'); ?></summary>
                    <div class="ja-lg-body">
                        <?php
                        // Translatable guide text; inline markup is limited to these tags.
                        $jv_kses = [
                            'strong' => [], 'em' => [], 'code' => [], 'br' => [],
                            'span'   => ['class' => []],
                            'a'      => ['href' => [], 'target' => [], 'rel' => []],
                        ];
                        $jv_p = static function (string $html) use ($jv_kses) { echo wp_kses($html, $jv_kses); };
                        ?>

                        <h4><?php esc_html_e('The one rule to understand first', 'jovion-assistant'); ?></h4>
                        <div class="ja-rule"><strong><?php $jv_p(__('“Local” means local to your WordPress <em>server</em>, not your laptop or browser.', 'jovion-assistant')); ?></strong></div>
                        <p><?php $jv_p(__('JOVION talks to your model <em>from the WordPress server</em>, so the model must be reachable from that server. The default <code>http://localhost:11434/v1</code> only works when Ollama runs on the same machine as WordPress. Running Ollama on your home computer while the site is on a web host won’t work directly — the host’s “localhost” is the host itself — but you can bridge the two with a secure tunnel (see Step 3, option B).', 'jovion-assistant')); ?></p>
                        <table>
                            <tr><th><?php esc_html_e('WordPress runs…', 'jovion-assistant'); ?></th><th><?php esc_html_e('Works?', 'jovion-assistant'); ?></th><th><?php esc_html_e('Do this', 'jovion-assistant'); ?></th></tr>
                            <tr><td><?php esc_html_e('On a server/VPS you control', 'jovion-assistant'); ?></td><td><span class="ok"><?php esc_html_e('Yes', 'jovion-assistant'); ?></span></td><td><?php esc_html_e('Install Ollama on that same server; use the default URL.', 'jovion-assistant'); ?></td></tr>
                            <tr><td><?php esc_html_e('In a container (Docker) on that server', 'jovion-assistant'); ?></td><td><?php $jv_p(__('<span class="ok">Yes</span>, with a tweak', 'jovion-assistant')); ?></td><td><?php esc_html_e('See step 3 — the container’s localhost isn’t the host.', 'jovion-assistant'); ?></td></tr>
                            <tr><td><?php esc_html_e('On managed/shared hosting', 'jovion-assistant'); ?></td><td><span class="no"><?php esc_html_e('Not directly', 'jovion-assistant'); ?></span></td><td><?php esc_html_e('Can’t run Ollama on that host. Run it elsewhere (your own machine/VPS) and connect over a tunnel — see Step 3, option B — or use a cloud provider.', 'jovion-assistant'); ?></td></tr>
                        </table>

                        <h4><?php esc_html_e('Step 1 — Install Ollama', 'jovion-assistant'); ?></h4>
                        <p><?php $jv_p(__('On the machine that will run the model: download from <a href="https://ollama.com/download" target="_blank" rel="noopener">ollama.com/download</a> (macOS/Windows), or on Linux run <code>curl -fsSL https://ollama.com/install.sh | sh</code>. It listens on port <code>11434</code>. <span class="ja-copper">LM Studio</span> works too — its default port is <code>1234</code>.', 'jovion-assistant')); ?></p>

                        <h4><?php esc_html_e('Step 2 — Pull a model', 'jovion-assistant'); ?></h4>
                        <p><?php esc_html_e('Pick one that does function calling well (Llama 3.1+, Qwen 2.5+, or Mistral); tiny models often can’t call tools.', 'jovion-assistant'); ?></p>
                        <pre><code>ollama pull llama3.1:8b
ollama list</code></pre>
                        <div class="ja-note"><?php $jv_p(__('<strong>Copy the model name from <code>ollama list</code> exactly — including the tag.</strong> If it shows <code>llama3.1:8b</code>, type <code>llama3.1:8b</code>, not bare <code>llama3.1</code> (which means <code>:latest</code> and may not exist locally → “model not found”).', 'jovion-assistant')); ?></div>
                        <p><?php esc_html_e('RAM guide: 3B ≈ 4 GB · 7–8B ≈ 8 GB · 13–14B ≈ 16 GB.', 'jovion-assistant'); ?></p>

                        <h4><?php esc_html_e('Step 3 — Reach Ollama when it isn’t on the same machine', 'jovion-assistant'); ?></h4>
                        <p><?php $jv_p(__('Skip this if Ollama and WordPress run on the same machine and it isn’t containerized — the default <code>http://localhost:11434/v1</code> already works. Otherwise pick the case that matches your setup.', 'jovion-assistant')); ?></p>

                        <p style="margin-top:12px;"><strong><?php esc_html_e('A) Ollama is on the same machine (in Docker), or on the same private network', 'jovion-assistant'); ?></strong></p>
                        <ol>
                            <li><?php $jv_p(__('Let Ollama listen beyond localhost: set <code>OLLAMA_HOST=0.0.0.0:11434</code> and restart it. (macOS: <code>launchctl setenv OLLAMA_HOST "0.0.0.0:11434"</code> then relaunch. Linux/systemd: add <code>Environment="OLLAMA_HOST=0.0.0.0:11434"</code> and restart.)', 'jovion-assistant')); ?></li>
                            <li><?php $jv_p(__('Use the matching Server URL: Docker WP → Ollama on host = <code>http://host.docker.internal:11434/v1</code>; another machine on your LAN = <code>http://&lt;its-IP&gt;:11434/v1</code>.', 'jovion-assistant')); ?></li>
                        </ol>
                        <div class="ja-note"><?php $jv_p(__('<strong>Security:</strong> on <code>0.0.0.0</code> Ollama has no password — keep it on a private network / behind a firewall. A proxy that enforces a bearer token can go in the optional API Key field.', 'jovion-assistant')); ?></div>

                        <p style="margin-top:14px;"><?php $jv_p(__('<strong>B) Ollama is on a different network</strong> — e.g. it runs on your own computer while WordPress is on a web host. There’s no direct route between them, so expose Ollama through a secure tunnel. Using Cloudflare’s free quick tunnel (no account needed):', 'jovion-assistant')); ?></p>
                        <ol>
                            <li><?php $jv_p(__('Install <code>cloudflared</code> on the machine running Ollama. macOS: <code>brew install cloudflared</code>. Linux/Windows: download the binary from Cloudflare.', 'jovion-assistant')); ?></li>
                            <li><?php $jv_p(__('Make sure Ollama is running, then start the tunnel. The <code>--http-host-header</code> flag is required — without it Ollama answers every request with a <strong>403</strong>:', 'jovion-assistant')); ?>
                                <pre><code>cloudflared tunnel --url http://localhost:11434 --http-host-header="localhost:11434"</code></pre>
                                <?php $jv_p(__('Leave this terminal open. It prints an https URL ending in <code>trycloudflare&#46;com</code> — copy it.', 'jovion-assistant')); ?></li>
                            <li><?php $jv_p(__('Put that URL — <em>plus</em> <code>/v1</code> on the end — into the Server URL field.', 'jovion-assistant')); ?></li>
                        </ol>
                        <div class="ja-note"><strong><?php esc_html_e('Before you rely on a tunnel, know:', 'jovion-assistant'); ?></strong>
                            <ul style="margin:6px 0 0;">
                                <li><?php $jv_p(__('<strong>It exposes Ollama to the public internet</strong> at that URL. The URL is unguessable, but anyone who has it can use your machine, and Ollama has no built-in auth — the API Key field won’t protect it (Ollama ignores the key). Fine for a quick test; for anything ongoing, put real auth in front (e.g. Cloudflare Access).', 'jovion-assistant')); ?></li>
                                <li><?php $jv_p(__('<strong>The URL is temporary.</strong> A new one is generated each time you start the quick tunnel, so you’ll re-paste it into Server URL after every restart. (A fixed address needs a named Cloudflare tunnel + a domain.)', 'jovion-assistant')); ?></li>
                                <li><?php $jv_p(__('<strong>The machine must stay awake</strong> with the terminal running. On macOS, keep it awake by prefixing the command with <code>caffeinate -s</code>.', 'jovion-assistant')); ?></li>
                                <li><?php $jv_p(__('<strong>Tear it down when you’re done:</strong> press <code>Ctrl-C</code> in that terminal. That stops the tunnel and takes Ollama back off the internet — don’t leave it running unattended.', 'jovion-assistant')); ?></li>
                            </ul>
                        </div>

                        <h4><?php esc_html_e('Step 4 — Connect in JOVION', 'jovion-assistant'); ?></h4>
                        <ol>
                            <li><?php $jv_p(__('Select <strong>Local (Ollama / LM Studio)</strong> in the picker above.', 'jovion-assistant')); ?></li>
                            <li><?php $jv_p(__('<strong>Server URL</strong> — blank for the Ollama default, or the address from step 3 (LM Studio: <code>http://localhost:1234/v1</code>).', 'jovion-assistant')); ?></li>
                            <li><?php $jv_p(__('<strong>API Key</strong> — leave blank (only needed if a proxy enforces a token).', 'jovion-assistant')); ?></li>
                            <li><?php $jv_p(__('<strong>Model</strong> — the exact ID from <code>ollama list</code>, e.g. <code>llama3.1:8b</code>.', 'jovion-assistant')); ?></li>
                            <li><?php $jv_p(__('Click <strong>Test</strong> (first reply may lag a few seconds while the model loads), then <strong>Connect</strong>. A green <span class="ok">● Connected</span> means you’re live.', 'jovion-assistant')); ?></li>
                        </ol>

                        <h4><?php esc_html_e('If something’s off', 'jovion-assistant'); ?></h4>
                        <table>
                            <tr><th><?php esc_html_e('Symptom', 'jovion-assistant'); ?></th><th><?php esc_html_e('Fix', 'jovion-assistant'); ?></th></tr>
                            <tr><td><?php esc_html_e('Connection failed', 'jovion-assistant'); ?></td><td><?php esc_html_e('Ollama isn’t reachable from the WP server — recheck the one rule / do step 3.', 'jovion-assistant'); ?></td></tr>
                            <tr><td><?php esc_html_e('403 / Forbidden (via a tunnel)', 'jovion-assistant'); ?></td><td><?php $jv_p(__('The host-header rewrite is missing — start cloudflared with <code>--http-host-header="localhost:11434"</code> (or ngrok with <code>--host-header="localhost:11434"</code>).', 'jovion-assistant')); ?></td></tr>
                            <tr><td><?php esc_html_e('Model not found', 'jovion-assistant'); ?></td><td><?php $jv_p(__('Tag mismatch — copy the name <em>with its tag</em> from <code>ollama list</code>.', 'jovion-assistant')); ?></td></tr>
                            <tr><td><?php esc_html_e('First reply very slow', 'jovion-assistant'); ?></td><td><?php esc_html_e('Normal on first load / CPU-only. JOVION waits up to 3 minutes.', 'jovion-assistant'); ?></td></tr>
                            <tr><td><?php esc_html_e('Tools misfire', 'jovion-assistant'); ?></td><td><?php esc_html_e('Use Llama 3.1+, Qwen 2.5+, or Mistral.', 'jovion-assistant'); ?></td></tr>
                        </table>

                        <p style="margin-top:14px;color:#646970;font-size:13px;"><?php esc_html_e('With a local model, prompts and replies travel only between your WordPress server and your own Ollama / LM Studio instance.', 'jovion-assistant'); ?></p>
                    </div>
                </details>
                <hr class="ja-divider">

                <!-- One-time safety nudge: encourage a full-site backup before
                     letting JOVION make changes. Sits between Paste-key and
                     Enable on purpose — it's the moment the admin is about
                     to turn the feature on. Tone matches the Tools-tab
                     safety callout: gentle, not alarmist. -->
                <div class="ja-callout ja-callout--info" style="margin: 0 0 24px;">
                    <strong><?php esc_html_e('Backup recommended:', 'jovion-assistant'); ?></strong>
                    <?php esc_html_e('Take a full site backup before turning JOVION on. JOVION keeps restore points for plugin and theme switches (see the Backups tab), but updates can only be rolled back from a full backup.', 'jovion-assistant'); ?>
                </div>

                <!-- STEP 03 -->
                <!-- id: the first-run notice deep-links here when a provider
                     is connected but AI is still switched off. -->
                <div class="ja-section" id="ja-step-enable">
                    <div class="ja-step-label"><?php esc_html_e('03 / Enable', 'jovion-assistant'); ?></div>
                    <h2 class="ja-section-title"><?php esc_html_e('Turn it on', 'jovion-assistant'); ?></h2>
                    <label class="ja-toggle-card">
                        <input type="checkbox" name="jovion_assistant_settings[enabled]" value="1"
                               <?php checked(!empty($settings['enabled'])); ?> />
                        <span>
                            <span class="ja-toggle-card__label"><?php esc_html_e('Enable AI', 'jovion-assistant'); ?></span>
                            <span class="ja-toggle-card__hint"><?php esc_html_e('Lets JOVION help you manage and improve your site — content, SEO, code, and configuration. Available only to logged-in administrators.', 'jovion-assistant'); ?></span>
                        </span>
                    </label>
                </div>

                <?php
                // M6.22.2: Advanced — per-provider tool cap + local
                // iteration cap. Saved options that feed the provider
                // methods as their filter default (a code filter still wins).
                // Defaults below mirror the provider classes; blank box =
                // that default.
                $cap_defaults = ['openai' => 28, 'anthropic' => 28, 'gemini' => 28, 'groq' => 16, 'local' => 8];
                ?>
                <details class="ja-advanced">
                    <summary><span class="ja-chev">▸</span><?php esc_html_e('Advanced — tool &amp; loop limits', 'jovion-assistant'); ?></summary>
                    <div class="ja-adv-body">
                        <p class="description">
                            <?php esc_html_e('How many tool definitions JOVION sends per request, per provider — and, for local models, how many reasoning rounds it runs. Lower is faster and cheaper but exposes fewer tools at once; the agent can still fetch more as it needs them. Leave a box blank to use the built-in default shown in it. A code filter, if present, overrides these.', 'jovion-assistant'); ?>
                        </p>
                        <table class="form-table ja-adv-table" role="presentation">
                            <?php foreach (Jovion_Assistant_AI_Provider_Registry::all() as $adv_provider):
                                $adv_id  = $adv_provider->id();
                                $adv_key = 'jovion_assistant_tool_cap_' . $adv_id;
                                $adv_val = get_option($adv_key, '');
                                $adv_def = isset($cap_defaults[$adv_id]) ? $cap_defaults[$adv_id] : 28;
                            ?>
                                <tr>
                                    <th scope="row"><?php echo esc_html($adv_provider->label()); ?> — <?php esc_html_e('tools per call', 'jovion-assistant'); ?></th>
                                    <td>
                                        <input type="number" min="0" max="200" step="1"
                                               name="<?php echo esc_attr($adv_key); ?>"
                                               value="<?php echo esc_attr($adv_val); ?>"
                                               placeholder="<?php echo esc_attr($adv_def); ?>"
                                               class="small-text" />
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                                <tr>
                                    <th scope="row"><?php esc_html_e('Local — max reasoning rounds', 'jovion-assistant'); ?></th>
                                    <td>
                                        <input type="number" min="1" max="50" step="1"
                                               name="jovion_assistant_iter_cap_local"
                                               value="<?php echo esc_attr(get_option('jovion_assistant_iter_cap_local', '')); ?>"
                                               placeholder="8"
                                               class="small-text" />
                                        <p class="description"><?php esc_html_e('Caps how many tool-calling rounds a local model runs before stopping. Cloud providers use 25.', 'jovion-assistant'); ?></p>
                                    </td>
                                </tr>
                        </table>
                    </div>
                </details>

                <div class="ja-save-bar">
                    <?php submit_button(__('Save settings', 'jovion-assistant'), 'primary', 'submit', false); ?>
                    <span class="ja-hint">⌘ + S</span>
                </div>
            </form>

            <?php
            // M6.19.7: uninstall & data-removal toggle.
            Jovion_Assistant_Uninstall_Setting::render_section();
        });
    }

    /**
     * What each JOVION plan includes. Descriptive only: this plugin enables
     * nothing based on it. Prices live on the store, not here.
     *
     * @return array<string, array{label:string, sites_label:string, description:string, features:string[], buy_url:string}>
     */
    private static function plan_catalog(): array {
        return [
            'free' => [
                'label'       => __('Free', 'jovion-assistant'),
                'sites_label' => __('Unlimited sites', 'jovion-assistant'),
                'description' => __('Everything in this plugin, on as many sites as you like.', 'jovion-assistant'),
                'buy_url'     => '',
                'features'    => [
                    __('AI chat in the WP admin', 'jovion-assistant'),
                    __('Bring your own API key — Gemini, OpenAI, Claude, Groq or local (Ollama / LM Studio)', 'jovion-assistant'),
                    __('Public Website Chat Bot — a chat bubble on any page with the shortcode, your own persona', 'jovion-assistant'),
                    __('Editor Copilot — rewrite, fix, translate, summarize, titles and excerpts', 'jovion-assistant'),
                    __('AI Playground with saved prompt templates', 'jovion-assistant'),
                    __('Site health, media, and SEO audits', 'jovion-assistant'),
                    __('Sitemap & robots.txt checks', 'jovion-assistant'),
                    __('Maintenance reports', 'jovion-assistant'),
                    __('Plugin/theme/core updates from chat', 'jovion-assistant'),
                    __('Plugin install / activate / deactivate', 'jovion-assistant'),
                    __('Theme list, update & switch', 'jovion-assistant'),
                    __('Read-only file & ACF field inspection', 'jovion-assistant'),
                    __('Persistent memory — remembers your site & preferences', 'jovion-assistant'),
                    __('Activity trail with one-click undo of plugin and theme switches', 'jovion-assistant'),
                    __('Restore points before plugin and theme switches', 'jovion-assistant'),
                    __('Editable persona — set JOVION\'s tone and scope', 'jovion-assistant'),
                ],
            ],
            'pro' => [
                'label'       => __('JOVION PRO', 'jovion-assistant'),
                'sites_label' => __('1 site', 'jovion-assistant'),
                'description' => __('A separate plugin that adds content creation and power tools.', 'jovion-assistant'),
                'buy_url'     => 'https://jovionwp.com/jovion-checkout-pro/',
                'features'    => [
                    __('Create / update / delete posts and pages from chat', 'jovion-assistant'),
                    __('Blog-post automation with AI-generated featured images', 'jovion-assistant'),
                    __('Create categories and tags', 'jovion-assistant'),
                    __('Royalty-free image search (Openverse) + AI image generation', 'jovion-assistant'),
                    __('Image toolkit — import, alt text, analysis & unused-image cleanup', 'jovion-assistant'),
                    __('SEO Sweep with auto-fix, AI meta descriptions & robots meta', 'jovion-assistant'),
                    __('More Copilot actions — continue writing, meta descriptions, slugs', 'jovion-assistant'),
                    __('Playground run history', 'jovion-assistant'),
                    __('Elementor & Bricks builder suites', 'jovion-assistant'),
                    __('Design System — brand tokens the AI follows', 'jovion-assistant'),
                    __('WooCommerce & ACF tools', 'jovion-assistant'),
                    __('Knowledge Base (RAG) & Assistants', 'jovion-assistant'),
                    __('Chat Bot additions — on every page without a shortcode, avatar, colours, custom CSS & position', 'jovion-assistant'),
                    __('MCP connections for external AI clients', 'jovion-assistant'),
                    __('Full file management — write, edit, delete & plugin removal', 'jovion-assistant'),
                    __('Updates + email support while active', 'jovion-assistant'),
                ],
            ],
            'agency' => [
                'label'       => __('JOVION AGENCY', 'jovion-assistant'),
                'sites_label' => __('3 sites', 'jovion-assistant'),
                'description' => __('Everything in Pro plus the multi-site Hub for client work.', 'jovion-assistant'),
                'buy_url'     => 'https://jovionwp.com/jovion-checkout-agency/',
                'features'    => [
                    __('Everything in Pro', 'jovion-assistant'),
                    __('3-site license', 'jovion-assistant'),
                    __('Multi-site Agency Hub — monitor client sites from one dashboard', 'jovion-assistant'),
                    __('Scheduled fleet audits with email / Telegram digests', 'jovion-assistant'),
                    __('AI Forms — conversational form builder', 'jovion-assistant'),
                    __('Client reports', 'jovion-assistant'),
                    __('REST API access', 'jovion-assistant'),
                    __('White-label Chat Bot — "Powered by JOVION" removed', 'jovion-assistant'),
                    __('Updates + email support while active', 'jovion-assistant'),
                ],
            ],
        ];
    }

    public static function render_plans() {
        Jovion_Assistant_Admin_Shell::render('jovion-assistant-license', function() {
            $current = Jovion_Assistant_Pro_Upsell::plan_id();
            $plans   = self::plan_catalog();

            // Add-ons render their own section at the top of this page.
            do_action('jovion_assistant_plans_page_top');
            ?>
            <div class="ja-section">
                <div class="ja-step-label"><?php esc_html_e('Plans', 'jovion-assistant'); ?></div>
                <h2 class="ja-section-title"><?php esc_html_e('What each plan includes', 'jovion-assistant'); ?></h2>
                <p class="ja-lede"><?php esc_html_e('Everything this plugin does is free and works without a key. JOVION Pro is a separate plugin that adds the features listed on its cards.', 'jovion-assistant'); ?></p>

                <div class="ja-tier-grid">
                    <?php foreach ($plans as $plan_id => $plan):
                        $is_current = ($plan_id === $current);
                        /* translators: %s: plan name, e.g. "JOVION PRO" */
                        $buy_label = sprintf(__('Get %s', 'jovion-assistant'), $plan['label']);
                    ?>
                        <div class="ja-tier ja-tier--<?php echo esc_attr(sanitize_html_class($plan_id)); ?> <?php echo $is_current ? 'is-current' : ''; ?>">
                            <?php if ($is_current): ?>
                                <span class="ja-tier__badge"><?php esc_html_e('Current', 'jovion-assistant'); ?></span>
                            <?php endif; ?>
                            <h3 class="ja-tier__name"><?php echo esc_html($plan['label']); ?></h3>
                            <p class="ja-tier__sites"><?php echo esc_html($plan['sites_label']); ?></p>
                            <p class="ja-tier__desc"><?php echo esc_html($plan['description']); ?></p>
                            <ul class="ja-tier__features">
                                <?php foreach ($plan['features'] as $feature): ?>
                                    <li><span><?php echo esc_html($feature); ?></span></li>
                                <?php endforeach; ?>
                            </ul>
                            <div class="ja-tier__actions">
                                <?php if ($is_current): ?>
                                    <span class="ja-tier__btn ja-tier__btn--current"><?php esc_html_e('Current', 'jovion-assistant'); ?></span>
                                <?php elseif ($plan['buy_url'] === ''): ?>
                                    <span class="ja-tier__btn ja-tier__btn--current" style="opacity:.55;"><?php esc_html_e('Included', 'jovion-assistant'); ?></span>
                                <?php else: ?>
                                    <a href="<?php echo esc_url($plan['buy_url']); ?>" class="ja-tier__btn ja-tier__btn--primary" target="_blank" rel="noopener noreferrer"><?php echo esc_html($buy_label); ?> →</a>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php
        });
    }

    public static function render_persona() {
        Jovion_Assistant_Admin_Shell::render('jovion-assistant-persona', function() {
            $settings   = get_option('jovion_assistant_settings', []);
            $saved      = $settings['persona'] ?? '';
            $current    = $saved !== '' ? $saved : Jovion_Assistant_Persona::get_default_persona();
            $is_default = $saved === '';
            ?>
            <div class="ja-step-label"><?php esc_html_e('Persona', 'jovion-assistant'); ?></div>
            <h2 class="ja-section-title"><?php esc_html_e('JOVION\'s personality', 'jovion-assistant'); ?></h2>
            <p class="ja-lede"><?php esc_html_e('This is the system prompt sent to your AI provider on every chat. It defines JOVION\'s identity, tone, scope, and safety conventions.', 'jovion-assistant'); ?></p>

            <?php if ($is_default): ?>
                <div class="ja-callout ja-callout--info"><?php esc_html_e('Currently using the default JOVION template. Edit and save to customize.', 'jovion-assistant'); ?></div>
            <?php else: ?>
                <div class="ja-callout ja-callout--success">✔ <?php esc_html_e('Custom persona saved and active.', 'jovion-assistant'); ?></div>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php settings_fields('jovion_assistant_settings_group'); ?>
                <textarea
                    name="jovion_assistant_settings[persona]"
                    rows="26"
                    class="ja-mono-input"
                    style="width:100%; max-width:900px; padding:14px; line-height:1.5;"
                    placeholder="<?php esc_attr_e('Leave blank to use the default JOVION template.', 'jovion-assistant'); ?>"
                ><?php echo esc_textarea($current); ?></textarea>
                <div class="ja-save-bar">
                    <?php submit_button(__('Save persona', 'jovion-assistant'), 'primary', 'submit', false); ?>
                    <button type="submit" name="jovion_assistant_settings[persona]" value=""
                            data-jovion-confirm="<?php echo esc_attr(__('Reset to the default JOVION template?', 'jovion-assistant')); ?>"
                            class="ja-btn-secondary">
                        <?php esc_html_e('Reset to default', 'jovion-assistant'); ?>
                    </button>
                </div>
            </form>
            <?php
            // M6.16: persistent memory lives with the persona — it's
            // part of "who the assistant is" on this site.
            Jovion_Assistant_Memory::render_admin_section();
        });
    }

    public static function render_display() {
        Jovion_Assistant_Admin_Shell::render('jovion-assistant-display', function() {
            $settings = get_option('jovion_assistant_settings', []);
            ?>
            <div class="ja-step-label"><?php esc_html_e('Display', 'jovion-assistant'); ?></div>
            <h2 class="ja-section-title"><?php esc_html_e('Where & how JOVION appears', 'jovion-assistant'); ?></h2>
            <p class="ja-lede"><?php esc_html_e('Control the chat bubble\'s visibility, theme, and position.', 'jovion-assistant'); ?></p>

            <form method="post" action="options.php">
                <?php settings_fields('jovion_assistant_settings_group'); ?>
                <input type="hidden" name="jovion_assistant_settings[_ja_owned_keys]" value="show_in_admin,show_on_frontend,admin_voice_enabled" />
                <table class="ja-form-table">
                    <tr>
                        <th><?php esc_html_e('Visibility', 'jovion-assistant'); ?></th>
                        <td>
                            <label style="display:block;margin-bottom:8px;">
                                <input type="checkbox" name="jovion_assistant_settings[show_in_admin]" value="1"
                                       <?php checked(!empty($settings['show_in_admin'])); ?> />
                                <?php esc_html_e('Show in WordPress admin (Dashboard, Posts, etc.)', 'jovion-assistant'); ?>
                            </label>
                            <label style="display:block;">
                                <input type="checkbox" name="jovion_assistant_settings[show_on_frontend]" value="1"
                                       <?php checked(!empty($settings['show_on_frontend'])); ?> />
                                <?php esc_html_e('Show on public site (visible only to logged-in admins)', 'jovion-assistant'); ?>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Theme', 'jovion-assistant'); ?></th>
                        <td>
                            <label style="margin-right:20px;">
                                <input type="radio" name="jovion_assistant_settings[theme]" value="light"
                                       <?php checked(($settings['theme'] ?? 'light'), 'light'); ?> />
                                <?php esc_html_e('Light', 'jovion-assistant'); ?>
                            </label>
                            <label>
                                <input type="radio" name="jovion_assistant_settings[theme]" value="dark"
                                       <?php checked(($settings['theme'] ?? 'light'), 'dark'); ?> />
                                <?php esc_html_e('Dark', 'jovion-assistant'); ?>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Position', 'jovion-assistant'); ?></th>
                        <td>
                            <label style="margin-right:20px;">
                                <input type="radio" name="jovion_assistant_settings[position]" value="bottom-right"
                                       <?php checked(($settings['position'] ?? 'bottom-right'), 'bottom-right'); ?> />
                                <?php esc_html_e('Bottom right', 'jovion-assistant'); ?>
                            </label>
                            <label style="margin-right:20px;">
                                <input type="radio" name="jovion_assistant_settings[position]" value="bottom-center"
                                       <?php checked(($settings['position'] ?? 'bottom-right'), 'bottom-center'); ?> />
                                <?php esc_html_e('Bottom center', 'jovion-assistant'); ?>
                            </label>
                            <label>
                                <input type="radio" name="jovion_assistant_settings[position]" value="bottom-left"
                                       <?php checked(($settings['position'] ?? 'bottom-right'), 'bottom-left'); ?> />
                                <?php esc_html_e('Bottom left', 'jovion-assistant'); ?>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Voice chat', 'jovion-assistant'); ?></th>
                        <td>
                            <label style="">
                                <input type="checkbox" name="jovion_assistant_settings[admin_voice_enabled]" value="1"
                                       <?php checked(!empty($settings['admin_voice_enabled'])); ?> />
                                <?php esc_html_e('Talk to JOVION: microphone input and spoken replies in the admin chat', 'jovion-assistant'); ?>
                            </label>
                            <label style="display:block; margin-top:12px; margin-left:22px;">
                                <?php esc_html_e('Spoken voice:', 'jovion-assistant'); ?>
                                <?php $jv_saved = isset($settings['admin_voice_name']) ? (string) $settings['admin_voice_name'] : ''; ?>
                                <select name="jovion_assistant_settings[admin_voice_name]" id="jovion-admin-voice-name" data-saved="<?php echo esc_attr($jv_saved); ?>">
                                    <option value="" <?php selected($jv_saved, ''); ?>><?php esc_html_e('Browser default', 'jovion-assistant'); ?></option>
                                    <?php if ($jv_saved !== ''): ?>
                                        <option value="<?php echo esc_attr($jv_saved); ?>" selected><?php echo esc_html($jv_saved); ?></option>
                                    <?php endif; ?>
                                </select>
                                <span style="display:block; font-size:12px; color:#666; margin-top:2px;">
                                    <?php esc_html_e('Lists the voices installed in your browser. The list fills in below once your browser loads them.', 'jovion-assistant'); ?>
                                </span>
                            </label>
                            <?php
                            /** Add-on voice settings, inside this form. */
                            do_action('jovion_assistant_voice_settings', $settings);
                            ?>
                        </td>
                    </tr>
                </table>

                <div class="ja-save-bar">
                    <?php submit_button(__('Save display settings', 'jovion-assistant'), 'primary', 'submit', false); ?>
                </div>
            </form>
            <?php
        });
    }

    public static function render_tools() {
        // Footer script, enqueued from the render: the footer has not printed
        // yet at this point, and this is the only screen that needs it.
        wp_enqueue_script(
            'jovion-tool-lab',
            JOVION_ASSISTANT_URL . 'assets/tool-lab.js',
            [],
            JOVION_ASSISTANT_VERSION,
            true
        );
        wp_localize_script('jovion-tool-lab', 'jovionToolLab', [
            // This plugin's own folder, for the list-directory test: always
            // there, and listing it changes nothing.
            'listPath'   => ltrim(str_replace(
                wp_normalize_path(ABSPATH),
                '',
                untrailingslashit(wp_normalize_path(JOVION_ASSISTANT_DIR))
            ), '/'),
            // A file that always exists, for the read-file test to target.
            // It used to read a scratch file that might not exist, so the test
            // could fail on a fresh install.
            'samplePath' => ltrim(str_replace(
                wp_normalize_path(ABSPATH),
                '',
                wp_normalize_path(JOVION_ASSISTANT_DIR . 'readme.txt')
            ), '/'),
            'endpoint'   => esc_url_raw(rest_url('jovion-assistant/v1/test-tool')),
            'nonce'      => wp_create_nonce('wp_rest'),
            'strings'    => [
                'passed'  => __('Passed', 'jovion-assistant'),
                'failed'  => __('Failed', 'jovion-assistant'),
                'details' => __('Details', 'jovion-assistant'),
                'promptPostId' => __('get-post: enter the ID of a post to retrieve. Default: 1.', 'jovion-assistant'),
                /* translators: %s: the browser's error message */
                'networkError' => __('Network error: %s', 'jovion-assistant'),
                /* translators: 1: number of tests that passed, 2: number that failed */
                'runSummary'   => __('%1$d passed, %2$d failed', 'jovion-assistant'),
            ],
        ]);

        /**
         * Add-ons register test arguments for the tools they contribute.
         *
         * The catalog filter below adds their rows; this is where the script
         * that knows how to exercise them is enqueued. Keeping the two
         * together is why free no longer carries argument payloads — including
         * a PHP snippet — for abilities it does not register.
         */
        do_action('jovion_assistant_tool_lab_enqueued');

        Jovion_Assistant_Admin_Shell::render('jovion-assistant-tools', function() {
            // Only tools the ability registry actually has are listed.
            $is_registered = static function ($tool_id) {
                return (bool) wp_get_ability($tool_id);
            };

            // Order matters: this is the order test-lab buttons appear on
            // the Tools tab, as a natural top-down test flow.
            $all_tools = [
                'jovion-assistant/discover-abilities' => [
                    'label' => __('Discover abilities', 'jovion-assistant'),
                    'desc'  => __('List every tool currently registered + environment notes. Used by the assistant to introspect what it can do.', 'jovion-assistant'),
                    'risk'  => 'safe',
                ],
                'jovion-assistant/list-directory' => [
                    'label' => __('List directory contents', 'jovion-assistant'),
                    'desc'  => __('Browse files and folders in your WordPress install.', 'jovion-assistant'),
                    'risk'  => 'safe',
                ],
                'jovion-assistant/read-file' => [
                    'label' => __('Read file', 'jovion-assistant'),
                    'desc'  => __('Read the contents of any file in your WordPress install.', 'jovion-assistant'),
                    'risk'  => 'safe',
                ],
                'jovion-assistant/list-plugins' => [
                    'label' => __('List plugins', 'jovion-assistant'),
                    'desc'  => __('Inventory of installed plugins with active state.', 'jovion-assistant'),
                    'risk'  => 'safe',
                ],
                'jovion-assistant/activate-plugin' => [
                    'label' => __('Activate plugin', 'jovion-assistant'),
                    'desc'  => __('Activate a plugin via WordPress\'s real API (runs activation hooks).', 'jovion-assistant'),
                    'risk'  => 'caution',
                    'live'  => true,
                ],
                'jovion-assistant/deactivate-plugin' => [
                    'label' => __('Deactivate plugin', 'jovion-assistant'),
                    'desc'  => __('Deactivate a plugin via WordPress\'s real API (runs deactivation hooks).', 'jovion-assistant'),
                    'risk'  => 'caution',
                    'live'  => true,
                ],
                'jovion-assistant/install-plugin' => [
                    'label' => __('Install plugin', 'jovion-assistant'),
                    'desc'  => __('Install a plugin from the WordPress.org repository by slug.', 'jovion-assistant'),
                    'risk'  => 'caution',
                    'live'  => true,
                ],
                'jovion-assistant/list-themes' => [
                    'label' => __('List themes', 'jovion-assistant'),
                    'desc'  => __('Inventory of installed themes with active stylesheet.', 'jovion-assistant'),
                    'risk'  => 'safe',
                ],
                'jovion-assistant/activate-theme' => [
                    'label' => __('Activate theme', 'jovion-assistant'),
                    'desc'  => __('Switch the active theme via switch_theme() with proper hook firing.', 'jovion-assistant'),
                    'risk'  => 'caution',
                    'live'  => true,
                ],
                'jovion-assistant/list-posts' => [
                    'label' => __('List posts', 'jovion-assistant'),
                    'desc'  => __('Inventory of posts (or pages, or any post type) with filters. Excerpt only — use get-post for full body.', 'jovion-assistant'),
                    'risk'  => 'safe',
                ],
                'jovion-assistant/get-post' => [
                    'label' => __('Get post', 'jovion-assistant'),
                    'desc'  => __('Returns the full content body and metadata of a single post.', 'jovion-assistant'),
                    'risk'  => 'safe',
                ],
                'jovion-assistant/list-categories' => [
                    'label' => __('List categories', 'jovion-assistant'),
                    'desc'  => __('Inventory of post categories with id, slug, parent, post count.', 'jovion-assistant'),
                    'risk'  => 'safe',
                ],
                'jovion-assistant/list-tags' => [
                    'label' => __('List tags', 'jovion-assistant'),
                    'desc'  => __('Inventory of post tags with id, slug, post count.', 'jovion-assistant'),
                    'risk'  => 'safe',
                ],
                'jovion-assistant/site-health' => [
                    'label' => __('Site Health', 'jovion-assistant'),
                    'desc'  => __('Read-only structured health report — PHP/WP versions, available updates, cron + REST status, sitemap/robots presence, debug log size.', 'jovion-assistant'),
                    'risk'  => 'safe',
                ],
            ];
            // An add-on contributes the entries for the tools it registers.
            $all_tools = (array) apply_filters('jovion_assistant_tool_lab_catalog', $all_tools);
            ?>
            <div class="ja-step-label"><?php esc_html_e('Tools', 'jovion-assistant'); ?></div>
            <h2 class="ja-section-title"><?php esc_html_e('What JOVION can do', 'jovion-assistant'); ?></h2>
            <p class="ja-lede">
                <?php esc_html_e('These are the actions JOVION can perform on your site.', 'jovion-assistant'); ?>
            </p>

            <div class="ja-callout ja-callout--info">
                <strong><?php esc_html_e('Safety:', 'jovion-assistant'); ?></strong>
                <?php esc_html_e('JOVION saves a restore point before switching plugins or themes, so those can be undone with one click from the Backups tab. Updates replace files and cannot be undone that way, so keep a regular full-site backup too — your hosting provider or a plugin like UpdraftPlus is a good fit.', 'jovion-assistant'); ?>
            </div>

            <!-- TEST LAB: lets the admin check each tool works without going through
                 the AI provider. Calls the abilities directly via REST. -->
            <div class="ja-section ja-test-lab" style="margin-top:24px; padding:18px; background:#fafafa; border:1px solid #e5e7eb; border-radius:6px;">
                <h3 style="margin:0 0 4px; font-size:15px; color:#111;">
                    <?php esc_html_e('Test lab', 'jovion-assistant'); ?>
                    <span style="font-family:var(--ja-mono); font-size:10px; color:#10b981; margin-left:8px; text-transform:uppercase; letter-spacing:0.08em;"><?php esc_html_e('Direct dispatch — bypasses the AI provider', 'jovion-assistant'); ?></span>
                </h3>
                <p class="ja-lede" style="margin:0 0 12px; font-size:13px;">
                    <?php esc_html_e('Tests run as the current admin and use the same Abilities API the assistant uses, so a pass here means the tool will work in chat too. Tools that change your live site — installing, activating or deactivating plugins, switching themes — have no Test button: ask JOVION in chat instead. Activating, deactivating and theme switches are recorded first so they can be undone; installs and updates cannot.', 'jovion-assistant'); ?>
                </p>
                <div class="ja-test-runall-bar">
                    <button type="button" id="ja-test-runall" class="button button-primary">
                        <?php esc_html_e('Run all tests', 'jovion-assistant'); ?>
                    </button>
                    <span id="ja-test-runall-status" class="ja-test-runall-status" hidden></span>
                    <span class="ja-test-runall-hint">
                        <?php esc_html_e('Runs every test that needs no input, in order. Get post asks for a post ID, so run it on its own.', 'jovion-assistant'); ?>
                    </span>
                </div>
                <div id="ja-test-output" style="display:none; margin-top:12px; max-height:340px; overflow:auto;"></div>
            </div>

            <?php foreach ($all_tools as $tool_id => $tool):
                if (!$is_registered($tool_id)) {
                    continue;
                }
                $risk_color = ['safe' => '#22c55e', 'caution' => '#f59e0b', 'danger' => '#ef4444'][$tool['risk'] ?? ''] ?? '#888';
                $risk_label = ['safe' => __('Safe', 'jovion-assistant'), 'caution' => __('Caution', 'jovion-assistant'), 'danger' => __('High-impact', 'jovion-assistant')][$tool['risk'] ?? ''] ?? __('Unknown', 'jovion-assistant');
                $short_id   = str_replace('jovion-assistant/', '', $tool_id);
            ?>
                <div class="ja-module-row" style="cursor:default;">
                    <div style="width:8px; height:8px; border-radius:50%; background:<?php echo esc_attr($risk_color); ?>; margin-top:8px; flex-shrink:0;"></div>
                    <div style="flex:1;">
                        <p class="ja-module-row__title">
                            <?php echo esc_html($tool['label']); ?>
                            <span style="font-family:var(--ja-mono); font-size:10px; color:<?php echo esc_attr($risk_color); ?>; margin-left:8px; text-transform:uppercase; letter-spacing:0.06em;">
                                <?php echo esc_html($risk_label); ?>
                            </span>
                        </p>
                        <p class="ja-module-row__desc"><?php echo esc_html($tool['desc']); ?></p>
                        <p style="font-family:var(--ja-mono); font-size:11px; color:#999; margin:4px 0 0;"><?php echo esc_html($tool_id); ?></p>
                    </div>
                    <?php if (!empty($tool['live'])): ?>
                        <?php // No Test button: this tool changes the live site, not the
                              // sandbox, and a browser prompt for a slug is no place to
                              // switch a theme or deactivate a plugin by mistake. ?>
                        <p class="ja-module-row__desc" style="margin:0; flex-shrink:0; align-self:center; max-width:220px; text-align:right;">
                            <?php esc_html_e('Makes a real change — ask JOVION in chat instead.', 'jovion-assistant'); ?>
                        </p>
                    <?php else: ?>
                        <button type="button"
                                class="button ja-test-btn"
                                data-tool="<?php echo esc_attr($short_id); ?>"
                                style="margin:0; flex-shrink:0; align-self:center;">
                            <?php esc_html_e('Test', 'jovion-assistant'); ?>
                        </button>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

            <?php
        });
    }

    // -------------------------------------------------------------------------
    // Backups tab — list, restore, delete, clear all, download.
    //
    // The engine (Jovion_Assistant_Backups) was added in M3 Pass 1 and runs
    // on every destructive op. Pass 2 (M3.08) is this admin UI.
    //
    // Actions are handled in three places:
    //   1. handle_backup_action()    — POST handler for restore/delete/clear
    //   2. handle_backup_download()  — admin_action handler for download
    //   3. render_backups()          — list view + per-row buttons
    //
    // All three are registered via add_action() in the bootstrap.
    // -------------------------------------------------------------------------

    // -------------------------------------------------------------------------
    // ACTIVITY (M6.30)
    //
    // The trail of everything JOVION has done, from both producers — the chat
    // agent and, on Pro, connected MCP clients. Rendered server-side rather
    // than fetched: this page IS the list, so shipping an empty shell that
    // then asks for its own content would only add a spinner.
    //
    // Revert posts back to this page rather than calling the REST route the
    // panel uses. A full page load after a restore is the honest thing here —
    // the restore may have changed the very page the admin is looking at.
    // -------------------------------------------------------------------------

    public static function render_activity() {
        Jovion_Assistant_Admin_Shell::render('jovion-assistant-activity', function() {
            if (!class_exists('Jovion_Assistant_Activity')) {
                echo '<div class="ja-section"><div class="ja-empty-state"><p>'
                    . esc_html__('The activity trail is unavailable on this install.', 'jovion-assistant')
                    . '</p></div></div>';
                return;
            }

            // phpcs:disable WordPress.Security.NonceVerification
            $jovion_notice = get_transient('jovion_activity_notice_' . get_current_user_id());
            if (is_array($jovion_notice) && !empty($jovion_notice['text'])) {
                delete_transient('jovion_activity_notice_' . get_current_user_id());
                $ntype = ($jovion_notice['type'] ?? '') === 'success' ? 'success' : 'error';
                echo '<div class="notice notice-' . esc_attr($ntype) . '"><p>'
                    . esc_html((string) $jovion_notice['text'])
                    . '</p></div>';
            }

            $per_page = 50;
            $page     = isset($_GET['apage']) ? max(1, absint(wp_unslash($_GET['apage']))) : 1;
            // phpcs:enable WordPress.Security.NonceVerification
            $offset   = ($page - 1) * $per_page;

            $rows  = Jovion_Assistant_Activity::recent($offset, $per_page);
            $total = Jovion_Assistant_Activity::count_all();
            $pages = $per_page > 0 ? (int) ceil($total / $per_page) : 1;
            ?>
            <div class="ja-section">
                <div class="ja-step-label"><?php esc_html_e('ACTIVITY_LOG', 'jovion-assistant'); ?></div>
                <h2 class="ja-section-title"><?php esc_html_e('Activity', 'jovion-assistant'); ?></h2>
                <p class="ja-lede">
                    <?php esc_html_e('Every tool JOVION has run, wherever it was asked from. Entries with a restore point can be undone here.', 'jovion-assistant'); ?>
                </p>
            </div>

            <?php
            // Add-ons put anything that needs the admin's decision here,
            // above the trail.
            do_action('jovion_assistant_activity_page_top');
            ?>

            <?php if (empty($rows)): ?>
                <div class="ja-section">
                    <div class="ja-empty-state">
                        <p><?php esc_html_e('Nothing yet. As soon as JOVION runs a tool, it will be listed here.', 'jovion-assistant'); ?></p>
                    </div>
                </div>
            <?php else: ?>
                <div class="ja-section ja-activity-scroll">
                    <table class="ja-backups-table ja-activity-table">
                        <?php // Fixed widths: without them the browser sizes every
                              // column from its content, and the two-line By and
                              // Result cells squeeze the columns either side of
                              // them until the whole row reads as one block. ?>
                        <colgroup>
                            <col class="ja-col-when">
                            <col>
                            <col class="ja-col-by">
                            <col class="ja-col-result">
                            <col class="ja-col-do">
                        </colgroup>
                        <thead>
                            <tr>
                                <th><?php esc_html_e('When', 'jovion-assistant'); ?></th>
                                <th><?php esc_html_e('Action', 'jovion-assistant'); ?></th>
                                <th><?php esc_html_e('By', 'jovion-assistant'); ?></th>
                                <th><?php esc_html_e('Result', 'jovion-assistant'); ?></th>
                                <th class="ja-col-actions"><?php esc_html_e('Actions', 'jovion-assistant'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td title="<?php echo esc_attr($row['ts']); ?>"><?php echo esc_html($row['ago']); ?></td>
                                <td>
                                    <?php // Neutral badge: the outcome already has its own
                                          // column, and colouring the tool name by result
                                          // says the same thing twice in two places. ?>
                                    <span class="ja-op-badge"><?php echo esc_html($row['label']); ?></span>
                                    <?php if ($row['summary'] !== ''): ?>
                                        <div class="ja-context"><?php echo esc_html($row['summary']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php echo esc_html($row['actor'] === 'mcp'
                                        ? __('AI client', 'jovion-assistant')
                                        : __('Chat', 'jovion-assistant')); ?>
                                    <?php if ($row['actor_label'] !== ''): ?>
                                        <div class="ja-context"><?php echo esc_html($row['actor_label']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php // Outcome and timing on one line: the timing is a
                                          // footnote to the outcome, not a second fact. ?>
                                    <span class="ja-result <?php echo $row['ok'] ? 'is-ok' : 'is-fail'; ?>">
                                        <?php echo $row['ok']
                                            ? esc_html__('OK', 'jovion-assistant')
                                            : esc_html__('Failed', 'jovion-assistant'); ?>
                                    </span><?php if ($row['duration_ms'] > 0): ?><span class="ja-dur"><?php echo esc_html($row['duration_ms'] . ' ms'); ?></span><?php endif; ?>
                                    <?php if (!$row['ok'] && $row['error'] !== ''): ?>
                                        <div class="ja-context"><?php echo esc_html($row['error']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="ja-col-actions">
                                    <?php if ($row['snapshot_id'] > 0): ?>
                                        <form method="post" action="" style="display:inline;"
                                              data-jovion-confirm="<?php echo esc_attr(
                                                  count($row['snapshot_ids']) > 1
                                                      ? sprintf(
                                                          /* translators: %d: number of changes this action made */
                                                          __('Undo all %d changes this action made?', 'jovion-assistant'),
                                                          count($row['snapshot_ids'])
                                                      )
                                                      : __('Restore the site state from before this action?', 'jovion-assistant')
                                              ); ?>">
                                            <?php wp_nonce_field('jovion_activity_action', 'jovion_activity_nonce'); ?>
                                            <input type="hidden" name="jovion_activity_action" value="revert" />
                                            <input type="hidden" name="activity_id" value="<?php echo esc_attr($row['id']); ?>" />
                                            <input type="hidden" name="snapshot_id" value="<?php echo esc_attr($row['snapshot_id']); ?>" />
                                            <button type="submit" class="ja-btn-secondary"><?php esc_html_e('Revert', 'jovion-assistant'); ?></button>
                                        </form>
                                    <?php elseif (!empty($row['snapshot_record_only'])): ?>
                                        <span class="ja-context"><?php esc_html_e('Version recorded; reinstall to roll back', 'jovion-assistant'); ?></span>
                                    <?php elseif (!empty($row['snapshot_expired'])): ?>
                                        <span class="ja-context"><?php esc_html_e('Restore point expired', 'jovion-assistant'); ?></span>
                                    <?php else: ?>
                                        <span class="ja-context">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($pages > 1): ?>
                    <div class="ja-section">
                        <?php
                        echo wp_kses_post(paginate_links([
                            'base'      => add_query_arg('apage', '%#%'),
                            'format'    => '',
                            'current'   => $page,
                            'total'     => $pages,
                            'prev_text' => __('&laquo; Newer', 'jovion-assistant'),
                            'next_text' => __('Older &raquo;', 'jovion-assistant'),
                        ]));
                        ?>
                    </div>
                <?php endif; ?>

                <div class="ja-section">
                    <form method="post" action="" data-jovion-confirm="<?php echo esc_attr(__('Clear the whole activity trail? Snapshots are NOT deleted — only this log.', 'jovion-assistant')); ?>">
                        <?php wp_nonce_field('jovion_activity_action', 'jovion_activity_nonce'); ?>
                        <input type="hidden" name="jovion_activity_action" value="clear_all" />
                        <button type="submit" class="ja-btn-secondary"><?php esc_html_e('Clear activity log', 'jovion-assistant'); ?></button>
                    </form>
                </div>
            <?php endif; ?>

            <?php
        });
    }

    /**
     * POST handler for the Activity tab (revert / clear). Registered
     * alongside the backups handler in the bootstrap.
     *
     * @since 1.0.0
     */
    public static function handle_activity_action() {
        if (!isset($_POST['jovion_activity_action'])) return;
        if (!current_user_can('manage_options')) return;
        if (!isset($_POST['jovion_activity_nonce'])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['jovion_activity_nonce'])), 'jovion_activity_action')) {
            return;
        }

        $action = sanitize_text_field(wp_unslash($_POST['jovion_activity_action']));

        $notice = '';
        $type   = 'error';

        if ($action === 'clear_all' && class_exists('Jovion_Assistant_Activity')) {
            Jovion_Assistant_Activity::clear_all();
        } elseif ($action === 'revert' && class_exists('Jovion_Assistant_Backups')) {
            // Revert undoes everything the action changed, not only the last
            // restore point it took; the row carries them all.
            //
            // M6.30.4: the result used to be thrown away. Revert either
            // worked or it didn't, and the admin saw the same page both
            // times — which is how a Revert that never worked at all went
            // unnoticed. Whatever the restore says, say it.
            $row_id = isset($_POST['activity_id']) ? absint(wp_unslash($_POST['activity_id'])) : 0;
            $ids    = ($row_id > 0 && class_exists('Jovion_Assistant_Activity'))
                ? Jovion_Assistant_Activity::snapshot_ids($row_id)
                : [];
            if (!$ids && isset($_POST['snapshot_id'])) {
                $ids = [absint(wp_unslash($_POST['snapshot_id']))];
            }
            $snapshot_id = $ids ? (int) $ids[0] : 0;
            if ($snapshot_id > 0) {
                $out    = Jovion_Assistant_Backups::restore_all($ids);
                $notice = (string) ($out['message'] ?? '');
                $type   = !empty($out['success']) ? 'success' : 'error';
                if ($notice === '') {
                    $notice = !empty($out['success'])
                        ? __('Reverted.', 'jovion-assistant')
                        : __('Revert failed, and gave no reason.', 'jovion-assistant');
                }
            }
        } else {
            // Actions an add-on put on this screen. The nonce and capability
            // were checked above; the add-on returns a notice, or null.
            $handled = apply_filters('jovion_assistant_activity_action', null, $action);
            if (is_array($handled) && !empty($handled['text'])) {
                $notice = (string) $handled['text'];
                $type   = ($handled['type'] ?? '') === 'success' ? 'success' : 'error';
            }
        }

        // The outcome travels in a short-lived per-user transient, not the
        // URL, so the notice can only ever show what this handler wrote.
        if ($notice !== '') {
            set_transient('jovion_activity_notice_' . get_current_user_id(), [
                'text' => $notice,
                'type' => $type === 'success' ? 'success' : 'error',
            ], 60);
        }
        wp_safe_redirect(add_query_arg('page', 'jovion-assistant-activity', admin_url('admin.php')));
        exit;
    }

    public static function render_backups() {
        Jovion_Assistant_Admin_Shell::render('jovion-assistant-backups', function() {
            $snapshots = Jovion_Assistant_Backups::list_snapshots();
            $cap       = Jovion_Assistant_Backups::current_cap();
            $count     = count($snapshots);
            ?>
            <div class="ja-section">
                <div class="ja-step-label"><?php esc_html_e('SNAPSHOT_LOG', 'jovion-assistant'); ?></div>
                <h2 class="ja-section-title"><?php esc_html_e('Backups', 'jovion-assistant'); ?></h2>
                <p class="ja-lede">
                    <?php
                    printf(
                        /* translators: %1$d: snapshots stored, %2$d: snapshots kept */
                        esc_html__('Restore points and version records JOVION saved before changing the site. %1$d of %2$d kept (oldest removed first).', 'jovion-assistant'),
                        (int) $count,
                        (int) $cap
                    );
                    ?>
                </p>
            </div>

            <?php if ($count === 0): ?>
                <div class="ja-section">
                    <div class="ja-empty-state">
                        <p><?php esc_html_e('No snapshots yet. As soon as JOVION performs an action that changes this site, a snapshot of the previous state is recorded here so you can undo it.', 'jovion-assistant'); ?></p>
                    </div>
                </div>
            <?php else: ?>
                <div class="ja-section">
                    <table class="ja-backups-table">
                        <thead>
                            <tr>
                                <th><?php esc_html_e('When', 'jovion-assistant'); ?></th>
                                <th><?php esc_html_e('Operation', 'jovion-assistant'); ?></th>
                                <th><?php esc_html_e('Target', 'jovion-assistant'); ?></th>
                                <th><?php esc_html_e('Size', 'jovion-assistant'); ?></th>
                                <th class="ja-col-actions"><?php esc_html_e('Actions', 'jovion-assistant'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($snapshots as $row): ?>
                                <?php self::render_backup_row($row); ?>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="ja-section">
                    <form method="post" action="" data-jovion-confirm="<?php echo esc_attr(__('Permanently delete ALL snapshots? This cannot be undone.', 'jovion-assistant')); ?>">
                        <?php wp_nonce_field('jovion_backup_action', 'jovion_backup_nonce'); ?>
                        <input type="hidden" name="jovion_backup_action" value="clear_all" />
                        <button type="submit" class="ja-btn-secondary">
                            <?php esc_html_e('Clear all snapshots', 'jovion-assistant'); ?>
                        </button>
                    </form>
                </div>
            <?php endif; ?>

            <?php
        });
    }

    /**
     * Render a single row of the backups list. Split out because it's the
     * fiddliest bit — op badge color, payload-kind handling, and the
     * three action forms (download / restore / delete).
     */
    private static function render_backup_row(array $row) {
        $id      = (int) $row['id'];
        $when    = self::format_when($row['created_at']);
        $op      = (string) $row['op_type'];
        $target  = (string) $row['target'];
        $context = (string) ($row['context'] ?? '');
        $kind    = (string) ($row['payload_kind'] ?? 'file');
        $bytes   = (int)    ($row['payload_bytes'] ?? 0);

        $badge_class = self::op_badge_class($op);
        $is_truncated = ($kind === 'truncated');
        // An add-on that records its own kinds of snapshot says which of them
        // can be restored, and may attach a note explaining why not.
        $record_only = in_array($op, Jovion_Assistant_Backups::RECORD_ONLY_OPS, true);
        $restorable  = (bool) apply_filters('jovion_assistant_snapshot_restorable', !$record_only, $row);
        $note        = (string) apply_filters('jovion_assistant_snapshot_note', $record_only
            ? __('Records which version was running before the update. Updates replace files, so roll back by reinstalling that version.', 'jovion-assistant')
            : '', $row);

        // Restore is disabled for truncated payloads (over the 8MB cap, no
        // payload to restore) and for anything an add-on marks unrestorable.
        $can_restore = !$is_truncated && $restorable;

        // Download serves the raw bytes (or JSON manifest). Disabled for
        // truncated since there's nothing to download.
        $can_download = !$is_truncated;
        ?>
        <tr>
            <td><?php echo esc_html($when); ?></td>
            <td>
                <span class="ja-op-badge <?php echo esc_attr($badge_class); ?>">
                    <?php echo esc_html(str_replace('_', ' ', $op)); ?>
                </span>
            </td>
            <td>
                <div class="ja-target"><?php echo esc_html($target); ?></div>
                <?php if ($context !== ''): ?>
                    <div class="ja-context"><?php echo esc_html($context); ?></div>
                <?php endif; ?>
                <?php if ($is_truncated): ?>
                    <div class="ja-truncated-note"><?php esc_html_e('Snapshot exceeded the 8 MB cap; payload was not stored. This is a marker only — restore is unavailable.', 'jovion-assistant'); ?></div>
                <?php elseif ($note !== ''): ?>
                    <div class="ja-truncated-note"><?php echo esc_html($note); ?></div>
                <?php endif; ?>
            </td>
            <td><?php echo esc_html(size_format($bytes) ?: '0 B'); ?></td>
            <td class="ja-col-actions">
                <span class="ja-row-actions">
                    <?php if ($can_download): ?>
                        <a href="<?php echo esc_url(self::backup_download_url($id)); ?>"
                           class="button"
                           title="<?php esc_attr_e('Download the captured payload', 'jovion-assistant'); ?>">
                            <?php esc_html_e('Download', 'jovion-assistant'); ?>
                        </a>
                    <?php endif; ?>
                    <?php if ($can_restore): ?>
                        <form method="post" action=""
                              data-jovion-confirm="<?php echo esc_attr(__('Restore this snapshot? It will overwrite the current state.', 'jovion-assistant')); ?>">
                            <?php wp_nonce_field('jovion_backup_action', 'jovion_backup_nonce'); ?>
                            <input type="hidden" name="jovion_backup_action" value="restore" />
                            <input type="hidden" name="snapshot_id" value="<?php echo esc_attr($id); ?>" />
                            <button type="submit" class="button button-primary">
                                <?php esc_html_e('Restore', 'jovion-assistant'); ?>
                            </button>
                        </form>
                    <?php endif; ?>
                    <form method="post" action=""
                          data-jovion-confirm="<?php echo esc_attr(__('Delete this snapshot? It will no longer be available for restore.', 'jovion-assistant')); ?>">
                        <?php wp_nonce_field('jovion_backup_action', 'jovion_backup_nonce'); ?>
                        <input type="hidden" name="jovion_backup_action" value="delete" />
                        <input type="hidden" name="snapshot_id" value="<?php echo esc_attr($id); ?>" />
                        <button type="submit" class="button"><?php esc_html_e('Delete', 'jovion-assistant'); ?></button>
                    </form>
                </span>
            </td>
        </tr>
        <?php
    }

    /** Badge colour class for an op type; add-ons map their own op types. */
    private static function op_badge_class(string $op): string {
        $class = (string) apply_filters('jovion_assistant_snapshot_badge_class', 'ja-op-default', $op);
        return sanitize_html_class($class, 'ja-op-default');
    }

    /**
     * "2 minutes ago", "Today 2:14pm", "Yesterday 9:00am", etc. WP ships
     * `human_time_diff` for the relative bits.
     */
    private static function format_when(string $sql_datetime): string {
        $ts = strtotime($sql_datetime . ' UTC');
        if (!$ts) return $sql_datetime;
        $now    = time();
        $diff   = $now - $ts;
        if ($diff < 0)        $diff = 0;
        if ($diff < 90)       return __('Just now', 'jovion-assistant');
        if ($diff < HOUR_IN_SECONDS) {
            /* translators: %s: human-readable time difference */
            return sprintf(__('%s ago', 'jovion-assistant'), human_time_diff($ts, $now));
        }
        // Older than an hour: show local datetime in WP's preferred format.
        return wp_date(get_option('date_format') . ' ' . get_option('time_format'), $ts);
    }

    private static function backup_download_url(int $id): string {
        return wp_nonce_url(
            add_query_arg(
                ['action' => 'jovion_backup_download', 'snapshot_id' => $id],
                admin_url('admin.php')
            ),
            'jovion_backup_download_' . $id,
            'jovion_backup_nonce'
        );
    }

    /**
     * POST handler for restore / delete / clear_all. Wired in via
     * `add_action('admin_init', ...)` in the bootstrap. Sets the
     * jovion_settings_toast transient on success and redirects back to
     * the Backups tab.
     */
    public static function handle_backup_action() {
        if (!isset($_POST['jovion_backup_action'])) return;
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Insufficient permissions.', 'jovion-assistant'));
        }
        check_admin_referer('jovion_backup_action', 'jovion_backup_nonce');

        $action = sanitize_key(wp_unslash((string) $_POST['jovion_backup_action']));
        $id     = isset($_POST['snapshot_id']) ? absint(wp_unslash($_POST['snapshot_id'])) : 0;
        $msg    = '';

        switch ($action) {
            case 'restore':
                if ($id <= 0) {
                    $msg = __('No snapshot selected.', 'jovion-assistant');
                    break;
                }
                $result = Jovion_Assistant_Backups::restore($id);
                $msg    = (string) ($result['message'] ?? '');
                break;

            case 'delete':
                if ($id <= 0) break;
                Jovion_Assistant_Backups::delete_snapshot($id);
                $msg = __('Snapshot deleted', 'jovion-assistant');
                break;

            case 'clear_all':
                $removed = Jovion_Assistant_Backups::clear_all();
                $msg = sprintf(
                    /* translators: %d: number of snapshots cleared */
                    _n('%d snapshot cleared', '%d snapshots cleared', $removed, 'jovion-assistant'),
                    $removed
                );
                break;

            default:
                return;
        }

        if ($msg !== '') {
            set_transient('jovion_settings_toast', $msg, 30);
        }
        wp_safe_redirect(add_query_arg('page', 'jovion-assistant-backups', admin_url('admin.php')));
        exit;
    }

    /**
     * Download a snapshot's raw payload. Wired via
     * `add_action('admin_action_jovion_backup_download', ...)`.
     *
     * Filename is the snapshot id + the original target's basename so the
     * admin can tell which file went with which restore.
     */
    public static function handle_backup_download() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Insufficient permissions.', 'jovion-assistant'));
        }
        $id = isset($_GET['snapshot_id']) ? absint(wp_unslash($_GET['snapshot_id'])) : 0;
        if ($id <= 0) {
            wp_die(esc_html__('No snapshot selected.', 'jovion-assistant'));
        }
        check_admin_referer('jovion_backup_download_' . $id, 'jovion_backup_nonce');

        $row = Jovion_Assistant_Backups::get_snapshot($id);
        if (!$row) {
            wp_die(esc_html__('Snapshot not found.', 'jovion-assistant'));
        }

        $payload = Jovion_Assistant_Backups::decode_payload($row);
        if ($payload === null) {
            wp_die(esc_html__('Snapshot has no downloadable payload (truncated or absence marker).', 'jovion-assistant'));
        }

        $base = basename((string) $row['target']);
        if ($base === '' || $base === '.' || $base === '/') {
            $base = 'snapshot';
        }
        // For JSON-kind payloads give the file a .json extension so the
        // admin's editor opens it sensibly; add-ons name the extension for
        // payload kinds of their own. Otherwise pass through.
        $kind     = (string) ($row['payload_kind'] ?? 'file');
        $filename = sprintf('jovion-snapshot-%d-%s', $id, $base);
        $ext      = (string) apply_filters('jovion_assistant_snapshot_download_ext', $kind === 'json' ? 'json' : '', $kind);
        $ext      = preg_replace('/[^a-z0-9]/', '', strtolower($ext));
        if ($ext !== '' && !str_ends_with($filename, '.' . $ext)) {
            $filename .= '.' . $ext;
        }

        nocache_headers();
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($filename) . '"');
        header('Content-Length: ' . strlen($payload));
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw file download (octet-stream attachment); escaping would corrupt the payload.
        echo $payload;
        exit;
    }
}
