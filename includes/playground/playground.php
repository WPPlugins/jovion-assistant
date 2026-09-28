<?php
/**
 * JOVION AI Playground + Templates (M6.17, Free core).
 *
 * A dedicated admin workspace for tool-free AI tasks outside the
 * editor: freeform prompts, translate, summarize, fix, rewrite, and
 * brainstorm. Where the copilot lives inside a post, the playground
 * is for everything else — drafting an email, translating a support
 * reply, brainstorming campaign ideas.
 *
 * Architecture notes:
 *  - REUSES THE COPILOT PIPELINE. Text modes delegate to
 *    Jovion_Assistant_Copilot::build_prompt() and ::complete() — one
 *    prompt library, one provider path, no tools, shared daily usage
 *    pool. The playground only adds two modes of its own (freeform,
 *    brainstorm).
 *  - TEMPLATES are named, reusable prompts for the freeform mode, up to
 *    TEMPLATE_CAP for everyone. The cap is a storage bound (the list
 *    lives in one option), not a plan limit.
 *  - EXTENSION POINTS: `jovion_assistant_playground_run_complete` fires
 *    after every successful run, and `jovion_assistant_playground_enqueued`
 *    after the page's script loads, so an add-on can keep its own record
 *    of runs and render it on this page.
 *  - Templates are local to this site.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

final class Jovion_Assistant_Playground {

    const REST_NS          = 'jovion-assistant/v1';
    const TEMPLATES_OPTION = 'jovion_assistant_playground_templates';
    const PAGE_SLUG        = 'jovion-assistant-playground';

    const TEMPLATE_CAP = 100;
    const INPUT_MAX    = 24000;

    public static function boot(): void {
        add_action('rest_api_init', [__CLASS__, 'register_rest_routes']);
        add_action('admin_menu', [__CLASS__, 'menu'], 24);
    }

    // ---------------------------------------------------------------------
    // Modes
    // ---------------------------------------------------------------------

    /** Playground modes. 'copilot' => delegate to the copilot prompt library. */
    public static function modes(): array {
        return [
            'freeform'   => ['label' => __('Freeform prompt', 'jovion-assistant'), 'copilot' => null],
            'translate'  => ['label' => __('Translate', 'jovion-assistant'),       'copilot' => 'translate'],
            'summarize'  => ['label' => __('Summarize', 'jovion-assistant'),       'copilot' => 'summarize'],
            'fix'        => ['label' => __('Fix grammar', 'jovion-assistant'),     'copilot' => 'fix'],
            'rewrite'    => ['label' => __('Rewrite', 'jovion-assistant'),         'copilot' => 'rewrite'],
            'brainstorm' => ['label' => __('Brainstorm', 'jovion-assistant'),      'copilot' => null],
        ];
    }

    /** @return array{system:string, user:string} */
    public static function build_prompt(string $mode, string $input, string $language): array {
        $modes = self::modes();
        $copilot_task = $modes[$mode]['copilot'] ?? null;
        if ($copilot_task !== null) {
            $prompt = Jovion_Assistant_Copilot::build_prompt($copilot_task, $input, ['language' => $language]);
            if ($prompt !== null) {
                return $prompt;
            }
        }
        if ($mode === 'brainstorm') {
            return [
                'system' => 'You are JOVION, a sharp creative partner. Respond with ONLY the requested output — no preamble.',
                'user'   => "Brainstorm 8-10 distinct, concrete ideas for the following. One idea per line, each starting with \"- \", no numbering, no explanations beyond one short clause each:\n\n" . $input,
            ];
        }
        // freeform: the input IS the prompt.
        return [
            'system' => 'You are JOVION, a capable assistant in the WordPress admin. You have no tools in this workspace — respond with text only. Be direct and useful; skip filler.',
            'user'   => $input,
        ];
    }

    // ---------------------------------------------------------------------
    // Templates store
    // ---------------------------------------------------------------------

    /** @return array[] [{id, name, prompt, created}] */
    public static function templates(): array {
        $t = get_option(self::TEMPLATES_OPTION, []);
        return is_array($t) ? array_values($t) : [];
    }

    /** @return array|WP_Error */
    public static function save_template(string $name, string $prompt) {
        $name   = sanitize_text_field($name);
        $prompt = trim((string) $prompt);
        if ($name === '' || $prompt === '') {
            return new WP_Error('template_empty', __('A template needs both a name and a prompt.', 'jovion-assistant'));
        }
        if (function_exists('mb_substr')) {
            $name   = mb_substr($name, 0, 80);
            $prompt = mb_substr($prompt, 0, 4000);
        } else {
            $name   = substr($name, 0, 80);
            $prompt = substr($prompt, 0, 4000);
        }
        $templates = self::templates();
        foreach ($templates as $t) {
            if (strcasecmp($t['name'], $name) === 0) {
                return new WP_Error('template_duplicate', __('A template with that name already exists.', 'jovion-assistant'));
            }
        }
        if (count($templates) >= self::TEMPLATE_CAP) {
            return new WP_Error('template_full', sprintf(
                /* translators: %d: maximum number of templates */
                __('You have reached %d templates. Delete one to save another.', 'jovion-assistant'),
                self::TEMPLATE_CAP
            ));
        }
        $entry = [
            'id'      => substr(md5(uniqid('', true)), 0, 6),
            'name'    => $name,
            'prompt'  => $prompt,
            'created' => time(),
        ];
        $templates[] = $entry;
        update_option(self::TEMPLATES_OPTION, $templates, false);
        return $entry;
    }

    public static function delete_template(string $id): bool {
        $templates = self::templates();
        foreach ($templates as $i => $t) {
            if ($t['id'] === $id) {
                array_splice($templates, $i, 1);
                update_option(self::TEMPLATES_OPTION, array_values($templates), false);
                return true;
            }
        }
        return false;
    }

    // ---------------------------------------------------------------------
    // REST
    // ---------------------------------------------------------------------

    public static function register_rest_routes(): void {
        register_rest_route(self::REST_NS, '/playground', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [__CLASS__, 'rest_run'],
            'permission_callback' => [__CLASS__, 'permission_check'],
        ]);
        register_rest_route(self::REST_NS, '/playground/templates', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [__CLASS__, 'rest_templates_list'],
                'permission_callback' => [__CLASS__, 'permission_check'],
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [__CLASS__, 'rest_templates_save'],
                'permission_callback' => [__CLASS__, 'permission_check'],
            ],
        ]);
        register_rest_route(self::REST_NS, '/playground/templates/(?P<id>[a-f0-9]{6})', [
            'methods'             => WP_REST_Server::DELETABLE,
            'callback'            => [__CLASS__, 'rest_templates_delete'],
            'permission_callback' => [__CLASS__, 'permission_check'],
        ]);
    }

    public static function permission_check() {
        return current_user_can('manage_options');
    }

    public static function rest_run(WP_REST_Request $request) {
        $mode     = sanitize_key((string) $request->get_param('mode'));
        $input    = trim((string) $request->get_param('input'));
        $language = sanitize_text_field((string) $request->get_param('language'));

        if (!isset(self::modes()[$mode])) {
            return new WP_REST_Response(['error' => __('Unknown playground mode.', 'jovion-assistant')], 400);
        }
        if ($input === '') {
            return new WP_REST_Response(['error' => __('Give me something to work with first.', 'jovion-assistant')], 400);
        }
        if (strlen($input) > self::INPUT_MAX) {
            $input = substr($input, 0, self::INPUT_MAX);
        }

        $prompt = self::build_prompt($mode, $input, $language);
        // M6.19.4: Pro Assistants can replace the system prompt for
        // freeform runs. Free passes through unchanged.
        $assistant = sanitize_key((string) $request->get_param('assistant'));
        $prompt['system'] = (string) apply_filters('jovion_assistant_playground_system_prompt', $prompt['system'], $mode, $assistant);
        $reply  = Jovion_Assistant_Copilot::complete($prompt['system'], $prompt['user'], 'playground');
        if (is_wp_error($reply)) {
            return new WP_REST_Response(['error' => $reply->get_error_message()], 502);
        }
        if (class_exists('Jovion_Assistant_Usage')) {
            Jovion_Assistant_Usage::increment();
        }

        /**
         * Fires after a successful playground run.
         *
         * @param string $mode   Mode id.
         * @param string $input  The (length-capped) input.
         * @param string $reply  The model's reply.
         */
        do_action('jovion_assistant_playground_run_complete', $mode, $input, $reply);

        return new WP_REST_Response(['result' => $reply], 200);
    }

    public static function rest_templates_list(WP_REST_Request $request) {
        return new WP_REST_Response([
            'templates' => self::templates(),
            'cap'       => self::TEMPLATE_CAP,
        ], 200);
    }

    public static function rest_templates_save(WP_REST_Request $request) {
        $entry = self::save_template(
            (string) $request->get_param('name'),
            (string) $request->get_param('prompt')
        );
        if (is_wp_error($entry)) {
            $status = $entry->get_error_code() === 'template_full' ? 403 : 400;
            return new WP_REST_Response(['error' => $entry->get_error_message()], $status);
        }
        return new WP_REST_Response(['template' => $entry, 'cap' => self::TEMPLATE_CAP], 200);
    }

    public static function rest_templates_delete(WP_REST_Request $request) {
        $ok = self::delete_template((string) $request->get_param('id'));
        return $ok
            ? new WP_REST_Response(['deleted' => true], 200)
            : new WP_REST_Response(['error' => __('Template not found.', 'jovion-assistant')], 404);
    }

    // ---------------------------------------------------------------------
    // Admin page
    // ---------------------------------------------------------------------

    public static function menu(): void {
        add_submenu_page(
            'jovion-assistant',
            __('Playground', 'jovion-assistant'),
            __('Playground', 'jovion-assistant'),
            'manage_options',
            self::PAGE_SLUG,
            [__CLASS__, 'render']
        );
    }

    public static function render(): void {
        wp_enqueue_script('jovion-playground', JOVION_ASSISTANT_URL . 'assets/playground.js', [], JOVION_ASSISTANT_VERSION, true);
        wp_enqueue_style('jovion-playground', JOVION_ASSISTANT_URL . 'assets/playground.css', [], JOVION_ASSISTANT_VERSION);

        $modes = [];
        foreach (self::modes() as $id => $m) {
            $modes[] = ['id' => $id, 'label' => $m['label']];
        }
        wp_localize_script('jovion-playground', 'jovionPlayground', [
            'restUrl'    => esc_url_raw(rest_url(self::REST_NS)),
            'nonce'      => wp_create_nonce('wp_rest'),
            'modes'      => $modes,
            'languages'  => ['English', 'French', 'Spanish', 'German', 'Italian', 'Portuguese', 'Dutch', 'Japanese', 'Chinese (Simplified)', 'Korean', 'Arabic', 'Hindi'],
            // M6.19.4: Pro supplies [{id, name}] assistant presets.
            'assistants' => apply_filters('jovion_assistant_playground_assistants', []),
            'strings'    => [
                'run'        => __('Run', 'jovion-assistant'),
                'running'    => __('Running…', 'jovion-assistant'),
                'copy'       => __('Copy', 'jovion-assistant'),
                'copied'     => __('Copied!', 'jovion-assistant'),
                'saveTpl'    => __('Save as template', 'jovion-assistant'),
                'tplName'    => __('Template name…', 'jovion-assistant'),
                'deleteTpl'  => __('Delete', 'jovion-assistant'),
                'error'      => __('Request failed.', 'jovion-assistant'),
                'inputPh'    => __('Paste text, or write a prompt…', 'jovion-assistant'),
                'load'       => __('Load', 'jovion-assistant'),
                'assistant'  => __('Assistant:', 'jovion-assistant'),
                'language'   => __('Language:', 'jovion-assistant'),
                /* translators: 1: templates saved, 2: maximum */
                'templates'  => __('Templates (%1$s/%2$s):', 'jovion-assistant'),
            ],
        ]);

        /**
         * Fires after the playground script is enqueued, so an add-on can
         * enqueue its own script for this page.
         */
        do_action('jovion_assistant_playground_enqueued');

        Jovion_Assistant_Admin_Shell::render(self::PAGE_SLUG, static function () {
            ?>
            <div class="ja-section">
                <div class="ja-step-label"><?php esc_html_e('Playground', 'jovion-assistant'); ?></div>
                <h2 class="ja-section-title"><?php esc_html_e('AI Playground', 'jovion-assistant'); ?></h2>
                <p class="ja-lede"><?php esc_html_e('A tool-free workspace for quick AI tasks: translate, summarize, fix, rewrite, brainstorm, or run any freeform prompt. Templates save your best prompts for one-click reuse.', 'jovion-assistant'); ?></p>
                <div id="jovion-playground-app"><noscript><?php esc_html_e('The playground requires JavaScript.', 'jovion-assistant'); ?></noscript></div>
            </div>
            <?php
        });
    }
}
