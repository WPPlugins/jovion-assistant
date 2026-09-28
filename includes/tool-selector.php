<?php
/**
 * M6.19.33: Relevance-based tool selection.
 *
 * JOVION registers ~50 tools. Sending every tool's full declaration on
 * every request is ~8-10K tokens, which blows past tight provider
 * windows (e.g. Groq free tier's 12K tokens-per-minute → HTTP 413).
 *
 * This selector sends only the tools that are plausibly relevant to the
 * user's request, PLUS a small always-on core set, so a simple prompt
 * ("disable the X plugin") carries a handful of tools instead of all
 * fifty.
 *
 * SAFETY (the important part): keyword matching can guess wrong. Two
 * guarantees prevent a wrong guess from silently breaking a task:
 *   1. The core set always includes `discover-abilities`, so the model
 *      can always find out what else exists and ask for it.
 *   2. The agent loop widens to the FULL tool set on the next iteration
 *      whenever the model calls `discover-abilities` OR references a tool
 *      that wasn't in the filtered set. So a wrong first guess
 *      self-corrects within one round-trip rather than failing.
 *
 * The selector is also conservative: when in doubt it includes a group.
 * Over-including costs a few tokens; under-including costs a failed task.
 *
 * @package JOVION
 */

if (!defined('ABSPATH')) {
    exit;
}

class Jovion_Assistant_Tool_Selector {

    /**
     * Below this many total tools, filtering isn't worth it — send all.
     * Keeps behavior identical to pre-M6.19.33 on tiny installs.
     */
    const MIN_TOOLS_TO_FILTER = 12;

    /**
     * Tools that are ALWAYS included regardless of the prompt. These are
     * cheap, broadly useful for orientation, and—critically—include
     * discover-abilities so the model can always pivot to the full set.
     * Matched by name suffix (the part after the namespace slash).
     */
    private static function core_suffixes(): array {
        $core = [
            'discover-abilities', // escape hatch: lists everything
            'read-file',
            'list-directory',
            'list-plugins',
            'list-posts',
            'list-themes',
            'get-post',
            'site-health',
            'remember',
            'list-memories',
            'forget',
        ];
        // Add-ons may add their own always-on tools.
        $filtered = apply_filters('jovion_assistant_tool_core_suffixes', $core);
        return is_array($filtered) ? array_values($filtered) : $core;
    }

    /**
     * Category → [keyword regex fragments, tool-name suffixes].
     * If the prompt matches a category's keywords, that category's tools
     * are included. Keep keywords broad; over-matching is safe.
     */
    private static function categories(): array {
        $cats = [
            'plugins' => [
                'keywords' => ['plugin', 'deactivate', 'activate', 'install', 'extension', 'add-on', 'addon', 'disable the', 'enable the'],
                'tools'    => ['activate-plugin', 'deactivate-plugin', 'install-plugin', 'list-plugins'],
            ],
            'themes' => [
                'keywords' => ['theme', 'template', 'appearance', 'switch to', 'activate theme'],
                'tools'    => ['activate-theme', 'list-themes'],
            ],
            'updates' => [
                'keywords' => ['update', 'upgrade', 'latest version', 'out of date', 'outdated'],
                'tools'    => ['update-plugin', 'update-theme', 'update-core', 'update-all'],
            ],
            'posts' => [
                'keywords' => ['post', 'page', 'article', 'blog', 'content', 'publish', 'draft', 'write', 'edit the', 'rewrite', 'category', 'categories', 'tag', 'tags'],
                'tools'    => ['get-post', 'list-posts', 'list-categories', 'list-tags'],
            ],
            'images' => [
                'keywords' => ['image', 'photo', 'picture', 'media', 'featured image', 'gallery', 'alt text', 'illustration', 'graphic', 'visual'],
                'tools'    => ['media-audit'],
            ],
            'seo' => [
                'keywords' => ['seo', 'meta description', 'meta-description', 'search engine', 'ranking', 'sitemap', 'permalink'],
                'tools'    => ['seo-inventory'],
            ],
            'audit' => [
                'keywords' => ['health', 'audit', 'check', 'report', 'status', 'diagnose', 'maintenance', 'how is my site', 'whats wrong', "what's wrong", 'anything to fix'],
                'tools'    => ['site-health', 'media-audit', 'seo-inventory', 'maintenance-report'],
            ],
            'files' => [
                'keywords' => ['file', 'directory', 'folder', 'code', 'php', 'edit file', 'write file', 'read file', '.php', '.css', '.js', 'wp-config', 'functions.php'],
                'tools'    => ['read-file', 'list-directory'],
            ],
            'memory' => [
                'keywords' => ['remember', 'forget', 'note that', 'keep in mind', 'memory', 'recall'],
                'tools'    => ['remember', 'forget', 'list-memories'],
            ],
        ];
        // Pro names the tools it registers. Keeping them out of this plugin
        // means a grep of the free plugin does not list abilities it does not
        // have; unmatched names were only ever inert here anyway.
        $filtered = apply_filters('jovion_assistant_tool_categories', $cats);
        return is_array($filtered) ? $filtered : $cats;
    }

    /**
     * Given the full tool declarations and the conversation, return the
     * filtered subset to send. Returns ALL declarations unchanged when
     * filtering isn't warranted.
     *
     * @param array $declarations Full tool declarations (name/description/parameters).
     * @param array $messages     The conversation (neutral role/content shape).
     * @param bool  $widen        When true, return everything (escape hatch
     *                            after the model asked to discover or referenced
     *                            an unknown tool).
     * @return array
     */
    /** M6.19.36: records why the last select() returned what it did, so a
     *  413 error can show whether filtering actually ran. */
    public static $last_reason = 'not-run';
    public static $last_count = -1;

    public static function select(array $declarations, array $messages, bool $widen = false, int $max = 0, bool $chat_first = false): array {
        // Allow disabling via filter, and skip on tiny tool sets.
        $enabled = function_exists('apply_filters')
            ? (bool) apply_filters('jovion_assistant_tool_filtering_enabled', true)
            : true;
        if (!$enabled) { return self::finish($declarations, $max, [], 'disabled-by-filter'); }
        if ($widen)    { return self::finish($declarations, $max, [], 'widened'); }
        if (count($declarations) < self::MIN_TOOLS_TO_FILTER) {
            return self::finish($declarations, $max, [], 'too-few-tools');
        }

        $text = strtolower(self::conversation_text($messages));
        if ($text === '') {
            // nothing to match on — be safe, send all (still capped below)
            return self::finish($declarations, $max, [], 'empty-conversation-text');
        }

        // Determine which category suffixes to keep, tracking the
        // category-matched ones separately so they get PRIORITY if a
        // per-provider cap has to trim the set (the relevant tools must
        // survive; generic core can be dropped).
        $keep_suffixes    = self::core_suffixes();
        $matched_category = [];
        foreach (self::categories() as $cat) {
            foreach ($cat['keywords'] as $kw) {
                if (strpos($text, strtolower($kw)) !== false) {
                    $keep_suffixes    = array_merge($keep_suffixes, $cat['tools']);
                    $matched_category = array_merge($matched_category, $cat['tools']);
                    break; // one keyword hit is enough for the whole group
                }
            }
        }
        $keep_suffixes    = array_unique($keep_suffixes);
        $matched_category = array_values(array_unique($matched_category));

        $filtered = [];
        foreach ($declarations as $decl) {
            $name = isset($decl['name']) ? (string) $decl['name'] : '';
            $suffix = self::suffix_of($name);
            if (in_array($suffix, $keep_suffixes, true)) {
                $filtered[] = $decl;
            }
        }

        // Safety net: if filtering somehow produced an empty or near-empty
        // set (e.g. unusual prompt), fall back to the full set rather than
        // crippling the agent (still capped below).
        if (count($filtered) < count(self::core_suffixes()) / 2) {
            return self::finish($declarations, $max, $matched_category, 'safety-net-underfill');
        }

        // M6.23.0: chat-first. On a lean provider (local), if the message
        // shows no tool intent (no category matched), send ONLY the discover
        // escape hatch — a plain "hi" then carries almost no schema weight,
        // which is what lets a CPU model answer in time. If the model does
        // need a tool, it calls discover-abilities and the loop widens.
        if ($chat_first && $matched_category === []) {
            $minimal = [];
            foreach ($declarations as $decl) {
                if (self::suffix_of((string) ($decl['name'] ?? '')) === 'discover-abilities') {
                    $minimal[] = $decl;
                    break;
                }
            }
            if ($minimal !== []) {
                return self::finish($minimal, $max, [], 'chat-first-minimal');
            }
        }

        return self::finish($filtered, $max, $matched_category, 'filtered');
    }

    /**
     * Apply the per-provider cap (if any) to a selected set, record debug
     * state, and return. Centralizes the cap so every select() exit path is
     * bounded — important for local models whose context window can't take
     * the full catalog. $priority suffixes (the request-relevant tools) are
     * kept ahead of generic core when trimming.
     */
    private static function finish(array $tools, int $max, array $priority, string $reason): array {
        $out = self::cap($tools, $max, $priority);
        self::$last_reason = $reason;
        self::$last_count  = count($out);
        return $out;
    }

    /**
     * Cap a tool list to $max declarations. $max <= 0 means no cap (cloud
     * default — full set preserved). discover-abilities is ALWAYS kept (it's
     * the escape hatch back to the full catalog), and any suffix in
     * $priority_suffixes is kept ahead of the rest; the remainder fills the
     * leftover budget in order. If the must-keep set alone exceeds $max we
     * still return it in full — the model must get the tools it explicitly
     * needs; correctness beats the cap.
     */
    public static function cap(array $tools, int $max, array $priority_suffixes = array()): array {
        if ($max <= 0 || count($tools) <= $max) {
            return $tools;
        }
        $must = [];
        $rest = [];
        foreach ($tools as $t) {
            $suffix = self::suffix_of((string) ($t['name'] ?? ''));
            if ($suffix === 'discover-abilities' || in_array($suffix, $priority_suffixes, true)) {
                $must[] = $t;
            } else {
                $rest[] = $t;
            }
        }
        $out = $must;
        foreach ($rest as $t) {
            if (count($out) >= $max) {
                break;
            }
            $out[] = $t;
        }
        return $out;
    }

    /**
     * Build the widened tool set when the model reaches for something it
     * wasn't given. Uncapped providers (cloud) get the FULL catalog exactly
     * as before. Capped providers (local) get a BOUNDED set: discover +
     * everything the model has explicitly asked for ($priority_suffixes) +
     * fill toward the cap — so the model gets what it needs without dumping
     * all ~50 schemas into a CPU model's context every round.
     */
    public static function widen(array $all_declarations, array $priority_suffixes, int $max): array {
        if ($max <= 0) {
            return $all_declarations;
        }
        return self::cap($all_declarations, $max, $priority_suffixes);
    }

    /**
     * The tool-name suffixes the model just tried to call (excluding the
     * discover-abilities escape hatch, which isn't a real target). Used to
     * accumulate the running priority set across loop iterations.
     */
    public static function requested_suffixes(array $function_calls): array {
        $out = [];
        foreach ($function_calls as $fc) {
            $s = self::suffix_of((string) ($fc['name'] ?? ''));
            if ($s !== '' && $s !== 'discover-abilities') {
                $out[] = $s;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Decide whether the loop should WIDEN to the full tool set based on
     * what the model just did. Returns true if the model called
     * discover-abilities, or named/requested a tool that wasn't in the
     * filtered set it was given.
     *
     * @param array $function_calls Neutral function-call list from the response.
     * @param array $sent_declarations The (possibly filtered) set we sent.
     */
    public static function should_widen(array $function_calls, array $sent_declarations): bool {
        if ($function_calls === []) {
            return false;
        }
        $sent_suffixes = [];
        foreach ($sent_declarations as $d) {
            $sent_suffixes[] = self::suffix_of((string) ($d['name'] ?? ''));
        }
        foreach ($function_calls as $fc) {
            $called = self::suffix_of((string) ($fc['name'] ?? ''));
            if ($called === 'discover-abilities') {
                return true; // model is explicitly looking for more tools
            }
            // Model tried to call something we didn't send → widen so the
            // next iteration has it. (The current call will error this
            // turn, but the loop recovers with the full set.)
            if ($called !== '' && !in_array($called, $sent_suffixes, true)) {
                return true;
            }
        }
        return false;
    }

    /** Concatenate the user/assistant text from the conversation. */
    private static function conversation_text(array $messages): string {
        $parts = [];
        foreach ($messages as $m) {
            $role = is_array($m) ? ($m['role'] ?? '') : '';
            if ($role !== 'user' && $role !== 'assistant') {
                continue;
            }
            $content = is_array($m) ? ($m['content'] ?? '') : '';
            $parts[] = self::content_to_text($content);
        }
        return trim(implode(' ', array_filter($parts)));
    }

    /**
     * Extract plain text from a message's content, which may be a string
     * OR a structured array of parts (e.g. [['type'=>'text','text'=>...]],
     * or provider-specific shapes). M6.19.35: the original only handled
     * strings; when a chat client sent array content the text came back
     * empty, which tripped the "empty conversation → send everything"
     * fallback and silently disabled tool filtering. This handles both.
     */
    private static function content_to_text($content): string {
        if (is_string($content)) {
            return $content;
        }
        if (!is_array($content)) {
            return '';
        }
        $bits = [];
        foreach ($content as $part) {
            if (is_string($part)) {
                $bits[] = $part;
            } elseif (is_array($part)) {
                // Common keys across content-part shapes: 'text', 'content'.
                if (isset($part['text']) && is_string($part['text'])) {
                    $bits[] = $part['text'];
                } elseif (isset($part['content']) && is_string($part['content'])) {
                    $bits[] = $part['content'];
                }
            }
        }
        return implode(' ', $bits);
    }

    /** The tool-name part after the namespace slash, lowercased. */
    private static function suffix_of(string $name): string {
        $name = strtolower($name);
        // Names look like 'jovion-assistant/deactivate-plugin' or, once
        // sanitized for some providers, 'jovion_assistant__deactivate_plugin'.
        if (strpos($name, '/') !== false) {
            $parts = explode('/', $name);
            return end($parts);
        }
        if (strpos($name, '__') !== false) {
            $parts = explode('__', $name);
            return str_replace('_', '-', end($parts));
        }
        return str_replace('_', '-', $name);
    }
}
