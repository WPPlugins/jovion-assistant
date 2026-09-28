<?php
/**
 * JOVION tool: get-post
 *
 * Returns the FULL content of a single post (or page or CPT) — title,
 * full content body, excerpt, status, all meta we typically care about,
 * categories, tags, featured image. This is what list-posts can't give
 * you: list-posts truncates content to ~30 words for inventory; get-post
 * returns everything, so the assistant can read and quote the whole body.
 *
 * Read-only.
 *
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/get-post', [
    'label'       => __('Get post', 'jovion-assistant'),
    'description' => __('Returns the full content of a single post — title, content body (no truncation), excerpt, status, categories, tags, featured image, and edit/permalink URLs. Use this when you need to read or quote the body of a post. Accepts post_id OR post_slug OR post_title.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-wordpress',
    'input_schema' => [
        'type'                 => 'object',
        'additionalProperties' => false,
        'properties' => [
            'post_id'    => ['type' => 'integer', 'minimum' => 1],
            'post_slug'  => ['type' => 'string', 'description' => 'Post slug (URL fragment) as alternative to post_id.'],
            'post_title' => ['type' => 'string', 'description' => 'Post title (exact or partial match) as alternative to post_id. If multiple posts match, an error is returned listing candidates.'],
            'post_type'  => ['type' => 'string', 'default' => 'post', 'description' => 'Used when resolving by slug/title. Default "post". Pass "any" to search across all post types.'],
        ],
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'id'                => ['type' => 'integer'],
            'title'             => ['type' => 'string'],
            'content'           => ['type' => 'string', 'description' => 'Full HTML / block content of the post. Not truncated.'],
            'excerpt'           => ['type' => 'string'],
            'status'            => ['type' => 'string'],
            'slug'              => ['type' => 'string'],
            'post_type'         => ['type' => 'string'],
            'date'              => ['type' => 'string', 'description' => 'ISO 8601'],
            'modified'          => ['type' => 'string', 'description' => 'ISO 8601'],
            'author_id'         => ['type' => 'integer'],
            'author'            => ['type' => 'string'],
            'permalink'         => ['type' => 'string'],
            'edit_link'         => ['type' => 'string'],
            'featured_image_id' => ['type' => 'integer', 'description' => '0 if no featured image set.'],
            'featured_image_url' => ['type' => 'string'],
            'categories'        => [
                'type' => 'array',
                'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string']]],
            ],
            'tags' => [
                'type' => 'array',
                'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string']]],
            ],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_GetPost', 'run'],
    'permission_callback' => ['Jovion_Assistant_Tools', 'permission_check'],
    'meta' => [
        'show_in_rest' => true,
        'mcp'          => ['public' => true],
        'annotations'  => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
    ],
]);

class Jovion_Assistant_Tool_GetPost {

    public static function run($input) {
        $post_type = isset($input['post_type']) ? (string) $input['post_type'] : 'post';

        // Resolve to a post id. We support post_id (direct), post_slug, or
        // post_title.
        $post_id = 0;
        if (!empty($input['post_id'])) {
            $post_id = (int) $input['post_id'];
        } elseif (!empty($input['post_slug'])) {
            $r = Jovion_Assistant_Resolvers::post_id((string) $input['post_slug'], $post_type);
            if (is_wp_error($r)) {
                return [
                    'success'    => false,
                    'error_code' => $r->get_error_code() ?: 'resolve_failed',
                    'error'      => $r->get_error_message(),
                ];
            }
            $post_id = (int) $r;
        } elseif (!empty($input['post_title'])) {
            $r = Jovion_Assistant_Resolvers::post_id((string) $input['post_title'], $post_type);
            if (is_wp_error($r)) {
                return [
                    'success'    => false,
                    'error_code' => $r->get_error_code() ?: 'resolve_failed',
                    'error'      => $r->get_error_message(),
                ];
            }
            $post_id = (int) $r;
        }

        if ($post_id <= 0) {
            return [
                'success'    => false,
                'error_code' => 'no_post_specified',
                'error'      => __('Provide one of: post_id, post_slug, or post_title.', 'jovion-assistant'),
            ];
        }

        $post = get_post($post_id);
        if (!$post) {
            return [
                'success'    => false,
                'error_code' => 'post_not_found',
                /* translators: %d: post ID */
                'error'      => sprintf(__('No post with id %d.', 'jovion-assistant'), $post_id),
            ];
        }

        $cats = wp_get_post_terms($post_id, 'category');
        $tags = wp_get_post_terms($post_id, 'post_tag');
        $author = get_userdata((int) $post->post_author);
        $thumb_id = (int) get_post_thumbnail_id($post_id);
        $thumb_url = $thumb_id > 0 ? (string) wp_get_attachment_url($thumb_id) : '';

        return [
            'id'                 => (int) $post->ID,
            'title'              => (string) $post->post_title,
            'content'            => (string) $post->post_content,
            'excerpt'            => (string) $post->post_excerpt,
            'status'             => (string) $post->post_status,
            'slug'               => (string) $post->post_name,
            'post_type'          => (string) $post->post_type,
            'date'               => (string) mysql2date('c', $post->post_date_gmt, false),
            'modified'           => (string) mysql2date('c', $post->post_modified_gmt, false),
            'author_id'          => (int) $post->post_author,
            'author'             => $author ? (string) $author->display_name : '',
            'permalink'          => (string) get_permalink($post),
            'edit_link'          => (string) get_edit_post_link($post_id, 'raw'),
            'featured_image_id'  => $thumb_id,
            'featured_image_url' => $thumb_url,
            'categories'         => self::terms_brief($cats),
            'tags'               => self::terms_brief($tags),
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
