<?php
/**
 * JOVION Editor Copilot — backend (M6.13).
 *
 * Powers the "JOVION Copilot" Gutenberg sidebar: selection-level text
 * actions (rewrite, fix, translate, summarize) and one-click
 * suggestions (titles, excerpt).
 *
 * Design notes:
 *  - SINGLE COMPLETION, NO TOOLS. The copilot calls the active
 *    provider directly through the neutral interface with an empty
 *    tool list — it never enters the agent loop. Fast, cheap,
 *    predictable.
 *  - EVERY TASK REGISTERED HERE RUNS FOR EVERY USER. An add-on can
 *    contribute further tasks: it adds them through
 *    `jovion_assistant_copilot_features`, supplies their prompt through
 *    `jovion_assistant_copilot_prompt`, and handles any result kind of
 *    its own in the editor through the `jovion.copilot.applyResult`
 *    JS filter.
 *  - CAPABILITY: edit_posts by default (the copilot is for the people
 *    who write content), filterable via
 *    `jovion_assistant_copilot_capability`. Note this is broader than
 *    the chat's manage_options — but the copilot can only transform
 *    text it is given; it has no tools and no site access.
 *  - SPENDING: every call uses the site's AI key, so the copilot answers
 *    only while AI is switched on in Setup, and each user is limited to
 *    RATE_LIMIT calls per RATE_WINDOW seconds (filterable via
 *    `jovion_assistant_copilot_rate_limit`).
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

final class Jovion_Assistant_Copilot {

    const REST_NS = 'jovion-assistant/v1';

    public static function boot(): void {
        add_action('rest_api_init', [__CLASS__, 'register_rest_routes']);
        add_action('enqueue_block_editor_assets', [__CLASS__, 'enqueue_editor_assets']);
    }

    // ---------------------------------------------------------------------
    // Feature registry
    // ---------------------------------------------------------------------

    /**
     * Every copilot task. 'kind' tells the JS how to treat the result:
     *   text    — transformed text for the result panel (replace/insert/copy)
     *   titles  — JSON array of suggestions, clickable
     *   excerpt — single short text applied to the excerpt field
     * Tasks added by an add-on may use kinds of their own; the add-on's
     * editor script applies those results.
     */
    public static function features(): array {
        $features = [
            'rewrite' => [
                'label' => __('Rewrite', 'jovion-assistant'),
                'kind'  => 'text',
            ],
            'fix' => [
                'label' => __('Fix grammar & spelling', 'jovion-assistant'),
                'kind'  => 'text',
            ],
            'translate' => [
                'label' => __('Translate', 'jovion-assistant'),
                'kind'  => 'text',
            ],
            'summarize' => [
                'label' => __('Summarize', 'jovion-assistant'),
                'kind'  => 'text',
            ],
            'suggest_titles' => [
                'label' => __('Suggest titles', 'jovion-assistant'),
                'kind'  => 'titles',
            ],
            'suggest_excerpt' => [
                'label' => __('Suggest excerpt', 'jovion-assistant'),
                'kind'  => 'excerpt',
            ],
        ];

        /**
         * Tasks contributed by add-ons, keyed by task id, each
         * ['label' => string, 'kind' => string]. A contributed task must also
         * supply its prompt through `jovion_assistant_copilot_prompt`.
         *
         * @param array $features The tasks this plugin provides.
         */
        $all = apply_filters('jovion_assistant_copilot_features', $features);
        if (!is_array($all)) {
            return $features;
        }
        $clean = [];
        foreach ($all as $id => $f) {
            if (!is_string($id) || !is_array($f) || empty($f['label']) || empty($f['kind'])) {
                continue;
            }
            $clean[sanitize_key($id)] = [
                'label' => (string) $f['label'],
                'kind'  => sanitize_key((string) $f['kind']),
            ];
        }
        return $clean;
    }

    /** Calls one user may make per window. */
    const RATE_LIMIT  = 30;
    const RATE_WINDOW = 600;

    public static function capability(): string {
        return (string) apply_filters('jovion_assistant_copilot_capability', 'edit_posts');
    }

    // ---------------------------------------------------------------------
    // REST
    // ---------------------------------------------------------------------

    public static function register_rest_routes(): void {
        register_rest_route(self::REST_NS, '/copilot', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [__CLASS__, 'rest_copilot'],
            'permission_callback' => [__CLASS__, 'permission_check'],
        ]);
    }

    public static function permission_check() {
        return current_user_can(self::capability());
    }

    /**
     * Run a copilot task.
     *
     * Body: { task, text, context?: {title, language?} }
     * Returns: { kind, result }  — result is a string, or an array of
     * strings for kind=titles.
     */
    public static function rest_copilot(WP_REST_Request $request) {
        $task = sanitize_key((string) $request->get_param('task'));
        $text = sanitize_textarea_field((string) $request->get_param('text'));
        $ctx  = $request->get_param('context');
        $ctx  = is_array($ctx) ? $ctx : [];

        $settings = get_option('jovion_assistant_settings', []);
        if (empty($settings['enabled'])) {
            return new WP_REST_Response(['error' => __('JOVION AI is switched off. An administrator can turn it on in JOVION → Setup.', 'jovion-assistant')], 403);
        }

        $features = self::features();
        if (!isset($features[$task])) {
            return new WP_REST_Response(['error' => __('Unknown copilot task.', 'jovion-assistant')], 400);
        }

        // Per-user limit: the copilot is open to everyone who can edit
        // posts, and every call is paid for with the site's key.
        $limit  = max(1, (int) apply_filters('jovion_assistant_copilot_rate_limit', self::RATE_LIMIT));
        $rl_key = 'jovion_copilot_rl_' . get_current_user_id();
        $rl     = get_transient($rl_key);
        $rl     = (is_array($rl) && isset($rl['n'], $rl['t']) && (time() - (int) $rl['t']) < self::RATE_WINDOW) ? $rl : ['n' => 0, 't' => time()];
        if ((int) $rl['n'] >= $limit) {
            return new WP_REST_Response(['error' => __('Too many copilot requests. Please wait a few minutes and try again.', 'jovion-assistant')], 429);
        }
        $rl['n'] = (int) $rl['n'] + 1;
        set_transient($rl_key, $rl, self::RATE_WINDOW);
        if (trim($text) === '') {
            return new WP_REST_Response(['error' => __('Nothing to work with — select a block or write some content first.', 'jovion-assistant')], 400);
        }

        // Length guard: the copilot is for passages, not books. ~24k
        // chars ≈ 6k tokens of input — plenty for any block or post
        // tail, cheap enough to never surprise anyone.
        if (strlen($text) > 24000) {
            $text = function_exists('mb_strcut') ? mb_strcut($text, 0, 24000, 'UTF-8') : substr($text, 0, 24000);
        }

        $prompt = self::build_prompt($task, $text, $ctx);
        if ($prompt === null) {
            return new WP_REST_Response(['error' => __('Unknown copilot task.', 'jovion-assistant')], 400);
        }
        $reply  = self::complete($prompt['system'], $prompt['user']);
        if (is_wp_error($reply)) {
            return new WP_REST_Response(['error' => $reply->get_error_message()], 502);
        }
        if (class_exists('Jovion_Assistant_Usage')) {
            Jovion_Assistant_Usage::increment();
        }

        $kind = $features[$task]['kind'];
        if ($kind === 'titles') {
            $titles = self::parse_json_list($reply);
            if (empty($titles)) {
                return new WP_REST_Response(['error' => __('The model returned an unexpected format. Try again.', 'jovion-assistant')], 502);
            }
            return new WP_REST_Response(['kind' => $kind, 'result' => $titles], 200);
        }

        return new WP_REST_Response(['kind' => $kind, 'result' => trim($reply)], 200);
    }

    // ---------------------------------------------------------------------
    // Prompts
    // ---------------------------------------------------------------------

    /** @return array{system:string, user:string}|null  null for an unknown task. */
    public static function build_prompt(string $task, string $text, array $ctx): ?array {
        $title = sanitize_text_field((string) ($ctx['title'] ?? ''));
        $lang  = sanitize_text_field((string) ($ctx['language'] ?? ''));

        $base = 'You are JOVION, an expert WordPress content editor. '
              . 'Work ONLY with the text supplied by the user. '
              . 'Respond with ONLY the requested output — no preamble, no explanations, no markdown code fences, no quotation marks around the whole answer. '
              . 'Preserve the original language unless the task is translation.';

        switch ($task) {
            case 'rewrite':
                return ['system' => $base, 'user' =>
                    "Rewrite the following text to be clearer and more engaging while preserving its meaning, length (roughly), and formatting:\n\n" . $text];
            case 'fix':
                return ['system' => $base, 'user' =>
                    "Fix all grammar, spelling, and punctuation mistakes in the following text. Change NOTHING else — keep wording, tone, and formatting:\n\n" . $text];
            case 'translate':
                $target = $lang !== '' ? $lang : 'English';
                return ['system' => $base, 'user' =>
                    "Translate the following text into {$target}. Keep formatting and tone:\n\n" . $text];
            case 'summarize':
                return ['system' => $base, 'user' =>
                    "Summarize the following text in 2-4 sentences, keeping its language:\n\n" . $text];
            case 'suggest_titles':
                return ['system' => $base, 'user' =>
                    "Suggest 3 compelling, SEO-friendly titles for the following post content. "
                    . ($title !== '' ? "The current title is \"{$title}\" — offer alternatives, not repeats. " : '')
                    . "Respond with ONLY a JSON array of 3 strings, nothing else:\n\n" . $text];
            case 'suggest_excerpt':
                return ['system' => $base, 'user' =>
                    "Write a compelling excerpt (max 55 words) for the following post content. Plain text only:\n\n" . $text];
        }

        /**
         * Prompt for a task contributed through `jovion_assistant_copilot_features`.
         *
         * @param array|null $prompt null, or ['system' => string, 'user' => string].
         * @param string     $task   Task id.
         * @param string     $text   Source text.
         * @param array      $ctx    Context: title, language.
         * @param string     $base   The shared system prompt.
         */
        $prompt = apply_filters('jovion_assistant_copilot_prompt', null, $task, $text, $ctx, $base);
        if (is_array($prompt) && isset($prompt['system'], $prompt['user'])) {
            return ['system' => (string) $prompt['system'], 'user' => (string) $prompt['user']];
        }
        return null;
    }

    // ---------------------------------------------------------------------
    // Provider plumbing
    // ---------------------------------------------------------------------

    /** One tool-free completion through the active provider. */
    public static function complete(string $system, string $user, string $surface = 'copilot') {
        if (!class_exists('Jovion_Assistant_AI_Provider_Registry')) {
            return new WP_Error('no_provider', __('AI provider layer unavailable.', 'jovion-assistant'));
        }
        $provider = Jovion_Assistant_AI_Provider_Registry::get_active();
        $api_key  = Jovion_Assistant_AI_Provider_Registry::get_api_key_for($provider->id());

        $response = $provider->send_request(
            [['role' => 'user', 'content' => $user]],
            [], // no tools — single completion
            [
                'api_key'    => $api_key,
                'system'     => $system,
                'model'      => Jovion_Assistant_AI_Provider_Registry::get_active_model(),
                'max_tokens' => 2048,
            ]
        );
        if (is_wp_error($response)) return $response;
        // Add-ons (usage accounting) observe every AI request here.
        do_action('jovion_assistant_ai_usage', $surface, $response);

        $text = trim((string) ($response['text_reply'] ?? ''));
        if ($text === '') {
            return new WP_Error('empty_reply', __('The model returned an empty response.', 'jovion-assistant'));
        }
        return $text;
    }

    /**
     * Leniently parse a JSON array of strings out of a model reply
     * (strips code fences, tolerates surrounding prose).
     */
    public static function parse_json_list(string $reply): array {
        $reply = preg_replace('/```(?:json)?/i', '', $reply);
        $start = strpos($reply, '[');
        $end   = strrpos($reply, ']');
        if ($start === false || $end === false || $end <= $start) return [];
        $decoded = json_decode(substr($reply, $start, $end - $start + 1), true);
        if (!is_array($decoded)) return [];
        $out = [];
        foreach ($decoded as $item) {
            if (is_string($item) && trim($item) !== '') {
                $out[] = sanitize_text_field(trim($item));
            }
        }
        return array_slice($out, 0, 5);
    }

    // ---------------------------------------------------------------------
    // Editor assets
    // ---------------------------------------------------------------------

    public static function enqueue_editor_assets(): void {
        if (!current_user_can(self::capability())) return;

        wp_enqueue_script(
            'jovion-copilot',
            JOVION_ASSISTANT_URL . 'assets/copilot.js',
            ['wp-plugins', 'wp-edit-post', 'wp-editor', 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-i18n', 'wp-blocks', 'wp-hooks'],
            JOVION_ASSISTANT_VERSION,
            true
        );
        // copilot.js uses wp.i18n; this loads its translations from the
        // language packs WordPress.org builds for the text domain.
        wp_set_script_translations('jovion-copilot', 'jovion-assistant');
        wp_enqueue_style(
            'jovion-copilot',
            JOVION_ASSISTANT_URL . 'assets/copilot.css',
            [],
            JOVION_ASSISTANT_VERSION
        );

        $features = [];
        foreach (self::features() as $id => $f) {
            $features[] = [
                'id'    => $id,
                'label' => $f['label'],
                'kind'  => $f['kind'],
            ];
        }
        wp_localize_script('jovion-copilot', 'jovionCopilot', [
            'features'   => $features,
            'languages'  => ['English', 'French', 'Spanish', 'German', 'Italian', 'Portuguese', 'Dutch', 'Japanese', 'Chinese (Simplified)', 'Korean', 'Arabic', 'Hindi'],
        ]);

        /**
         * Fires after the copilot sidebar script is enqueued, so an add-on can
         * enqueue the script that applies its own result kinds.
         */
        do_action('jovion_assistant_copilot_enqueued');
    }
}
