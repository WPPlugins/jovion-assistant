<?php
/**
 * JOVION tool: activate-theme
 *
 * Switches the active theme via WordPress's `switch_theme()`, which fires
 * the after_switch_theme hook so theme setup callbacks run. Snapshots the
 * prior stylesheet/template options so the switch can be undone via the
 * Backups tab.
 *
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/activate-theme', [
    'label'       => __('Activate theme', 'jovion-assistant'),
    'description' => __('Switches the active WordPress theme using switch_theme(). The stylesheet argument is the slug returned by list-themes (e.g. "twentytwentyfive"). Fires after_switch_theme hook so the new theme\'s setup callbacks run. The previous active theme is captured in Backups for one-click rollback.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-wordpress',
    'input_schema' => [
        'type'                 => 'object',
        // Either stylesheet or theme_name accepted; resolved at runtime.
        'additionalProperties' => false,
        'properties' => [
            'stylesheet' => [
                'type'        => 'string',
                'minLength'   => 1,
                'description' => 'Theme stylesheet slug, e.g. "twentytwentyfive". Get this from list-themes.',
            ],
            'theme_name' => [
                'type'        => 'string',
                'minLength'   => 1,
                'description' => 'Theme display name (e.g. "Twenty Twenty-Five") — JOVION resolves to the stylesheet slug. Use this OR stylesheet.',
            ],
        ],
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'stylesheet'        => ['type' => 'string'],
            'previous_theme'    => ['type' => 'string'],
            'previous_template' => ['type' => 'string'],
            'now_active'        => ['type' => 'boolean'],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_ActivateTheme', 'run'],
    'permission_callback' => ['Jovion_Assistant_Tools', 'permission_check'],
    'meta' => [
        'show_in_rest' => true,
        'mcp'          => ['public' => true],
        'annotations'  => [
            'readonly'    => false,
            'destructive' => true,
            'idempotent'  => true,
        ],
    ],
]);

class Jovion_Assistant_Tool_ActivateTheme {

    public static function run($input) {
        $denied = Jovion_Assistant_Tools::require_caps('switch_themes');
        if ($denied) return $denied;

        // Accept either stylesheet (canonical slug) or theme_name (display name).
        $needle = (string) ($input['stylesheet'] ?? $input['theme_name'] ?? '');
        if ($needle === '') {
            return new WP_Error('theme_required', __('stylesheet or theme_name is required.', 'jovion-assistant'));
        }
        $resolved = Jovion_Assistant_Resolvers::theme_stylesheet($needle);
        if (is_wp_error($resolved)) return $resolved;
        $stylesheet = $resolved;

        // Validate the theme exists and is "loadable" (no missing parent, no
        // missing stylesheet.css, etc.). wp_get_theme() is non-destructive.
        $theme = wp_get_theme($stylesheet);
        if (!$theme->exists()) {
            return new WP_Error(
                'theme_not_found',
                /* translators: %s: file or plugin path */
                sprintf(__('Theme not installed: %s. Use list-themes to see available themes.', 'jovion-assistant'), $stylesheet)
            );
        }
        if ($theme->errors()) {
            $err = $theme->errors();
            return new WP_Error(
                'theme_invalid',
                /* translators: %s: error message */
                sprintf(__('Theme has errors and cannot be activated: %s', 'jovion-assistant'), $err->get_error_message())
            );
        }

        $previous_stylesheet = get_stylesheet();
        $previous_template   = get_template();

        // Snapshot both stylesheet and template options together as one
        // restorable unit. (Switching themes updates both options when the
        // new theme has a parent.)
        do_action('jovion_assistant_pre_destructive', [
            'op_type'      => 'db_update',
            'target'       => 'wp_options:stylesheet+template',
            'before'       => [
                'stylesheet' => $previous_stylesheet,
                'template'   => $previous_template,
            ],
            'context'      => sprintf(
                /* translators: 1: previous theme, 2: new theme */
                __('Switch active theme: %1$s → %2$s', 'jovion-assistant'),
                $previous_stylesheet, $stylesheet
            ),
            'payload_kind' => 'json',
        ]);

        switch_theme($stylesheet);

        return [
            'stylesheet'        => $stylesheet,
            'previous_theme'    => $previous_stylesheet,
            'previous_template' => $previous_template,
            'now_active'        => (get_stylesheet() === $stylesheet),
        ];
    }
}
