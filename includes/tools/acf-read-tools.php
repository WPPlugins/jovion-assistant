<?php
/**
 * JOVION tools: Advanced Custom Fields — READ
 *
 * Registered ONLY when ACF is active (the file self-skips otherwise, so
 * the agent never sees these on non-ACF sites). Three read-only tools:
 *
 *   get-acf-fields          resolved field values for one target
 *   list-acf-field-groups   field-group + field SCHEMA (no values)
 *   get-acf-field-group     full export-shaped definition of ONE group
 *
 * All built on ACF's official API (get_field_object(s), acf_get_field_groups,
 * acf_get_fields, acf_get_field_group) — never raw postmeta. This plugin
 * only reads ACF data.
 *
 * This file also defines Jovion_Acf_Support — target resolution and read
 * shaping for the tools here. It is public so add-ons that work with ACF can
 * resolve targets the same way.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

if (!function_exists('get_field') || !function_exists('acf_get_field_groups')) {
    return; // ACF not active — register nothing, define nothing.
}

// ---------------------------------------------------------------------------
// Shared support: target resolution and read shaping. Guarded so a
// double-include can't redeclare it.
// ---------------------------------------------------------------------------

if (!class_exists('Jovion_Acf_Support')) {
    final class Jovion_Acf_Support {

        // ------------------------------------------------------------------
        // Target resolution
        // ------------------------------------------------------------------

        /**
         * Resolve the {target} input to an ACF post_id (int) or context
         * string ("user_5", "term_3", "option"). Returns
         * ['id' => <acf_post_id>, 'label' => <human>] or a WP_Error.
         */
        public static function resolve_target($target) {
            $target = is_array($target) ? $target : [];

            if (!empty($target['post_id'])) {
                $pid = (int) $target['post_id'];
                if ($pid > 0 && get_post($pid)) {
                    return ['id' => $pid, 'label' => sprintf('post #%d', $pid)];
                }
                return new WP_Error('target_not_found', sprintf(/* translators: %d: post ID */ __('No post with id %d.', 'jovion-assistant'), $pid));
            }

            $ctx = isset($target['context']) ? trim((string) $target['context']) : '';
            if ($ctx === '') {
                return new WP_Error('no_target', __('Provide target.post_id, or target.context = user_{id} | term_{id} | option.', 'jovion-assistant'));
            }
            if ($ctx === 'option' || $ctx === 'options') {
                return ['id' => 'option', 'label' => 'options'];
            }
            if (preg_match('/^user_(\d+)$/', $ctx, $m)) {
                $uid = (int) $m[1];
                if (get_userdata($uid)) return ['id' => 'user_' . $uid, 'label' => sprintf('user #%d', $uid)];
                return new WP_Error('target_not_found', sprintf(/* translators: %d: user ID */ __('No user with id %d.', 'jovion-assistant'), $uid));
            }
            if (preg_match('/^term_(\d+)$/', $ctx, $m)) {
                $tid = (int) $m[1];
                $t = get_term($tid);
                if ($t && !is_wp_error($t)) return ['id' => 'term_' . $tid, 'label' => sprintf('term #%d', $tid)];
                return new WP_Error('target_not_found', sprintf(/* translators: %d: term ID */ __('No term with id %d.', 'jovion-assistant'), $tid));
            }
            return new WP_Error('bad_target', sprintf(/* translators: %s: the context value given */ __('Unrecognized context "%s". Use post_id, or context = user_{id} | term_{id} | option.', 'jovion-assistant'), $ctx));
        }

        // ------------------------------------------------------------------
        // Read shaping
        // ------------------------------------------------------------------

        /** Compact one ACF field object (from get_field_object[s]) for output. */
        public static function field_brief($fo) {
            $value = array_key_exists('value', $fo) ? $fo['value'] : null;
            return [
                'key'      => isset($fo['key']) ? (string) $fo['key'] : '',
                'name'     => isset($fo['name']) ? (string) $fo['name'] : '',
                'label'    => isset($fo['label']) ? (string) $fo['label'] : '',
                'type'     => isset($fo['type']) ? (string) $fo['type'] : '',
                'value'    => $value,
                'is_empty' => ($value === null || $value === '' || $value === false || $value === []),
            ];
        }

        /** Compact a field definition (schema, no value) for list/get output. */
        public static function field_schema_brief($field) {
            $out = [
                'key'      => isset($field['key']) ? (string) $field['key'] : '',
                'name'     => isset($field['name']) ? (string) $field['name'] : '',
                'label'    => isset($field['label']) ? (string) $field['label'] : '',
                'type'     => isset($field['type']) ? (string) $field['type'] : '',
                'required' => !empty($field['required']),
            ];
            if (!empty($field['choices']) && is_array($field['choices'])) {
                $out['choices'] = $field['choices'];
            }
            return $out;
        }

        /** A one-line human summary of a group's location rules. */
        public static function location_summary($group) {
            if (empty($group['location']) || !is_array($group['location'])) return '';
            $or = [];
            foreach ($group['location'] as $rule_group) {
                $and = [];
                foreach ((array) $rule_group as $rule) {
                    if (!is_array($rule)) continue;
                    $and[] = sprintf('%s %s %s',
                        isset($rule['param']) ? $rule['param'] : '?',
                        isset($rule['operator']) ? $rule['operator'] : '==',
                        isset($rule['value']) ? $rule['value'] : '?'
                    );
                }
                if ($and) $or[] = implode(' AND ', $and);
            }
            return implode('  OR  ', $or);
        }
    }
}

// ---------------------------------------------------------------------------
// get-acf-fields  — READ
// ---------------------------------------------------------------------------

wp_register_ability('jovion-assistant/get-acf-fields', [
    'label'       => __('Get ACF fields', 'jovion-assistant'),
    'description' => __('Returns resolved Advanced Custom Fields values for one target — proper values, not raw serialized postmeta. Target is a post_id, or context = user_{id} | term_{id} | option. Omit `field` to get every field on the target; pass a field key or name to get just one. Read-only.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-acf',
    'input_schema' => [
        'type'                 => 'object',
        'additionalProperties' => false,
        'required'             => ['target'],
        'properties' => [
            'target' => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'post_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'A post / page / CPT id.'],
                    'context' => ['type' => 'string', 'description' => 'Non-post target: "user_{id}", "term_{id}", or "option".'],
                ],
            ],
            'field' => ['type' => 'string', 'description' => 'Optional single field key (field_xxx) or name. Omit for all fields on the target.'],
        ],
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'target_resolved' => ['type' => 'string'],
            'fields'          => ['type' => 'array'],
            'notes'           => ['type' => 'array'],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_GetAcfFields', 'run'],
    'permission_callback' => ['Jovion_Assistant_Tools', 'permission_check'],
    'meta' => ['show_in_rest' => true, 'mcp' => ['public' => true], 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
]);

final class Jovion_Assistant_Tool_GetAcfFields {
    public static function run($input) {
        $target = Jovion_Acf_Support::resolve_target(isset($input['target']) ? $input['target'] : []);
        if (is_wp_error($target)) return $target;

        $pid   = $target['id'];
        $notes = [];

        if (!empty($input['field'])) {
            $fo = get_field_object((string) $input['field'], $pid, false, true);
            if (!$fo) {
                return [
                    'target_resolved' => (string) $pid,
                    'fields'          => [],
                    'notes'           => [sprintf(/* translators: 1: field name, 2: where it was looked up */ __('No field "%1$s" found on %2$s.', 'jovion-assistant'), (string) $input['field'], $target['label'])],
                ];
            }
            return [
                'target_resolved' => (string) $pid,
                'fields'          => [Jovion_Acf_Support::field_brief($fo)],
                'notes'           => $notes,
            ];
        }

        $objects = get_field_objects($pid, false, true);
        if (!$objects) {
            $notes[] = sprintf(/* translators: %s: where the fields were looked up */ __('No ACF fields resolve on %s (no field group targets it, or all values are empty).', 'jovion-assistant'), $target['label']);
            return ['target_resolved' => (string) $pid, 'fields' => [], 'notes' => $notes];
        }

        $fields = [];
        foreach ($objects as $fo) {
            $fields[] = Jovion_Acf_Support::field_brief($fo);
        }
        return ['target_resolved' => (string) $pid, 'fields' => $fields, 'notes' => $notes];
    }
}

// ---------------------------------------------------------------------------
// list-acf-field-groups  — READ (schema only, no values)
// ---------------------------------------------------------------------------

wp_register_ability('jovion-assistant/list-acf-field-groups', [
    'label'       => __('List ACF field groups', 'jovion-assistant'),
    'description' => __('Lists Advanced Custom Fields field groups with their fields (key, name, label, type, required) — schema only, no values. Optionally filter to groups whose location applies to a post_type, or that actually apply to a specific post_id. Read-only.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-acf',
    'input_schema' => [
        'type'                 => 'object',
        'additionalProperties' => false,
        'properties' => [
            'post_type' => ['type' => 'string', 'description' => 'Filter to groups whose location rules target this post type.'],
            'post_id'   => ['type' => 'integer', 'minimum' => 1, 'description' => 'Filter to groups that apply to this specific post.'],
        ],
    ],
    'output_schema' => ['type' => 'object', 'properties' => ['count' => ['type' => 'integer'], 'groups' => ['type' => 'array']]],
    'execute_callback'    => ['Jovion_Assistant_Tool_ListAcfFieldGroups', 'run'],
    'permission_callback' => ['Jovion_Assistant_Tools', 'permission_check'],
    'meta' => ['show_in_rest' => true, 'mcp' => ['public' => true], 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
]);

final class Jovion_Assistant_Tool_ListAcfFieldGroups {
    public static function run($input) {
        $args = [];
        if (!empty($input['post_type'])) $args['post_type'] = (string) $input['post_type'];
        if (!empty($input['post_id']))   $args['post_id']   = (int) $input['post_id'];

        $groups = $args ? acf_get_field_groups($args) : acf_get_field_groups();
        $out = [];
        foreach ((array) $groups as $group) {
            $fields = acf_get_fields($group);
            $field_rows = [];
            foreach ((array) $fields as $f) {
                $field_rows[] = Jovion_Acf_Support::field_schema_brief($f);
            }
            $out[] = [
                'key'              => isset($group['key']) ? (string) $group['key'] : '',
                'title'            => isset($group['title']) ? (string) $group['title'] : '',
                'active'           => !isset($group['active']) || (bool) $group['active'],
                'location_summary' => Jovion_Acf_Support::location_summary($group),
                'fields'           => $field_rows,
            ];
        }
        return ['count' => count($out), 'groups' => $out];
    }
}

// ---------------------------------------------------------------------------
// get-acf-field-group  — READ (full export-shaped definition of ONE group)
// ---------------------------------------------------------------------------

wp_register_ability('jovion-assistant/get-acf-field-group', [
    'label'       => __('Get ACF field group', 'jovion-assistant'),
    'description' => __('Returns the FULL export-shaped definition of one ACF field group (settings, location rules, and every field with all its settings) by group key or id. This is the complete definition of the group, in the shape ACF exports it. Read-only.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-acf',
    'input_schema' => [
        'type'                 => 'object',
        'additionalProperties' => false,
        'required'             => ['group'],
        'properties' => [
            'group' => ['type' => 'string', 'description' => 'Field-group key (group_xxx) or numeric post id.'],
        ],
    ],
    'output_schema' => ['type' => 'object'],
    'execute_callback'    => ['Jovion_Assistant_Tool_GetAcfFieldGroup', 'run'],
    'permission_callback' => ['Jovion_Assistant_Tools', 'permission_check'],
    'meta' => ['show_in_rest' => true, 'mcp' => ['public' => true], 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
]);

final class Jovion_Assistant_Tool_GetAcfFieldGroup {
    public static function run($input) {
        $selector = isset($input['group']) ? (string) $input['group'] : '';
        if ($selector === '') {
            return new WP_Error('no_group', __('Provide a field-group key or id.', 'jovion-assistant'));
        }
        $group = acf_get_field_group($selector);
        if (!$group) {
            /* translators: %s: field group name */
            return new WP_Error('group_not_found', sprintf(__('No field group "%s".', 'jovion-assistant'), $selector));
        }
        $group['fields'] = acf_get_fields($group);
        if (function_exists('acf_prepare_field_group_for_export')) {
            $group = acf_prepare_field_group_for_export($group);
        }
        return ['group' => $group];
    }
}
