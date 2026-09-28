<?php
/**
 * JOVION tool: list-posts
 *
 * Returns posts matching simple filters (status, post type, search,
 * pagination). Read-only.
 *
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/list-posts', [
    'label'       => __('List posts', 'jovion-assistant'),
    'description' => __('Lists posts (or pages, or any post type) with id, title, status, slug, date, author, and assigned categories/tags. Use this to find a post id to inspect with get-post.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-wordpress',
    'input_schema' => [
        'type'                 => 'object',
        'additionalProperties' => false,
        'properties' => [
            'post_type' => [
                'type'        => 'string',
                'default'     => 'post',
                'description' => 'post, page, or any registered custom post type slug.',
            ],
            'status' => [
                'type'        => 'string',
                'enum'        => ['any', 'publish', 'draft', 'pending', 'private', 'future', 'trash'],
                'default'     => 'any',
            ],
            'search' => [
                'type'        => 'string',
                'description' => 'Free-text search against title and content.',
            ],
            'limit' => [
                'type'        => 'integer',
                'default'     => 20,
                'minimum'     => 1,
                'maximum'     => 100,
            ],
            'offset' => [
                'type'        => 'integer',
                'default'     => 0,
                'minimum'     => 0,
            ],
        ],
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'count'       => ['type' => 'integer', 'description' => 'Number of posts in this response (after limit).'],
            'total_found' => ['type' => 'integer', 'description' => 'Total matching the filter, regardless of limit.'],
            'posts'       => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'id'         => ['type' => 'integer'],
                        'title'      => ['type' => 'string'],
                        'slug'       => ['type' => 'string'],
                        'status'     => ['type' => 'string'],
                        'date'       => ['type' => 'string', 'description' => 'ISO 8601.'],
                        'author_id'  => ['type' => 'integer'],
                        'author'     => ['type' => 'string'],
                        'excerpt'    => ['type' => 'string'],
                        'permalink'  => ['type' => 'string'],
                        'categories' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string']]]],
                        'tags'       => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string']]]],
                    ],
                ],
            ],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_ListPosts', 'run'],
    'permission_callback' => ['Jovion_Assistant_Tools', 'permission_check'],
    'meta' => [
        'show_in_rest' => true,
        'mcp'          => ['public' => true],
        'annotations'  => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
    ],
]);

class Jovion_Assistant_Tool_ListPosts {

    public static function run($input) {
        $args = [
            'post_type'      => (string) ($input['post_type'] ?? 'post'),
            'post_status'    => (string) ($input['status']    ?? 'any'),
            'posts_per_page' => max(1, min(100, (int) ($input['limit'] ?? 20))),
            'offset'         => max(0,  (int) ($input['offset'] ?? 0)),
            'orderby'        => 'date',
            'order'          => 'DESC',
            'no_found_rows'  => false,
        ];
        if (!empty($input['search'])) {
            $args['s'] = (string) $input['search'];
        }

        $q = new WP_Query($args);

        $out = [];
        foreach ($q->posts as $p) {
            /** @var WP_Post $p */
            $cats = wp_get_post_terms($p->ID, 'category');
            $tags = wp_get_post_terms($p->ID, 'post_tag');
            $author = get_userdata((int) $p->post_author);

            $out[] = [
                'id'         => (int)    $p->ID,
                'title'      => (string) $p->post_title,
                'slug'       => (string) $p->post_name,
                'status'     => (string) $p->post_status,
                'date'       => (string) mysql2date('c', $p->post_date_gmt, false),
                'author_id'  => (int)    $p->post_author,
                'author'     => $author ? (string) $author->display_name : '',
                'excerpt'    => wp_trim_words(wp_strip_all_tags((string) ($p->post_excerpt !== '' ? $p->post_excerpt : $p->post_content)), 30, '…'),
                'permalink'  => (string) get_permalink($p),
                'categories' => self::terms_brief($cats),
                'tags'       => self::terms_brief($tags),
            ];
        }

        return [
            'count'       => count($out),
            'total_found' => (int) $q->found_posts,
            'posts'       => $out,
        ];
    }

    private static function terms_brief($terms): array {
        if (is_wp_error($terms) || !is_array($terms)) return [];
        $out = [];
        foreach ($terms as $t) {
            $out[] = ['id' => (int) $t->term_id, 'name' => (string) $t->name];
        }
        return $out;
    }
}
