<?php

namespace WBM\Archive;

use ZipArchive;
use WBM\Scanner\ExclusionEngine;
use WBM\Database\DatabaseExporter;
use WBM\Database\ExportState;

defined('ABSPATH') || exit;

/**
 * Archive packaging engine for WP Backup & Migrator.
 *
 * Implements ADR-007 native ZipArchive time-sliced creation, combining
 * Batch 2 file scanner/exclusion engine and Batch 3 streaming database exporter
 * into a verified, self-contained backup package with manifest.json.
 */
class ArchiveEngine
{
    /**
     * Canonical WordPress root path with trailing slash removed.
     *
     * @var string
     */
    private $rootPath;

    /**
     * Active exclusion engine.
     *
     * @var ExclusionEngine
     */
    private $exclusionEngine;

    /**
     * Database exporter.
     *
     * @var DatabaseExporter
     */
    private $databaseExporter;

    /**
     * Constructor.
     *
     * @param ExclusionEngine|null $exclusionEngine
     * @param string|null          $rootPath
     */
    public function __construct(ExclusionEngine $exclusionEngine = null, $rootPath = null)
    {
        $this->exclusionEngine = $exclusionEngine ?: new ExclusionEngine();
        $base = $rootPath !== null ? $rootPath : (defined('ABSPATH') ? ABSPATH : dirname(dirname(__DIR__)));
        $this->rootPath = rtrim(str_replace('\\', '/', (string) $base), '/');
        $this->databaseExporter = new DatabaseExporter();
    }

    /**
     * Get protected packages storage directory.
     *
     * @return string
     */
    public static function getPackageDirectory()
    {
        if (defined('WBM_STORAGE_DIR') && WBM_STORAGE_DIR && !is_link(WBM_STORAGE_DIR) && is_dir(WBM_STORAGE_DIR) && is_writable(WBM_STORAGE_DIR)) {
            $baseDir = rtrim(WBM_STORAGE_DIR, '/\\') . '/packages';
        } else {
            $uploadDir = wp_upload_dir();
            $baseDir = !empty($uploadDir['basedir'])
                ? $uploadDir['basedir'] . '/wbm-backups/packages'
                : sys_get_temp_dir() . '/wbm-backups/packages';
        }

        $dir = str_replace('\\', '/', $baseDir);

        if (!file_exists($dir)) {
            @mkdir($dir, 0755, true);
        }

        // Multi-layer protection
        $htaccess = $dir . '/.htaccess';
        if (!file_exists($htaccess)) {
            @file_put_contents($htaccess, "Deny from all\n<Files \"*\">\nOrder Deny,Allow\nDeny from all\n</Files>\n");
        }

        $indexPhp = $dir . '/index.php';
        if (!file_exists($indexPhp)) {
            @file_put_contents($indexPhp, "<?php http_response_code(403); exit;\n");
        }

        $webConfig = $dir . '/web.config';
        if (!file_exists($webConfig)) {
            $webConfigContent = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
                . "<configuration>\n"
                . "  <system.webServer>\n"
                . "    <authorization>\n"
                . "      <deny users=\"*\" />\n"
                . "    </authorization>\n"
                . "  </system.webServer>\n"
                . "</configuration>\n";
            @file_put_contents($webConfig, $webConfigContent);
        }

        return $dir;
    }

    /**
     * Execute a bounded execution slice of the archive packaging process.
     *
     * @param array $state         Archive state array reference (from ArchiveState).
     * @param float $budgetSeconds Best-effort slice execution budget (15–20s, default 15.0).
     * @return array Updated archive state.
     */
    public function executeSlice(array &$state, $budgetSeconds = 15.0)
    {
        $startTime = microtime(true);
        $budget = max(0.01, min(30.0, (float) $budgetSeconds));

        if ($state['status'] === 'initialized') {
            $state['status'] = 'in_progress';
        }

        if ($state['status'] === 'completed' || $state['status'] === 'failed') {
            return $state;
        }

        $packageDir = self::getPackageDirectory();
        $token = $state['token'];

        // Ensure target files are established
        if (empty($state['archive_file'])) {
            $state['archive_file'] = $packageDir . '/wbm_backup_' . $token . '.zip';
        }
        if (empty($state['part_file'])) {
            $state['part_file'] = $packageDir . '/wbm_backup_' . $token . '.zip.part';
        }
        if (empty($state['sql_file']) && !empty($state['include_database'])) {
            $state['sql_file'] = DatabaseExporter::getExportDirectory() . '/' . $token . '.sql';
        }

        $entriesLog = $packageDir . '/entries_' . $token . '.jsonl';
        $activeZipFile = $state['part_file'];

        try {
            // =========================================================================
            // Phase 1: Initialization
            // =========================================================================
            if ($state['phase'] === 'init') {
                $this->initExclusionEngine($state);

                if (!empty($state['include_database'])) {
                    $state['phase'] = 'database';
                    $state['db_state'] = ExportState::createInitialState(
                        $token,
                        $state['user_id'],
                        $state['selected_tables'],
                        $state['sql_file']
                    );
                } elseif (!empty($state['include_files'])) {
                    $state['phase'] = 'files';
                } else {
                    $state['phase'] = 'manifest';
                }

                $elapsed = microtime(true) - $startTime;
                if ($elapsed >= $budget) {
                    return $state;
                }
            }

            // =========================================================================
            // Phase 2: Database Export (Batch 3 Integration)
            // =========================================================================
            if ($state['phase'] === 'database') {
                while ($state['db_state']['status'] !== 'completed' && $state['db_state']['status'] !== 'failed') {
                    $elapsed = microtime(true) - $startTime;
                    if ($elapsed >= $budget) {
                        $state['elapsed_seconds'] += $elapsed;
                        return $state;
                    }

                    $remainingBudget = max(2.0, $budget - $elapsed);
                    $this->databaseExporter->executeSlice($state['db_state'], $remainingBudget);
                }

                if ($state['db_state']['status'] === 'failed') {
                    $state['status'] = 'failed';
                    $state['partial_reason'] = 'database_export_failed: ' . ($state['db_state']['partial_reason'] ?: 'unknown');
                    return $state;
                }

                // Verify completed SQL export file
                $sqlPath = $state['sql_file'];
                if (!file_exists($sqlPath) || filesize($sqlPath) <= 0) {
                    $state['status'] = 'failed';
                    $state['partial_reason'] = 'completed_sql_export_missing_or_empty';
                    return $state;
                }

                $sqlSize = (int) filesize($sqlPath);
                $sqlHash = hash_file('sha256', $sqlPath);

                $state['db_meta'] = [
                    'entry_name'   => 'database.sql',
                    'size_bytes'   => $sqlSize,
                    'sha256'       => $sqlHash,
                    'tables_count' => (int) $state['db_state']['completed_tables'],
                    'rows_count'   => (int) $state['db_state']['total_rows_exported'],
                ];

                // Add database.sql to ZIP archive
                $zip = new ZipArchive();
                $zipRes = $zip->open($activeZipFile, ZipArchive::CREATE);
                if ($zipRes !== true) {
                    $state['status'] = 'failed';
                    $state['partial_reason'] = "zip_open_failed_code_{$zipRes}";
                    return $state;
                }

                $addedSql = $zip->addFile($sqlPath, 'database.sql');
                if ($addedSql) {
                    if ($state['compression'] === 'store') {
                        $zip->setCompressionName('database.sql', ZipArchive::CM_STORE);
                    } else {
                        $zip->setCompressionName('database.sql', ZipArchive::CM_DEFAULT);
                    }
                }
                if (!$zip->close()) {
                    $zipStatus = method_exists($zip, 'getStatusString') ? $zip->getStatusString() : 'unknown';
                    $state['status'] = 'failed';
                    $state['partial_reason'] = "zip_close_failed_db: {$zipStatus}";
                    return $state;
                }

                // Append database.sql to entries index
                $dbEntry = json_encode([
                    'name'   => 'database.sql',
                    'size'   => $sqlSize,
                    'sha256' => $sqlHash,
                ]) . "\n";
                file_put_contents($entriesLog, $dbEntry, FILE_APPEND);

                // Advance to next phase
                if (!empty($state['include_files'])) {
                    $state['phase'] = 'files';
                } else {
                    $state['phase'] = 'manifest';
                }
            }

            // =========================================================================
            // Phase 3: Filesystem Packaging (Batch 2 Integration)
            // =========================================================================
            if ($state['phase'] === 'files') {
                $this->initExclusionEngine($state);

                $zip = new ZipArchive();
                $zipRes = $zip->open($activeZipFile, ZipArchive::CREATE);
                if ($zipRes !== true) {
                    $state['status'] = 'failed';
                    $state['partial_reason'] = "zip_open_failed_code_{$zipRes}";
                    return $state;
                }

                $entriesBuffer = '';
                $sliceFiles = 0;
                $sliceBytes = 0;

                while (!empty($state['queue'])) {
                    $elapsed = microtime(true) - $startTime;
                    if ($elapsed >= $budget || ($sliceFiles >= 500) || ($sliceBytes >= 10485760 && $sliceFiles > 0)) {
                        break;
                    }

                    $relDir = array_pop($state['queue']);
                    $fullDir = $relDir === '' ? $this->rootPath : $this->rootPath . '/' . $relDir;

                    // Verify directory accessibility
                    if (!is_dir($fullDir) || !is_readable($fullDir)) {
                        ArchiveState::addWarning($state['warnings'], 'unreadable_directories', $relDir ?: '/');
                        continue;
                    }

                    $children = @scandir($fullDir);
                    if ($children === false) {
                        ArchiveState::addWarning($state['warnings'], 'unreadable_directories', $relDir ?: '/');
                        continue;
                    }

                    $childEntries = array_diff($children, ['.', '..']);

                    // Handle empty directory
                    if (empty($childEntries) && $relDir !== '') {
                        $normDir = str_replace('\\', '/', $relDir);
                        $zip->addEmptyDir($normDir);
                        continue;
                    }

                    foreach ($childEntries as $entry) {
                        $entryRelPath = $relDir === '' ? $entry : $relDir . '/' . $entry;
                        $entryFullPath = $fullDir . '/' . $entry;

                        // Symlink Safeguard: Never follow symlinks
                        if (is_link($entryFullPath)) {
                            ArchiveState::addWarning($state['warnings'], 'skipped_symlink', $entryRelPath);
                            continue;
                        }

                        // Directory Traversal
                        if (is_dir($entryFullPath)) {
                            if ($this->exclusionEngine->isExcludedDirectory($entryRelPath)) {
                                continue;
                            }
                            $state['queue'][] = $entryRelPath;
                            continue;
                        }

                        // File Processing
                        if (is_file($entryFullPath)) {
                            // Check exclusions
                            if ($this->exclusionEngine->isExcludedFile($entryRelPath, $entry)) {
                                continue;
                            }

                            // Check readability
                            if (!is_readable($entryFullPath)) {
                                $state['skipped_count']++;
                                ArchiveState::addWarning($state['warnings'], 'unreadable_file', $entryRelPath);
                                continue;
                            }

                            $fileSize = @filesize($entryFullPath);
                            if ($fileSize === false) {
                                $state['skipped_count']++;
                                ArchiveState::addWarning($state['warnings'], 'unreadable_file', $entryRelPath);
                                continue;
                            }

                            // Normalize relative path in ZIP (forward slashes, no leading slash)
                            $zipEntryName = ltrim(str_replace('\\', '/', $entryRelPath), '/');

                            // Path Traversal check
                            if (strpos($zipEntryName, '../') !== false || strpos($zipEntryName, '..\\') !== false) {
                                continue;
                            }

                            // Add file to ZIP archive
                            $zip->addFile($entryFullPath, $zipEntryName);

                            if ($state['compression'] === 'store') {
                                $zip->setCompressionName($zipEntryName, ZipArchive::CM_STORE);
                            } else {
                                $zip->setCompressionName($zipEntryName, ZipArchive::CM_DEFAULT);
                            }

                            $fileHash = hash_file('sha256', $entryFullPath);

                            $entriesBuffer .= json_encode([
                                'name'   => $zipEntryName,
                                'size'   => (int) $fileSize,
                                'sha256' => (string) $fileHash,
                            ]) . "\n";

                            $state['processed_files']++;
                            $state['processed_bytes'] += (float) $fileSize;
                            $sliceFiles++;
                            $sliceBytes += (int) $fileSize;

                            if (strlen($entriesBuffer) >= 32768) {
                                file_put_contents($entriesLog, $entriesBuffer, FILE_APPEND);
                                $entriesBuffer = '';
                            }
                        }
                    }
                }

                if (!empty($entriesBuffer)) {
                    file_put_contents($entriesLog, $entriesBuffer, FILE_APPEND);
                }

                if (!$zip->close()) {
                    $zipStatus = method_exists($zip, 'getStatusString') ? $zip->getStatusString() : 'unknown';
                    $state['status'] = 'failed';
                    $state['partial_reason'] = "zip_close_failed_files: {$zipStatus}";
                    return $state;
                }

                if (empty($state['queue'])) {
                    $state['phase'] = 'manifest';
                } else {
                    // Yield slice
                    $state['elapsed_seconds'] += microtime(true) - $startTime;
                    return $state;
                }
            }

            // =========================================================================
            // Phase 4: Package Manifest Generation
            // =========================================================================
            if ($state['phase'] === 'manifest') {
                $entries = [];
                if (file_exists($entriesLog)) {
                    $handle = fopen($entriesLog, 'r');
                    if ($handle) {
                        while (($line = fgets($handle)) !== false) {
                            $line = trim($line);
                            if (!empty($line)) {
                                $decoded = json_decode($line, true);
                                if (is_array($decoded)) {
                                    $entries[] = $decoded;
                                }
                            }
                        }
                        fclose($handle);
                    }
                }

                $manifest = ManifestGenerator::generate($state, $entries);
                $manifestJson = wp_json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

                $zip = new ZipArchive();
                $zipRes = $zip->open($activeZipFile, ZipArchive::CREATE);
                if ($zipRes !== true) {
                    $state['status'] = 'failed';
                    $state['partial_reason'] = "manifest_zip_open_failed_code_{$zipRes}";
                    return $state;
                }

                $zip->addFromString('manifest.json', $manifestJson);
                $zip->setCompressionName('manifest.json', ZipArchive::CM_DEFAULT);
                if (!$zip->close()) {
                    $zipStatus = method_exists($zip, 'getStatusString') ? $zip->getStatusString() : 'unknown';
                    $state['status'] = 'failed';
                    $state['partial_reason'] = "zip_close_failed_manifest: {$zipStatus}";
                    return $state;
                }

                // Save manifest summary in state (without massive entries array)
                $manifestSummary = $manifest;
                unset($manifestSummary['entries']);
                $manifestSummary['entries_count'] = count($entries);
                $state['manifest'] = $manifestSummary;

                $state['phase'] = 'validating';
            }

            // =========================================================================
            // Phase 5: Post-Creation Integrity Validation
            // =========================================================================
            if ($state['phase'] === 'validating') {
                $valResult = ArchiveValidator::validate($activeZipFile, $state);
                $state['validation_result'] = $valResult;

                if (!$valResult['valid']) {
                    $state['status'] = 'failed';
                    $state['partial_reason'] = 'integrity_validation_failed: ' . implode('; ', $valResult['errors']);
                    return $state;
                }

                // Promote validated .part archive to final .zip atomically
                if (file_exists($activeZipFile)) {
                    @rename($activeZipFile, $state['archive_file']);
                }

                // Packaging successfully completed and verified
                $state['package_hash'] = hash_file('sha256', $state['archive_file']);
                $state['package_size'] = (int) filesize($state['archive_file']);
                $state['status'] = 'completed';
                $state['phase'] = 'completed';

                // Cleanup intermediate temporary SQL export file within designated export directory
                if (!empty($state['sql_file'])) {
                    $sqlDir = rtrim(realpath(DatabaseExporter::getExportDirectory()), '/\\') . DIRECTORY_SEPARATOR;
                    $realSql = realpath($state['sql_file']);
                    if ($realSql && strpos($realSql, $sqlDir) === 0 && is_file($realSql)) {
                        @unlink($realSql);
                    }
                }
                if (file_exists($entriesLog)) {
                    $logDir = rtrim(realpath($packageDir), '/\\') . DIRECTORY_SEPARATOR;
                    $realLog = realpath($entriesLog);
                    if ($realLog && strpos($realLog, $logDir) === 0 && is_file($realLog)) {
                        @unlink($realLog);
                    }
                }
            }
        } finally {
            $state['elapsed_seconds'] += microtime(true) - $startTime;
        }

        return $state;
    }

    /**
     * Initialize exclusion engine from state rules.
     *
     * @param array $state
     * @return void
     */
    private function initExclusionEngine(array $state)
    {
        $customDirs = [];
        $customFiles = [];
        $customPatterns = [];

        if (!empty($state['custom_exclusions']) && is_array($state['custom_exclusions'])) {
            foreach ($state['custom_exclusions'] as $rule) {
                if (!is_string($rule)) {
                    continue;
                }
                $rule = trim($rule);
                if (strpos($rule, '*') !== false) {
                    $customPatterns[] = $rule;
                } elseif (substr($rule, -1) === '/' || is_dir($this->rootPath . '/' . $rule)) {
                    $customDirs[] = $rule;
                } else {
                    $customFiles[] = $rule;
                }
            }
        }

        $useDefaults = isset($state['use_default_exclusions']) ? (bool) $state['use_default_exclusions'] : true;
        $this->exclusionEngine = new ExclusionEngine($customDirs, $customFiles, $customPatterns, $useDefaults);
    }
}
