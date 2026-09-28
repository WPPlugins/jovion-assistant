<?php
/**
 * JOVION AI provider base class.
 *
 * Shared helpers used by every concrete provider. Each provider extends
 * this class instead of implementing the interface from scratch.
 *
 * What lives here:
 *   - Schema sanitization fallback (basic — providers override with
 *     vendor-specific rules)
 *   - Default finish-reason mapping helpers
 *
 * What does NOT live here:
 *   - HTTP transport (each provider's endpoint + auth is different)
 *   - Message-shape translation (each provider's format is different)
 *   - Tool-call format (each vendor has its own)
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

abstract class Jovion_Assistant_AI_Provider_Base implements Jovion_Assistant_AI_Provider_Interface {

    /**
     * Returns the default model. Subclasses override.
     */
    abstract public function default_model(): string;

    /**
     * M6.10: whether the model field accepts arbitrary strings instead
     * of being restricted to supported_models(). False everywhere
     * except the Local (Ollama / LM Studio) provider, whose catalog is
     * whatever the admin has pulled.
     */
    public function allows_custom_models(): bool {
        return false;
    }

    /**
     * M6.19.52: whether having a saved API key should, on its own, count
     * as "connected" for the Setup UI's status indicator. True for hosted
     * providers — pasting a valid key is effectively the connection. The
     * Local provider overrides this to false: its key is optional and a
     * stored value says nothing about whether the self-hosted endpoint is
     * actually reachable, so Local is "connected" only after a successful
     * Connect, never from a mere saved key.
     */
    public function key_implies_connected(): bool {
        return true;
    }

    /**
     * M6.19: whether this provider can interpret images. Providers that
     * return true implement send_vision_request(). For Groq and Local
     * this is model-dependent — the provider accepts the request and
     * surfaces the upstream error verbatim if the selected model lacks
     * vision.
     */
    public function supports_vision(): bool {
        return false;
    }

    /**
     * M6.19: one-shot multimodal completion — a text prompt about one
     * image. Returns the neutral response shape (text_reply /
     * function_calls / finish_reason) or WP_Error.
     *
     * @param string $prompt      Question/instruction about the image.
     * @param string $mime        image/jpeg, image/png, image/gif, image/webp.
     * @param string $base64_data Base64-encoded image bytes (no data: prefix).
     * @param array  $config      api_key, model, max_tokens, system.
     */
    public function send_vision_request(string $prompt, string $mime, string $base64_data, array $config) {
        return new WP_Error(
            'vision_unsupported',
            /* translators: %s: provider name */
            sprintf(__('%s does not support image interpretation.', 'jovion-assistant'), $this->label())
        );
    }


    // -------------------------------------------------------------------------
    // M6.21.0: cross-provider streaming contract.
    //
    // Streaming is a capability, not a guarantee: it only delivers tokens
    // incrementally when BOTH the provider supports it AND the WordPress host
    // passes Server-Sent Events through without buffering (many hosts don't —
    // see the per-host reality documented across the ecosystem). So the
    // contract here is built to degrade safely:
    //
    //   - supports_streaming() advertises whether a provider has a NATIVE
    //     incremental path. Default false.
    //   - send_request_streaming() always works regardless: providers without
    //     a native path inherit the one-shot fallback below (a single blocking
    //     send_request() whose whole reply is emitted as one delta). The
    //     transport still completes; it just isn't incremental, which the admin
    //     "Test streaming" check will honestly report as buffered/one-shot.
    //   - stream_sse_request() is the shared SSE streamer every native
    //     implementation uses (Anthropic, Gemini, OpenAI/Local/Groq).
    //
    // Returns the fully-assembled reply text (string) or WP_Error. Tool-call
    // streaming is intentionally out of scope here — only text deltas stream.
    // -------------------------------------------------------------------------

    /** Whether this provider has a NATIVE incremental streaming path. */
    public function supports_streaming(): bool {
        return false;
    }

    /**
     * Stream a reply, firing $on_delta($text) per token. Default = one-shot
     * fallback: one blocking call, whole reply emitted as a single delta.
     * Native providers override this.
     *
     * @param array    $messages Neutral message list.
     * @param array    $tools    Neutral tool list.
     * @param array    $config   { api_key?, model?, temperature?, max_tokens?, system? }
     * @param callable $on_delta function(string $text): void
     * @return string|WP_Error   Assembled reply text, or WP_Error.
     */
    public function send_request_streaming(array $messages, array $tools, array $config, callable $on_delta) {
        $res = $this->send_request($messages, $tools, $config);
        if (is_wp_error($res)) {
            return $res;
        }
        $text = isset($res['text_reply']) ? (string) $res['text_reply'] : '';
        if ($text !== '') {
            call_user_func($on_delta, $text);
        }
        return $text;
    }

    /**
     * Shared SSE streamer. POSTs $payload to $url with $headers through the
     * WordPress HTTP API, and for each complete `data:` line (minus the
     * `data:` prefix and excluding `[DONE]`) calls $on_sse_data($data).
     *
     * wp_remote_post() hands back the body only when the request finishes,
     * so the tokens are read as they arrive through the documented
     * `http_api_curl` hook: while this request runs, it gives WordPress's own
     * cURL handle a write callback (each chunk), an idle timeout, and — when
     * $on_tick is given — a progress callback for keep-alive ticks. The hook
     * is removed as soon as the request returns. If the site's HTTP transport
     * is not cURL the hook never fires; the full body is then parsed once at
     * the end, so the reply still arrives, just not token by token.
     *
     * Chunks can split mid-line, so only whole \n-terminated lines are acted on.
     *
     * @param string[] $headers "Name: value" strings.
     * @return array|WP_Error  ['code' => int, 'raw' => string] or WP_Error.
     */
    protected function stream_sse_request(string $url, array $headers, array $payload, callable $on_sse_data, $on_tick = null) {
        $buffer   = '';
        $raw_all  = '';
        $streamed = false;

        $consume = static function (string $chunk) use (&$buffer, &$raw_all, $on_sse_data): void {
            $raw_all .= $chunk;
            $buffer  .= $chunk;
            while (($nl = strpos($buffer, "\n")) !== false) {
                $line   = substr($buffer, 0, $nl);
                $buffer = substr($buffer, $nl + 1);
                $line   = trim($line);
                if ($line === '' || strpos($line, 'data:') !== 0) {
                    continue;
                }
                $data = trim(substr($line, 5));
                if ($data === '' || $data === '[DONE]') {
                    continue;
                }
                call_user_func($on_sse_data, $data);
            }
        };

        // M6.24.1 / M6.25.1: streaming changes what "timeout" should mean. A
        // fixed total timeout wrongly kills a slow-but-healthy stream, so the
        // real guard is an IDLE timeout — abort only if no bytes arrive for
        // this long — with request_timeout() kept as a generous ceiling. 240s
        // clears a CPU model's silent prefill while still catching a dead one.
        $idle = (int) apply_filters('jovion_assistant_stream_idle_timeout', 240);

        // Only this request's handle: WordPress passes the URL, and anything
        // else fired while the stream is open is left alone.
        $arm = static function ($handle, $args, $hook_url) use ($url, $consume, &$streamed, $on_tick, $idle): void {
            if ((string) $hook_url !== $url) return;
            $streamed = true;
            // phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt -- this is the http_api_curl hook: WordPress hands us its own cURL handle for this one request so the body can be read as it arrives.
            curl_setopt($handle, CURLOPT_WRITEFUNCTION, static function ($h, $chunk) use ($consume) {
                $consume((string) $chunk);
                return strlen($chunk); // anything else makes cURL abort
            });
            curl_setopt($handle, CURLOPT_LOW_SPEED_LIMIT, 1);
            curl_setopt($handle, CURLOPT_LOW_SPEED_TIME, $idle);

            // M6.25.3: heartbeat. While the model is silent (prefill, or a
            // tool call being generated) nothing reaches the browser, and a
            // long idle gap gets the browser→WP connection dropped by an
            // intermediary. cURL's progress callback fires about once a
            // second even with no data flowing, so it pushes a keep-alive
            // tick to the browser every ~2s.
            if (is_callable($on_tick)) {
                $last_tick = microtime(true);
                curl_setopt($handle, CURLOPT_NOPROGRESS, false);
                curl_setopt($handle, CURLOPT_XFERINFOFUNCTION, static function () use ($on_tick, &$last_tick) {
                    $now = microtime(true);
                    if (($now - $last_tick) >= 2.0) {
                        $last_tick = $now;
                        call_user_func($on_tick);
                    }
                    return 0; // 0 = continue
                });
            }
            // phpcs:enable WordPress.WP.AlternativeFunctions.curl_curl_setopt
        };

        $assoc = [];
        foreach ($headers as $h) {
            $parts = explode(':', (string) $h, 2);
            if (count($parts) === 2) {
                $assoc[trim($parts[0])] = trim($parts[1]);
            }
        }

        add_action('http_api_curl', $arm, 10, 3);
        try {
            $response = wp_remote_post($url, [
                'timeout' => $this->request_timeout(),
                'headers' => $assoc,
                'body'    => wp_json_encode($payload),
            ]);
        } finally {
            remove_action('http_api_curl', $arm, 10);
        }

        if (is_wp_error($response)) {
            return new WP_Error(
                'stream_transport',
                sprintf(
                    /* translators: %s: error message */
                    __('Streaming request failed: %s', 'jovion-assistant'),
                    $response->get_error_message()
                )
            );
        }

        // Not a cURL transport: the hook never ran and the body arrived whole.
        if (!$streamed) {
            $consume((string) wp_remote_retrieve_body($response) . "\n");
        } elseif ($buffer !== '') {
            $consume("\n"); // a final line without its newline
        }

        return ['code' => (int) wp_remote_retrieve_response_code($response), 'raw' => $raw_all];
    }

    /**
     * Per-request timeout (seconds) for HTTP/streaming calls. Base default;
     * providers override (OpenAI family longer for local CPU inference).
     */
    protected function request_timeout(): int {
        return 120;
    }

    /**
     * M6.24.1: cap on output tokens per call. Bounds worst-case generation
     * time (a slow local model can't ramble to 8K tokens for minutes).
     * Cloud default is generous; Local overrides far lower.
     */
    public function max_output_tokens(): int {
        return 8192;
    }

    // -------------------------------------------------------------------------
    // M6.22.0: per-provider agent tuning. Cloud providers keep generous
    // defaults (the full tool catalog, a long iteration cap) for task
    // success. Local models on CPU choke on big tool-laden prompts and long
    // loops, so the Local provider tightens these. Universal mechanism,
    // per-provider values — the agent loop reads them every run.
    // -------------------------------------------------------------------------

    /**
     * Max tool schemas to send per call. The relevance selector narrows
     * first; this is the hard ceiling on the payload (including the widen
     * escape hatch), so a wrong guess can never dump the entire ~50-tool
     * catalog into a request. Default is a generous 28 — bounded everywhere
     * (saves tokens, and keeps Groq's tight TPM window safe) but only
     * actually trims on the worst-case widen for big-context clouds. Local
     * and Groq override this far lower. Filter to 0 to disable the cap.
     */
    public function max_tools_per_call(): int {
        // Precedence: built-in default → saved Advanced option (if set) →
        // code filter (final say). Blank option means "use the default".
        $default = 28;
        if (function_exists('get_option')) {
            $opt = get_option('jovion_assistant_tool_cap_' . $this->id(), '');
            if ($opt !== '' && $opt !== null) {
                $default = (int) $opt;
            }
        }
        return (int) apply_filters('jovion_assistant_max_tools_per_call', $default, $this->id());
    }

    /**
     * Max agent-loop iterations (provider call rounds) before the loop bails.
     * Default matches the loop's historical hard stop.
     */
    public function max_agent_iterations(): int {
        return 25;
    }

    /**
     * M6.23.0: whether this provider should use the lean system prompt and
     * chat-first tool selection (minimal tools on a plain message). Default
     * off — cloud models handle the full ~7.5K-token prompt and full tool
     * set fine. Local overrides this on, because that prefill is what stalls
     * a CPU model.
     */
    public function prefers_lean_context(): bool {
        return false;
    }

    /**
     * M6.24.0: whether the agent loop should make its provider calls with
     * streaming (send_request_streamed) instead of a blocking send_request.
     * Default off — cloud providers don't go through a 100s-capped tunnel,
     * so streaming their calls would be risk with no benefit. Local turns it
     * on, because a silent non-streaming call is exactly what a slow CPU
     * model behind a tunnel can't finish in time.
     */
    public function use_streamed_requests(): bool {
        return false;
    }

    /**
     * Returns supported models. Subclasses override.
     */
    abstract public function supported_models(): array;

    /**
     * Strip JSON Schema fields that most AI providers don't accept. Each
     * provider can call this then layer its own restrictions.
     *
     * Removed:
     *   - $schema, $id  — JSON Schema meta-fields, no provider wants them
     *   - additionalProperties — Gemini errors; OpenAI tolerates but rarely needed
     *
     * Kept (recursively for nested types):
     *   type, description, properties, required, items, enum, minimum,
     *   maximum, minLength, maxLength
     */
    protected static function sanitize_schema_basic($schema): array {
        if (!is_array($schema)) {
            return ['type' => 'object'];
        }
        $allowed = ['type', 'description', 'properties', 'required', 'items', 'enum', 'minimum', 'maximum', 'minLength', 'maxLength'];

        $clean = [];
        foreach ($allowed as $key) {
            if (!array_key_exists($key, $schema)) continue;
            if ($key === 'properties' && is_array($schema[$key])) {
                $clean[$key] = [];
                foreach ($schema[$key] as $prop_name => $prop_schema) {
                    $clean[$key][$prop_name] = self::sanitize_schema_basic($prop_schema);
                }
            } elseif ($key === 'items' && is_array($schema[$key])) {
                $clean[$key] = self::sanitize_schema_basic($schema[$key]);
            } else {
                $clean[$key] = $schema[$key];
            }
        }
        if (!isset($clean['type'])) $clean['type'] = 'object';
        return $clean;
    }

    /**
     * Force a value to JSON-object semantics when wp_json_encode would
     * otherwise serialize it as a JSON list.
     *
     * Background: PHP's wp_json_encode treats empty associative arrays
     * AND sequential numeric arrays as JSON `[]`. Some providers reject
     * `[]` where they expect `{}` (Gemini's "Proto field is not
     * repeating" error). This helper returns a stdClass for those cases
     * so the JSON output is `{}`.
     *
     * Non-empty assoc arrays serialize as objects naturally — no change.
     */
    protected static function ensure_json_object($value) {
        if (is_array($value)) {
            if (empty($value) || array_keys($value) === range(0, count($value) - 1)) {
                return (object) [];
            }
        }
        return $value;
    }

    // -------------------------------------------------------------------------
    // Live model discovery (M6.34).
    //
    // supported_models() is a hand-curated snapshot, and snapshots go stale:
    // when Groq retired its Llama line, three of the five entries — including
    // the saved model AND the default — pointed at models that no longer
    // existed, and every connection died with a 404 that named a model the
    // admin never picked. Each provider has a list-models API, so ask it.
    //
    // The live list is cached for 12 hours and available_models() below is
    // what the settings dropdown, the option sanitizer, the Registry and the
    // connection test all consult — one list, everywhere, so a retired model
    // disappears from the UI and from validation at the same moment.
    // -------------------------------------------------------------------------

    /** Transient key for this provider's cached live model list. */
    protected function live_models_transient(): string {
        return 'jovion_assistant_live_models_' . $this->id();
    }

    /** Cache a fetched model list. Called after any successful retrieve. */
    public function cache_live_models(array $models): void {
        $models = array_values(array_filter(array_map('strval', $models)));
        if (!empty($models)) {
            set_transient($this->live_models_transient(), $models, 12 * HOUR_IN_SECONDS);
        }
    }

    /**
     * The model list to offer AND to validate against.
     *
     * With a cached live list: curated models still alive come first, in
     * curated order (they carry the ordering and tool-support knowledge the
     * API cannot express), then any additional live models sorted after.
     * Curated entries the provider no longer serves are DROPPED — that is
     * the whole point.
     *
     * Without a cache (no key, fetch failed, feature unused): the curated
     * list, exactly as before. And if the intersection of curated and live
     * is empty, the filter has probably mis-fired on an API change, so fail
     * safe to the curated list rather than offer a possibly-garbage set.
     */
    public function available_models(): array {
        $curated = $this->supported_models();
        $live    = get_transient($this->live_models_transient());
        if (!is_array($live) || empty($live)) {
            return $curated;
        }
        $head = array_values(array_intersect($curated, $live));
        if (empty($head)) {
            return $curated;
        }
        $tail = array_values(array_diff($live, $curated));
        sort($tail);
        return array_merge($head, $tail);
    }

    /**
     * default_model() with the same staleness guard: if the hardcoded
     * default has been retired, recommend the first model that still exists
     * instead of a 404.
     */
    public function effective_default_model(): string {
        $available = $this->available_models();
        $default   = $this->default_model();
        if (in_array($default, $available, true) || empty($available)) {
            return $default;
        }
        return $available[0];
    }

    /**
     * Fetch and cache the live list if it is due. Called from the settings
     * screen render — never from a front-end or validation path, which only
     * ever read the cache. A failed fetch is remembered for 15 minutes so a
     * provider outage cannot add its timeout to every settings page load.
     */
    public function maybe_refresh_live_models(): void {
        if (!method_exists($this, 'retrieve_models')) {
            return;
        }
        if ($this->allows_custom_models()) {
            return; // Local: free-text model field, list is only a suggestion
        }
        if (is_array(get_transient($this->live_models_transient()))) {
            return; // cache still fresh
        }
        if (get_transient($this->live_models_transient() . '_fail')) {
            return; // recent failure — don't stall the page again yet
        }
        $key = Jovion_Assistant_AI_Provider_Registry::get_api_key_for($this->id());
        if ($key === '') {
            return;
        }
        $models = $this->retrieve_models(['api_key' => $key]);
        if (!is_wp_error($models) && is_array($models) && !empty($models)) {
            $this->cache_live_models($models);
        } else {
            set_transient($this->live_models_transient() . '_fail', 1, 15 * MINUTE_IN_SECONDS);
        }
    }

    /**
     * Shared GET + JSON decode for the list-models endpoints.
     * Returns decoded array or WP_Error, matching provider-local's style.
     */
    protected function http_get_json(string $url, array $headers) {
        $response = wp_remote_get($url, [
            'timeout'   => 10,
            'headers'   => $headers,
            'sslverify' => true,
        ]);
        if (is_wp_error($response)) {
            return new WP_Error(
                'jovion_models_unreachable',
                sprintf(
                    /* translators: %s: transport error message. */
                    __('Could not reach the provider: %s', 'jovion-assistant'),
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
                    __('The provider returned HTTP %d when listing models. Check the API key.', 'jovion-assistant'),
                    $code
                )
            );
        }
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($body)) {
            return new WP_Error(
                'jovion_models_unrecognized',
                __('The provider replied, but not with a recognisable model list.', 'jovion-assistant')
            );
        }
        return $body;
    }
}
