<?php

namespace WBM\Storage;

defined('ABSPATH') || exit;

/**
 * Database schema manager for WP Backup & Migrator.
 *
 * Handles creation, upgrade, and verification of custom persistence tables:
 * - {prefix}wbm_jobs: Job execution lifecycle, stages, and progress
 * - {prefix}wbm_packages: Completed backup archives and metadata
 * - {prefix}wbm_logs: Structured activity and diagnostic logs
 */
class Schema
{
    /**
     * Database schema version.
     */
    const SCHEMA_VERSION = '1.0.0';

    /**
     * Option key storing installed schema version.
     */
    const SCHEMA_VERSION_OPTION = 'wbm_schema_version';

    /**
     * Table names without prefix.
     */
    const TABLE_JOBS     = 'wbm_jobs';
    const TABLE_PACKAGES = 'wbm_packages';
    const TABLE_LOGS     = 'wbm_logs';

    /**
     * Get full table name with WordPress prefix.
     *
     * @param string $table Short table name constant.
     * @return string
     */
    public static function getTableName($table)
    {
        global $wpdb;
        return $wpdb->prefix . $table;
    }

    /**
     * Install or update database tables using dbDelta().
     *
     * @return array Status report of schema installation.
     */
    public static function install()
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charsetCollate = $wpdb->get_charset_collate();

        $tableJobs     = self::getTableName(self::TABLE_JOBS);
        $tablePackages = self::getTableName(self::TABLE_PACKAGES);
        $tableLogs     = self::getTableName(self::TABLE_LOGS);

        // SQL definition for wbm_jobs table
        $sqlJobs = "CREATE TABLE {$tableJobs} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            job_id varchar(64) NOT NULL,
            package_id varchar(64) DEFAULT NULL,
            name varchar(255) NOT NULL,
            type varchar(32) NOT NULL DEFAULT 'full',
            status varchar(32) NOT NULL DEFAULT 'queued',
            stage varchar(32) NOT NULL DEFAULT 'queued',
            progress_percent float NOT NULL DEFAULT 0.0,
            progress_counters longtext DEFAULT NULL,
            stage_state longtext DEFAULT NULL,
            options longtext DEFAULT NULL,
            error_message text DEFAULT NULL,
            error_code varchar(64) DEFAULT NULL,
            warnings longtext DEFAULT NULL,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            started_at datetime DEFAULT NULL,
            updated_at datetime NOT NULL,
            completed_at datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY job_id (job_id),
            KEY status (status),
            KEY updated_at (updated_at),
            KEY created_at (created_at)
        ) {$charsetCollate};";

        // SQL definition for wbm_packages table
        $sqlPackages = "CREATE TABLE {$tablePackages} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            package_id varchar(64) NOT NULL,
            job_id varchar(64) NOT NULL,
            name varchar(255) NOT NULL,
            type varchar(32) NOT NULL DEFAULT 'full',
            file_name varchar(255) NOT NULL,
            file_path varchar(500) NOT NULL,
            file_size bigint(20) unsigned NOT NULL DEFAULT 0,
            checksum varchar(64) NOT NULL,
            manifest longtext DEFAULT NULL,
            is_valid tinyint(1) NOT NULL DEFAULT 1,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY package_id (package_id),
            KEY job_id (job_id),
            KEY created_at (created_at)
        ) {$charsetCollate};";

        // SQL definition for wbm_logs table
        $sqlLogs = "CREATE TABLE {$tableLogs} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            job_id varchar(64) DEFAULT NULL,
            level varchar(20) NOT NULL DEFAULT 'info',
            stage varchar(32) DEFAULT NULL,
            message text NOT NULL,
            context longtext DEFAULT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY job_id (job_id),
            KEY level (level),
            KEY created_at (created_at)
        ) {$charsetCollate};";

        $deltaJobs     = dbDelta($sqlJobs);
        $deltaPackages = dbDelta($sqlPackages);
        $deltaLogs     = dbDelta($sqlLogs);

        update_option(self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION);

        // Ensure storage directories are set up securely
        self::ensureStorageDirectory();

        return [
            'jobs'     => $deltaJobs,
            'packages' => $deltaPackages,
            'logs'     => $deltaLogs,
            'version'  => self::SCHEMA_VERSION,
        ];
    }

    /**
     * Ensure storage directories exist and are protected.
     *
     * @return string Canonical storage base directory path.
     */
    public static function ensureStorageDirectory()
    {
        $baseDir = null;
        if (defined('WBM_STORAGE_DIR') && WBM_STORAGE_DIR && is_string(WBM_STORAGE_DIR)) {
            $candidate = rtrim(trim(WBM_STORAGE_DIR), '/\\');
            if ($candidate !== '' && strpos($candidate, '..') === false && !is_link($candidate) && is_dir($candidate) && is_writable($candidate)) {
                $realCandidate = realpath($candidate);
                if ($realCandidate !== false && !is_link($realCandidate)) {
                    $baseDir = $realCandidate;
                }
            }
        }

        if ($baseDir === null) {
            $uploadDir = wp_upload_dir();
            $baseDir = !empty($uploadDir['basedir']) ? $uploadDir['basedir'] . '/wbm-backups' : WP_CONTENT_DIR . '/uploads/wbm-backups';
        }

        $subdirs = [
            $baseDir,
            $baseDir . '/packages',
            $baseDir . '/database',
            $baseDir . '/temp',
            $baseDir . '/.locks',
            $baseDir . '/logs',
            $baseDir . '/logs/backup',
            $baseDir . '/logs/restore',
            $baseDir . '/logs/installer',
        ];

        foreach ($subdirs as $dir) {
            if (!file_exists($dir)) {
                wp_mkdir_p($dir);
            }

            // Protect with empty index.php
            $indexFile = $dir . '/index.php';
            if (!file_exists($indexFile)) {
                @file_put_contents($indexFile, "<?php\n// Silence is golden.\n");
            }

            // Protect with .htaccess (Apache / LiteSpeed)
            $htaccessFile = $dir . '/.htaccess';
            if (!file_exists($htaccessFile)) {
                $htaccess = "<IfModule authz_core_module>\n    Require all denied\n</IfModule>\n<IfModule !authz_core_module>\n    Deny from all\n</IfModule>\n";
                @file_put_contents($htaccessFile, $htaccess);
            }

            // Protect with web.config (IIS)
            $webConfigFile = $dir . '/web.config';
            if (!file_exists($webConfigFile)) {
                $webConfig = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n    <system.webServer>\n        <authorization>\n            <deny users=\"*\" />\n        </authorization>\n    </system.webServer>\n</configuration>\n";
                @file_put_contents($webConfigFile, $webConfig);
            }
        }

        return $baseDir;
    }

    /**
     * Check if all required database tables exist.
     *
     * @return bool
     */
    public static function verifyTablesExist()
    {
        global $wpdb;

        $tableJobs     = self::getTableName(self::TABLE_JOBS);
        $tablePackages = self::getTableName(self::TABLE_PACKAGES);
        $tableLogs     = self::getTableName(self::TABLE_LOGS);

        $tables = $wpdb->get_col($wpdb->prepare(
            'SHOW TABLES LIKE %s',
            $wpdb->esc_like($wpdb->prefix . 'wbm_') . '%'
        ));

        return in_array($tableJobs, $tables, true) &&
               in_array($tablePackages, $tables, true) &&
               in_array($tableLogs, $tables, true);
    }
}
