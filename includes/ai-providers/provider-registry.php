<?php
/**
 * JOVION AI provider registry.
 *
 * Single point that knows which providers exist and which one is
 * currently active for this WordPress install. The agent loop calls
 * registry::get_active() to obtain a provider instance, then sends
 * requests through it.
 *
 * Active provider is stored in the option
 * `jovion_assistant_active_provider` and defaults to 'gemini' for
 * backwards compatibility with pre-M4.52 installs (which only knew
 * about Gemini).
 *
 * Adding a new provider:
 *   1. Create includes/ai-providers/provider-{id}.php with a class
 *      implementing Jovion_Assistant_AI_Provider_Interface.
 *   2. Require it in jovion-assistant.php's bootstrap.
 *   3. Add an instance to self::providers() below.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

class Jovion_Assistant_AI_Provider_Registry {

    const OPTION_ACTIVE_PROVIDER = 'jovion_assistant_active_provider';
    const DEFAULT_PROVIDER       = 'gemini';

    /** @var array<string, Jovion_Assistant_AI_Provider_Interface>|null */
    private static $instances = null;

    /**
     * Returns the active provider instance. Defaults to Gemini (matches
     * pre-M4.52 behavior for upgraded installs).
     */
    public static function get_active(): Jovion_Assistant_AI_Provider_Interface {
        $id = (string) get_option(self::OPTION_ACTIVE_PROVIDER, self::DEFAULT_PROVIDER);
        $all = self::all();
        if (isset($all[$id])) return $all[$id];
        // Fallback: stored id is unknown (provider was removed?), use default.
        return $all[self::DEFAULT_PROVIDER];
    }

    /**
     * M6.19.29: resolve a provider by id, or null if unknown.
     */
    public static function get_by_id(string $id) {
        $all = self::all();
        return isset($all[$id]) ? $all[$id] : null;
    }

    /**
     * Returns all registered providers keyed by id.
     * @return array<string, Jovion_Assistant_AI_Provider_Interface>
     */
    public static function all(): array {
        if (self::$instances === null) {
            self::$instances = [];
            // Order matters for UI display: Gemini first (default + free
            // tier), then OpenAI and Anthropic for paid options.
            $providers = [
                new Jovion_Assistant_AI_Provider_Gemini(),
                new Jovion_Assistant_AI_Provider_OpenAI(),
                new Jovion_Assistant_AI_Provider_Anthropic(),
                // M6.10 platform expansion.
                new Jovion_Assistant_AI_Provider_Groq(),
                new Jovion_Assistant_AI_Provider_Local(),
            ];
            foreach ($providers as $p) {
                self::$instances[$p->id()] = $p;
            }
        }
        return self::$instances;
    }

    /**
     * Persist the active provider choice. Validates against the
     * registered list so a bad id can't get stuck in options.
     */
    public static function set_active(string $id): bool {
        $all = self::all();
        if (!isset($all[$id])) return false;
        return (bool) update_option(self::OPTION_ACTIVE_PROVIDER, $id);
    }

    /**
     * Returns the API key for a specific provider. Each provider has
     * its own option key (jovion_assistant_gemini_api_key, etc) so
     * switching providers doesn't lose previous keys.
     */
    public static function get_api_key_for(string $provider_id): string {
        $option_name = self::api_key_option_for($provider_id);
        $key = (string) get_option($option_name, '');
        // M4.52a: backwards compat. Pre-M4.52 installs stored the Gemini
        // key under the legacy 'jovion_assistant_settings.api_key' shape.
        // Read that as a fallback for the Gemini provider only, so
        // upgraded installs keep working without the admin re-pasting
        // their key.
        if ($key === '' && $provider_id === self::DEFAULT_PROVIDER) {
            $legacy = get_option('jovion_assistant_settings', []);
            if (is_array($legacy) && !empty($legacy['api_key'])) {
                $key = (string) $legacy['api_key'];
            }
        }
        return $key;
    }

    /**
     * Returns the option name used to store a provider's API key.
     * Exposed so the Setup UI can render fields against the right keys.
     */
    public static function api_key_option_for(string $provider_id): string {
        // jovion_assistant_gemini_api_key, jovion_assistant_openai_api_key, etc.
        return 'jovion_assistant_' . sanitize_key($provider_id) . '_api_key';
    }

    /**
     * Returns the option name used to store a provider's chosen model.
     * M4.53 adds the model picker; M4.52a defines the option name so
     * downstream code (sidebar, future logs) can read it consistently.
     */
    public static function model_option_for(string $provider_id): string {
        return 'jovion_assistant_' . sanitize_key($provider_id) . '_model';
    }

    /**
     * Returns the model id that will actually be used by the active
     * provider on the next request. Falls back to the provider's
     * default model if the admin hasn't picked one (which is the
     * common case until M4.53 ships a model picker).
     *
     * Validated against the provider's supported_models() list so a
     * stale option from a previous JOVION version can't surface a
     * deprecated model.
     */
    public static function get_active_model(): string {
        $provider = self::get_active();
        $stored   = (string) get_option(self::model_option_for($provider->id()), '');
        // M6.10: Local accepts any model string — its catalogue is whatever
        // the admin pulled, which we cannot enumerate here.
        if ($provider->allows_custom_models() && $stored !== '') {
            return $stored;
        }
        // M6.34: validate against available_models() — the curated list
        // merged with the provider's cached LIVE catalogue — not the static
        // snapshot. A model the provider has retired fails this check even
        // if it is still hardcoded, and effective_default_model() protects
        // against the default itself having been retired (which is exactly
        // what Groq did to llama-3.3-70b-versatile).
        if ($stored !== '' && in_array($stored, $provider->available_models(), true)) {
            return $stored;
        }
        return $provider->effective_default_model();
    }

    /**
     * True if the active provider has an API key configured. The
     * sidebar uses this to decide whether to show the model name or
     * "Not configured".
     */
    public static function active_provider_has_key(): bool {
        return self::get_api_key_for(self::get_active()->id()) !== '';
    }

    /**
     * M6.19.39: connected-provider state. A provider is "connected" when
     * the admin has run a successful live test and chosen to keep it on.
     * This is SEPARATE from which provider is active for chat — a
     * provider can be connected but not active. Disconnecting marks it inactive but does
     * NOT clear the stored key, so reconnecting only needs a re-test.
     */
    const OPTION_CONNECTED = 'jovion_assistant_connected_providers';
    // M6.19.41: providers the admin has EXPLICITLY disconnected. This
    // overrides the "has a key = connected" default, so Disconnect sticks
    // across page reloads even though the key is intentionally kept.
    const OPTION_DISCONNECTED = 'jovion_assistant_disconnected_providers';

    public static function get_connected_ids(): array {
        $raw = get_option(self::OPTION_CONNECTED, []);
        return is_array($raw) ? array_values(array_filter(array_map('strval', $raw))) : [];
    }

    public static function get_disconnected_ids(): array {
        $raw = get_option(self::OPTION_DISCONNECTED, []);
        return is_array($raw) ? array_values(array_filter(array_map('strval', $raw))) : [];
    }

    public static function is_connected(string $provider_id): bool {
        return in_array($provider_id, self::get_connected_ids(), true);
    }

    /**
     * M6.19.41: the state the UI should show. A provider is "connected"
     * for display if it's explicitly connected OR simply has a usable key
     * (covers setups that predate the Connect flow) — UNLESS the admin has
     * explicitly disconnected it.
     */
    public static function effective_connected(string $provider_id): bool {
        if (in_array($provider_id, self::get_disconnected_ids(), true)) {
            return false;
        }
        if (self::is_connected($provider_id)) {
            return true;
        }
        // M6.19.52: a saved key only implies "connected" for providers that
        // opt in (hosted providers, where a valid key is effectively the
        // connection). Local opts out — its key is optional and says nothing
        // about whether the endpoint is reachable — so it reads connected
        // only via an explicit successful Connect (is_connected, above).
        $all = self::all();
        $provider = isset($all[$provider_id]) ? $all[$provider_id] : null;
        if ($provider && !$provider->key_implies_connected()) {
            return false;
        }
        return self::get_api_key_for($provider_id) !== '';
    }

    public static function mark_connected(string $provider_id): bool {
        $all = self::all();
        if (!isset($all[$provider_id])) return false;
        $ids = self::get_connected_ids();
        if (!in_array($provider_id, $ids, true)) {
            $ids[] = $provider_id;
            update_option(self::OPTION_CONNECTED, array_values($ids));
        }
        // Clear any explicit-disconnect mark.
        $dis = array_values(array_filter(self::get_disconnected_ids(), function ($id) use ($provider_id) {
            return $id !== $provider_id;
        }));
        update_option(self::OPTION_DISCONNECTED, $dis);
        return true;
    }

    public static function mark_disconnected(string $provider_id): bool {
        // Remove from the connected set...
        $ids = self::get_connected_ids();
        $ids = array_values(array_filter($ids, function ($id) use ($provider_id) {
            return $id !== $provider_id;
        }));
        update_option(self::OPTION_CONNECTED, $ids);
        // ...and record an explicit disconnect so it sticks across reloads
        // even though we keep the stored key (per the agreed behavior).
        $dis = self::get_disconnected_ids();
        if (!in_array($provider_id, $dis, true)) {
            $dis[] = $provider_id;
            update_option(self::OPTION_DISCONNECTED, array_values($dis));
        }
        return true;
    }
}
