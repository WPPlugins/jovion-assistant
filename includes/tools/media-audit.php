<?php
/**
 * JOVION tool: media-audit
 *
 * Read-only structured inventory of the WordPress media library.
 * Surfaces problems an admin should know about: images missing alt
 * text, oversized files, attachments that nothing references
 * (orphans), duplicate filenames.
 *
 * Architectural intent: pair with seo-inventory and site-health to
 * form a complete "site management dashboard" that maintenance-report
 * composes into one digest.
 *
 * Sections:
 *   - totals         attachment count, total size, breakdown by type
 *   - alt_text       images missing alt text (accessibility + SEO blocker)
 *   - oversized      files larger than threshold (default 500 KB)
 *   - unused         attachments with no post references (orphans)
 *   - duplicates     same filename appearing more than once
 *   - summary        flat sorted item list mirroring site-health's shape
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/media-audit', [
    'label'       => __('Audit media library', 'jovion-assistant'),
    'description' => __('Read-only inventory of the WordPress media library. Reports images missing alt text, oversized files (default >500KB), unused attachments (no post references), and duplicate filenames. Returns a structured report plus a flat severity-sorted item list. USE THIS when the admin asks about media bloat, image accessibility, "what images are slowing my site down", or as part of a maintenance audit. It reports; it changes nothing.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-wordpress',
    'input_schema' => [
        'type'                 => 'object',
        'additionalProperties' => false,
        'properties' => [
            'oversized_threshold_kb' => [
                'type'        => 'integer',
                'minimum'     => 50,
                'maximum'     => 10000,
                'default'     => 500,
                'description' => 'Files larger than this many KB are flagged as oversized. Default 500 KB; raise for image-heavy sites (e.g. photography portfolios) or lower for performance-critical sites.',
            ],
            'limit' => [
                'type'        => 'integer',
                'minimum'     => 10,
                'maximum'     => 5000,
                'default'     => 500,
                'description' => 'Max attachments to inspect. Default 500. Large libraries should run multiple times with progressive limits or use the offset parameter.',
            ],
            'offset' => [
                'type'        => 'integer',
                'minimum'     => 0,
                'default'     => 0,
                'description' => 'Pagination offset for libraries larger than `limit`. Use with `limit` to scan in chunks.',
            ],
            'mime_filter' => [
                'type'        => 'string',
                'description' => 'Optional MIME prefix to scope the audit (e.g. "image" to skip PDFs/videos). Default scans all attachment types.',
            ],
            'sections' => [
                'type'        => 'array',
                'items'       => ['type' => 'string', 'enum' => ['totals', 'alt_text', 'oversized', 'unused', 'duplicates', 'summary']],
                'description' => 'Optional. Restrict to specific sections. Default: all sections.',
            ],
        ],
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'success'      => ['type' => 'boolean'],
            'generated_at' => ['type' => 'string'],
            'scanned'      => ['type' => 'integer'],
            'totals'       => ['type' => 'object'],
            'alt_text'     => ['type' => 'object'],
            'oversized'    => ['type' => 'object'],
            'unused'       => ['type' => 'object'],
            'duplicates'   => ['type' => 'object'],
            'summary'      => ['type' => 'object'],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_MediaAudit', 'run'],
    'permission_callback' => ['Jovion_Assistant_Tools', 'permission_check'],
    'meta' => [
        'show_in_rest' => true,
        'mcp'          => ['public' => true],
        'annotations'  => [
            'readonly'    => true,
            'destructive' => false,
            'idempotent'  => true,
        ],
    ],
]);

class Jovion_Assistant_Tool_MediaAudit {

    // Mirror site-health's severity constants so maintenance-report
    // can merge items from both tools without translation.
    const SEVERITY_INFO     = 0;
    const SEVERITY_WARNING  = 1;
    const SEVERITY_CRITICAL = 2;

    public static function run($input) {
        $threshold_kb = (int) ($input['oversized_threshold_kb'] ?? 500);
        $limit        = max(10, min(5000, (int) ($input['limit'] ?? 500)));
        $offset       = max(0, (int) ($input['offset'] ?? 0));
        $mime_filter  = (string) ($input['mime_filter'] ?? '');

        $requested = isset($input['sections']) && is_array($input['sections'])
            ? array_values(array_unique(array_map('strval', $input['sections'])))
            : ['totals', 'alt_text', 'oversized', 'unused', 'duplicates', 'summary'];

        // Pull the attachment set once and feed each section from it.
        // This avoids 5x repeated DB scans and keeps the audit fast
        // even on libraries of a few thousand items.
        $attachments = self::fetch_attachments($limit, $offset, $mime_filter);

        $items = [];
        $report = [
            'success'      => true,
            'generated_at' => gmdate('c'),
            'scanned'      => count($attachments),
        ];

        if (in_array('totals', $requested, true)) {
            $report['totals'] = self::section_totals($attachments);
        }
        if (in_array('alt_text', $requested, true)) {
            $report['alt_text'] = self::section_alt_text($attachments, $items);
        }
        if (in_array('oversized', $requested, true)) {
            $report['oversized'] = self::section_oversized($attachments, $threshold_kb, $items);
        }
        if (in_array('unused', $requested, true)) {
            $report['unused'] = self::section_unused($attachments, $items);
        }
        if (in_array('duplicates', $requested, true)) {
            $report['duplicates'] = self::section_duplicates($attachments, $items);
        }
        if (in_array('summary', $requested, true)) {
            $report['summary'] = self::section_summary($items);
        }

        return $report;
    }

    // -------------------------------------------------------------------------
    // Fetch attachments once + cache for the rest of the run.
    //
    // Returns an array of normalized attachment rows so subsequent sections
    // can iterate without re-querying. Each row carries enough fields
    // (id, mime, size, filename, alt, parent) to satisfy every section.
    // -------------------------------------------------------------------------

    private static function fetch_attachments(int $limit, int $offset, string $mime_filter): array {
        $args = [
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => $limit,
            'offset'         => $offset,
            // 'ids' is enough — we hydrate per-attachment data ourselves.
            'fields'         => 'ids',
            'orderby'        => 'ID',
            'order'          => 'ASC',
        ];
        if ($mime_filter !== '') {
            // Convert e.g. "image" → "image/*"
            $args['post_mime_type'] = strpos($mime_filter, '/') === false
                ? $mime_filter . '/*'
                : $mime_filter;
        }
        $ids = get_posts($args);
        if (empty($ids)) return [];

        $out = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            $post = get_post($id);
            if (!$post) continue;
            $file_path = get_attached_file($id);
            $file_size = ($file_path && file_exists($file_path)) ? (int) @filesize($file_path) : 0;
            $alt       = (string) get_post_meta($id, '_wp_attachment_image_alt', true);
            $mime      = (string) $post->post_mime_type;
            $filename  = $file_path ? basename($file_path) : '';
            // For unused-detection later we record post_parent; some
            // images set parent explicitly, but most are referenced via
            // post content / featured images / meta — checked elsewhere.
            $out[] = [
                'id'        => $id,
                'mime'      => $mime,
                'is_image'  => strpos($mime, 'image/') === 0,
                'size'      => $file_size,
                'filename'  => $filename,
                'alt'       => $alt,
                'parent'    => (int) $post->post_parent,
                'title'     => (string) $post->post_title,
                'url'       => wp_get_attachment_url($id) ?: '',
            ];
        }
        return $out;
    }

    // -------------------------------------------------------------------------
    // Section: totals
    // -------------------------------------------------------------------------

    private static function section_totals(array $attachments): array {
        $total_size = 0;
        $by_mime    = [];
        foreach ($attachments as $a) {
            $total_size += $a['size'];
            $top = strstr($a['mime'], '/', true) ?: 'other';
            if (!isset($by_mime[$top])) $by_mime[$top] = ['count' => 0, 'size' => 0];
            $by_mime[$top]['count']++;
            $by_mime[$top]['size'] += $a['size'];
        }
        return [
            'count'           => count($attachments),
            'total_bytes'     => $total_size,
            'total_size'      => function_exists('size_format') ? size_format($total_size) : ($total_size . ' bytes'),
            'by_mime'         => $by_mime,
        ];
    }

    // -------------------------------------------------------------------------
    // Section: alt text gaps
    //
    // Only IMAGE attachments count — alt text on PDFs/videos isn't a
    // real accessibility metric. Decorative images technically can have
    // empty alt (alt=""), but at the WordPress level we can't tell
    // decorative-by-design from missing-by-neglect, so we report all
    // empties and let the admin curate.
    // -------------------------------------------------------------------------

    private static function section_alt_text(array $attachments, array &$items): array {
        $missing = [];
        $total_images = 0;
        foreach ($attachments as $a) {
            if (!$a['is_image']) continue;
            $total_images++;
            if (trim($a['alt']) === '') {
                $missing[] = [
                    'id'       => $a['id'],
                    'filename' => $a['filename'],
                    'url'      => $a['url'],
                    'title'    => $a['title'],
                ];
            }
        }
        $count = count($missing);
        if ($count > 0) {
            // Severity scales with proportion of library affected:
            // many missing = bigger accessibility/SEO problem.
            $pct = $total_images > 0 ? ($count / $total_images) : 0;
            $sev = $pct >= 0.5 ? self::SEVERITY_WARNING : self::SEVERITY_INFO;
            $items[] = [
                'severity'   => $sev,
                'category'   => 'media',
                /* translators: %d: number of images */
                'label'      => sprintf(_n('%d image is missing alt text', '%d images are missing alt text', $count, 'jovion-assistant'), $count),
                'suggestion' => __('Alt text is critical for accessibility (screen readers) and SEO (image search ranking). Add it in Media → Library: open each image and fill in "Alternative Text".', 'jovion-assistant'),
            ];
        }
        return [
            'count'         => $count,
            'total_images'  => $total_images,
            'missing'       => $missing,
        ];
    }

    // -------------------------------------------------------------------------
    // Section: oversized files
    //
    // We use the attachment's actual file size on disk (not WP's metadata,
    // which can drift after manual file replacement). Threshold defaults
    // to 500 KB — most properly compressed web images sit well below.
    // -------------------------------------------------------------------------

    private static function section_oversized(array $attachments, int $threshold_kb, array &$items): array {
        $threshold_bytes = $threshold_kb * 1024;
        $hits = [];
        foreach ($attachments as $a) {
            if ($a['size'] < $threshold_bytes) continue;
            $hits[] = [
                'id'         => $a['id'],
                'filename'   => $a['filename'],
                'url'        => $a['url'],
                'size'       => $a['size'],
                'size_human' => function_exists('size_format') ? size_format($a['size']) : ($a['size'] . ' bytes'),
                'mime'       => $a['mime'],
            ];
        }
        // Largest first — that's what admins want to triage.
        usort($hits, function($a, $b) { return (int) $b['size'] - (int) $a['size']; });

        $count = count($hits);
        if ($count > 0) {
            $sev = $count >= 20 ? self::SEVERITY_WARNING : self::SEVERITY_INFO;
            $total_extra = array_sum(array_column($hits, 'size'));
            $items[] = [
                'severity'   => $sev,
                'category'   => 'media',
                /* translators: %1$d: number of files, %2$d: size threshold in KB */
                'label'      => sprintf(_n('%1$d file is over %2$d KB', '%1$d files are over %2$d KB', $count, 'jovion-assistant'), $count, $threshold_kb),
                'suggestion' => sprintf(
                    /* translators: %1$s = total bytes (human-readable), %2$s = threshold */
                    __('%1$s of media is above the %2$s threshold — this slows page load and inflates backups. Compressing or resizing these would meaningfully shrink the library.', 'jovion-assistant'),
                    function_exists('size_format') ? size_format($total_extra) : ($total_extra . ' bytes'),
                    $threshold_kb . ' KB'
                ),
            ];
        }
        return [
            'count'           => $count,
            'threshold_kb'    => $threshold_kb,
            'threshold_bytes' => $threshold_bytes,
            'files'           => $hits,
        ];
    }

    // -------------------------------------------------------------------------
    // Section: unused attachments (orphans)
    //
    // "Unused" means: not the featured image of any post, not referenced
    // in any post's content (by URL or by [gallery] shortcode), not the
    // attachment-parent of any user content. Three checks:
    //
    //   1. _thumbnail_id meta — is this the featured image of any post?
    //   2. post content URL match — does any post's content contain
    //      this attachment's URL?
    //   3. parent post — does the attachment have a post_parent that
    //      still exists?
    //
    // We DON'T match by attachment ID in [gallery ids="..."] shortcodes
    // because that requires parsing shortcode args, which is more work
    // than the value it returns. False positive (admin sees a "used"
    // image in the unused list) is preferable to false negative
    // (deleting an image that's actually in a gallery).
    // -------------------------------------------------------------------------

    private static function section_unused(array $attachments, array &$items): array {
        global $wpdb;
        if (empty($attachments)) {
            return ['count' => 0, 'orphans' => []];
        }

        $ids = array_column($attachments, 'id');
        $urls = array_column($attachments, 'url');

        // 1. Featured-image references — _thumbnail_id meta values.
        $featured_ids = [];
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the interpolated parts are the table name and a placeholder list built from literal %d tokens; every value goes through prepare().
        $sql = $wpdb->prepare(
            "SELECT DISTINCT meta_value FROM {$wpdb->postmeta}
              WHERE meta_key = '_thumbnail_id'
                AND meta_value IN ($placeholders)",
            $ids
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom plugin table; there is no core API for it; row-level admin/audit data that must reflect the current state, not a cached copy; table name is interpolated, which SQL cannot parameterise; every value is passed through prepare().
        $rows = $wpdb->get_col($sql);
        foreach ($rows as $v) $featured_ids[(int) $v] = true;
        // The site icon and the theme's logo are referenced from settings, not
        // from any post — without this they looked unused.
        foreach ([(int) get_option('site_icon'), (int) get_theme_mod('custom_logo')] as $site_asset) {
            if ($site_asset > 0) $featured_ids[$site_asset] = true;
        }

        // 2. Filename references in post content and page-builder data.
        //
        // Read in batches and scanned in PHP. This used to be one
        // GROUP_CONCAT over every post, which MySQL silently cuts off at
        // group_concat_max_len (1024 bytes by default) — so on any real site
        // almost every image looked unused. Each batch only has to look for
        // the filenames not yet found, and the scan stops early once every
        // attachment has been seen somewhere.
        //
        // Matched on the filename's stem, so resized copies count too:
        // content usually embeds photo-1024x768.jpg, not photo.jpg, and big
        // uploads are stored as photo-scaled.jpg. A stem followed by "." or
        // "-" errs towards "in use", which is the safe direction for a list
        // that someone may delete from.
        $pending = [];
        foreach ($attachments as $a) {
            if ($a['filename'] === '') continue;
            $stem = preg_replace('/\.[a-z0-9]+$/i', '', $a['filename']);
            $stem = preg_replace('/-scaled$/i', '', (string) $stem);
            if ($stem !== '') $pending[$a['id']] = $stem;
        }
        $found = [];
        $scan  = static function (array $texts) use (&$pending, &$found): void {
            foreach ($texts as $text) {
                if ($pending === []) return;
                $text = (string) $text;
                if ($text === '') continue;
                foreach ($pending as $id => $stem) {
                    if (stripos($text, $stem . '.') !== false || stripos($text, $stem . '-') !== false) {
                        $found[$id] = true;
                        unset($pending[$id]);
                    }
                }
            }
        };
        $batch = 200;
        for ($offset = 0; $pending !== []; $offset += $batch) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- core posts table read in batches; there is no core API that returns raw content in bulk; must reflect the current state.
            $chunk = $wpdb->get_col($wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only; values go through prepare().
                "SELECT post_content FROM {$wpdb->posts}
                  WHERE post_status IN ('publish', 'draft', 'pending', 'private', 'future')
                    AND post_type NOT IN ('attachment', 'revision')
                  ORDER BY ID ASC LIMIT %d OFFSET %d",
                $batch,
                $offset
            ));
            if (!$chunk) break;
            $scan($chunk);
        }
        // Page builders keep their layouts in post meta, not post_content.
        for ($offset = 0; $pending !== []; $offset += $batch) {
            $sql = $wpdb->prepare(
                "SELECT meta_value FROM {$wpdb->postmeta}
                  WHERE meta_key IN (%s, %s, %s, %s)
                  ORDER BY meta_id ASC LIMIT %d OFFSET %d",
                '_elementor_data',
                '_bricks_page_content_2',
                '_bricks_page_header_2',
                '_bricks_page_footer_2',
                $batch,
                $offset
            );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared above; must reflect the current state.
            $chunk = $wpdb->get_col($sql);
            if (!$chunk) break;
            $scan($chunk);
        }

        // 3. Parent-post references — we already have $a['parent'] per
        // attachment; non-zero means an explicit relationship.

        $orphans = [];
        foreach ($attachments as $a) {
            $is_featured = isset($featured_ids[$a['id']]);
            $has_parent  = $a['parent'] > 0 && get_post($a['parent']) !== null;
            // Matched on the BARE filename (catches URL-without-domain
            // references, CDN-rewritten URLs and serialized builder data).
            $is_in_content = isset($found[$a['id']]);

            if (!$is_featured && !$has_parent && !$is_in_content) {
                $orphans[] = [
                    'id'         => $a['id'],
                    'filename'   => $a['filename'],
                    'url'        => $a['url'],
                    'size'       => $a['size'],
                    'size_human' => function_exists('size_format') ? size_format($a['size']) : ($a['size'] . ' bytes'),
                ];
            }
        }

        $count = count($orphans);
        if ($count > 0) {
            $total_size = array_sum(array_column($orphans, 'size'));
            $sev = $count >= 20 ? self::SEVERITY_WARNING : self::SEVERITY_INFO;
            $items[] = [
                'severity'   => $sev,
                'category'   => 'media',
                /* translators: %d: number of attachments */
                'label'      => sprintf(_n('%d attachment is unused', '%d attachments are unused', $count, 'jovion-assistant'), $count),
                'suggestion' => sprintf(
                    /* translators: %s: total size */
                    __('Unused attachments (%s total) take up media library space and slow backups. Review them in Media → Library before deleting any. Note: attachments referenced only by ID (for example inside [gallery] shortcodes) may show as "unused" here.', 'jovion-assistant'),
                    function_exists('size_format') ? size_format($total_size) : ($total_size . ' bytes')
                ),
            ];
        }
        return [
            'count'   => $count,
            'orphans' => $orphans,
        ];
    }

    // -------------------------------------------------------------------------
    // Section: duplicate filenames
    //
    // Duplicates often happen when admins re-upload the same image
    // (WP auto-renames to img-1.png, img-2.png). Useful to surface but
    // never destructive — we just list them.
    // -------------------------------------------------------------------------

    private static function section_duplicates(array $attachments, array &$items): array {
        $by_basename = [];
        foreach ($attachments as $a) {
            if ($a['filename'] === '') continue;
            // Strip the WP -1/-2/etc suffix that gets appended on
            // re-uploads of the same filename, so "logo.png" and
            // "logo-1.png" group together.
            $base = preg_replace('/-\d+(\.[a-z0-9]+)$/i', '$1', $a['filename']);
            if (!isset($by_basename[$base])) $by_basename[$base] = [];
            $by_basename[$base][] = ['id' => $a['id'], 'filename' => $a['filename'], 'url' => $a['url']];
        }
        $dupes = [];
        foreach ($by_basename as $base => $list) {
            if (count($list) >= 2) {
                $dupes[] = ['basename' => $base, 'instances' => $list];
            }
        }

        $count = count($dupes);
        if ($count > 0) {
            $items[] = [
                'severity'   => self::SEVERITY_INFO,
                'category'   => 'media',
                /* translators: %d: number of file names */
                'label'      => sprintf(_n('%d filename has duplicates', '%d filenames have duplicates', $count, 'jovion-assistant'), $count),
                'suggestion' => __('Duplicates happen on re-uploads (WordPress auto-renames to filename-1.png, filename-2.png). Sometimes intentional (different crops); often accidental. Worth a manual review.', 'jovion-assistant'),
            ];
        }
        return [
            'count'  => $count,
            'groups' => $dupes,
        ];
    }

    // -------------------------------------------------------------------------
    // Section: summary
    //
    // Same shape as site-health::section_summary so maintenance-report
    // can merge both flat item lists without translation.
    // -------------------------------------------------------------------------

    private static function section_summary(array $items): array {
        $max_severity = self::SEVERITY_INFO;
        foreach ($items as $it) {
            if ((int) $it['severity'] > $max_severity) {
                $max_severity = (int) $it['severity'];
            }
        }
        $status = 'green';
        if ($max_severity === self::SEVERITY_CRITICAL)      $status = 'red';
        elseif ($max_severity === self::SEVERITY_WARNING)   $status = 'yellow';

        usort($items, function($a, $b) {
            return (int) $b['severity'] - (int) $a['severity'];
        });

        $sev_map = [
            self::SEVERITY_INFO     => 'info',
            self::SEVERITY_WARNING  => 'warning',
            self::SEVERITY_CRITICAL => 'critical',
        ];
        $items_out = array_map(function($it) use ($sev_map) {
            return [
                'severity'   => $sev_map[(int) $it['severity']] ?? 'info',
                'category'   => (string) $it['category'],
                'label'      => (string) $it['label'],
                'suggestion' => (string) $it['suggestion'],
            ];
        }, $items);

        return [
            'status'         => $status,
            'critical_count' => count(array_filter($items, function($i){ return (int) $i['severity'] === self::SEVERITY_CRITICAL; })),
            'warning_count'  => count(array_filter($items, function($i){ return (int) $i['severity'] === self::SEVERITY_WARNING; })),
            'info_count'     => count(array_filter($items, function($i){ return (int) $i['severity'] === self::SEVERITY_INFO; })),
            'items'          => $items_out,
        ];
    }
}
