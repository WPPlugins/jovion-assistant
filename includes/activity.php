<?php
/**
 * JOVION activity trail — one record of everything JOVION has done.
 *
 * WHAT PROBLEM THIS SOLVES
 *     "What did it do to my site, and can I undo it" is the question behind
 *     most worried emails about an AI with write access. JOVION already keeps
 *     snapshots and can already restore them (Jovion_Assistant_Backups), but
 *     that machinery is close to invisible: there is nowhere that says an
 *     action happened, so there is nowhere the Revert button can live.
 *
 * TWO PRODUCERS, ONE WRITER
 *     Every tool JOVION runs passes through exactly one of two places:
 *
 *       chat / copilot / outbound MCP proxy
 *           → Jovion_Assistant_Agent_Loop::execute_ability()
 *       inbound MCP server (Claude Desktop, Cursor, Zed, …)
 *           → the REST layer, hooked by an add-on
 *
 *     Before M6.30 only the first wrote anything, and it wrote a single
 *     overwritten option for the panel's LAST ACTION row. A remote agent could
 *     rewrite the site and nothing on screen would move. Both paths now write
 *     here.
 *
 * WHY A TABLE AND NOT AN OPTION
 *     A trail is a list, and options are a single row read into memory on
 *     every request. Autoloading a growing log would be a site-wide tax paid
 *     by every page load, including the front end.
 *
 * PHP 7.4-safe.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

final class Jovion_Assistant_Activity {

    const TABLE      = 'jovion_assistant_activity';
    const OPT_SCHEMA = 'jovion_assistant_activity_schema';
    const SCHEMA_VERSION = '1.2';

    const CRON_HOOK = 'jovion_assistant_activity_prune';

    /** Longest arg string kept verbatim; longer values are cut with a marker. */
    const ARG_STR_MAX = 500;

    /** Hard ceiling on the encoded args blob. */
    const ARGS_MAX_BYTES = 4096;

    /**
     * Argument keys whose VALUES never reach the table. Matched
     * case-insensitively as a substring, so 'openai_api_key' and 'authToken'
     * are both caught.
     */
    const SECRET_KEY_PATTERN = '/(key|token|secret|password|passwd|auth|nonce|credential)/i';

    /**
     * How much of the trail is kept.
     *
     * A bound is needed for a table that grows on every operation; these are
     * the numbers every install gets.
     *
     * The filter can change either bound, up or down (a site that must
     * keep less history for privacy can shorten it). Values are clamped
     * only to stay sane: at least 100 rows and 1 day.
     */
    const RETAIN_ROWS = 2000;
    const RETAIN_DAYS = 30;

    private static function caps(): array {
        $caps = (array) apply_filters('jovion_assistant_activity_retention', [
            'rows' => self::RETAIN_ROWS,
            'days' => self::RETAIN_DAYS,
        ]);

        return [
            'rows' => max(100, (int) ($caps['rows'] ?? self::RETAIN_ROWS)),
            'days' => max(1,   (int) ($caps['days'] ?? self::RETAIN_DAYS)),
        ];
    }

    // ---------------------------------------------------------------------
    // Bootstrap
    // ---------------------------------------------------------------------

    public static function init(): void {
        add_action('admin_init', [__CLASS__, 'maybe_install_table']);
        // Every write is gated on the stored schema version matching, so
        // until the upgrade runs there is no trail at all — and no Revert.
        // wp-admin alone is not enough: chat and remote clients arrive over
        // REST and would go unrecorded until someone happened to open an
        // admin page. The check itself is one cached option read.
        add_action('rest_api_init', [__CLASS__, 'maybe_install_table']);
        add_action('jovion_assistant_snapshot_created', [__CLASS__, 'attach_snapshot'], 10, 1);

        add_action(self::CRON_HOOK, [__CLASS__, 'prune']);
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK);
        }
    }

    public static function maybe_install_table(): void {
        // Autoloaded, so this check costs no query on the requests that run
        // it. Installs from before that stored it unautoloaded; switch those
        // over once (the alloptions lookup is already in memory).
        if (get_option(self::OPT_SCHEMA) === self::SCHEMA_VERSION) {
            if (!array_key_exists(self::OPT_SCHEMA, wp_load_alloptions())) {
                wp_set_option_autoload(self::OPT_SCHEMA, true);
            }
            return;
        }
        self::install_table();
        update_option(self::OPT_SCHEMA, self::SCHEMA_VERSION, true);
    }

    public static function install_table(): void {
        global $wpdb;
        $table   = $wpdb->prefix . self::TABLE;
        $charset = $wpdb->get_charset_collate();

        // dbDelta is fussy: TWO spaces after PRIMARY KEY, no IF NOT EXISTS,
        // no backticks, key names unique per table.
        $sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ts DATETIME NOT NULL,
            actor VARCHAR(20) NOT NULL DEFAULT 'chat',
            actor_label VARCHAR(60) NOT NULL DEFAULT '',
            ability VARCHAR(120) NOT NULL,
            args LONGTEXT NULL,
            status VARCHAR(12) NOT NULL DEFAULT 'ok',
            summary VARCHAR(255) NOT NULL DEFAULT '',
            snapshot_id BIGINT UNSIGNED NULL,
            snapshot_ids TEXT NULL,
            duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
            error TEXT NULL,
            ticket VARCHAR(12) NULL,
            result LONGTEXT NULL,
            PRIMARY KEY  (id),
            KEY ja_act_ts_idx (ts),
            KEY ja_act_ability_idx (ability),
            KEY ja_act_status_idx (status),
            KEY ja_act_ticket_idx (ticket)
        ) $charset;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    /**
     * A "$seconds ago" timestamp on the SAME clock the rows are written with.
     *
     * `ts` is written by current_time('mysql'), which is site-local. Building
     * a cutoff from gmdate(time()) would be UTC, and every comparison would
     * then be wrong by the site's offset — pruning too much east of UTC and
     * too little west of it, and running any time-based expiry hours early or
     * late. wp_date() renders the site's local wall clock for a real Unix
     * timestamp, whatever PHP's own timezone is.
     */
    public static function cutoff(int $seconds): string {
        return wp_date('Y-m-d H:i:s', time() - $seconds);
    }

    /** Is the table actually there? Guards every read and write. */
    public static function ready(): bool {
        return get_option(self::OPT_SCHEMA) === self::SCHEMA_VERSION;
    }

    // ---------------------------------------------------------------------
    // Redaction
    // ---------------------------------------------------------------------

    /**
     * Strip secrets and bulk out of a tool's arguments.
     *
     * Applied at the WRITER, never at the reader. There must be no path by
     * which an unredacted argument reaches the table: a provider key pasted
     * into a settings tool, or a large body of code passed to a tool, would
     * otherwise sit in a table that admins read and support tickets quote.
     *
     * Redaction is by KEY, not by value-sniffing, because a value that looks
     * harmless today ("sk-test") is still a credential.
     */
    public static function redact($value, int $depth = 0) {
        if ($depth > 6) return '[deep]';

        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                if (is_string($k) && preg_match(self::SECRET_KEY_PATTERN, $k)) {
                    $out[$k] = '[redacted]';
                    continue;
                }
                $out[$k] = self::redact($v, $depth + 1);
            }
            return $out;
        }

        if (is_object($value)) {
            return self::redact(get_object_vars($value), $depth + 1);
        }

        if (is_string($value) && strlen($value) > self::ARG_STR_MAX) {
            return substr($value, 0, self::ARG_STR_MAX) . '… [' . strlen($value) . ' bytes]';
        }

        return $value;
    }

    /** Redact, encode, and hard-cap the args blob. */
    public static function encode_args(array $args): string {
        $json = wp_json_encode(self::redact($args));
        if (!is_string($json)) return '';
        if (strlen($json) > self::ARGS_MAX_BYTES) {
            return substr($json, 0, self::ARGS_MAX_BYTES) . '…';
        }
        return $json;
    }

    // ---------------------------------------------------------------------
    // Write API
    // ---------------------------------------------------------------------

    /**
     * The id of the row currently being written, so a snapshot fired mid-run
     * knows which row to attach itself to. A tool runs to completion before
     * the next one starts, so a single slot is enough.
     *
     * @var int|null
     */
    private static $open_id = null;

    /** @var float Start time of the open row, for duration_ms. */
    private static $open_started = 0.0;

    /**
     * Record that a tool is about to run. Returns the row id, or 0 if the
     * trail is unavailable — callers must treat 0 as "no record" and carry on.
     * Logging must never be able to stop a tool the user asked for.
     *
     * @param array $ctx { ability, args, actor, actor_label, summary }
     */
    public static function open(array $ctx): int {
        if (!self::ready()) return 0;

        $ability = (string) ($ctx['ability'] ?? '');
        if ($ability === '') return 0;

        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it.
        $ok = $wpdb->insert(self::table(), [
            'ts'          => current_time('mysql'),
            'actor'       => substr((string) ($ctx['actor'] ?? 'chat'), 0, 20),
            'actor_label' => substr((string) ($ctx['actor_label'] ?? self::current_user_label()), 0, 60),
            'ability'     => substr($ability, 0, 120),
            'args'        => self::encode_args((array) ($ctx['args'] ?? [])),
            'status'      => 'ok',
            'summary'     => substr((string) ($ctx['summary'] ?? ''), 0, 255),
            'duration_ms' => 0,
        ], ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d']);

        if (!$ok) return 0;

        self::$open_id      = (int) $wpdb->insert_id;
        self::$open_started = microtime(true);
        return self::$open_id;
    }

    /**
     * Take ownership of an existing row for the rest of this request, as if
     * open() had just created it.
     *
     * Used when a run recorded earlier executes in a later request. Without
     * this, two things break — close() has no start time and reports no
     * duration, and attach_snapshot() has no open row, so the action never
     * gets its Revert button. The row exists and the snapshot exists; nothing
     * connects them.
     *
     * @since 1.0.0
     */
    public static function adopt(int $id): void {
        if ($id <= 0 || !self::ready()) return;
        self::$open_id      = $id;
        self::$open_started = microtime(true);
    }

    /**
     * Close the row opened above with the outcome.
     *
     * @param array $out { success (bool), error (string) }
     */
    public static function close(int $id, array $out): void {
        if ($id <= 0 || !self::ready()) return;

        $ok    = !empty($out['success']);
        $error = (string) ($out['error'] ?? '');

        // A row adopted from elsewhere was opened by another request, so there
        // is no start time to measure from. Reporting the seconds since the
        // epoch as a duration would be worse than reporting none.
        $duration = self::$open_started > 0.0
            ? (int) round((microtime(true) - self::$open_started) * 1000)
            : 0;

        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        $wpdb->update(self::table(), [
            'status'      => $ok ? 'ok' : 'fail',
            'error'       => $ok ? null : substr($error, 0, 1000),
            'duration_ms' => $duration,
        ], ['id' => $id], ['%s', '%s', '%d'], ['%d']);

        if (self::$open_id === $id) {
            self::$open_id      = null;
            self::$open_started = 0.0;
        }

        // Every 50th row, opportunistically. The daily cron is the real
        // sweeper; this keeps a busy site from running away between runs.
        if ($id % 50 === 0) self::prune();
    }

    /**
     * A snapshot was just captured — attach it to the row currently running,
     * which is by definition the tool that triggered it.
     */
    public static function attach_snapshot($snapshot_id): void {
        if (!self::$open_id || !self::ready()) return;
        $snapshot_id = (int) $snapshot_id;
        if ($snapshot_id <= 0) return;

        global $wpdb;
        // One action can take several restore points: a post's own row, a
        // category it created, each SEO field it changed. Keeping only the
        // last one (which is what this did until 1.0.8) meant Revert undid
        // whichever happened to be recorded last — on an update that also
        // set SEO fields, one SEO field instead of the post. Keep them all,
        // in the order they were taken; `snapshot_id` stays the first one, so
        // it still identifies the row for code that reads a single id.
        $ids = self::snapshot_ids(self::$open_id);
        if (in_array($snapshot_id, $ids, true)) return;
        $ids[] = $snapshot_id;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        $written = $wpdb->update(
            self::table(),
            [
                'snapshot_id'  => $ids[0],
                'snapshot_ids' => implode(',', $ids),
            ],
            ['id' => self::$open_id],
            ['%d', '%s'],
            ['%d']
        );
        if ($written === false) {
            // The new column arrives with the schema upgrade, which runs in
            // wp-admin; an MCP or cron action in between still gets a restore
            // point, the way it did before.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
            $wpdb->update(self::table(), ['snapshot_id' => $snapshot_id], ['id' => self::$open_id], ['%d'], ['%d']);
        }
    }

    /**
     * Every restore point one action took, oldest first.
     *
     * Rows written before 1.0.9 have only `snapshot_id`; they read back as a
     * list of one, so nothing special is needed to revert them.
     *
     * @return int[]
     */
    public static function snapshot_ids(int $row_id): array {
        if ($row_id <= 0 || !self::ready()) return [];
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        $row = $wpdb->get_row($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is interpolated, which SQL cannot parameterise; every value is passed through prepare().
            'SELECT snapshot_id, snapshot_ids FROM ' . self::table() . ' WHERE id = %d',
            $row_id
        ), ARRAY_A);
        return $row ? self::ids_from_row($row) : [];
    }

    /** @return int[] oldest first, no duplicates. */
    private static function ids_from_row(array $row): array {
        $ids = [];
        foreach (explode(',', (string) ($row['snapshot_ids'] ?? '')) as $id) {
            $id = (int) trim($id);
            if ($id > 0 && !in_array($id, $ids, true)) $ids[] = $id;
        }
        if (!$ids && !empty($row['snapshot_id'])) {
            $ids[] = (int) $row['snapshot_id'];
        }
        return $ids;
    }

    /**
     * Keep only the restore points that are still there.
     *
     * The snapshot store is capped and rotates, so an entry from last month
     * usually points at snapshots that have since been pruned. Leaving the
     * ids in place offered a Revert button that could only ever answer
     * "Snapshot not found" — a promise the page could not keep. Rows whose
     * restore points have all gone say so instead.
     *
     * One query for the whole page, not one per row.
     *
     * @param array[] $rows Shaped rows.
     * @return array[]
     */
    private static function drop_expired_snapshots(array $rows): array {
        $wanted = [];
        foreach ($rows as $row) {
            foreach ($row['snapshot_ids'] as $id) $wanted[$id] = true;
        }
        if (!$wanted) return $rows;

        $live        = [];
        $record_only = [];
        if (class_exists('Jovion_Assistant_Backups')) {
            global $wpdb;
            // Cast to integers here: neither a table name nor an IN list can
            // be parameterised, and these ids come from our own table anyway.
            $ids   = implode(',', array_map('intval', array_keys($wanted)));
            $table = $wpdb->prefix . Jovion_Assistant_Backups::TABLE;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy; table name and id list are built from integers above.
            $found = $wpdb->get_results("SELECT id, op_type FROM {$table} WHERE id IN ({$ids})", ARRAY_A);
            foreach ((array) $found as $f) $live[(int) $f['id']] = (string) $f['op_type'];
            // An update's record says which version was running; it cannot be
            // replayed, so it never earns a Revert button.
            $record_only = Jovion_Assistant_Backups::RECORD_ONLY_OPS;
        }

        foreach ($rows as &$row) {
            $had = $row['snapshot_ids'];
            $record = false;
            $row['snapshot_ids'] = array_values(array_filter($had, static function ($id) use ($live, $record_only, &$record) {
                if (!isset($live[$id])) return false;
                if (in_array($live[$id], $record_only, true)) { $record = true; return false; }
                return true;
            }));
            $row['snapshot_record_only'] = ($record && !$row['snapshot_ids']);
            $row['snapshot_expired'] = ($had && !$row['snapshot_ids'] && !$record);
            if (!$row['snapshot_ids']) {
                $row['snapshot_id'] = 0;
            } elseif (!in_array($row['snapshot_id'], $row['snapshot_ids'], true)) {
                $row['snapshot_id'] = $row['snapshot_ids'][0];
            }
        }
        unset($row);

        return $rows;
    }

    private static function current_user_label(): string {
        $u = function_exists('wp_get_current_user') ? wp_get_current_user() : null;
        return ($u && !empty($u->display_name)) ? (string) $u->display_name : '';
    }

    // ---------------------------------------------------------------------
    // Read API
    // ---------------------------------------------------------------------

    /**
     * Most recent rows first.
     *
     * @return array[] Display-ready rows.
     */
    public static function recent(int $offset = 0, int $limit = 50): array {
        if (!self::ready()) return [];
        global $wpdb;

        $limit  = max(1, min(200, $limit));
        $offset = max(0, $offset);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        $rows = $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is interpolated, which SQL cannot parameterise; every value is passed through prepare().
            'SELECT * FROM ' . self::table() . ' ORDER BY id DESC LIMIT %d OFFSET %d',
            $limit,
            $offset
        ), ARRAY_A);

        if (!is_array($rows)) return [];
        return self::drop_expired_snapshots(array_map([__CLASS__, 'shape'], $rows));
    }

    public static function count_all(): int {
        if (!self::ready()) return 0;
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy; table name is interpolated, which SQL cannot parameterise; every value is passed through prepare().
        return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::table());
    }

    /** One row, normalised for display. */
    public static function shape(array $r): array {
        $ability = (string) ($r['ability'] ?? '');
        $short   = preg_replace('#^[^/]+/#', '', $ability);
        $ts      = (string) ($r['ts'] ?? '');

        return [
            'id'          => (int) ($r['id'] ?? 0),
            'ts'          => $ts,
            'ago'         => self::ago($ts),
            'actor'       => (string) ($r['actor'] ?? 'chat'),
            'actor_label' => (string) ($r['actor_label'] ?? ''),
            'ability'     => $ability,
            'label'       => ucfirst(str_replace('-', ' ', (string) $short)),
            'summary'     => (string) ($r['summary'] ?? ''),
            'status'      => (string) ($r['status'] ?? 'ok'),
            'ok'          => ($r['status'] ?? 'ok') === 'ok',
            'error'       => (string) ($r['error'] ?? ''),
            'duration_ms' => (int) ($r['duration_ms'] ?? 0),
            'snapshot_id' => !empty($r['snapshot_id']) ? (int) $r['snapshot_id'] : 0,
            'snapshot_ids' => self::ids_from_row($r),
            // Set by drop_expired_snapshots(); true once the restore points
            // this entry took have rotated out of the snapshot store.
            'snapshot_expired' => false,
            'ticket'      => (string) ($r['ticket'] ?? ''),
            'args'        => (string) ($r['args'] ?? ''),
        ];
    }

    /** "4 minutes ago", using WP's own translation of the interval. */
    private static function ago(string $mysql_ts): string {
        if ($mysql_ts === '') return '';
        // `ts` is site-local (current_time('mysql')); convert it to a real
        // Unix timestamp before comparing with time().
        $then = (int) get_gmt_from_date($mysql_ts, 'U');
        if (!$then) return '';
        $now = time();
        if ($then > $now) return __('just now', 'jovion-assistant');
        /* translators: %s: human-readable time difference, e.g. "4 mins" */
        return sprintf(__('%s ago', 'jovion-assistant'), human_time_diff((int) $then, $now));
    }

    // ---------------------------------------------------------------------
    // Retention
    // ---------------------------------------------------------------------

    /**
     * Trim to the row and age caps. Returns rows deleted.
     */
    public static function prune(): int {
        if (!self::ready()) return 0;
        global $wpdb;

        $caps    = self::caps();
        $table   = self::table();
        $deleted = 0;

        $cutoff = self::cutoff($caps['days'] * DAY_IN_SECONDS);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
        $deleted += (int) $wpdb->query($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is interpolated, which SQL cannot parameterise; every value is passed through prepare().
            "DELETE FROM $table WHERE ts < %s",
            $cutoff
        ));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy; table name is interpolated, which SQL cannot parameterise; every value is passed through prepare().
        $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table");
        if ($count > $caps['rows']) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
            $ids = $wpdb->get_col($wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is interpolated, which SQL cannot parameterise; every value is passed through prepare().
                "SELECT id FROM $table ORDER BY id ASC LIMIT %d",
                $count - $caps['rows']
            ));
            if (!empty($ids)) {
                $placeholders = implode(',', array_fill(0, count($ids), '%d'));
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy.
                $deleted += (int) $wpdb->query(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is interpolated, which SQL cannot parameterise; every value is passed through prepare(); placeholder list is built from literal %d/%s tokens, then passed to prepare() with the values.
                    $wpdb->prepare("DELETE FROM $table WHERE id IN ($placeholders)", ...$ids)
                );
            }
        }

        return $deleted;
    }

    /** Wipe the trail. Used by the admin "Clear" button and uninstall. */
    public static function clear_all(): int {
        if (!self::ready()) return 0;
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy; table name is interpolated, which SQL cannot parameterise; every value is passed through prepare().
        return (int) $wpdb->query('DELETE FROM ' . self::table());
    }
}
