<?php
/**
 * JOVION AI Assistant — Agent loop.
 *
 * Provider-agnostic iterative loop. Builds a neutral message/tool list,
 * sends it via the active AI provider, dispatches any tool calls the
 * provider returns, and loops until the provider replies with text
 * only.
 *
 * The provider abstraction lives in includes/ai-providers/. This file
 * doesn't know whether it's talking to Gemini, OpenAI, Anthropic, or a
 * future provider — it only knows the neutral request/response shape
 * defined in interface-provider.php.
 *
 * Hard safety stop (MAX_ITERATIONS) prevents runaway tool-call chains.
 * Each provider request counts as one tick against the daily usage limit.
 *
 * @package   JOVION_AI_Assistant
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

class Jovion_Assistant_Agent_Loop {

    /**
     * Hard safety stop. Should never need this many round-trips for a
     * single user message; if we hit the limit something is wrong
     * (model confused, infinite tool-call cycle, etc.) and we bail with
     * a clear error rather than burning infinite API calls.
     */
    const MAX_ITERATIONS = 25;

    /**
     * Tool-name prefix used for JOVION' own abilities. Only abilities
     * under this prefix get exposed to the provider, even if other
     * plugins register additional abilities into the WP registry.
     */
    const ABILITY_PREFIX = 'jovion-assistant/';

    /**
     * M6.29.22: how many of the most recent user turns keep their attached
     * images on the wire. Screenshots are by far the heaviest thing in a
     * payload, and a follow-up question is almost always about the latest
     * one — so older attachments are dropped (with a note) rather than
     * re-uploaded on every round-trip.
     */
    const IMAGE_HISTORY_TURNS = 2;

    // -------------------------------------------------------------------------
    // Public entry point
    // -------------------------------------------------------------------------

    /**
     * Run a chat exchange, including any tool calls the model wants to make.
     *
     * @param array  $messages Chat history in our internal shape:
     *                         [['role'=>'user'|'assistant', 'content'=>str], ...]
     * @param string $api_key  Provider API key.
     * @param callable|null $emit M6.25.0: optional event sink for live
     *                         streaming. Called as $emit($type, $data) with
     *                         types 'token' (incremental reply text) and
     *                         'tool' (a tool about to run). Null = the
     *                         classic blocking behaviour; the return value is
     *                         identical either way.
     * @return array{reply:string, tool_calls:array, iterations:int}|WP_Error
     */
    public static function run(array $messages, string $api_key, $emit = null) {
        $provider      = Jovion_Assistant_AI_Provider_Registry::get_active();

        // M6.23.0: local CPU models use a lean (~300-token) system prompt and
        // chat-first tools instead of the full ~7.5K-token agentic prompt —
        // that prefill is what stalls them past the request timeout.
        $lean = method_exists($provider, 'prefers_lean_context')
            ? (bool) $provider->prefers_lean_context() : false;

        $system_prompt = Jovion_Assistant_Persona::build_system_prompt($lean);
        $all_tools     = self::build_tool_declarations();

        // M6.22.0: per-provider agent tuning. Local caps the tool payload and
        // the iteration count hard (a CPU model can't take the full catalog
        // or 25 slow rounds); cloud providers return 0 / 25 and behave as
        // before.
        $tool_cap = method_exists($provider, 'max_tools_per_call')
            ? (int) $provider->max_tools_per_call() : 0;
        $max_iter = method_exists($provider, 'max_agent_iterations')
            ? (int) $provider->max_agent_iterations() : self::MAX_ITERATIONS;
        if ($max_iter <= 0) { $max_iter = self::MAX_ITERATIONS; }

        // M6.19.33: relevance-based tool selection. Sending all ~50 tool
        // declarations every request is ~8-10K tokens and overruns tight
        // provider windows (Groq free 12K TPM → 413). Send only the tools
        // relevant to this prompt, plus an always-on core set. If the
        // model asks to discover, or references a tool we didn't send, the
        // loop widens (see below) so a wrong guess self-corrects.
        // M6.22.0: select() now also honours the per-provider tool cap, and
        // the widen is bounded (it adds the tools the model actually asked
        // for, not the entire catalog) and re-entrant across iterations.
        $requested_suffixes = [];
        $tools = class_exists('Jovion_Assistant_Tool_Selector')
            ? Jovion_Assistant_Tool_Selector::select($all_tools, $messages, false, $tool_cap, $lean)
            : $all_tools;

        // Start the working conversation with the incoming user/assistant
        // history. New entries (assistant tool-call turns + user tool-result
        // turns) get appended as the loop runs.
        $convo = self::normalize_inbound_messages($messages);

        // M6.29.22: attached screenshots only survive if the active provider
        // can see them, and only for the most recent turns.
        $convo = self::apply_vision_policy($convo, $provider);

        // M6.28.2: destructive-action confirmation gate. A mutating/destructive
        // tool (delete/deactivate/update/install/edit/run/…) only runs after the
        // admin has explicitly confirmed — protecting against misheard voice
        // commands and accidental one-shot destruction. The "confirmation" is
        // simply whether the admin's latest message is a standalone affirmative
        // (yes / confirm / go ahead), which is naturally produced by the
        // two-turn "I'm about to X — reply yes" flow the gate creates below.
        $user_confirmed = self::latest_user_is_affirmative($messages);

        $tool_call_log = [];
        $iter          = 0;

        // Per-turn dedup cache. Keyed by "ability_name|json(canonical_args)".
        // If the model calls the same tool with the same args twice in a
        // single turn, we return the cached result with a nudge to use the
        // prior result. This was a real failure mode pre-M4.37: a "remove
        // old images, add 1 new" prompt caused 17 repeated get-post calls.
        // Cache stays empty across turns so legitimate "re-read after
        // change" still works on the next user message.
        $call_cache = [];

        while ($iter < $max_iter) {
            $iter++;

            $req_config = [
                'api_key'     => $api_key,
                'system'      => $system_prompt,
                'temperature' => 0.7,
                // M5.08: pass the admin's chosen model from the
                // registry. Pre-M5.08, the model field wasn't
                // included, so providers always used default_model()
                // — making the Setup-tab model picker decorative.
                // get_active_model() validates against the
                // provider's supported_models() list, so a stale
                // option can't surface a deprecated model.
                'model'       => Jovion_Assistant_AI_Provider_Registry::get_active_model(),
            ];

            // M6.24.0 / M6.25.0: choose the streamed provider call when
            // either (a) the provider always streams internally — local, so a
            // slow CPU model behind a tunnel doesn't get cut — or (b) a live
            // browser sink is attached, so cloud providers type their reply
            // out too. Cloud providers keep their plain blocking path on every
            // non-UI surface (Pro API, etc.); they only stream for the live UI.
            $has_streamed    = method_exists($provider, 'send_request_streamed');
            $always_streamed = $has_streamed
                && method_exists($provider, 'use_streamed_requests')
                && $provider->use_streamed_requests();
            $stream_for_ui   = $has_streamed && is_callable($emit);
            $use_streamed    = $always_streamed || $stream_for_ui;

            if ($use_streamed) {
                // M6.25.0: when a live event sink is present (SSE chat
                // endpoint), forward each text fragment to the browser as it
                // generates. Without a sink this is a normal server-side
                // streamed call.
                $on_token = is_callable($emit)
                    ? function ($t) use ($emit) { $emit('token', ['text' => $t]); }
                    : null;
                // M6.25.3: heartbeat during silent phases (prefill, tool-call
                // generation, round-2 prefill) so the browser connection isn't
                // dropped while the model is quiet. No-op without a live sink.
                $on_tick = is_callable($emit)
                    ? function () use ($emit) { $emit('ping', []); }
                    : null;
                $response = $provider->send_request_streamed($convo, $tools, $req_config, $on_token, $on_tick);
            } else {
                $response = $provider->send_request($convo, $tools, $req_config);
            }
            if (is_wp_error($response)) return $response;
            // M6.19.3: per-iteration token accounting (admin chat +
            // anything else that drives the loop, e.g. the Pro API's
            // /agent endpoint).
            // Add-ons (usage accounting) observe every AI request here.
            do_action('jovion_assistant_ai_usage', 'chat', $response);

            // Each provider call counts as a usage tick.
            Jovion_Assistant_Usage::increment();

            $function_calls = $response['function_calls'] ?? [];
            $text_reply     = (string) ($response['text_reply'] ?? '');
            $finish_reason  = (string) ($response['finish_reason'] ?? 'other');

            // M6.22.0: escape hatch, now bounded + re-entrant. If the model
            // called discover-abilities or reached for a tool we didn't send,
            // add the tools it actually asked for to the running priority set
            // and rebuild the (capped) tool list. Uncapped providers still
            // get the FULL set, exactly as before; capped providers (local)
            // get discover + the requested tools + fill to the cap — never
            // the whole catalog. Re-runs each round so the model can keep
            // acquiring tools it needs without the payload ballooning.
            if (class_exists('Jovion_Assistant_Tool_Selector')
                && Jovion_Assistant_Tool_Selector::should_widen($function_calls, $tools)) {
                $requested_suffixes = array_values(array_unique(array_merge(
                    $requested_suffixes,
                    Jovion_Assistant_Tool_Selector::requested_suffixes($function_calls)
                )));
                $tools = Jovion_Assistant_Tool_Selector::widen($all_tools, $requested_suffixes, $tool_cap);
            }

            // No function calls → model is done; return its final text.
            if (empty($function_calls)) {
                // M6.23.1: weak local models sometimes type a tool call as
                // JSON into their answer instead of using the structured
                // channel, so the raw blob leaks to the user. Strip it.
                if ($lean) {
                    $text_reply = self::strip_verbalized_tool_calls($text_reply);
                }
                $reply = self::final_reply_for($text_reply, $finish_reason);
                if ($reply instanceof WP_Error) return $reply;
                return [
                    'reply'       => $reply,
                    'tool_calls'  => $tool_call_log,
                    'iterations'  => $iter,
                ];
            }

            // M6.28.2: confirmation gate. If the model wants to run a
            // destructive/mutating tool and the admin hasn't explicitly
            // confirmed this turn, DO NOT execute anything — describe what
            // would happen and ask for a yes. The action runs on the next turn
            // once the admin confirms. Deterministic (not model-dependent), so
            // even a weak model can't be talked past it, and a misheard voice
            // command can't trigger a one-shot deletion.
            if (!$user_confirmed) {
                $pending_destructive = [];
                foreach ($function_calls as $fc) {
                    $an = self::resolve_ability_name((string) ($fc['name'] ?? ''));
                    if (self::is_destructive_ability($an, (array) ($fc['arguments'] ?? []))) {
                        $pending_destructive[] = self::describe_destructive_action($an, (array) ($fc['arguments'] ?? []));
                    }
                }
                if (!empty($pending_destructive)) {
                    $list = (count($pending_destructive) === 1)
                        ? $pending_destructive[0]
                        : implode('; and ', $pending_destructive);
                    $confirm_msg = sprintf(
                        /* translators: %s is a description of the action(s) to be performed. */
                        __("Before I do that, I need you to confirm — I'm about to %s. This can change or remove things on your site and I won't proceed until you say so. Reply \"yes\" to go ahead, or tell me what you'd like instead.", 'jovion-assistant'),
                        $list
                    );
                    return [
                        'reply'                 => $confirm_msg,
                        'tool_calls'            => $tool_call_log,
                        'iterations'            => $iter,
                        'awaiting_confirmation' => true,
                    ];
                }
            }

            // Model wants to invoke tools. Append the assistant turn that
            // contains the calls so context stays coherent across the loop.
            //
            // M5.08: assign a stable, unique ID to each tool call BEFORE
            // sending it to the provider. Pre-M5.08, each provider
            // synthesized its own IDs by mapping ability_name → id,
            // which BROKE when the model called the same tool twice in
            // one turn (e.g. "update Yoast and Astra" → two
            // update-plugin calls). The second call overwrote the
            // first in the map, and the tool_result for the first got
            // misattributed. Result: OpenAI rejected the request with
            // "duplicate tool_call_id", Anthropic with a similar
            // mismatch error.
            //
            // Format: tc_<iter>_<index_in_turn>. Stable within a single
            // turn; collision-proof across turns.
            $assistant_calls = [];
            foreach ($function_calls as $idx => $fc) {
                $call_id = sprintf('tc_%d_%d', $iter, $idx);
                $call = [
                    'id'        => $call_id,
                    'name'      => (string) ($fc['name'] ?? ''),
                    'arguments' => (array) ($fc['arguments'] ?? []),
                ];
                // M6.28.1: provider-specific opaque field (Gemini 3.x thought
                // signature). Carried verbatim so the Gemini provider can echo
                // it back in history; other providers simply ignore it.
                if (!empty($fc['_thought_signature'])) {
                    $call['_thought_signature'] = (string) $fc['_thought_signature'];
                }
                $assistant_calls[] = $call;
            }
            $convo[] = [
                'role'       => 'assistant',
                'content'    => $text_reply,
                'tool_calls' => $assistant_calls,
            ];

            // Execute each tool, build a single user turn that supplies all
            // of the results (matches how Gemini / OpenAI / Anthropic all
            // expect parallel tool results to be returned).
            //
            // M5.08: each tool_result carries the same `id` as the matching
            // tool_call in the assistant turn above, so providers that
            // require ID correlation (OpenAI's tool_call_id, Anthropic's
            // tool_use_id) can match results to calls 1:1 even when the
            // same tool is called multiple times in one turn.
            $tool_results = [];
            foreach ($function_calls as $idx => $fc) {
                $call_id  = sprintf('tc_%d_%d', $iter, $idx);
                $raw_name = (string) ($fc['name'] ?? '');
                $args     = (array) ($fc['arguments'] ?? []);

                // Resolve provider-supplied name to canonical ability name.
                $ability_name = self::resolve_ability_name($raw_name);

                // M6.25.0: tell the live stream a tool is about to run. Also
                // acts as a heartbeat that keeps the SSE connection alive
                // across the (non-streaming) tool-execution gap between rounds.
                if (is_callable($emit)) {
                    $short = preg_replace('#^.*/#', '', $ability_name);
                    $emit('tool', ['name' => $short]);
                }

                // Stable cache key from name + canonically-sorted args.
                $canonical_args = self::canonicalize_for_cache($args);
                $cache_key = $ability_name . '|' . wp_json_encode($canonical_args);

                if (isset($call_cache[$cache_key])) {
                    $cached       = $call_cache[$cache_key];
                    $cached_count = (int) ($call_cache[$cache_key . '__count'] ?? 1);
                    $call_cache[$cache_key . '__count'] = $cached_count + 1;

                    $result = $cached;
                    if (is_array($result)) {
                        $result['_jovion_assistant_note'] = sprintf(
                            'You already called %s with these args earlier this turn. Use the previous result instead of re-calling. (Repeat #%d.)',
                            $ability_name,
                            $cached_count + 1
                        );
                    }

                    $log_entry = ['name' => $ability_name, 'args' => $args, 'cached' => true];
                    if (is_array($result) && isset($result['success'])) {
                        $log_entry['success'] = (bool) $result['success'];
                    }
                    $tool_call_log[] = $log_entry;
                } else {
                    $result = self::execute_ability($ability_name, $args);

                    // Cache both success and failure — failures cache too
                    // so the model doesn't loop retrying.
                    $call_cache[$cache_key]              = $result;
                    $call_cache[$cache_key . '__count']  = 1;

                    $log_entry = ['name' => $ability_name, 'args' => $args];
                    if (is_array($result)) {
                        if (isset($result['success'])) {
                            $log_entry['success'] = (bool) $result['success'];
                        }
                        if (!empty($result['error']))      $log_entry['error']      = (string) $result['error'];
                        if (!empty($result['error_code'])) $log_entry['error_code'] = (string) $result['error_code'];
                    }
                    $tool_call_log[] = $log_entry;
                }

                $tool_results[] = [
                    'id'     => $call_id,
                    'name'   => $ability_name,
                    'result' => is_array($result) ? $result : ['data' => $result],
                ];
            }

            $convo[] = [
                'role'         => 'user',
                'content'      => '',
                'tool_results' => $tool_results,
            ];
        }

        // Exited the loop → hit the safety stop.
        return new WP_Error(
            'agent_loop_runaway',
            __("That request got too complex and I had to stop. Try breaking it into smaller steps.", 'jovion-assistant')
        );
    }

    // -------------------------------------------------------------------------
    // Final-reply assembly (handles empty turns and provider finish reasons)
    // -------------------------------------------------------------------------

    /**
     * M6.23.1: defensive cleanup for weak local models. Small models (e.g.
     * llama3.2:3b) sometimes emit a tool call as literal JSON in their text
     * instead of using the structured function-call channel, so the raw
     * blob leaks into the visible reply. Remove JSON objects that look like
     * one of OUR tool calls — {"name":"...jovion/discover/__...","parameters"
     * |"arguments":{...}} — optionally wrapped in ``` fences or <tool_call>
     * tags. Conservative: only strips blobs whose "name" looks like a JOVION
     * tool, so ordinary JSON the admin asked for is left untouched.
     */
    private static function strip_verbalized_tool_calls(string $text): string {
        if (strpos($text, '"name"') === false) {
            return $text;
        }

        // Drop explicit <tool_call>…</tool_call> wrappers wholesale.
        $text = preg_replace('/<tool_call>.*?<\/tool_call>/is', '', $text);

        // A tool-call blob whose name looks like one of ours. Flat args only
        // ([^{}]*) so we never eat surrounding prose or leave stray braces.
        $blob = '\{\s*"name"\s*:\s*"[^"]*(?:jovion|discover|__)[^"]*"\s*,\s*"(?:parameters|arguments)"\s*:\s*\{[^{}]*\}\s*\}';

        // Fenced first (```json { … } ```), then bare.
        $text = preg_replace('/```(?:json)?\s*' . $blob . '\s*```/is', '', $text);
        $text = preg_replace('/' . $blob . '/is', '', $text);

        // Tidy whitespace left behind.
        $text = preg_replace('/[ \t]{2,}/', ' ', $text);
        $text = preg_replace('/\n{3,}/', "\n\n", $text);

        return trim($text);
    }

    /**
     * Build the final reply string when the model returns no further tool
     * calls. Branches on finish_reason to give actionable error messages
     * for empty turns instead of a single generic fallback.
     */
    private static function final_reply_for(string $text_reply, string $finish_reason) {
        if ($finish_reason === 'safety') {
            return new WP_Error(
                'safety_block',
                __("I can't respond to that — the model's safety filters blocked it. Try rephrasing.", 'jovion-assistant')
            );
        }

        if ($text_reply !== '') return $text_reply;

        // Empty reply — model returned both no text AND no tool calls.
        // Different finish reasons need different actionable messages.
        switch ($finish_reason) {
            case 'max_tokens':
                // Output budget exhausted — likely mid-way through a long
                // tool-call argument or blog post.
                return __('That response got cut off because it exceeded the output limit. Try breaking the request into smaller steps (e.g. "create the post first, then add the image" instead of one big request).', 'jovion-assistant');
            case 'recitation':
                return __("I can't reproduce that content directly. Try paraphrasing or asking me to write something original.", 'jovion-assistant');
            case 'malformed':
                // Provider's tool-call serializer failed. Pre-M4.43 this
                // was Gemini choking on Gutenberg block markup in tool
                // arguments — fixed by the html-to-blocks converter. If
                // it happens again, surface clearly.
                return __("The model tried to call a tool but the call came back malformed. Try a simpler request, or rephrase what you'd like done.", 'jovion-assistant');
            case 'other':
            case '':
                // Most common: model interpreted a one-word reply ("yes",
                // "ok") as conversation-ending without taking the action.
                return __('Hmm, I didn\'t complete that. Try restating what you\'d like done — being explicit helps (e.g. "Yes, publish it now").', 'jovion-assistant');
            default:
                return sprintf(
                    /* translators: %s: stop reason reported by the model */
                    __('I didn\'t finish that one (the model stopped with reason: %s). Try rephrasing or breaking it into smaller steps.', 'jovion-assistant'),
                    $finish_reason
                );
        }
    }

    // -------------------------------------------------------------------------
    // Inbound message normalization
    // -------------------------------------------------------------------------

    /**
     * Normalize the caller-supplied chat history into the internal shape
     * the provider interface expects. The caller passes
     * [['role'=>'user'|'assistant', 'content'=>str], ...] — no tool_calls
     * or tool_results because those are built inside the loop.
     */
    private static function normalize_inbound_messages(array $messages): array {
        $out = [];
        foreach ($messages as $msg) {
            if (!is_array($msg) || !isset($msg['role'], $msg['content'])) continue;
            $role = ($msg['role'] === 'assistant') ? 'assistant' : 'user';
            $entry = [
                'role'    => $role,
                'content' => (string) $msg['content'],
            ];
            // M6.29.22: attached screenshots ride along on the user turn so the
            // provider translators can emit them as native image parts. Shape:
            // [['mime' => 'image/png', 'data' => '<base64, no data: prefix>']].
            // Validated upstream in the REST layer; this only carries it.
            if ($role === 'user' && !empty($msg['images']) && is_array($msg['images'])) {
                $images = [];
                foreach ($msg['images'] as $img) {
                    if (!is_array($img) || empty($img['mime']) || empty($img['data'])) continue;
                    $images[] = [
                        'mime' => (string) $img['mime'],
                        'data' => (string) $img['data'],
                    ];
                }
                if ($images !== []) {
                    $entry['images'] = $images;
                }
            }
            $out[] = $entry;
        }
        return $out;
    }

    /**
     * M6.29.22: reconcile attached images with what the active provider can
     * actually do.
     *
     * Two jobs:
     *
     *  1. If the provider has no vision, strip the images and leave the model
     *     a plain-language note in their place. The alternative — dropping
     *     them silently — produces the worst possible failure: JOVION
     *     confidently answering about a screenshot it never received. The note
     *     makes it say so instead.
     *
     *  2. Cap how far back images travel. Only the most recent
     *     IMAGE_HISTORY_TURNS user turns keep theirs; older ones are replaced
     *     with a short marker. The browser already trims this, but a long
     *     conversation reaching the loop from anywhere else (Pro API, a
     *     replayed transcript) would otherwise re-upload every screenshot on
     *     every round-trip of every turn.
     */
    private static function apply_vision_policy(array $convo, $provider): array {
        $supports = method_exists($provider, 'supports_vision')
            ? (bool) $provider->supports_vision() : false;

        $label = method_exists($provider, 'label') ? (string) $provider->label() : '';
        $kept  = 0;

        for ($i = count($convo) - 1; $i >= 0; $i--) {
            if (empty($convo[$i]['images'])) continue;

            $count   = count($convo[$i]['images']);
            $content = isset($convo[$i]['content']) ? (string) $convo[$i]['content'] : '';

            if (!$supports) {
                unset($convo[$i]['images']);
                $convo[$i]['content'] = trim(
                    $content . "\n\n" . sprintf(
                        /* translators: 1: number of images, 2: provider label */
                        _n(
                            '[The admin attached %1$d image, but the active provider (%2$s) cannot view images. Tell them to switch to a vision-capable provider in JOVION → Setup, and answer from the text alone.]',
                            '[The admin attached %1$d images, but the active provider (%2$s) cannot view images. Tell them to switch to a vision-capable provider in JOVION → Setup, and answer from the text alone.]',
                            $count,
                            'jovion-assistant'
                        ),
                        $count,
                        $label
                    )
                );
                continue;
            }

            if ($kept < self::IMAGE_HISTORY_TURNS) {
                $kept++;
                continue;
            }

            unset($convo[$i]['images']);
            $convo[$i]['content'] = trim(
                $content . "\n\n" . sprintf(
                    /* translators: %d: number of images */
                    _n(
                        '[%d image was attached to this earlier message; it is no longer in context.]',
                        '[%d images were attached to this earlier message; they are no longer in context.]',
                        $count,
                        'jovion-assistant'
                    ),
                    $count
                )
            );
        }

        return $convo;
    }

    // -------------------------------------------------------------------------
    // Tool registry → neutral declarations
    // -------------------------------------------------------------------------

    /**
     * Ability namespaces the agent may see and call (M6.18).
     *
     * 'jovion-assistant' is always included. Site developers can
     * expose their own registered abilities to the agent:
     *
     *   add_filter('jovion_assistant_allowed_ability_namespaces',
     *       fn($ns) => array_merge($ns, ['mysite']));
     *
     * then register e.g. 'mysite/book-appointment' via
     * wp_register_ability() and the agent can call it like any
     * built-in tool. Constraints, enforced here:
     *  - hyphen-only, lowercase alphanumeric namespaces (underscores
     *    would not survive the provider name round trip, which splits
     *    encoded names on the FIRST '__')
     *  - each ability still runs through its own permission_callback;
     *    exposing a namespace grants visibility, not extra capability.
     */
    public static function allowed_namespaces(): array {
        $extra = apply_filters('jovion_assistant_allowed_ability_namespaces', []);
        $namespaces = ['jovion-assistant'];
        foreach ((array) $extra as $ns) {
            if (!is_string($ns)) continue;
            $ns = trim($ns, "/ \t");
            if ($ns === '' || $ns === 'jovion-assistant') continue;
            if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $ns)) continue; // hyphen-only
            $namespaces[] = $ns;
        }
        return array_values(array_unique($namespaces));
    }

    /** Does this canonical ability name live in an allowed namespace? */
    public static function namespace_allowed(string $ability_name): bool {
        foreach (self::allowed_namespaces() as $ns) {
            if (strpos($ability_name, $ns . '/') === 0) return true;
        }
        return false;
    }

    /**
     * Abilities the site owner has withheld from EVERY agent path — chat,
     * Copilot, and any add-on that runs tools, alike.
     *
     *   add_filter('jovion_assistant_excluded_abilities',
     *       fn($n) => array_merge($n, ['jovion-assistant/install-plugin']));
     *
     * WHY A FILTER
     *     Per-site settings are state an admin sets by hand. An agency
     *     running twenty sites needs
     *     to state the policy once, in a mu-plugin, and have it hold
     *     everywhere — including on a site restored from a backup whose
     *     checkboxes predate the policy. Code is the only place that
     *     survives that.
     *
     * Bare suffixes are accepted ('install-plugin') and read as
     * 'jovion-assistant/install-plugin', because that is what people will
     * write and silently ignoring it would be the worst possible failure
     * for a security control.
     *
     * @since 1.0.0
     */
    public static function excluded_abilities(): array {
        $raw = apply_filters('jovion_assistant_excluded_abilities', []);
        $out = [];
        foreach ((array) $raw as $name) {
            if (!is_string($name)) continue;
            $name = trim($name, "/ \t");
            if ($name === '') continue;
            if (strpos($name, '/') === false) $name = 'jovion-assistant/' . $name;
            $out[strtolower($name)] = true;
        }
        return $out;
    }

    /**
     * Is this ability withheld? Checked in two places on purpose: when
     * building declarations, so the model never learns the tool exists, and
     * again at execution, so a name that reached the model some other way —
     * a cached declaration set, a resumed conversation, a provider echoing
     * back an old tool name — still cannot run. A visibility filter that is
     * only enforced at visibility is not a control.
     *
     * @since 1.0.0
     */
    public static function ability_excluded(string $ability_name): bool {
        $excluded = self::excluded_abilities();
        if (!$excluded) return false;
        return isset($excluded[strtolower(trim($ability_name, "/ \t"))]);
    }

    /**
     * Build the neutral tool declaration list. Each provider converts
     * this into its own vendor-specific shape.
     */
    private static function build_tool_declarations(): array {
        if (!function_exists('wp_get_abilities')) return [];

        $declarations = [];
        foreach (wp_get_abilities() as $ability) {
            $name = is_object($ability) && method_exists($ability, 'get_name')
                ? $ability->get_name()
                : (is_array($ability) ? ($ability['name'] ?? '') : '');
            if (!is_string($name) || !self::namespace_allowed($name)) continue;
            if (self::ability_excluded($name)) continue; // M6.30

            $desc = is_object($ability) && method_exists($ability, 'get_description')
                ? (string) $ability->get_description()
                : (string) (is_array($ability) ? ($ability['description'] ?? '') : '');

            $schema = is_object($ability) && method_exists($ability, 'get_input_schema')
                ? $ability->get_input_schema()
                : (is_array($ability) ? ($ability['input_schema'] ?? null) : null);

            $declarations[] = [
                'name'        => $name,
                'description' => $desc,
                'parameters'  => $schema,
            ];
        }
        return $declarations;
    }

    // -------------------------------------------------------------------------
    // Ability name resolution
    // -------------------------------------------------------------------------

    /**
     * Resolve a provider-supplied tool name to a canonical WP ability
     * name. Most of the time providers return what we sent. Gemini
     * sometimes drops the namespace prefix; OpenAI and Anthropic may
     * alter casing. This resolver handles all known oddities.
     */
    private static function resolve_ability_name(string $supplied): string {
        // Already canonical (contains a slash AND is registered).
        if (strpos($supplied, '/') !== false
            && function_exists('wp_get_ability')
            && wp_get_ability($supplied)) {
            return $supplied;
        }

        // Underscore namespace form: 'jovion_assistant__site_health'.
        if (strpos($supplied, '__') !== false) {
            [$prefix, $rest] = explode('__', $supplied, 2);
            $candidate = str_replace('_', '-', $prefix) . '/' . str_replace('_', '-', $rest);
            if (function_exists('wp_get_ability') && wp_get_ability($candidate)) {
                return $candidate;
            }
        }

        // Local-only form: 'site_health' or 'site-health' (Gemini drops
        // the namespace under load sometimes).
        if (strpos($supplied, '__') === false && strpos($supplied, '/') === false) {
            $candidate = self::ABILITY_PREFIX . str_replace('_', '-', $supplied);
            if (function_exists('wp_get_ability') && wp_get_ability($candidate)) {
                return $candidate;
            }
        }

        // Last resort: scan the full registry with normalized comparison.
        // Catches camelCase, mixed casing, stray punctuation.
        if (function_exists('wp_get_abilities')) {
            $normalized_target = strtolower(preg_replace('/[^a-z0-9]/i', '', $supplied));
            foreach (wp_get_abilities() as $ability) {
                $name = is_object($ability) && method_exists($ability, 'get_name')
                    ? $ability->get_name()
                    : (is_array($ability) ? ($ability['name'] ?? '') : '');
                if (!is_string($name) || $name === '') continue;
                $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', $name));
                if ($normalized === $normalized_target) {
                    return $name;
                }
            }
        }

        // Couldn't resolve. Return the supplied name unchanged so
        // execute_ability surfaces "I don't have a 'X' tool" with the
        // model's actual input.
        return $supplied;
    }

    // -------------------------------------------------------------------------
    // M6.28.2: destructive-action confirmation gate
    // -------------------------------------------------------------------------

    /**
     * Is the admin's most recent human message a standalone affirmative
     * ("yes", "confirm", "go ahead")? This is what lets a gated destructive
     * action proceed on the turn after the gate asked for confirmation. We
     * look only at human text turns — tool-result turns are skipped.
     *
     * Deliberately conservative: bare "ok"/"okay" do NOT count (too easily an
     * acknowledgement rather than a go-ahead), and anything longer than a few
     * words is treated as a fresh instruction, not a confirmation.
     */
    private static function latest_user_is_affirmative(array $messages): bool {
        $text = '';
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            $m = $messages[$i];
            if (!is_array($m) || ($m['role'] ?? '') !== 'user') continue;
            if (!empty($m['tool_results'])) continue; // not a human turn
            $c = (string) ($m['content'] ?? '');
            if (trim($c) === '') continue;
            $text = $c;
            break;
        }
        if ($text === '') return false;

        $t = strtolower($text);
        $t = preg_replace('/[^a-z0-9 ]+/', ' ', $t);
        $t = trim(preg_replace('/\s+/', ' ', $t));
        if ($t === '') return false;

        $exact = [
            'yes', 'yep', 'yeah', 'yup', 'confirm', 'confirmed', 'do it',
            'go ahead', 'proceed', 'affirmative', 'sure', 'please do',
            'yes please', 'do it now', 'go for it', 'please proceed',
            'yes do it', 'confirm it', 'yes confirm', 'yes go ahead',
        ];
        if (in_array($t, $exact, true)) return true;

        // Short lead-in affirmatives ("yes, delete it" → still a confirmation),
        // but only when brief — a longer sentence is a fresh command.
        if (preg_match('/^(yes|yep|yeah|yup|confirm|confirmed|affirmative)\b/', $t)
            && str_word_count($t) <= 4) {
            return true;
        }
        return false;
    }

    /**
     * Does this ability change site/file/content state (and therefore require
     * confirmation), as opposed to a read-only inspection? Classified by the
     * ability's annotations and its verb, so it also covers tools an add-on
     * registers. Public so an add-on's own approval gates can use the same
     * definition of "destructive" as the chat confirmation.
     */
    public static function is_destructive_ability(string $ability_name, array $args = []): bool {
        $suffix = preg_replace('#^.*/#', '', $ability_name);
        $suffix = strtolower($suffix);

        // An add-on that registers tools whose behaviour this classifier
        // cannot see (for example proxies to another service) answers for
        // them; null means "no opinion".
        $verdict = apply_filters('jovion_assistant_ability_is_destructive', null, $ability_name, $args);
        if ($verdict !== null) {
            return (bool) $verdict;
        }

        // M6.29.12: explicit annotations, so the confirmation gate also covers
        // tools whose mutating verb is not the leading token and would
        // otherwise slip past the verb heuristic below.
        $ann = self::ability_annotations($ability_name);
        if (is_array($ann)) {
            // requires_confirmation: JOVION's explicit "always gate" flag, for
            // immediate destructive writes that keep the MCP `destructive` hint
            // false to avoid wedging some MCP adapters.
            if (!empty($ann['requires_confirmation'])) {
                return true;
            }
            if (!empty($ann['destructive'])) {
                return true;
            }
        }

        // Explicitly safe, read-only inspections.
        $safe_prefixes = ['list-', 'get-', 'read-', 'discover-', 'show-', 'find-', 'search-', 'inspect-', 'count-', 'view-', 'fetch-', 'preview-'];
        foreach ($safe_prefixes as $p) {
            if (strpos($suffix, $p) === 0) return false;
        }
        $safe_exact = ['site-health', 'media-audit', 'seo-inventory', 'maintenance-report', 'list-memories', 'list-plugins', 'list-themes', 'list-posts'];
        if (in_array($suffix, $safe_exact, true)) return false;

        // Mutating / destructive verbs → confirmation required.
        $mutating = [
            'delete-', 'remove-', 'deactivate-', 'activate-', 'install-', 'uninstall-',
            'update-', 'upgrade-', 'create-', 'add-', 'edit-', 'write-', 'modify-',
            'replace-', 'run-', 'execute-', 'exec-', 'set-', 'reset-', 'disable-',
            'enable-', 'trash-', 'publish-', 'unpublish-', 'move-', 'rename-',
            'rollback-', 'restore-', 'import-', 'clear-', 'purge-', 'wipe-', 'drop-',
        ];
        foreach ($mutating as $v) {
            if (strpos($suffix, $v) === 0) return true;
        }

        // Unknown verb: default to safe so we don't gate read tools we didn't
        // list. The mutating set above already covers every known write/destroy
        // ability across Free and Pro.
        return false;
    }

    /** @var array Per-request cache of ability annotation arrays, keyed by name. */
    private static $ability_annotation_cache = [];

    /**
     * Read an ability's `annotations` meta as a plain array (readonly,
     * destructive, idempotent, requires_confirmation), or null if unavailable.
     * Normalises object|array shapes and caches per request.
     */
    /**
     * Public since M6.30.6 so an add-on's approval gate can ask whether an
     * ability has declared itself read-only. Same accessor, same cache — a
     * gate must not grow its own idea of what an annotation says.
     */
    public static function ability_annotations(string $ability_name) {
        if (array_key_exists($ability_name, self::$ability_annotation_cache)) {
            return self::$ability_annotation_cache[$ability_name];
        }
        $out = null;
        if (function_exists('wp_get_ability')) {
            $ability = wp_get_ability($ability_name);
            if ($ability && method_exists($ability, 'get_meta')) {
                $meta = $ability->get_meta();
                $ann  = null;
                if (is_array($meta) && isset($meta['annotations'])) {
                    $ann = $meta['annotations'];
                } elseif (is_object($meta) && isset($meta->annotations)) {
                    $ann = $meta->annotations;
                }
                if ($ann !== null) {
                    // Normalise object|array → plain array.
                    $decoded = json_decode(wp_json_encode($ann), true);
                    if (is_array($decoded)) {
                        $out = $decoded;
                    }
                }
            }
        }
        self::$ability_annotation_cache[$ability_name] = $out;
        return $out;
    }

    /**
     * Build a short human-readable description of a destructive action for the
     * confirmation prompt, e.g. "permanently delete the plugin
     * `desktop-mode/desktop-mode.php`".
     */
    public static function describe_destructive_action(string $ability_name, array $args): string {
        $suffix = preg_replace('#^.*/#', '', $ability_name);
        $verb   = str_replace('-', ' ', strtolower($suffix));

        // An add-on may word the confirmation for its own tools.
        $described = apply_filters('jovion_assistant_describe_action', '', $ability_name, $args);
        if (is_string($described) && $described !== '') {
            return $described;
        }

        // Pull the most identifying argument, if any. plugin_file and
        // stylesheet come first: they are what the plugin and theme tools
        // actually take, and without them the prompt read "update plugin."
        $detail = '';
        foreach (['plugin_file', 'plugin_name', 'plugin', 'plugin_slug', 'stylesheet', 'theme_name', 'theme', 'theme_slug', 'slug', 'file', 'path', 'post_id', 'id', 'name', 'title', 'url'] as $k) {
            if (isset($args[$k]) && is_scalar($args[$k]) && (string) $args[$k] !== '') {
                $detail = ' ' . self::describe_target($k, (string) $args[$k]);
                break;
            }
        }

        // A touch of natural phrasing for the most common destructive verbs.
        if (strpos($suffix, 'delete-') === 0 || strpos($suffix, 'remove-') === 0) {
            /* translators: %1$s: action description, %2$s: name */
            return sprintf(__('permanently %1$s%2$s', 'jovion-assistant'), $verb, $detail);
        }
        // No __() here: the string is nothing but placeholders, so there is
        // nothing to translate — the verb and the detail are each already
        // localized (or are a literal identifier) by the time they arrive.
        return $verb . $detail;
    }

    /**
     * Name an installed plugin or theme the way the admin knows it, e.g.
     * "Akismet Anti-spam (`akismet/akismet.php`)", resolving the argument the
     * same way the tool will. Anything else, or an argument that doesn't
     * resolve to exactly one installed item, is shown as given.
     */
    private static function describe_target(string $key, string $value): string {
        $raw = '`' . $value . '`';
        if (!class_exists('Jovion_Assistant_Resolvers')) {
            return $raw;
        }

        $name = '';
        $id   = '';
        if (in_array($key, ['plugin_file', 'plugin_name', 'plugin', 'plugin_slug'], true)) {
            $file = Jovion_Assistant_Resolvers::plugin_file($value);
            if (is_string($file)) {
                $all  = get_plugins(); // plugin_file() loaded plugin.php
                $id   = $file;
                $name = (string) ($all[$file]['Name'] ?? '');
            }
        } elseif (in_array($key, ['stylesheet', 'theme_name', 'theme', 'theme_slug'], true)) {
            $stylesheet = Jovion_Assistant_Resolvers::theme_stylesheet($value);
            if (is_string($stylesheet)) {
                $id   = $stylesheet;
                $name = (string) wp_get_theme($stylesheet)->get('Name');
            }
        }

        $name = trim(wp_strip_all_tags($name));
        if ($id === '') {
            return $raw;
        }
        return $name !== '' ? $name . ' (`' . $id . '`)' : '`' . $id . '`';
    }

    // -------------------------------------------------------------------------
    // Tool execution
    // -------------------------------------------------------------------------

    /**
     * Execute an ability by canonical name and return a structured
     * payload the model can consume. Always returns an array — even
     * exceptions and WP_Errors are wrapped so the provider sees
     * structured error info and can react.
     */
    /**
     * Run an ability, recording it.
     *
     * `$existing_trail` lets a caller that already recorded this run in the
     * Activity trail pass that row in, so it is closed rather than a second
     * row opened. Every run, from any caller, goes through this one executor
     * with the same exclusion filter, capability gate and error wrapping.
     *
     * @param int $existing_trail Row to close, or 0 to open a fresh one.
     */
    public static function execute_ability(string $ability_name, array $args, int $existing_trail = 0): array {
        // M6.29.29: every tool run funnels through here, so this is the one
        // place that can record what JOVION last did without having to touch
        // each tool. The command center's LAST ACTION / RESULT rows read it.
        //
        // M6.30: the same choke point opens an activity row. It is opened
        // BEFORE the call so a snapshot taken mid-run has a row to attach
        // itself to, and closed after with the outcome. A trail id of 0 means
        // the trail is unavailable — the tool still runs.
        $trail = $existing_trail;
        if ($trail > 0 && class_exists('Jovion_Assistant_Activity')) {
            // The caller recorded this run earlier. Adopting the row starts the
            // clock and makes any snapshot taken during the run attach to it,
            // so the run gets its Revert button like any other.
            Jovion_Assistant_Activity::adopt($trail);
        }
        if ($trail === 0 && class_exists('Jovion_Assistant_Activity')) {
            $trail = Jovion_Assistant_Activity::open([
                'ability'     => $ability_name,
                'args'        => $args,
                'actor'       => 'chat',
                'summary'     => self::is_destructive_ability($ability_name, $args)
                    ? self::describe_destructive_action($ability_name, $args)
                    : '',
            ]);
        }

        $result = self::execute_ability_inner($ability_name, $args);

        if ($trail > 0) {
            Jovion_Assistant_Activity::close($trail, $result);
        }
        if (class_exists('Jovion_Assistant_Command_Center')) {
            Jovion_Assistant_Command_Center::record_action(
                $ability_name,
                !empty($result['success'])
            );
        }
        return $result;
    }

    private static function execute_ability_inner(string $ability_name, array $args): array {
        // Only abilities in JOVION's allowed namespaces may run. The
        // declarations sent to the model are already filtered this way; this
        // stops a name that arrives by any other route (a hallucinated or
        // prompt-injected call) from reaching another plugin's abilities.
        if (!self::namespace_allowed($ability_name)) {
            return [
                'success' => false,
                'error'   => __('That tool is not available to JOVION.', 'jovion-assistant'),
            ];
        }

        // M6.30: second gate for jovion_assistant_excluded_abilities. The
        // declaration filter already hides these, so reaching here means the
        // name arrived some other way — and that is exactly the case a
        // site owner is filtering to stop.
        if (self::ability_excluded($ability_name)) {
            return [
                'success' => false,
                'error'   => __('That tool has been disabled on this site by its administrator.', 'jovion-assistant'),
            ];
        }

        if (!function_exists('wp_get_ability')) {
            return [
                'success' => false,
                'error'   => __('WordPress Abilities API is not available.', 'jovion-assistant'),
            ];
        }
        $ability = wp_get_ability($ability_name);
        if (!$ability) {
            $clean_name = preg_replace('#^jovion-assistant/#', '', $ability_name);
            return [
                'success' => false,
                /* translators: %s: tool name */
                'error'   => sprintf(__("I don't have a '%s' tool. Try rephrasing what you'd like done.", 'jovion-assistant'), $clean_name),
            ];
        }

        // Capability gate: JOVION tools require manage_options. The
        // abilities each have their own permission_callback, but a
        // top-level check gives a cleaner error message.
        if (!current_user_can('manage_options')) {
            return [
                'success' => false,
                'error'   => __('You need WordPress admin (manage_options) to use this tool. Sign in as an administrator and try again.', 'jovion-assistant'),
            ];
        }

        try {
            $result = is_object($ability) && method_exists($ability, 'execute')
                ? $ability->execute($args)
                : null;
        } catch (\Throwable $t) {
            return [
                'success' => false,
                'error'   => sprintf('%s: %s', get_class($t), $t->getMessage()),
            ];
        }

        if (is_wp_error($result)) {
            return [
                'success'    => false,
                'error_code' => $result->get_error_code(),
                'error'      => $result->get_error_message(),
            ];
        }

        // Some tools return their own structured success/failure payloads.
        // Preserve explicit failures at the top level so the model and the
        // chat UI don't treat a failed call as a win.
        if (is_array($result) && array_key_exists('success', $result) && $result['success'] === false) {
            return $result;
        }

        // Wrap successful results consistently as {success: true, data: ...}
        // regardless of return shape.
        return [
            'success' => true,
            'data'    => $result,
        ];
    }

    // -------------------------------------------------------------------------
    // Per-turn dedup helper
    // -------------------------------------------------------------------------

    /**
     * Recursively normalize an array's keys so {a:1,b:2} and {b:2,a:1}
     * both produce the same JSON-encoded form. Used to build stable
     * cache keys for the per-turn dedup. Sequential arrays preserve
     * order; only associative keys are sorted.
     */
    private static function canonicalize_for_cache($value) {
        if (!is_array($value)) return $value;
        $value = array_map([self::class, 'canonicalize_for_cache'], $value);
        if (!empty($value) && array_keys($value) !== range(0, count($value) - 1)) {
            ksort($value);
        }
        return $value;
    }
}
