<?php
/**
 * JOVION shared SEO-plugin compatibility layer.
 *
 * Single source of truth for talking to the five SEO plugins JOVION
 * supports: Yoast SEO, Rank Math, All in One SEO (AIOSEO), The SEO
 * Framework (TSF), and SEOPress. Before this class existed, every SEO
 * tool carried its own private copy of detect_seo_plugin() +
 * meta_description_key(). Those copies drifted and — worse — wrote
 * AIOSEO meta to the legacy post_meta key `_aioseo_description`, which
 * AIOSEO 4.x no longer reads (4.0 moved per-post SEO data into the
 * custom `{prefix}aioseo_posts` table). On a modern AIOSEO site the
 * write silently vanished from the UI and the rendered <meta> tag.
 *
 * This layer fixes that and centralises everything:
 *
 *   - ONE detection routine, shared by Free + Pro.
 *   - A NORMALISED field vocabulary JOVION uses internally, decoupled
 *     from each plugin's storage key. Tools ask for `meta_description`;
 *     the layer knows it's `_yoast_wpseo_metadesc` under Yoast, the
 *     `description` column under AIOSEO, etc.
 *   - AIOSEO reads route through AIOSEO's own Post model
 *     (\AIOSEO\Plugin\Common\Models\Post) rather than raw SQL, so we
 *     respect its JSON columns, cache invalidation, and any future
 *     schema change. The other four plugins read/write plain post_meta,
 *     which is exactly what they themselves read at render time.
 *
 * SCOPE (v1 — the foundation):
 *   Supported fields are TEXT only:
 *     seo_title, meta_description, focus_keyphrase, canonical,
 *     og_title, og_description, twitter_title, twitter_description
 *   Deliberately NOT in v1 (each gets a verified follow-up phase):
 *     - og_image / twitter_image  (per-plugin image-ID + image-type
 *       quirks: Yoast wants an attachment ID, AIOSEO needs *_image_type
 *       set to 'custom_image', etc. — easy to get subtly wrong)
 *     - robots_noindex / robots_nofollow  (a WRONG value here actively
 *       deindexes a page — the cost of a mistake is real SEO harm, so
 *       it does not ship until verified against each live plugin)
 *
 * CONFIDENCE + CORRECTABILITY:
 *   The per-plugin key maps below are JOVION's best current knowledge.
 *   Yoast / Rank Math / SEOPress / TSF expose stable, public, long-lived
 *   post_meta keys. Even so, every map is filterable in ONE place via
 *   `jovion_seo_compat_field_map` so a single staging finding can correct
 *   a key for every tool at once, with no code edit.
 *
 * READ-ONLY IN THIS PLUGIN. Every tool here only inspects SEO data, so
 * this class only reads it. Writers (set_field, set_many, set_robots and
 * the per-plugin savers) belong to the add-on that offers editing — JOVION
 * Pro ships them in Jovion_Assistant_Pro_SEO_Compat, which extends this
 * class. The storage maps are protected so that subclass writes exactly
 * where these readers read.
 *
 * @since 1.0.0  (SEO compatibility overhaul, phase 1)
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

if (!class_exists('Jovion_Assistant_SEO_Compat')) :

class Jovion_Assistant_SEO_Compat {

    /**
     * Canonical internal field vocabulary. Tools reference these names;
     * they never reference a plugin's storage key directly.
     */
    const FIELDS = [
        'seo_title',
        'meta_description',
        'focus_keyphrase',
        'canonical',
        'og_title',
        'og_description',
        'twitter_title',
        'twitter_description',
        // Social images (M6.29.2 (overhaul phase 4)). Value is a media-library
        // ATTACHMENT ID (not a URL). Each plugin needs the URL + (often) the
        // id + a type/use flag, so these route through dedicated handlers
        // rather than the simple meta-key map.
        'og_image',
        'twitter_image',
    ];

    /** Fields whose value is an attachment ID rather than free text. */
    const IMAGE_FIELDS = ['og_image', 'twitter_image'];

    /** Memoised detection result for the current request. */
    private static $detected = null;

    // -------------------------------------------------------------------------
    // Detection
    // -------------------------------------------------------------------------

    /**
     * Detect the active SEO plugin. Returns one of:
     *   'yoast' | 'rankmath' | 'aioseo' | 'tsf' | 'seopress' | 'none'
     *
     * Checks active plugin file paths first (fast + unambiguous), then
     * falls back to option-key heuristics to catch forks / renamed
     * directories / dev installs. Memoised per request.
     *
     * Order matters only when two plugins are somehow active at once,
     * which is itself a misconfiguration; first match wins, matching the
     * order the old duplicated copies used so behaviour is unchanged.
     */
    public static function detect() {
        if (self::$detected !== null) {
            return self::$detected;
        }
        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        // M6.29.8: the third clause of each branch used to key on
        // get_option(...), but deactivating an SEO plugin leaves its options
        // in the DB. On a site that previously ran another SEO plugin,
        // get_option('rank_math_modules') (etc.) stays truthy, so detect()
        // could return the dormant plugin and writes would land in the WRONG
        // plugin's storage (confirmed live on staging: Rank Math off + AIOSEO
        // on still detected 'rankmath'). The loaded-code signals below are
        // true only when the plugin is actually running this request, and
        // they also catch network-active installs where is_plugin_active()
        // returns false but the code is loaded.
        $result = 'none';
        if (is_plugin_active('wordpress-seo/wp-seo.php')
            || is_plugin_active('wordpress-seo-premium/wp-seo-premium.php')
            || defined('WPSEO_VERSION')) {
            $result = 'yoast';
        } elseif (is_plugin_active('seo-by-rank-math/rank-math.php')
            || is_plugin_active('seo-by-rank-math-pro/rank-math-pro.php')
            || defined('RANK_MATH_VERSION')) {
            $result = 'rankmath';
        } elseif (is_plugin_active('all-in-one-seo-pack/all_in_one_seo_pack.php')
            || is_plugin_active('all-in-one-seo-pack-pro/all_in_one_seo_pack.php')
            || function_exists('aioseo')) {
            $result = 'aioseo';
        } elseif (is_plugin_active('autodescription/autodescription.php')) {
            $result = 'tsf';
        } elseif (is_plugin_active('wp-seopress/seopress.php')
            || is_plugin_active('wp-seopress-pro/seopress-pro.php')) {
            $result = 'seopress';
        }

        /**
         * Allow overriding detection (e.g. a site running a fork, or a
         * test harness forcing a plugin). Return one of the known ids.
         */
        $result = apply_filters('jovion_seo_compat_detect', $result);

        self::$detected = $result;
        return $result;
    }

    /** Human label for a plugin id. */
    public static function label($id) {
        $labels = [
            'yoast'    => 'Yoast SEO',
            'rankmath' => 'Rank Math',
            'aioseo'   => 'All in One SEO',
            'tsf'      => 'The SEO Framework',
            'seopress' => 'SEOPress',
            'none'     => 'No SEO plugin',
        ];
        return isset($labels[$id]) ? $labels[$id] : (string) $id;
    }

    // -------------------------------------------------------------------------
    // Field <-> storage maps
    // -------------------------------------------------------------------------

    /**
     * post_meta key map for the four meta-based plugins. AIOSEO is NOT
     * here — it routes through its model (see below). Returns
     * field => meta_key for the given plugin, or [] if unknown.
     *
     * A field that is absent from a plugin's map is "unsupported" for
     * that plugin (e.g. TSF has no focus-keyphrase concept by design).
     */
    protected static function meta_map($plugin) {
        $map = [];
        switch ($plugin) {
            case 'yoast':
                $map = [
                    'seo_title'           => '_yoast_wpseo_title',
                    'meta_description'    => '_yoast_wpseo_metadesc',
                    'focus_keyphrase'     => '_yoast_wpseo_focuskw',
                    'canonical'           => '_yoast_wpseo_canonical',
                    'og_title'            => '_yoast_wpseo_opengraph-title',
                    'og_description'      => '_yoast_wpseo_opengraph-description',
                    'twitter_title'       => '_yoast_wpseo_twitter-title',
                    'twitter_description' => '_yoast_wpseo_twitter-description',
                ];
                break;
            case 'rankmath':
                $map = [
                    'seo_title'           => 'rank_math_title',
                    'meta_description'    => 'rank_math_description',
                    'focus_keyphrase'     => 'rank_math_focus_keyword',
                    'canonical'           => 'rank_math_canonical_url',
                    'og_title'            => 'rank_math_facebook_title',
                    'og_description'      => 'rank_math_facebook_description',
                    'twitter_title'       => 'rank_math_twitter_title',
                    'twitter_description' => 'rank_math_twitter_description',
                ];
                break;
            case 'seopress':
                $map = [
                    'seo_title'           => '_seopress_titles_title',
                    'meta_description'    => '_seopress_titles_desc',
                    'focus_keyphrase'     => '_seopress_analysis_target_kw',
                    'canonical'           => '_seopress_robots_canonical',
                    'og_title'            => '_seopress_social_fb_title',
                    'og_description'      => '_seopress_social_fb_desc',
                    'twitter_title'       => '_seopress_social_twitter_title',
                    'twitter_description' => '_seopress_social_twitter_desc',
                ];
                break;
            case 'tsf':
                // The SEO Framework is keyword-free by design — no focus
                // keyphrase field exists. Each setting is its own post_meta
                // key, which TSF reads directly when building <meta> output.
                $map = [
                    'seo_title'           => '_genesis_title',
                    'meta_description'    => '_genesis_description',
                    'canonical'           => '_genesis_canonical_uri',
                    'og_title'            => '_open_graph_title',
                    'og_description'      => '_open_graph_description',
                    'twitter_title'       => '_twitter_title',
                    'twitter_description' => '_twitter_description',
                ];
                break;
        }

        /**
         * One-place correction hook. A staging finding ("Rank Math reads
         * X not Y") corrects every tool at once with zero code edits:
         *
         *   add_filter('jovion_seo_compat_field_map', function($map, $plugin){
         *       if ($plugin === 'rankmath') $map['canonical'] = 'rank_math_canonical_url';
         *       return $map;
         *   }, 10, 2);
         */
        return apply_filters('jovion_seo_compat_field_map', $map, $plugin);
    }

    /**
     * AIOSEO field => model-property map. AIOSEO stores per-post SEO data
     * as columns on its Post model (backed by {prefix}aioseo_posts).
     * focus_keyphrase is handled specially (lives inside the JSON
     * `keyphrases` column), so it's intentionally absent here.
     */
    protected static function aioseo_props() {
        return apply_filters('jovion_seo_compat_aioseo_props', [
            'seo_title'           => 'title',
            'meta_description'    => 'description',
            'canonical'           => 'canonical_url',
            'og_title'            => 'og_title',
            'og_description'      => 'og_description',
            'twitter_title'       => 'twitter_title',
            'twitter_description' => 'twitter_description',
        ]);
    }

    /**
     * Which normalised fields are supported for a given plugin. Useful
     * for tools that want to enumerate what they can touch, and for the
     * inventory reader to avoid reporting "missing" on a field the active
     * plugin can't store.
     */
    public static function supported_fields($plugin = '') {
        if ($plugin === '') $plugin = self::detect();
        if ($plugin === 'aioseo') {
            return array_merge(array_keys(self::aioseo_props()), ['focus_keyphrase', 'og_image', 'twitter_image']);
        }
        if ($plugin === 'none') {
            // Best-effort: only the description maps to a native field
            // (the excerpt). seo_title is readable (post_title) but we
            // don't let tools overwrite post_title via the SEO layer.
            // Social images have no storage without an SEO plugin (the
            // theme derives og:image from the featured image).
            return ['meta_description'];
        }
        // The four meta-based plugins all support social images too.
        return array_merge(array_keys(self::meta_map($plugin)), ['og_image', 'twitter_image']);
    }

    /**
     * A human/debug descriptor of WHERE a field is stored for the active
     * plugin — e.g. '_yoast_wpseo_metadesc', 'aioseo:description',
     * 'post_excerpt'. Tools surface this so the admin (and the agent) can
     * see what was actually touched. Never used to perform the read/write
     * itself; that always goes through get_field/set_field.
     */
    public static function storage_descriptor($field, $plugin = '') {
        if ($plugin === '') $plugin = self::detect();
        if (in_array($field, self::IMAGE_FIELDS, true)) {
            return self::social_image_descriptor($field, $plugin);
        }
        if ($plugin === 'aioseo') {
            if ($field === 'focus_keyphrase') return 'aioseo:keyphrases.focus';
            $props = self::aioseo_props();
            return isset($props[$field]) ? ('aioseo:' . $props[$field]) : '';
        }
        if ($plugin === 'none') {
            if ($field === 'meta_description') return 'post_excerpt';
            if ($field === 'seo_title') return 'post_title';
            return '';
        }
        $map = self::meta_map($plugin);
        return isset($map[$field]) ? $map[$field] : '';
    }

    // -------------------------------------------------------------------------
    // Read
    // -------------------------------------------------------------------------

    /**
     * Read one normalised SEO field for a post. Returns a string ('' when
     * empty/unset). Unknown field or unsupported-for-plugin returns ''.
     * For image fields, returns the attachment ID as a string ('' if none).
     *
     * @param int    $post_id
     * @param string $field   one of self::FIELDS
     * @param string $plugin  optional; auto-detected when ''
     * @return string
     */
    public static function get_field($post_id, $field, $plugin = '') {
        $post_id = (int) $post_id;
        if ($post_id < 1) return '';
        if ($plugin === '') $plugin = self::detect();

        if (in_array($field, self::IMAGE_FIELDS, true)) {
            return (string) self::social_image_get($post_id, $field, $plugin);
        }

        if ($plugin === 'aioseo') {
            return self::aioseo_get($post_id, $field);
        }

        if ($plugin === 'none') {
            if ($field === 'meta_description') {
                $p = get_post($post_id);
                return $p ? (string) $p->post_excerpt : '';
            }
            if ($field === 'seo_title') {
                $p = get_post($post_id);
                return $p ? (string) $p->post_title : '';
            }
            return '';
        }

        $map = self::meta_map($plugin);
        if (!isset($map[$field])) return '';
        return (string) get_post_meta($post_id, $map[$field], true);
    }

    // -------------------------------------------------------------------------
    // AIOSEO model bridge
    //
    // AIOSEO 4.x exposes \AIOSEO\Plugin\Common\Models\Post. Post::getPost($id)
    // returns the model (a blank, unsaved one if the post has no AIOSEO row
    // yet); readers take the property off it. Everything is guarded: if the
    // class/method shape differs on some AIOSEO build, reads return ''.
    // -------------------------------------------------------------------------

    /** @return object|null AIOSEO Post model, or null if unavailable. */
    protected static function aioseo_model($post_id) {
        $post_id = (int) $post_id;
        // Per-request memo: the inventory reader pulls several fields per
        // post, and write tools read-then-write the same post. Caching the
        // model avoids reloading it once per field. The cached instance is
        // the same object mutated + saved by the setters, so reads stay
        // consistent with writes within a request.
        static $cache = [];
        if (array_key_exists($post_id, $cache)) {
            return $cache[$post_id];
        }
        $model = null;
        if (function_exists('aioseo')) {
            $cls = '\AIOSEO\Plugin\Common\Models\Post';
            if (class_exists($cls) && method_exists($cls, 'getPost')) {
                try {
                    $m = call_user_func([$cls, 'getPost'], $post_id);
                    $model = is_object($m) ? $m : null;
                } catch (\Throwable $e) {
                    $model = null;
                }
            }
        }
        $cache[$post_id] = $model;
        return $model;
    }

    private static function aioseo_get($post_id, $field) {
        $model = self::aioseo_model($post_id);
        if (!$model) return '';

        if ($field === 'focus_keyphrase') {
            return self::aioseo_read_focus_keyphrase($model);
        }

        $props = self::aioseo_props();
        if (!isset($props[$field])) return '';
        $prop = $props[$field];
        $val = isset($model->$prop) ? $model->$prop : '';
        // AIOSEO stores the literal user string here; null means "use the
        // global default", which for our purposes is an empty override.
        return ($val === null) ? '' : (string) $val;
    }

    /**
     * AIOSEO keeps keyphrases in a JSON column shaped like:
     *   { "focus": { "keyphrase": "...", ... }, "additional": [ ... ] }
     * It may surface on the model as a decoded object or a JSON string
     * depending on version, so we handle both.
     */
    private static function aioseo_read_focus_keyphrase($model) {
        if (!isset($model->keyphrases) || $model->keyphrases === null || $model->keyphrases === '') {
            return '';
        }
        $kp = $model->keyphrases;
        if (is_string($kp)) {
            $decoded = json_decode($kp);
            if ($decoded === null) return '';
            $kp = $decoded;
        }
        if (is_object($kp) && isset($kp->focus) && isset($kp->focus->keyphrase)) {
            return (string) $kp->focus->keyphrase;
        }
        if (is_array($kp) && isset($kp['focus']['keyphrase'])) {
            return (string) $kp['focus']['keyphrase'];
        }
        return '';
    }

    // -------------------------------------------------------------------------
    // Social images (M6.29.2 (overhaul phase 4))
    //
    // Value is a media-library ATTACHMENT ID. Each plugin needs a different
    // combination of URL, attachment-id, image-type, and a "use OG/Facebook
    // for Twitter" flag. These methods own those quirks so callers just pass
    // an attachment id (or 0/'' to clear).
    //
    // Note: all five plugins already fall back to the post's FEATURED image
    // for og:image automatically, so the turnkey resolver only sets these
    // when there is NO featured image (pinning the brand logo / site icon).
    // Setting og_image alone is enough — every plugin reuses og:image for the
    // Twitter card unless a separate Twitter image is set — so the auto flow
    // never needs to touch twitter_image.
    //
    // Per-plugin image meta keys (filterable; verify on staging):
    //   Yoast    _yoast_wpseo_opengraph-image(+-id) / _yoast_wpseo_twitter-image(+-id)
    //   RankMath rank_math_facebook_image(+_id) / rank_math_twitter_image(+_id)
    //            + rank_math_twitter_use_facebook = 'off' to use a custom tw image
    //   SEOPress _seopress_social_fb_img / _seopress_social_twitter_img (URL only)
    //   TSF      _social_image_url(+_social_image_id) — one image shared by OG + tw
    //   AIOSEO   model og_image_type='custom_image' + og_image_custom_url
    //            (twitter_image_type='custom_image' + twitter_image_custom_url)
    // -------------------------------------------------------------------------

    /** Map a normalised image field to each plugin's [url_key, id_key]. */
    protected static function social_image_meta_keys($field, $plugin) {
        $is_twitter = ($field === 'twitter_image');
        $keys = [];
        switch ($plugin) {
            case 'yoast':
                $keys = $is_twitter
                    ? ['_yoast_wpseo_twitter-image', '_yoast_wpseo_twitter-image-id']
                    : ['_yoast_wpseo_opengraph-image', '_yoast_wpseo_opengraph-image-id'];
                break;
            case 'rankmath':
                $keys = $is_twitter
                    ? ['rank_math_twitter_image', 'rank_math_twitter_image_id']
                    : ['rank_math_facebook_image', 'rank_math_facebook_image_id'];
                break;
            case 'seopress':
                // URL only — no id companion key.
                $keys = $is_twitter
                    ? ['_seopress_social_twitter_img', '']
                    : ['_seopress_social_fb_img', ''];
                break;
            case 'tsf':
                // One shared social image for both OG and Twitter.
                $keys = ['_social_image_url', '_social_image_id'];
                break;
        }
        return apply_filters('jovion_seo_compat_social_image_keys', $keys, $field, $plugin);
    }

    private static function social_image_descriptor($field, $plugin) {
        if ($plugin === 'aioseo') {
            return $field === 'twitter_image' ? 'aioseo:twitter_image_custom_url' : 'aioseo:og_image_custom_url';
        }
        $keys = self::social_image_meta_keys($field, $plugin);
        return !empty($keys[0]) ? $keys[0] . ($keys[1] !== '' ? ' (+' . $keys[1] . ')' : '') : '';
    }

    /** @return int attachment id (0 if none). */
    private static function social_image_get($post_id, $field, $plugin) {
        if ($plugin === 'aioseo') {
            $model = self::aioseo_model($post_id);
            if (!$model) return 0;
            $prop = ($field === 'twitter_image') ? 'twitter_image_custom_url' : 'og_image_custom_url';
            $url  = isset($model->$prop) ? (string) $model->$prop : '';
            return $url !== '' ? (int) attachment_url_to_postid($url) : 0;
        }
        $keys = self::social_image_meta_keys($field, $plugin);
        if (empty($keys[0])) return 0;
        // Prefer the id key when the plugin keeps one.
        if (!empty($keys[1])) {
            $id = (int) get_post_meta($post_id, $keys[1], true);
            if ($id > 0) return $id;
        }
        $url = (string) get_post_meta($post_id, $keys[0], true);
        return $url !== '' ? (int) attachment_url_to_postid($url) : 0;
    }

    // -------------------------------------------------------------------------
    // Brand image status: custom logo → site icon, from existing site assets
    // only (no AI generation, no external download).
    // -------------------------------------------------------------------------

    /**
     * Minimum width/height (px) for an image to be usable as an og:image.
     * Facebook and other platforms refuse to render images below ~200×200,
     * so pinning a smaller one yields no social preview at all. (1200×630 is
     * the recommended size for a full-width share card.)
     */
    const OG_IMAGE_MIN_PX = 200;

    private static function attachment_dims($attachment_id) {
        $meta = wp_get_attachment_metadata((int) $attachment_id);
        $w = isset($meta['width'])  ? (int) $meta['width']  : 0;
        $h = isset($meta['height']) ? (int) $meta['height'] : 0;
        return [$w, $h];
    }

    /**
     * Known dimensions below the OG minimum are rejected. Unknown dimensions
     * (e.g. an SVG/vector logo that carries no raster size) are NOT blocked —
     * better to attempt than to silently drop a possibly-fine vector.
     */
    private static function dims_meet_minimum($w, $h) {
        if ($w < 1 || $h < 1) return true;
        return ($w >= self::OG_IMAGE_MIN_PX && $h >= self::OG_IMAGE_MIN_PX);
    }

    /**
     * Resolve the site's brand image for social pinning, WITH status so callers
     * (e.g. the inventory audit) can explain whether turnkey auto-fill is
     * possible. Cascade: custom logo → Site Icon → filter override. A candidate
     * below the OG minimum is skipped, so the turnkey path never pins an image
     * platforms will reject; if the only brand asset present is too small, the
     * status is 'too_small' so the admin can be told to upload a larger one.
     *
     * @return array id:int, source:string, width:int, height:int, status:string
     *               where status is one of 'ok' | 'too_small' | 'none'.
     */
    public static function resolve_brand_image_status() {
        $candidates = [];
        $logo = (int) get_theme_mod('custom_logo');
        if ($logo > 0 && get_post($logo)) $candidates[] = ['id' => $logo, 'source' => 'logo'];
        $icon = (int) get_option('site_icon');
        if ($icon > 0 && get_post($icon)) $candidates[] = ['id' => $icon, 'source' => 'icon'];

        $too_small = null;
        foreach ($candidates as $c) {
            list($w, $h) = self::attachment_dims($c['id']);
            if (self::dims_meet_minimum($w, $h)) {
                return ['id' => $c['id'], 'source' => $c['source'], 'width' => $w, 'height' => $h, 'status' => 'ok'];
            }
            if ($too_small === null) {
                // Remember the first too-small asset so we can explain it, but
                // keep scanning — a later candidate may meet the minimum.
                $too_small = ['id' => 0, 'source' => $c['source'], 'width' => $w, 'height' => $h, 'status' => 'too_small'];
            }
        }

        // Explicit developer override is respected as-is (escape hatch). It is
        // only consulted when no auto-resolved candidate qualified.
        $filtered = (int) apply_filters('jovion_seo_compat_brand_image_id', 0);
        if ($filtered > 0) {
            list($w, $h) = self::attachment_dims($filtered);
            return ['id' => $filtered, 'source' => 'filter', 'width' => $w, 'height' => $h, 'status' => 'ok'];
        }

        if ($too_small !== null) return $too_small;
        return ['id' => 0, 'source' => '', 'width' => 0, 'height' => 0, 'status' => 'none'];
    }

    // -------------------------------------------------------------------------
    // Robots directives — noindex / nofollow  (M6.29.3 (phase 4))
    //
    // The dangerous one: a wrong value silently DEINDEXES a page. Every plugin
    // encodes this differently, several counter-intuitively. All mappings
    // below were verified against plugin source/official docs:
    //
    //   Yoast    _yoast_wpseo_meta-robots-noindex : '1'=noindex, '2'=index,
    //            absent=default. _yoast_wpseo_meta-robots-nofollow : '1'=nofollow.
    //   RankMath rank_math_robots : serialised array of tokens
    //            ('noindex'|'index'|'nofollow'|...). Absent/empty=default.
    //   AIOSEO   model robots_default (true=inherit global) gates robots_noindex
    //            / robots_nofollow. Customising EITHER forces robots_default=false,
    //            so both flags then apply (all-or-nothing).
    //   TSF      _genesis_noindex / _genesis_nofollow qubits: 1=on (noindex/
    //            nofollow), -1=force off (index/follow), 0/absent=default.
    //   SEOPress _seopress_robots_index='yes'=noindex, _seopress_robots_follow=
    //            'yes'=nofollow, absent=default. No per-post "force index" state.
    //
    // Normalised vocabulary (what callers use):
    //   noindex  ∈ {'default','index','noindex'}
    //   nofollow ∈ {'default','follow','nofollow'}
    // 'default' = inherit the site/post-type setting. 'index'/'follow' = force
    // the positive state (not all plugins can force it per-post — see notes).
    // -------------------------------------------------------------------------

    /**
     * Read robots directives. Returns ['noindex'=>state, 'nofollow'=>state].
     * Defaults to ['default','default'] when nothing is set or unsupported.
     */
    public static function get_robots($post_id, $plugin = '') {
        $post_id = (int) $post_id;
        if ($plugin === '') $plugin = self::detect();
        $out = ['noindex' => 'default', 'nofollow' => 'default'];
        if ($post_id < 1 || $plugin === 'none') return $out;

        switch ($plugin) {
            case 'yoast':
                $ni = (string) get_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', true);
                $out['noindex']  = ($ni === '1') ? 'noindex' : (($ni === '2') ? 'index' : 'default');
                $nf = (string) get_post_meta($post_id, '_yoast_wpseo_meta-robots-nofollow', true);
                $out['nofollow'] = ($nf === '1') ? 'nofollow' : 'default';
                break;
            case 'rankmath':
                $arr = get_post_meta($post_id, 'rank_math_robots', true);
                if (!is_array($arr)) $arr = [];
                $out['noindex']  = in_array('noindex', $arr, true) ? 'noindex' : (in_array('index', $arr, true) ? 'index' : 'default');
                $out['nofollow'] = in_array('nofollow', $arr, true) ? 'nofollow' : 'default';
                break;
            case 'aioseo':
                $model = self::aioseo_model($post_id);
                if ($model && empty($model->robots_default)) {
                    $out['noindex']  = !empty($model->robots_noindex)  ? 'noindex'  : 'index';
                    $out['nofollow'] = !empty($model->robots_nofollow) ? 'nofollow' : 'follow';
                }
                break;
            case 'tsf':
                $ni = (string) get_post_meta($post_id, '_genesis_noindex', true);
                $out['noindex']  = ($ni === '1') ? 'noindex' : (($ni === '-1') ? 'index' : 'default');
                $nf = (string) get_post_meta($post_id, '_genesis_nofollow', true);
                $out['nofollow'] = ($nf === '1') ? 'nofollow' : (($nf === '-1') ? 'follow' : 'default');
                break;
            case 'seopress':
                $out['noindex']  = (get_post_meta($post_id, '_seopress_robots_index', true) === 'yes')  ? 'noindex'  : 'default';
                $out['nofollow'] = (get_post_meta($post_id, '_seopress_robots_follow', true) === 'yes') ? 'nofollow' : 'default';
                break;
        }
        return $out;
    }

}

endif;
