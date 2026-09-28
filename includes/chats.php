<?php
/**
 * JOVION AI Assistant — Chat history persistence (M4.20).
 *
 * Per-user, per-site conversation storage. Each row is one conversation
 * (a logical session between a Reset and the next Reset). Messages within
 * a conversation are stored as a single JSON blob — fewer DB writes per
 * chat turn, simpler reads, and the message count is bounded by retention.
 *
 * Schema rationale:
 *   - One row per conversation (not per message). A typical chat is
 *     <200 messages and <500KB JSON; well within MySQL TEXT/MEDIUMTEXT
 *     limits and cheap to read in one query.
 *   - user_id is the natural partition key. Site URL is included so
 *     multisite installs don't accidentally cross-pollinate.
 *   - A "current conversation" is just the most recent row for a user
 *     (highest updated_at). Reset doesn't delete — it creates a new
 *     conversation; old ones remain available for the (future) history
 *     dropdown without a schema migration.
 *
 * Retention:
 *   - Per user: keep last N conversations (default 50). Older ones FIFO.
 *   - Per conversation: keep last M messages (default 200). Older
 *     messages drop from the JSON blob when appending pushes over.
 *
 * Privacy:
 *   - All chat content lives in this site's DB only. Plugin uninstall
 *     drops the table.
 *   - No cross-site sync, no third-party storage.
 *
 * @package Jovion_Assistant
 */

if (!defined('ABSPATH')) {
    exit;
}

class Jovion_Assistant_Chats {

    const TABLE             = 'jovion_assistant_chats';
    const SCHEMA_VERSION    = '1.0.0';
    const SCHEMA_OPTION_KEY = 'jovion_assistant_chats_schema_version';

    const MAX_CONVERSATIONS_PER_USER = 50;
    const MAX_MESSAGES_PER_CONVERSATION = 200;
    const TITLE_MAX_LENGTH = 60;

    /**
     * Hook scheduling. Mirrors the Backups class pattern.
     */
    public static function init() {
        add_action('admin_init', [__CLASS__, 'maybe_install_table']);
    }

    /**
     * Run dbDelta if the saved schema version is missing or outdated.
     * Cheap to call on every admin pageload — option lookup + version compare.
     */
    public static function maybe_install_table() {
        $installed = get_option(self::SCHEMA_OPTION_KEY, '');
        if ($installed === self::SCHEMA_VERSION) {
            return;
        }
        self::install_table();
        update_option(self::SCHEMA_OPTION_KEY, self::SCHEMA_VERSION, false);
    }

    /**
     * Create / upgrade the chats table. Safe to call repeatedly.
     */
    public static function install_table() {
        global $wpdb;
        $table   = $wpdb->prefix . self::TABLE;
        $charset = $wpdb->get_charset_collate();

        // dbDelta is fussy: TWO spaces after PRIMARY KEY, no IF NOT EXISTS,
        // backticks not allowed, key names unique per table.
        $sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            site_url VARCHAR(255) NOT NULL DEFAULT '',
            title VARCHAR(255) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            message_count INT UNSIGNED NOT NULL DEFAULT 0,
            messages_json LONGTEXT NOT NULL,
            PRIMARY KEY  (id),
            KEY ja_chats_user_idx (user_id, updated_at),
            KEY ja_chats_updated_idx (updated_at)
        ) $charset;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    // -------------------------------------------------------------------------
    // CRUD
    // -------------------------------------------------------------------------

    /**
     * List a user's recent conversations (most recent first), excluding the
     * messages_json blob to keep the response small. Caller queries one
     * conversation by id when they actually need its messages.
     *
     * @param int $user_id  WP user ID.
     * @param int $limit    Max rows to return (default = MAX_CONVERSATIONS_PER_USER).
     * @return array  List of {id, title, created_at, updated_at, message_count} rows.
     */
    public static function list_for_user($user_id, $limit = null) {
        global $wpdb;
        $user_id = (int) $user_id;
        if ($user_id <= 0) return [];
        $limit = (int) ($limit !== null ? $limit : self::MAX_CONVERSATIONS_PER_USER);
        $limit = max(1, min(200, $limit));
        $table = $wpdb->prefix . self::TABLE;

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the interpolated parts are the table name and a placeholder list built from literal %d tokens; every value goes through prepare(); custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, title, created_at, updated_at, message_count
             FROM $table
             WHERE user_id = %d
             ORDER BY updated_at DESC
             LIMIT %d",
            $user_id, $limit
        ), ARRAY_A);
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return $rows ?: [];
    }

    /**
     * Get a single conversation, including its full messages_json payload
     * decoded back to an array. Returns null if not found OR if the
     * conversation belongs to a different user (privacy guard).
     *
     * @param int $conv_id  Conversation row id.
     * @param int $user_id  WP user ID — must match conversation owner.
     * @return array|null   {id, title, created_at, updated_at, messages: [...]} or null.
     */
    public static function get_conversation($conv_id, $user_id) {
        global $wpdb;
        $conv_id = (int) $conv_id;
        $user_id = (int) $user_id;
        if ($conv_id <= 0 || $user_id <= 0) return null;
        $table = $wpdb->prefix . self::TABLE;

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the interpolated parts are the table name and a placeholder list built from literal %d tokens; every value goes through prepare(); custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT id, user_id, title, created_at, updated_at, message_count, messages_json
             FROM $table
             WHERE id = %d",
            $conv_id
        ), ARRAY_A);
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        if (!$row) return null;
        // Privacy guard: don't leak another user's conversation even on a
        // valid id. Defense in depth — the REST permission_callback already
        // requires manage_options, but per-row ownership matters too.
        if ((int) $row['user_id'] !== $user_id) return null;

        $messages = json_decode($row['messages_json'], true);
        if (!is_array($messages)) $messages = [];

        return [
            'id'            => (int) $row['id'],
            'title'         => (string) $row['title'],
            'created_at'    => $row['created_at'],
            'updated_at'    => $row['updated_at'],
            'message_count' => (int) $row['message_count'],
            'messages'      => $messages,
        ];
    }

    /**
     * Get the most recent conversation for a user, full payload included.
     * Used on panel open to restore the in-progress chat. Returns null if
     * the user has no conversations yet (first-time use).
     *
     * @param int $user_id
     * @return array|null  Same shape as get_conversation().
     */
    public static function get_latest_for_user($user_id) {
        global $wpdb;
        $user_id = (int) $user_id;
        if ($user_id <= 0) return null;
        $table = $wpdb->prefix . self::TABLE;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        $row = $wpdb->get_row($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is interpolated, which SQL cannot parameterise; every value is passed through prepare().
            "SELECT id FROM $table WHERE user_id = %d ORDER BY updated_at DESC LIMIT 1",
            $user_id
        ), ARRAY_A);

        if (!$row) return null;
        return self::get_conversation((int) $row['id'], $user_id);
    }

    /**
     * Create a new conversation for a user. Returns the new conversation id.
     * Triggers a FIFO purge if the user is at the per-user retention cap.
     *
     * @param int    $user_id        WP user ID.
     * @param array  $messages       Initial messages (usually empty when called from REST).
     * @return int|false             New conversation id, or false on DB error.
     */
    public static function create_conversation($user_id, $messages = []) {
        global $wpdb;
        $user_id = (int) $user_id;
        if ($user_id <= 0) return false;
        $table = $wpdb->prefix . self::TABLE;

        // Trim incoming messages to retention cap (defensive — caller
        // shouldn't normally pass a giant array, but cheap to enforce).
        if (count($messages) > self::MAX_MESSAGES_PER_CONVERSATION) {
            $messages = array_slice($messages, -self::MAX_MESSAGES_PER_CONVERSATION);
        }

        $now   = current_time('mysql');
        $title = self::title_from_messages($messages);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it.
        $inserted = $wpdb->insert(
            $table,
            [
                'user_id'       => $user_id,
                'site_url'      => home_url(),
                'title'         => $title,
                'created_at'    => $now,
                'updated_at'    => $now,
                'message_count' => count($messages),
                'messages_json' => wp_json_encode($messages),
            ],
            ['%d', '%s', '%s', '%s', '%s', '%d', '%s']
        );

        if (!$inserted) return false;

        $new_id = (int) $wpdb->insert_id;
        self::purge_old_conversations($user_id);
        return $new_id;
    }

    /**
     * Replace the messages of an existing conversation in one shot. Used
     * after each chat turn — the client sends the full updated message
     * list and we overwrite. Simpler and more crash-safe than message-
     * level append.
     *
     * @param int   $conv_id   Conversation id.
     * @param int   $user_id   Must match conversation owner.
     * @param array $messages  Full message list, post-turn.
     * @return bool            True on success.
     */
    public static function update_messages($conv_id, $user_id, $messages) {
        global $wpdb;
        $conv_id = (int) $conv_id;
        $user_id = (int) $user_id;
        if ($conv_id <= 0 || $user_id <= 0) return false;
        $table = $wpdb->prefix . self::TABLE;

        // Verify ownership before update.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        $owner = (int) $wpdb->get_var($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is interpolated, which SQL cannot parameterise; every value is passed through prepare().
            "SELECT user_id FROM $table WHERE id = %d", $conv_id
        ));
        if ($owner !== $user_id) return false;

        if (!is_array($messages)) $messages = [];

        // Per-conversation retention cap — drop oldest when over.
        if (count($messages) > self::MAX_MESSAGES_PER_CONVERSATION) {
            $messages = array_slice($messages, -self::MAX_MESSAGES_PER_CONVERSATION);
        }

        $title = self::title_from_messages($messages);
        $now   = current_time('mysql');

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        $updated = $wpdb->update(
            $table,
            [
                'title'         => $title,
                'updated_at'    => $now,
                'message_count' => count($messages),
                'messages_json' => wp_json_encode($messages),
            ],
            ['id' => $conv_id],
            ['%s', '%s', '%d', '%s'],
            ['%d']
        );

        return $updated !== false;
    }

    /**
     * Permanently delete a conversation. Used by the Reset button.
     *
     * @param int $conv_id
     * @param int $user_id  Must match owner.
     * @return bool
     */
    public static function delete_conversation($conv_id, $user_id) {
        global $wpdb;
        $conv_id = (int) $conv_id;
        $user_id = (int) $user_id;
        if ($conv_id <= 0 || $user_id <= 0) return false;
        $table = $wpdb->prefix . self::TABLE;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        $deleted = $wpdb->delete(
            $table,
            ['id' => $conv_id, 'user_id' => $user_id],
            ['%d', '%d']
        );
        return $deleted > 0;
    }

    /**
     * M6.19.44: delete ALL conversations for a user. Used by the chat
     * trash button so a cleared chat can't be resurrected from an older
     * conversation on the next load. Returns the number of rows removed.
     */
    public static function delete_all_for_user($user_id) {
        global $wpdb;
        $user_id = (int) $user_id;
        if ($user_id <= 0) return 0;
        $table = $wpdb->prefix . self::TABLE;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        $deleted = $wpdb->delete($table, ['user_id' => $user_id], ['%d']);
        return is_numeric($deleted) ? (int) $deleted : 0;
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Auto-generate a conversation title from the first user message.
     * Fallback to "(empty)" if no user messages yet.
     */
    private static function title_from_messages($messages) {
        if (!is_array($messages)) return '';
        foreach ($messages as $m) {
            if (!is_array($m)) continue;
            $role = isset($m['role']) ? (string) $m['role'] : '';
            if ($role !== 'user') continue;
            $content = isset($m['content']) ? (string) $m['content'] : '';
            $content = trim(wp_strip_all_tags($content));
            if ($content === '') continue;
            // Single-line summary, truncated. mb_substr handles multi-byte
            // titles (emoji, non-Latin scripts) without splitting characters.
            $content = preg_replace('/\s+/', ' ', $content);
            if (function_exists('mb_substr')) {
                if (mb_strlen($content) > self::TITLE_MAX_LENGTH) {
                    $content = mb_substr($content, 0, self::TITLE_MAX_LENGTH) . '…';
                }
            } else {
                if (strlen($content) > self::TITLE_MAX_LENGTH) {
                    $content = substr($content, 0, self::TITLE_MAX_LENGTH) . '…';
                }
            }
            return $content;
        }
        return '';
    }

    /**
     * FIFO purge: delete oldest conversations beyond the per-user cap.
     * Called after create_conversation. Cheap (single DELETE).
     */
    private static function purge_old_conversations($user_id) {
        global $wpdb;
        $user_id = (int) $user_id;
        if ($user_id <= 0) return;
        $table = $wpdb->prefix . self::TABLE;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        $count = (int) $wpdb->get_var($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is interpolated, which SQL cannot parameterise; every value is passed through prepare().
            "SELECT COUNT(*) FROM $table WHERE user_id = %d", $user_id
        ));
        if ($count <= self::MAX_CONVERSATIONS_PER_USER) return;

        $excess = $count - self::MAX_CONVERSATIONS_PER_USER;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        $ids = $wpdb->get_col($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is interpolated, which SQL cannot parameterise; every value is passed through prepare().
            "SELECT id FROM $table WHERE user_id = %d ORDER BY updated_at ASC LIMIT %d",
            $user_id, $excess
        ));
        if (empty($ids)) return;

        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        $wpdb->query($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is interpolated, which SQL cannot parameterise; every value is passed through prepare(); placeholder list is built from literal %d/%s tokens, then passed to prepare() with the values.
            "DELETE FROM $table WHERE id IN ($placeholders)",
            ...array_map('intval', $ids)
        ));
    }
}
