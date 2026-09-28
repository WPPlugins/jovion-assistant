<?php
/**
 * JOVION AI provider: OpenAI.
 *
 * Implements the neutral provider interface against OpenAI's Chat
 * Completions API. Translates between the neutral message/tool format
 * and OpenAI's role-based message list with `tool_calls` and
 * `tool` role responses.
 *
 * OpenAI quirks handled here:
 *   - System prompt is a regular message with role='system' at the
 *     start of the messages list (not a separate field like Gemini).
 *   - Tool calls are returned in `message.tool_calls[]` with id +
 *     function.name + function.arguments (a JSON-encoded STRING that
 *     must be json_decoded before use — different from Gemini's
 *     already-parsed args object).
 *   - Tool results go back as role='tool' messages with tool_call_id
 *     pointing to the assistant's tool_call id.
 *   - finish_reason values: 'stop', 'tool_calls', 'length' (max tokens),
 *     'content_filter', 'function_call' (deprecated form).
 *   - Tool names must match `[a-zA-Z0-9_-]{1,64}`. We already encode
 *     'jovion-assistant/site-health' → 'jovion_assistant__site_health'
 *     (same encoding as Gemini); both fit the regex.
 *   - Pricing model: pay-as-you-go from the first request. No free tier.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

class Jovion_Assistant_AI_Provider_OpenAI extends Jovion_Assistant_AI_Provider_Base {

    const API_ENDPOINT = 'https://api.openai.com/v1/chat/completions';

    public function id(): string {
        return 'openai';
    }

    public function label(): string {
        return __('OpenAI', 'jovion-assistant');
    }

    public function default_model(): string {
        // gpt-5.4-mini: OpenAI's current-generation budget tier as of
        // May 2026, ~$0.75/1M input. Strong tool-calling reliability,
        // fast latency. Best default for agency-grade workflows where
        // request volume matters more than absolute peak quality.
        return 'gpt-5.4-mini';
    }

    public function supported_models(): array {
        // Current OpenAI lineup, May 2026. Ordered cheap → premium so
        // the model picker dropdown reads naturally top-to-bottom.
        return [
            'gpt-5.4-nano',  // $0.20/$1.25 per 1M — ultra-budget routing
            'gpt-5.4-mini',  // $0.75/$4.50 — recommended default
            'gpt-5.4',       // $2.50/$15 — production workhorse, 1M context
            'gpt-5.5',       // $5/$30 — flagship, peak quality
            'gpt-4o-mini',   // $0.15/$0.60 — legacy budget tier
            'gpt-4o',        // grandfathered, $2.50/$10 — legacy multimodal
            // M6.10: retired from ChatGPT (Feb 2026) but still served by
            // the API. Kept for admins pinned to these for cost or
            // reproducibility reasons.
            'gpt-5-mini',    // legacy budget reasoning hybrid
            'gpt-5',         // legacy flagship (Aug 2025 gen)
            'o3',            // legacy deep-reasoning; no temperature param
        ];
    }

    // -------------------------------------------------------------------------
    // Main entry point
    // -------------------------------------------------------------------------

    public function send_request(array $messages, array $tools, array $config) {
        $api_key = (string) ($config['api_key'] ?? '');
        if ($api_key === '' && $this->requires_api_key()) {
            return new WP_Error(
                'missing_api_key',
                /* translators: %s: provider name */
                sprintf(__('%s API key is missing.', 'jovion-assistant'), $this->label())
            );
        }

        $model       = (string) ($config['model'] ?? $this->default_model());
        $temperature = isset($config['temperature']) ? (float) $config['temperature'] : 0.7;
        // OpenAI's max_tokens applies to OUTPUT only. GPT-4o-mini supports
        // up to ~16k output tokens, GPT-4o up to ~16k. Match Gemini's
        // 8192 default since that's what the agent loop sizing assumes
        // (long blog posts inside tool args).
        $max_tokens  = isset($config['max_tokens']) ? (int) $config['max_tokens'] : 8192;
        $system      = (string) ($config['system'] ?? '');

        $payload = [
            'model'    => $model,
            'messages' => $this->messages_to_openai($messages, $system),
        ];
        // M6.10: o-series reasoning models (o3, o4-mini, ...) reject the
        // `temperature` param and require `max_completion_tokens` in
        // place of the deprecated `max_tokens`. Everything else keeps
        // the classic params.
        if ($this->is_reasoning_model($model)) {
            $payload['max_completion_tokens'] = $max_tokens;
        } else {
            $payload['temperature'] = $temperature;
            $payload['max_tokens']  = $max_tokens;
        }
        if (!empty($tools)) {
            $payload['tools']       = $this->tools_to_openai($tools);
            $payload['tool_choice'] = 'auto';
        }

        $raw = $this->http_post($api_key, $payload, count($tools));  // endpoint via $this->api_endpoint()
        if (is_wp_error($raw)) return $raw;

        return $this->openai_response_to_neutral($raw);
    }

    /** OpenAI-compatible servers stream natively (Local/Groq inherit this). */
    public function supports_streaming(): bool {
        return true;
    }

    /**
     * M6.24.0: full agentic streaming request. Same contract as
     * send_request() — returns the neutral {function_calls, text_reply,
     * finish_reason} array — but makes the HTTP call with stream:true and
     * reads the response incrementally. The point isn't incremental UI here;
     * it's that bytes flow from the origin during generation, so a slow
     * local model behind a tunnel doesn't sit SILENT past the edge's ~100s
     * limit and get cut (HTTP 524). This is what lets a CPU model complete a
     * tool round through Cloudflare. Streamed tool-call deltas are assembled
     * back into a normal message and handed to the existing neutral parser,
     * so behaviour downstream is identical to the non-streaming path.
     */
    public function send_request_streamed(array $messages, array $tools, array $config, $on_token = null, $on_tick = null) {
        $api_key = (string) ($config['api_key'] ?? '');
        if ($api_key === '' && $this->requires_api_key()) {
            return new WP_Error(
                'missing_api_key',
                /* translators: %s: provider name */
                sprintf(__('%s API key is missing.', 'jovion-assistant'), $this->label())
            );
        }

        $model       = (string) ($config['model'] ?? $this->default_model());
        $temperature = isset($config['temperature']) ? (float) $config['temperature'] : 0.7;
        $max_tokens  = isset($config['max_tokens']) ? (int) $config['max_tokens'] : $this->max_output_tokens();
        $system      = (string) ($config['system'] ?? '');

        $payload = [
            'model'    => $model,
            'messages' => $this->messages_to_openai($messages, $system),
            'stream'   => true,
        ];
        if ($this->is_reasoning_model($model)) {
            $payload['max_completion_tokens'] = $max_tokens;
        } else {
            $payload['temperature'] = $temperature;
            $payload['max_tokens']  = $max_tokens;
        }
        if (!empty($tools)) {
            $payload['tools']       = $this->tools_to_openai($tools);
            $payload['tool_choice'] = 'auto';
        }

        $headers = ['Content-Type: application/json'];
        if ($api_key !== '') {
            $headers[] = 'Authorization: Bearer ' . $api_key;
        }

        $text   = '';
        $finish = '';
        $tc_acc = []; // index => ['id','name','arguments'] accumulated across deltas

        $on_sse = function ($data) use (&$text, &$finish, &$tc_acc, $on_token) {
            $json = json_decode($data, true);
            if (!is_array($json) || !isset($json['choices'][0]) || !is_array($json['choices'][0])) {
                return;
            }
            $choice = $json['choices'][0];
            $delta  = isset($choice['delta']) && is_array($choice['delta']) ? $choice['delta'] : [];

            if (isset($delta['content']) && is_string($delta['content'])) {
                $text .= $delta['content'];
                // M6.25.0: forward each text fragment to the live browser
                // stream when the caller (the SSE chat endpoint) provides a
                // sink. Tool-call deltas are NOT forwarded — they're internal.
                if (is_callable($on_token) && $delta['content'] !== '') {
                    $on_token($delta['content']);
                }
            }
            if (isset($delta['tool_calls']) && is_array($delta['tool_calls'])) {
                foreach ($delta['tool_calls'] as $d) {
                    if (!is_array($d)) { continue; }
                    $i = isset($d['index']) ? (int) $d['index'] : 0;
                    if (!isset($tc_acc[$i])) {
                        $tc_acc[$i] = ['id' => '', 'name' => '', 'arguments' => ''];
                    }
                    if (isset($d['id']) && is_string($d['id']) && $d['id'] !== '') {
                        $tc_acc[$i]['id'] = $d['id'];
                    }
                    if (isset($d['function']['name']) && is_string($d['function']['name'])) {
                        $tc_acc[$i]['name'] .= $d['function']['name'];
                    }
                    if (isset($d['function']['arguments']) && is_string($d['function']['arguments'])) {
                        $tc_acc[$i]['arguments'] .= $d['function']['arguments'];
                    }
                }
            }
            if (isset($choice['finish_reason']) && is_string($choice['finish_reason']) && $choice['finish_reason'] !== '') {
                $finish = $choice['finish_reason'];
            }
        };

        $result = $this->stream_sse_request($this->api_endpoint(), $headers, $payload, $on_sse, $on_tick);
        if (is_wp_error($result)) {
            return $result;
        }
        if ($result['code'] >= 400) {
            $msg = '';
            $j = json_decode(trim($result['raw']), true);
            if (is_array($j) && isset($j['error']['message'])) {
                $msg = (string) $j['error']['message'];
            }
            return new WP_Error(
                'stream_http_' . $result['code'],
                /* translators: %1$s: provider name, %2$d: HTTP status code, %3$s: error message from the provider */
                sprintf(__('%1$s API error (HTTP %2$d). %3$s', 'jovion-assistant'), $this->label(), $result['code'], $msg)
            );
        }

        // Reassemble a non-streaming response shape and reuse the existing
        // neutral parser, so tool-call handling is identical to send_request.
        ksort($tc_acc);
        $message = ['role' => 'assistant', 'content' => $text];
        $assembled_tcs = [];
        foreach ($tc_acc as $t) {
            if ($t['name'] === '') { continue; }
            $assembled_tcs[] = [
                'id'       => $t['id'],
                'type'     => 'function',
                'function' => ['name' => $t['name'], 'arguments' => $t['arguments']],
            ];
        }
        if ($assembled_tcs !== []) {
            $message['tool_calls'] = $assembled_tcs;
        }

        $raw = ['choices' => [['message' => $message, 'finish_reason' => $finish]]];
        return $this->openai_response_to_neutral($raw);
    }

    /**
     * M6.20.1 (Slice 2a): streaming variant of send_request for any
     * OpenAI-compatible server (Ollama, LM Studio, OpenAI). Where
     * send_request()/http_post() use wp_remote_post and block until the
     * full body arrives, this reads the reply as it streams in and
     * fires $on_delta($text) for each token as it lands — which is what
     * keeps the connection from sitting silent past Cloudflare's ~100s edge
     * timeout on slow local models.
     *
     * Transport: stream_sse_request() — the WordPress HTTP API, read as it
     * arrives through the http_api_curl hook.
     *
     * ADDITIVE — no existing path calls this yet. Slice 2a ships it behind a
     * test endpoint (rest_stream_test); the chat path and agent loop adopt
     * it in later sub-slices. Tool-call delta accumulation is deferred: for
     * now only text deltas stream (tools may be passed but their streamed
     * call-deltas aren't reassembled here).
     *
     * @param array    $messages Neutral message list.
     * @param array    $tools    Neutral tool list (sent if non-empty).
     * @param array    $config   { api_key?, model?, temperature?, max_tokens?, system? }
     * @param callable $on_delta function(string $text): void — called per token.
     * @return string|WP_Error  Fully-assembled reply text, or WP_Error.
     */
    public function send_request_streaming(array $messages, array $tools, array $config, callable $on_delta) {
        $api_key = (string) ($config['api_key'] ?? '');
        if ($api_key === '' && $this->requires_api_key()) {
            return new WP_Error(
                'missing_api_key',
                /* translators: %s: provider name */
                sprintf(__('%s API key is missing.', 'jovion-assistant'), $this->label())
            );
        }

        $model       = (string) ($config['model'] ?? $this->default_model());
        $temperature = isset($config['temperature']) ? (float) $config['temperature'] : 0.7;
        $max_tokens  = isset($config['max_tokens']) ? (int) $config['max_tokens'] : 8192;
        $system      = (string) ($config['system'] ?? '');

        $payload = [
            'model'    => $model,
            'messages' => $this->messages_to_openai($messages, $system),
            'stream'   => true,
        ];
        if ($this->is_reasoning_model($model)) {
            $payload['max_completion_tokens'] = $max_tokens;
        } else {
            $payload['temperature'] = $temperature;
            $payload['max_tokens']  = $max_tokens;
        }
        if (!empty($tools)) {
            $payload['tools']       = $this->tools_to_openai($tools);
            $payload['tool_choice'] = 'auto';
        }

        // Only attach Authorization when a key is set — bare Ollama / LM
        // Studio run unauthenticated and reject an empty bearer.
        $headers = ['Content-Type: application/json'];
        if ($api_key !== '') {
            $headers[] = 'Authorization: Bearer ' . $api_key;
        }

        $assembled = '';
        $on_sse = function (string $data) use (&$assembled, $on_delta) {
            $json = json_decode($data, true);
            if (!is_array($json)) {
                return;
            }
            $delta = isset($json['choices'][0]['delta']['content'])
                ? (string) $json['choices'][0]['delta']['content']
                : '';
            if ($delta !== '') {
                $assembled .= $delta;
                call_user_func($on_delta, $delta);
            }
        };

        $result = $this->stream_sse_request($this->api_endpoint(), $headers, $payload, $on_sse);
        if (is_wp_error($result)) {
            return $result;
        }
        $code    = (int) $result['code'];
        $raw_all = (string) $result['raw'];

        if ($code >= 400) {
            // Error responses arrive as a single JSON body (not a stream),
            // so it sits in $raw_all rather than $assembled. Surface it.
            $msg = '';
            $j   = json_decode(trim($raw_all), true);
            if (is_array($j) && isset($j['error']['message'])) {
                $msg = (string) $j['error']['message'];
            }
            return new WP_Error(
                'stream_http_' . $code,
                /* translators: %1$d: HTTP status code, %2$s: error message from the provider */
                sprintf(__('The server returned HTTP %1$d. %2$s', 'jovion-assistant'), $code, $msg)
            );
        }

        return $assembled;
    }

    // -------------------------------------------------------------------------
    // Translation: neutral messages → OpenAI messages
    // -------------------------------------------------------------------------

    /**
     * Convert the neutral message list to OpenAI's role-based shape.
     * OpenAI conventions:
     *   - System: {role: 'system', content: '...'} (first item)
     *   - User text: {role: 'user', content: '...'}
     *   - Assistant text: {role: 'assistant', content: '...'}
     *   - Assistant tool calls: {role: 'assistant', content: null|'',
     *       tool_calls: [{id, type:'function', function: {name, arguments}}]}
     *   - Tool results: {role: 'tool', tool_call_id, content: '<json string>'}
     *
     * M5.08: tool_call IDs come from the neutral message format directly
     * (assigned by the agent loop). Pre-M5.08 we synthesized them here by
     * mapping ability_name → id, which broke when the same tool was
     * called twice in one turn — the second overwrote the first and the
     * tool_result for the first got misattributed. The neutral-format
     * IDs are unique per call-position-within-turn, so duplicate-tool
     * cases work correctly.
     */
    private function messages_to_openai(array $messages, string $system): array {
        $out = [];

        // System prompt is a regular first-position message in OpenAI's shape.
        if ($system !== '') {
            $out[] = ['role' => 'system', 'content' => $system];
        }

        foreach ($messages as $msg) {
            $role = $msg['role'] ?? '';
            if ($role === 'system') continue;  // handled above

            // Assistant turn with tool calls.
            if ($role === 'assistant' && !empty($msg['tool_calls'])) {
                $tool_calls = [];
                foreach ($msg['tool_calls'] as $tc) {
                    $name = (string) ($tc['name'] ?? '');
                    // Use the ID from the agent loop. Fall back to a
                    // synthesized one only if the neutral format
                    // somehow shipped an empty id (defensive — the
                    // agent loop always provides one post-M5.08).
                    $id = (string) ($tc['id'] ?? '');
                    if ($id === '') {
                        $id = 'call_' . substr(md5(wp_json_encode($tc)), 0, 8);
                    }
                    $tool_calls[] = [
                        'id'       => $id,
                        'type'     => 'function',
                        'function' => [
                            'name'      => $this->ability_to_function_name($name),
                            // OpenAI requires arguments as a JSON STRING,
                            // not an object. wp_json_encode handles the
                            // empty case ('{}') correctly here because
                            // we don't have the same proto-array issue.
                            'arguments' => wp_json_encode((object) ($tc['arguments'] ?? [])),
                        ],
                    ];
                }
                $out[] = [
                    'role'       => 'assistant',
                    // content can be null/empty when the assistant ONLY
                    // made tool calls (no narrative reply alongside).
                    'content'    => (string) ($msg['content'] ?? ''),
                    'tool_calls' => $tool_calls,
                ];
                continue;
            }

            // User turn with tool results.
            if ($role === 'user' && !empty($msg['tool_results'])) {
                foreach ($msg['tool_results'] as $tr) {
                    // M5.08: same ID the matching tool_call used.
                    $id = (string) ($tr['id'] ?? '');
                    if ($id === '') {
                        // Defensive fallback for any caller that hasn't
                        // populated id; uses name + result hash so it's
                        // at least stable across re-renders of the same
                        // conversation.
                        $id = 'call_' . substr(md5((string) ($tr['name'] ?? '') . wp_json_encode($tr['result'] ?? [])), 0, 8);
                    }
                    $out[] = [
                        'role'         => 'tool',
                        'tool_call_id' => $id,
                        // Tool result is a string in OpenAI's shape.
                        // JSON-encode the structured result.
                        'content'      => wp_json_encode($tr['result'] ?? []),
                    ];
                }
                continue;
            }

            // M6.29.22: user turn carrying attached images. The chat-completions
            // shape takes a content ARRAY of typed parts, with images as
            // data-URI image_url entries. Inherited unchanged by Groq and by
            // Local (Ollama / LM Studio both accept this shape), so a vision
            // model served locally works through exactly the same path.
            if ($role === 'user' && !empty($msg['images']) && is_array($msg['images'])) {
                $parts = [];
                foreach ($msg['images'] as $img) {
                    if (empty($img['mime']) || empty($img['data'])) continue;
                    $parts[] = [
                        'type'      => 'image_url',
                        'image_url' => [
                            'url' => 'data:' . (string) $img['mime'] . ';base64,' . (string) $img['data'],
                        ],
                    ];
                }
                if ($parts !== []) {
                    $text = (string) ($msg['content'] ?? '');
                    if ($text !== '') {
                        $parts[] = ['type' => 'text', 'text' => $text];
                    }
                    $out[] = ['role' => 'user', 'content' => $parts];
                    continue;
                }
            }

            // Plain user or assistant text.
            $content = (string) ($msg['content'] ?? '');
            if ($content === '') continue;
            $out[] = [
                'role'    => ($role === 'assistant') ? 'assistant' : 'user',
                'content' => $content,
            ];
        }

        return $out;
    }

    // -------------------------------------------------------------------------
    // Translation: neutral tools → OpenAI tools
    // -------------------------------------------------------------------------

    /**
     * Convert neutral tool list to OpenAI's tools shape:
     *   [{type: 'function', function: {name, description, parameters}}, ...]
     */
    private function tools_to_openai(array $tools): array {
        $out = [];
        foreach ($tools as $tool) {
            $name        = (string) ($tool['name'] ?? '');
            $description = (string) ($tool['description'] ?? '');
            $parameters  = $tool['parameters'] ?? null;
            if ($name === '') continue;
            $out[] = [
                'type'     => 'function',
                'function' => [
                    'name'        => $this->ability_to_function_name($name),
                    'description' => $description,
                    // OpenAI accepts a richer JSON Schema subset than
                    // Gemini, but the basic sanitization in the base
                    // class still applies (strip additionalProperties,
                    // $schema, etc).
                    'parameters'  => self::sanitize_schema_basic($parameters),
                ],
            ];
        }
        return $out;
    }

    // -------------------------------------------------------------------------
    // Translation: OpenAI response → neutral
    // -------------------------------------------------------------------------

    /**
     * Parse OpenAI's Chat Completions response shape into the neutral
     * response.
     */
    private function openai_response_to_neutral(array $raw): array {
        $choice = $raw['choices'][0] ?? null;
        if (!is_array($choice)) {
            return [
                'function_calls' => [],
                'text_reply'     => '',
                'finish_reason'  => 'other',
                'usage'          => $this->extract_usage($raw),
                'raw'            => $raw,
            ];
        }

        $message = $choice['message'] ?? [];
        $text    = (string) ($message['content'] ?? '');

        $function_calls = [];
        foreach (($message['tool_calls'] ?? []) as $tc) {
            $fn = $tc['function'] ?? [];
            $name_raw = (string) ($fn['name'] ?? '');
            $args_str = (string) ($fn['arguments'] ?? '');
            // OpenAI returns arguments as a JSON-encoded string. Decode
            // back to array; if decoding fails (malformed function call),
            // pass an empty array and let the agent loop's safety
            // handling surface the issue.
            $args = json_decode($args_str, true);
            if (!is_array($args)) $args = [];
            $function_calls[] = [
                'name'      => $this->function_name_to_neutral($name_raw),
                'arguments' => $args,
            ];
        }

        return [
            'function_calls' => $function_calls,
            'text_reply'     => trim($text),
            'finish_reason'  => $this->map_finish_reason(
                (string) ($choice['finish_reason'] ?? ''),
                !empty($function_calls)
            ),
            'usage'          => $this->extract_usage($raw),
            'raw'            => $raw,
        ];
    }

    /**
     * Map OpenAI's finish_reason values to the neutral codes.
     */
    private function map_finish_reason(string $openai_reason, bool $has_function_calls): string {
        if ($has_function_calls) return 'tool_calls';
        switch ($openai_reason) {
            case 'stop':            return 'stop';
            case 'tool_calls':      return 'tool_calls';
            case 'length':          return 'max_tokens';
            case 'content_filter':  return 'safety';
            // 'function_call' is deprecated but still possible from
            // older endpoint shapes — treat as tool_calls equivalent.
            case 'function_call':   return 'tool_calls';
            case '':                return 'other';
            default:                return 'other';
        }
    }

    /**
     * Extract token counts. OpenAI exposes these under `usage`:
     *   prompt_tokens, completion_tokens, total_tokens.
     */
    private function extract_usage(array $raw): array {
        $u = $raw['usage'] ?? [];
        return [
            'input_tokens'  => isset($u['prompt_tokens']) ? (int) $u['prompt_tokens'] : null,
            'output_tokens' => isset($u['completion_tokens']) ? (int) $u['completion_tokens'] : null,
        ];
    }

    // -------------------------------------------------------------------------
    // Tool name conversion (same scheme as Gemini)
    // -------------------------------------------------------------------------

    private function ability_to_function_name(string $ability_name): string {
        return str_replace(['/', '-'], ['__', '_'], $ability_name);
    }

    private function function_name_to_neutral(string $function_name): string {
        if (strpos($function_name, '__') === false) return $function_name;
        [$prefix, $rest] = explode('__', $function_name, 2);
        return str_replace('_', '-', $prefix) . '/' . str_replace('_', '-', $rest);
    }

    // -------------------------------------------------------------------------
    // HTTP transport
    // -------------------------------------------------------------------------

    /**
     * POST to /v1/chat/completions. Returns parsed body on success or
     * WP_Error. OpenAI returns useful error messages in the response
     * body when status != 200 — we propagate those so the admin sees
     * "invalid_api_key" / "model_not_found" / "insufficient_quota"
     * instead of just "HTTP 401".
     */
    /**
     * M6.10 subclass seams. Groq and the Local (Ollama / LM Studio)
     * providers reuse this class's full OpenAI-compatible translation
     * layer and override only these.
     */
    /**
     * M6.19 Vision. GPT-4o-class models accept images as data-URI
     * content parts. Groq and Local inherit this implementation —
     * their OpenAI-compatible endpoints use the same shape (Groq:
     * llama-4-scout and other vision models; Local: llava etc.). If
     * the selected model lacks vision the upstream 4xx error is
     * surfaced verbatim so the admin sees the real reason.
     */
    public function supports_vision(): bool {
        return true;
    }

    public function send_vision_request(string $prompt, string $mime, string $base64_data, array $config) {
        $api_key = (string) ($config['api_key'] ?? '');
        if ($api_key === '' && $this->requires_api_key()) {
            return new WP_Error(
                'missing_api_key',
                /* translators: %s: provider name */
                sprintf(__('%s API key is missing.', 'jovion-assistant'), $this->label())
            );
        }
        $model      = (string) ($config['model'] ?? $this->default_model());
        $max_tokens = isset($config['max_tokens']) ? (int) $config['max_tokens'] : 1024;
        $system     = (string) ($config['system'] ?? '');

        $messages = [];
        if ($system !== '') {
            $messages[] = ['role' => 'system', 'content' => $system];
        }
        $messages[] = [
            'role'    => 'user',
            'content' => [
                ['type' => 'text', 'text' => $prompt],
                ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $mime . ';base64,' . $base64_data]],
            ],
        ];

        $payload = ['model' => $model, 'messages' => $messages];
        if ($this->is_reasoning_model($model)) {
            $payload['max_completion_tokens'] = $max_tokens;
        } else {
            $payload['max_tokens'] = $max_tokens;
        }

        $raw = $this->http_post($api_key, $payload);
        if (is_wp_error($raw)) return $raw;
        return $this->openai_response_to_neutral($raw);
    }

    protected function api_endpoint(): string {
        return self::API_ENDPOINT;
    }
    protected function requires_api_key(): bool {
        return true;
    }

    protected function request_timeout(): int {
        return 60;
    }
    protected function is_reasoning_model(string $model): bool {
        // o3, o4-mini, o3-pro... — bare 'o' + digit prefix.
        return (bool) preg_match('/^o\\d/', $model);
    }

    protected function http_post(string $api_key, array $payload, int $tool_count = -1) {
        $response = wp_remote_post($this->api_endpoint(), [
            'timeout' => $this->request_timeout(),
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $api_key,
            ],
            'body'    => wp_json_encode($payload),
        ]);
        if (is_wp_error($response)) return $response;

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($code !== 200) {
            // M6.19.32: a 413 means the request exceeded the provider's
            // tokens-per-minute / size window (common on Groq's free tier,
            // which caps TPM low for large models). Give a clear, actionable
            // message rather than the raw API error.
            if ($code === 413) {
                // M6.19.34: surface the provider's REAL numbers. Groq's 413
                // body reports the actual limit and requested token count
                // (e.g. "Limit 12000, Requested 29874") — the single most
                // useful diagnostic. We were discarding it. Extract and show
                // it, plus how many tools JOVION sent this request, so the
                // error is a live readout instead of a generic message.
                $detail = '';
                $raw = isset($data['error']['message']) ? (string) $data['error']['message'] : '';
                if (preg_match('/Limit\s+(\d+),\s*Requested\s+(\d+)/i', $raw, $m)) {
                    /* translators: %1$s: token count, %2$s: name */
                    $detail = sprintf(__(' Limit %1$s tokens/min, this request needed %2$s.', 'jovion-assistant'), number_format((int) $m[1]), number_format((int) $m[2]));
                }
                $tool_note = '';
                if ($tool_count >= 0) {
                    $ver = defined('JOVION_ASSISTANT_VERSION') ? JOVION_ASSISTANT_VERSION : '?';
                    $reason = class_exists('Jovion_Assistant_Tool_Selector') ? Jovion_Assistant_Tool_Selector::$last_reason : 'no-selector';
                    /* translators: %1$s: build identifier, %2$d: number of tool definitions, %3$s: filter name */
                    $tool_note = sprintf(__(' (Build %1$s; JOVION sent %2$d tool definitions this request; filter: %3$s.)', 'jovion-assistant'), $ver, $tool_count, $reason);
                }
                return new WP_Error(
                    $this->id() . '_request_too_large',
                    sprintf(
                        /* translators: %1$s: provider name, %2$s: name, %3$s: name */
                        __('%1$s rejected the request as too large for its per-minute token limit.%2$s%3$s This is a provider limit, not a JOVION error. Add billing to Groq to raise the limit, or switch to a provider with a larger window (Setup tab).', 'jovion-assistant'),
                        $this->label(),
                        $detail,
                        $tool_note
                    )
                );
            }
            $msg = sprintf(/* translators: 1: provider name, 2: HTTP status code */ __('%1$s API error (HTTP %2$d)', 'jovion-assistant'), $this->label(), $code);
            if (isset($data['error']['message'])) {
                $msg .= ': ' . $data['error']['message'];
            } elseif (isset($data['error']['type'])) {
                $msg .= ': ' . $data['error']['type'];
            }
            return new WP_Error($this->id() . '_api_error', $msg);
        }
        if (!is_array($data)) {
            return new WP_Error($this->id() . '_bad_response', sprintf(/* translators: %s: provider name */ __('%s returned a non-JSON response.', 'jovion-assistant'), $this->label()));
        }
        return $data;
    }

    /**
     * Live model discovery (M6.34). OpenAI's /v1/models lists EVERYTHING —
     * embeddings, Whisper, TTS, DALL-E, moderation, realtime — so the
     * filter keeps only the chat-completions families (gpt-*, o-series,
     * chatgpt-*) and drops ids whose suffix marks another modality or an
     * API this plugin does not speak (audio/realtime/responses-only
     * tools like codex and computer-use, and -instruct, which is the
     * legacy completions API).
     *
     * Groq overrides this: its endpoint is OpenAI-shaped but its catalogue
     * needs a different filter.
     */
    public function retrieve_models(array $config = []) {
        $api_key = trim((string) ($config['api_key'] ?? ''));
        if ($api_key === '') {
            return new WP_Error('jovion_models_no_key', __('An API key is required to list models.', 'jovion-assistant'));
        }

        $body = $this->http_get_json('https://api.openai.com/v1/models', [
            'Authorization' => 'Bearer ' . $api_key,
        ]);
        if (is_wp_error($body)) {
            return $body;
        }

        $models = [];
        foreach ((array) ($body['data'] ?? []) as $m) {
            $id = (string) ($m['id'] ?? '');
            if ($id === '' || !preg_match('/^(gpt-|o\d|chatgpt-)/', $id)) {
                continue;
            }
            if (preg_match('/audio|realtime|search|transcribe|tts|whisper|embedding|moderation|dall-e|image|instruct|codex|computer-use|deep-research/', $id)) {
                continue;
            }
            $models[] = $id;
        }
        return array_values(array_unique($models));
    }
}
