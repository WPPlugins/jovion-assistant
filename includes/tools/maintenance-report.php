<?php
/**
 * JOVION tool: maintenance-report
 *
 * Composable digest that runs site-health + media-audit + seo-inventory
 * and returns one unified report with:
 *   - overall_status: green/yellow/red (worst across all three)
 *   - merged item list sorted by severity
 *   - per-audit summary blocks
 *   - update_check: count of pending plugin/theme/core updates
 *
 * This is the "what's wrong with my site this week?" tool an agency
 * runs across client sites. Output is structured so the chat agent
 * can format it conversationally OR an admin can dump the raw JSON
 * to a status dashboard.
 *
 * Architectural intent: thin composer, not a re-implementer. Each
 * underlying audit owns its detection logic; this tool only orchestrates.
 *
 * @since 1.0.0
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/maintenance-report', [
    'label'       => __('Maintenance report', 'jovion-assistant'),
    'description' => __('Composes site-health + media-audit + seo-inventory + pending-updates into one weekly digest. Returns overall status (green/yellow/red), counts per severity, and a flat severity-sorted list of every issue across all three audits. USE THIS for the weekly maintenance check, monthly client reports, or whenever the admin asks "how is the site doing?" or "what needs my attention?". Lighter alternative: site-health alone for a quick environment check.', 'jovion-assistant'),
    'category'    => 'jovion-assistant-wordpress',
    'input_schema' => [
        'type'                 => 'object',
        'additionalProperties' => false,
        'properties' => [
            'include_seo' => [
                'type'        => 'boolean',
                'default'     => true,
                'description' => 'Include the seo-inventory audit. Disable for environment-only checks on sites where SEO isn\'t a concern.',
            ],
            'include_media' => [
                'type'        => 'boolean',
                'default'     => true,
                'description' => 'Include the media-audit. Disable on sites with huge libraries where the scan adds too much time.',
            ],
            'include_health' => [
                'type'        => 'boolean',
                'default'     => true,
                'description' => 'Include the site-health audit. Disable only in unusual cases (e.g. running maintenance-report as a follow-up to a separate site-health call).',
            ],
            'media_limit' => [
                'type'        => 'integer',
                'minimum'     => 50,
                'maximum'     => 5000,
                'default'     => 500,
                'description' => 'Max media items to scan. Default 500. Lower on huge libraries to keep the report fast.',
            ],
            'seo_post_limit' => [
                'type'        => 'integer',
                'minimum'     => 50,
                'maximum'     => 2000,
                'default'     => 500,
                'description' => 'Max posts to inspect for SEO gaps. Default 500.',
            ],
        ],
    ],
    'output_schema' => [
        'type' => 'object',
        'properties' => [
            'success'        => ['type' => 'boolean'],
            'generated_at'   => ['type' => 'string'],
            'overall_status' => ['type' => 'string'],
            'critical_count' => ['type' => 'integer'],
            'warning_count'  => ['type' => 'integer'],
            'info_count'     => ['type' => 'integer'],
            'items'          => ['type' => 'array'],
            'health'         => ['type' => 'object'],
            'media'          => ['type' => 'object'],
            'seo'            => ['type' => 'object'],
            'updates'        => ['type' => 'object'],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_MaintenanceReport', 'run'],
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

class Jovion_Assistant_Tool_MaintenanceReport {

    public static function run($input) {
        $include_health = (bool) ($input['include_health'] ?? true);
        $include_media  = (bool) ($input['include_media']  ?? true);
        $include_seo    = (bool) ($input['include_seo']    ?? true);

        $health = $include_health ? Jovion_Assistant_Tool_SiteHealth::run([]) : null;
        $media  = $include_media  ? Jovion_Assistant_Tool_MediaAudit::run([
            'limit' => (int) ($input['media_limit'] ?? 500),
        ]) : null;
        $seo    = $include_seo    ? Jovion_Assistant_Tool_SeoInventory::run([
            'limit' => (int) ($input['seo_post_limit'] ?? 500),
        ]) : null;

        // Merge each audit's flat item list. Severity strings are
        // identical across the three tools (info/warning/critical), so
        // no translation needed — just concat.
        $all_items = [];
        foreach ([$health, $media, $seo] as $audit) {
            if (is_array($audit) && isset($audit['summary']['items']) && is_array($audit['summary']['items'])) {
                foreach ($audit['summary']['items'] as $it) {
                    $all_items[] = $it;
                }
            }
        }

        // Severity-sort the merged list. The audits do this internally
        // too, but a fresh sort here handles interleaving cleanly.
        $sev_order = ['critical' => 2, 'warning' => 1, 'info' => 0];
        usort($all_items, function($a, $b) use ($sev_order) {
            $sa = $sev_order[(string) ($a['severity'] ?? 'info')] ?? 0;
            $sb = $sev_order[(string) ($b['severity'] ?? 'info')] ?? 0;
            return $sb - $sa;
        });

        $critical_count = count(array_filter($all_items, function($i){ return ($i['severity'] ?? '') === 'critical'; }));
        $warning_count  = count(array_filter($all_items, function($i){ return ($i['severity'] ?? '') === 'warning'; }));
        $info_count     = count(array_filter($all_items, function($i){ return ($i['severity'] ?? '') === 'info'; }));

        $overall_status = 'green';
        if ($critical_count > 0)      $overall_status = 'red';
        elseif ($warning_count > 0)   $overall_status = 'yellow';

        // Update-check summary lives in site-health under 'updates'.
        // Surface it at the top level too for convenience.
        $updates = is_array($health) && isset($health['updates']) ? $health['updates'] : [];

        return [
            'success'        => true,
            'generated_at'   => gmdate('c'),
            'overall_status' => $overall_status,
            'critical_count' => $critical_count,
            'warning_count'  => $warning_count,
            'info_count'     => $info_count,
            'items'          => $all_items,
            'health'         => is_array($health) ? ($health['summary'] ?? null) : null,
            'media'          => is_array($media)  ? ($media['summary']  ?? null) : null,
            'seo'            => is_array($seo)    ? ($seo['summary']    ?? null) : null,
            'updates'        => $updates,
        ];
    }
}
