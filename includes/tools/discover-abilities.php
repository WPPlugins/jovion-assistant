<?php
/**
 * JOVION tool: discover-abilities
 *
 * Meta-tool: returns the list of all currently-registered JOVION
 * abilities + a short usage primer. Useful for MCP clients that want to
 * enumerate what's available without inspecting each schema individually.
 *
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/discover-abilities', [
    'label'       => __('Discover abilities', 'jovion-assistant'),
    'description' => __('Returns a list of all JOVION abilities currently registered, with short descriptions, plus environment notes describing what this site actually permits.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-meta',
    'input_schema' => [
        'type'                 => 'object',
        'additionalProperties' => false,
        'properties'           => new stdClass(),
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'environment_notes' => ['type' => 'string'],
            'abilities' => [
                'type'  => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'name'        => ['type' => 'string'],
                        'label'       => ['type' => 'string'],
                        'description' => ['type' => 'string'],
                    ],
                ],
            ],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_DiscoverAbilities', 'run'],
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

class Jovion_Assistant_Tool_DiscoverAbilities {

    public static function run($input) {
        // Describe the environment this install ACTUALLY has. These notes are
        // fed to the model as fact, so claiming a PHP sandbox on a site with
        // no tool that can write to one invites the model to attempt calls
        // that do not exist — and states a capability the plugin lacks.
        $notes = sprintf("Environment: WordPress site at %s.\n", home_url());
        // Free has no tool that writes a file, so it states exactly that. Pro
        // replaces this line when its write tools are registered — the note is
        // fed to the model as fact, and a plugin that cannot write PHP must
        // never describe a PHP sandbox it does not have.
        $notes .= (string) apply_filters(
            'jovion_assistant_environment_file_note',
            "Files are read-only here: JOVION can read and list them, but has no tool to write, edit or execute any file.\n"
        );
        $notes .= "Plugin and theme switches record the previous state and can be restored from the Backups tab. Updates record the previous version only; rolling one back means reinstalling that version.";

        $abilities = [];
        // wp_get_abilities() is the public registry accessor in the WP
        // Abilities API. The real API and our shim both return arrays
        // of WP_Ability objects (the shim's WP_Ability has private
        // properties exposed via get_name() / get_label() / etc methods,
        // so we must NOT try to read $ability->name as a property — it
        // returns null, the strpos check fails, and the abilities list
        // comes back empty).
        if (function_exists('wp_get_abilities')) {
            foreach (wp_get_abilities() as $key => $ability) {
                // Resolve name: object → method, array → key, fallback to the
                // registry key (some implementations key by name directly).
                if (is_object($ability)) {
                    $name = method_exists($ability, 'get_name')
                        ? (string) $ability->get_name()
                        : (string) (isset($ability->name) ? $ability->name : '');
                    $label = method_exists($ability, 'get_label')
                        ? (string) $ability->get_label()
                        : (string) (isset($ability->label) ? $ability->label : '');
                    $description = method_exists($ability, 'get_description')
                        ? (string) $ability->get_description()
                        : (string) (isset($ability->description) ? $ability->description : '');
                } elseif (is_array($ability)) {
                    $name        = (string) ($ability['name'] ?? '');
                    $label       = (string) ($ability['label'] ?? '');
                    $description = (string) ($ability['description'] ?? '');
                } else {
                    continue;
                }
                // If name didn't come through the object/array, fall back
                // to the registry key (string-keyed registries store the
                // ability name as the key).
                if ($name === '' && is_string($key)) {
                    $name = $key;
                }
                if (strpos($name, 'jovion-assistant/') !== 0) continue;
                $abilities[] = [
                    'name'        => $name,
                    'label'       => $label,
                    'description' => $description,
                ];
            }
        }

        return [
            'environment_notes' => $notes,
            'abilities'         => $abilities,
        ];
    }
}
