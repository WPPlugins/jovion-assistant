<?php
/**
 * JOVION AI provider: Groq.
 *
 * Groq serves open-weight models (Llama, GPT-OSS, ...) on custom LPU
 * hardware with very low latency, behind a fully OpenAI-compatible
 * Chat Completions endpoint including tool/function calling. This
 * provider therefore extends the OpenAI provider and overrides only
 * identity, endpoint, and the model catalog — the entire message /
 * tool / response translation layer is inherited unchanged.
 *
 * Endpoint: https://api.groq.com/openai/v1/chat/completions
 * Keys:     https://console.groq.com/keys (free tier available)
 *
 * Note on model IDs: Groq rotates its hosted catalog faster than the
 * big labs (models are open-weight and swapped as better ones ship).
 * The list below is the stable core as of June 2026. If Groq retires
 * an ID the API returns a clear error naming valid models, and
 * admins can pick another from the dropdown.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

class Jovion_Assistant_AI_Provider_Groq extends Jovion_Assistant_AI_Provider_OpenAI {

    const GROQ_ENDPOINT = 'https://api.groq.com/openai/v1/chat/completions';

    public function id(): string {
        return 'groq';
    }

    public function label(): string {
        return __('Groq', 'jovion-assistant');
    }

    public function default_model(): string {
        // openai/gpt-oss-120b: 131K context, 65K max output, and tool calling
        // verified against the live API — the safest default for agentic use.
        return 'openai/gpt-oss-120b';
    }

    /**
     * Models this provider offers in the settings dropdown.
     *
     * ALL OF THESE WERE VERIFIED AGAINST THE LIVE GROQ API on 2026-08-26 —
     * both that they exist on the account and that they actually accept a
     * `tools` payload. Do not add a model here on the strength of a docs page.
     *
     * The previous list was three-fifths dead: Groq retired the whole Llama
     * line, taking `llama-3.1-8b-instant`, `llama-3.3-70b-versatile` (which was
     * also the default) and `meta-llama/llama-4-scout-17b-16e-instruct` with
     * it. A saved setting pointing at one of them produced
     * "HTTP 404: The model ... does not exist or you do not have access to it".
     *
     * `groq/compound` and `groq/compound-mini` look attractive — 131K context,
     * Groq's own agentic systems — and are deliberately EXCLUDED. Tested
     * directly, they answer `400: "tool calling is not supported with this
     * model"`. JOVION is tool-driven, so they would fail on the first real
     * request while appearing to connect fine.
     *
     * Also excluded, and why: whisper-* (transcription), canopylabs/orpheus-*
     * (speech), meta-llama/llama-prompt-guard-* and openai/gpt-oss-safeguard-*
     * (classifiers, not chat), allam-2-7b (4K context — too small once the
     * tool schemas are attached).
     *
     * Ordered cheap/fast → larger, matching the other providers' convention.
     *
     * Groq's catalogue churns. When a model 404s, re-check the live list with
     * GET https://api.groq.com/openai/v1/models rather than assuming the key
     * or the connection is at fault.
     */
    public function supported_models(): array {
        return [
            'openai/gpt-oss-20b',   // fastest / cheapest, tools verified
            'qwen/qwen3.8-27b',     // mid-size alternative, tools verified
            'openai/gpt-oss-120b',  // recommended default, tools verified
        ];
    }

    protected function api_endpoint(): string {
        return self::GROQ_ENDPOINT;
    }

    /**
     * M6.22.1: Groq's free tier caps tokens-per-minute (~12K → HTTP 413),
     * which is the original reason tool filtering exists. So cap the payload
     * well under that ceiling — lower than the big-context cloud default,
     * higher than local. The widen still hands the model whatever it
     * explicitly reaches for, so task success holds. Filterable.
     */
    public function max_tools_per_call(): int {
        $default = 16;
        if (function_exists('get_option')) {
            $opt = get_option('jovion_assistant_tool_cap_groq', '');
            if ($opt !== '' && $opt !== null) {
                $default = (int) $opt;
            }
        }
        return (int) apply_filters('jovion_assistant_groq_max_tools', $default);
    }

    protected function is_reasoning_model(string $model): bool {
        // Still false — but NOT for the reason this used to give.
        //
        // The old comment said "Groq hosts no OpenAI o-series models". That is
        // no longer true in spirit: openai/gpt-oss-* DO reason, and emit
        // reasoning tokens that consume the output budget before any visible
        // text appears (measured: gpt-oss-120b spends ~36 tokens thinking
        // before answering "OK").
        //
        // What this flag actually controls in the OpenAI parent is narrower
        // than its name suggests — it swaps `max_tokens` for
        // `max_completion_tokens` and strips `temperature`, because the real
        // o-series REJECTS those params. Groq's gpt-oss accepts both happily;
        // returning true here would strip a temperature the model supports and
        // rename a parameter that already works. So the answer stays false, and
        // callers must simply budget enough output tokens for the thinking.
        return false;
    }

    /**
     * Live model discovery (M6.34), overriding the OpenAI implementation
     * with Groq's endpoint and Groq's exclusions. Dropped: transcription
     * (whisper), speech (tts, orpheus), classifiers (guard, safeguard),
     * allam (4K context — too small once tool schemas are attached), and
     * the compound agentic systems, which LOOK like ideal chat models but
     * answer 400 "tool calling is not supported with this model" — tested
     * directly on 2026-08-26. JOVION is tool-driven, so offering them
     * would connect fine and fail on the first real request.
     */
    public function retrieve_models(array $config = []) {
        $api_key = trim((string) ($config['api_key'] ?? ''));
        if ($api_key === '') {
            return new WP_Error('jovion_models_no_key', __('An API key is required to list models.', 'jovion-assistant'));
        }

        $body = $this->http_get_json('https://api.groq.com/openai/v1/models', [
            'Authorization' => 'Bearer ' . $api_key,
        ]);
        if (is_wp_error($body)) {
            return $body;
        }

        $models = [];
        foreach ((array) ($body['data'] ?? []) as $m) {
            $id = (string) ($m['id'] ?? '');
            if ($id === '') {
                continue;
            }
            if (preg_match('/whisper|tts|orpheus|guard|safeguard|allam|compound/', $id)) {
                continue;
            }
            $models[] = $id;
        }
        return array_values(array_unique($models));
    }
}
