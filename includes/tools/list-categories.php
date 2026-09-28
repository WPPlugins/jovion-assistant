<?php
/**
 * JOVION tool: list-categories
 *
 * Returns every post category with id, name, slug, parent, post count.
 * Read-only.
 *
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/list-categories', [
    'label'       => __('List categories', 'jovion-assistant'),
    'description' => __('Lists every post category with id, name, slug, parent id, and current post count. Use this to look up a category id.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-wordpress',
    'input_schema' => [
        'type'                 => 'object',
        'additionalProperties' => false,
        'properties'           => new stdClass(),
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'count'      => ['type' => 'integer'],
            'categories' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'id'          => ['type' => 'integer'],
                        'name'        => ['type' => 'string'],
                        'slug'        => ['type' => 'string'],
                        'parent'      => ['type' => 'integer'],
                        'description' => ['type' => 'string'],
                        'count'       => ['type' => 'integer'],
                    ],
                ],
            ],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_ListCategories', 'run'],
    'permission_callback' => ['Jovion_Assistant_Tools', 'permission_check'],
    'meta' => [
        'show_in_rest' => true,
        'mcp'          => ['public' => true],
        'annotations'  => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
    ],
]);

class Jovion_Assistant_Tool_ListCategories {
    public static function run($input) {
        // hide_empty=false so we see categories with zero posts too.
        $terms = get_terms(['taxonomy' => 'category', 'hide_empty' => false]);
        if (is_wp_error($terms)) return $terms;

        $out = [];
        foreach ($terms as $t) {
            $out[] = [
                'id'          => (int)    $t->term_id,
                'name'        => (string) $t->name,
                'slug'        => (string) $t->slug,
                'parent'      => (int)    $t->parent,
                'description' => (string) $t->description,
                'count'       => (int)    $t->count,
            ];
        }
        return ['count' => count($out), 'categories' => $out];
    }
}
