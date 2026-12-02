<?php

namespace WBM\Archive;

defined('ABSPATH') || exit;

/**
 * Manifest generator for WP Backup & Migrator archive packages.
 *
 * Generates structured, standard manifest.json metadata containing package version,
 * source environment details, database metadata, files inventory, and SHA-256 checksums.
 * Never includes database passwords, authentication salts, or sensitive secrets.
 */
class ManifestGenerator
{
    /**
     * Manifest format version specification.
     *
     * @var string
     */
    const MANIFEST_VERSION = '1.0.0';

    /**
     * Generate structured manifest array.
     *
     * @param array $state   Active archive state array.
     * @param array $entries List of archive file entries (each: name, size, sha256).
     * @return array
     */
    public static function generate(array $state, array $entries)
    {
        global $wpdb;

        $dbVersion = null;
        if (isset($wpdb) && is_object($wpdb) && method_exists($wpdb, 'db_version')) {
            $dbVersion = $wpdb->db_version();
        }

        $tablePrefix = isset($wpdb->prefix) ? $wpdb->prefix : 'wp_';
        $hasDatabase = !empty($state['include_database']);
        $hasFiles = !empty($state['include_files']);

        $dbMeta = null;
        if ($hasDatabase && isset($state['db_meta']) && is_array($state['db_meta'])) {
            $dbMeta = [
                'entry_name'   => 'database.sql',
                'size_bytes'   => isset($state['db_meta']['size_bytes']) ? (int) $state['db_meta']['size_bytes'] : 0,
                'sha256'       => isset($state['db_meta']['sha256']) ? (string) $state['db_meta']['sha256'] : '',
                'tables_count' => isset($state['db_meta']['tables_count']) ? (int) $state['db_meta']['tables_count'] : 0,
                'rows_count'   => isset($state['db_meta']['rows_count']) ? (int) $state['db_meta']['rows_count'] : 0,
            ];
        }

        return [
            'manifest_version' => self::MANIFEST_VERSION,
            'plugin_version'   => defined('WBM_VERSION') ? WBM_VERSION : '0.1.0-alpha',
            'created_at'       => gmdate('c'),
            'source_site'      => [
                'url'          => site_url(),
                'home_url'     => home_url(),
                'wp_version'   => get_bloginfo('version'),
                'php_version'  => PHP_VERSION,
                'db_version'   => $dbVersion,
                'table_prefix' => $tablePrefix,
            ],
            'package'          => [
                'compression'    => isset($state['compression']) ? $state['compression'] : 'deflate',
                'has_database'   => $hasDatabase,
                'has_files'      => $hasFiles,
                'database'       => $dbMeta,
                'filesystem'     => [
                    'total_entries' => count($entries),
                    'total_bytes'   => isset($state['processed_bytes']) ? (int) $state['processed_bytes'] : 0,
                    'skipped_count' => isset($state['skipped_count']) ? (int) $state['skipped_count'] : 0,
                ],
                'warnings'       => isset($state['warnings']) ? $state['warnings'] : [],
            ],
            'entries'          => $entries,
        ];
    }
}
