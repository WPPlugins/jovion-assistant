<?php
/**
 * JOVION AI provider: Anthropic Claude.
 *
 * Implements the neutral provider interface against Anthropic's
 * /v1/messages endpoint. Translates between the neutral format and
 * Anthropic's role-based message list with content blocks (text /
 * tool_use / tool_result).
 *
 * Anthropic quirks handled here:
 *   - Auth via `x-api-key` header (not Bearer).
 *   - Requires `anthropic-version` header on every request.
 *   - System prompt is a separate `system` field at the top level
 *     (NOT a message — same as Gemini's system_instruction).
 *   - max_tokens is REQUIRED (Anthropic rejects requests without it).
 *   - Each message's content can be a string OR an array of content
 *     blocks: {type:'text', text}, {type:'tool_use', id, name, input},
 *     {type:'tool_result', tool_use_id, content}.
 *   - Tool calls come back as content blocks with type='tool_use',
 *     unique `id`, `name`, and already-parsed `input` (NOT a JSON
 *     string like OpenAI).
 *   - Tool results go back in a USER message with content blocks of
 *     type='tool_result' referencing the assistant's tool_use.id.
 *   - stop_reason values: 'end_turn', 'tool_use', 'max_tokens',
 *     'stop_sequence', 'pause_turn'.
 *   - Tool names follow same regex as OpenAI/Gemini, so our
 *     'jovion_assistant__site_health' encoding works.
 *   - Pricing model: pay-as-you-go from the first request, no free tier.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

class Jovion_Assistant_AI_Provider_Anthropic extends Jovion_Assistant_AI_Provider_Base {

    const API_ENDPOINT       = 'https://api.anthropic.com/v1/messages';
    const ANTHROPIC_VERSION  = '2023-06-01';

    public function id(): string {
        return 'anthropic';
    }

    public function label(): string {
        return __('Anthropic Claude', 'jovion-assistant');
    }

    public function default_model(): string {
        // claude-haiku-4-5: Anthropic's fast/cheap tier as of May 2026.
        // ~$1/1M input, ~$5/1M output. Strong tool-calling reliability,
        // fast latency. Good fit for agency-grade agent workflows where
        // most requests are quick management actions.
        return 'claude-haiku-4-5';
    }

    public function supported_models(): array {
        // Anthropic uses hyphen-delimited model strings (e.g.
        // claude-sonnet-4-6, not claude-sonnet-4.6). Lineup confirmed
        // from Anthropic docs / pricing pages, May 2026.
        return [
            'claude-haiku-4-5',    // recommended default: $1/$5 per 1M, fast
            'claude-sonnet-4-6',   // balanced: $3/$15 per 1M, 1M context
            'claude-opus-4-7',     // flagship: $5/$25 per 1M, deepest reasoning
        ];
    }

    // -------------------------------------------------------------------------
    // Main entry point
    // -------------------------------------------------------------------------

    public function send_request(array $messages, array $tools, array $config) {
        $api_key = (string) ($config['api_key'] ?? '');
        if ($api_key === '') {
            return new WP_Error('missing_api_key', __('Anthropic API key is missing.', 'jovion-assistant'));
        }

        $model       = (string) ($config['model'] ?? $this->default_model());
        $temperature = isset($config['temperature']) ? (float) $config['temperature'] : 0.7;
        // Anthropic REQUIRES max_tokens. Match Gemini/OpenAI's 8192.
        $max_tokens  = isset($config['max_tokens']) ? (int) $config['max_tokens'] : 8192;
        $system      = (string) ($config['system'] ?? '');

        $payload = [
            'model'      => $model,
            'max_tokens' => $max_tokens,
            'temperature' => $temperature,
            'messages'   => $this->messages_to_anthropic($messages),
        ];
        if ($system !== '') {
            $payload['system'] = $system;
        }
        if (!empty($tools)) {
            $payload['tools'] = $this->tools_to_anthropic($tools);
        }

        $raw = $this->http_post($api_key, $payload);
        if (is_wp_error($raw)) return $raw;

        return $this->anthropic_response_to_neutral($raw);
    }

    /** Claude streams natively via the Messages API. */
    public function supports_streaming(): bool {
        return true;
    }

    /**
     * M6.21.0: streaming variant. Anthropic's Messages API streams with
     * `"stream": true` and emits SSE events; text arrives as
     * content_block_delta events whose delta.type is "text_delta". We
     * accumulate delta.text and fire $on_delta per piece. Tool-call streaming
     * is out of scope (text only). Returns assembled text or WP_Error.
     */
    public function send_request_streaming(array $messages, array $tools, array $config, callable $on_delta) {
        $api_key = (string) ($config['api_key'] ?? '');
        if ($api_key === '') {
            return new WP_Error('missing_api_key', __('Anthropic API key is missing.', 'jovion-assistant'));
        }

        $model       = (string) ($config['model'] ?? $this->default_model());
        $temperature = isset($config['temperature']) ? (float) $config['temperature'] : 0.7;
        $max_tokens  = isset($config['max_tokens']) ? (int) $config['max_tokens'] : 8192;
        $system      = (string) ($config['system'] ?? '');

        $payload = [
            'model'       => $model,
            'max_tokens'  => $max_tokens,
            'temperature' => $temperature,
            'messages'    => $this->messages_to_anthropic($messages),
            'stream'      => true,
        ];
        if ($system !== '') {
            $payload['system'] = $system;
        }
        if (!empty($tools)) {
            $payload['tools'] = $this->tools_to_anthropic($tools);
        }

        $headers = [
            'Content-Type: application/json',
            'x-api-key: ' . $api_key,
            'anthropic-version: ' . self::ANTHROPIC_VERSION,
        ];

        $assembled = '';
        $on_sse = function ($data) use (&$assembled, $on_delta) {
            $json = json_decode($data, true);
            if (!is_array($json)) {
                return;
            }
            if (isset($json['type']) && $json['type'] === 'content_block_delta'
                && isset($json['delta']['type']) && $json['delta']['type'] === 'text_delta'
                && isset($json['delta']['text'])) {
                $piece = (string) $json['delta']['text'];
                if ($piece !== '') {
                    $assembled .= $piece;
                    call_user_func($on_delta, $piece);
                }
            }
        };

        $result = $this->stream_sse_request(self::API_ENDPOINT, $headers, $payload, $on_sse);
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
                /* translators: %1$d: HTTP status code, %2$s: error message from the provider */
                sprintf(__('Anthropic returned HTTP %1$d. %2$s', 'jovion-assistant'), $result['code'], $msg)
            );
        }
        return $assembled;
    }

    /**
     * M6.25.2: full agentic streaming request for Claude. Same contract as
     * send_request() — returns the neutral array — but streams the response
     * and (optionally) forwards each text fragment to $on_token for the live
     * browser UI. Assembles Anthropic's streamed content blocks (text_delta +
     * tool_use input_json_delta) back into a normal content array and reuses
     * anthropic_response_to_neutral(), so tool handling is identical to the
     * blocking path.
     */
    public function send_request_streamed(array $messages, array $tools, array $config, $on_token = null, $on_tick = null) {
        $api_key = (string) ($config['api_key'] ?? '');
        if ($api_key === '') {
            return new WP_Error('missing_api_key', __('Anthropic API key is missing.', 'jovion-assistant'));
        }

        $model       = (string) ($config['model'] ?? $this->default_model());
        $temperature = isset($config['temperature']) ? (float) $config['temperature'] : 0.7;
        $max_tokens  = isset($config['max_tokens']) ? (int) $config['max_tokens'] : 8192;
        $system      = (string) ($config['system'] ?? '');

        $payload = [
            'model'       => $model,
            'max_tokens'  => $max_tokens,
            'temperature' => $temperature,
            'messages'    => $this->messages_to_anthropic($messages),
            'stream'      => true,
        ];
        if ($system !== '') {
            $payload['system'] = $system;
        }
        if (!empty($tools)) {
            $payload['tools'] = $this->tools_to_anthropic($tools);
        }

        $headers = [
            'Content-Type: application/json',
            'x-api-key: ' . $api_key,
            'anthropic-version: ' . self::ANTHROPIC_VERSION,
        ];

        $blocks = []; // index => ['type','text','id','name','_json']
        $stop_reason = '';

        $on_sse = function ($data) use (&$blocks, &$stop_reason, $on_token) {
            $json = json_decode($data, true);
            if (!is_array($json) || !isset($json['type'])) {
                return;
            }
            $t = $json['type'];
            if ($t === 'content_block_start') {
                $i  = (int) ($json['index'] ?? 0);
                $cb = isset($json['content_block']) && is_array($json['content_block']) ? $json['content_block'] : [];
                $blocks[$i] = [
                    'type'  => (string) ($cb['type'] ?? 'text'),
                    'text'  => '',
                    'id'    => (string) ($cb['id'] ?? ''),
                    'name'  => (string) ($cb['name'] ?? ''),
                    '_json' => '',
                ];
            } elseif ($t === 'content_block_delta') {
                $i = (int) ($json['index'] ?? 0);
                $d = isset($json['delta']) && is_array($json['delta']) ? $json['delta'] : [];
                $dt = $d['type'] ?? '';
                if (!isset($blocks[$i])) {
                    $blocks[$i] = ['type' => ($dt === 'input_json_delta' ? 'tool_use' : 'text'), 'text' => '', 'id' => '', 'name' => '', '_json' => ''];
                }
                if ($dt === 'text_delta' && isset($d['text']) && is_string($d['text'])) {
                    $blocks[$i]['text'] .= $d['text'];
                    if (is_callable($on_token) && $d['text'] !== '') {
                        $on_token($d['text']);
                    }
                } elseif ($dt === 'input_json_delta' && isset($d['partial_json']) && is_string($d['partial_json'])) {
                    $blocks[$i]['_json'] .= $d['partial_json'];
                }
            } elseif ($t === 'message_delta') {
                if (isset($json['delta']['stop_reason']) && is_string($json['delta']['stop_reason'])) {
                    $stop_reason = $json['delta']['stop_reason'];
                }
            }
        };

        $result = $this->stream_sse_request(self::API_ENDPOINT, $headers, $payload, $on_sse, $on_tick);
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
                /* translators: %1$d: HTTP status code, %2$s: error message from the provider */
                sprintf(__('Anthropic returned HTTP %1$d. %2$s', 'jovion-assistant'), $result['code'], $msg)
            );
        }

        // Reassemble the content array the blocking parser expects.
        ksort($blocks);
        $content = [];
        foreach ($blocks as $b) {
            if ($b['type'] === 'tool_use') {
                $input = [];
                if ($b['_json'] !== '') {
                    $decoded = json_decode($b['_json'], true);
                    if (is_array($decoded)) { $input = $decoded; }
                }
                $content[] = ['type' => 'tool_use', 'id' => $b['id'], 'name' => $b['name'], 'input' => $input];
            } elseif ($b['text'] !== '') {
                $content[] = ['type' => 'text', 'text' => $b['text']];
            }
        }

        $raw = ['content' => $content, 'stop_reason' => $stop_reason];
        return $this->anthropic_response_to_neutral($raw);
    }

    /**
     * M6.19 Vision. Claude takes images as base64 source blocks; image
     * before text per Anthropic's guidance for best results.
     */
    public function supports_vision(): bool {
        return true;
    }

    public function send_vision_request(string $prompt, string $mime, string $base64_data, array $config) {
        $api_key = (string) ($config['api_key'] ?? '');
        if ($api_key === '') {
            return new WP_Error('missing_api_key', __('Anthropic API key is missing.', 'jovion-assistant'));
        }
        $model      = (string) ($config['model'] ?? $this->default_model());
        $max_tokens = isset($config['max_tokens']) ? (int) $config['max_tokens'] : 1024;
        $system     = (string) ($config['system'] ?? '');

        $payload = [
            'model'      => $model,
            'max_tokens' => $max_tokens,
            'messages'   => [[
                'role'    => 'user',
                'content' => [
                    [
                        'type'   => 'image',
                        'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => $base64_data],
                    ],
                    ['type' => 'text', 'text' => $prompt],
                ],
            ]],
        ];
        if ($system !== '') {
            $payload['system'] = $system;
        }

        $raw = $this->http_post($api_key, $payload);
        if (is_wp_error($raw)) return $raw;
        return $this->anthropic_response_to_neutral($raw);
    }

    // -------------------------------------------------------------------------
    // Translation: neutral messages → Anthropic messages
    // -------------------------------------------------------------------------

    /**
     * Convert neutral messages to Anthropic's shape. The system prompt
     * is NOT a message — it goes in the top-level `system` field
     * (handled in send_request). Other roles map directly with
     * content-block lists.
     *
     * M5.08: tool_use IDs come from the neutral message format directly
     * (assigned by the agent loop). Pre-M5.08 we mapped ability_name → id
     * which broke for duplicate-tool turns; the agent-loop-supplied IDs
     * are unique per call-position so duplicates work correctly.
     */
    private function messages_to_anthropic(array $messages): array {
        $out = [];

        foreach ($messages as $msg) {
            $role = $msg['role'] ?? '';
            if ($role === 'system') continue;  // handled in send_request

            // Assistant turn with tool calls.
            if ($role === 'assistant' && !empty($msg['tool_calls'])) {
                $blocks = [];
                // Optional text alongside the tool use.
                if (!empty($msg['content'])) {
                    $blocks[] = ['type' => 'text', 'text' => (string) $msg['content']];
                }
                foreach ($msg['tool_calls'] as $tc) {
                    $name = (string) ($tc['name'] ?? '');
                    // Use the ID from the agent loop. Anthropic's spec
                    // allows alphanumeric + _ + - up to 64 chars; our
                    // 'tc_<iter>_<idx>' format complies.
                    $id = (string) ($tc['id'] ?? '');
                    if ($id === '') {
                        $id = 'toolu_' . substr(md5(wp_json_encode($tc)), 0, 8);
                    }
                    $blocks[] = [
                        'type'  => 'tool_use',
                        'id'    => $id,
                        'name'  => $this->ability_to_function_name($name),
                        // Anthropic accepts `input` as an object directly
                        // (unlike OpenAI which requires a JSON string).
                        // Force object semantics so {} doesn't serialize as [].
                        'input' => self::ensure_json_object($tc['arguments'] ?? []),
                    ];
                }
                $out[] = ['role' => 'assistant', 'content' => $blocks];
                continue;
            }

            // User turn with tool results.
            if ($role === 'user' && !empty($msg['tool_results'])) {
                $blocks = [];
                foreach ($msg['tool_results'] as $tr) {
                    // M5.08: matching ID from the agent loop.
                    $id = (string) ($tr['id'] ?? '');
                    if ($id === '') {
                        $id = 'toolu_' . substr(md5((string) ($tr['name'] ?? '') . wp_json_encode($tr['result'] ?? [])), 0, 8);
                    }
                    $blocks[] = [
                        'type'        => 'tool_result',
                        'tool_use_id' => $id,
                        // Anthropic accepts content as a string OR an
                        // array of blocks. String is simpler and works
                        // for our use case (structured JSON as text).
                        'content'     => wp_json_encode($tr['result'] ?? []),
                    ];
                }
                $out[] = ['role' => 'user', 'content' => $blocks];
                continue;
            }

            // M6.29.22: user turn carrying attached images. Claude wants
            // base64 `image` source blocks, and reads them best when the
            // image precedes the text that asks about it.
            if ($role === 'user' && !empty($msg['images']) && is_array($msg['images'])) {
                $blocks = [];
                foreach ($msg['images'] as $img) {
                    if (empty($img['mime']) || empty($img['data'])) continue;
                    $blocks[] = [
                        'type'   => 'image',
                        'source' => [
                            'type'       => 'base64',
                            'media_type' => (string) $img['mime'],
                            'data'       => (string) $img['data'],
                        ],
                    ];
                }
                if ($blocks !== []) {
                    $text = (string) ($msg['content'] ?? '');
                    if ($text !== '') {
                        $blocks[] = ['type' => 'text', 'text' => $text];
                    }
                    $out[] = ['role' => 'user', 'content' => $blocks];
                    continue;
                }
            }

            // Plain text turn.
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
    // Translation: neutral tools → Anthropic tools
    // -------------------------------------------------------------------------

    /**
     * Anthropic's tool shape:
     *   [{name, description, input_schema}, ...]
     * Note `input_schema`, not `parameters`.
     */
    private function tools_to_anthropic(array $tools): array {
        $out = [];
        foreach ($tools as $tool) {
            $name        = (string) ($tool['name'] ?? '');
            $description = (string) ($tool['description'] ?? '');
            $parameters  = $tool['parameters'] ?? null;
            if ($name === '') continue;
            $out[] = [
                'name'         => $this->ability_to_function_name($name),
                'description'  => $description,
                'input_schema' => self::sanitize_schema_basic($parameters),
            ];
        }
        return $out;
    }

    // -------------------------------------------------------------------------
    // Translation: Anthropic response → neutral
    // -------------------------------------------------------------------------

    /**
     * Anthropic response shape:
     *   {
     *     content: [{type: 'text', text} | {type: 'tool_use', id, name, input}, ...],
     *     stop_reason: '...',
     *     usage: {input_tokens, output_tokens, ...}
     *   }
     */
    private function anthropic_response_to_neutral(array $raw): array {
        $blocks = $raw['content'] ?? [];
        if (!is_array($blocks)) $blocks = [];

        $function_calls = [];
        $text_chunks    = [];
        foreach ($blocks as $block) {
            $type = $block['type'] ?? '';
            if ($type === 'text' && isset($block['text']) && $block['text'] !== '') {
                $text_chunks[] = (string) $block['text'];
            } elseif ($type === 'tool_use') {
                $function_calls[] = [
                    'name'      => $this->function_name_to_neutral((string) ($block['name'] ?? '')),
                    'arguments' => (array) ($block['input'] ?? []),
                ];
            }
        }

        return [
            'function_calls' => $function_calls,
            'text_reply'     => trim(implode("\n\n", $text_chunks)),
            'finish_reason'  => $this->map_finish_reason(
                (string) ($raw['stop_reason'] ?? ''),
                !empty($function_calls)
            ),
            'usage'          => $this->extract_usage($raw),
            'raw'            => $raw,
        ];
    }

    /**
     * Map Anthropic's stop_reason values to the neutral codes.
     */
    private function map_finish_reason(string $anthropic_reason, bool $has_function_calls): string {
        if ($has_function_calls) return 'tool_calls';
        switch ($anthropic_reason) {
            case 'end_turn':       return 'stop';
            case 'tool_use':       return 'tool_calls';
            case 'max_tokens':     return 'max_tokens';
            case 'stop_sequence':  return 'stop';
            case 'pause_turn':     return 'stop';
            case '':               return 'other';
            default:               return 'other';
        }
    }

    /**
     * Anthropic exposes token counts directly under `usage`:
     *   input_tokens, output_tokens, (optionally cache_creation_input_tokens
     *   and cache_read_input_tokens, which we ignore here).
     */
    private function extract_usage(array $raw): array {
        $u = $raw['usage'] ?? [];
        return [
            'input_tokens'  => isset($u['input_tokens']) ? (int) $u['input_tokens'] : null,
            'output_tokens' => isset($u['output_tokens']) ? (int) $u['output_tokens'] : null,
        ];
    }

    // -------------------------------------------------------------------------
    // Tool name conversion (same scheme as Gemini and OpenAI)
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
     * POST to /v1/messages. Anthropic requires three custom headers:
     *   x-api-key:         the API key (NOT Bearer)
     *   anthropic-version: API version pin
     *   content-type:      application/json
     */
    private function http_post(string $api_key, array $payload) {
        $response = wp_remote_post(self::API_ENDPOINT, [
            'timeout' => 60,
            'headers' => [
                'Content-Type'      => 'application/json',
                'x-api-key'         => $api_key,
                'anthropic-version' => self::ANTHROPIC_VERSION,
            ],
            'body'    => wp_json_encode($payload),
        ]);
        if (is_wp_error($response)) return $response;

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($code !== 200) {
            $msg = sprintf(/* translators: %d: HTTP status code */ __('Anthropic API error (HTTP %d)', 'jovion-assistant'), $code);
            if (isset($data['error']['message'])) {
                $msg .= ': ' . $data['error']['message'];
            } elseif (isset($data['error']['type'])) {
                $msg .= ': ' . $data['error']['type'];
            }
            return new WP_Error('anthropic_api_error', $msg);
        }
        if (!is_array($data)) {
            return new WP_Error('anthropic_bad_response', __('Anthropic returned non-JSON response.', 'jovion-assistant'));
        }
        return $data;
    }

    /**
     * Live model discovery (M6.34). Anthropic's /v1/models, paged with
     * after_id. Everything it lists is a claude-* chat model, so the only
     * filter is the prefix itself as a shape check.
     */
    public function retrieve_models(array $config = []) {
        $api_key = trim((string) ($config['api_key'] ?? ''));
        if ($api_key === '') {
            return new WP_Error('jovion_models_no_key', __('An API key is required to list models.', 'jovion-assistant'));
        }

        $headers = [
            'x-api-key'         => $api_key,
            'anthropic-version' => self::ANTHROPIC_VERSION,
        ];

        $models = [];
        $after  = '';
        for ($i = 0; $i < 3; $i++) {
            $url  = 'https://api.anthropic.com/v1/models?limit=100'
                  . ($after !== '' ? '&after_id=' . rawurlencode($after) : '');
            $body = $this->http_get_json($url, $headers);
            if (is_wp_error($body)) {
                return $body;
            }
            foreach ((array) ($body['data'] ?? []) as $m) {
                $id = (string) ($m['id'] ?? '');
                if ($id !== '' && strpos($id, 'claude-') === 0) {
                    $models[] = $id;
                }
            }
            if (empty($body['has_more']) || empty($body['last_id'])) {
                break;
            }
            $after = (string) $body['last_id'];
        }
        return array_values(array_unique($models));
    }
}
