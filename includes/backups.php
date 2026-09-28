<?php
/**
 * JOVION AI Assistant — Backups (M3 feature, engine).
 *
 * Per-operation snapshots stored in a custom DB table with FIFO rotation.
 * This plugin snapshots — and restores — settings rows (JSON) before the
 * changes its own tools make. The table is a general store: an add-on may
 * record other kinds of snapshot through the same action and restore them
 * through the `jovion_assistant_restore_snapshot` filter.
 *
 * The engine subscribes to `jovion_assistant_pre_destructive` — fired by each
 * destructive ability before its actual destructive call. Action payload:
 *
 *   [
 *     'op_type'       => 'db_update' | 'db_delete', or an
 *                        op type of an add-on's own,
 *     'target'        => string  (absolute file path, or "table:pk_value")
 *     'before'        => string|array|null  (file bytes, JSON-able row, or
 *                        null when the file/row doesn't exist yet — restore
 *                        of a `null`-before snapshot means "delete it back")
 *     'context'       => string  (free-form description for the list UI)
 *     'payload_kind'  => 'db_row' | 'json' | 'file' or an add-on's own
 *                        kind (optional, default inferred from `before`)
 *   ]
 *
 * Storage: single custom DB table (DB-only, no filesystem snapshot dir).
 * Reasoning: simpler permissions, no risk of web-exposing snapshots through
 * a misconfigured uploads directory, and rotation = one DELETE. Trade-off:
 * very large blobs are slow. Mitigated with gzip and a soft size cap.
 *
 * @package Jovion_Assistant
 * @since   1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class Jovion_Assistant_Backups {

    /**
     * How many snapshots are kept before FIFO rotation starts.
     *
     * A flat, working number: the oldest snapshot rotates out when a new one
     * is taken. The `jovion_assistant_backups_cap` filter in current_cap()
     * can change it, up or down.
     */
    const CAP_DEFAULT = 5;

    /**
     * Snapshots that record what was there but cannot be restored: an update
     * replaces files in place, so rolling one back means reinstalling.
     */
    const RECORD_ONLY_OPS = ['plugin_update', 'theme_update', 'core_update'];

    /** Soft cap on a single snapshot's stored payload (post-gzip). 8 MB. */
    const MAX_PAYLOAD_BYTES = 8 * 1024 * 1024;

    /** Schema version — bump to trigger re-migration via maybe_install(). */
    const SCHEMA_VERSION = '1.0';

    const TABLE      = 'jovion_assistant_snapshots';
    const OPT_SCHEMA = 'jovion_assistant_backups_schema';

    // -------------------------------------------------------------------------
    // Bootstrap
    // -------------------------------------------------------------------------

    /**
     * Wire the action subscriber and lazy-migration hook. Called once from
     * the main plugin bootstrap.
     */
    public static function init() {
        add_action('jovion_assistant_pre_destructive', [__CLASS__, 'on_pre_destructive'], 10, 1);
        add_action('admin_init', [__CLASS__, 'maybe_install_table']);
    }

    /**
     * Run dbDelta if the saved schema version is missing or outdated. Cheap
     * to call on every admin_init — it short-circuits on a single get_option.
     */
    public static function maybe_install_table() {
        if (get_option(self::OPT_SCHEMA) === self::SCHEMA_VERSION) {
            return;
        }
        self::install_table();
        update_option(self::OPT_SCHEMA, self::SCHEMA_VERSION);
    }

    /**
     * Create / upgrade the snapshots table. Safe to call repeatedly (dbDelta
     * is the WP-recommended way to do schema migrations).
     */
    public static function install_table() {
        global $wpdb;
        $table   = $wpdb->prefix . self::TABLE;
        $charset = $wpdb->get_charset_collate();

        // dbDelta is fussy: TWO spaces after PRIMARY KEY, no IF NOT EXISTS,
        // backticks not allowed, key names unique per table.
        $sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            created_at DATETIME NOT NULL,
            site_url VARCHAR(255) NOT NULL DEFAULT '',
            op_type VARCHAR(32) NOT NULL,
            target VARCHAR(512) NOT NULL,
            context TEXT NULL,
            payload_kind VARCHAR(16) NOT NULL DEFAULT 'file',
            payload_gzipped TINYINT(1) NOT NULL DEFAULT 1,
            payload_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
            payload LONGBLOB NULL,
            PRIMARY KEY  (id),
            KEY ja_created_idx (created_at),
            KEY ja_op_idx (op_type)
        ) $charset;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    // -------------------------------------------------------------------------
    // Subscriber: capture pre-destructive state into a snapshot.
    // -------------------------------------------------------------------------

    /**
     * Action handler for `jovion_assistant_pre_destructive`. Failure here
     * MUST NOT prevent the user's destructive op from running — we log and
     * swallow. A failed snapshot is a missed safety net; blocking the op the
     * user explicitly asked for is worse UX.
     */
    public static function on_pre_destructive($op_meta) {
        try {
            self::create_snapshot((array) $op_meta);
        } catch (\Throwable $e) {
            // Don't bubble — the destructive op continues.
            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged -- diagnostic only, and only when the site asked for debugging.
                error_log('[jovion] snapshot failed: ' . $e->getMessage());
            }
        }
    }

    /**
     * Create one snapshot row. Enforces FIFO cap: count, prune to (cap - 1),
     * insert the new row. Atomicity: best-effort; not bulletproof against
     * concurrent destructive ops on the same site, but those are rare.
     *
     * @param array $op_meta See class docblock for expected shape.
     * @return int|false Inserted snapshot id, or false on skip/failure.
     */
    public static function create_snapshot(array $op_meta) {
        global $wpdb;

        $op_type = (string) ($op_meta['op_type'] ?? '');
        $target  = (string) ($op_meta['target']  ?? '');
        $context = (string) ($op_meta['context'] ?? '');
        $before  = $op_meta['before'] ?? null;
        $kind    = (string) ($op_meta['payload_kind'] ?? 'file');

        if ($op_type === '' || $target === '') {
            return false;
        }

        // Encode payload.
        // - `null` (no prior state, e.g. fresh write of a new file): kind='absence',
        //   empty blob. Restore → delete the file/row.
        // - array/object: JSON-encoded, kind='db_row' if originally db_row else 'json'.
        // - string: stored raw.
        // All non-null payloads are gzipped.
        if ($before === null) {
            $kind_final     = 'absence';
            $payload_stored = '';
            $gzipped        = 0;
        } else {
            if (is_array($before) || is_object($before)) {
                $payload_raw = wp_json_encode($before);
                $kind_final  = ($kind === 'file') ? 'json' : $kind;
            } else {
                $payload_raw = (string) $before;
                $kind_final  = $kind;
            }

            if (function_exists('gzencode')) {
                $maybe_gz = @gzencode($payload_raw, 6);
                if ($maybe_gz !== false) {
                    $payload_stored = $maybe_gz;
                    $gzipped = 1;
                } else {
                    $payload_stored = $payload_raw;
                    $gzipped = 0;
                }
            } else {
                $payload_stored = $payload_raw;
                $gzipped = 0;
            }

            // Soft cap: if payload exceeds MAX_PAYLOAD_BYTES, store a
            // 'truncated' marker. Admin sees the entry in the list with a
            // "too large to snapshot" badge, can't restore but knows what
            // ran.
            if (strlen($payload_stored) > self::MAX_PAYLOAD_BYTES) {
                $kind_final     = 'truncated';
                $payload_stored = '';
                $gzipped        = 0;
            }
        }

        // FIFO prune to make room for the new row.
        $cap = self::current_cap();
        self::prune_to_cap($cap - 1);

        $table = $wpdb->prefix . self::TABLE;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it.
        $ok = $wpdb->insert($table, [
            'created_at'      => current_time('mysql'),
            'site_url'        => esc_url_raw(home_url()),
            'op_type'         => $op_type,
            'target'          => $target,
            'context'         => $context,
            'payload_kind'    => $kind_final,
            'payload_gzipped' => $gzipped,
            'payload_bytes'   => strlen($payload_stored),
            'payload'         => $payload_stored,
        ], [
            // One format per column above, in the same order.
            '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s',
        ]);

        if (!$ok) return false;
        $id = (int) $wpdb->insert_id;

        /**
         * A snapshot was captured. M6.30: the activity trail listens so it can
         * attach the id to the row for the tool that is about to run, which is
         * what turns a log line into a one-click Revert. Fired here rather than
         * returned to the caller because the caller is `do_action` — nobody is
         * reading the return value.
         *
         * @param int   $id      Snapshot row id.
         * @param array $op_meta The op that triggered it.
         */
        do_action('jovion_assistant_snapshot_created', $id, $op_meta);

        return $id;
    }

    /**
     * Delete oldest snapshots until $keep rows remain. Used by FIFO rotation
     * and the manual "Clear all" admin button (with $keep=0).
     *
     * @return int Number of rows deleted.
     */
    public static function prune_to_cap(int $keep) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy; table name is interpolated, which SQL cannot parameterise; every value is passed through prepare().
        $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table");
        if ($count <= $keep) return 0;

        $excess = $count - $keep;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        $ids = $wpdb->get_col($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is interpolated, which SQL cannot parameterise; every value is passed through prepare().
            "SELECT id FROM $table ORDER BY created_at ASC, id ASC LIMIT %d",
            $excess
        ));
        if (empty($ids)) return 0;

        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $sql = "DELETE FROM $table WHERE id IN ($placeholders)";
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy; table name is interpolated, which SQL cannot parameterise; every value is passed through prepare().
        return (int) $wpdb->query($wpdb->prepare($sql, ...$ids));
    }

    // -------------------------------------------------------------------------
    // Read API (used by the Backups admin page in pass 2).
    // -------------------------------------------------------------------------

    public static function current_cap(): int {
        $cap = (int) apply_filters('jovion_assistant_backups_cap', self::CAP_DEFAULT);
        // Keep at least one restore point; anything above that is the
        // filter's call, in either direction.
        return max(1, $cap);
    }

    /**
     * List all snapshots, newest first. Excludes the LONGBLOB column to keep
     * the query result lean — large file blobs would be megabytes per row.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function list_snapshots(): array {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the interpolated parts are the table name and a placeholder list built from literal %d tokens; every value goes through prepare(); custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        $rows = $wpdb->get_results(
            "SELECT id, created_at, op_type, target, context, payload_kind,
                    payload_bytes, payload_gzipped
             FROM $table
             ORDER BY created_at DESC, id DESC",
            ARRAY_A
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        return $rows ?: [];
    }

    /**
     * Fetch one snapshot row, including the payload blob.
     */
    public static function get_snapshot(int $id): ?array {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        $row = $wpdb->get_row(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is interpolated, which SQL cannot parameterise; every value is passed through prepare().
            $wpdb->prepare("SELECT * FROM $table WHERE id = %d", $id),
            ARRAY_A
        );
        return $row ?: null;
    }

    /**
     * Decode a snapshot's payload back to its original bytes/string. Returns
     * null when the row is an 'absence' or 'truncated' marker (no payload to
     * restore).
     */
    public static function decode_payload(array $row): ?string {
        $kind = $row['payload_kind'] ?? '';
        if ($kind === 'absence' || $kind === 'truncated') {
            return null;
        }
        $payload = $row['payload'] ?? '';
        if ((int) ($row['payload_gzipped'] ?? 0) === 1 && function_exists('gzdecode')) {
            $decoded = @gzdecode($payload);
            if ($decoded !== false) return $decoded;
        }
        return is_string($payload) ? $payload : null;
    }

    public static function delete_snapshot(int $id): bool {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        return (bool) $wpdb->delete($table, ['id' => $id], ['%d']);
    }

    public static function clear_all(): int {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy; table name is interpolated, which SQL cannot parameterise; every value is passed through prepare().
        return (int) $wpdb->query("DELETE FROM $table");
    }

    // -------------------------------------------------------------------------
    // Restore.
    // -------------------------------------------------------------------------

    /**
     * Restore a snapshot. Behavior depends on op_type:
     *   db_update / db_delete + 'db_row' or 'json'        → restore the row
     *                                                       through the WP API
     *   op types an add-on recorded                        → the add-on's own
     *                                                       restore filter
     *   any 'truncated'                                   → not restorable
     *
     * Returns ['success' => bool, 'message' => string].
     */
    public static function restore(int $id): array {
        $row = self::get_snapshot($id);
        if (!$row) {
            return ['success' => false, 'message' => __('Snapshot not found.', 'jovion-assistant')];
        }

        $op   = $row['op_type'];
        $kind = $row['payload_kind'];

        if ($kind === 'truncated') {
            return [
                'success' => false,
                'message' => __('Snapshot was too large to store; cannot restore.', 'jovion-assistant'),
            ];
        }

        /**
         * Let an add-on restore a snapshot it created.
         *
         * Runs first, so an add-on that records its own shape of snapshot
         * (files, SEO fields, a post with its terms, …) restores it itself.
         * Return ['success' => bool, 'message' => string] to handle it, or
         * null to leave it to this plugin.
         *
         * @param array|null $result null, or the add-on's result.
         * @param array      $row    The snapshot row.
         */
        $result = apply_filters('jovion_assistant_restore_snapshot', null, $row);
        if (is_array($result) && isset($result['success'])) {
            return [
                'success' => (bool) $result['success'],
                'message' => (string) ($result['message'] ?? ''),
            ];
        }

        if (in_array($op, ['db_update', 'db_delete'], true)) {
            return self::restore_db_row($row);
        }

        if (in_array($op, self::RECORD_ONLY_OPS, true)) {
            return [
                'success' => false,
                'message' => __('This snapshot records which version was running before the update. Updates replace files in place, so roll back by reinstalling that version.', 'jovion-assistant'),
            ];
        }

        return [
            'success' => false,
            /* translators: %s: snapshot operation type */
            'message' => sprintf(__('This kind of snapshot (%s) cannot be restored from here.', 'jovion-assistant'), $op),
        ];
    }

    /**
     * Undo everything one action changed, newest restore point first.
     *
     * Order matters: an action that created a post and then wrote SEO fields
     * on it has to have the SEO writes undone before the post is deleted, or
     * they fail against a post that is no longer there. Every restore point
     * is attempted even if an earlier one fails, and the caller is told how
     * many of them worked.
     *
     * @param int[] $ids Snapshot ids in the order they were taken.
     * @return array{success:bool, message:string, restored:int, total:int}
     */
    public static function restore_all(array $ids): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return ['success' => false, 'message' => __('Nothing to restore.', 'jovion-assistant'), 'restored' => 0, 'total' => 0];
        }
        rsort($ids, SORT_NUMERIC);

        if (count($ids) === 1) {
            $one = self::restore($ids[0]);
            $one['restored'] = !empty($one['success']) ? 1 : 0;
            $one['total']    = 1;
            return $one;
        }

        $done = [];
        $failed = [];
        foreach ($ids as $id) {
            $result = self::restore($id);
            $message = trim((string) ($result['message'] ?? ''));
            if (!empty($result['success'])) {
                $done[] = $message;
            } else {
                $failed[] = $message;
            }
        }

        $total = count($ids);
        $ok    = count($done);
        if (!$failed) {
            return [
                'success'  => true,
                'message'  => sprintf(
                    /* translators: 1: number of changes undone, 2: the individual results */
                    _n('Undid %1$d change. %2$s', 'Undid all %1$d changes. %2$s', $total, 'jovion-assistant'),
                    $total,
                    implode(' ', $done)
                ),
                'restored' => $ok,
                'total'    => $total,
            ];
        }

        return [
            'success'  => false,
            'message'  => sprintf(
                /* translators: 1: number undone, 2: total number, 3: the reasons the rest were not */
                __('Undid %1$d of %2$d changes. %3$s', 'jovion-assistant'),
                $ok,
                $total,
                implode(' ', $failed)
            ),
            'restored' => $ok,
            'total'    => $total,
        ];
    }

    /**
     * DB row restore. Target format: "table:pk_value". This plugin restores
     * the settings rows it snapshots itself (wp_options, including the theme
     * switch); anything else was recorded by an add-on, which restores it
     * through the jovion_assistant_restore_snapshot filter first.
     */
    private static function restore_db_row(array $row): array {
        global $wpdb;
        $target = (string) $row['target'];
        $parts  = explode(':', $target, 2);
        if (count($parts) < 2) {
            return ['success' => false, 'message' => __('Malformed DB target.', 'jovion-assistant')];
        }
        $table = $parts[0];

        // Targets are recorded with WordPress's CANONICAL table names —
        // 'wp_posts', 'wp_options' — not this install's prefixed ones. Resolve
        // them against the live prefix here.
        //
        // M6.30.3: without this, restore refused every database snapshot on
        // any site whose prefix is not literally 'wp_' — SiteGround's default,
        // and every security-hardened install. The snapshot was taken, the
        // Activity entry offered Revert, and clicking it returned "Refusing to
        // restore into table outside the WordPress prefix: wp_posts". The
        // safety net existed and could not be used.
        //
        // Resolving rather than storing the prefix is also the more useful
        // shape: a snapshot stays valid if the prefix later changes, and it
        // means the same recorded target is meaningful across a fleet.
        if (strpos($table, $wpdb->prefix) !== 0 && strpos($table, 'wp_') === 0) {
            $table = $wpdb->prefix . substr($table, 3);
        }

        // Allow only $wpdb-prefixed tables to prevent restore from writing
        // into unrelated DBs that share the connection (multisite, etc.).
        if (strpos($table, $wpdb->prefix) !== 0) {
            return [
                'success' => false,
                /* translators: %s: name */
                'message' => sprintf(__('Refusing to restore into table outside the WordPress prefix: %s', 'jovion-assistant'), $table),
            ];
        }

        // "Nothing was there before" rows are only recorded by an add-on,
        // which undoes them itself. Checked before decoding, because
        // decode_payload() returns null for this kind and would otherwise
        // report a misleading "could not be decoded".
        if (($row['payload_kind'] ?? '') === 'absence') {
            return [
                'success' => false,
                'message' => __('This entry was recorded by an add-on that is no longer active, so it cannot be undone here.', 'jovion-assistant'),
            ];
        }

        $json = self::decode_payload($row);
        if ($json === null) {
            return ['success' => false, 'message' => __('Snapshot payload could not be decoded.', 'jovion-assistant')];
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return ['success' => false, 'message' => __('Snapshot payload is not a valid row.', 'jovion-assistant')];
        }

        // Known WordPress tables go through the WordPress API, or at least a
        // keyed UPDATE, so that serialisation, hooks and the object cache are
        // all handled. A raw REPLACE did none of that: an array value (the
        // active_plugins list every plugin snapshot records) was written as
        // NULL — deactivating every plugin on Revert — a partial row wiped the
        // columns it did not carry, and a site with a persistent object cache
        // kept serving the value that had just been undone.
        if ($table === $wpdb->options) {
            return self::restore_option_row($data, (string) $parts[1]);
        }
        // This plugin only ever snapshots settings. Rows in other tables come
        // from an add-on, which restores them through the
        // jovion_assistant_restore_snapshot filter before this point.
        return [
            'success' => false,
            /* translators: %s: database table name */
            'message' => sprintf(__('This snapshot was recorded by an add-on that is no longer active, so JOVION cannot restore %s itself.', 'jovion-assistant'), $table),
        ];
    }

    /**
     * Restore a wp_options snapshot through the Options API.
     *
     * Two shapes are recorded: a row (option_name + option_value, e.g.
     * active_plugins) and the theme switch (stylesheet + template).
     *
     * @param array  $data Snapshot payload.
     * @param string $ref  The part of the target after "wp_options:".
     */
    private static function restore_option_row(array $data, string $ref): array {
        if (isset($data['option_name']) && is_string($data['option_name']) && $data['option_name'] !== '') {
            $name  = $data['option_name'];
            $value = $data['option_value'] ?? '';
            // A value read straight from the table arrives serialised.
            if (is_string($value)) {
                $value = maybe_unserialize($value);
            }
            $autoload = null;
            if (isset($data['autoload'])) {
                $autoload = in_array($data['autoload'], ['yes', 'on', 'auto-on', true, 1, '1'], true);
            }
            // update_option() returns false when the value is already there,
            // which is success; compare the stored value instead.
            update_option($name, $value, $autoload);
            if (get_option($name) != $value) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- a restored array may come back with numeric-string keys; loose comparison is the intended check.
                return [
                    'success' => false,
                    /* translators: %s: option name */
                    'message' => sprintf(__('WordPress did not accept the restored value for %s.', 'jovion-assistant'), $name),
                ];
            }
            return [
                'success' => true,
                /* translators: %s: option name */
                'message' => sprintf(__('Restored the %s setting.', 'jovion-assistant'), $name),
            ];
        }

        if ($ref === 'stylesheet+template' && !empty($data['stylesheet'])) {
            $theme = wp_get_theme((string) $data['stylesheet']);
            if (!$theme->exists()) {
                return [
                    'success' => false,
                    /* translators: %s: theme folder name */
                    'message' => sprintf(__('The previous theme (%s) is no longer installed, so it cannot be switched back to.', 'jovion-assistant'), (string) $data['stylesheet']),
                ];
            }
            switch_theme($theme->get_stylesheet());
            return [
                'success' => true,
                /* translators: %s: theme name */
                'message' => sprintf(__('Switched back to the %s theme.', 'jovion-assistant'), $theme->get('Name')),
            ];
        }

        return ['success' => false, 'message' => __('This settings snapshot does not name the setting it belongs to, so it cannot be restored.', 'jovion-assistant')];
    }

}
