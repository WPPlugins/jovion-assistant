<?php
/**
 * JOVION tool: list-memories
 *
 * Lists every persistent memory with id and creation date. The ids
 * are what forget expects.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/list-memories', [
    'label'       => __('List memories', 'jovion-assistant'),
    'description' => __('Lists all persistent memories with their ids and creation dates. Use before forget when the admin refers to a memory loosely.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-memory',
    'input_schema' => [
        'type'                 => 'object',
        'additionalProperties' => false,
        'properties'           => new stdClass(),
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'count'    => ['type' => 'integer'],
            'max'      => ['type' => 'integer'],
            'memories' => [
                'type'  => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'id'      => ['type' => 'string'],
                        'text'    => ['type' => 'string'],
                        'created' => ['type' => 'string'],
                    ],
                ],
            ],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_ListMemories', 'run'],
    'permission_callback' => ['Jovion_Assistant_Tools', 'permission_check'],
    'meta' => [
        'show_in_rest' => true,
        'mcp'          => ['public' => true],
        'annotations'  => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
    ],
]);

final class Jovion_Assistant_Tool_ListMemories {
    public static function run($input) {
        $memories = [];
        foreach (Jovion_Assistant_Memory::all() as $entry) {
            $memories[] = [
                'id'      => $entry['id'],
                'text'    => $entry['text'],
                'created' => gmdate('Y-m-d', (int) $entry['created']),
            ];
        }
        return [
            'count'    => count($memories),
            'max'      => Jovion_Assistant_Memory::max_entries(),
            'memories' => $memories,
        ];
    }
}
