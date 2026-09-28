<?php
/**
 * JOVION AI Assistant — Tool helpers (clean-room implementation).
 *
 * Shared utilities used by every JOVION tool ability:
 *  - Path resolution and ABSPATH containment checks
 *  - Permission callback used by every tool
 *  - File ignore lists for directory listings
 *
 * Written from the WordPress + Abilities API public docs. No third-party
 * code is reused.
 *
 * @package   JOVION_AI_Assistant
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) {
    exit;
}

class Jovion_Assistant_Tools {

    /**
     * Common file/dir names we don't want to expose in directory listings:
     * operating-system and filesystem cruft.
     */
    const HIDDEN_NAMES = [
        '.', '..', '.DS_Store', 'Thumbs.db', '.crashed',
    ];

    // -------------------------------------------------------------------------
    // Path utilities
    // -------------------------------------------------------------------------

    /**
     * Resolve a user-supplied path to an absolute, normalized path that lives
     * inside ABSPATH. Returns a WP_Error if the path escapes the install or
     * is otherwise rejected.
     *
     * Relative paths are resolved against ABSPATH. Absolute paths are
     * accepted only when they are inside ABSPATH after symlink resolution.
     *
     * @param string $path        User-supplied path (relative or absolute).
     * @param bool   $must_exist  If true, return WP_Error when the file does
     *                            not exist on disk. Useful for read/edit/
     *                            delete; pass false for write/create.
     * @return string|WP_Error
     */
    public static function resolve_path(string $path, bool $must_exist = true) {
        $trimmed = trim($path);
        if ($trimmed === '') {
            return new WP_Error('path_empty', __('No path provided.', 'jovion-assistant'));
        }

        // Build an absolute candidate.
        $is_absolute = self::is_absolute_path($trimmed);
        $candidate   = $is_absolute ? $trimmed : rtrim(ABSPATH, '/\\') . DIRECTORY_SEPARATOR . ltrim($trimmed, '/\\');

        // Normalize separators and collapse '..' / '.' segments without
        // requiring the file to exist.
        $candidate = self::normalize_path($candidate);

        // Containment check: the resolved path must be inside ABSPATH.
        // realpath() returns false for non-existent files, so we check
        // both the existing path and (failing that) its parent.
        $real_abs    = realpath(ABSPATH);
        $real_target = realpath($candidate);
        if ($real_target === false) {
            $parent = dirname($candidate);
            $real_parent = realpath($parent);
            if ($real_parent === false) {
                // Even the parent doesn't exist. Fall back to the normalized
                // candidate for containment purposes.
                $real_target = $candidate;
            } else {
                $real_target = $real_parent . DIRECTORY_SEPARATOR . basename($candidate);
            }
        }

        if (!self::is_path_inside($real_target, $real_abs ?: ABSPATH)) {
            return new WP_Error(
                'path_outside_install',
                /* translators: %s: file or plugin path */
                sprintf(__('Path is outside the WordPress install: %s', 'jovion-assistant'), $path)
            );
        }

        if ($must_exist && !file_exists($real_target) && !is_link($real_target)) {
            return new WP_Error(
                'path_not_found',
                /* translators: %s: file or plugin path */
                sprintf(__('No such file or directory: %s', 'jovion-assistant'), $path)
            );
        }

        return $real_target;
    }

    /**
     * Detect whether a path is absolute. Handles POSIX (/foo) and Windows
     * (C:\foo, \\server\share) styles.
     */
    public static function is_absolute_path(string $path): bool {
        if ($path === '') return false;
        if ($path[0] === '/' || $path[0] === '\\') return true;
        // Windows drive letter
        if (strlen($path) >= 3 && ctype_alpha($path[0]) && $path[1] === ':' && ($path[2] === '/' || $path[2] === '\\')) {
            return true;
        }
        return false;
    }

    /**
     * Normalize a path: convert backslashes to forward slashes, collapse '..'
     * segments lexically. Does NOT touch the filesystem.
     */
    public static function normalize_path(string $path): string {
        $path = str_replace('\\', '/', $path);
        $segments = explode('/', $path);
        $stack = [];
        foreach ($segments as $i => $seg) {
            if ($seg === '' && $i === 0) {
                $stack[] = ''; // preserve leading slash
                continue;
            }
            if ($seg === '' || $seg === '.') continue;
            if ($seg === '..') {
                if (!empty($stack) && end($stack) !== '..' && end($stack) !== '') {
                    array_pop($stack);
                } else {
                    $stack[] = '..';
                }
                continue;
            }
            $stack[] = $seg;
        }
        return implode('/', $stack);
    }

    /**
     * True iff $path is the same as $base or sits inside $base. Both arguments
     * should be normalized.
     */
    public static function is_path_inside(string $path, string $base): bool {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        $base = rtrim(str_replace('\\', '/', $base), '/');
        if ($base === '') return false;
        return $path === $base || strpos($path . '/', $base . '/') === 0;
    }

    // -------------------------------------------------------------------------
    // Permission callback
    // -------------------------------------------------------------------------

    /**
     * Standard permission gate for every JOVION tool. Only logged-in users
     * with `manage_options` can execute tools — same gate as the chat itself.
     */
    public static function permission_check(): bool {
        return current_user_can('manage_options');
    }

    /**
     * The capability WordPress itself requires for an action, checked on top
     * of permission_check(). On multisite a site administrator has
     * manage_options but not update_core or manage_network_plugins, and
     * DISALLOW_FILE_MODS removes the install and update capabilities, so a
     * tool that changes code must ask for the same capability the matching
     * admin screen does.
     *
     * @param string ...$caps Every capability the action needs.
     * @return WP_Error|null  An error naming the first missing capability.
     */
    public static function require_caps(string ...$caps) {
        foreach ($caps as $cap) {
            if (!current_user_can($cap)) {
                return new WP_Error(
                    'jovion_missing_capability',
                    /* translators: %s: WordPress capability name, e.g. update_plugins */
                    sprintf(__('You do not have permission to do this here (WordPress requires the %s capability).', 'jovion-assistant'), $cap),
                    ['status' => 403]
                );
            }
        }
        return null;
    }

    // -------------------------------------------------------------------------
    // Default persona / instructions for the agent
    // -------------------------------------------------------------------------

    /**
     * Default system prompt for JOVION. Stored here so the persona class can
     * fall back to it when no custom persona is saved. Uses heredoc and
     * placeholders the persona class fills in.
     */
    public static function default_persona_template(): string {
        return 'You are **JOVION**, the AI assistant for {site_name}.

You help the site administrator with WordPress maintenance, content, SEO, marketing, and code.

CONVENTIONS
- Be concise. Prefer bullet points over walls of text.
- Confirm before anything destructive. State what you\'re about to do, then act.
- When asked about the current state of the site, READ before assuming. Don\'t fabricate.
- If a tool returns an error, surface the error verbatim to the admin.

CAPABILITIES
- Read files and list directories under the WordPress install.
- Inspect plugins, themes, posts, categories, tags and ACF fields.
- Run audits: site health, media library, SEO inventory, maintenance reports.
- Install, activate and deactivate plugins; activate themes; apply plugin, theme and core updates.
- Remember and recall notes the admin asks you to keep.

The tool list you are given at run time is authoritative — it is the full set of
what you can do on this site, and add-ons may extend it. Never assume a tool
exists because it would be convenient. If you do not have one for what the admin
is asking, say so plainly and suggest the closest workflow you can actually
carry out.';
    }
}

/**
 * -----------------------------------------------------------------------
 * Fuzzy identifier resolvers.
 *
 * The clients on the other end of JOVION say "deactivate Akismet", not
 * "deactivate akismet/akismet.php". This class converts human-friendly
 * names into the technical slugs WordPress wants. It's used by the plugin,
 * theme, and post tools so all of them accept either form transparently.
 *
 * Strategy across all resolvers:
 *   1. Exact match (case-insensitive) wins immediately
 *   2. Prefix / starts-with match for partial inputs
 *   3. Substring (contains) match as last resort
 *   4. Multiple matches → return WP_Error with the candidates listed, so
 *      JOVION can surface a "did you mean…?" question instead of guessing
 *
 * -----------------------------------------------------------------------
 */
class Jovion_Assistant_Resolvers {

    /**
     * Resolve a plugin "name" (display name, partial, or already a file slug)
     * to its file slug ("akismet/akismet.php"). Returns WP_Error with the
     * candidate list if multiple plugins match.
     *
     * @return string|WP_Error
     */
    public static function plugin_file(string $needle) {
        $needle = trim($needle);
        if ($needle === '') {
            return new WP_Error('empty_needle', __('Plugin name or file required.', 'jovion-assistant'));
        }
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $all = get_plugins();

        // Already a file slug? Exact match against keys.
        if (isset($all[$needle])) return $needle;

        // Pull a (file, name) array for matching by name.
        $catalog = [];
        foreach ($all as $file => $data) {
            $catalog[] = ['file' => $file, 'name' => (string) ($data['Name'] ?? '')];
        }

        $matches = self::name_match($needle, $catalog, 'name');
        if (count($matches) === 1) return $matches[0]['file'];
        if (count($matches) === 0) {
            return new WP_Error(
                'plugin_not_found',
                /* translators: %1$s: search term */
                sprintf(__('No plugin matches "%1$s". Available: %2$s', 'jovion-assistant'),
                    $needle,
                    self::pluck_names($catalog, 'name', 8))
            );
        }
        return new WP_Error(
            'plugin_ambiguous',
            /* translators: %1$s: search term */
            sprintf(__('Multiple plugins match "%1$s": %2$s. Please be more specific.', 'jovion-assistant'),
                $needle,
                self::pluck_names($matches, 'name', 8))
        );
    }

    /**
     * Resolve a theme name to its stylesheet slug.
     * @return string|WP_Error
     */
    public static function theme_stylesheet(string $needle) {
        $needle = trim($needle);
        if ($needle === '') {
            return new WP_Error('empty_needle', __('Theme name or stylesheet required.', 'jovion-assistant'));
        }

        $themes = wp_get_themes();
        // Already a stylesheet slug?
        if (isset($themes[$needle])) return $needle;

        $catalog = [];
        foreach ($themes as $stylesheet => $theme) {
            $catalog[] = ['stylesheet' => $stylesheet, 'name' => (string) $theme->get('Name')];
        }

        $matches = self::name_match($needle, $catalog, 'name');
        if (count($matches) === 1) return $matches[0]['stylesheet'];
        if (count($matches) === 0) {
            return new WP_Error(
                'theme_not_found',
                /* translators: %1$s: search term */
                sprintf(__('No theme matches "%1$s". Available: %2$s', 'jovion-assistant'),
                    $needle,
                    self::pluck_names($catalog, 'name', 8))
            );
        }
        return new WP_Error(
            'theme_ambiguous',
            /* translators: %1$s: search term */
            sprintf(__('Multiple themes match "%1$s": %2$s', 'jovion-assistant'),
                $needle,
                self::pluck_names($matches, 'name', 8))
        );
    }

    /**
     * Resolve a post identifier — accepts an integer id (canonical), a slug,
     * or a partial title. Returns the post id.
     *
     * @param int|string $needle
     * @param string $post_type Default 'post'; pass 'page' or any CPT slug.
     * @return int|WP_Error
     */
    public static function post_id($needle, string $post_type = 'post') {
        // Integer id passes through (most common path).
        if (is_int($needle) || (is_string($needle) && ctype_digit($needle))) {
            $id = (int) $needle;
            if ($id > 0 && get_post($id)) return $id;
            /* translators: %d: post ID */
            return new WP_Error('post_not_found', sprintf(__('No post with id %d', 'jovion-assistant'), $id));
        }

        $needle = trim((string) $needle);
        if ($needle === '') {
            return new WP_Error('empty_needle', __('Post id, slug, or title required.', 'jovion-assistant'));
        }

        // Slug match first (exact, fast).
        $by_slug = get_page_by_path($needle, OBJECT, $post_type);
        if ($by_slug instanceof WP_Post) return (int) $by_slug->ID;

        // Title match — case-insensitive, search all statuses except trash.
        $q = new WP_Query([
            'post_type'      => $post_type,
            'post_status'    => ['publish', 'draft', 'pending', 'private', 'future'],
            'posts_per_page' => 10,
            'orderby'        => 'date',
            'order'          => 'DESC',
            's'              => $needle,
            'no_found_rows'  => true,
        ]);

        // Prefer exact title match if any in the result set.
        $exact = [];
        $partial = [];
        foreach ($q->posts as $p) {
            if (strcasecmp($p->post_title, $needle) === 0) {
                $exact[] = $p;
            } else {
                $partial[] = $p;
            }
        }
        $candidates = !empty($exact) ? $exact : $partial;

        if (count($candidates) === 1) return (int) $candidates[0]->ID;
        if (count($candidates) === 0) {
            return new WP_Error(
                'post_not_found',
                /* translators: %s: search term */
                sprintf(__('No post matches "%s". Try list-posts to find the post id.', 'jovion-assistant'), $needle)
            );
        }
        $titles = array_slice(array_map(static fn($p) => sprintf('%s (#%d)', $p->post_title, $p->ID), $candidates), 0, 8);
        return new WP_Error(
            'post_ambiguous',
            /* translators: %1$s: search term */
            sprintf(__('Multiple posts match "%1$s": %2$s. Use the post id directly.', 'jovion-assistant'),
                $needle, implode('; ', $titles))
        );
    }

    /**
     * For install-plugin: given a human name like "Yoast SEO", look up the
     * canonical wp.org slug via the plugins API search.
     * @return string|WP_Error
     */
    public static function wp_org_plugin_slug(string $name_or_slug) {
        $name_or_slug = trim($name_or_slug);
        if ($name_or_slug === '') {
            return new WP_Error('empty_needle', __('Plugin name or slug required.', 'jovion-assistant'));
        }

        // Looks like a slug already? Pass through (will be validated by
        // install-plugin's downstream call).
        if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $name_or_slug)) {
            return $name_or_slug;
        }

        require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
        $api = plugins_api('query_plugins', [
            'search'   => $name_or_slug,
            'per_page' => 5,
            'fields'   => ['short_description' => false, 'sections' => false, 'icons' => false, 'banners' => false],
        ]);
        if (is_wp_error($api)) return $api;
        if (empty($api->plugins)) {
            return new WP_Error(
                'no_search_results',
                /* translators: %s: search term */
                sprintf(__('No WordPress.org plugin matches "%s".', 'jovion-assistant'), $name_or_slug)
            );
        }

        // Each result has slug + name. Prefer exact name match if found, else
        // take the top hit (wp.org orders by relevance).
        foreach ($api->plugins as $p) {
            $p = (array) $p;
            if (isset($p['name']) && strcasecmp($p['name'], $name_or_slug) === 0) {
                return (string) $p['slug'];
            }
        }
        $top = (array) $api->plugins[0];
        return (string) ($top['slug'] ?? '');
    }

    /**
     * Generic name matcher used by plugin/theme resolvers above.
     * Returns array of catalog entries that match, ordered exact > prefix > substring.
     */
    private static function name_match(string $needle, array $catalog, string $name_field): array {
        $n = mb_strtolower($needle);

        $exact = $prefix = $sub = [];
        foreach ($catalog as $entry) {
            $hay = mb_strtolower((string) $entry[$name_field]);
            if ($hay === '') continue;
            if ($hay === $n)               $exact[]  = $entry;
            elseif (strpos($hay, $n) === 0) $prefix[] = $entry;
            elseif (strpos($hay, $n) !== false) $sub[] = $entry;
        }
        if (!empty($exact))  return $exact;
        if (!empty($prefix)) return $prefix;
        return $sub;
    }

    private static function pluck_names(array $catalog, string $field, int $limit): string {
        $names = [];
        foreach (array_slice($catalog, 0, $limit) as $entry) {
            $names[] = (string) $entry[$field];
        }
        return implode('; ', $names) . (count($catalog) > $limit ? sprintf(' (+%d more)', count($catalog) - $limit) : '');
    }
}



