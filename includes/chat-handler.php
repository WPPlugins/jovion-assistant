<?php
/**
 * Jovion Assistant Chat Handler.
 *
 * Exposes REST API endpoints for the chat bubble:
 *   POST /wp-json/jovion-assistant/v1/chat — send a message, get a reply
 *   POST /wp-json/jovion-assistant/v1/test — verify Gemini API key works
 *
 * All endpoints require manage_options capability (admin only).
 */

if (!defined('ABSPATH')) {
    exit;
}

class Jovion_Assistant_Chat_Handler {

    // M4.52: All AI provider HTTP transport lives in
    // includes/ai-providers/. This class used to keep its own
    // GEMINI_API_BASE / GEMINI_MODEL constants and a private
    // call_gemini() helper, but they're gone — both the agent loop
    // and the connection-test endpoint now route through
    // Jovion_Assistant_AI_Provider_Registry::get_active().

    /**
     * Register REST routes.
     */
    public static function register_rest_routes() {
        register_rest_route('jovion-assistant/v1', '/chat', [
            'methods'             => WP_REST_Server::CREATABLE, // POST
            'callback'            => [__CLASS__, 'rest_chat'],
            'permission_callback' => [__CLASS__, 'permission_check'],
        ]);

        // M6.25.0: live streaming chat. Same input as /chat, but the reply is
        // streamed back as text/event-stream — tokens as the model generates
        // them, plus tool-status events. The frontend uses this when it can,
        // and falls back to /chat (one-shot JSON) on any failure.
        register_rest_route('jovion-assistant/v1', '/chat-stream', [
            'methods'             => WP_REST_Server::CREATABLE, // POST
            'callback'            => [__CLASS__, 'rest_chat_stream'],
            'permission_callback' => [__CLASS__, 'permission_check'],
        ]);

        register_rest_route('jovion-assistant/v1', '/test', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [__CLASS__, 'rest_test_connection'],
            'permission_callback' => [__CLASS__, 'permission_check'],
        ]);

        register_rest_route('jovion-assistant/v1', '/test-tool', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [__CLASS__, 'rest_test_tool'],
            'permission_callback' => [__CLASS__, 'permission_check'],
        ]);

        // M6.20.0: live model discovery for OpenAI-compatible providers
        // (currently Local/Ollama). Powers the "Refresh models" button so
        // the admin picks a tag the server actually has, instead of typing
        // one blind.
        register_rest_route('jovion-assistant/v1', '/models', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [__CLASS__, 'rest_refresh_models'],
            'permission_callback' => [__CLASS__, 'permission_check'],
        ]);

        // Backs the "Test streaming" button on the Setup screen: streams a
        // single prompt through the provider's send_request_streaming() and
        // emits each token as a text/event-stream event, so an admin can see
        // whether their host delivers live replies. Admin only.
        register_rest_route('jovion-assistant/v1', '/stream-test', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [__CLASS__, 'rest_stream_test'],
            'permission_callback' => [__CLASS__, 'permission_check'],
        ]);

        // M6.19.39: connect = live-test then mark the provider connected
        // (and persist its key); disconnect = mark inactive but keep the
        // key. Lets an admin keep, say, Groq connected purely for voice
        // while chatting on another provider.
        register_rest_route('jovion-assistant/v1', '/connect', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [__CLASS__, 'rest_connect_provider'],
            'permission_callback' => [__CLASS__, 'permission_check'],
        ]);
        register_rest_route('jovion-assistant/v1', '/disconnect', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [__CLASS__, 'rest_disconnect_provider'],
            'permission_callback' => [__CLASS__, 'permission_check'],
        ]);

        // M6.29.33: refresh the Command Center's WordPress vitals on demand.
        // The panel caches its stats for five minutes, and WordPress caches
        // its own update checks for far longer — so updating a theme or
        // plugin from wp-admin left the panel reporting the old state with no
        // way to correct it short of waiting. This clears both.
        register_rest_route('jovion-assistant/v1', '/cc-refresh', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [__CLASS__, 'rest_cc_refresh'],
            'permission_callback' => [__CLASS__, 'permission_check'],
        ]);

        // M6.30: the activity trail — what JOVION has done, most recent
        // first. Read by the panel strip and the Activity tab; Revert posts
        // back to the same namespace so one nonce covers both.
        register_rest_route('jovion-assistant/v1', '/activity', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [__CLASS__, 'rest_activity'],
            'permission_callback' => [__CLASS__, 'permission_check'],
        ]);

        register_rest_route('jovion-assistant/v1', '/activity/revert', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [__CLASS__, 'rest_activity_revert'],
            'permission_callback' => [__CLASS__, 'permission_check'],
        ]);


        // -------------------------------------------------------------------
        // Chat history persistence (M4.20). Per-user, DB-backed conversation
        // storage. Schema is multi-conversation-ready; the bubble currently
        // uses only the latest one.
        // -------------------------------------------------------------------
        // GET  /chats           — list this user's recent conversations
        // GET  /chats/latest    — most recent conversation, full payload
        // GET  /chats/(\d+)     — specific conversation, full payload
        // POST /chats           — save messages: creates new or updates existing
        // DELETE /chats/(\d+)   — delete one conversation (Reset button)
        register_rest_route('jovion-assistant/v1', '/chats', [
            [
                'methods'             => WP_REST_Server::READABLE, // GET
                'callback'            => [__CLASS__, 'rest_chats_list'],
                'permission_callback' => [__CLASS__, 'permission_check'],
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE, // POST
                'callback'            => [__CLASS__, 'rest_chats_save'],
                'permission_callback' => [__CLASS__, 'permission_check'],
            ],
            [
                // M6.19.44: DELETE /chats — wipe ALL of this user's
                // conversations so a cleared chat can't be resurrected from
                // an older conversation on the next page load.
                'methods'             => WP_REST_Server::DELETABLE, // DELETE
                'callback'            => [__CLASS__, 'rest_chats_delete_all'],
                'permission_callback' => [__CLASS__, 'permission_check'],
            ],
        ]);
        register_rest_route('jovion-assistant/v1', '/chats/latest', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [__CLASS__, 'rest_chats_latest'],
            'permission_callback' => [__CLASS__, 'permission_check'],
        ]);
        register_rest_route('jovion-assistant/v1', '/chats/(?P<id>\d+)', [
            [
                'methods'             => WP_REST_Server::READABLE, // GET
                'callback'            => [__CLASS__, 'rest_chats_get'],
                'permission_callback' => [__CLASS__, 'permission_check'],
                'args'                => ['id' => ['validate_callback' => 'is_numeric']],
            ],
            [
                'methods'             => WP_REST_Server::DELETABLE, // DELETE
                'callback'            => [__CLASS__, 'rest_chats_delete'],
                'permission_callback' => [__CLASS__, 'permission_check'],
                'args'                => ['id' => ['validate_callback' => 'is_numeric']],
            ],
        ]);
    }

    /**
     * Permission callback — admin only.
     */
    public static function permission_check() {
        return current_user_can('manage_options');
    }

    // -------------------------------------------------------------------------
    // M6.29.22: image attachments
    // -------------------------------------------------------------------------

    /** MIME types an attached image is allowed to claim. */
    const IMAGE_MIMES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];

    /** Images per message. */
    const MAX_IMAGES_PER_MESSAGE = 3;

    /**
     * Per-attachment size ceiling, in megabytes.
     *
     * This is the ONE place the limit is expressed. The browser enforces it
     * against the file the admin picked (before downscaling, which is what
     * "a 10 MB screenshot" means to a human), and sanitize_message_images()
     * enforces the same number again against the decoded bytes that actually
     * arrive. In practice the arriving payload is far smaller — a 10 MB PNG
     * comes down to a few hundred KB once it's been scaled to 1568px — so the
     * server check is a backstop against a client that skipped the resize,
     * not the limit the admin experiences.
     */
    const MAX_ATTACHMENT_MB = 10;

    /**
     * The ceiling in bytes. Filterable so a site running heavier screenshots
     * (or a tighter host) can move it without editing the plugin:
     *
     *   add_filter('jovion_assistant_max_attachment_bytes', fn() => 4 * 1024 * 1024);
     *
     * Note that raising this past the host's post_max_size achieves nothing —
     * base64 inflates the payload by about a third, and PHP discards an
     * oversized request body before WordPress ever sees it.
     */
    public static function max_attachment_bytes(): int {
        $default = self::MAX_ATTACHMENT_MB * 1024 * 1024;
        return (int) apply_filters('jovion_assistant_max_attachment_bytes', $default);
    }

    /**
     * M6.29.22: whether image attachments are available right now.
     *
     * The ACTIVE provider has to be able to look at an image; there is no
     * point accepting a screenshot that gets dropped downstream.
     *
     * This is the single source of truth for the question: the renderer asks
     * it to decide whether to draw the UI, and sanitize_message_images() asks
     * it again on every request. That second check is the one that matters —
     * the endpoint is reachable by anything holding a valid nonce, so a
     * hidden button is not enforcement.
     */
    public static function attachments_enabled(): bool {
        if (!class_exists('Jovion_Assistant_AI_Provider_Registry')) {
            return false;
        }
        $provider = Jovion_Assistant_AI_Provider_Registry::get_active();
        if (!$provider || !method_exists($provider, 'supports_vision')) {
            return false;
        }
        return (bool) $provider->supports_vision();
    }

    /**
     * Validate the `images` array on inbound chat messages.
     *
     * The browser already downscales, but the endpoint is reachable by
     * anything holding a valid nonce, so nothing here trusts the client:
     * the base64 has to decode strictly, the bytes have to actually BE an
     * image, and the sniffed type has to agree with the declared MIME.
     * That last check is the one that matters — it's what stops a payload
     * from claiming `image/png` while carrying something else entirely.
     *
     * Anything that fails is dropped silently rather than erroring the whole
     * turn; a bad attachment shouldn't cost the admin their message.
     *
     * @param array $messages Raw decoded body['messages'].
     * @return array Same list, with images normalized or removed.
     */
    private static function sanitize_message_images(array $messages): array {
        $out = [];

        // Capability gate, evaluated once per request. When the provider
        // cannot read images, every images array is discarded server-side
        // regardless of what the client sent — this is the real enforcement
        // point, not the hidden paperclip. The message text itself is always
        // kept, so the admin's question still gets answered.
        $allowed  = self::attachments_enabled();
        $max_bytes = self::max_attachment_bytes();

        foreach ($messages as $msg) {
            if (!is_array($msg)) {
                continue;
            }
            if (!$allowed || empty($msg['images']) || !is_array($msg['images'])) {
                unset($msg['images']);
                $out[] = $msg;
                continue;
            }

            $clean = [];
            foreach ($msg['images'] as $img) {
                if (count($clean) >= self::MAX_IMAGES_PER_MESSAGE) {
                    break;
                }
                if (!is_array($img) || empty($img['data'])) {
                    continue;
                }

                $mime = isset($img['mime']) ? strtolower(trim((string) $img['mime'])) : '';
                if (!in_array($mime, self::IMAGE_MIMES, true)) {
                    continue;
                }

                // Tolerate a data: URI even though the client sends raw base64.
                $data = (string) $img['data'];
                $comma = strpos($data, ',');
                if ($comma !== false && strpos($data, 'data:') === 0) {
                    $data = substr($data, $comma + 1);
                }
                $data = preg_replace('/\s+/', '', $data);

                $binary = base64_decode($data, true); // strict
                if ($binary === false || $binary === '') {
                    continue;
                }
                if (strlen($binary) > $max_bytes) {
                    continue;
                }

                // Must decode as a real image, and the sniffed type must match
                // what the payload claims.
                if (function_exists('getimagesizefromstring')) {
                    $info = @getimagesizefromstring($binary);
                    if ($info === false || empty($info['mime'])) {
                        continue;
                    }
                    if (strtolower((string) $info['mime']) !== $mime) {
                        continue;
                    }
                }

                // Re-encode from the validated bytes so whitespace/padding
                // quirks in the original string never reach a provider.
                $clean[] = [
                    'mime' => $mime,
                    'data' => base64_encode($binary),
                ];
            }

            if ($clean === []) {
                unset($msg['images']);
            } else {
                $msg['images'] = $clean;
            }
            $out[] = $msg;
        }

        return $out;
    }

    /**
     * M6.29.22: turn a silently-dropped request body into a message that says
     * what actually happened.
     *
     * When a POST exceeds post_max_size, PHP discards the body BEFORE
     * WordPress runs, so the endpoint sees an empty payload and would
     * otherwise answer "something went wrong" — the least useful thing to say
     * to someone who just attached three screenshots. base64 inflates an
     * attachment by about a third, and some stacks ship a 1 MB body cap
     * (nginx client_max_body_size) or an 8 MB one (PHP default), so this is a
     * reachable state on a stock host even though downscaling keeps the
     * typical payload small.
     *
     * Returns '' when size wasn't the problem, so callers fall through to
     * their normal error.
     */
    private static function oversized_body_message(): string {
        $sent = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
        if ($sent <= 0) {
            return '';
        }
        $limit = function_exists('wp_convert_hr_to_bytes')
            ? (int) wp_convert_hr_to_bytes((string) ini_get('post_max_size'))
            : 0;
        if ($limit <= 0 || $sent <= $limit) {
            return '';
        }
        return sprintf(
            /* translators: 1: size of the request, 2: server's limit */
            __('That message was too large for this server to accept (%1$s sent, %2$s limit). Attached screenshots are the usual cause — attach fewer, or ask your host to raise post_max_size.', 'jovion-assistant'),
            size_format($sent),
            size_format($limit)
        );
    }

    /**
     * Handle a chat message.
     *
     * Expected body: {
     *   "messages": [
     *     { "role": "user" | "assistant", "content": "...",
     *       "images": [ { "mime": "image/png", "data": "<base64>" } ] },
     *     ...
     *   ]
     * }
     *
     * `images` (M6.29.22) is optional and only meaningful on user turns —
     * see sanitize_message_images() for the validation contract.
     *
     * Returns: { "reply": "..." } on success, or { "error": "..." } on failure.
     */
    public static function rest_chat(WP_REST_Request $request) {
        $settings = get_option('jovion_assistant_settings', []);
        $enabled  = !empty($settings['enabled']);

        // M4.52a: API key comes from the registry, which knows how each
        // provider stores its key AND has a backwards-compat fallback
        // for the legacy 'jovion_assistant_settings.api_key' shape used
        // by pre-M4.52 installs (Gemini only).
        $provider = Jovion_Assistant_AI_Provider_Registry::get_active();
        $api_key  = Jovion_Assistant_AI_Provider_Registry::get_api_key_for($provider->id());

        if (!$enabled) {
            return new WP_REST_Response(
                ['error' => __('JOVION AI Assistant is currently disabled. Enable it in the plugin settings.', 'jovion-assistant')],
                400
            );
        }

        // Local (Ollama / LM Studio) needs no key; every hosted provider does.
        if ($api_key === '' && $provider->id() !== 'local') {
            return new WP_REST_Response(
                [
                    // Message names the active provider so admins switching
                    // providers don't get confused by a generic "Gemini key"
                    // message when they've selected, say, Anthropic.
                    'error' => sprintf(
                        /* translators: %s: provider name */
                        __('Add your %s API key in JOVION → Setup to start chatting.', 'jovion-assistant'),
                        $provider->label()
                    ),
                ],
                400
            );
        }

        $body = $request->get_json_params();
        if (!is_array($body) || !isset($body['messages']) || !is_array($body['messages'])) {
            $too_big = self::oversized_body_message(); // M6.29.22
            if ($too_big !== '') {
                return new WP_REST_Response(['error' => $too_big], 413);
            }
            return new WP_REST_Response(['error' => __('Something went wrong with that request. Try refreshing the page.', 'jovion-assistant')], 400);
        }
        if (count($body['messages']) === 0) {
            return new WP_REST_Response(['error' => __('No message to send.', 'jovion-assistant')], 400);
        }

        // Run the agent loop. Each round-trip with Gemini increments the
        // usage counter inside the loop, so a single user message that
        // triggers 3 tool calls counts as 4 against the daily limit.
        // M6.29.22: validate any attached screenshots before they reach the
        // agent loop (and, from there, a paid provider endpoint).
        $inbound = self::sanitize_message_images($body['messages']);

        $result = Jovion_Assistant_Agent_Loop::run($inbound, $api_key);

        if (is_wp_error($result)) {
            return new WP_REST_Response(['error' => $result->get_error_message()], 500);
        }

        return new WP_REST_Response([
            'reply'      => $result['reply'],
            'tool_calls' => $result['tool_calls'],   // surfaces in the chat UI for transparency
            'iterations' => $result['iterations'],
        ], 200);
    }

    /**
     * M6.25.0: POST /chat-stream — same input as /chat, streamed reply.
     *
     * Validates exactly like rest_chat (returning normal JSON for pre-stream
     * errors so the frontend can fall back), then switches the connection to
     * text/event-stream and drives the agent loop with an event sink. Events:
     *   start  {provider}
     *   token  {text}              incremental reply text (local models)
     *   tool   {name}              a tool is about to run
     *   done   {reply, tool_calls, iterations}   final, authoritative
     *   error  {error}
     * The 'done' reply is the post-processed (leak-stripped) final text, so
     * the frontend replaces the streamed preview with it at the end.
     */
    public static function rest_chat_stream(WP_REST_Request $request) {
        $settings = get_option('jovion_assistant_settings', []);
        $enabled  = !empty($settings['enabled']);

        $provider = Jovion_Assistant_AI_Provider_Registry::get_active();
        $api_key  = Jovion_Assistant_AI_Provider_Registry::get_api_key_for($provider->id());

        if (!$enabled) {
            return new WP_REST_Response(['error' => __('JOVION AI Assistant is currently disabled. Enable it in the plugin settings.', 'jovion-assistant')], 400);
        }
        if ($api_key === '' && $provider->id() !== 'local') {
            /* translators: %s: provider name */
            return new WP_REST_Response(['error' => sprintf(__('Add your %s API key in JOVION → Setup to start chatting.', 'jovion-assistant'), $provider->label())], 400);
        }

        $body = $request->get_json_params();
        if (!is_array($body) || !isset($body['messages']) || !is_array($body['messages'])) {
            $too_big = self::oversized_body_message(); // M6.29.22
            if ($too_big !== '') {
                return new WP_REST_Response(['error' => $too_big], 413);
            }
            return new WP_REST_Response(['error' => __('Something went wrong with that request. Try refreshing the page.', 'jovion-assistant')], 400);
        }
        if (count($body['messages']) === 0) {
            return new WP_REST_Response(['error' => __('No message to send.', 'jovion-assistant')], 400);
        }

        // --- switch to a raw SSE stream (mirrors rest_stream_test) -----------
        if (function_exists('header_remove')) {
            header_remove();
        }
        nocache_headers();
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no'); // nginx: don't buffer the response

        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1');
        }
        // phpcs:disable Squiz.PHP.DiscouragedFunctions.Discouraged -- streaming needs the buffering layers off; there is no WordPress API for this and the calls are error-suppressed so a locked-down host simply keeps its defaults.
        @ini_set('zlib.output_compression', '0');
        @ini_set('output_buffering', '0');
        @ini_set('implicit_flush', '1');
        // phpcs:enable Squiz.PHP.DiscouragedFunctions.Discouraged
        ob_implicit_flush(true);

        $send = function ($type, $data = []) {
            if (!is_array($data)) { $data = []; }
            $data['type'] = $type;
            echo 'data: ' . wp_json_encode($data) . "\n\n";
            if (function_exists('flush')) { flush(); }
        };

        echo ': stream-open' . "\n\n";
        // M6.35: same 4KB padding preamble as the stream test — overflows a
        // front proxy's first buffer so real chat replies start rendering
        // progressively on hosts that would otherwise hold the whole stream.
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SSE comment padding: a colon and literal spaces, no data.
        echo ':' . str_repeat(' ', 4096) . "\n\n";
        $send('start', ['provider' => $provider->id()]);

        $inbound = self::sanitize_message_images($body['messages']); // M6.29.22

        $result = Jovion_Assistant_Agent_Loop::run($inbound, $api_key, $send);

        if (is_wp_error($result)) {
            $send('error', ['error' => $result->get_error_message()]);
        } else {
            $send('done', [
                'reply'      => $result['reply'],
                'tool_calls' => $result['tool_calls'],
                'iterations' => $result['iterations'],
            ]);
        }
        exit;
    }

    /**
     * Test connection to an AI provider with a minimal request.
     * Bypasses the agent loop (no tools, no system prompt) — just verifies
     * the API key is valid and the provider responds.
     *
     * Accepts in body:
     *   - api_key  string (optional; falls back to saved key for the provider)
     *   - provider string (optional; one of 'gemini' | 'openai' | 'anthropic'.
     *              Falls back to the registry's active provider. Lets the
     *              admin test a non-active provider's key without saving
     *              the picker first — useful in the M5.00 Setup UI where
     *              each provider gets its own Test button.)
     */
    public static function rest_test_connection(WP_REST_Request $request) {
        $body = $request->get_json_params();

        // Pick the provider to test against. Explicit > active.
        $provider_id = isset($body['provider']) ? sanitize_key((string) $body['provider']) : '';
        $all = Jovion_Assistant_AI_Provider_Registry::all();
        if ($provider_id !== '' && isset($all[$provider_id])) {
            $provider = $all[$provider_id];
        } else {
            $provider = Jovion_Assistant_AI_Provider_Registry::get_active();
        }

        // Accept api_key in request body for testing without saving first.
        $api_key = isset($body['api_key']) ? sanitize_text_field(trim((string) $body['api_key'])) : '';
        if ($api_key === '') {
            $api_key = Jovion_Assistant_AI_Provider_Registry::get_api_key_for($provider->id());
        }

        if ($api_key === '' && $provider->id() !== 'local') {
            return new WP_REST_Response(['error' => __('No API key provided.', 'jovion-assistant')], 400);
        }

        // Which model to test.
        //
        // This used to be omitted entirely, so send_request() fell through to
        // `$config['model'] ?? $this->default_model()` and every test ran
        // against the provider's DEFAULT regardless of what was selected or
        // saved. That makes the result actively misleading in both directions:
        // a working saved model reported as failing because the default is
        // broken, or a green tick for a default the admin is not using while
        // their actual selection is dead. It also cost real time to diagnose,
        // because the error names a model the admin can see they did not pick.
        //
        // Explicit from the request wins (so the dropdown can be tested before
        // it is saved), then the saved value, then the default. Anything not in
        // supported_models() is ignored rather than trusted — that is the same
        // guard Registry::get_active_model() applies, and it is what makes a
        // setting left pointing at a retired model self-heal.
        // M6.34: validate against available_models() — curated merged with
        // the cached live catalogue — so the test can exercise a
        // newly-released model the dropdown just learned about, and can no
        // longer be steered onto one the provider has retired.
        $model     = isset($body['model']) ? sanitize_text_field((string) $body['model']) : '';
        $supported = $provider->available_models();
        if ($provider->allows_custom_models() && $model !== '') {
            // Local: free-text model ids, test exactly what was typed.
        } elseif ($model === '' || !in_array($model, $supported, true)) {
            $saved = (string) get_option(
                Jovion_Assistant_AI_Provider_Registry::model_option_for($provider->id()),
                ''
            );
            $model = ($saved !== '' && in_array($saved, $supported, true))
                ? $saved
                : $provider->effective_default_model();
        }

        $response = $provider->send_request(
            [['role' => 'user', 'content' => 'Reply with exactly the word "OK" and nothing else.']],
            [],   // no tools
            [
                'api_key'     => $api_key,
                'model'       => $model,
                'temperature' => 0,
                // Not 10. Reasoning models spend output budget thinking before
                // they emit anything visible, so a tight cap returns
                // finish_reason "length" with empty content — which this route
                // scored as a PASS, because only a WP_Error counted as failure.
                // Measured on Groq's openai/gpt-oss-120b: at 10 the reply is
                // empty (8 tokens went to reasoning); at 64 it answers "OK"
                // using 46. 256 leaves headroom on any provider and a
                // connection test that costs ~50 tokens is not worth optimising.
                'max_tokens'  => 256,
            ]
        );

        // `model` is reported either way. Without it a failure names a model
        // only in the provider's own error text, if at all, and the admin has
        // no way to tell whether the thing that failed is the thing they chose.
        if (is_wp_error($response)) {
            return new WP_REST_Response([
                'success'  => false,
                'error'    => $response->get_error_message(),
                'provider' => $provider->id(),
                'model'    => $model,
            ], 200);
        }

        // A reply is required, not optional. The provider answering at all is
        // not proof the model works: an exhausted output budget, a content
        // filter or a refusal all come back as HTTP 200 with empty content and
        // no WP_Error. Reporting that as a successful connection is worse than
        // reporting nothing, because it sends the admin looking elsewhere.
        $reply = trim((string) ($response['text_reply'] ?? ''));
        if ($reply === '') {
            return new WP_REST_Response([
                'success'  => false,
                'error'    => sprintf(
                    /* translators: %s: model id */
                    __('Connected to the provider, but %s returned an empty reply. The model may be refusing the request or spending its whole output budget on reasoning.', 'jovion-assistant'),
                    $model
                ),
                'provider' => $provider->id(),
                'model'    => $model,
            ], 200);
        }

        return new WP_REST_Response([
            'success'  => true,
            'reply'    => $reply,
            'provider' => $provider->id(),
            'provider_label' => $provider->label(),
            'model'    => $model,
        ], 200);
    }

    /**
     * M6.20.0: POST /models — live model discovery for providers that
     * implement retrieve_models() (currently Local/Ollama). Body:
     * { provider?, base_url?, api_key? } — base_url/api_key are accepted
     * unsaved so the admin can refresh before saving; both fall back to
     * stored values. Returns { success, models[], count, provider } or
     * { success:false, error, provider }.
     */
    public static function rest_refresh_models(WP_REST_Request $request) {
        $body = $request->get_json_params();

        // Pick the provider. Explicit > active (mirrors rest_test_connection).
        $provider_id = isset($body['provider']) ? sanitize_key((string) $body['provider']) : '';
        $all = Jovion_Assistant_AI_Provider_Registry::all();
        if ($provider_id !== '' && isset($all[$provider_id])) {
            $provider = $all[$provider_id];
        } else {
            $provider = Jovion_Assistant_AI_Provider_Registry::get_active();
        }

        if (!method_exists($provider, 'retrieve_models')) {
            return new WP_REST_Response([
                'success'  => false,
                'error'    => __('This provider does not support live model discovery.', 'jovion-assistant'),
                'provider' => $provider->id(),
            ], 200);
        }

        $config = [];
        if (isset($body['base_url']) && trim((string) $body['base_url']) !== '') {
            $config['base_url'] = esc_url_raw(trim((string) $body['base_url']));
        }
        $api_key = isset($body['api_key']) ? sanitize_text_field(trim((string) $body['api_key'])) : '';
        if ($api_key === '') {
            $api_key = Jovion_Assistant_AI_Provider_Registry::get_api_key_for($provider->id());
        }
        if ($api_key !== '') {
            $config['api_key'] = $api_key;
        }

        $models = $provider->retrieve_models($config);

        if (is_wp_error($models)) {
            return new WP_REST_Response([
                'success'  => false,
                'error'    => $models->get_error_message(),
                'provider' => $provider->id(),
            ], 200);
        }

        // M6.34: cache the fetch, then answer with available_models() rather
        // than the raw list — same merge (curated order first, live extras
        // after) that the dropdown renders and the validators check, so what
        // the admin sees after Refresh is exactly what will be accepted.
        // Local is the exception: free-text models, raw list as before.
        if (!$provider->allows_custom_models() && method_exists($provider, 'cache_live_models')) {
            $provider->cache_live_models($models);
            $models = $provider->available_models();
        }

        return new WP_REST_Response([
            'success'     => true,
            'models'      => array_values($models),
            'count'       => count($models),
            'provider'    => $provider->id(),
            'recommended' => method_exists($provider, 'effective_default_model')
                ? $provider->effective_default_model()
                : $provider->default_model(),
        ], 200);
    }

    /**
     * POST /stream-test — backs the Setup screen's "Test streaming" button.
     * Streams one prompt through the provider's send_request_streaming() and
     * emits tokens as Server-Sent Events, so the admin can see whether their
     * host delivers live replies. Bypasses WP's normal JSON response (it
     * emits text/event-stream and exit()s). Admin only.
     *
     * Body: { prompt?, provider?, model?, api_key? }. Uses the SAVED Server
     * URL for Local (set it on the Setup tab / Refresh models first).
     *
     * Events emitted (each a JSON `data:` line):
     *   {type:"start",provider}            once at the top
     *   {type:"token",text}                per token
     *   {type:"done",chars,seconds}        on success
     *   {type:"error",error}               on failure
     * plus `: ` comment lines as immediate/keepalive flushes.
     */
    public static function rest_stream_test(WP_REST_Request $request) {
        $body = $request->get_json_params();

        $prompt = isset($body['prompt']) && trim((string) $body['prompt']) !== ''
            ? sanitize_textarea_field((string) $body['prompt'])
            : 'Count from 1 to 10, one number per line.';

        $provider_id = isset($body['provider']) ? sanitize_key((string) $body['provider']) : '';
        $all = Jovion_Assistant_AI_Provider_Registry::all();
        if ($provider_id !== '' && isset($all[$provider_id])) {
            $provider = $all[$provider_id];
        } else {
            $provider = Jovion_Assistant_AI_Provider_Registry::get_active();
        }

        if (!method_exists($provider, 'send_request_streaming')) {
            return new WP_REST_Response([
                'success' => false,
                'error'   => __('This provider does not support streaming.', 'jovion-assistant'),
            ], 200);
        }

        $config = ['temperature' => 0, 'max_tokens' => 512];
        $api_key = isset($body['api_key']) ? sanitize_text_field(trim((string) $body['api_key'])) : '';
        if ($api_key === '') {
            $api_key = Jovion_Assistant_AI_Provider_Registry::get_api_key_for($provider->id());
        }
        if ($api_key !== '') {
            $config['api_key'] = $api_key;
        }
        if (isset($body['model']) && trim((string) $body['model']) !== '') {
            $config['model'] = sanitize_text_field(trim((string) $body['model']));
        }

        // --- switch to a raw SSE stream -------------------------------------
        if (function_exists('header_remove')) {
            header_remove();
        }
        nocache_headers();
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no'); // nginx: don't buffer the response

        // Tear down PHP/server buffering so tokens leave immediately.
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1');
        }
        // phpcs:disable Squiz.PHP.DiscouragedFunctions.Discouraged -- streaming needs the buffering layers off; there is no WordPress API for this and the calls are error-suppressed so a locked-down host simply keeps its defaults.
        @ini_set('zlib.output_compression', '0');
        @ini_set('output_buffering', '0');
        @ini_set('implicit_flush', '1');
        // phpcs:enable Squiz.PHP.DiscouragedFunctions.Discouraged
        ob_implicit_flush(true);

        // Open immediately so curl shows life before the first token.
        echo ': stream-open' . "\n\n";
        // M6.35: 4KB padding preamble. Some front proxies hold a response
        // until their first buffer fills; this overflows that buffer at once
        // so the stream starts flowing on hosts that would otherwise lump it.
        // SSE comment lines (leading ':') are invisible to every parser.
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SSE comment padding: a colon and literal spaces, no data.
        echo ':' . str_repeat(' ', 4096) . "\n\n";
        echo 'data: ' . wp_json_encode([
            'type'     => 'start',
            'provider' => $provider->id(),
            'native'   => method_exists($provider, 'supports_streaming') ? (bool) $provider->supports_streaming() : false,
        ]) . "\n\n";
        if (function_exists('flush')) {
            flush();
        }

        // M6.35: transport probe — four server-paced events, 120ms apart.
        // Their ARRIVAL spread in the browser measures the transport itself,
        // independent of model speed. The old heuristic judged buffering from
        // model-token timing, and Groq generates fast enough (19 chunks in
        // <100ms) that it misdiagnosed a healthy host as buffering — verified
        // by probing this host directly with bare SSE, which passed through
        // in real time. Probes are deliberately NOT padded beyond what the
        // real chat stream sends, so the verdict reflects what chat gets.
        for ($p = 1; $p <= 4; $p++) {
            echo 'data: ' . wp_json_encode(['type' => 'probe', 'n' => $p]) . "\n\n";
            if (function_exists('flush')) {
                flush();
            }
            if ($p < 4) {
                usleep(120000);
            }
        }

        $on_delta = function ($text) {
            echo 'data: ' . wp_json_encode(['type' => 'token', 'text' => $text]) . "\n\n";
            if (function_exists('flush')) {
                flush();
            }
        };

        $t0     = microtime(true);
        $result = $provider->send_request_streaming(
            [['role' => 'user', 'content' => $prompt]],
            [],
            $config,
            $on_delta
        );
        $elapsed = round(microtime(true) - $t0, 2);

        if (is_wp_error($result)) {
            echo 'data: ' . wp_json_encode(['type' => 'error', 'error' => $result->get_error_message()]) . "\n\n";
        } else {
            echo 'data: ' . wp_json_encode([
                'type'    => 'done',
                'chars'   => strlen((string) $result),
                'seconds' => $elapsed,
            ]) . "\n\n";
        }
        if (function_exists('flush')) {
            flush();
        }
        exit;
    }

    /**
     * M6.19.39: POST /connect — run a live test for a provider and, on
     * success, persist its key and mark it connected. Body: { provider,
     * api_key? }. Returns {success, connected, provider, provider_label}
     * or {success:false, error}.
     */
    public static function rest_connect_provider(WP_REST_Request $request) {
        $body = $request->get_json_params();
        $provider_id = isset($body['provider']) ? sanitize_key((string) $body['provider']) : '';
        $all = Jovion_Assistant_AI_Provider_Registry::all();
        if ($provider_id === '' || !isset($all[$provider_id])) {
            return new WP_REST_Response(['success' => false, 'error' => __('Unknown provider.', 'jovion-assistant')], 200);
        }
        $provider = $all[$provider_id];

        // Key from body (not yet saved) or the stored one.
        $api_key = isset($body['api_key']) ? sanitize_text_field(trim((string) $body['api_key'])) : '';
        if ($api_key === '') {
            $api_key = Jovion_Assistant_AI_Provider_Registry::get_api_key_for($provider_id);
        }
        // Local can connect without a key (self-hosted).
        if ($api_key === '' && $provider_id !== 'local') {
            return new WP_REST_Response(['success' => false, 'error' => __('Add an API key first.', 'jovion-assistant')], 200);
        }

        // Live test.
        $response = $provider->send_request(
            [['role' => 'user', 'content' => 'Reply with exactly the word "OK" and nothing else.']],
            [],
            ['api_key' => $api_key, 'temperature' => 0, 'max_tokens' => 10]
        );
        if (is_wp_error($response)) {
            return new WP_REST_Response([
                'success'  => false,
                'error'    => $response->get_error_message(),
                'provider' => $provider_id,
            ], 200);
        }

        // Persist the key (if one was supplied in the body) and mark connected.
        if (isset($body['api_key']) && trim((string) $body['api_key']) !== '') {
            update_option(Jovion_Assistant_AI_Provider_Registry::api_key_option_for($provider_id), $api_key);
        }
        Jovion_Assistant_AI_Provider_Registry::mark_connected($provider_id);

        return new WP_REST_Response([
            'success'        => true,
            'connected'      => true,
            'reply'          => $response['text_reply'] ?? '',
            'provider'       => $provider_id,
            'provider_label' => $provider->label(),
        ], 200);
    }

    /**
     * M6.19.39: POST /disconnect — mark a provider inactive but KEEP its
     * stored key (so reconnecting just re-tests). Body: { provider }.
     */
    public static function rest_disconnect_provider(WP_REST_Request $request) {
        $body = $request->get_json_params();
        $provider_id = isset($body['provider']) ? sanitize_key((string) $body['provider']) : '';
        $all = Jovion_Assistant_AI_Provider_Registry::all();
        if ($provider_id === '' || !isset($all[$provider_id])) {
            return new WP_REST_Response(['success' => false, 'error' => __('Unknown provider.', 'jovion-assistant')], 200);
        }
        Jovion_Assistant_AI_Provider_Registry::mark_disconnected($provider_id);
        return new WP_REST_Response([
            'success'    => true,
            'connected'  => false,
            'provider'   => $provider_id,
        ], 200);
    }

    /**
     * Recompute the Command Center's vitals now.
     *
     * Two caches stand between the panel and the truth, and clearing only one
     * is why this looked broken: the panel's own five-minute transient, and
     * WordPress's update transients, which it refreshes on its own slow
     * schedule. Update a theme from wp-admin and the panel keeps reporting
     * the previous state until both expire. force_refresh() deals with the
     * second — it is the same helper the update tools use so they never
     * report a stale version either.
     */
    public static function rest_cc_refresh(WP_REST_Request $request) {
        if (class_exists('Jovion_Assistant_Updates_Helper')) {
            Jovion_Assistant_Updates_Helper::force_refresh(['plugins', 'themes', 'core']);
        }
        if (!class_exists('Jovion_Assistant_Command_Center')) {
            return new WP_REST_Response(['success' => false, 'error' => __('Command Center unavailable.', 'jovion-assistant')], 200);
        }
        Jovion_Assistant_Command_Center::flush();
        $cc = Jovion_Assistant_Command_Center::stats();

        return new WP_REST_Response([
            'success' => true,
            'wp'      => [
                'core'          => (string) $cc['core'],
                'core_warn'     => !empty($cc['updates']['core']),
                'plugins'       => sprintf(
                    /* translators: %d: number of active plugins */
                    __('%d ACTIVE', 'jovion-assistant'),
                    (int) $cc['plugins_active']
                ),
                'theme'         => (string) $cc['theme_state'],
                'theme_ok'      => (bool) $cc['theme_ok'],
                'health'        => (int) $cc['health'],
                'health_label'  => $cc['health'] . ' / 100',
            ],
            'abilities' => (int) $cc['abilities'],
            'modules'   => $cc['modules'],
        ], 200);
    }

    /**
     * The activity trail. `?offset=` pages backwards through history;
     * `?limit=` caps a page. Read-only.
     *
     * @since 1.0.0
     */
    public static function rest_activity(WP_REST_Request $request) {
        if (!class_exists('Jovion_Assistant_Activity')) {
            return new WP_REST_Response(['success' => false, 'error' => __('Activity trail unavailable.', 'jovion-assistant')], 200);
        }

        $offset = max(0, (int) $request->get_param('offset'));
        $limit  = (int) $request->get_param('limit');
        $limit  = $limit > 0 ? $limit : 50;

        $rows = Jovion_Assistant_Activity::recent($offset, $limit);

        return new WP_REST_Response([
            'success' => true,
            'rows'    => $rows,
            'total'   => Jovion_Assistant_Activity::count_all(),
            'offset'  => $offset,
        ], 200);
    }

    /**
     * Restore the snapshot an activity row is linked to.
     *
     * The snapshot id comes from the body rather than being looked up from
     * the row id, and is then checked against the row — a Revert button is a
     * destructive control, and it should only ever restore the snapshot the
     * admin was actually looking at when they clicked it.
     *
     * @since 1.0.0
     */
    public static function rest_activity_revert(WP_REST_Request $request) {
        if (!class_exists('Jovion_Assistant_Backups')) {
            return new WP_REST_Response(['success' => false, 'error' => __('Backups unavailable.', 'jovion-assistant')], 200);
        }

        $body        = $request->get_json_params();
        $row_id      = isset($body['id']) ? (int) $body['id'] : 0;
        $snapshot_id = isset($body['snapshot_id']) ? (int) $body['snapshot_id'] : 0;

        if ($row_id <= 0 || $snapshot_id <= 0) {
            return new WP_REST_Response(['success' => false, 'error' => __('Nothing to restore.', 'jovion-assistant')], 200);
        }

        // The row must still exist and must still point at this snapshot.
        $match = false;
        $ids   = [];
        foreach (Jovion_Assistant_Activity::recent(0, 200) as $row) {
            if ((int) $row['id'] === $row_id) {
                $ids   = (array) ($row['snapshot_ids'] ?? []);
                $match = ((int) $row['snapshot_id'] === $snapshot_id) || in_array($snapshot_id, array_map('intval', $ids), true);
                break;
            }
        }
        if (!$match) {
            return new WP_REST_Response([
                'success' => false,
                'error'   => __('That entry no longer has a restore point — it may have aged out.', 'jovion-assistant'),
            ], 200);
        }

        // restore() reports both outcomes in `message` — a refusal explains
        // itself there (too large, or not replayable), so the
        // message is what the UI shows either way.
        // Undo everything the action changed, not only this restore point.
        $result  = Jovion_Assistant_Backups::restore_all($ids ?: [$snapshot_id]);
        $ok      = !empty($result['success']);
        $message = (string) ($result['message'] ?? '');

        return new WP_REST_Response([
            'success' => $ok,
            'message' => $message,
            'error'   => $ok ? '' : $message,
        ], 200);
    }

    /**
     * Direct tool test — bypasses the AI provider entirely. The Test Lab on the
     * Tools tab calls this to verify each ability actually works.
     *
     * Body: { "tool": "read-file", "args": {...} }
     * Tool name is the short suffix (without the "jovion-assistant/" prefix);
     * we re-prefix here to match the registered ability name.
     *
     * Always returns 200 with `{success, ...}` so the UI can show a clean
     * pass/fail without juggling HTTP status codes; transport errors
     * (4xx/5xx) only fire for permission / nonce failures.
     */
    public static function rest_test_tool(WP_REST_Request $request) {
        $body = $request->get_json_params();
        if (!is_array($body)) {
            return new WP_REST_Response(['success' => false, 'error' => __('Invalid body.', 'jovion-assistant')], 400);
        }

        $short = isset($body['tool']) ? sanitize_text_field((string) $body['tool']) : '';
        $args  = isset($body['args']) && is_array($body['args']) ? $body['args'] : [];

        if ($short === '') {
            return new WP_REST_Response(['success' => false, 'error' => __('No tool specified.', 'jovion-assistant')], 400);
        }

        // Normalize: accept "read-file" or "jovion-assistant/read-file".
        $name = (strpos($short, '/') === false) ? 'jovion-assistant/' . $short : $short;

        if (!function_exists('wp_get_ability')) {
            return new WP_REST_Response([
                'success' => false,
                'error'   => __('WordPress Abilities API is not available on this install. Tools cannot run.', 'jovion-assistant'),
                'hint'    => __('Requires WP 6.9+ or the abilities-api feature plugin.', 'jovion-assistant'),
            ], 200);
        }

        $ability = wp_get_ability($name);
        if (!$ability) {
            return new WP_REST_Response([
                'success' => false,
                /* translators: %s: tool name */
                'error'   => sprintf(__('Tool not registered: %s', 'jovion-assistant'), $name),
                'hint'    => __('The wp_abilities_api_init hook may not have fired. Check your WP version.', 'jovion-assistant'),
            ], 200);
        }

        try {
            $result = $ability->execute($args);
        } catch (\Throwable $t) {
            return new WP_REST_Response([
                'success' => false,
                'error'   => sprintf('%s: %s', get_class($t), $t->getMessage()),
                'file'    => $t->getFile(),
                'line'    => $t->getLine(),
            ], 200);
        }

        if (is_wp_error($result)) {
            return new WP_REST_Response([
                'success'    => false,
                'error_code' => $result->get_error_code(),
                'error'      => $result->get_error_message(),
            ], 200);
        }

        return new WP_REST_Response([
            'success' => true,
            'data'    => $result,
        ], 200);
    }

    // -------------------------------------------------------------------------
    // Chat history persistence callbacks (M4.20). Backed by Jovion_Assistant_Chats.
    // All routes require manage_options (set by permission_callback) and
    // additionally enforce per-user ownership in the model layer.
    // -------------------------------------------------------------------------

    /**
     * GET /chats — list this user's recent conversations (lightweight, no
     * messages payload). Used by the future history dropdown; not currently
     * called by the bubble.
     */
    public static function rest_chats_list($request) {
        $user_id = get_current_user_id();
        if ($user_id <= 0) {
            return new WP_REST_Response(['error' => __('Not signed in.', 'jovion-assistant')], 401);
        }
        $rows = Jovion_Assistant_Chats::list_for_user($user_id);
        return new WP_REST_Response(['conversations' => $rows], 200);
    }

    /**
     * GET /chats/latest — most recent conversation for the current user.
     * Returns 204 No Content if the user has no conversations yet, so the
     * bubble can distinguish "first-time use" from "request failed".
     */
    public static function rest_chats_latest($request) {
        $user_id = get_current_user_id();
        if ($user_id <= 0) {
            return new WP_REST_Response(['error' => __('Not signed in.', 'jovion-assistant')], 401);
        }
        $conv = Jovion_Assistant_Chats::get_latest_for_user($user_id);
        if ($conv === null) {
            return new WP_REST_Response(null, 204);
        }
        return new WP_REST_Response(['conversation' => $conv], 200);
    }

    /**
     * GET /chats/{id} — full payload of a specific conversation. The model
     * enforces ownership; a non-owner gets 404 (not 403, to avoid leaking
     * existence info).
     */
    public static function rest_chats_get($request) {
        $user_id = get_current_user_id();
        if ($user_id <= 0) {
            return new WP_REST_Response(['error' => __('Not signed in.', 'jovion-assistant')], 401);
        }
        $id = (int) $request->get_param('id');
        $conv = Jovion_Assistant_Chats::get_conversation($id, $user_id);
        if ($conv === null) {
            return new WP_REST_Response(['error' => __('Conversation not found.', 'jovion-assistant')], 404);
        }
        return new WP_REST_Response(['conversation' => $conv], 200);
    }

    /**
     * POST /chats — save the current message list. Body shape:
     *
     *   {
     *     "conversation_id": <int|null>,
     *     "messages": [ {role, content}, ... ]
     *   }
     *
     * If conversation_id is null/missing, creates a new conversation. If
     * present, updates that conversation in place (full replace of messages).
     * Returns the (new or updated) conversation_id so the client can pin it.
     */
    public static function rest_chats_save($request) {
        $user_id = get_current_user_id();
        if ($user_id <= 0) {
            return new WP_REST_Response(['error' => __('Not signed in.', 'jovion-assistant')], 401);
        }

        $body = $request->get_json_params();
        if (!is_array($body)) {
            return new WP_REST_Response(['error' => __('Invalid request body.', 'jovion-assistant')], 400);
        }

        $messages = isset($body['messages']) && is_array($body['messages']) ? $body['messages'] : [];
        // Sanitize each message — only role + content survive, both as
        // strings. Defense against arbitrary fields ending up in the JSON.
        $clean = [];
        foreach ($messages as $m) {
            if (!is_array($m)) continue;
            $role    = isset($m['role']) ? (string) $m['role'] : '';
            $content = isset($m['content']) ? (string) $m['content'] : '';
            if ($role === '' || $content === '') continue;
            // Restrict to known roles. Anything else is a client bug.
            if (!in_array($role, ['user', 'assistant', 'system'], true)) continue;
            $clean[] = ['role' => $role, 'content' => $content];
        }

        $conv_id = isset($body['conversation_id']) ? (int) $body['conversation_id'] : 0;

        if ($conv_id > 0) {
            // Update path — verify ownership via the model.
            $ok = Jovion_Assistant_Chats::update_messages($conv_id, $user_id, $clean);
            if (!$ok) {
                return new WP_REST_Response(['error' => __('Could not update conversation.', 'jovion-assistant')], 404);
            }
            return new WP_REST_Response(['conversation_id' => $conv_id], 200);
        }

        // Create path.
        $new_id = Jovion_Assistant_Chats::create_conversation($user_id, $clean);
        if (!$new_id) {
            return new WP_REST_Response(['error' => __('Could not create conversation.', 'jovion-assistant')], 500);
        }
        return new WP_REST_Response(['conversation_id' => $new_id], 201);
    }

    /**
     * DELETE /chats/{id} — Reset button. Removes the conversation row.
     */
    public static function rest_chats_delete($request) {
        $user_id = get_current_user_id();
        if ($user_id <= 0) {
            return new WP_REST_Response(['error' => __('Not signed in.', 'jovion-assistant')], 401);
        }
        $id = (int) $request->get_param('id');
        $ok = Jovion_Assistant_Chats::delete_conversation($id, $user_id);
        if (!$ok) {
            return new WP_REST_Response(['error' => __('Conversation not found.', 'jovion-assistant')], 404);
        }
        return new WP_REST_Response(null, 204);
    }

    /**
     * M6.19.44: DELETE /chats — wipe ALL of this user's conversations.
     * The trash button calls this so a cleared chat stays cleared across
     * page reloads (no older conversation to resurrect).
     */
    public static function rest_chats_delete_all($request) {
        $user_id = get_current_user_id();
        if ($user_id <= 0) {
            return new WP_REST_Response(['error' => __('Not signed in.', 'jovion-assistant')], 401);
        }
        $count = Jovion_Assistant_Chats::delete_all_for_user($user_id);
        return new WP_REST_Response(['deleted' => $count], 200);
    }
}
