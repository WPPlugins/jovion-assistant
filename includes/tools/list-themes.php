<?php
/**
 * JOVION tool: list-themes
 *
 * Returns every installed theme with stylesheet slug, name, version, parent
 * theme (if it's a child theme), and active state.
 *
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/list-themes', [
    'label'       => __('List themes', 'jovion-assistant'),
    'description' => __('Lists every theme installed under wp-content/themes/, with stylesheet slug, name, version, parent theme (if a child theme), and which one is currently active.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-wordpress',
    'input_schema' => [
        'type'                 => 'object',
        'additionalProperties' => false,
        'properties'           => new stdClass(),
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'count'         => ['type' => 'integer'],
            'active_theme'  => ['type' => 'string', 'description' => 'Stylesheet slug of the currently active theme.'],
            'themes'        => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'stylesheet'  => ['type' => 'string', 'description' => 'Theme slug — pass this to activate-theme.'],
                        'name'        => ['type' => 'string'],
                        'version'     => ['type' => 'string'],
                        'description' => ['type' => 'string'],
                        'author'      => ['type' => 'string'],
                        'parent'      => ['type' => 'string', 'description' => 'Parent theme stylesheet, if a child theme.'],
                        'active'      => ['type' => 'boolean'],
                    ],
                ],
            ],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_ListThemes', 'run'],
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

class Jovion_Assistant_Tool_ListThemes {

    public static function run($input) {
        // M5.03: force a fresh check against WP.org before reading the
        // update transient. Without this, the cached transient may be
        // up to 12 hours stale and we'd tell the admin "no update
        // available" when the dashboard says otherwise — the bug
        // reported during M5.02.
        if (class_exists('Jovion_Assistant_Updates_Helper')) {
            Jovion_Assistant_Updates_Helper::force_refresh(['themes']);
        }

        $themes        = wp_get_themes();
        $active_slug   = get_stylesheet();
        // Pull the just-refreshed update transient so each row can report
        // whether THAT theme has an update + what version.
        $update_resp   = [];
        $update_trans  = get_site_transient('update_themes');
        if (is_object($update_trans) && !empty($update_trans->response)) {
            $update_resp = (array) $update_trans->response;
        }
        $out           = [];

        foreach ($themes as $stylesheet => $theme) {
            /** @var WP_Theme $theme */
            $parent       = $theme->parent();
            $has_update   = isset($update_resp[$stylesheet]);
            $new_version  = $has_update ? (string) ($update_resp[$stylesheet]['new_version'] ?? '') : '';
            $out[] = [
                'stylesheet'        => $stylesheet,
                'name'              => (string) $theme->get('Name'),
                'version'           => (string) $theme->get('Version'),
                'description'       => (string) $theme->get('Description'),
                'author'            => (string) $theme->get('Author'),
                'parent'            => $parent ? (string) $parent->get_stylesheet() : '',
                'active'            => ($stylesheet === $active_slug),
                // M5.03: per-row update availability so the agent can
                // answer "does X have an update?" without a second call.
                'update_available'  => $has_update,
                'new_version'       => $new_version,
            ];
        }

        // Sort: active first, then alphabetical.
        usort($out, function($a, $b) {
            if ($a['active'] !== $b['active']) return $a['active'] ? -1 : 1;
            return strcasecmp($a['name'], $b['name']);
        });

        return [
            'count'        => count($out),
            'active_theme' => $active_slug,
            'themes'       => $out,
        ];
    }
}
