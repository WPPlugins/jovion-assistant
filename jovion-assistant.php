<?php
/**
 * Plugin Name: JOVION AI Assistant
 * Description: AI-powered admin assistant for WordPress. Works with Gemini, OpenAI, Anthropic Claude, Groq, or a fully local model via Ollama / LM Studio. Chat with JOVION to get help managing your site, content, SEO, and marketing.
 * Version:     1.0.11
 * Author:      JOVIONWP
 * Author URI:  https://jovionwp.com
 * License:     GPL-2.0+
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: jovion-assistant
 * Requires at least: 6.9
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) {
    exit;
}

// Plugin constants.
// Versioning is semver: MAJOR.MINOR.PATCH.
// JOVION_ASSISTANT_VERSION is also used by WP for cache-busting enqueued
// assets, so it must be unique per release — never ship two builds under
// one version, or browsers keep the old CSS and JS.
define('JOVION_ASSISTANT_VERSION', '1.0.11');
define('JOVION_ASSISTANT_FILE', __FILE__);
define('JOVION_ASSISTANT_DIR', plugin_dir_path(__FILE__));
define('JOVION_ASSISTANT_URL', plugin_dir_url(__FILE__));

// M6.29.7: JOVION targets PHP 7.4 (the build/lint floor), but PHP 8.0+ is
// recommended for performance and forward compatibility. On a 7.x host the
// plugin keeps working normally — we only surface a gentle, non-blocking
// advisory, scoped to JOVION's own admin screens so it never nags site-wide.
// 7.x-safe syntax throughout.
if (!function_exists('jovion_assistant_php_recommend_notice')) {
    function jovion_assistant_php_recommend_notice() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen && strpos((string) $screen->id, 'jovion-assistant') === false) {
            return; // only on JOVION pages
        }
        echo '<div class="notice notice-info"><p>'
            . esc_html(sprintf(
                /* translators: %s: current PHP version */
                __('JOVION runs on PHP %s. PHP 8.0 or newer is recommended for the best performance and compatibility.', 'jovion-assistant'),
                PHP_VERSION
            ))
            . '</p></div>';
    }
}
if (PHP_VERSION_ID < 80000) {
    add_action('admin_notices', 'jovion_assistant_php_recommend_notice');
}

// Load includes — order matters (license + usage referenced by chat handler & shell).
require_once JOVION_ASSISTANT_DIR . 'includes/usage.php';
require_once JOVION_ASSISTANT_DIR . 'includes/persona.php';
require_once JOVION_ASSISTANT_DIR . 'includes/backups.php';
require_once JOVION_ASSISTANT_DIR . 'includes/activity.php';                          // M6.30
require_once JOVION_ASSISTANT_DIR . 'includes/chats.php';
// M5.03: shared helper that forces WP to refresh update transients
// before our tools read them. Eliminates stale-update reports.
require_once JOVION_ASSISTANT_DIR . 'includes/updates-helper.php';
// M6.29.0: shared SEO-plugin compatibility layer. Single source of truth
// for detecting the active SEO plugin (Yoast/RankMath/AIOSEO/TSF/SEOPress)
// and reading/writing normalised SEO fields. Loaded at bootstrap so both
// Free audit tools and Pro write tools call the same code. Replaces the
// duplicated detect_seo_plugin() copies and fixes AIOSEO 4.x writes.
require_once JOVION_ASSISTANT_DIR . 'includes/seo/class-seo-compat.php';
// M6.00: integration contract for JOVION Pro and any future premium
// add-ons. Pro plugins call into Jovion_Assistant_Pro_Bridge to register
// themselves, check Free readiness, and discover extension points. The
// bridge is the ONLY stable surface Pro is allowed to call directly.
require_once JOVION_ASSISTANT_DIR . 'includes/pro-bridge.php';
// M6.29.30: Pro upsell surfaces (welcome notice, menu entry, plugins-row link,
// reusable card). Admin-only, and every surface renders nothing once the Pro
// plugin is active. Booted on plugins_loaded so Pro — which loads after Free
// and defines JOVION_ASSISTANT_PRO_VERSION on load — is already detectable.
require_once JOVION_ASSISTANT_DIR . 'includes/pro-upsell.php';
// M6.29.31: first-run notice. A fresh install does nothing until a provider
// is connected AND AI is switched on; either alone leaves the plugin inert
// with no outward sign. Clears itself permanently once both are true.
require_once JOVION_ASSISTANT_DIR . 'includes/setup-notice.php';
// 1.0.11: a one-time, dismissible request for a WordPress.org review, shown
// only after two weeks and a handful of completed actions.
require_once JOVION_ASSISTANT_DIR . 'includes/review-notice.php';
if (is_admin()) {
    add_action('plugins_loaded', ['Jovion_Assistant_Pro_Upsell', 'boot'], 20);
    add_action('plugins_loaded', ['Jovion_Assistant_Setup_Notice', 'boot'], 20);
    add_action('plugins_loaded', ['Jovion_Assistant_Review_Notice', 'boot'], 20);
}

// M4.52: AI provider abstraction. Order matters — interface must load
// before base, base before concrete providers, and the registry last
// so it can instantiate them.
require_once JOVION_ASSISTANT_DIR . 'includes/ai-providers/interface-provider.php';
require_once JOVION_ASSISTANT_DIR . 'includes/ai-providers/provider-base.php';
require_once JOVION_ASSISTANT_DIR . 'includes/ai-providers/provider-gemini.php';
// M5.00: multi-provider.
require_once JOVION_ASSISTANT_DIR . 'includes/ai-providers/provider-openai.php';
require_once JOVION_ASSISTANT_DIR . 'includes/ai-providers/provider-anthropic.php';
require_once JOVION_ASSISTANT_DIR . 'includes/ai-providers/provider-groq.php';      // M6.10
require_once JOVION_ASSISTANT_DIR . 'includes/ai-providers/provider-local.php';     // M6.10
require_once JOVION_ASSISTANT_DIR . 'includes/ai-providers/provider-registry.php';
require_once JOVION_ASSISTANT_DIR . 'includes/copilot/copilot.php';                  // M6.13
require_once JOVION_ASSISTANT_DIR . 'includes/chatbot/chatbot.php';                  // M6.14
require_once JOVION_ASSISTANT_DIR . 'includes/chatbot/chatbot-admin.php';            // M6.14
require_once JOVION_ASSISTANT_DIR . 'includes/memory/memory.php';                    // M6.16
require_once JOVION_ASSISTANT_DIR . 'includes/playground/playground.php';            // M6.17
require_once JOVION_ASSISTANT_DIR . 'includes/uninstall-setting.php';                // M6.19.7

require_once JOVION_ASSISTANT_DIR . 'includes/tool-selector.php';
require_once JOVION_ASSISTANT_DIR . 'includes/agent-loop.php';
require_once JOVION_ASSISTANT_DIR . 'includes/chat-handler.php';
require_once JOVION_ASSISTANT_DIR . 'includes/admin-shell.php';
require_once JOVION_ASSISTANT_DIR . 'includes/admin-page.php';
require_once JOVION_ASSISTANT_DIR . 'includes/command-center.php';       // M6.29.29
require_once JOVION_ASSISTANT_DIR . 'includes/bubble-renderer.php';

// Wire up the backups subscriber + lazy table migration.
Jovion_Assistant_Backups::init();
// M6.30: same pattern for the activity trail. Loaded after backups so its
// jovion_assistant_snapshot_created subscriber is registered before any
// destructive tool can fire one.
Jovion_Assistant_Activity::init();
// Same pattern for chat history persistence — admin-only table install
// on first admin pageload, then CRUD via REST endpoints from the bubble.
Jovion_Assistant_Chats::init();

/**
 * Tool registrations. The shared helper class loads at bootstrap; each
 * individual tool is registered on `wp_abilities_api_init`, the WordPress
 * 6.9+ Abilities API hook.
 */
require_once JOVION_ASSISTANT_DIR . 'includes/tools.php';

/**
 * M6.04: Hub Connect — lets this site be paired with and monitored by a
 * JOVION agency hub (read-only). Self-contained; registers its own REST
 * routes and Connections admin screen.
 */
require_once JOVION_ASSISTANT_DIR . 'includes/hub-connect/hub-connect.php';

/**
 * Register the ability categories first. WP fires
 * `wp_abilities_api_categories_init` BEFORE `wp_abilities_api_init`, so
 * categories are guaranteed to exist by the time individual abilities try
 * to use them. If the category doesn't exist when an ability is registered,
 * `wp_register_ability()` returns null and the registration silently fails.
 */
add_action('wp_abilities_api_categories_init', function() {
    if (!function_exists('wp_register_ability_category')) return;
    wp_register_ability_category('jovion-assistant-filesystem', [
        'label'       => __('Filesystem', 'jovion-assistant'),
        'description' => __('File and directory operations under the WordPress install.', 'jovion-assistant'),
    ]);
    wp_register_ability_category('jovion-assistant-meta', [
        'label'       => __('Meta', 'jovion-assistant'),
        'description' => __('Meta-tools — discovery and introspection.', 'jovion-assistant'),
    ]);
    wp_register_ability_category('jovion-assistant-wordpress', [
        'label'       => __('WordPress', 'jovion-assistant'),
        'description' => __('Plugin and theme management via the real WordPress APIs.', 'jovion-assistant'),
    ]);
    // M6.19.6: WP 6.9 requires every category to exist BEFORE an
    // ability uses it — otherwise wp_register_ability() notices AND
    // silently returns null, so the tool never registers.
    wp_register_ability_category('jovion-assistant-memory', [
        'label'       => __('Memory', 'jovion-assistant'),
        'description' => __('Persistent admin-curated memory: remember, forget, list.', 'jovion-assistant'),
    ]);
    // M6.29.11: Advanced Custom Fields. Category must exist before any
    // ACF ability registers (Free reads here, Pro writes from the add-on).
    wp_register_ability_category('jovion-assistant-acf', [
        'label'       => __('Advanced Custom Fields', 'jovion-assistant'),
        'description' => __('Advanced Custom Fields data, through the official ACF API.', 'jovion-assistant'),
    ]);
});

add_action('wp_abilities_api_init', function() {
    // The tools this plugin registers:
    //   - Read/list tools: read-file, list-directory, list-plugins,
    //     list-themes, list-posts, get-post, list-categories, list-tags,
    //     discover-abilities
    //   - Non-destructive plugin/theme management: install-plugin,
    //     activate-plugin, deactivate-plugin, activate-theme
    //   - Read-only audits: site-health, media-audit, seo-inventory,
    //     maintenance-report
    //   - Update tools: update-plugin, update-theme, update-core,
    //     update-all
    $dir = JOVION_ASSISTANT_DIR . 'includes/tools/';

    // Read-only file + directory tools.
    require_once $dir . 'read-file.php';
    require_once $dir . 'list-directory.php';

    // Meta-tool.
    require_once $dir . 'discover-abilities.php';

    // WordPress plugin and theme management.
    require_once $dir . 'list-plugins.php';
    require_once $dir . 'activate-plugin.php';
    require_once $dir . 'deactivate-plugin.php';
    require_once $dir . 'install-plugin.php';
    require_once $dir . 'list-themes.php';
    require_once $dir . 'activate-theme.php';

    // Post and taxonomy read tools.
    require_once $dir . 'list-posts.php';
    require_once $dir . 'get-post.php';
    require_once $dir . 'list-categories.php';
    require_once $dir . 'list-tags.php';

    // Read-only site health agent.
    require_once $dir . 'site-health.php';

    // WordPress update management.
    // Order matters — update-all references the individual updaters.
    require_once $dir . 'update-plugin.php';
    require_once $dir . 'update-theme.php';
    require_once $dir . 'update-core.php';
    require_once $dir . 'update-all.php';

    // Audit suite (read-only inventories + composing report).
    require_once $dir . 'media-audit.php';
    require_once $dir . 'seo-inventory.php';
    require_once $dir . 'maintenance-report.php';

    // Persistent memory tools (M6.16) — the agent's own remember /
    // forget / list-memories. They write only to the plugin's own
    // memory option.
    require_once $dir . 'remember.php';
    require_once $dir . 'forget.php';
    require_once $dir . 'list-memories.php';

    // Advanced Custom Fields — READ (M6.29.11). Self-skips when ACF is
    // inactive. Also defines Jovion_Acf_Support, the shared helper the Pro
    // write tools reuse (Free loads at priority 10, Pro at 20).
    require_once $dir . 'acf-read-tools.php';
});

/**
 * Force-initialize the abilities registry early. WP fires
 * `wp_abilities_api_init` LAZILY — only when something accesses the
 * registry (e.g. via `wp_get_ability()`). The Test Lab and chat handler
 * both call wp_get_ability(), but if THEY are the first thing to trigger
 * registration, our tools won't be registered yet on the FIRST call —
 * they'd only be available on subsequent ones.
 *
 * To work around this, ping the registry once on every request via the
 * `init` action so tools register before anyone asks for them. This is
 * the same trick the MCP adapter uses internally (see issue WP/mcp-adapter#117).
 */
add_action('init', function() {
    if (function_exists('wp_get_abilities')) {
        wp_get_abilities();   // forces wp_abilities_api_init to fire
    }
}, 20);

/**
 * Main Jovion Assistant Plugin Class
 */
class Jovion_Assistant {

    private static $instance = null;

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Activation / deactivation.
        register_activation_hook(JOVION_ASSISTANT_FILE, [$this, 'activate']);
        register_deactivation_hook(JOVION_ASSISTANT_FILE, [$this, 'deactivate']);

        // Admin menu and settings.
        add_action('admin_menu',           ['Jovion_Assistant_Admin', 'register_menu']);
        // Visually collapse the submenu (Elementor-style) by hiding tabbed pages'
        // menu links with CSS — never removing them, so they stay accessible.
        // enqueue_scripts, not admin_head: the submenu CSS is now attached to
        // a stylesheet, and admin_head fires after styles have printed.
        add_action('admin_enqueue_scripts', ['Jovion_Assistant_Admin', 'print_submenu_css']);
        add_action('admin_init',           ['Jovion_Assistant_Admin', 'register_settings']);
        add_action('admin_init',           ['Jovion_Assistant_Admin', 'handle_backup_action']);
        add_action('admin_init',           ['Jovion_Assistant_Admin', 'handle_activity_action']); // M6.30
        add_action('admin_action_jovion_backup_download', ['Jovion_Assistant_Admin', 'handle_backup_download']);
        add_action('admin_enqueue_scripts',['Jovion_Assistant_Admin', 'enqueue_admin_assets']);


        // REST API endpoints (chat + test connection).
        add_action('rest_api_init', ['Jovion_Assistant_Chat_Handler', 'register_rest_routes']);

        // M6.13: Editor Copilot — Gutenberg sidebar + its REST routes.
        Jovion_Assistant_Copilot::boot();

        // M6.14: Front-end chatbot — public widget + settings tab.
        Jovion_Assistant_Chatbot::boot();
        Jovion_Assistant_Chatbot_Admin::boot();

        // M6.16: persistent memory — admin actions (UI lives on the
        // Persona page; prompt injection happens in persona.php).
        Jovion_Assistant_Memory::boot();

        // M6.17: AI Playground + Templates.
        Jovion_Assistant_Playground::boot();

        // M6.19.7: uninstall data-removal toggle (Setup tab).
        Jovion_Assistant_Uninstall_Setting::boot();

        // Chat bubble injection.
        add_action('admin_footer', ['Jovion_Assistant_Bubble_Renderer', 'render_bubble']);
        add_action('wp_footer',    ['Jovion_Assistant_Bubble_Renderer', 'render_bubble']);

        // Plugin action links.
        add_filter(
            'plugin_action_links_' . plugin_basename(JOVION_ASSISTANT_FILE),
            [$this, 'add_settings_link']
        );

        // Row meta — the "Version | By | View details" line under the name.
        add_filter('plugin_row_meta', [$this, 'add_row_meta'], 10, 2);
    }

    /**
     * Plugin activation: set default options.
     */
    public function activate() {
        Jovion_Assistant_Review_Notice::mark_installed();

        if (false === get_option('jovion_assistant_settings')) {
            update_option('jovion_assistant_settings', [
                'api_key'          => '',
                'enabled'          => false,
                'show_in_admin'    => true,
                'show_on_frontend' => true,
                'theme'            => 'light',
                'position'         => 'bottom-right',
                'persona'          => '',
            ]);
        }

        // Create the snapshots table immediately so the engine is ready
        // on first request, not waiting for the next admin_init.
        if (class_exists('Jovion_Assistant_Backups')) {
            Jovion_Assistant_Backups::install_table();
            update_option(Jovion_Assistant_Backups::OPT_SCHEMA, Jovion_Assistant_Backups::SCHEMA_VERSION);
        }
        // Same for chat history persistence — pre-install the table so the
        // first /chat REST request finds an empty table to write into.
        if (class_exists('Jovion_Assistant_Chats')) {
            Jovion_Assistant_Chats::install_table();
            update_option(Jovion_Assistant_Chats::SCHEMA_OPTION_KEY, Jovion_Assistant_Chats::SCHEMA_VERSION, false);
        }

    }

    public function deactivate() {
        // Settings persist by design.
        // The daily Activity clean-up has nothing to run while deactivated;
        // it is scheduled again when the plugin next loads.
        wp_clear_scheduled_hook('jovion_assistant_activity_prune');
    }

    public function add_settings_link($links) {
        $url = admin_url('admin.php?page=jovion-assistant');
        array_unshift(
            $links,
            '<a href="' . esc_url($url) . '">' . esc_html__('Settings', 'jovion-assistant') . '</a>'
        );
        return $links;
    }

    /**
     * Add a documentation link to the plugin's row meta, alongside
     * "View details".
     *
     * plugin_row_meta fires for every plugin on the screen, so the basename
     * check is what keeps this link on our row and off everyone else's.
     *
     * @param string[] $links Existing meta links for the row being rendered.
     * @param string   $file  Plugin file the row belongs to.
     * @return string[]
     */
    public function add_row_meta($links, $file) {
        if ($file !== plugin_basename(JOVION_ASSISTANT_FILE)) {
            return $links;
        }
        $links[] = sprintf(
            '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
            esc_url('https://jovionwp.com/documentation/'),
            esc_html__('Docs & FAQs', 'jovion-assistant')
        );
        return $links;
    }
}

// Boot.
Jovion_Assistant::get_instance();

/**
 * M6.00: Signal to Pro plugins that Free has finished bootstrapping and
 * all its classes are loaded. Fires at plugins_loaded (default priority
 * 10) so any Pro plugin that loaded after Free can register its hooks,
 * tools, and admin tabs from a stable starting point. Pro plugins
 * should defer their setup to a plugins_loaded callback at priority
 * 20 or higher to be safe (or hook this action directly).
 *
 * The action passes the Pro bridge class name so listeners don't have
 * to remember its name.
 */
add_action('plugins_loaded', function() {
    do_action('jovion_assistant_free_ready', 'Jovion_Assistant_Pro_Bridge');
}, 15);
