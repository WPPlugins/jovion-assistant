<?php
/**
 * JOVION AI provider: Google Gemini.
 *
 * Implements the neutral provider interface against Google's Gemini
 * generateContent endpoint. Translates between the agent loop's neutral
 * format and Gemini's contents/parts/functionCall shape.
 *
 * Gemini quirks handled here:
 *   - functionCall.args MUST serialize as JSON object (not list), or
 *     Gemini rejects the next request with "Proto field is not repeating".
 *     ensure_json_object() forces {} for empty/numeric-keyed arrays.
 *   - Schema must drop `additionalProperties` and other fields Gemini
 *     doesn't support.
 *   - Tool names must match `[a-zA-Z_][a-zA-Z0-9_]*`, so we convert
 *     'jovion-assistant/site-health' to 'jovion_assistant__site_health'
 *     for the request and reverse on the response.
 *   - Tool result turns must use role='user' (Gemini convention).
 *   - finishReason values are vendor-specific: MAX_TOKENS, SAFETY,
 *     RECITATION, MALFORMED_FUNCTION_CALL — mapped to neutral codes.
 *   - Sometimes Gemini sends bare local tool names without our
 *     namespace prefix (e.g. 'generate_image_for_post' instead of
 *     'jovion_assistant__generate_image_for_post'). The agent loop's
 *     name resolver handles this; we just pass the raw name through.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

class Jovion_Assistant_AI_Provider_Gemini extends Jovion_Assistant_AI_Provider_Base {

    const API_BASE = 'https://generativelanguage.googleapis.com/v1beta/models/';

    public function id(): string {
        return 'gemini';
    }

    public function label(): string {
        return __('Google Gemini', 'jovion-assistant');
    }

    public function default_model(): string {
        // M6.28: gemini-3.1-flash-lite is the suggested default. On Google AI
        // Studio's free tier it carries by far the highest daily request cap —
        // 500 RPD / 15 RPM, versus just 20 RPD / 5 RPM on 2.5 Flash, 3 Flash,
        // and 3.5 Flash (confirmed against a live free-tier console, June 2026;
        // these run well below Google's *published* numbers). For JOVION's
        // "bring your own free key" positioning, 25x the daily quota matters
        // more than the extra reasoning of a full Flash model. Admins who
        // enable billing can switch to 3.5 Flash for stronger agentic tool use.
        // 1M context; implicit context caching applies the same as elsewhere.
        return 'gemini-3.1-flash-lite';
    }

    public function supported_models(): array {
        // Current Gemini lineup (June 2026). Free-tier daily caps vary a LOT by
        // model and run far below Google's published numbers: a live free-tier
        // console showed 500 RPD for 3.1 Flash Lite but only 20 RPD for 2.5
        // Flash / 3 Flash / 3.5 Flash. Pro models are paid-only (billing
        // required). Order = suggested first.
        return [
            'gemini-3.1-flash-lite',  // 500 RPD free tier — suggested default, highest free quota
            'gemini-2.5-flash-lite',  // $0.10/$0.40 — ultra-budget
            'gemini-2.5-flash',       // $0.30/$2.50 — 20 RPD free tier
            'gemini-3-flash',         // newer flash gen, faster + higher quality
            'gemini-3.5-flash',       // M6.10: current flash flagship, best agentic tool use (billing recommended)
            'gemini-2.5-pro',         // $1.25/$10 — paid only, deep reasoning
            'gemini-3.1-pro',         // $2/$12 — paid only, current flagship
        ];
    }

    // -------------------------------------------------------------------------
    // Main entry point
    // -------------------------------------------------------------------------

    public function send_request(array $messages, array $tools, array $config) {
        $api_key = (string) ($config['api_key'] ?? '');
        if ($api_key === '') {
            return new WP_Error('missing_api_key', __('Gemini API key is missing.', 'jovion-assistant'));
        }

        $model       = (string) ($config['model'] ?? $this->default_model());
        $temperature = isset($config['temperature']) ? (float) $config['temperature'] : 0.7;
        // Gemini Flash supports up to 8192 output tokens. We need this
        // headroom for tool calls that contain long content (e.g.
        // ~1000-word blog posts in Gutenberg markup inside a
        // create_blog_post_with_image call). See M4.42 for the diagnosis
        // that led to bumping this from 2048.
        $max_tokens  = isset($config['max_tokens']) ? (int) $config['max_tokens'] : 8192;
        $system      = (string) ($config['system'] ?? '');

        $payload = [
            'contents' => $this->messages_to_gemini_contents($messages),
            'generationConfig' => [
                'temperature'     => $temperature,
                'maxOutputTokens' => $max_tokens,
                'topP'            => 0.95,
            ],
            'safetySettings' => $this->default_safety_settings(),
        ];
        if ($system !== '') {
            $payload['system_instruction'] = ['parts' => [['text' => $system]]];
        }
        if (!empty($tools)) {
            $payload['tools'] = $this->tools_to_gemini_declarations($tools);
        }

        $raw = $this->http_post($model, $api_key, $payload);
        if (is_wp_error($raw)) return $raw;

        return $this->gemini_response_to_neutral($raw);
    }

    /** Gemini streams natively via streamGenerateContent. */
    public function supports_streaming(): bool {
        return true;
    }

    /**
     * M6.21.0: streaming variant. Gemini streams through
     * :streamGenerateContent with ?alt=sse, emitting `data:` SSE lines whose
     * candidates[0].content.parts[].text carry the incremental text. The key
     * goes in the x-goog-api-key header (not the URL) to keep it out of query
     * strings/logs. Text only; tool-call streaming out of scope. Returns
     * assembled text or WP_Error.
     */
    public function send_request_streaming(array $messages, array $tools, array $config, callable $on_delta) {
        $api_key = (string) ($config['api_key'] ?? '');
        if ($api_key === '') {
            return new WP_Error('missing_api_key', __('Gemini API key is missing.', 'jovion-assistant'));
        }

        $model       = (string) ($config['model'] ?? $this->default_model());
        $temperature = isset($config['temperature']) ? (float) $config['temperature'] : 0.7;
        $max_tokens  = isset($config['max_tokens']) ? (int) $config['max_tokens'] : 8192;
        $system      = (string) ($config['system'] ?? '');

        $payload = [
            'contents' => $this->messages_to_gemini_contents($messages),
            'generationConfig' => [
                'temperature'     => $temperature,
                'maxOutputTokens' => $max_tokens,
                'topP'            => 0.95,
            ],
            'safetySettings' => $this->default_safety_settings(),
        ];
        if ($system !== '') {
            $payload['system_instruction'] = ['parts' => [['text' => $system]]];
        }
        if (!empty($tools)) {
            $payload['tools'] = $this->tools_to_gemini_declarations($tools);
        }

        $url = self::API_BASE . rawurlencode($model) . ':streamGenerateContent?alt=sse';
        $headers = [
            'Content-Type: application/json',
            'x-goog-api-key: ' . $api_key,
        ];

        $assembled = '';
        $on_sse = function ($data) use (&$assembled, $on_delta) {
            $json = json_decode($data, true);
            if (!is_array($json) || !isset($json['candidates'][0]['content']['parts'])
                || !is_array($json['candidates'][0]['content']['parts'])) {
                return;
            }
            foreach ($json['candidates'][0]['content']['parts'] as $part) {
                if (isset($part['text']) && $part['text'] !== '') {
                    $piece = (string) $part['text'];
                    $assembled .= $piece;
                    call_user_func($on_delta, $piece);
                }
            }
        };

        $result = $this->stream_sse_request($url, $headers, $payload, $on_sse);
        if (is_wp_error($result)) {
            return $result;
        }
        if ($result['code'] >= 400) {
            $msg = '';
            $j = json_decode(trim($result['raw']), true);
            if (is_array($j)) {
                if (isset($j['error']['message'])) {
                    $msg = (string) $j['error']['message'];
                } elseif (isset($j[0]['error']['message'])) {
                    $msg = (string) $j[0]['error']['message'];
                }
            }
            return new WP_Error(
                'stream_http_' . $result['code'],
                /* translators: %1$d: HTTP status code, %2$s: error message from the provider */
                sprintf(__('Gemini returned HTTP %1$d. %2$s', 'jovion-assistant'), $result['code'], $msg)
            );
        }
        return $assembled;
    }

    /**
     * M6.25.2: full agentic streaming request for Gemini. Same contract as
     * send_request() — returns the neutral array — streaming the response and
     * (optionally) forwarding text fragments to $on_token for the live browser
     * UI. Accumulates streamed text parts and collects functionCall parts,
     * then reuses gemini_response_to_neutral() so tool handling is identical
     * to the blocking path.
     */
    public function send_request_streamed(array $messages, array $tools, array $config, $on_token = null, $on_tick = null) {
        $api_key = (string) ($config['api_key'] ?? '');
        if ($api_key === '') {
            return new WP_Error('missing_api_key', __('Gemini API key is missing.', 'jovion-assistant'));
        }

        $model       = (string) ($config['model'] ?? $this->default_model());
        $temperature = isset($config['temperature']) ? (float) $config['temperature'] : 0.7;
        $max_tokens  = isset($config['max_tokens']) ? (int) $config['max_tokens'] : 8192;
        $system      = (string) ($config['system'] ?? '');

        $payload = [
            'contents' => $this->messages_to_gemini_contents($messages),
            'generationConfig' => [
                'temperature'     => $temperature,
                'maxOutputTokens' => $max_tokens,
                'topP'            => 0.95,
            ],
            'safetySettings' => $this->default_safety_settings(),
        ];
        if ($system !== '') {
            $payload['system_instruction'] = ['parts' => [['text' => $system]]];
        }
        if (!empty($tools)) {
            $payload['tools'] = $this->tools_to_gemini_declarations($tools);
        }

        $url = self::API_BASE . rawurlencode($model) . ':streamGenerateContent?alt=sse';
        $headers = [
            'Content-Type: application/json',
            'x-goog-api-key: ' . $api_key,
        ];

        $text   = '';
        $fcs    = [];
        $finish = '';

        $on_sse = function ($data) use (&$text, &$fcs, &$finish, $on_token) {
            $json = json_decode($data, true);
            if (!is_array($json) || !isset($json['candidates'][0]) || !is_array($json['candidates'][0])) {
                return;
            }
            $cand = $json['candidates'][0];
            if (isset($cand['content']['parts']) && is_array($cand['content']['parts'])) {
                foreach ($cand['content']['parts'] as $part) {
                    if (isset($part['functionCall']) && is_array($part['functionCall'])) {
                        // M6.28.1: keep the whole part so the sibling
                        // thoughtSignature (Gemini 3.x) survives reassembly.
                        $entry = ['functionCall' => $part['functionCall']];
                        if (isset($part['thoughtSignature'])) {
                            $entry['thoughtSignature'] = $part['thoughtSignature'];
                        }
                        $fcs[] = $entry;
                    } elseif (isset($part['text']) && is_string($part['text']) && $part['text'] !== '') {
                        $text .= $part['text'];
                        if (is_callable($on_token)) {
                            $on_token($part['text']);
                        }
                    }
                }
            }
            if (isset($cand['finishReason']) && is_string($cand['finishReason']) && $cand['finishReason'] !== '') {
                $finish = $cand['finishReason'];
            }
        };

        $result = $this->stream_sse_request($url, $headers, $payload, $on_sse, $on_tick);
        if (is_wp_error($result)) {
            return $result;
        }
        if ($result['code'] >= 400) {
            $msg = '';
            $j = json_decode(trim($result['raw']), true);
            if (is_array($j)) {
                if (isset($j['error']['message'])) {
                    $msg = (string) $j['error']['message'];
                } elseif (isset($j[0]['error']['message'])) {
                    $msg = (string) $j[0]['error']['message'];
                }
            }
            return new WP_Error(
                'stream_http_' . $result['code'],
                /* translators: %1$d: HTTP status code, %2$s: error message from the provider */
                sprintf(__('Gemini returned HTTP %1$d. %2$s', 'jovion-assistant'), $result['code'], $msg)
            );
        }

        // Reassemble the parts array the blocking parser expects. $fcs now
        // holds full parts ({functionCall, thoughtSignature?}) so the signature
        // reaches gemini_response_to_neutral().
        $parts = [];
        if ($text !== '') {
            $parts[] = ['text' => $text];
        }
        foreach ($fcs as $fcPart) {
            $parts[] = $fcPart;
        }
        $raw = ['candidates' => [['content' => ['parts' => $parts], 'finishReason' => $finish]]];
        return $this->gemini_response_to_neutral($raw);
    }

    /**
     * M6.19 Vision. Gemini takes images as inline_data parts beside the
     * text part. Same safety settings and parser as text requests.
     */
    public function supports_vision(): bool {
        return true;
    }

    public function send_vision_request(string $prompt, string $mime, string $base64_data, array $config) {
        $api_key = (string) ($config['api_key'] ?? '');
        if ($api_key === '') {
            return new WP_Error('missing_api_key', __('Gemini API key is missing.', 'jovion-assistant'));
        }
        $model      = (string) ($config['model'] ?? $this->default_model());
        $max_tokens = isset($config['max_tokens']) ? (int) $config['max_tokens'] : 1024;
        $system     = (string) ($config['system'] ?? '');

        $payload = [
            'contents' => [[
                'role'  => 'user',
                'parts' => [
                    ['text' => $prompt],
                    ['inline_data' => ['mime_type' => $mime, 'data' => $base64_data]],
                ],
            ]],
            'generationConfig' => [
                'temperature'     => 0.4,
                'maxOutputTokens' => $max_tokens,
                'topP'            => 0.95,
            ],
            'safetySettings' => $this->default_safety_settings(),
        ];
        if ($system !== '') {
            $payload['system_instruction'] = ['parts' => [['text' => $system]]];
        }

        $raw = $this->http_post($model, $api_key, $payload);
        if (is_wp_error($raw)) return $raw;
        return $this->gemini_response_to_neutral($raw);
    }

    // -------------------------------------------------------------------------
    // Translation: neutral messages → Gemini contents
    // -------------------------------------------------------------------------

    /**
     * Convert neutral message list into Gemini's `contents` array.
     *
     * Gemini conventions:
     *   - role: 'user' or 'model' (assistant becomes 'model')
     *   - parts: [{text}], [{functionCall}], or [{functionResponse}]
     *   - tool-result turns use role='user' (NOT 'tool' as some APIs do)
     */
    private function messages_to_gemini_contents(array $messages): array {
        $out = [];
        foreach ($messages as $msg) {
            if (!is_array($msg) || !isset($msg['role'])) continue;

            $role = $msg['role'];

            // System messages should be passed via system_instruction, not
            // contents. Skip if any leaked in here.
            if ($role === 'system') continue;

            $gemini_role = ($role === 'assistant') ? 'model' : 'user';

            // Assistant turn that REQUESTED tool calls.
            if ($role === 'assistant' && !empty($msg['tool_calls'])) {
                $parts = [];
                foreach ($msg['tool_calls'] as $tc) {
                    $part = [
                        'functionCall' => [
                            'name' => $this->ability_to_function_name((string) ($tc['name'] ?? '')),
                            'args' => self::ensure_json_object($tc['arguments'] ?? []),
                        ],
                    ];
                    // M6.28.1: Gemini 3.x (incl. 3.1 Flash Lite) 400s if a
                    // functionCall in the current turn's history is missing its
                    // thoughtSignature. Echo back the real one we captured; if
                    // we don't have it (e.g. a call originating from a different
                    // provider mid-conversation, or pre-upgrade history), fall
                    // back to Google's documented skip token so the request
                    // still validates. See:
                    // https://ai.google.dev/gemini-api/docs/thought-signatures
                    if (!empty($tc['_thought_signature'])) {
                        $part['thoughtSignature'] = (string) $tc['_thought_signature'];
                    } else {
                        $part['thoughtSignature'] = 'skip_thought_signature_validator';
                    }
                    $parts[] = $part;
                }
                // If the assistant ALSO produced text alongside the calls,
                // include it. Rare in practice but the format allows it.
                if (!empty($msg['content'])) {
                    array_unshift($parts, ['text' => (string) $msg['content']]);
                }
                $out[] = ['role' => 'model', 'parts' => $parts];
                continue;
            }

            // User turn that SUPPLIES tool results.
            if ($role === 'user' && !empty($msg['tool_results'])) {
                $parts = [];
                foreach ($msg['tool_results'] as $tr) {
                    $parts[] = [
                        'functionResponse' => [
                            'name'     => $this->ability_to_function_name((string) ($tr['name'] ?? '')),
                            'response' => self::ensure_json_object($tr['result'] ?? []),
                        ],
                    ];
                }
                $out[] = ['role' => 'user', 'parts' => $parts];
                continue;
            }

            // M6.29.22: user turn carrying attached images. Gemini takes them
            // as inline_data parts sitting beside the text part — the same
            // mechanism send_vision_request() uses, just inside the normal
            // conversational contents array so tools stay available.
            if ($role === 'user' && !empty($msg['images']) && is_array($msg['images'])) {
                $parts = [];
                foreach ($msg['images'] as $img) {
                    if (empty($img['mime']) || empty($img['data'])) continue;
                    $parts[] = [
                        'inline_data' => [
                            'mime_type' => (string) $img['mime'],
                            'data'      => (string) $img['data'],
                        ],
                    ];
                }
                if ($parts !== []) {
                    $text = (string) ($msg['content'] ?? '');
                    if ($text !== '') {
                        $parts[] = ['text' => $text];
                    }
                    $out[] = ['role' => 'user', 'parts' => $parts];
                    continue;
                }
            }

            // Plain text turn.
            $content = (string) ($msg['content'] ?? '');
            if ($content === '') continue;
            $out[] = ['role' => $gemini_role, 'parts' => [['text' => $content]]];
        }
        return $out;
    }

    // -------------------------------------------------------------------------
    // Translation: neutral tools → Gemini functionDeclarations
    // -------------------------------------------------------------------------

    /**
     * Convert neutral tool list into Gemini's tools wrapper:
     *   [{functionDeclarations: [{name, description, parameters}, ...]}]
     *
     * Note Gemini wraps declarations in a one-element array — that's the
     * vendor shape, not a mistake.
     */
    private function tools_to_gemini_declarations(array $tools): array {
        $declarations = [];
        foreach ($tools as $tool) {
            $name        = (string) ($tool['name'] ?? '');
            $description = (string) ($tool['description'] ?? '');
            $parameters  = $tool['parameters'] ?? null;
            if ($name === '') continue;
            $declarations[] = [
                'name'        => $this->ability_to_function_name($name),
                'description' => $description,
                'parameters'  => $this->sanitize_schema_for_gemini($parameters),
            ];
        }
        if (empty($declarations)) return [];
        return [['functionDeclarations' => $declarations]];
    }

    // -------------------------------------------------------------------------
    // Translation: Gemini response → neutral
    // -------------------------------------------------------------------------

    /**
     * Parse Gemini's response shape and produce the neutral response.
     */
    private function gemini_response_to_neutral(array $raw): array {
        $candidate = $raw['candidates'][0] ?? null;
        if (!is_array($candidate)) {
            return [
                'function_calls' => [],
                'text_reply'     => '',
                'finish_reason'  => 'other',
                'usage'          => $this->extract_usage($raw),
                'raw'            => $raw,
            ];
        }

        $parts = $candidate['content']['parts'] ?? [];
        if (!is_array($parts)) $parts = [];

        $function_calls = [];
        $text_chunks    = [];
        foreach ($parts as $part) {
            if (isset($part['functionCall']) && is_array($part['functionCall'])) {
                $fc = $part['functionCall'];
                $function_calls[] = [
                    'name'      => $this->function_name_to_neutral((string) ($fc['name'] ?? '')),
                    'arguments' => (array) ($fc['args'] ?? []),
                    // M6.28.1: Gemini 3.x attaches an encrypted thoughtSignature
                    // to each functionCall part. It MUST be echoed back verbatim
                    // when this turn is replayed in history or the next request
                    // 400s. Carry it on the neutral call so the agent loop and
                    // messages_to_gemini_contents() can round-trip it.
                    '_thought_signature' => isset($part['thoughtSignature']) ? (string) $part['thoughtSignature'] : null,
                ];
            } elseif (isset($part['text']) && $part['text'] !== '') {
                $text_chunks[] = (string) $part['text'];
            }
        }

        return [
            'function_calls' => $function_calls,
            'text_reply'     => trim(implode("\n\n", $text_chunks)),
            'finish_reason'  => $this->map_finish_reason(
                (string) ($candidate['finishReason'] ?? ''),
                !empty($function_calls)
            ),
            'usage'          => $this->extract_usage($raw),
            'raw'            => $raw,
        ];
    }

    /**
     * Map Gemini's finishReason values to the neutral codes defined in
     * the provider interface.
     */
    private function map_finish_reason(string $gemini_reason, bool $has_function_calls): string {
        if ($has_function_calls) return 'tool_calls';
        switch ($gemini_reason) {
            case 'STOP':                     return 'stop';
            case 'MAX_TOKENS':               return 'max_tokens';
            case 'SAFETY':                   return 'safety';
            case 'RECITATION':               return 'recitation';
            case 'MALFORMED_FUNCTION_CALL':  return 'malformed';
            case 'OTHER':
            case '':                         return 'other';
            default:                         return 'other';
        }
    }

    /**
     * Pull token counts from Gemini's response if present. Gemini exposes
     * these under `usageMetadata.promptTokenCount` / `candidatesTokenCount`,
     * and — when implicit context caching hits — `cachedContentTokenCount`.
     *
     * M6.28: implicit caching is on by default for Gemini 2.5+/3.x. It
     * discounts the repeated stable prefix (chiefly our system prompt + tool
     * declarations) to ~10% of the normal input rate, with no setup and no
     * storage cost. There's nothing to "enable"; surfacing the cached count
     * just makes the saving verifiable instead of assumed. Cache hits depend
     * on the prefix staying byte-identical across calls — see the note in
     * Jovion_Assistant_Persona::build_system_prompt().
     */
    private function extract_usage(array $raw): array {
        $um     = $raw['usageMetadata'] ?? [];
        $prompt = isset($um['promptTokenCount']) ? (int) $um['promptTokenCount'] : null;
        $cached = isset($um['cachedContentTokenCount']) ? (int) $um['cachedContentTokenCount'] : null;

        if ($cached && $prompt && defined('WP_DEBUG') && WP_DEBUG) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged -- already gated on WP_DEBUG by the condition above.
            error_log(sprintf(
                '[JOVION] Gemini implicit cache hit: %d of %d prompt tokens served from cache (~%d%%).',
                $cached, $prompt, (int) round($cached / max(1, $prompt) * 100)
            ));
        }

        return [
            'input_tokens'  => $prompt,
            'output_tokens' => isset($um['candidatesTokenCount']) ? (int) $um['candidatesTokenCount'] : null,
            'cached_tokens' => $cached,
        ];
    }

    // -------------------------------------------------------------------------
    // Tool name conversion (Gemini-specific identifier requirement)
    // -------------------------------------------------------------------------

    /**
     * Convert 'jovion-assistant/site-health' → 'jovion_assistant__site_health'.
     * Gemini's function-name field requires `[a-zA-Z_][a-zA-Z0-9_]*`.
     */
    private function ability_to_function_name(string $ability_name): string {
        return str_replace(['/', '-'], ['__', '_'], $ability_name);
    }

    /**
     * Reverse of ability_to_function_name. Pass through unchanged if it
     * doesn't have our underscore-namespace separator — the agent loop's
     * resolver will handle edge cases (bare local names, malformed
     * underscores) and surface a useful error if nothing matches.
     */
    private function function_name_to_neutral(string $function_name): string {
        // No '__' marker → leave it for the agent loop to resolve.
        if (strpos($function_name, '__') === false) return $function_name;
        [$prefix, $rest] = explode('__', $function_name, 2);
        return str_replace('_', '-', $prefix) . '/' . str_replace('_', '-', $rest);
    }

    // -------------------------------------------------------------------------
    // Gemini-specific schema sanitization
    // -------------------------------------------------------------------------

    /**
     * Gemini's function-calling schema is a JSON Schema subset. Start
     * from the base allowed-fields list, plus Gemini-specific rules.
     */
    private function sanitize_schema_for_gemini($schema): array {
        return self::sanitize_schema_basic($schema);
    }

    // -------------------------------------------------------------------------
    // HTTP transport + safety settings
    // -------------------------------------------------------------------------

    private function default_safety_settings(): array {
        return [
            ['category' => 'HARM_CATEGORY_HARASSMENT',        'threshold' => 'BLOCK_ONLY_HIGH'],
            ['category' => 'HARM_CATEGORY_HATE_SPEECH',       'threshold' => 'BLOCK_ONLY_HIGH'],
            ['category' => 'HARM_CATEGORY_SEXUALLY_EXPLICIT', 'threshold' => 'BLOCK_ONLY_HIGH'],
            ['category' => 'HARM_CATEGORY_DANGEROUS_CONTENT', 'threshold' => 'BLOCK_ONLY_HIGH'],
        ];
    }

    /**
     * POST to Gemini's generateContent endpoint. Returns the parsed body
     * on success or a WP_Error.
     */
    private function http_post(string $model, string $api_key, array $payload) {
        $url = self::API_BASE . rawurlencode($model) . ':generateContent';

        $response = wp_remote_post($url, [
            'timeout' => 60,
            'headers' => ['Content-Type' => 'application/json', 'x-goog-api-key' => $api_key],
            'body'    => wp_json_encode($payload),
        ]);
        if (is_wp_error($response)) return $response;

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($code !== 200) {
            // M6.19.25: a 429 on the Gemini free tier is the per-minute
            // request throttle (e.g. 20 req/min on flash), NOT a daily
            // quota or a plugin fault. Translate it into a clear, calm
            // message that tells the user how long to wait, instead of
            // the raw multi-line Google error.
            if ($code === 429) {
                $wait = self::extract_retry_seconds($data);
                $when = $wait > 0
                    /* translators: %d: number of seconds */
                    ? sprintf(__('about %d seconds', 'jovion-assistant'), $wait)
                    : __('a minute', 'jovion-assistant');
                return new WP_Error(
                    'gemini_rate_limited',
                    sprintf(
                        /* translators: %s: how long to wait, e.g. "about 30 seconds" */
                        __('Gemini is rate-limiting requests (free-tier limit reached for this minute). This is a Google limit, not a JOVION error. Please wait %s and try again — or add billing to your Google AI Studio key, or switch to another provider, to raise the limit.', 'jovion-assistant'),
                        $when
                    )
                );
            }
            $msg = sprintf(/* translators: %d: HTTP status code */ __('Gemini API error (HTTP %d)', 'jovion-assistant'), $code);
            if (isset($data['error']['message'])) {
                $msg .= ': ' . $data['error']['message'];
            }
            return new WP_Error('gemini_api_error', $msg);
        }
        if (!is_array($data)) {
            return new WP_Error('gemini_bad_response', __('Gemini returned non-JSON response.', 'jovion-assistant'));
        }
        return $data;
    }

    /**
     * M6.19.25: pull the retry-after seconds out of a Gemini 429 error.
     * Google puts it in error.details[].retryDelay as e.g. "56s", and
     * sometimes restates it in the message ("retry in 56.7s"). Returns 0
     * if not found.
     */
    private static function extract_retry_seconds($data): int {
        if (is_array($data) && isset($data['error']['details']) && is_array($data['error']['details'])) {
            foreach ($data['error']['details'] as $detail) {
                if (is_array($detail) && isset($detail['retryDelay']) && is_string($detail['retryDelay'])) {
                    if (preg_match('/(\d+(?:\.\d+)?)\s*s/i', $detail['retryDelay'], $m)) {
                        return (int) ceil((float) $m[1]);
                    }
                }
            }
        }
        if (is_array($data) && isset($data['error']['message']) && is_string($data['error']['message'])) {
            if (preg_match('/retry in\s+(\d+(?:\.\d+)?)\s*s/i', $data['error']['message'], $m)) {
                return (int) ceil((float) $m[1]);
            }
        }
        return 0;
    }

    /**
     * Live model discovery (M6.34). Google's ListModels endpoint, paged.
     * Kept: models that support generateContent and belong to the chat
     * families (gemini-*, gemma-*). Dropped: embeddings, TTS/audio, image
     * and video generation, and the AQA answer service — present in the
     * listing but not chat models this plugin can drive.
     */
    public function retrieve_models(array $config = []) {
        $api_key = trim((string) ($config['api_key'] ?? ''));
        if ($api_key === '') {
            return new WP_Error('jovion_models_no_key', __('An API key is required to list models.', 'jovion-assistant'));
        }

        $models = [];
        $page   = '';
        for ($i = 0; $i < 3; $i++) { // 200/page; 3 pages is far beyond today's catalogue
            $url = 'https://generativelanguage.googleapis.com/v1beta/models?pageSize=200'
                 . ($page !== '' ? '&pageToken=' . rawurlencode($page) : '');
            $body = $this->http_get_json($url, ['x-goog-api-key' => $api_key]);
            if (is_wp_error($body)) {
                return $body;
            }
            foreach ((array) ($body['models'] ?? []) as $m) {
                $name    = (string) ($m['name'] ?? '');
                $methods = (array) ($m['supportedGenerationMethods'] ?? []);
                if (strpos($name, 'models/') !== 0 || !in_array('generateContent', $methods, true)) {
                    continue;
                }
                $id = substr($name, 7);
                if (!preg_match('/^(gemini|gemma)-/', $id)) {
                    continue;
                }
                if (preg_match('/embedding|-tts|-audio|-image|-veo|aqa|-live|transcribe|computer-use|robotics/', $id)) {
                    // Not chat: embeddings, speech, image/video generation,
                    // transcription, the computer-use agent and the robotics
                    // ER models all advertise generateContent but are not
                    // models this plugin can drive as an assistant.
                    continue;
                }
                $models[] = $id;
            }
            $page = (string) ($body['nextPageToken'] ?? '');
            if ($page === '') {
                break;
            }
        }
        return array_values(array_unique($models));
    }
}
