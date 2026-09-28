<?php
/**
 * JOVION AI provider: Local (Ollama / LM Studio).
 *
 * Runs against a self-hosted, OpenAI-compatible endpoint — typically
 * Ollama (default port 11434) or LM Studio (default port 1234) on the
 * same machine or LAN as the WordPress server. Nothing leaves the
 * admin's own infrastructure: no API key required, no external data
 * transmission, no per-token cost.
 *
 * Base URL is configurable (option `jovion_assistant_local_base_url`)
 * because "local" is relative to the WORDPRESS SERVER, not the
 * admin's browser — a typical setup is Ollama on the same VPS
 * (http://localhost:11434/v1) or an internal host
 * (http://10.0.0.5:1234/v1 for LM Studio).
 *
 * Model IDs are free text rather than a fixed dropdown — the catalog
 * is whatever the admin has pulled locally (`ollama list`), which we
 * cannot know in advance. supported_models() returns popular pulls as
 * placeholder suggestions only; allows_custom_models() exempts this
 * provider from the strict in-list model sanitizer.
 *
 * Tool-calling caveat: function calling quality depends entirely on
 * the local model. Llama 3.1+, Qwen 2.5+, and Mistral handle the
 * JOVION tool suite credibly; very small models may not.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

class Jovion_Assistant_AI_Provider_Local extends Jovion_Assistant_AI_Provider_OpenAI {

    const OPTION_BASE_URL = 'jovion_assistant_local_base_url';
    const DEFAULT_BASE    = 'http://localhost:11434/v1'; // Ollama default

    public function id(): string {
        return 'local';
    }

    public function label(): string {
        return __('Local (Ollama / LM Studio)', 'jovion-assistant');
    }

    public function default_model(): string {
        // M6.19.45: use a concrete, tagged default. A bare 'llama3.1'
        // resolves to the ':latest' tag, which an admin who pulled a
        // specific size (e.g. `ollama pull llama3.1:8b`) will not have —
        // producing a "model not found" on the very first Test. The
        // model field is free text, so this is only the placeholder/
        // fallback; the admin should still match `ollama list` exactly.
        return 'llama3.1:8b';
    }

    public function supported_models(): array {
        // Suggestions only — see allows_custom_models(). Whatever the
        // admin types is sent verbatim as the model ID.
        return [
            'llama3.1:8b',
            'llama3.2',
            'qwen2.5',
            'qwen2.5-coder',
            'mistral',
        ];
    }

    /**
     * The model field accepts any string for this provider; local
     * catalogs are admin-specific.
     */
    public function allows_custom_models(): bool {
        return true;
    }

    /**
     * M6.19.52: a saved key must NOT imply "connected" for Local. The key
     * is optional, and even when set it says nothing about whether the
     * self-hosted Ollama / LM Studio endpoint is reachable (it may be
     * offline, behind a dead tunnel, etc.). So Local reads "connected"
     * only after a successful Connect — the live Test that Connect runs is
     * the real proof — never from the mere presence of a stored key.
     */
    public function key_implies_connected(): bool {
        return false;
    }

    /** Stored base URL with the Ollama default. */
    public static function base_url(): string {
        $url = trim((string) get_option(self::OPTION_BASE_URL, ''));
        return $url !== '' ? untrailingslashit($url) : self::DEFAULT_BASE;
    }

    protected function api_endpoint(): string {
        return self::base_url() . '/chat/completions';
    }

    /**
     * No key needed. Ollama ignores Authorization entirely; LM Studio
     * accepts any value. If the admin HAS set one (e.g. a reverse
     * proxy in front of Ollama enforcing a bearer token), it's sent.
     */
    protected function requires_api_key(): bool {
        return false;
    }

    /**
     * Local inference on CPU or modest GPUs is slower than hosted
     * APIs — give long generations room before timing out.
     */
    protected function request_timeout(): int {
        // M6.24.1: generous hard ceiling. With streaming + the idle timeout
        // in stream_sse_request, a healthy slow stream runs as long as it
        // keeps producing tokens; this only bounds a truly runaway request.
        return (int) apply_filters('jovion_assistant_local_request_timeout', 600);
    }

    /**
     * M6.24.1: keep local replies short. At ~3 tokens/sec on CPU, a long
     * answer takes minutes, so cap output and let the lean prompt's "be
     * concise" do the rest. Filterable for faster local setups.
     */
    public function max_output_tokens(): int {
        return (int) apply_filters('jovion_assistant_local_max_output_tokens', 1536);
    }

    /**
     * M6.22.0: keep the per-call tool payload small. A CPU-hosted model has
     * a modest context window (Ollama's default num_ctx is a few thousand
     * tokens) and pays a heavy prefill cost per schema, so flooding it with
     * the full ~50-tool catalog is what stalls local chat. 8 keeps
     * discover-abilities + the request-relevant tools; the model can always
     * discover/request more, which the loop adds back within the cap.
     * Filterable for admins who run bigger local context windows.
     */
    public function max_tools_per_call(): int {
        $default = 8;
        if (function_exists('get_option')) {
            $opt = get_option('jovion_assistant_tool_cap_local', '');
            if ($opt !== '' && $opt !== null) {
                $default = (int) $opt;
            }
        }
        return (int) apply_filters('jovion_assistant_local_max_tools', $default);
    }

    /**
     * M6.22.0: bound the agent loop tighter for local. Each round is a full
     * (slow) CPU generation, so a confused small model mustn't be allowed to
     * burn 25 of them. Saved Advanced option feeds the filter default.
     */
    public function max_agent_iterations(): int {
        $default = 8;
        if (function_exists('get_option')) {
            $opt = get_option('jovion_assistant_iter_cap_local', '');
            if ($opt !== '' && $opt !== null) {
                $default = (int) $opt;
            }
        }
        return (int) apply_filters('jovion_assistant_local_max_iterations', $default);
    }

    /**
     * M6.23.0: local CPU models use the lean prompt + chat-first tools, so a
     * plain message prefills a few hundred tokens instead of ~9K and the
     * model actually answers in time. Filterable for anyone running a large,
     * fast local model who wants the full agentic prompt.
     */
    public function prefers_lean_context(): bool {
        return (bool) apply_filters('jovion_assistant_local_lean_context', true);
    }

    /**
     * M6.24.0: stream the agent loop's calls to the local server so bytes
     * flow during generation and the request doesn't sit silent past a
     * tunnel's ~100s edge timeout (HTTP 524). This is the real fix that lets
     * a CPU model complete tool rounds through Cloudflare. Filterable.
     */
    public function use_streamed_requests(): bool {
        return (bool) apply_filters('jovion_assistant_local_streamed_requests', true);
    }

    protected function is_reasoning_model(string $model): bool {
        return false;
    }

    /**
     * M6.20.0: live model discovery. Most OpenAI-compatible local servers
     * (Ollama, LM Studio, vLLM, llama.cpp in OAI mode) expose GET
     * {base}/models listing whatever the admin has actually pulled. We use
     * it to populate the Model field's suggestion list, so the admin picks
     * a real tag instead of guessing — killing the "model not found" that a
     * mismatch like `llama3.1` vs `llama3.1:8b` produces on the first Test.
     *
     * Returns a sorted array of model-ID strings on success, or WP_Error on
     * a transport/HTTP/parse failure (the caller surfaces the message and
     * the admin can still type a tag by hand). Servers that don't implement
     * /models simply yield an empty list — not an error.
     *
     * $config may carry an unsaved 'base_url' and/or 'api_key' so the admin
     * can refresh BEFORE saving; both fall back to stored values.
     *
     * @param array $config Optional { base_url, api_key }.
     * @return array|WP_Error
     */
    public function retrieve_models(array $config = array()) {
        $base = isset($config['base_url']) && trim((string) $config['base_url']) !== ''
            ? untrailingslashit(trim((string) $config['base_url']))
            : self::base_url();

        $url = $base . '/models';

        $headers = array('User-Agent' => 'JOVION');
        $api_key = isset($config['api_key']) ? trim((string) $config['api_key']) : '';
        if ($api_key !== '') {
            // Only sent if the admin runs a proxy in front of Ollama that
            // enforces a bearer token; bare Ollama / LM Studio ignore it.
            $headers['Authorization'] = 'Bearer ' . $api_key;
        }

        $response = wp_remote_get($url, array(
            'headers'   => $headers,
            'timeout'   => 10,
            'sslverify' => apply_filters('jovion_assistant_local_sslverify', true),
        ));

        if (is_wp_error($response)) {
            return new WP_Error(
                'jovion_models_unreachable',
                sprintf(
                    /* translators: %s: transport error message. */
                    __('Could not reach the server: %s', 'jovion-assistant'),
                    $response->get_error_message()
                )
            );
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code >= 400) {
            return new WP_Error(
                'jovion_models_http',
                sprintf(
                    /* translators: %d: HTTP status code. */
                    __('The server returned HTTP %d when listing models. Check the Server URL (it needs the /v1 suffix).', 'jovion-assistant'),
                    $code
                )
            );
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($body) || !isset($body['data']) || !is_array($body['data'])) {
            return new WP_Error(
                'jovion_models_unrecognized',
                __('The server replied, but not with an OpenAI-style model list. You can still type a model ID by hand.', 'jovion-assistant')
            );
        }

        $models = array();
        foreach ($body['data'] as $row) {
            if (is_array($row) && isset($row['id']) && is_string($row['id']) && $row['id'] !== '') {
                $models[] = $row['id'];
            }
        }

        $models = array_values(array_unique($models));
        sort($models);
        return $models;
    }
}
