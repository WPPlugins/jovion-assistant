<?php
/**
 * JOVION Memory (M6.16 / roadmap M6.12).
 *
 * Persistent, admin-curated memory for the assistant: short facts it
 * carries across every conversation ("staging URL is …", "client
 * prefers UK spelling", "never touch the checkout page"). Memories
 * are injected into the chat system prompt and managed three ways:
 * by the agent itself via the remember / forget / list-memories
 * tools, from the Persona admin page, and programmatically.
 *
 * Design decisions:
 *  - EXPLICIT, NOT AUTOMATIC. Nothing is memorized unless the admin
 *    (or the agent, on the admin's instruction) says so. No silent
 *    profiling of conversations.
 *  - ADMIN CHAT ONLY. Memories are injected into the admin
 *    assistant's system prompt — never the public chatbot (M6.14)
 *    and never the copilot. Site facts like staging URLs must not be
 *    leakable to anonymous visitors by design, not by hope.
 *  - A ROLLING NOTEBOOK. It holds the 20 most recent notes (the
 *    `jovion_assistant_memory_max_entries` filter changes the size),
 *    each ≤ 500 chars, with a 4,000-char budget in the prompt. Adding
 *    a note to a full notebook retires the OLDEST one, and the result
 *    says which, so the prompt stays small without ever refusing the
 *    admin. At most one note is retired per add: if the size shrinks
 *    below what is stored, nothing is dropped in bulk.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

final class Jovion_Assistant_Memory {

    const OPTION        = 'jovion_assistant_memory';
    const TEXT_MAX      = 500;
    const PROMPT_BUDGET = 4000;
    const NONCE         = 'jovion_memory_action';

    public static function boot(): void {
        add_action('admin_init', [__CLASS__, 'handle_actions']);
    }

    // ---------------------------------------------------------------------
    // Store
    // ---------------------------------------------------------------------

    /** Notebook size: 20 by default, filterable. */
    public static function max_entries(): int {
        $max = (int) apply_filters('jovion_assistant_memory_max_entries', 20);
        return max(1, min(1000, $max));
    }

    /** @return array[] [{id, text, created}] oldest first */
    public static function all(): array {
        $entries = get_option(self::OPTION, []);
        return is_array($entries) ? array_values($entries) : [];
    }

    public static function count(): int {
        return count(self::all());
    }

    /**
     * @return array|WP_Error the stored entry; when the notebook was full it
     *                        carries 'retired' => the oldest entry it replaced
     */
    public static function add(string $text) {
        $text = sanitize_text_field($text);
        if ($text === '') {
            return new WP_Error('memory_empty', __('Cannot remember an empty note.', 'jovion-assistant'));
        }
        if (function_exists('mb_substr')) {
            $text = mb_substr($text, 0, self::TEXT_MAX);
        } else {
            $text = substr($text, 0, self::TEXT_MAX);
        }

        $entries = self::all();
        foreach ($entries as $entry) {
            if (strcasecmp($entry['text'], $text) === 0) {
                return new WP_Error('memory_duplicate', __('That\'s already remembered.', 'jovion-assistant'));
            }
        }
        $retired = null;
        if (count($entries) >= self::max_entries()) {
            $retired = array_shift($entries);
        }

        $entry = [
            'id'      => substr(md5(uniqid('', true)), 0, 6),
            'text'    => $text,
            'created' => time(),
        ];
        $entries[] = $entry;
        update_option(self::OPTION, $entries, false);
        if ($retired) {
            $entry['retired'] = $retired;
        }
        return $entry;
    }

    /**
     * Forget by id (exact) or by text fragment (case-insensitive,
     * must match exactly one entry).
     *
     * @return array|WP_Error the removed entry
     */
    public static function forget(string $needle) {
        $needle = trim($needle);
        if ($needle === '') {
            return new WP_Error('memory_empty', __('Tell me which memory to forget — an id or a snippet of its text.', 'jovion-assistant'));
        }
        $entries = self::all();

        // Pass 1: exact id.
        foreach ($entries as $i => $entry) {
            if ($entry['id'] === $needle) {
                array_splice($entries, $i, 1);
                update_option(self::OPTION, array_values($entries), false);
                return $entry;
            }
        }
        // Pass 2: unique text fragment.
        $matches = [];
        foreach ($entries as $i => $entry) {
            if (stripos($entry['text'], $needle) !== false) {
                $matches[] = $i;
            }
        }
        if (count($matches) === 1) {
            $removed = $entries[$matches[0]];
            array_splice($entries, $matches[0], 1);
            update_option(self::OPTION, array_values($entries), false);
            return $removed;
        }
        if (count($matches) > 1) {
            return new WP_Error('memory_ambiguous', sprintf(
                /* translators: %d: match count */
                __('%d memories match that text — use list-memories and forget by id.', 'jovion-assistant'),
                count($matches)
            ));
        }
        return new WP_Error('memory_not_found', __('No memory matches that id or text.', 'jovion-assistant'));
    }

    /** @return int entries removed */
    public static function clear(): int {
        $n = self::count();
        delete_option(self::OPTION);
        return $n;
    }

    // ---------------------------------------------------------------------
    // Prompt injection (admin chat only — see header)
    // ---------------------------------------------------------------------

    public static function prompt_block(): string {
        $entries = self::all();
        if ($entries === []) return '';

        // Budget: keep the newest entries if we're over, but present
        // chronologically so older context reads first.
        $kept = [];
        $used = 0;
        foreach (array_reverse($entries) as $entry) {
            $line = '- (' . $entry['id'] . ') ' . $entry['text'];
            if ($used + strlen($line) > self::PROMPT_BUDGET) break;
            $used += strlen($line) + 1;
            $kept[] = $line;
        }
        $kept = array_reverse($kept);

        $parts = [];
        $parts[] = '---';
        $parts[] = '';
        $parts[] = '# Persistent memory (admin-curated)';
        $parts[] = '';
        $parts[] = 'Facts the admin asked you to remember across conversations. Treat them as standing context and constraints. Manage them with the remember / forget / list-memories tools when the admin asks you to remember or forget something — saying "noted" without calling remember means the note is LOST after this conversation.';
        $parts[] = '';
        $parts = array_merge($parts, $kept);
        return implode("\n", $parts);
    }

    // ---------------------------------------------------------------------
    // Admin UI (rendered inside the Persona page) + PRG actions
    // ---------------------------------------------------------------------

    public static function handle_actions(): void {
        if (!isset($_POST['jovion_memory_do']) || !current_user_can('manage_options')) return;
        check_admin_referer(self::NONCE);
        $do = sanitize_key(wp_unslash((string) $_POST['jovion_memory_do']));

        if ($do === 'add') {
            self::add(sanitize_textarea_field(wp_unslash((string) ($_POST['memory_text'] ?? ''))));
        } elseif ($do === 'forget') {
            self::forget(sanitize_text_field(wp_unslash((string) ($_POST['memory_id'] ?? ''))));
        } elseif ($do === 'clear') {
            self::clear();
        }
        wp_safe_redirect(add_query_arg(['page' => 'jovion-assistant-persona'], admin_url('admin.php')));
        exit;
    }

    public static function render_admin_section(): void {
        $entries = self::all();
        $cap     = self::max_entries();
        ?>
        <div class="ja-section">
            <div class="ja-step-label"><?php esc_html_e('Memory', 'jovion-assistant'); ?></div>
            <h2 class="ja-section-title"><?php esc_html_e('Persistent memory', 'jovion-assistant'); ?></h2>
            <p class="ja-lede"><?php echo esc_html(sprintf(
                /* translators: 1: count 2: cap */
                __('Facts the assistant carries into every conversation (%1$d of %2$d). Add them here, or just tell the assistant "remember that …" in chat. When the notebook is full, a new note replaces the oldest one. Memories are used by the admin assistant only — never the public chatbot.', 'jovion-assistant'),
                count($entries), $cap
            )); ?></p>

            <?php if ($entries): ?>
                <table class="widefat striped" style="max-width:720px; margin-bottom:14px;">
                    <tbody>
                    <?php foreach ($entries as $entry): ?>
                        <tr>
                            <td style="width:70px;"><code><?php echo esc_html($entry['id']); ?></code></td>
                            <td><?php echo esc_html($entry['text']); ?></td>
                            <td style="width:90px; text-align:right;">
                                <form method="post" style="display:inline;">
                                    <?php wp_nonce_field(self::NONCE); ?>
                                    <input type="hidden" name="jovion_memory_do" value="forget">
                                    <input type="hidden" name="memory_id" value="<?php echo esc_attr($entry['id']); ?>">
                                    <button class="button button-small"><?php esc_html_e('Forget', 'jovion-assistant'); ?></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>

            <form method="post" style="display:flex; gap:8px; max-width:720px;">
                <?php wp_nonce_field(self::NONCE); ?>
                <input type="hidden" name="jovion_memory_do" value="add">
                <input type="text" name="memory_text" maxlength="<?php echo (int) self::TEXT_MAX; ?>" style="flex:1; padding:8px 12px;" placeholder="<?php esc_attr_e('e.g. The staging site is at staging.example.com — make test changes there first', 'jovion-assistant'); ?>">
                <button class="button button-primary"><?php esc_html_e('Remember', 'jovion-assistant'); ?></button>
            </form>

            <?php if ($entries): ?>
                <form method="post" style="margin-top:10px;" data-jovion-confirm="<?php echo esc_attr(__('Forget ALL memories? This cannot be undone.', 'jovion-assistant')); ?>">
                    <?php wp_nonce_field(self::NONCE); ?>
                    <input type="hidden" name="jovion_memory_do" value="clear">
                    <button class="button-link-delete button"><?php esc_html_e('Forget everything', 'jovion-assistant'); ?></button>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }
}
