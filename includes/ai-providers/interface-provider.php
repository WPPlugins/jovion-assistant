<?php
/**
 * JOVION AI provider interface.
 *
 * Every AI provider (Gemini, OpenAI, Anthropic, ...) implements this
 * contract. The agent loop talks only to this interface — it never
 * sees vendor-specific request/response shapes. Each provider class
 * is responsible for translating to/from the neutral internal format
 * defined here.
 *
 * Neutral message format
 * ----------------------
 * A conversation is a list of messages. Each message has:
 *
 *   role:         'system' | 'user' | 'assistant'
 *   content:      string (free-form text; may be empty for tool-only turns)
 *   tool_calls:   array (optional, only on assistant turns that requested
 *                 one or more tool invocations) of:
 *                   ['id' => string, 'name' => string (ability_name),
 *                    'arguments' => array]
 *   tool_results: array (optional, only on user turns that supply tool
 *                 results) of:
 *                   ['id' => string, 'name' => string, 'result' => array]
 *
 * `name` is always the canonical WordPress ability name (e.g.
 * 'jovion-assistant/site-health'), never a provider-specific encoding.
 * Each provider converts internally if its API needs identifier-style
 * names (Gemini does, OpenAI does, Anthropic does not).
 *
 * Neutral tool declaration format
 * -------------------------------
 *   ['name' => string (ability_name),
 *    'description' => string,
 *    'parameters'  => array (JSON Schema)]
 *
 * Neutral response format (returned from send_request)
 * ----------------------------------------------------
 *   function_calls: array of ['name' => string (ability_name),
 *                             'arguments' => array]
 *   text_reply:     string
 *   finish_reason:  one of:
 *                     'stop'        normal completion, text reply done
 *                     'tool_calls'  model wants to invoke tools (function_calls non-empty)
 *                     'max_tokens'  output budget exhausted mid-response
 *                     'safety'      model's safety filter blocked
 *                     'recitation'  output too closely resembled training data
 *                     'malformed'   provider's tool-call serializer failed
 *                     'other'       any reason not normalized above
 *   usage:          ['input_tokens' => int|null, 'output_tokens' => int|null]
 *   raw:            mixed  (provider's raw response, for debugging)
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

interface Jovion_Assistant_AI_Provider_Interface {

    /**
     * Stable provider id ('gemini', 'openai', 'anthropic'). Used as the
     * key in option storage and the provider registry.
     */
    public function id(): string;

    /**
     * Human-readable provider name for admin UI ('Google Gemini',
     * 'OpenAI', 'Anthropic Claude').
     */
    public function label(): string;

    /**
     * Default model id when the admin hasn't picked one.
     */
    public function default_model(): string;

    /**
     * All supported model ids for this provider, ordered roughly
     * cheapest → most capable. Used to populate the model picker.
     */
    public function supported_models(): array;

    /**
     * Send a request to the provider.
     *
     * @param array $messages Neutral message list (see top-of-file docs).
     * @param array $tools    Neutral tool declarations.
     * @param array $config   Provider-agnostic config:
     *                        - 'api_key'     string (required)
     *                        - 'model'       string (optional; uses default_model() if absent)
     *                        - 'temperature' float  (optional; default 0.7)
     *                        - 'max_tokens'  int    (optional; provider applies its own ceiling)
     *                        - 'system'      string (optional; system prompt, separate from messages)
     *
     * @return array|WP_Error Neutral response (see top-of-file docs), or WP_Error on transport failure.
     */
    public function send_request(array $messages, array $tools, array $config);
}
