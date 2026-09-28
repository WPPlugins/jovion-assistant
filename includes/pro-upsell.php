<?php
/**
 * JOVION Pro upsell surfaces.
 *
 * Three places, one message: a dismissible welcome notice, a "Get Pro" entry
 * in the JOVION menu and on the Plugins row, and a card the admin pages can
 * drop in wherever it fits.
 *
 * WHY THE COPY IS GENERATED AND NOT WRITTEN
 *     A generic "upgrade for more features" banner is wallpaper — people
 *     stop seeing it by the second page load. So the blurb names the plugins
 *     this site is *actually running* that Pro has dedicated tools for:
 *     someone on Elementor and WooCommerce reads "for the tools you're
 *     already running (Elementor, WooCommerce)", which is a specific claim
 *     they can check, not a pitch.
 *
 *     The catalog below is therefore a promise. Every entry must correspond
 *     to real Pro functionality — Elementor and Bricks have builder
 *     adapters, ACF has field tools, WooCommerce has store tools, the SEO
 *     plugins have the bulk sweep. Adding a plugin here that Pro does not
 *     genuinely support turns an honest line into a false one.
 *
 * THE SELLING STOPS THE MOMENT PRO IS ON DISK. The menu entry, the plugins-row
 * link and the card all check `pro_installed()`, not `pro_is_active()` —
 * offering to sell something already sitting in wp-content is worse than
 * saying nothing.
 *
 * THE NOTICE THEN CHANGES JOB (M6.29.35). Pro earns its keep only when it is
 * both activated and licensed, and a customer who has paid and downloaded is
 * the last person who should be left with it inert — they will reasonably
 * assume it is working. So once installed the notice stops pitching and starts
 * naming whichever half is missing, and only goes quiet when both are true.
 *
 * PHP 7.4-safe throughout — this file loads on every admin request.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

final class Jovion_Assistant_Pro_Upsell {

    /** Where "Discover more" goes. */
    const PRO_URL = 'https://jovionwp.com/pricing/';

    /** User-meta prefix recording a dismissal. Per user, not per site. */
    const DISMISS_PREFIX = 'jovion_pro_dismissed_';

    /** Key of the one notice this file currently shows. */
    const WELCOME_KEY = 'welcome';

    public static function boot(): void {
        add_action('admin_menu', [__CLASS__, 'add_menu_entry'], 99);
        add_action('admin_notices', [__CLASS__, 'render_welcome_notice']);
        add_action('admin_init', [__CLASS__, 'handle_dismiss']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_assets']);
        add_filter(
            'plugin_action_links_' . plugin_basename(JOVION_ASSISTANT_FILE),
            [__CLASS__, 'add_plugin_row_link']
        );
    }

    /**
     * Pro's main file, as WordPress knows it — or '' when it is not installed.
     *
     * Matched on the file name, not the folder. The folder is whatever the
     * downloaded zip happened to unpack to, and a Pro zip has shipped with a
     * different folder name before now; the main file has never changed.
     */
    const PRO_MAIN_FILE = 'jovion-assistant-pro.php';

    public static function pro_plugin_file(): string {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        foreach (array_keys(get_plugins()) as $file) {
            if (basename((string) $file) === self::PRO_MAIN_FILE) {
                return (string) $file;
            }
        }
        return '';
    }

    /** Present on disk, whether or not it is switched on. */
    public static function pro_installed(): bool {
        return self::pro_plugin_file() !== '';
    }

    /** True when the Pro plugin is running, whatever its license says. */
    public static function pro_is_active(): bool {
        return defined('JOVION_ASSISTANT_PRO_VERSION');
    }

    /**
     * Whether Pro reports itself ready to work. This plugin never checks a
     * licence; Pro answers through the filter, so the notice below can tell
     * a customer which step is still missing.
     */
    public static function pro_licensed(): bool {
        return (bool) apply_filters('jovion_assistant_pro_licensed', false);
    }

    /**
     * The plan this site is on, for labels only. 'free' unless an add-on
     * reports otherwise ('pro' or 'agency'). Nothing is enabled or disabled
     * by this value.
     */
    public static function plan_id(): string {
        $plan = sanitize_key((string) apply_filters('jovion_assistant_current_plan', 'free'));
        return in_array($plan, ['free', 'pro', 'agency'], true) ? $plan : 'free';
    }

    public static function plan_label(): string {
        $labels = [
            'free'   => __('Free', 'jovion-assistant'),
            'pro'    => __('JOVION PRO', 'jovion-assistant'),
            'agency' => __('JOVION AGENCY', 'jovion-assistant'),
        ];
        return $labels[self::plan_id()];
    }

    /**
     * Upgrade links for the chat footer and sidebar: one "Get JOVION Pro"
     * link while Pro is not installed, none once it is — Pro then supplies
     * its own through the filter.
     *
     * @return array<int, array{label:string, url:string, primary:bool}>
     */
    public static function upgrade_links(): array {
        $links = self::pro_installed() ? [] : [[
            'label'   => __('Get JOVION Pro', 'jovion-assistant'),
            'url'     => admin_url('admin.php?page=jovion-assistant-license'),
            'primary' => true,
        ]];
        $links = apply_filters('jovion_assistant_upgrade_links', $links);
        $out = [];
        foreach ((array) $links as $l) {
            if (!is_array($l) || empty($l['label']) || empty($l['url'])) continue;
            $out[] = [
                'label'   => (string) $l['label'],
                'url'     => (string) $l['url'],
                'primary' => !empty($l['primary']),
            ];
        }
        return $out;
    }

    private static function can_manage(): bool {
        return current_user_can('manage_options');
    }

    /** Campaign-tagged Pro URL, so we can tell which surface actually works. */
    public static function pro_url(string $medium): string {
        return add_query_arg(
            ['utm_source' => 'plugin', 'utm_medium' => $medium, 'utm_campaign' => 'jovion_pro'],
            self::PRO_URL
        );
    }

    // ---------------------------------------------------------------------
    // What this site is running
    // ---------------------------------------------------------------------

    /**
     * Third-party plugins JOVION Pro ships dedicated tooling for.
     *
     * Detection is by symbol, not by plugin file: `is_plugin_active()` needs
     * an admin include and reports a plugin active while it is still
     * bootstrapping. A defined constant or a loaded class means the thing is
     * genuinely there and Pro's adapter would find it.
     *
     * @return array[] Each: label, group, and one of constant/class/function.
     */
    public static function catalog(): array {
        return [
            // Page builders — Pro reads and writes their layouts directly.
            ['label' => 'Elementor',               'group' => 'builder', 'constant' => 'ELEMENTOR_VERSION'],
            ['label' => 'Bricks Builder',          'group' => 'builder', 'constant' => 'BRICKS_VERSION'],

            // Content modelling.
            ['label' => 'Advanced Custom Fields',  'group' => 'fields',  'function' => 'acf_import_field_group'],

            // Store.
            ['label' => 'WooCommerce',             'group' => 'store',   'class'    => 'WooCommerce'],

            // SEO — the bulk sweep writes through whichever of these is installed.
            ['label' => 'Yoast SEO',               'group' => 'seo',     'constant' => 'WPSEO_VERSION'],
            ['label' => 'Rank Math SEO',           'group' => 'seo',     'constant' => 'RANK_MATH_VERSION'],
            ['label' => 'All in One SEO',          'group' => 'seo',     'function' => 'aioseo'],
            ['label' => 'SEOPress',                'group' => 'seo',     'constant' => 'SEOPRESS_VERSION'],
            ['label' => 'The SEO Framework',       'group' => 'seo',     'function' => 'tsf'],
        ];
    }

    /** @param array $entry */
    private static function is_active(array $entry): bool {
        if (!empty($entry['constant']) && defined($entry['constant'])) return true;
        if (!empty($entry['class']) && class_exists($entry['class'])) return true;
        if (!empty($entry['function']) && function_exists($entry['function'])) return true;
        return false;
    }

    /**
     * Labels of catalog entries present on this site, in catalog order.
     *
     * @return string[]
     */
    public static function active_integrations(): array {
        $found = [];
        foreach (self::catalog() as $entry) {
            if (self::is_active($entry)) $found[] = $entry['label'];
        }
        return $found;
    }

    /**
     * The one-line pitch.
     *
     * Named integrations when we found some — that is the version worth
     * reading. The fallback is deliberately category-level rather than a
     * list of every plugin in the catalog: on a bare site, reeling off nine
     * plugin names nobody has installed reads as spam.
     */
    public static function blurb(): string {
        $active = self::active_integrations();

        if (empty($active)) {
            return __('JOVION Pro adds page-builder editing, bulk SEO sweeps, WooCommerce and custom-field tools, multi-site management, and MCP — so desktop AI apps can run this site directly.', 'jovion-assistant');
        }

        // Three names is where a sentence stops being informative and starts
        // being a list, so the rest are counted instead of named.
        $shown = array_slice($active, 0, 3);
        $extra = count($active) - count($shown);
        $names = wp_sprintf('%l', $shown);
        if ($extra > 0) {
            $names = sprintf(
                /* translators: 1: comma-separated plugin names, 2: how many more were found */
                _n('%1$s and %2$d more', '%1$s and %2$d more', $extra, 'jovion-assistant'),
                $names,
                $extra
            );
        }

        return sprintf(
            /* translators: %s: the plugins detected on this site, e.g. "Elementor, WooCommerce and Rank Math SEO" */
            __('JOVION Pro adds dedicated tools for what you\'re already running (%s), plus multi-site management and MCP — so desktop AI apps can run this site directly.', 'jovion-assistant'),
            $names
        );
    }

    // ---------------------------------------------------------------------
    // Menu and plugin row
    // ---------------------------------------------------------------------

    /**
     * A "Get Pro" entry at the bottom of the JOVION menu.
     *
     * Written straight into $submenu because add_submenu_page() only accepts
     * an internal slug, and this one leaves the site.
     */
    public static function add_menu_entry(): void {
        // Installed, not merely active: offering to sell something already
        // sitting on disk is worse than saying nothing.
        if (self::pro_installed() || !self::can_manage()) return;

        global $submenu;
        if (!isset($submenu['jovion-assistant']) || !is_array($submenu['jovion-assistant'])) return;

        $submenu['jovion-assistant'][] = [
            '<span style="color:#CA8459;font-weight:600;">' . esc_html__('Get Pro', 'jovion-assistant') . '</span>',
            'manage_options',
            esc_url(self::pro_url('submenu')),
        ];

    }

    /** @param array $links */
    /**
     * The "Upgrade" link on the Plugins screen, after Deactivate.
     *
     * Appended rather than prepended so it lands at the end of the row, where
     * the convention puts an upsell — WordPress itself supplies Settings and
     * Deactivate ahead of it. Red to match the Upgrade tab inside the plugin,
     * and hidden entirely once the Pro plugin is present: someone who already
     * owns it should not be told to buy it.
     */
    /**
     * The script behind this file's two global surfaces.
     *
     * Registered on every admin screen because both appear outside JOVION's
     * own pages, where the jovion-assistant-admin handle is not enqueued — and
     * skipped entirely once Pro is installed, since every surface here is
     * hidden then anyway.
     */
    public static function enqueue_assets(): void {
        if (self::pro_installed()) {
            return;
        }
        wp_enqueue_script(
            'jovion-upsell',
            JOVION_ASSISTANT_URL . 'assets/upsell.js',
            [],
            JOVION_ASSISTANT_VERSION,
            true
        );
    }

    public static function add_plugin_row_link($links): array {
        if (!is_array($links)) $links = [];
        if (self::pro_installed()) return $links;

        $links[] = '<a href="' . esc_url(self::pro_url('plugins_row')) . '" target="_blank" rel="noopener" style="color:#d63638;font-weight:600;">'
            . esc_html__('Upgrade', 'jovion-assistant') . '</a>';
        return $links;
    }

    // ---------------------------------------------------------------------
    // Welcome notice
    // ---------------------------------------------------------------------

    /**
     * Record a dismissal.
     *
     * A GET rather than admin-ajax because the notice fires it with fetch()
     * from markup that is already on screen; there is nothing to protect
     * beyond "this is the logged-in admin", which the capability check is.
     * The nonce guards against a third-party page silently dismissing it.
     */
    public static function handle_dismiss(): void {
        if (empty($_GET['jovion_pro_dismiss'])) return;
        if (!self::can_manage()) return;
        if (!isset($_GET['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'jovion_pro_dismiss')) return;

        $key = sanitize_key(wp_unslash($_GET['jovion_pro_dismiss']));
        if ($key === '') return;

        update_user_meta(get_current_user_id(), self::DISMISS_PREFIX . $key, 1);
        wp_die('', '', ['response' => 200]);
    }

    private static function is_dismissed(string $key): bool {
        return (bool) get_user_meta(get_current_user_id(), self::DISMISS_PREFIX . $key, true);
    }

    /**
     * Which screens the notice may appear on.
     *
     * The dashboard and the Plugins page, because that is where someone
     * looking at their site's tooling actually is, plus JOVION's own pages.
     * Nowhere else: a plugin that puts its promotion on every screen in
     * wp-admin is a plugin people uninstall.
     */
    private static function on_allowed_screen(): bool {
        if (!function_exists('get_current_screen')) return false;
        $screen = get_current_screen();
        if (!$screen) return false;

        $id = (string) $screen->id;
        if ($id === 'dashboard' || $id === 'plugins' || $id === 'plugins-network') return true;
        return strpos($id, 'jovion-assistant') !== false;
    }

    /**
     * One notice, three situations.
     *
     * Pro only does its job when it is BOTH activated and licensed, and a
     * customer who has paid and downloaded is the last person who should be
     * left with it sitting inert — they will reasonably assume it is working.
     * So the moment Pro is on disk this stops selling and starts helping,
     * naming whichever half is missing.
     *
     * The two "you already own this" states are deliberately not dismissible:
     * dismissing would leave paid software switched off with nothing left to
     * say so. The sales pitch, which nobody owes us their attention for, keeps
     * its dismiss button.
     */
    public static function render_welcome_notice(): void {
        if (!self::can_manage()) return;
        if (!self::on_allowed_screen()) return;

        $installed = self::pro_installed();
        $active    = self::pro_is_active();
        $licensed  = self::pro_licensed();

        // Both satisfied — nothing left to say.
        if ($active && $licensed) return;

        if (!$installed) {
            if (self::is_dismissed(self::WELCOME_KEY)) return;
            $dismiss  = wp_nonce_url(
                add_query_arg('jovion_pro_dismiss', self::WELCOME_KEY, admin_url()),
                'jovion_pro_dismiss'
            );
            $classes  = 'notice notice-info is-dismissible jovion-pro-notice';
            $headline = __('JOVION Pro is here.', 'jovion-assistant');
            $body     = self::blurb();
            $cta      = __('Discover more', 'jovion-assistant');
            $cta_url  = self::pro_url('welcome_notice');
            $external = true;
        } elseif (!$active) {
            $dismiss  = '';
            $classes  = 'notice notice-warning jovion-pro-notice';
            $headline = __('JOVION Pro is installed but not activated.', 'jovion-assistant');
            $body     = __('Please activate the JOVION Pro plugin and enter the licence key you received. Both are needed before its abilities appear.', 'jovion-assistant');
            $cta      = __('Activate JOVION Pro', 'jovion-assistant');
            $file     = self::pro_plugin_file();
            // A real one-click activation, nonced exactly as the Plugins screen
            // does it — rather than a link that only points near the job.
            $cta_url  = wp_nonce_url(
                admin_url('plugins.php?action=activate&plugin=' . urlencode($file)),
                'activate-plugin_' . $file
            );
            $external = false;
        } else {
            $dismiss  = '';
            $classes  = 'notice notice-warning jovion-pro-notice';
            $headline = __('JOVION Pro is active — enter your licence key.', 'jovion-assistant');
            $body     = __('JOVION Pro needs its licence key before its tools appear. Enter the key you received.', 'jovion-assistant');
            $cta      = __('Enter licence key', 'jovion-assistant');
            $cta_url  = admin_url('admin.php?page=jovion-assistant-license');
            $external = false;
        }

        $step = function ($done, $label) {
            return '<span style="display:inline-flex;align-items:center;gap:6px;margin-right:16px;font-size:13px;color:'
                . ($done ? '#1a7f37' : '#646970') . ';">'
                . '<span aria-hidden="true">' . ($done ? '&#10003;' : '&#9675;') . '</span>'
                . esc_html($label) . '</span>';
        };
        ?>
        <div class="<?php echo esc_attr($classes); ?>"
             <?php if ($dismiss !== ''): ?>data-dismiss-url="<?php echo esc_url($dismiss); ?>"<?php endif; ?>
             style="border-left-color:#CA8459;">
            <p style="font-size:14px;margin:11px 0 <?php echo $installed ? '6px' : '11px'; ?>;display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
                <span>
                    <strong><?php echo esc_html($headline); ?></strong>
                    <?php echo esc_html($body); ?>
                </span>
                <a href="<?php echo esc_url($cta_url); ?>"
                   <?php if ($external): ?>target="_blank" rel="noopener"<?php endif; ?>
                   class="button button-primary"
                   style="background:#CA8459;border-color:#b8734a;color:#fff;box-shadow:none;text-shadow:none;">
                    <?php echo esc_html($cta); ?>
                </a>
            </p>
            <?php if ($installed): ?>
                <?php /* The same two-tick readout the first-run notice uses, so
                         the state is visible rather than inferred from prose. */ ?>
                <p style="margin:0 0 11px;">
                    <?php
                    echo $step($active, __('Pro plugin activated', 'jovion-assistant'));   // phpcs:ignore WordPress.Security.EscapeOutput
                    echo $step($licensed, __('Licence key entered', 'jovion-assistant'));  // phpcs:ignore WordPress.Security.EscapeOutput
                    ?>
                </p>
            <?php endif; ?>
        </div>
        <?php
    }
}
