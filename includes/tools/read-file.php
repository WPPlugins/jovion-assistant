<?php
/**
 * JOVION tool: read-file
 *
 * Reads a file from the WordPress install and returns its contents as
 * UTF-8 text or base64 (auto-detected based on whether the bytes are
 * valid UTF-8).
 *
 * @copyright 2026 JOVIONWP
 * @license   GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

wp_register_ability('jovion-assistant/read-file', [
    'label'              => __('Read file', 'jovion-assistant'),
    'description'        => __('Reads the contents of a file under the WordPress install. Returns UTF-8 text when possible; binary files are returned as base64.', 'jovion-assistant'),
    'category'           => 'jovion-assistant-filesystem',
    'input_schema'       => [
        'type'       => 'object',
        'required'   => ['path'],
        'additionalProperties' => false,
        'properties' => [
            'path' => [
                'type'        => 'string',
                'description' => 'File path. Relative paths resolve from the WordPress root (ABSPATH).',
                'minLength'   => 1,
            ],
        ],
    ],
    'output_schema'      => [
        'type' => 'object',
        'properties' => [
            'path'       => ['type' => 'string'],
            'size'       => ['type' => 'integer'],
            'encoding'   => ['type' => 'string', 'enum' => ['utf-8', 'base64']],
            'content'    => ['type' => 'string'],
        ],
    ],
    'execute_callback'    => ['Jovion_Assistant_Tool_ReadFile', 'run'],
    'permission_callback' => ['Jovion_Assistant_Tools', 'permission_check'],
    'meta'                => [
        'show_in_rest' => true,
        'mcp'          => ['public' => true],
        'annotations'  => [
            'readonly'    => true,
            'destructive' => false,
            'idempotent'  => true,
        ],
    ],
]);

/**
 * Implementation. Wrapped in a class to avoid global function-name
 * collisions and keep tool logic discoverable under one namespace.
 */
class Jovion_Assistant_Tool_ReadFile {

    public static function run($input) {
        $resolved = Jovion_Assistant_Tools::resolve_path((string) $input['path'], true);
        if (is_wp_error($resolved)) return $resolved;

        if (is_dir($resolved)) {
            return new WP_Error(
                'is_directory',
                /* translators: %s: file or plugin path */
                sprintf(__('Path is a directory, not a file: %s', 'jovion-assistant'), $resolved)
            );
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- this tool exists to read the file it was asked for; the path is already resolved and confined.
        $bytes = @file_get_contents($resolved);
        if ($bytes === false) {
            return new WP_Error(
                'read_failed',
                /* translators: %s: file or plugin path */
                sprintf(__('Could not read file: %s', 'jovion-assistant'), $resolved)
            );
        }

        // M6.29.24: strip credentials out of config files before they leave.
        //
        // Whatever this tool returns is fed to the agent, which means it is
        // transmitted to whichever AI provider is configured — Gemini, OpenAI,
        // Anthropic, or a local model. wp-config.php holds the database
        // password and every auth salt, and reading it is a perfectly ordinary
        // thing to ask JOVION to do while debugging.
        //
        // The structure is what makes the file useful to read, not the secret
        // values, so the values are replaced and everything else is left
        // intact. This narrows what an admin can leak by accident; it is not a
        // barrier against a determined admin, who can open the file on the
        // server anyway.
        $bytes = self::redact_secrets($resolved, $bytes);

        // Decide encoding: if the bytes are valid UTF-8 and contain no NULs,
        // return as text. Otherwise base64.
        $is_utf8 = (strpos($bytes, "\0") === false) && self::looks_utf8($bytes);
        if ($is_utf8) {
            return [
                'path'     => $resolved,
                'size'     => strlen($bytes),
                'encoding' => 'utf-8',
                'content'  => $bytes,
            ];
        }
        return [
            'path'     => $resolved,
            'size'     => strlen($bytes),
            'encoding' => 'base64',
            'content'  => base64_encode($bytes),
        ];
    }

    /**
     * Cheap UTF-8 validity check. mb_check_encoding is the preferred test
     * when mbstring is available; falls back to a regex.
     */
    /**
     * Replace credential values in config files with a placeholder.
     *
     * Applies to wp-config.php and .env-style files only; every other file is
     * returned byte-for-byte. Matches define('DB_PASSWORD', '...'), the auth
     * salts, and KEY/SECRET/TOKEN/PASSWORD-suffixed constants, plus KEY=value
     * lines in .env files.
     *
     * @since 1.0.0
     */
    private static function redact_secrets(string $path, string $bytes): string {
        $name = strtolower(basename($path));
        $is_config = ($name === 'wp-config.php' || $name === 'wp-config-sample.php'
                      || $name === '.env' || strpos($name, '.env.') === 0);
        if (!$is_config) {
            return $bytes;
        }
        $mask = '[redacted by JOVION — value not sent to the AI provider]';

        // define('DB_PASSWORD', 'secret');  /  define( "AUTH_KEY", "..." );
        $bytes = preg_replace_callback(
            '/(define\s*\(\s*[\'"])([A-Z0-9_]*(?:KEY|SALT|SECRET|TOKEN|PASSWORD|PASS|USER|DB_NAME)[A-Z0-9_]*)([\'"]\s*,\s*)([\'"])(.*?)(\4\s*\))/s',
            function ($m) use ($mask) { return $m[1] . $m[2] . $m[3] . $m[4] . $mask . $m[6]; },
            $bytes
        );

        // .env style: SECRET_KEY=value
        $bytes = preg_replace(
            '/^([A-Z0-9_]*(?:KEY|SECRET|TOKEN|PASSWORD|PASS)[A-Z0-9_]*\s*=\s*)(.+)$/mi',
            '$1' . $mask,
            $bytes
        );

        return $bytes;
    }

    private static function looks_utf8(string $s): bool {
        if (function_exists('mb_check_encoding')) {
            return mb_check_encoding($s, 'UTF-8');
        }
        return (bool) preg_match('//u', $s);
    }
}
