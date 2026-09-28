<?php
/**
 * JOVION tool: forget
 *
 * Removes one entry from persistent memory by id or by a unique text
 * fragment. Counterpart of remember.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/forget', [
    'label'       => __('Forget', 'jovion-assistant'),
    'description' => __('Removes one memory by id (preferred — see list-memories) or by a text fragment that matches exactly one memory. Errors if the fragment is ambiguous.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-memory',
    'input_schema' => [
        'type'                 => 'object',
        'additionalProperties' => false,
        'required'             => ['needle'],
        'properties' => [
            'needle' => [
                'type'        => 'string',
                'description' => 'A memory id (6 chars) or a unique snippet of the memory text.',
            ],
        ],
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'forgotten' => ['type' => 'string'],
            'count'     => ['type' => 'integer'],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_Forget', 'run'],
    'permission_callback' => ['Jovion_Assistant_Tools', 'permission_check'],
    'meta' => [
        'show_in_rest' => true,
        'mcp'          => ['public' => true],
        'annotations'  => ['readonly' => false, 'destructive' => true, 'idempotent' => false],
    ],
]);

final class Jovion_Assistant_Tool_Forget {
    public static function run($input) {
        $removed = Jovion_Assistant_Memory::forget((string) ($input['needle'] ?? ''));
        if (is_wp_error($removed)) return $removed;
        return [
            'forgotten' => $removed['text'],
            'count'     => Jovion_Assistant_Memory::count(),
        ];
    }
}
