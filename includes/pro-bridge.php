<?php
/**
 * JOVION Free → Pro integration contract.
 *
 * This class is the stable API surface that the JOVION Pro plugin
 * (and any other "premium add-on" we ship in the future) hooks into.
 * Everything in here is INTENTIONALLY narrow — Pro should never reach
 * into Free's internals directly. If Pro needs a new extension point,
 * we add it here in Free, not inside another Free class.
 *
 * Stability promise:
 *   - Method signatures here are guaranteed not to break without a
 *     major version bump in Free (e.g. M6 -> M7).
 *   - New methods may be added between minor releases.
 *   - Pro's main file calls Jovion_Assistant_Pro_Bridge::is_free_ready()
 *     before doing anything else.
 *
 * What Pro can rely on:
 *   - All Free constants (JOVION_ASSISTANT_DIR/URL/VERSION/FILE) exist
 *     by the time Pro's main file is parsed (Free's main file ships
 *     them at the top).
 *   - Free's classes (Jovion_Assistant_AI_Provider_Registry, etc.) are
 *     loaded by the 'plugins_loaded' action. Pro should defer any
 *     class-touching work to a plugins_loaded callback with priority
 *     >= 20 (Free uses default priority 10 for its own bootstrapping).
 *   - The 'wp_abilities_api_init' action fires after BOTH plugins have
 *     loaded their classes. Pro registers its own tools there alongside
 *     Free's.
 *
 * What Pro must NOT do:
 *   - Modify Free's PHP files.
 *   - Call Free internal classes whose names start with an underscore
 *     or are documented @internal.
 *   - Assume the constants exist before plugins_loaded fires — Pro
 *     code that runs at file-include time must handle their absence.
 *
 * @since   1.0.0
 * @copyright 2026 JOVIONWP
 * @license GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

class Jovion_Assistant_Pro_Bridge {

    /**
     * Minimum Free version a Pro plugin can require. Bumped when we make
     * a backward-incompatible change to the bridge API. Pro plugins should
     * compare against this on activation and refuse to load if Free is
     * too old.
     */
    const BRIDGE_API_VERSION = '1.0';

    /**
     * Is Free fully loaded and ready for Pro to extend?
     *
     * Returns true once Free's main file has run and its classes are
     * loaded. Pro's main file should call this before
     * registering any hooks or tools. Returning false means Pro must
     * abort gracefully (admin notice, deactivate self).
     */
    public static function is_free_ready(): bool {
        // The constants are the cheapest, most reliable signal that
        // Free has loaded. If they're not defined, Pro was loaded
        // before Free finished bootstrapping — Pro must abort.
        return defined('JOVION_ASSISTANT_DIR')
            && defined('JOVION_ASSISTANT_VERSION')
            && class_exists('Jovion_Assistant_AI_Provider_Registry');
    }

    /**
     * Is a Pro plugin currently loaded?
     *
     * The admin tabs and the Upgrade page use this to describe what is
     * installed. An add-on registers itself by calling register_pro_plugin()
     * during its boot. This answers only "is the add-on's code loaded?";
     * anything about its licence is the add-on's own business.
     */
    public static function is_pro_plugin_loaded(): bool {
        return !empty(self::$registered_pro_plugins);
    }

    /**
     * Pro plugins call this during their boot (after they confirm
     * is_free_ready() is true) to register themselves with Free.
     *
     * @param array $info {
     *     @type string $slug         Plugin slug (e.g. 'jovion-assistant-pro').
     *     @type string $version      Plugin version (Iron-Man Mark style or semver).
     *     @type string $name         Display name.
     *     @type string $file         Plugin main file path (use __FILE__).
     *     @type array  $capabilities Optional list of capability tags.
     * }
     */
    public static function register_pro_plugin(array $info): void {
        $slug = (string) ($info['slug'] ?? '');
        if ($slug === '') return;
        self::$registered_pro_plugins[$slug] = [
            'slug'         => $slug,
            'version'      => (string) ($info['version'] ?? ''),
            'name'         => (string) ($info['name'] ?? $slug),
            'file'         => (string) ($info['file'] ?? ''),
            'capabilities' => isset($info['capabilities']) && is_array($info['capabilities'])
                ? array_values(array_unique(array_map('strval', $info['capabilities'])))
                : [],
        ];
    }

    /**
     * @internal Storage for registered Pro plugins. Do not touch from
     * outside this class.
     */
    private static $registered_pro_plugins = [];
}
