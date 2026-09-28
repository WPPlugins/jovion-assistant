<?php
/**
 * JOVION tool: remember
 *
 * Saves a short fact to persistent memory, carried into every future
 * conversation's system prompt. Admin-curated memory only — use when
 * the admin explicitly asks to remember something or states a
 * standing preference/constraint worth keeping.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/remember', [
    'label'       => __('Remember', 'jovion-assistant'),
    'description' => __('Saves a short fact to persistent memory so it is available in every future conversation. Use when the admin says "remember that…" or states a standing preference or constraint. Keep each memory one self-contained sentence. Memory keeps the most recent notes: when it is full, the oldest note is replaced and returned as "retired", so tell the admin which one. Returns the new memory id.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-memory',
    'input_schema' => [
        'type'                 => 'object',
        'additionalProperties' => false,
        'required'             => ['text'],
        'properties' => [
            'text' => [
                'type'        => 'string',
                'description' => 'The fact to remember, as one concise sentence (max 500 chars).',
                'maxLength'   => 500,
            ],
        ],
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'id'    => ['type' => 'string'],
            'text'  => ['type' => 'string'],
            'count' => ['type' => 'integer'],
            'max'   => ['type' => 'integer'],
            'retired' => [
                'type'       => 'object',
                'properties' => ['id' => ['type' => 'string'], 'text' => ['type' => 'string']],
            ],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_Remember', 'run'],
    'permission_callback' => ['Jovion_Assistant_Tools', 'permission_check'],
    'meta' => [
        'show_in_rest' => true,
        'mcp'          => ['public' => true],
        'annotations'  => ['readonly' => false, 'destructive' => false, 'idempotent' => false],
    ],
]);

final class Jovion_Assistant_Tool_Remember {
    public static function run($input) {
        $entry = Jovion_Assistant_Memory::add((string) ($input['text'] ?? ''));
        if (is_wp_error($entry)) return $entry;
        $out = [
            'id'    => $entry['id'],
            'text'  => $entry['text'],
            'count' => Jovion_Assistant_Memory::count(),
            'max'   => Jovion_Assistant_Memory::max_entries(),
        ];
        if (!empty($entry['retired'])) {
            $out['retired'] = ['id' => $entry['retired']['id'], 'text' => $entry['retired']['text']];
        }
        return $out;
    }
}
