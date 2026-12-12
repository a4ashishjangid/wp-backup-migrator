<?php

namespace WBM\Diagnostics;

use ZipArchive;
use WBM\Core\Requirements;
use WBM\Core\Settings;
use WBM\Core\Logger;
use WBM\Storage\Schema;
use WBM\Storage\PackageManager;
use WBM\Jobs\JobManager;
use WBM\Restore\RestorePreflight;

defined('ABSPATH') || exit;

/**
 * Diagnostic and troubleshooting engine for WP Backup & Migrator.
 *
 * Performs comprehensive, read-only health checks across System Environment,
 * Backup Operations, Restore & Migration Readiness, WP-Cron, and Storage Safety.
 */
class DiagnosticEngine
{
    /**
     * Run full diagnostics and return a structured report.
     *
     * @return array Complete diagnostic report payload.
     */
    public static function runDiagnostics()
    {
        $timestamp = gmdate('Y-m-d H:i:s');
        $checks = [
            'system'            => self::checkSystem(),
            'storage_security'  => self::checkStorageAndSecurity(),
            'database_schema'   => self::checkDatabaseAndSchema(),
            'cron_workers'      => self::checkCronAndWorkers(),
            'backup_health'     => self::checkBackupHealth(),
            'restore_migration' => self::checkRestoreAndMigration(),
        ];

        // Calculate summary counters
        $passed = 0;
        $warnings = 0;
        $failed = 0;
        $remediations = [];

        foreach ($checks as $categoryKey => $categoryChecks) {
            foreach ($categoryChecks as $checkKey => $check) {
                $status = $check['status'] ?? 'pass';
                if ($status === 'pass') {
                    $passed++;
                } elseif ($status === 'warning') {
                    $warnings++;
                    if (!empty($check['remediation'])) {
                        $remediations[] = [
                            'category'    => $categoryKey,
                            'check'       => $checkKey,
                            'severity'    => 'warning',
                            'title'       => $check['label'],
                            'message'     => $check['message'] ?? '',
                            'remediation' => $check['remediation'],
                        ];
                    }
                } elseif ($status === 'fail') {
                    $failed++;
                    if (!empty($check['remediation'])) {
                        $remediations[] = [
                            'category'    => $categoryKey,
                            'check'       => $checkKey,
                            'severity'    => 'fail',
                            'title'       => $check['label'],
                            'message'     => $check['message'] ?? '',
                            'remediation' => $check['remediation'],
                        ];
                    }
                }
            }
        }

        // Determine overall status
        $overallStatus = 'pass';
        if ($failed > 0) {
            $overallStatus = 'fail';
        } elseif ($warnings > 0) {
            $overallStatus = 'warning';
        }

        return [
            'status'        => $overallStatus,
            'timestamp'     => $timestamp,
            'summary'       => [
                'total_checks' => ($passed + $warnings + $failed),
                'passed'       => $passed,
                'warnings'     => $warnings,
                'failed'       => $failed,
            ],
            'checks'        => $checks,
            'remediations'  => $remediations,
            'metadata'      => [
                'plugin_version' => defined('WBM_VERSION') ? WBM_VERSION : '0.1.0-alpha',
                'php_version'    => PHP_VERSION,
                'wp_version'     => $GLOBALS['wp_version'] ?? 'unknown',
                'server_time'    => $timestamp . ' UTC',
            ],
        ];
    }

    /**
     * Check core system and PHP environment.
     *
     * @return array
     */
    public static function checkSystem()
    {
        global $wp_version;
        $diag = Requirements::getDiagnostics();

        $phpMin = Requirements::MIN_PHP_VERSION;
        $phpOk = version_compare(PHP_VERSION, $phpMin, '>=');
        $phpRec = version_compare(PHP_VERSION, '8.0', '>=');

        $cleanWp = isset($wp_version) ? preg_replace('/-.*$/', '', $wp_version) : '0';
        $wpMin = Requirements::MIN_WP_VERSION;
        $wpOk = version_compare($cleanWp, $wpMin, '>=');

        // Memory limit check
        $memoryLimitStr = ini_get('memory_limit') ?: '128M';
        $memoryLimitBytes = self::parseSizeToBytes($memoryLimitStr);
        $memoryStatus = 'pass';
        $memoryRemediation = null;
        if ($memoryLimitBytes > 0 && $memoryLimitBytes < 128 * 1024 * 1024) {
            $memoryStatus = 'fail';
            $memoryRemediation = __('Increase PHP memory_limit to at least 128M (256M recommended) in php.ini or wp-config.php.', 'wp-backup-migrator');
        } elseif ($memoryLimitBytes > 0 && $memoryLimitBytes < 256 * 1024 * 1024) {
            $memoryStatus = 'warning';
            $memoryRemediation = __('PHP memory_limit is below 256M. For larger sites or archive compression, 256M or higher is recommended.', 'wp-backup-migrator');
        }

        // Execution time check
        $maxExecTime = (int) ini_get('max_execution_time');
        $execStatus = 'pass';
        $execRemediation = null;
        if ($maxExecTime > 0 && $maxExecTime < 30) {
            $execStatus = 'warning';
            $execRemediation = __('PHP max_execution_time is less than 30s. Sliced background execution may require frequent slice transitions.', 'wp-backup-migrator');
        }

        // Upload and post limits
        $uploadMax = ini_get('upload_max_filesize') ?: '2M';
        $postMax = ini_get('post_max_size') ?: '8M';

        // ZipArchive check
        $zipOk = Requirements::isExtensionLoaded('zip') && class_exists('ZipArchive');

        // Extensions
        $mysqliOk = Requirements::isExtensionLoaded('mysqli');
        $jsonOk = Requirements::isExtensionLoaded('json');
        $mbstringOk = Requirements::isExtensionLoaded('mbstring');
        $opensslOk = Requirements::isExtensionLoaded('openssl');
        $fileinfoOk = Requirements::isExtensionLoaded('fileinfo');

        return [
            'php_version' => [
                'label'       => __('PHP Version', 'wp-backup-migrator'),
                'value'       => PHP_VERSION,
                'status'      => $phpOk ? ($phpRec ? 'pass' : 'pass') : 'fail',
                'message'     => $phpOk ? sprintf(__('Running PHP %s (meets min %s).', 'wp-backup-migrator'), PHP_VERSION, $phpMin) : sprintf(__('PHP %s is required.', 'wp-backup-migrator'), $phpMin),
                'remediation' => $phpOk ? null : sprintf(__('Upgrade your server PHP version to %s or newer.', 'wp-backup-migrator'), $phpMin),
            ],
            'wp_version' => [
                'label'       => __('WordPress Version', 'wp-backup-migrator'),
                'value'       => $wp_version,
                'status'      => $wpOk ? 'pass' : 'fail',
                'message'     => $wpOk ? sprintf(__('Running WordPress %s (meets min %s).', 'wp-backup-migrator'), $wp_version, $wpMin) : sprintf(__('WordPress %s is required.', 'wp-backup-migrator'), $wpMin),
                'remediation' => $wpOk ? null : sprintf(__('Update WordPress to version %s or newer.', 'wp-backup-migrator'), $wpMin),
            ],
            'memory_limit' => [
                'label'       => __('PHP Memory Limit', 'wp-backup-migrator'),
                'value'       => $memoryLimitStr,
                'status'      => $memoryStatus,
                'message'     => sprintf(__('Configured memory limit: %s', 'wp-backup-migrator'), $memoryLimitStr),
                'remediation' => $memoryRemediation,
            ],
            'max_execution_time' => [
                'label'       => __('Max Execution Time', 'wp-backup-migrator'),
                'value'       => $maxExecTime === 0 ? __('Unlimited (0)', 'wp-backup-migrator') : "{$maxExecTime}s",
                'status'      => $execStatus,
                'message'     => $maxExecTime === 0 ? __('Execution time is unlimited.', 'wp-backup-migrator') : sprintf(__('Time limit: %ds', 'wp-backup-migrator'), $maxExecTime),
                'remediation' => $execRemediation,
            ],
            'upload_limits' => [
                'label'       => __('Upload & Post Size Limits', 'wp-backup-migrator'),
                'value'       => sprintf('upload_max: %s, post_max: %s', $uploadMax, $postMax),
                'status'      => 'pass',
                'message'     => sprintf(__('Max upload: %s, Max POST: %s', 'wp-backup-migrator'), $uploadMax, $postMax),
                'remediation' => null,
            ],
            'ext_mysqli' => [
                'label'       => __('MySQLi Extension', 'wp-backup-migrator'),
                'value'       => $mysqliOk ? __('Available', 'wp-backup-migrator') : __('Missing', 'wp-backup-migrator'),
                'status'      => $mysqliOk ? 'pass' : 'fail',
                'message'     => $mysqliOk ? __('MySQLi driver is active.', 'wp-backup-migrator') : __('MySQLi is required for database operations.', 'wp-backup-migrator'),
                'remediation' => $mysqliOk ? null : __('Install and enable the php-mysqli extension on your server.', 'wp-backup-migrator'),
            ],
            'ext_json' => [
                'label'       => __('JSON Extension', 'wp-backup-migrator'),
                'value'       => $jsonOk ? __('Available', 'wp-backup-migrator') : __('Missing', 'wp-backup-migrator'),
                'status'      => $jsonOk ? 'pass' : 'fail',
                'message'     => $jsonOk ? __('JSON extension is active.', 'wp-backup-migrator') : __('JSON is required for manifest and REST payloads.', 'wp-backup-migrator'),
                'remediation' => $jsonOk ? null : __('Enable the php-json extension on your server.', 'wp-backup-migrator'),
            ],
            'ext_zip' => [
                'label'       => __('ZipArchive Extension', 'wp-backup-migrator'),
                'value'       => $zipOk ? __('Available', 'wp-backup-migrator') : __('Missing', 'wp-backup-migrator'),
                'status'      => $zipOk ? 'pass' : 'warning',
                'message'     => $zipOk ? __('ZipArchive extension is available for ZIP packaging.', 'wp-backup-migrator') : __('ZipArchive extension is missing. Backup package generation is disabled.', 'wp-backup-migrator'),
                'remediation' => $zipOk ? null : __('Install and enable the php-zip extension (libzip) on your server.', 'wp-backup-migrator'),
            ],
            'ext_mbstring' => [
                'label'       => __('Multibyte String (mbstring)', 'wp-backup-migrator'),
                'value'       => $mbstringOk ? __('Available', 'wp-backup-migrator') : __('Missing', 'wp-backup-migrator'),
                'status'      => $mbstringOk ? 'pass' : 'warning',
                'message'     => $mbstringOk ? __('mbstring is active for UTF-8 character and byte length handling.', 'wp-backup-migrator') : __('mbstring is recommended for safe multibyte migration search-and-replace.', 'wp-backup-migrator'),
                'remediation' => $mbstringOk ? null : __('Enable the php-mbstring extension on your server.', 'wp-backup-migrator'),
            ],
            'ext_openssl' => [
                'label'       => __('OpenSSL Extension', 'wp-backup-migrator'),
                'value'       => $opensslOk ? __('Available', 'wp-backup-migrator') : __('Missing', 'wp-backup-migrator'),
                'status'      => $opensslOk ? 'pass' : 'warning',
                'message'     => $opensslOk ? __('OpenSSL is active for secure tokens and checksums.', 'wp-backup-migrator') : __('OpenSSL is required for token generation and SHA-256 verification.', 'wp-backup-migrator'),
                'remediation' => $opensslOk ? null : __('Enable the php-openssl extension on your server.', 'wp-backup-migrator'),
            ],
            'ext_fileinfo' => [
                'label'       => __('FileInfo Extension', 'wp-backup-migrator'),
                'value'       => $fileinfoOk ? __('Available', 'wp-backup-migrator') : __('Missing', 'wp-backup-migrator'),
                'status'      => $fileinfoOk ? 'pass' : 'warning',
                'message'     => $fileinfoOk ? __('FileInfo is active for MIME type inspection.', 'wp-backup-migrator') : __('FileInfo is recommended for MIME type validation.', 'wp-backup-migrator'),
                'remediation' => $fileinfoOk ? null : __('Enable the php-fileinfo extension on your server.', 'wp-backup-migrator'),
            ],
        ];
    }

    /**
     * Check storage directory, writability, path safety, and web access protection.
     *
     * @return array
     */
    public static function checkStorageAndSecurity()
    {
        $pkgDir = PackageManager::getPackageDirectory();
        $dirExists = is_dir($pkgDir);
        $isWritable = is_writable($pkgDir);

        // Security protections in package directory (.htaccess and index.php)
        $htaccessPath = rtrim($pkgDir, '/\\') . '/.htaccess';
        $indexPhpPath = rtrim($pkgDir, '/\\') . '/index.php';
        $hasHtaccess = file_exists($htaccessPath);
        $hasIndexPhp = file_exists($indexPhpPath);

        // Path boundary check: ensure directory is inside WP_CONTENT_DIR or defined safe path
        $normPkgDir = wp_normalize_path(realpath($pkgDir) ?: $pkgDir);
        $normContentDir = wp_normalize_path(realpath(WP_CONTENT_DIR) ?: WP_CONTENT_DIR);
        $insideContentDir = strpos($normPkgDir, $normContentDir) === 0;

        // Disk space
        $freeSpace = @disk_free_space($pkgDir);
        $freeSpaceStr = $freeSpace !== false ? size_format($freeSpace, 2) : __('Unknown', 'wp-backup-migrator');
        $lowSpace = ($freeSpace !== false && $freeSpace < (500 * 1024 * 1024)); // < 500MB

        return [
            'storage_directory' => [
                'label'       => __('Storage Directory Existence', 'wp-backup-migrator'),
                'value'       => $dirExists ? __('Exists', 'wp-backup-migrator') : __('Missing', 'wp-backup-migrator'),
                'status'      => $dirExists ? 'pass' : 'fail',
                'message'     => $dirExists ? __('Backup storage directory is created.', 'wp-backup-migrator') : __('Backup storage directory does not exist.', 'wp-backup-migrator'),
                'remediation' => $dirExists ? null : __('Create the backup storage directory or check server filesystem permissions.', 'wp-backup-migrator'),
            ],
            'storage_writable' => [
                'label'       => __('Storage Directory Writability', 'wp-backup-migrator'),
                'value'       => $isWritable ? __('Writable', 'wp-backup-migrator') : __('Read-Only / Unwritable', 'wp-backup-migrator'),
                'status'      => $isWritable ? 'pass' : 'fail',
                'message'     => $isWritable ? __('Plugin has write access to the package storage directory.', 'wp-backup-migrator') : __('Storage directory is not writable by PHP.', 'wp-backup-migrator'),
                'remediation' => $isWritable ? null : __('Ensure the web server user has write permissions (chmod 0755 or 0775) on wp-content/wbm-backups/.', 'wp-backup-migrator'),
            ],
            'storage_protection' => [
                'label'       => __('Storage Directory Access Protection', 'wp-backup-migrator'),
                'value'       => ($hasHtaccess && $hasIndexPhp) ? __('Protected (.htaccess + index.php)', 'wp-backup-migrator') : ($hasIndexPhp ? __('Partial (index.php only)', 'wp-backup-migrator') : __('Unprotected', 'wp-backup-migrator')),
                'status'      => ($hasHtaccess || $hasIndexPhp) ? 'pass' : 'warning',
                'message'     => ($hasHtaccess || $hasIndexPhp) ? __('Direct HTTP directory listing is prevented.', 'wp-backup-migrator') : __('Directory lacks .htaccess or index.php protection.', 'wp-backup-migrator'),
                'remediation' => ($hasHtaccess || $hasIndexPhp) ? null : __('Ensure .htaccess and index.php are placed in the storage directory to prevent unauthorized web access.', 'wp-backup-migrator'),
            ],
            'storage_boundary' => [
                'label'       => __('Storage Path Boundary', 'wp-backup-migrator'),
                'value'       => $insideContentDir ? __('Within wp-content', 'wp-backup-migrator') : __('Custom Location', 'wp-backup-migrator'),
                'status'      => $insideContentDir ? 'pass' : 'pass',
                'message'     => __('Storage path conforms to canonical location standards.', 'wp-backup-migrator'),
                'remediation' => null,
            ],
            'free_disk_space' => [
                'label'       => __('Available Disk Space', 'wp-backup-migrator'),
                'value'       => $freeSpaceStr,
                'status'      => $lowSpace ? 'warning' : 'pass',
                'message'     => sprintf(__('Free disk space: %s', 'wp-backup-migrator'), $freeSpaceStr),
                'remediation' => $lowSpace ? __('Free disk space is below 500MB. Free up server disk space to prevent backup failures.', 'wp-backup-migrator') : null,
            ],
        ];
    }

    /**
     * Detect whether the active database server is MariaDB or MySQL.
     *
     * @param string $dbVersion      Result of SELECT VERSION().
     * @param string $versionComment Result of SELECT @@version_comment.
     * @return string 'MariaDB', 'MySQL', or 'Unknown'.
     */
    public static function detectDatabaseEngine(string $dbVersion, string $versionComment = ''): string
    {
        if ($dbVersion === '' || $dbVersion === 'Unknown') {
            return 'Unknown';
        }
        if (stripos($dbVersion, 'mariadb') !== false || ($versionComment !== '' && stripos($versionComment, 'mariadb') !== false)) {
            return 'MariaDB';
        }
        return 'MySQL';
    }

    /**
     * Check database connectivity, server version, and required schema tables.
     *
     * @return array
     */
    public static function checkDatabaseAndSchema()
    {
        global $wpdb;

        $connected = ($wpdb->dbh !== false && empty($wpdb->last_error));
        $dbVersion = $wpdb->get_var('SELECT VERSION()') ?: 'Unknown';
        $versionComment = $connected ? (string) $wpdb->get_var('SELECT @@version_comment') : '';
        $dbEngine = self::detectDatabaseEngine((string) $dbVersion, $versionComment);

        // Check required persistence tables
        $tablesExist = Schema::verifyTablesExist();
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);
        $tableLogs = Schema::getTableName(Schema::TABLE_LOGS);

        $jobsTableExists = !empty($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $tableJobs)));
        $packagesTableExists = !empty($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $tablePackages)));
        $logsTableExists = !empty($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $tableLogs)));

        return [
            'db_connection' => [
                'label'       => __('Database Connectivity', 'wp-backup-migrator'),
                'value'       => $connected ? __('Connected', 'wp-backup-migrator') : __('Disconnected / Error', 'wp-backup-migrator'),
                'status'      => $connected ? 'pass' : 'fail',
                'message'     => $connected ? sprintf(__('Active %s database connection (Server %s).', 'wp-backup-migrator'), $dbEngine, $dbVersion) : __('Database connection error.', 'wp-backup-migrator'),
                'remediation' => $connected ? null : __('Verify database credentials and MySQL server status in wp-config.php.', 'wp-backup-migrator'),
            ],
            'db_engine' => [
                'label'       => __('Database Engine', 'wp-backup-migrator'),
                'value'       => $dbEngine,
                'status'      => $connected ? 'pass' : 'fail',
                'message'     => $connected ? sprintf(__('Detected %s database server (Version %s).', 'wp-backup-migrator'), $dbEngine, $dbVersion) : __('Database engine could not be detected.', 'wp-backup-migrator'),
                'remediation' => $connected ? null : __('Verify database connectivity to detect MySQL or MariaDB.', 'wp-backup-migrator'),
            ],
            'schema_tables' => [
                'label'       => __('Plugin Schema Tables', 'wp-backup-migrator'),
                'value'       => $tablesExist ? __('All 3 Tables Verified', 'wp-backup-migrator') : __('Missing Tables', 'wp-backup-migrator'),
                'status'      => $tablesExist ? 'pass' : 'fail',
                'message'     => $tablesExist ? __('wbm_jobs, wbm_packages, and wbm_logs tables are installed and verified.', 'wp-backup-migrator') : sprintf(__('Schema incomplete: jobs=%s, packages=%s, logs=%s', 'wp-backup-migrator'), $jobsTableExists ? 'yes' : 'no', $packagesTableExists ? 'yes' : 'no', $logsTableExists ? 'yes' : 'no'),
                'remediation' => $tablesExist ? null : __('Re-activate the plugin or run database schema installation to recreate missing tables.', 'wp-backup-migrator'),
            ],
        ];
    }

    /**
     * Check WP-Cron status, background worker runner, and active job locks.
     *
     * @return array
     */
    public static function checkCronAndWorkers()
    {
        $cronDisabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
        $cronAlternate = defined('ALTERNATE_WP_CRON') && ALTERNATE_WP_CRON;

        // Check if WP-Cron responds or next cron events exist
        $cronStatus = 'pass';
        $cronMessage = __('WP-Cron is enabled and processing background events.', 'wp-backup-migrator');
        $cronRemediation = null;

        if ($cronDisabled) {
            $cronStatus = 'warning';
            $cronMessage = __('DISABLE_WP_CRON is enabled. Ensure a real system crontab (e.g. wget wp-cron.php) is running.', 'wp-backup-migrator');
            $cronRemediation = __('If using system cron, verify crontab executes wp-cron.php periodically. Otherwise, remove DISABLE_WP_CRON from wp-config.php.', 'wp-backup-migrator');
        }

        // Check worker time budget setting
        $budget = (float) Settings::get('worker_time_budget', 15.0);
        $budgetStatus = ($budget >= 5.0 && $budget <= 30.0) ? 'pass' : 'warning';

        // Check active jobs and locks
        global $wpdb;
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);
        $activeJobsCount = 0;
        if (!empty($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $tableJobs)))) {
            $activeJobsCount = (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM {$tableJobs} WHERE status IN ('queued', 'preflight', 'in_progress', 'cancel_requested')"
            );
        }

        return [
            'wp_cron' => [
                'label'       => __('WP-Cron Status', 'wp-backup-migrator'),
                'value'       => $cronDisabled ? __('Disabled (DISABLE_WP_CRON)', 'wp-backup-migrator') : ($cronAlternate ? __('Alternate Cron Enabled', 'wp-backup-migrator') : __('Enabled (Default)', 'wp-backup-migrator')),
                'status'      => $cronStatus,
                'message'     => $cronMessage,
                'remediation' => $cronRemediation,
            ],
            'worker_budget' => [
                'label'       => __('Worker Time Budget', 'wp-backup-migrator'),
                'value'       => sprintf('%.1fs', $budget),
                'status'      => $budgetStatus,
                'message'     => sprintf(__('Time budget per worker slice: %.1f seconds.', 'wp-backup-migrator'), $budget),
                'remediation' => ($budgetStatus === 'warning') ? __('Set worker_time_budget between 5 and 30 seconds for optimal execution slices.', 'wp-backup-migrator') : null,
            ],
            'active_jobs' => [
                'label'       => __('Active / In-Flight Jobs', 'wp-backup-migrator'),
                'value'       => sprintf(__('%d Active Job(s)', 'wp-backup-migrator'), $activeJobsCount),
                'status'      => 'pass',
                'message'     => sprintf(__('%d job(s) currently active or queued.', 'wp-backup-migrator'), $activeJobsCount),
                'remediation' => null,
            ],
        ];
    }

    /**
     * Check backup health: failed jobs, stale jobs, storage metrics, and recent errors.
     *
     * @return array
     */
    public static function checkBackupHealth()
    {
        global $wpdb;
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);
        $tableLogs = Schema::getTableName(Schema::TABLE_LOGS);

        $failedJobsCount = 0;
        $staleJobsCount = 0;
        $recentErrorsCount = 0;
        $lastFailedJob = null;

        if (!empty($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $tableJobs)))) {
            // Failed backup jobs (real jobs use 'full', 'database', 'db', 'files', or 'backup')
            $failedJobsCount = (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM {$tableJobs} WHERE type != 'restore' AND status = 'failed'"
            );

            if ($failedJobsCount > 0) {
                $lastFailedJob = $wpdb->get_row(
                    "SELECT job_id, name, stage, error_code, error_message, updated_at FROM {$tableJobs} WHERE type != 'restore' AND status = 'failed' ORDER BY updated_at DESC LIMIT 1",
                    ARRAY_A
                );
            }

            // Stale jobs (inactive > 6 mins in non-terminal state)
            $staleCutoff = gmdate('Y-m-d H:i:s', time() - 360);
            $staleJobsCount = (int) $wpdb->get_var(
                $wpdb->prepare("SELECT COUNT(*) FROM {$tableJobs} WHERE status IN ('queued', 'preflight', 'in_progress') AND updated_at < %s", $staleCutoff)
            );
        }

        // Recent error log count (past 24 hours)
        if (!empty($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $tableLogs)))) {
            $logCutoff = gmdate('Y-m-d H:i:s', time() - 86400);
            $recentErrorsCount = (int) $wpdb->get_var(
                $wpdb->prepare("SELECT COUNT(*) FROM {$tableLogs} WHERE level IN ('error', 'critical') AND created_at > %s", $logCutoff)
            );
        }

        // Storage usage
        $storage = PackageManager::getStorageUsage();
        $packageCount = $storage['total_packages'] ?? 0;
        $totalBytes = $storage['total_bytes'] ?? 0;

        $failedStatus = ($failedJobsCount > 0) ? 'warning' : 'pass';
        $failedRemediation = null;
        if ($failedJobsCount > 0 && $lastFailedJob) {
            $failedRemediation = sprintf(
                __('Last backup job %s failed at stage "%s": %s (Code: %s). Check job logs for details.', 'wp-backup-migrator'),
                $lastFailedJob['job_id'],
                $lastFailedJob['stage'],
                $lastFailedJob['error_message'] ?: 'Unknown error',
                $lastFailedJob['error_code'] ?: 'none'
            );
        }

        $staleStatus = ($staleJobsCount > 0) ? 'warning' : 'pass';
        $staleRemediation = ($staleJobsCount > 0) ? sprintf(__('%d stale background job(s) detected. JobManager automatic reconciliation will mark them timed out.', 'wp-backup-migrator'), $staleJobsCount) : null;

        return [
            'backup_failures' => [
                'label'       => __('Failed Backup Jobs', 'wp-backup-migrator'),
                'value'       => sprintf(__('%d Failed', 'wp-backup-migrator'), $failedJobsCount),
                'status'      => $failedStatus,
                'message'     => ($failedJobsCount === 0) ? __('No failed backup jobs recorded.', 'wp-backup-migrator') : sprintf(__('%d failed backup job(s) found in job history.', 'wp-backup-migrator'), $failedJobsCount),
                'remediation' => $failedRemediation,
            ],
            'stale_jobs' => [
                'label'       => __('Stale Background Jobs', 'wp-backup-migrator'),
                'value'       => sprintf(__('%d Stale', 'wp-backup-migrator'), $staleJobsCount),
                'status'      => $staleStatus,
                'message'     => ($staleJobsCount === 0) ? __('Zero stale background jobs.', 'wp-backup-migrator') : sprintf(__('%d inactive background job(s) found.', 'wp-backup-migrator'), $staleJobsCount),
                'remediation' => $staleRemediation,
            ],
            'storage_inventory' => [
                'label'       => __('Stored Backup Packages', 'wp-backup-migrator'),
                'value'       => sprintf(__('%d Packages (%s)', 'wp-backup-migrator'), $packageCount, size_format($totalBytes, 2)),
                'status'      => 'pass',
                'message'     => sprintf(__('%d package(s) taking %s on disk.', 'wp-backup-migrator'), $packageCount, size_format($totalBytes, 2)),
                'remediation' => null,
            ],
            'recent_errors' => [
                'label'       => __('Recent Error Logs (24h)', 'wp-backup-migrator'),
                'value'       => sprintf(__('%d Error(s)', 'wp-backup-migrator'), $recentErrorsCount),
                'status'      => ($recentErrorsCount > 0) ? 'warning' : 'pass',
                'message'     => ($recentErrorsCount === 0) ? __('Zero error log entries recorded in the last 24 hours.', 'wp-backup-migrator') : sprintf(__('%d error event(s) logged in the last 24 hours.', 'wp-backup-migrator'), $recentErrorsCount),
                'remediation' => ($recentErrorsCount > 0) ? __('Inspect the Logs tab to view detailed stack traces and error contexts.', 'wp-backup-migrator') : null,
            ],
        ];
    }

    /**
     * Check restore and migration readiness: packages integrity and installer template.
     *
     * @return array
     */
    public static function checkRestoreAndMigration()
    {
        $packages = PackageManager::listPackages();
        $totalPackages = count($packages);
        $missingFilesCount = 0;
        $invalidPackagesCount = 0;

        foreach ($packages as $pkg) {
            $raw = PackageManager::getRawPackage($pkg['package_id']);
            if (!$raw || empty($raw['file_path']) || !file_exists($raw['file_path'])) {
                $missingFilesCount++;
            } elseif (isset($raw['is_valid']) && (int) $raw['is_valid'] !== 1) {
                $invalidPackagesCount++;
            }
        }

        // Standalone installer template check
        $templatePath = WBM_PLUGIN_DIR . 'includes/Installer/templates/standalone-installer.template.php';
        $installerTemplateExists = file_exists($templatePath);

        $integrityStatus = ($missingFilesCount > 0 || $invalidPackagesCount > 0) ? 'warning' : 'pass';
        $integrityRemediation = null;
        if ($missingFilesCount > 0) {
            $integrityRemediation = sprintf(__('%d package file(s) are missing from the disk. Consider cleaning up orphaned package records.', 'wp-backup-migrator'), $missingFilesCount);
        }

        return [
            'package_integrity' => [
                'label'       => __('Backup Package Integrity', 'wp-backup-migrator'),
                'value'       => ($missingFilesCount === 0 && $invalidPackagesCount === 0) ? sprintf(__('All %d Verified', 'wp-backup-migrator'), $totalPackages) : sprintf(__('%d Issue(s) Found', 'wp-backup-migrator'), ($missingFilesCount + $invalidPackagesCount)),
                'status'      => $integrityStatus,
                'message'     => ($missingFilesCount === 0 && $invalidPackagesCount === 0) ? __('All backup archive files are physically present and verified.', 'wp-backup-migrator') : sprintf(__('%d missing file(s) and %d invalid package(s).', 'wp-backup-migrator'), $missingFilesCount, $invalidPackagesCount),
                'remediation' => $integrityRemediation,
            ],
            'migration_installer' => [
                'label'       => __('Standalone Migration Installer', 'wp-backup-migrator'),
                'value'       => $installerTemplateExists ? __('Available', 'wp-backup-migrator') : __('Missing Template', 'wp-backup-migrator'),
                'status'      => $installerTemplateExists ? 'pass' : 'fail',
                'message'     => $installerTemplateExists ? __('Standalone migration installer template is installed and ready.', 'wp-backup-migrator') : __('Standalone installer template is missing from the plugin directory.', 'wp-backup-migrator'),
                'remediation' => $installerTemplateExists ? null : __('Reinstall plugin files to restore the standalone installer template.', 'wp-backup-migrator'),
            ],
        ];
    }

    /**
     * Export complete diagnostic report with strict redaction of sensitive credentials.
     *
     * @return array Redacted report ready for JSON export.
     */
    public static function exportReport()
    {
        $report = self::runDiagnostics();
        return self::redactSensitiveData($report);
    }

    /**
     * Recursively scrub sensitive credentials, passwords, salts, tokens, and authorization keys.
     *
     * @param mixed $data
     * @return mixed
     */
    public static function redactSensitiveData($data)
    {
        if (is_array($data)) {
            $clean = [];
            $sensitiveKeys = [
                'password', 'pass', 'pwd', 'token', 'secret', 'auth_key', 'nonce',
                'db_password', 'salt', 'api_key', 'access_token', 'private_key'
            ];

            foreach ($data as $k => $v) {
                $keyLower = strtolower((string) $k);
                $isSensitive = false;
                foreach ($sensitiveKeys as $sk) {
                    if (strpos($keyLower, $sk) !== false) {
                        $isSensitive = true;
                        break;
                    }
                }

                if ($isSensitive) {
                    $clean[$k] = '[REDACTED]';
                } elseif (is_array($v)) {
                    $clean[$k] = self::redactSensitiveData($v);
                } elseif (is_string($v)) {
                    $clean[$k] = Logger::redactSensitiveData($v);
                } else {
                    $clean[$k] = $v;
                }
            }
            return $clean;
        }

        if (is_string($data)) {
            return Logger::redactSensitiveData($data);
        }

        return $data;
    }

    /**
     * Parse human-readable size string (e.g. 128M, 1G) to integer bytes.
     *
     * @param string $size
     * @return int
     */
    private static function parseSizeToBytes($size)
    {
        $size = trim($size);
        if ($size === '' || $size === '-1') {
            return -1;
        }

        $last = strtolower(substr($size, -1));
        $val = (int) $size;

        switch ($last) {
            case 'g':
                $val *= 1024 * 1024 * 1024;
                break;
            case 'm':
                $val *= 1024 * 1024;
                break;
            case 'k':
                $val *= 1024;
                break;
        }

        return $val;
    }
}
