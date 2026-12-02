<?php

namespace WBM\Scanner;

use WBM\Core\Requirements;
use WBM\Storage\Schema;
use WBM\Database\TableManager;

defined('ABSPATH') || exit;

/**
 * Pre-Backup Scanner for WP Backup & Migrator.
 *
 * Inspects system, WordPress environment, database tables, and filesystem
 * to produce structured pre-backup diagnostics and capacity checks inspired by Duplicator Pro.
 */
class PreBackupScanner
{
    const SCAN_TRANSIENT_PREFIX = 'wbm_pre_scan_';

    /**
     * Execute comprehensive pre-backup scan.
     *
     * @param array $options Scan configuration options (type, tables, custom_exclusions, use_default_exclusions).
     * @param int   $userId  Executing user ID.
     * @return array Structured scan results with Setup and Archive sections.
     */
    public static function runScan(array $options = [], $userId = 0)
    {
        $startTime = microtime(true);
        $type = isset($options['type']) && in_array($options['type'], ['full', 'files', 'database'], true)
            ? $options['type']
            : 'full';

        $useDefaultExclusions = !isset($options['use_default_exclusions']) || (bool) $options['use_default_exclusions'];
        $customExclusions = isset($options['custom_exclusions']) && is_array($options['custom_exclusions'])
            ? $options['custom_exclusions']
            : [];
        $requestedTables = isset($options['tables']) && is_array($options['tables'])
            ? $options['tables']
            : [];

        $criticalErrors = [];
        $warnings = [];
        $notices = [];

        // =====================================================================
        // 1. SETUP: System Checks
        // =====================================================================
        $systemStatus = 'good';
        $systemChecks = [];

        // PHP Version
        $phpVersion = PHP_VERSION;
        $phpPass = version_compare($phpVersion, Requirements::MIN_PHP_VERSION, '>=');
        $systemChecks['php'] = [
            'label'   => __('PHP Version', 'wp-backup-migrator'),
            'current' => $phpVersion,
            'target'  => Requirements::MIN_PHP_VERSION . '+',
            'status'  => $phpPass ? 'good' : 'error',
            'message' => $phpPass ? '' : sprintf(__('PHP %s is required. Current is %s.', 'wp-backup-migrator'), Requirements::MIN_PHP_VERSION, $phpVersion),
        ];
        if (!$phpPass) {
            $systemStatus = 'error';
            $criticalErrors[] = $systemChecks['php']['message'];
        }

        // Required Foundation Extensions
        $requiredExtensions = ['mysqli', 'json'];
        $missingReqExt = [];
        foreach ($requiredExtensions as $ext) {
            if (!extension_loaded($ext)) {
                $missingReqExt[] = $ext;
            }
        }
        $systemChecks['required_extensions'] = [
            'label'   => __('Required Extensions', 'wp-backup-migrator'),
            'current' => empty($missingReqExt) ? 'Loaded' : 'Missing: ' . implode(', ', $missingReqExt),
            'status'  => empty($missingReqExt) ? 'good' : 'error',
            'message' => empty($missingReqExt) ? '' : sprintf(__('Critical PHP extensions missing: %s', 'wp-backup-migrator'), implode(', ', $missingReqExt)),
        ];
        if (!empty($missingReqExt)) {
            $systemStatus = 'error';
            $criticalErrors[] = $systemChecks['required_extensions']['message'];
        }

        // Backup Capability Extensions
        $backupExtensions = ['zip', 'mbstring', 'openssl', 'fileinfo'];
        $missingBackupExt = [];
        foreach ($backupExtensions as $ext) {
            if (!extension_loaded($ext)) {
                $missingBackupExt[] = $ext;
            }
        }
        $backupExtStatus = empty($missingBackupExt) ? 'good' : (in_array('zip', $missingBackupExt, true) ? 'warning' : 'notice');
        $systemChecks['backup_extensions'] = [
            'label'   => __('Archive Extensions', 'wp-backup-migrator'),
            'current' => empty($missingBackupExt) ? 'All Loaded' : 'Missing: ' . implode(', ', $missingBackupExt),
            'status'  => $backupExtStatus,
            'message' => empty($missingBackupExt) ? '' : sprintf(__('Recommended extensions missing: %s', 'wp-backup-migrator'), implode(', ', $missingBackupExt)),
        ];
        if (!empty($missingBackupExt)) {
            if (in_array('zip', $missingBackupExt, true)) {
                $warnings[] = __('The PHP Zip extension is not loaded; uncompressed storage fallback may be used.', 'wp-backup-migrator');
                if ($systemStatus !== 'error') {
                    $systemStatus = 'warning';
                }
            } else {
                $notices[] = sprintf(__('Optional extension(s) not loaded: %s', 'wp-backup-migrator'), implode(', ', $missingBackupExt));
                if ($systemStatus === 'good') {
                    $systemStatus = 'notice';
                }
            }
        }

        // Storage Directory Writability
        $storageDir = Schema::ensureStorageDirectory();
        $isStorageWritable = is_dir($storageDir) && is_writable($storageDir);
        $systemChecks['storage_dir'] = [
            'label'   => __('Storage Directory', 'wp-backup-migrator'),
            'current' => $isStorageWritable ? 'Writable' : 'Unwritable',
            'path'    => $storageDir,
            'status'  => $isStorageWritable ? 'good' : 'error',
            'message' => $isStorageWritable ? '' : __('Backup storage directory is not writable. Check folder permissions.', 'wp-backup-migrator'),
        ];
        if (!$isStorageWritable) {
            $systemStatus = 'error';
            $criticalErrors[] = $systemChecks['storage_dir']['message'];
        }

        // Available Disk Space
        $freeBytes = @disk_free_space($storageDir);
        if ($freeBytes === false || $freeBytes === null) {
            $freeBytes = @disk_free_space(ABSPATH);
        }
        $systemChecks['disk_space'] = [
            'label'     => __('Available Disk Space', 'wp-backup-migrator'),
            'current'   => $freeBytes !== false ? self::formatBytes($freeBytes) : 'Unknown',
            'bytes'     => $freeBytes !== false ? $freeBytes : 0,
            'status'    => ($freeBytes !== false && $freeBytes > 104857600) ? 'good' : (($freeBytes !== false && $freeBytes > 0) ? 'warning' : 'notice'),
            'message'   => '',
        ];

        // System Environment Details
        $systemChecks['environment'] = [
            'label'          => __('Runtime Limits', 'wp-backup-migrator'),
            'memory_limit'   => ini_get('memory_limit') ?: 'N/A',
            'max_execution'  => (int) ini_get('max_execution_time'),
            'web_server'     => isset($_SERVER['SERVER_SOFTWARE']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'])) : 'CLI / Unknown',
            'architecture'   => (PHP_INT_SIZE === 8) ? '64-bit' : '32-bit',
            'status'         => 'good',
        ];

        // =====================================================================
        // 1. SETUP: WordPress Checks
        // =====================================================================
        $wpStatus = 'good';
        $wpChecks = [];

        global $wp_version;
        $wpPass = version_compare($wp_version, Requirements::MIN_WP_VERSION, '>=');
        $wpChecks['version'] = [
            'label'   => __('WordPress Version', 'wp-backup-migrator'),
            'current' => $wp_version,
            'target'  => Requirements::MIN_WP_VERSION . '+',
            'status'  => $wpPass ? 'good' : 'error',
            'message' => $wpPass ? '' : sprintf(__('WordPress %s is required. Current is %s.', 'wp-backup-migrator'), Requirements::MIN_WP_VERSION, $wp_version),
        ];
        if (!$wpPass) {
            $wpStatus = 'error';
            $criticalErrors[] = $wpChecks['version']['message'];
        }

        $wpChecks['site_url'] = [
            'label'   => __('Site URL', 'wp-backup-migrator'),
            'current' => get_site_url(),
            'status'  => 'good',
        ];

        $wpChecks['root_path'] = [
            'label'   => __('Installation Path', 'wp-backup-migrator'),
            'current' => wp_normalize_path(ABSPATH),
            'status'  => 'good',
        ];

        // wp-config.php Check
        $wpConfigFile = ABSPATH . 'wp-config.php';
        if (!file_exists($wpConfigFile)) {
            $wpConfigFile = dirname(ABSPATH) . '/wp-config.php';
        }
        $configReadable = file_exists($wpConfigFile) && is_readable($wpConfigFile);
        $wpChecks['wp_config'] = [
            'label'   => __('WordPress Configuration (wp-config.php)', 'wp-backup-migrator'),
            'current' => $configReadable ? 'Readable' : 'Unreadable / Missing',
            'status'  => $configReadable ? 'good' : 'warning',
            'message' => $configReadable ? '' : __('wp-config.php could not be found or read directly.', 'wp-backup-migrator'),
        ];
        if (!$configReadable) {
            $warnings[] = $wpChecks['wp_config']['message'];
            if ($wpStatus === 'good') {
                $wpStatus = 'warning';
            }
        }

        // Multisite limitation check
        $isMultisite = is_multisite();
        $wpChecks['multisite'] = [
            'label'   => __('Multisite Network', 'wp-backup-migrator'),
            'current' => $isMultisite ? 'Multisite Enabled' : 'Single Site',
            'status'  => $isMultisite ? 'warning' : 'good',
            'message' => $isMultisite ? __('WP Backup & Migrator is currently optimized for single-site WordPress. Network-wide backup is unsupported.', 'wp-backup-migrator') : '',
        ];
        if ($isMultisite) {
            $warnings[] = $wpChecks['multisite']['message'];
            if ($wpStatus === 'good') {
                $wpStatus = 'warning';
            }
        }

        // =====================================================================
        // 1. SETUP: Database Checks
        // =====================================================================
        $dbSetupStatus = 'good';
        $dbSetupChecks = [];

        global $wpdb;
        $dbConnected = isset($wpdb) && is_object($wpdb) && method_exists($wpdb, 'check_connection') && $wpdb->check_connection(false);
        if (!$dbConnected && isset($wpdb->dbh)) {
            $dbConnected = true;
        }

        $dbSetupChecks['connection'] = [
            'label'   => __('Database Connectivity', 'wp-backup-migrator'),
            'current' => $dbConnected ? 'Connected' : 'Connection Failed',
            'status'  => $dbConnected ? 'good' : 'error',
            'message' => $dbConnected ? '' : __('Cannot establish active connection to MySQL database.', 'wp-backup-migrator'),
        ];
        if (!$dbConnected) {
            $dbSetupStatus = 'error';
            $criticalErrors[] = $dbSetupChecks['connection']['message'];
        }

        $serverVersion = $wpdb && method_exists($wpdb, 'db_version') ? $wpdb->db_version() : 'Unknown';
        $dbSetupChecks['version'] = [
            'label'   => __('Database Server Version', 'wp-backup-migrator'),
            'current' => $serverVersion,
            'status'  => 'good',
        ];

        $dbSetupChecks['prefix'] = [
            'label'   => __('Table Prefix', 'wp-backup-migrator'),
            'current' => isset($wpdb->prefix) ? $wpdb->prefix : 'wp_',
            'status'  => 'good',
        ];

        // Overall Setup Section Status
        $overallSetupStatus = self::calculateWorstStatus([$systemStatus, $wpStatus, $dbSetupStatus]);

        // =====================================================================
        // 2. ARCHIVE: Database Discovery & Tables
        // =====================================================================
        $dbArchiveStatus = 'good';
        $dbArchiveData = [
            'total_tables'     => 0,
            'selected_tables'  => 0,
            'excluded_tables'  => 0,
            'total_rows'       => 0,
            'data_size_bytes'  => 0,
            'index_size_bytes' => 0,
            'total_size_bytes' => 0,
            'largest_tables'   => [],
            'tables'           => [],
            'status'           => 'good',
        ];

        if ($type === 'files') {
            $dbArchiveData['status'] = 'good';
            $dbArchiveData['message'] = __('Database excluded (Files-only backup selected).', 'wp-backup-migrator');
        } else {
            $discoveredTables = TableManager::discoverTables();
            $dbArchiveData['total_tables'] = count($discoveredTables);

            if (empty($discoveredTables)) {
                $dbArchiveStatus = 'error';
                $criticalErrors[] = __('No database tables discovered in the current database.', 'wp-backup-migrator');
            } else {
                $activeTableNames = [];
                if (!empty($requestedTables)) {
                    $activeTableNames = TableManager::validateTables($requestedTables);
                } else {
                    foreach ($sortedTables as $st) {
                    if (in_array($st['name'], $activeTableNames, true)) {
                        $dbArchiveData['tables'][] = [
                            'name'          => $st['name'],
                            'rows'          => (int) ($st['rows'] ?? 0),
                            'size_bytes'    => (int) ($st['total_size_bytes'] ?? 0),
                            'size_fmt'      => self::formatBytes($st['total_size_bytes'] ?? 0),
                            'has_uppercase' => (bool) preg_match('/[A-Z]/', $st['name']),
                        ];
                    }
                }

                foreach ($discoveredTables as $t) {
                        if (!$t['is_view']) {
                            $activeTableNames[] = $t['name'];
                        }
                    }
                }

                $dbArchiveData['selected_tables'] = count($activeTableNames);
                $dbArchiveData['excluded_tables'] = $dbArchiveData['total_tables'] - count($activeTableNames);

                $sortedTables = $discoveredTables;
                usort($sortedTables, function ($a, $b) {
                    return ($b['total_size_bytes'] ?? 0) <=> ($a['total_size_bytes'] ?? 0);
                });

                $top5 = array_slice($sortedTables, 0, 5);
                foreach ($top5 as $st) {
                    $dbArchiveData['largest_tables'][] = [
                        'name'       => $st['name'],
                        'rows'       => $st['rows'],
                        'size_bytes' => $st['total_size_bytes'] ?? 0,
                        'size_fmt'   => self::formatBytes($st['total_size_bytes'] ?? 0),
                    ];
                }

                foreach ($sortedTables as $st) {
                    if (in_array($st['name'], $activeTableNames, true)) {
                        $dbArchiveData['tables'][] = [
                            'name'          => $st['name'],
                            'rows'          => (int) ($st['rows'] ?? 0),
                            'size_bytes'    => (int) ($st['total_size_bytes'] ?? 0),
                            'size_fmt'      => self::formatBytes($st['total_size_bytes'] ?? 0),
                            'has_uppercase' => (bool) preg_match('/[A-Z]/', $st['name']),
                        ];
                    }
                }

                foreach ($discoveredTables as $t) {
                    if (in_array($t['name'], $activeTableNames, true)) {
                        $dbArchiveData['total_rows'] += (int) ($t['rows'] ?? 0);
                        $dbArchiveData['data_size_bytes'] += (int) ($t['data_size_bytes'] ?? 0);
                        $dbArchiveData['index_size_bytes'] += (int) ($t['index_size_bytes'] ?? 0);
                        $dbArchiveData['total_size_bytes'] += (int) ($t['total_size_bytes'] ?? 0);
                    }
                }
            }
        }
        $dbArchiveData['status'] = $dbArchiveStatus;

        // =====================================================================
        // 2. ARCHIVE: Files & Exclusions Checks
        // =====================================================================
        $filesArchiveStatus = 'good';
        $filesArchiveData = [
            'total_files'          => 0,
            'total_dirs'           => 0,
            'total_bytes'          => 0,
            'excluded_files'       => 0,
            'unreadable_files'     => 0,
            'unreadable_dirs'      => 0,
            'excluded_dirs_count'  => 0,
            'root_path'            => wp_normalize_path(ABSPATH),
            'file_tree'            => null,
            'status'               => 'good',
            'warnings'             => [],
        ];

        if ($type === 'database') {
            $filesArchiveData['status'] = 'good';
            $filesArchiveData['message'] = __('Files excluded (Database-only backup selected).', 'wp-backup-migrator');
        } else {
            $exclusionEngine = new ExclusionEngine(
                [],
                [],
                $customExclusions,
                $useDefaultExclusions
            );
            $scanner = new FileScanner($exclusionEngine);
            $scanner->setCollectTree(true);
            $token = ScannerState::generateToken();
            $scanState = ScannerState::createInitialState($token, $userId ?: 1, []);

            // Execute scan slices up to 6.0 seconds budget to inspect files
            $scanStart = microtime(true);
            $iterations = 0;
            while ($scanState['status'] !== 'completed' && $scanState['status'] !== 'partial' && $iterations < 10) {
                $scanner->executeSlice($scanState, 4.0);
                $iterations++;
                if ((microtime(true) - $scanStart) > 6.0) {
                    break;
                }
            }

            $acc = $scanState['accounting'] ?? [];
            $filesArchiveData['total_files'] = $acc['eligible_files'] ?? 0;
            $filesArchiveData['total_bytes'] = $acc['eligible_bytes'] ?? 0;
            $filesArchiveData['excluded_files'] = $acc['excluded_files_inspected'] ?? 0;
            $filesArchiveData['unreadable_files'] = $acc['unreadable_files'] ?? 0;
            $filesArchiveData['unreadable_dirs'] = $acc['unreadable_directories'] ?? 0;
            $activeEx = $exclusionEngine->getActiveExclusions();
            $filesArchiveData['excluded_dirs_count'] = count($activeEx['directories'] ?? []);
            $treeDirs = $scanState['tree_dirs'] ?? [];
            $filesArchiveData['total_dirs'] = count($treeDirs);
            $filesArchiveData['file_tree'] = self::buildDirectoryTree($treeDirs, '', $scanner->getRootPath());

            if ($filesArchiveData['unreadable_files'] > 0 || $filesArchiveData['unreadable_dirs'] > 0) {
                $filesArchiveStatus = 'warning';
                $unreadableMsg = sprintf(
                    __('%d unreadable file(s) and %d unreadable directory(s) detected. Check permissions.', 'wp-backup-migrator'),
                    $filesArchiveData['unreadable_files'],
                    $filesArchiveData['unreadable_dirs']
                );
                $filesArchiveData['warnings'][] = $unreadableMsg;
                $warnings[] = $unreadableMsg;
            }

            if ($scanState['status'] === 'partial') {
                $notices[] = __('Scan yielded after time budget. Estimated file size based on partial traversal.', 'wp-backup-migrator');
                if ($filesArchiveStatus === 'good') {
                    $filesArchiveStatus = 'notice';
                }
            }

            if ($filesArchiveData['total_files'] === 0 && $scanState['status'] === 'completed') {
                $filesArchiveStatus = 'warning';
                $warnings[] = __('No eligible files found to back up in WordPress root.', 'wp-backup-migrator');
            }
        }
        $filesArchiveData['status'] = $filesArchiveStatus;

        // =====================================================================
        // 2. ARCHIVE: Capacity & Size Checks
        // =====================================================================
        $sizeStatus = 'good';
        $estimatedFilesBytes = $type !== 'database' ? (int) $filesArchiveData['total_bytes'] : 0;
        $estimatedDbBytes = $type !== 'files' ? (int) $dbArchiveData['total_size_bytes'] : 0;
        $totalEstimatedBytes = $estimatedFilesBytes + $estimatedDbBytes;

        $sizeChecks = [
            'estimated_files_bytes' => $estimatedFilesBytes,
            'estimated_files_fmt'   => self::formatBytes($estimatedFilesBytes),
            'estimated_db_bytes'    => $estimatedDbBytes,
            'estimated_db_fmt'      => self::formatBytes($estimatedDbBytes),
            'total_estimated_bytes' => $totalEstimatedBytes,
            'total_estimated_fmt'   => self::formatBytes($totalEstimatedBytes),
            'free_disk_bytes'       => $freeBytes !== false ? $freeBytes : 0,
            'free_disk_fmt'         => $freeBytes !== false ? self::formatBytes($freeBytes) : 'Unknown',
            'status'                => 'good',
            'message'               => '',
        ];

        if ($freeBytes !== false && $freeBytes > 0) {
            if ($freeBytes < $totalEstimatedBytes) {
                $sizeStatus = 'error';
                $sizeChecks['message'] = sprintf(
                    __('Insufficient disk space: available %s is less than estimated backup size %s.', 'wp-backup-migrator'),
                    self::formatBytes($freeBytes),
                    self::formatBytes($totalEstimatedBytes)
                );
                $criticalErrors[] = $sizeChecks['message'];
            } elseif ($freeBytes < ($totalEstimatedBytes * 1.5)) {
                $sizeStatus = 'warning';
                $sizeChecks['message'] = sprintf(
                    __('Low free disk space: available %s is less than 1.5x estimated backup size %s.', 'wp-backup-migrator'),
                    self::formatBytes($freeBytes),
                    self::formatBytes($totalEstimatedBytes)
                );
                $warnings[] = $sizeChecks['message'];
            }
        }
        $sizeChecks['status'] = $sizeStatus;

        // Overall Archive Section Status
        $overallArchiveStatus = self::calculateWorstStatus([$filesArchiveStatus, $dbArchiveStatus, $sizeStatus]);

        // Overall Readiness & Duration
        $scanDuration = round(microtime(true) - $startTime, 2);
        $canBackup = empty($criticalErrors) && $systemStatus !== 'error' && $wpStatus !== 'error' && $dbSetupStatus !== 'error' && $sizeStatus !== 'error';

        $scanToken = bin2hex(random_bytes(16));
        $scanSummary = [
            'scan_token'             => $scanToken,
            'scan_timestamp'         => gmdate('c'),
            'scan_duration_seconds'  => $scanDuration,
            'can_backup'             => $canBackup,
            'type'                   => $type,
            'overall_status'         => self::calculateWorstStatus([$overallSetupStatus, $overallArchiveStatus]),
            'critical_errors'        => $criticalErrors,
            'warnings'               => array_values(array_unique($warnings)),
            'notices'                => array_values(array_unique($notices)),
            'setup' => [
                'status'    => $overallSetupStatus,
                'system'    => [
                    'status' => $systemStatus,
                    'checks' => $systemChecks,
                ],
                'wordpress' => [
                    'status' => $wpStatus,
                    'checks' => $wpChecks,
                ],
                'database'  => [
                    'status' => $dbSetupStatus,
                    'checks' => $dbSetupChecks,
                ],
            ],
            'archive' => [
                'status'   => $overallArchiveStatus,
                'files'    => $filesArchiveData,
                'database' => $dbArchiveData,
                'size'     => $sizeChecks,
            ],
        ];

        // Store transient token for 1 hour to allow validating scan freshness upon backup creation
        set_transient(self::SCAN_TRANSIENT_PREFIX . $scanToken, [
            'created_at' => time(),
            'can_backup' => $canBackup,
            'type'       => $type,
        ], 3600);

        return $scanSummary;
    }

    /**
     * Validate whether a pre-backup scan token is valid and fresh.
     *
     * @param string $scanToken
     * @return bool
     */
    public static function isValidScanToken($scanToken)
    {
        if (empty($scanToken) || !is_string($scanToken) || strlen($scanToken) !== 32) {
            return false;
        }
        $data = get_transient(self::SCAN_TRANSIENT_PREFIX . $scanToken);
        return is_array($data) && !empty($data['can_backup']);
    }

    /**
     * Helper to determine worst-case status among Good, Notice, Warning, Error.
     *
     * @param string[] $statuses
     * @return string
     */
    public static function calculateWorstStatus(array $statuses)
    {
        if (in_array('error', $statuses, true)) {
            return 'error';
        }
        if (in_array('warning', $statuses, true)) {
            return 'warning';
        }
        if (in_array('notice', $statuses, true)) {
            return 'notice';
        }
        return 'good';
    }

    /**
     * Build a recursive multi-level directory & file tree with aggregated node counts and sizes.
     *
     * @param array  $treeDirs Map of relative directory paths to direct stats/subdirs/files.
     * @param string $dirKey   Current relative directory key ('' for root).
     * @param string $rootPath Canonical root path for display label.
     * @param int    $depth    Current recursion depth.
     * @return array|null
     */
    private static function buildDirectoryTree(array $treeDirs, $dirKey = '', $rootPath = '', $depth = 0)
    {
        if (empty($treeDirs) || !isset($treeDirs[$dirKey]) || $depth > 12) {
            return null;
        }

        $entry = $treeDirs[$dirKey];
        $nodes = (int) ($entry['direct_files'] ?? 0);
        $sizeBytes = (float) ($entry['direct_bytes'] ?? 0);
        $children = [];

        foreach ($entry['subdirs'] ?? [] as $subRelPath) {
            $subNode = self::buildDirectoryTree($treeDirs, $subRelPath, $rootPath, $depth + 1);
            if ($subNode !== null) {
                $nodes += $subNode['nodes'];
                $sizeBytes += $subNode['size_bytes'];
                $children[] = $subNode;
            }
        }

        foreach ($entry['files'] ?? [] as $file) {
            $fSize = (int) ($file['size'] ?? 0);
            $children[] = [
                'name'       => (string) $file['name'],
                'path'       => (string) $file['path'],
                'type'       => 'file',
                'nodes'      => null,
                'size_bytes' => $fSize,
                'size_fmt'   => self::formatBytes($fSize),
                'is_large'   => $fSize >= 5242880,
                'children'   => [],
            ];
        }

        usort($children, function ($a, $b) {
            if ($a['size_bytes'] === $b['size_bytes']) {
                return strcmp($a['name'], $b['name']);
            }
            return $b['size_bytes'] <=> $a['size_bytes'];
        });

        $name = $dirKey === ''
            ? ($rootPath !== '' ? $rootPath : '/')
            : basename($dirKey);

        return [
            'name'       => $name,
            'path'       => $dirKey === '' ? '/' : $dirKey,
            'type'       => 'dir',
            'nodes'      => $nodes,
            'size_bytes' => (int) $sizeBytes,
            'size_fmt'   => self::formatBytes($sizeBytes),
            'is_large'   => $sizeBytes >= 104857600,
            'children'   => $children,
        ];
    }

    /**
     * Helper to format bytes for human readability.
     *
     * @param int|float|null $bytes
     * @return string
     */
    public static function formatBytes($bytes)
    {
        if ($bytes === null || $bytes === false || $bytes <= 0) {
            return '0 B';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $pow = floor(log($bytes, 1024));
        $pow = min($pow, count($units) - 1);
        $val = $bytes / pow(1024, $pow);
        return round($val, 2) . ' ' . $units[$pow];
    }
}
