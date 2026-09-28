<?php
/**
 * JOVION tool: seo-inventory
 *
 * Read-only structured inventory of post-level SEO gaps. Mirrors the
 * shape of media-audit and site-health so maintenance-report can merge
 * findings from all three without translation.
 *
 * Sections:
 *   - totals           total posts, posts by status, posts by type
 *   - titles           title length out-of-range (too short / too long)
 *   - meta             posts missing meta description (Yoast / RankMath / AIOSEO / TSF / SEOPress detected)
 *   - internal_links   posts with no internal links to other posts
 *   - categories       posts not in any category (or only "Uncategorized")
 *   - broken_images    posts with <img> tags pointing to URLs returning 4xx
 *   - summary          severity-sorted item list mirroring site-health's shape
 *
 * SEO conventions enforced:
 *   - Title sweet spot: 30-65 chars (Google truncates ~60 visible chars)
 *   - Meta description sweet spot: 70-156 chars (Google truncates ~155)
 *   - "Internal links" = <a href> targeting same domain as home_url()
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/seo-inventory', [
    'label'       => __('SEO content inventory', 'jovion-assistant'),
    'description' => __('Read-only inventory of post-level SEO gaps: title length out of range (30-65 chars), missing meta descriptions (Yoast/RankMath/AIOSEO/TSF/SEOPress aware), extended SEO field coverage (custom SEO title, focus keyphrase, canonical, Open Graph / Twitter social title + description), posts with no internal links, posts not in any category. Returns a structured report plus a flat severity-sorted item list. USE THIS when the admin asks "are my posts SEO-friendly?", "what content needs SEO work?", or as part of a maintenance audit. It reports; it changes nothing.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-wordpress',
    'input_schema' => [
        'type'                 => 'object',
        'additionalProperties' => false,
        'properties' => [
            'post_types' => [
                'type'        => 'array',
                'items'       => ['type' => 'string'],
                'description' => 'Post types to inspect. Default ["post", "page"].',
            ],
            'statuses' => [
                'type'        => 'array',
                'items'       => ['type' => 'string'],
                'description' => 'Statuses to include. Default ["publish"]. Drafts/private/pending are usually skipped to avoid noise.',
            ],
            'limit' => [
                'type'        => 'integer',
                'minimum'     => 10,
                'maximum'     => 2000,
                'default'     => 500,
                'description' => 'Max posts to inspect. Default 500. Use limit/offset to paginate larger sites.',
            ],
            'offset' => [
                'type'        => 'integer',
                'minimum'     => 0,
                'default'     => 0,
                'description' => 'Pagination offset.',
            ],
            'check_broken_images' => [
                'type'        => 'boolean',
                'default'     => false,
                'description' => 'When true, HEAD-checks every <img src> in post content. Adds significant time on large sites; default false. Enable when troubleshooting visible image breakage.',
            ],
            'sections' => [
                'type'        => 'array',
                'items'       => ['type' => 'string', 'enum' => ['totals', 'titles', 'meta', 'fields', 'internal_links', 'categories', 'broken_images', 'summary']],
                'description' => 'Optional. Restrict to specific sections. Default: all except broken_images (which is opt-in via check_broken_images).',
            ],
        ],
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'success'      => ['type' => 'boolean'],
            'generated_at' => ['type' => 'string'],
            'scanned'      => ['type' => 'integer'],
            'seo_plugin'   => ['type' => 'string'],
            'totals'       => ['type' => 'object'],
            'titles'       => ['type' => 'object'],
            'meta'         => ['type' => 'object'],
            'fields'       => ['type' => 'object'],
            'internal_links' => ['type' => 'object'],
            'categories'   => ['type' => 'object'],
            'broken_images' => ['type' => 'object'],
            'summary'      => ['type' => 'object'],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_SeoInventory', 'run'],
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

class Jovion_Assistant_Tool_SeoInventory {

    const SEVERITY_INFO     = 0;
    const SEVERITY_WARNING  = 1;
    const SEVERITY_CRITICAL = 2;

    // Title length sweet spot (Google truncates around 60 visible chars,
    // but mobile sometimes shows up to 65). Below 30 is suspicious —
    // probably a placeholder or stub.
    const TITLE_MIN = 30;
    const TITLE_MAX = 65;

    // Meta description sweet spot. Google currently truncates around
    // 155-160 chars (varies by device + query). 70 is the lower bound
    // below which descriptions feel sparse and lose rich-result eligibility.
    const META_MIN = 70;
    const META_MAX = 156;

    public static function run($input) {
        $post_types = isset($input['post_types']) && is_array($input['post_types'])
            ? array_values(array_map('sanitize_key', $input['post_types']))
            : ['post', 'page'];
        $statuses   = isset($input['statuses']) && is_array($input['statuses'])
            ? array_values(array_map('sanitize_key', $input['statuses']))
            : ['publish'];
        $limit      = max(10, min(2000, (int) ($input['limit'] ?? 500)));
        $offset     = max(0, (int) ($input['offset'] ?? 0));
        $check_broken_images = (bool) ($input['check_broken_images'] ?? false);

        $default_sections = ['totals', 'titles', 'meta', 'fields', 'internal_links', 'categories', 'summary'];
        if ($check_broken_images) $default_sections[] = 'broken_images';
        $requested = isset($input['sections']) && is_array($input['sections'])
            ? array_values(array_unique(array_map('strval', $input['sections'])))
            : $default_sections;

        // Detect SEO plugin once — affects how we look for meta description.
        // Delegates to the shared compatibility layer (M6.29.0) so detection
        // logic lives in exactly one place across Free + Pro.
        $seo_plugin = Jovion_Assistant_SEO_Compat::detect();

        // Pull posts once, hydrate per-post computed fields, feed sections.
        $posts = self::fetch_posts($post_types, $statuses, $limit, $offset, $seo_plugin);

        $items = [];
        $report = [
            'success'      => true,
            'generated_at' => gmdate('c'),
            'scanned'      => count($posts),
            'seo_plugin'   => $seo_plugin,
        ];

        if (in_array('totals', $requested, true)) {
            $report['totals'] = self::section_totals($posts);
        }
        if (in_array('titles', $requested, true)) {
            $report['titles'] = self::section_titles($posts, $items);
        }
        if (in_array('meta', $requested, true)) {
            $report['meta'] = self::section_meta($posts, $seo_plugin, $items);
        }
        if (in_array('fields', $requested, true)) {
            $report['fields'] = self::section_fields($posts, $seo_plugin, $items);
        }
        if (in_array('internal_links', $requested, true)) {
            $report['internal_links'] = self::section_internal_links($posts, $items);
        }
        if (in_array('categories', $requested, true)) {
            $report['categories'] = self::section_categories($posts, $items);
        }
        if (in_array('broken_images', $requested, true)) {
            $report['broken_images'] = self::section_broken_images($posts, $items);
        }
        if (in_array('summary', $requested, true)) {
            $report['summary'] = self::section_summary($items);
        }

        return $report;
    }

    // -------------------------------------------------------------------------
    // SEO plugin detection + per-plugin meta storage now live in the shared
    // Jovion_Assistant_SEO_Compat layer (M6.29.0). This tool calls
    // ::detect() and ::get_field() rather than carrying its own copies,
    // which previously drifted from the Pro fixer and mis-read AIOSEO 4.x.
    // -------------------------------------------------------------------------

    // -------------------------------------------------------------------------
    // Fetch posts once. Hydrate with the computed fields each section needs:
    // title, content, char counts, meta description (from detected plugin),
    // categories, and a flag set the sections inspect.
    // -------------------------------------------------------------------------

    private static function fetch_posts(array $post_types, array $statuses, int $limit, int $offset, string $seo_plugin): array {
        $args = [
            'post_type'      => $post_types,
            'post_status'    => $statuses,
            'posts_per_page' => $limit,
            'offset'         => $offset,
            'fields'         => 'ids',
            'orderby'        => 'ID',
            'order'          => 'ASC',
        ];
        $ids = get_posts($args);
        if (empty($ids)) return [];

        $out = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            $p = get_post($id);
            if (!$p) continue;

            $title       = (string) $p->post_title;
            $content     = (string) $p->post_content;
            $excerpt     = (string) $p->post_excerpt;
            // Read via the shared compat layer (M6.29.0). For AIOSEO this
            // now routes through its Post model instead of the legacy
            // post_meta key, so the description is read correctly on
            // AIOSEO 4.x. Other plugins are unchanged.
            $meta_desc   = Jovion_Assistant_SEO_Compat::get_field($id, 'meta_description', $seo_plugin);
            // Fall back to manual excerpt if no plugin-managed description.
            // Excerpt is a reasonable proxy: many themes use it in meta tags.
            if ($meta_desc === '') $meta_desc = $excerpt;

            $categories = ($p->post_type === 'post')
                ? wp_get_post_categories($id, ['fields' => 'names'])
                : [];

            $out[] = [
                'id'             => $id,
                'type'           => (string) $p->post_type,
                'status'         => (string) $p->post_status,
                'title'          => $title,
                'title_length'   => mb_strlen($title),
                'content'        => $content,
                'meta_desc'      => $meta_desc,
                'meta_length'    => mb_strlen($meta_desc),
                'categories'     => is_array($categories) ? $categories : [],
                'edit_link'      => (string) get_edit_post_link($id, 'raw'),
                'permalink'      => (string) get_permalink($p),
            ];
        }
        return $out;
    }

    // -------------------------------------------------------------------------
    // Section: totals
    // -------------------------------------------------------------------------

    private static function section_totals(array $posts): array {
        $by_type = [];
        $by_status = [];
        foreach ($posts as $p) {
            $by_type[$p['type']]     = ($by_type[$p['type']]     ?? 0) + 1;
            $by_status[$p['status']] = ($by_status[$p['status']] ?? 0) + 1;
        }
        return [
            'count'     => count($posts),
            'by_type'   => $by_type,
            'by_status' => $by_status,
        ];
    }

    // -------------------------------------------------------------------------
    // Section: titles out of range
    //
    // Both extremes are useful to know about:
    //   - too short (<30) often = placeholder, "Untitled", or stub
    //   - too long (>65) = Google truncates with "..." in SERPs
    // -------------------------------------------------------------------------

    private static function section_titles(array $posts, array &$items): array {
        $too_short = [];
        $too_long  = [];
        foreach ($posts as $p) {
            if ($p['title_length'] === 0) {
                // Empty title — distinct issue, count as too_short.
                $too_short[] = ['id' => $p['id'], 'title' => '(empty)', 'length' => 0, 'edit_link' => $p['edit_link']];
                continue;
            }
            if ($p['title_length'] < self::TITLE_MIN) {
                $too_short[] = ['id' => $p['id'], 'title' => $p['title'], 'length' => $p['title_length'], 'edit_link' => $p['edit_link']];
            } elseif ($p['title_length'] > self::TITLE_MAX) {
                $too_long[] = ['id' => $p['id'], 'title' => $p['title'], 'length' => $p['title_length'], 'edit_link' => $p['edit_link']];
            }
        }
        $count_short = count($too_short);
        $count_long  = count($too_long);

        if ($count_short > 0) {
            $items[] = [
                'severity'   => self::SEVERITY_INFO,
                'category'   => 'seo',
                /* translators: %1$d: number of posts */
                'label'      => sprintf(_n('%1$d post has a short title (under %2$d chars)', '%1$d posts have short titles (under %2$d chars)', $count_short, 'jovion-assistant'), $count_short, self::TITLE_MIN),
                'suggestion' => __('Short titles lose context in SERPs and may indicate placeholder content. Expanding them to 30-65 characters in the post editor usually helps.', 'jovion-assistant'),
            ];
        }
        if ($count_long > 0) {
            $items[] = [
                'severity'   => self::SEVERITY_INFO,
                'category'   => 'seo',
                /* translators: %1$d: number of posts */
                'label'      => sprintf(_n('%1$d post has a long title (over %2$d chars)', '%1$d posts have long titles (over %2$d chars)', $count_long, 'jovion-assistant'), $count_long, self::TITLE_MAX),
                'suggestion' => __('Google truncates titles around 60 characters in SERPs. Shorter titles also fit better in social-share cards. Trim them in the post editor.', 'jovion-assistant'),
            ];
        }
        return [
            'too_short_count' => $count_short,
            'too_long_count'  => $count_long,
            'min_chars'       => self::TITLE_MIN,
            'max_chars'       => self::TITLE_MAX,
            'too_short'       => $too_short,
            'too_long'        => $too_long,
        ];
    }

    // -------------------------------------------------------------------------
    // Section: meta description gaps
    //
    // Three cases:
    //   - empty: no meta description AND no excerpt — most actionable
    //   - too short: <70 chars — works but loses richness
    //   - too long: >156 chars — Google truncates
    //
    // We only flag "missing" (empty), not too-short/too-long, to keep
    // the noise level reasonable. Length issues are reported in the
    // structured data but don't add severity items.
    // -------------------------------------------------------------------------

    private static function section_meta(array $posts, string $seo_plugin, array &$items): array {
        $missing  = [];
        $short    = [];
        $long     = [];
        foreach ($posts as $p) {
            if ($p['meta_length'] === 0) {
                $missing[] = [
                    'id'        => $p['id'],
                    'title'     => $p['title'],
                    'edit_link' => $p['edit_link'],
                ];
            } elseif ($p['meta_length'] < self::META_MIN) {
                $short[] = ['id' => $p['id'], 'title' => $p['title'], 'length' => $p['meta_length'], 'edit_link' => $p['edit_link']];
            } elseif ($p['meta_length'] > self::META_MAX) {
                $long[]  = ['id' => $p['id'], 'title' => $p['title'], 'length' => $p['meta_length'], 'edit_link' => $p['edit_link']];
            }
        }
        $count_missing = count($missing);
        if ($count_missing > 0) {
            $sev = $count_missing >= 10 ? self::SEVERITY_WARNING : self::SEVERITY_INFO;
            $items[] = [
                'severity'   => $sev,
                'category'   => 'seo',
                /* translators: %d: number of posts */
                'label'      => sprintf(_n('%d post is missing a meta description', '%d posts are missing a meta description', $count_missing, 'jovion-assistant'), $count_missing),
                'suggestion' => $seo_plugin === 'none'
                    ? __('No SEO plugin detected, so meta descriptions fall back to manual excerpts. Posts without an excerpt get auto-generated descriptions from content (often poor quality). Adding an excerpt to each post, or installing an SEO plugin, gives you explicit control.', 'jovion-assistant')
                    : sprintf(
                        /* translators: %s = SEO plugin label */
                        __('Add them in the %s field on each post.', 'jovion-assistant'),
                        self::seo_plugin_label($seo_plugin)
                    ),
            ];
        }
        return [
            'plugin'         => $seo_plugin,
            'missing_count'  => $count_missing,
            'short_count'    => count($short),
            'long_count'     => count($long),
            'min_chars'      => self::META_MIN,
            'max_chars'      => self::META_MAX,
            'missing'        => $missing,
            'short'          => $short,
            'long'           => $long,
        ];
    }

    // -------------------------------------------------------------------------
    // Section: extended SEO field coverage (M6.29.1 — overhaul phase 2)
    //
    // Beyond the meta description, modern SEO plugins store an SEO title,
    // focus keyphrase, canonical, and OG/Twitter social title + description.
    // This section audits which of those the active plugin supports and how
    // many posts are missing each — surfacing the gaps that the Pro
    // set-seo-fields tool can then fill. Read-only; the WRITE side is Pro.
    //
    // Reads go through the shared compat layer (AIOSEO uses its model, which
    // is per-request cached, so this stays one model-load per post even
    // though several fields are pulled).
    //
    // Skipped entirely when no SEO plugin is active — without one there's
    // nowhere to store these fields, so reporting them as "missing" would be
    // noise. The meta-description excerpt fallback already covers that case.
    // -------------------------------------------------------------------------

    private static function section_fields(array $posts, string $seo_plugin, array &$items): array {
        if ($seo_plugin === 'none' || !class_exists('Jovion_Assistant_SEO_Compat')) {
            return [
                'plugin'    => $seo_plugin,
                'supported' => [],
                'note'      => __('No SEO plugin active — extended SEO fields have no storage. Install Yoast, Rank Math, AIOSEO, The SEO Framework, or SEOPress to use SEO titles, focus keyphrases, and social metadata.', 'jovion-assistant'),
            ];
        }

        // We audit these fields when the active plugin supports them. The
        // meta_description gap is already reported by section_meta, so we
        // don't double-count it here.
        $audit = ['seo_title', 'focus_keyphrase', 'canonical', 'og_title', 'og_description', 'twitter_title', 'twitter_description', 'og_image'];
        $supported_all = Jovion_Assistant_SEO_Compat::supported_fields($seo_plugin);
        $supported = array_values(array_intersect($audit, $supported_all));

        $coverage = [];
        foreach ($supported as $f) {
            $coverage[$f] = ['set' => 0, 'empty' => 0, 'missing_count' => 0, 'missing_sample' => []];
        }
        $social_auditable = in_array('og_title', $supported, true) && in_array('og_description', $supported, true);
        $social_missing = 0;
        $noindex_posts = [];
        $nofollow_count = 0;

        foreach ($posts as $p) {
            $id = (int) $p['id'];
            $vals = [];
            foreach ($supported as $f) {
                $val = Jovion_Assistant_SEO_Compat::get_field($id, $f, $seo_plugin);
                $vals[$f] = trim((string) $val);
                $is_set = $vals[$f] !== '';
                // A featured image renders as og:image on every supported
                // plugin, so don't flag og_image as missing when one exists.
                if ($f === 'og_image' && !$is_set && (int) get_post_thumbnail_id($id) > 0) {
                    $is_set = true;
                }
                if ($is_set) {
                    $coverage[$f]['set']++;
                } else {
                    $coverage[$f]['empty']++;
                    $coverage[$f]['missing_count']++;
                    if (count($coverage[$f]['missing_sample']) < 50) {
                        $coverage[$f]['missing_sample'][] = [
                            'id'        => $id,
                            'title'     => $p['title'],
                            'edit_link' => $p['edit_link'],
                        ];
                    }
                }
            }
            // A post counts as "missing social" only when BOTH og_title and
            // og_description are empty (a partial set still renders something).
            if ($social_auditable && $vals['og_title'] === '' && $vals['og_description'] === '') {
                $social_missing++;
            }
            // Robots audit: catch pages hidden from search (often accidental).
            $robots = Jovion_Assistant_SEO_Compat::get_robots($id, $seo_plugin);
            if ($robots['noindex'] === 'noindex') {
                if (count($noindex_posts) < 100) {
                    $noindex_posts[] = ['id' => $id, 'title' => $p['title'], 'edit_link' => $p['edit_link']];
                }
            }
            if ($robots['nofollow'] === 'nofollow') {
                $nofollow_count++;
            }
        }

        // Push a small number of actionable summary items rather than one per
        // field, to keep the maintenance report readable. We surface the SEO
        // title gap, the focus-keyphrase gap, and a combined social (OG) gap.
        $scanned = count($posts);
        if (isset($coverage['seo_title']) && $coverage['seo_title']['missing_count'] > 0) {
            $n = $coverage['seo_title']['missing_count'];
            $items[] = [
                'severity'   => self::SEVERITY_INFO,
                'category'   => 'seo',
                /* translators: %d: number of posts */
                'label'      => sprintf(_n('%d post has no custom SEO title', '%d posts have no custom SEO title', $n, 'jovion-assistant'), $n),
                'suggestion' => __('A custom SEO title lets you optimise the SERP headline independently of the post title. Set one in your SEO plugin\'s panel on the post, aiming for ~50-60 characters.', 'jovion-assistant'),
            ];
        }
        if (isset($coverage['focus_keyphrase']) && $coverage['focus_keyphrase']['missing_count'] > 0) {
            $n = $coverage['focus_keyphrase']['missing_count'];
            $items[] = [
                'severity'   => self::SEVERITY_INFO,
                'category'   => 'seo',
                /* translators: %d: number of posts */
                'label'      => sprintf(_n('%d post has no focus keyphrase', '%d posts have no focus keyphrase', $n, 'jovion-assistant'), $n),
                'suggestion' => __('Setting a focus keyphrase turns on your SEO plugin\'s on-page content analysis. Set one per post in your SEO plugin\'s panel.', 'jovion-assistant'),
            ];
        }
        // Combined social gap (computed in the loop above).
        if ($social_auditable) {
            if ($social_missing > 0) {
                $items[] = [
                    'severity'   => self::SEVERITY_INFO,
                    'category'   => 'seo',
                    /* translators: %d: number of posts */
                    'label'      => sprintf(_n('%d post has no Open Graph social title/description', '%d posts have no Open Graph social title/description', $social_missing, 'jovion-assistant'), $social_missing),
                    'suggestion' => __('Open Graph tags control how links look when shared on Facebook, LinkedIn, and Slack. Many plugins fall back to the SEO title/description, but a tailored social title/description improves click-through. Set them in your SEO plugin\'s social settings on each post.', 'jovion-assistant'),
                ];
            }
            $coverage['_social_fully_missing'] = $social_missing;
        }

        // Posts that would share on social with NO image at all (no custom OG
        // image and no featured image). The featured-image fallback is already
        // credited in the coverage loop, so this count is genuinely imageless.
        if (isset($coverage['og_image']) && $coverage['og_image']['missing_count'] > 0) {
            $n = $coverage['og_image']['missing_count'];
            // Tailor the guidance to whether turnkey auto-pinning can actually
            // help. It only works when the site has a brand image at/above the
            // OG minimum; a too-small logo/icon is silently rejected by social
            // platforms, so promising an auto-fix there would be misleading.
            $brand = Jovion_Assistant_SEO_Compat::resolve_brand_image_status();
            if ($brand['status'] === 'too_small') {
                $asset = ($brand['source'] === 'icon') ? __('Site Icon', 'jovion-assistant') : __('site logo', 'jovion-assistant');
                $suggestion = sprintf(
                    /* translators: %1$s: image field name, %2$d: count, %3$d: count */
                    __('Links to these posts show no preview image when shared. Your %1$s is only %2$d×%3$d — below the ~200×200 minimum social platforms require, so it would not render as a preview. Upload a larger %1$s (ideally 1200×630) under Appearance → Customize, or add a featured image to each post.', 'jovion-assistant'),
                    $asset,
                    (int) $brand['width'],
                    (int) $brand['height']
                );
            } elseif ($brand['status'] === 'none') {
                $suggestion = __('Links to these posts show no preview image when shared. Add a featured image to each post, or set a social image in your SEO plugin\'s panel on the post.', 'jovion-assistant');
            } else {
                $suggestion = __('Links to these posts show no preview image when shared. Add a featured image, or set a social image in your SEO plugin\'s panel on each post.', 'jovion-assistant');
            }
            $items[] = [
                'severity'   => self::SEVERITY_INFO,
                'category'   => 'seo',
                /* translators: %d: number of posts */
                'label'      => sprintf(_n('%d post would share on social with no image', '%d posts would share on social with no image', $n, 'jovion-assistant'), $n),
                'suggestion' => $suggestion,
            ];
        }

        // Robots audit: noindexed posts are hidden from search. Often this is
        // intentional (thank-you pages, etc.), so this is informational — but
        // a published post that's accidentally noindexed is a real traffic
        // leak, so it's worth surfacing for review.
        if (!empty($noindex_posts)) {
            $n = count($noindex_posts);
            $items[] = [
                'severity'   => self::SEVERITY_WARNING,
                'category'   => 'seo',
                /* translators: %d: number of posts */
                'label'      => sprintf(_n('%d post is set to noindex (hidden from search)', '%d posts are set to noindex (hidden from search)', $n, 'jovion-assistant'), $n),
                'suggestion' => __('These pages are excluded from Google and other search engines. If that\'s intentional (e.g. thank-you or checkout pages), no action is needed. If any published post here should rank, set it back to index in your SEO plugin\'s panel on that post.', 'jovion-assistant'),
            ];
        }

        return [
            'plugin'    => $seo_plugin,
            'scanned'   => $scanned,
            'supported' => $supported,
            'coverage'  => $coverage,
            'robots'    => [
                'noindex_count'  => count($noindex_posts),
                'noindex_sample' => $noindex_posts,
                'nofollow_count' => $nofollow_count,
            ],
        ];
    }

    // -------------------------------------------------------------------------
    // Section: internal-link gaps
    //
    // Posts with NO internal links to other content on the same domain
    // are isolated nodes in the site's link graph — bad for SEO and
    // user navigation. We don't currently distinguish "links to home
    // page" from "links to other posts" — both count as internal here.
    // -------------------------------------------------------------------------

    private static function section_internal_links(array $posts, array &$items): array {
        $home = home_url();
        $home_host = wp_parse_url($home, PHP_URL_HOST) ?: '';
        $isolated = [];

        foreach ($posts as $p) {
            $internal = 0;
            // Cheap regex extract of <a href="..."> — content can be huge,
            // so use a simple pattern instead of loading DOMDocument.
            if (preg_match_all('/<a\s[^>]*href=[\'"]([^\'"]+)[\'"]/i', $p['content'], $matches)) {
                foreach ($matches[1] as $href) {
                    if ($href === '' || $href === '#') continue;
                    // Relative URLs (start with /) count as internal.
                    if (strpos($href, '/') === 0 && strpos($href, '//') !== 0) {
                        $internal++;
                        continue;
                    }
                    $host = wp_parse_url($href, PHP_URL_HOST);
                    if ($host && $home_host && stripos($host, $home_host) !== false) {
                        $internal++;
                    }
                }
            }
            if ($internal === 0 && trim($p['content']) !== '') {
                $isolated[] = [
                    'id'        => $p['id'],
                    'title'     => $p['title'],
                    'type'      => $p['type'],
                    'edit_link' => $p['edit_link'],
                ];
            }
        }
        $count = count($isolated);
        if ($count > 0) {
            $sev = $count >= 10 ? self::SEVERITY_INFO : self::SEVERITY_INFO;
            $items[] = [
                'severity'   => $sev,
                'category'   => 'seo',
                /* translators: %d: number of posts */
                'label'      => sprintf(_n('%d post has no internal links', '%d posts have no internal links', $count, 'jovion-assistant'), $count),
                'suggestion' => __('Internal links help search engines understand site structure and keep visitors engaged. Adding 1-3 links per post to related content is a worthwhile editorial pass.', 'jovion-assistant'),
            ];
        }
        return [
            'count'    => $count,
            'isolated' => $isolated,
        ];
    }

    // -------------------------------------------------------------------------
    // Section: category gaps
    //
    // Post types other than 'post' often don't use the default category
    // taxonomy, so we only check posts. "Uncategorized" or empty list
    // both count as gaps.
    // -------------------------------------------------------------------------

    private static function section_categories(array $posts, array &$items): array {
        $uncategorized = [];
        foreach ($posts as $p) {
            if ($p['type'] !== 'post') continue;
            $cats = $p['categories'];
            $has_real = false;
            foreach ($cats as $c) {
                if (strtolower(trim($c)) !== 'uncategorized' && trim($c) !== '') {
                    $has_real = true;
                    break;
                }
            }
            if (!$has_real) {
                $uncategorized[] = [
                    'id'        => $p['id'],
                    'title'     => $p['title'],
                    'edit_link' => $p['edit_link'],
                ];
            }
        }
        $count = count($uncategorized);
        if ($count > 0) {
            $items[] = [
                'severity'   => self::SEVERITY_INFO,
                'category'   => 'seo',
                /* translators: %d: number of posts */
                'label'      => sprintf(_n('%d post is uncategorized', '%d posts are uncategorized', $count, 'jovion-assistant'), $count),
                'suggestion' => __('Posts without categories (or only in "Uncategorized") miss out on archive-page SEO and visitor navigation. Assign meaningful categories in the post editor.', 'jovion-assistant'),
            ];
        }
        return [
            'count'         => $count,
            'uncategorized' => $uncategorized,
        ];
    }

    // -------------------------------------------------------------------------
    // Section: broken images (opt-in, slow)
    //
    // HEAD-checks every <img src> in post content. Skipped by default
    // because on a 500-post site with 10 images each, that's 5,000 HTTP
    // requests — minutes to complete. Admin opts in via check_broken_images.
    //
    // We cache per-URL results within this single run so repeated images
    // across posts only get one check.
    // -------------------------------------------------------------------------

    private static function section_broken_images(array $posts, array &$items): array {
        $cache = [];   // url => [ok, code]
        $broken = [];
        $checked_urls = 0;

        foreach ($posts as $p) {
            if (!preg_match_all('/<img\s[^>]*src=[\'"]([^\'"]+)[\'"]/i', $p['content'], $m)) continue;
            $post_broken = [];
            foreach ($m[1] as $src) {
                if ($src === '' || strpos($src, 'data:') === 0) continue;
                // Resolve relative URLs against home_url() for HEAD checking.
                if (strpos($src, '//') === 0) $src = 'https:' . $src;
                elseif (strpos($src, '/') === 0) $src = home_url($src);

                // M6.29.24: only http(s), with TLS verified. These URLs come
                // out of post content, so a third party may have chosen them.
                $scheme = strtolower((string) wp_parse_url($src, PHP_URL_SCHEME));
                if ($scheme !== 'http' && $scheme !== 'https') continue;

                if (!isset($cache[$src])) {
                    // Addresses from post content could point anywhere, including
                    // private network ranges; the safe variant refuses those,
                    // and redirects into them, while still allowing this
                    // site's own host.
                    $resp = wp_safe_remote_head($src, ['timeout' => 5, 'redirection' => 2]);
                    $code = is_wp_error($resp) ? 0 : (int) wp_remote_retrieve_response_code($resp);
                    $cache[$src] = ['ok' => ($code >= 200 && $code < 400), 'code' => $code];
                    $checked_urls++;
                }
                if (!$cache[$src]['ok']) {
                    $post_broken[] = ['url' => $src, 'code' => $cache[$src]['code']];
                }
            }
            if (!empty($post_broken)) {
                $broken[] = [
                    'id'        => $p['id'],
                    'title'     => $p['title'],
                    'edit_link' => $p['edit_link'],
                    'broken'    => $post_broken,
                ];
            }
        }
        $count_posts = count($broken);
        if ($count_posts > 0) {
            $sev = $count_posts >= 5 ? self::SEVERITY_WARNING : self::SEVERITY_INFO;
            $items[] = [
                'severity'   => $sev,
                'category'   => 'seo',
                /* translators: %d: number of posts */
                'label'      => sprintf(_n('%d post has broken images', '%d posts have broken images', $count_posts, 'jovion-assistant'), $count_posts),
                'suggestion' => __('Broken images hurt user experience and signal a stale site to search crawlers. Each post in the list has its broken URLs identified — re-upload or remove the references.', 'jovion-assistant'),
            ];
        }
        return [
            'count_posts'      => $count_posts,
            'checked_urls'     => $checked_urls,
            'unique_urls'      => count($cache),
            'posts_with_broken' => $broken,
        ];
    }

    // -------------------------------------------------------------------------
    // Section: summary (same shape as site-health + media-audit)
    // -------------------------------------------------------------------------

    private static function section_summary(array $items): array {
        $max_severity = self::SEVERITY_INFO;
        foreach ($items as $it) {
            if ((int) $it['severity'] > $max_severity) $max_severity = (int) $it['severity'];
        }
        $status = 'green';
        if ($max_severity === self::SEVERITY_CRITICAL)    $status = 'red';
        elseif ($max_severity === self::SEVERITY_WARNING) $status = 'yellow';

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

    private static function seo_plugin_label(string $id): string {
        return Jovion_Assistant_SEO_Compat::label($id);
    }
}
