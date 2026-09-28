<?php
/**
 * JOVION tool: list-tags
 *
 * Returns every post tag with id, name, slug, post count.
 *
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/list-tags', [
    'label'       => __('List tags', 'jovion-assistant'),
    'description' => __('Lists every post tag with id, name, slug, and current post count. This tool is for inspection; it changes nothing.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-wordpress',
    'input_schema' => [
        'type'                 => 'object',
        'additionalProperties' => false,
        'properties' => [
            'limit' => [
                'type'        => 'integer',
                'default'     => 100,
                'description' => 'Maximum number of tags to return. Sites can have thousands; cap at 500.',
                'minimum'     => 1,
                'maximum'     => 500,
            ],
        ],
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'count' => ['type' => 'integer'],
            'tags'  => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'id'    => ['type' => 'integer'],
                        'name'  => ['type' => 'string'],
                        'slug'  => ['type' => 'string'],
                        'count' => ['type' => 'integer'],
                    ],
                ],
            ],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_ListTags', 'run'],
    'permission_callback' => ['Jovion_Assistant_Tools', 'permission_check'],
    'meta' => [
        'show_in_rest' => true,
        'mcp'          => ['public' => true],
        'annotations'  => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
    ],
]);

class Jovion_Assistant_Tool_ListTags {
    public static function run($input) {
        $limit = isset($input['limit']) ? max(1, min(500, (int) $input['limit'])) : 100;
        $terms = get_terms([
            'taxonomy'   => 'post_tag',
            'hide_empty' => false,
            'number'     => $limit,
            'orderby'    => 'count',
            'order'      => 'DESC',
        ]);
        if (is_wp_error($terms)) return $terms;

        $out = [];
        foreach ($terms as $t) {
            $out[] = [
                'id'    => (int)    $t->term_id,
                'name'  => (string) $t->name,
                'slug'  => (string) $t->slug,
                'count' => (int)    $t->count,
            ];
        }
        return ['count' => count($out), 'tags' => $out];
    }
}
