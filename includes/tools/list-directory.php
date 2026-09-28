<?php
/**
 * JOVION tool: list-directory
 *
 * Lists immediate children of a directory under ABSPATH. Hidden files
 * (dot-prefixed) and well-known noise files are filtered out by default.
 *
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/list-directory', [
    'label'       => __('List directory', 'jovion-assistant'),
    'description' => __('Lists the immediate children of a directory. Returns name, kind (file|directory|symlink), size in bytes (for files), and last-modified timestamp.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-filesystem',
    'input_schema' => [
        'type'                 => 'object',
        'required'             => ['path'],
        'additionalProperties' => false,
        'properties' => [
            'path'         => ['type' => 'string', 'minLength' => 1],
            'show_hidden'  => ['type' => 'boolean', 'default' => false, 'description' => 'Include dot-prefixed names.'],
        ],
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'path'    => ['type' => 'string'],
            'count'   => ['type' => 'integer'],
            'entries' => [
                'type'  => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'name'     => ['type' => 'string'],
                        'kind'     => ['type' => 'string', 'enum' => ['file', 'directory', 'symlink']],
                        'size'     => ['type' => 'integer'],
                        'modified' => ['type' => 'string', 'description' => 'ISO 8601 UTC timestamp.'],
                    ],
                ],
            ],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_ListDirectory', 'run'],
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

class Jovion_Assistant_Tool_ListDirectory {

    public static function run($input) {
        $resolved = Jovion_Assistant_Tools::resolve_path((string) ($input['path'] ?? ''), true);
        if (is_wp_error($resolved)) return $resolved;
        if (!is_dir($resolved)) {
            /* translators: %s: file or plugin path */
            return new WP_Error('not_a_directory', sprintf(__('Path is not a directory: %s', 'jovion-assistant'), $resolved));
        }

        $show_hidden = (bool) ($input['show_hidden'] ?? false);
        $names = @scandir($resolved);
        if (!is_array($names)) {
            /* translators: %s: file or plugin path */
            return new WP_Error('list_failed', sprintf(__('Could not list: %s', 'jovion-assistant'), $resolved));
        }

        $entries = [];
        foreach ($names as $name) {
            if (in_array($name, Jovion_Assistant_Tools::HIDDEN_NAMES, true)) continue;
            if (!$show_hidden && str_starts_with($name, '.')) continue;
            $full = rtrim($resolved, '/\\') . DIRECTORY_SEPARATOR . $name;
            $entries[] = self::describe_entry($name, $full);
        }

        // Sort: directories first, then by name.
        usort($entries, function($a, $b) {
            if ($a['kind'] !== $b['kind']) {
                return ($a['kind'] === 'directory') ? -1 : (($b['kind'] === 'directory') ? 1 : 0);
            }
            return strcasecmp($a['name'], $b['name']);
        });

        return [
            'path'    => $resolved,
            'count'   => count($entries),
            'entries' => $entries,
        ];
    }

    private static function describe_entry(string $name, string $full): array {
        $kind = 'file';
        if (is_link($full))      $kind = 'symlink';
        elseif (is_dir($full))   $kind = 'directory';

        $size     = ($kind === 'file') ? (int) (@filesize($full) ?: 0) : 0;
        $modified = @filemtime($full);
        $iso      = $modified ? gmdate('c', $modified) : '';

        return [
            'name'     => $name,
            'kind'     => $kind,
            'size'     => $size,
            'modified' => $iso,
        ];
    }
}
