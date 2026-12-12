<?php

namespace WBM\Archive;

use WBM\Scanner\ExclusionEngine;
use WBM\Database\DatabaseExporter;
use WBM\Database\ExportState;

defined('ABSPATH') || exit;

/**
 * Archive packaging engine for WP Backup & Migrator.
 *
 * Uses the native append-only, chunked .wbma format via WbmArchiveWriter,
 * disk-backed scan indexing, and time-sliced execution bounded inside both
 * directory/file iteration and 1 MiB chunk loops.
 */
class ArchiveEngine
{
    const MAX_RECOVERY_RESTARTS = 3;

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
     * @param float $budgetSeconds Best-effort slice execution budget (default 15.0).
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

        if (empty($state['archive_file'])) {
            $state['archive_file'] = $packageDir . '/wbm_backup_' . $token . '.wbma';
        }
        if (empty($state['part_file'])) {
            $state['part_file'] = $packageDir . '/wbm_backup_' . $token . '.wbma.part';
        }
        if (empty($state['scan_index_file'])) {
            $state['scan_index_file'] = $packageDir . '/scan_' . $token . '.idx';
        }
        if (empty($state['sql_file']) && !empty($state['include_database'])) {
            $state['sql_file'] = DatabaseExporter::getExportDirectory() . '/' . $token . '.sql';
        }

        $entriesLog = $packageDir . '/entries_' . $token . '.jsonl';
        $activePartFile = $state['part_file'];

        try {
            // =========================================================================
            // Phase 1: Initialization
            // =========================================================================
            if ($state['phase'] === 'init') {
                $this->initExclusionEngine($state);

                $initRes = WbmArchiveWriter::initializeArchive($activePartFile);
                if (empty($initRes['ok'])) {
                    $state['status'] = 'failed';
                    $state['partial_reason'] = $initRes['error'] ?: 'wbma_init_failed';
                    return $state;
                }
                $state['archive_offset'] = (int) $initRes['offset'];
                $state['last_frame_offset'] = 0;
                $state['last_frame_type'] = 0;
                $state['last_frame_crc32b'] = '';

                if (!empty($state['include_database'])) {
                    $state['phase'] = 'database';
                    if (empty($state['db_state'])) {
                        $state['db_state'] = ExportState::createInitialState(
                            $token,
                            $state['user_id'],
                            $state['selected_tables'],
                            $state['sql_file']
                        );
                    }
                } elseif (!empty($state['include_files'])) {
                    $state['phase'] = 'scan_index';
                } else {
                    $state['phase'] = 'manifest';
                }

                if ((microtime(true) - $startTime) >= $budget) {
                    return $state;
                }
            }

            // =========================================================================
            // Phase 2: Database Export & Streaming into .wbma
            // =========================================================================
            if ($state['phase'] === 'database') {
                while ($state['db_state']['status'] !== 'completed' && $state['db_state']['status'] !== 'failed') {
                    $elapsed = microtime(true) - $startTime;
                    if ($elapsed >= $budget) {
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

                $sqlPath = $state['sql_file'];
                if (!file_exists($sqlPath) || filesize($sqlPath) <= 0) {
                    $state['status'] = 'failed';
                    $state['partial_reason'] = 'completed_sql_export_missing_or_empty';
                    return $state;
                }

                $sqlSize = (int) filesize($sqlPath);
                if (empty($state['db_meta'])) {
                    $state['db_meta'] = [
                        'size_bytes'   => $sqlSize,
                        'sha256'       => ($sqlSize <= (10 * 1048576)) ? hash_file('sha256', $sqlPath) : '',
                        'tables_count' => (int) $state['db_state']['completed_tables'],
                        'rows_count'   => (int) $state['db_state']['total_rows_exported'],
                    ];
                }

                if (!$this->recoverPartFile($state, $activePartFile)) {
                    return $state;
                }

                $outFp = @fopen($activePartFile, 'r+b');
                $sqlFp = @fopen($sqlPath, 'rb');
                if (!$outFp || !$sqlFp) {
                    if ($outFp) @fclose($outFp);
                    if ($sqlFp) @fclose($sqlFp);
                    $state['status'] = 'failed';
                    $state['partial_reason'] = 'unable_to_open_db_stream_handles';
                    return $state;
                }

                try {
                    @fseek($outFp, (int) $state['archive_offset']);
                    $expectedChunks = (int) ceil($sqlSize / WbmArchiveWriter::DEFAULT_CHUNK_SIZE);

                    if (empty($state['db_header_written'])) {
                        if (!WbmArchiveWriter::writeStreamStart($outFp, WbmArchiveWriter::RECORD_DB_START, 0, 0, $sqlSize, $expectedChunks, '', $state)) {
                            $state['status'] = 'failed';
                            $state['partial_reason'] = 'wbma_db_start_write_failed';
                            return $state;
                        }
                        $state['db_header_written'] = true;
                        $state['db_offset'] = 0;
                        $state['db_chunks'] = 0;
                    }

                    @fseek($sqlFp, (int) $state['db_offset']);
                    $allowCompress = ($state['compression'] !== 'store');

                    while ((int) $state['db_offset'] < $sqlSize) {
                        if ((microtime(true) - $startTime) >= $budget) {
                            @fflush($outFp);
                            return $state;
                        }

                        $chunk = @fread($sqlFp, WbmArchiveWriter::DEFAULT_CHUNK_SIZE);
                        if ($chunk === false || $chunk === '') {
                            $state['status'] = 'failed';
                            $state['partial_reason'] = 'sql_read_failed_mid_stream';
                            return $state;
                        }

                        if (!WbmArchiveWriter::writeChunk($outFp, (int) $state['db_chunks'], $chunk, $allowCompress, $state)) {
                            $state['status'] = 'failed';
                            $state['partial_reason'] = 'wbma_db_chunk_write_failed';
                            return $state;
                        }

                        $state['db_chunks']++;
                        $state['db_offset'] += strlen($chunk);
                    }

                    if (!WbmArchiveWriter::writeStreamEnd($outFp, WbmArchiveWriter::RECORD_DB_END, (int) $state['db_chunks'], $sqlSize, $state)) {
                        $state['status'] = 'failed';
                        $state['partial_reason'] = 'wbma_db_end_write_failed';
                        return $state;
                    }
                    @fflush($outFp);
                } finally {
                    @fclose($sqlFp);
                    @fclose($outFp);
                }

                $state['phase'] = !empty($state['include_files']) ? 'scan_index' : 'manifest';
            }

            // =========================================================================
            // Phase 2b: Disk-Backed File Scan Index (Bounded Inside Directory Loop)
            // =========================================================================
            if ($state['phase'] === 'scan_index') {
                $this->initExclusionEngine($state);
                $idxPath = $state['scan_index_file'];
                $idxFp = @fopen($idxPath, 'ab');
                if (!$idxFp) {
                    $state['status'] = 'failed';
                    $state['partial_reason'] = 'unable_to_open_scan_index';
                    return $state;
                }

                $idxBuf = '';
                try {
                    while (!empty($state['queue']) || !empty($state['scan_dir_cursor'])) {
                        if ((microtime(true) - $startTime) >= $budget) {
                            break;
                        }

                        if (!empty($state['scan_dir_cursor'])) {
                            $relDir = $state['scan_dir_cursor']['dir'];
                            $entryOffset = (int) $state['scan_dir_cursor']['offset'];
                            $state['scan_dir_cursor'] = null;
                        } else {
                            $relDir = array_pop($state['queue']);
                            $entryOffset = 0;
                        }

                        $fullDir = $relDir === '' ? $this->rootPath : $this->rootPath . '/' . $relDir;
                        if (!is_dir($fullDir) || !is_readable($fullDir)) {
                            ArchiveState::addWarning($state['warnings'], 'unreadable_directories', $relDir ?: '/');
                            continue;
                        }

                        $children = @scandir($fullDir);
                        if ($children === false) {
                            ArchiveState::addWarning($state['warnings'], 'unreadable_directories', $relDir ?: '/');
                            continue;
                        }

                        $childEntries = array_values(array_diff($children, ['.', '..']));
                        if ($entryOffset === 0 && $relDir !== '') {
                            $normDir = ltrim(str_replace('\\', '/', $relDir), '/');
                            $idxBuf .= "D\t" . $normDir . "\n";
                        }

                        $totalEntries = count($childEntries);
                        for ($i = $entryOffset; $i < $totalEntries; $i++) {
                            if (($i % 50 === 0) && (microtime(true) - $startTime) >= $budget) {
                                $state['scan_dir_cursor'] = ['dir' => $relDir, 'offset' => $i];
                                break 2;
                            }

                            $entry = $childEntries[$i];
                            $entryRelPath = $relDir === '' ? $entry : $relDir . '/' . $entry;
                            $entryFullPath = $fullDir . '/' . $entry;

                            if (is_link($entryFullPath)) {
                                ArchiveState::addWarning($state['warnings'], 'skipped_symlink', $entryRelPath);
                                continue;
                            }

                            if (is_dir($entryFullPath)) {
                                if ($this->exclusionEngine->isExcludedDirectory($entryRelPath)) {
                                    continue;
                                }
                                $state['queue'][] = $entryRelPath;
                            } elseif (is_file($entryFullPath)) {
                                if ($this->exclusionEngine->isExcludedFile($entryRelPath, $entry)) {
                                    continue;
                                }
                                $zipEntryName = ltrim(str_replace('\\', '/', $entryRelPath), '/');
                                if (!WbmArchiveReader::isSafeRelativePath($zipEntryName)) {
                                    continue;
                                }
                                $idxBuf .= "F\t" . $zipEntryName . "\n";
                                $state['scan_indexed_files'] = isset($state['scan_indexed_files']) ? ((int) $state['scan_indexed_files'] + 1) : 1;
                            }
                        }

                        if (strlen($idxBuf) >= 32768) {
                            WbmArchiveWriter::writeAll($idxFp, $idxBuf);
                            $idxBuf = '';
                        }
                    }

                    if ($idxBuf !== '') {
                        WbmArchiveWriter::writeAll($idxFp, $idxBuf);
                    }
                    @fflush($idxFp);
                } finally {
                    @fclose($idxFp);
                }

                if (empty($state['queue']) && empty($state['scan_dir_cursor'])) {
                    $state['phase'] = 'files';
                    $state['idx_offset'] = 0;
                } else {
                    return $state;
                }
            }

            // =========================================================================
            // Phase 3: Incremental File Packaging into .wbma.part
            // =========================================================================
            if ($state['phase'] === 'files') {
                if (!$this->recoverPartFile($state, $activePartFile)) {
                    return $state;
                }

                $idxFp = @fopen($state['scan_index_file'], 'rb');
                $outFp = @fopen($activePartFile, 'r+b');
                if (!$idxFp || !$outFp) {
                    if ($idxFp) @fclose($idxFp);
                    if ($outFp) @fclose($outFp);
                    $state['status'] = 'failed';
                    $state['partial_reason'] = 'unable_to_open_files_phase_handles';
                    return $state;
                }

                $entriesBuffer = '';
                $allowCompress = ($state['compression'] !== 'store');

                try {
                    @fseek($idxFp, (int) $state['idx_offset']);
                    @fseek($outFp, (int) $state['archive_offset']);

                    while (true) {
                        if ((microtime(true) - $startTime) >= $budget) {
                            break;
                        }

                        // Resume an in-progress file stream or read next line from scan index
                        if (empty($state['in_file_stream'])) {
                            $line = fgets($idxFp);
                            if ($line === false) {
                                // Reached EOF of scan index
                                $state['idx_offset'] = (int) ftell($idxFp);
                                $state['phase'] = 'manifest';
                                break;
                            }
                            $state['idx_offset'] = (int) ftell($idxFp);
                            $line = rtrim($line, "\r\n");
                            if ($line === '' || strpos($line, "\t") === false) {
                                continue;
                            }
                            list($recKind, $relPath) = explode("\t", $line, 2);

                            if ($recKind === 'D') {
                                $fullDir = $this->rootPath . '/' . $relPath;
                                $mode = is_dir($fullDir) ? (@fileperms($fullDir) & 0777) : 0755;
                                $mtime = is_dir($fullDir) ? (int) (@filemtime($fullDir) ?: 0) : 0;
                                if (!WbmArchiveWriter::writeDirRecord($outFp, $relPath, $mode ?: 0755, $mtime, $state)) {
                                    $state['status'] = 'failed';
                                    $state['partial_reason'] = 'wbma_dir_write_failed';
                                    return $state;
                                }
                                $state['dir_count']++;
                                continue;
                            }

                            if ($recKind !== 'F') {
                                continue;
                            }

                            $fullPath = $this->rootPath . '/' . $relPath;
                            if (!is_file($fullPath) || !is_readable($fullPath) || is_link($fullPath)) {
                                $state['skipped_count']++;
                                ArchiveState::addWarning($state['warnings'], 'unreadable_file', $relPath);
                                continue;
                            }

                            clearstatcache(true, $fullPath);
                            $fileSize = @filesize($fullPath);
                            if ($fileSize === false) {
                                $state['skipped_count']++;
                                ArchiveState::addWarning($state['warnings'], 'unreadable_file', $relPath);
                                continue;
                            }

                            $mode = (@fileperms($fullPath) & 0777) ?: 0644;
                            $mtime = (int) (@filemtime($fullPath) ?: 0);
                            $expectedChunks = $fileSize > 0 ? (int) ceil($fileSize / WbmArchiveWriter::DEFAULT_CHUNK_SIZE) : 0;

                            if (!WbmArchiveWriter::writeStreamStart($outFp, WbmArchiveWriter::RECORD_FILE_START, $mode, $mtime, $fileSize, $expectedChunks, $relPath, $state)) {
                                $state['status'] = 'failed';
                                $state['partial_reason'] = 'wbma_file_start_write_failed';
                                return $state;
                            }

                            $state['in_file_stream'] = true;
                            $state['current_rel_path'] = $relPath;
                            $state['current_full_path'] = $fullPath;
                            $state['current_file_size'] = (int) $fileSize;
                            $state['current_expected_chunks'] = $expectedChunks;
                            $state['current_file_offset'] = 0;
                            $state['current_chunk_index'] = 0;
                            $state['current_file_chunks'] = 0;
                            $state['current_file_bytes'] = 0;
                            $state['current_rolling_sha256'] = hash('sha256', '');
                        }

                        // Stream chunks for the active file
                        $fileSize = (int) $state['current_file_size'];
                        $fullPath = $state['current_full_path'];
                        $relPath = $state['current_rel_path'];
                        $singlePassShaCtx = ($state['current_file_offset'] === 0)
                            ? hash_init('sha256')
                            : null;

                        if ($fileSize > 0) {
                            $srcFp = @fopen($fullPath, 'rb');
                            if (!$srcFp) {
                                $state['status'] = 'failed';
                                $state['partial_reason'] = 'source_file_open_failed_after_start';
                                return $state;
                            }

                            try {
                                if ($state['current_file_offset'] > 0) {
                                    @fseek($srcFp, (int) $state['current_file_offset']);
                                }

                                while ((int) $state['current_file_offset'] < $fileSize) {
                                    if ((microtime(true) - $startTime) >= $budget) {
                                        @fflush($outFp);
                                        if ($entriesBuffer !== '') {
                                            if (@file_put_contents($entriesLog, $entriesBuffer, FILE_APPEND) === false) {
                                                $state['status'] = 'failed';
                                                $state['partial_reason'] = 'entries_log_write_failed';
                                                return $state;
                                            }
                                            $entriesBuffer = '';
                                        }
                                        return $state;
                                    }

                                    $remainingBytes = $fileSize - (int) $state['current_file_offset'];
                                    $readLen = min(WbmArchiveWriter::DEFAULT_CHUNK_SIZE, $remainingBytes);
                                    $buf = @fread($srcFp, $readLen);
                                    if ($buf === false || $buf === '') {
                                        $state['status'] = 'failed';
                                        $state['partial_reason'] = 'source_file_read_failed_mid_stream';
                                        return $state;
                                    }

                                    if ($singlePassShaCtx !== null) {
                                        hash_update($singlePassShaCtx, $buf);
                                    }
                                    $prevChain = !empty($state['current_rolling_sha256']) ? (string) $state['current_rolling_sha256'] : hash('sha256', '');
                                    $state['current_rolling_sha256'] = hash('sha256', hex2bin($prevChain) . hash('sha256', $buf, true));

                                    if (!WbmArchiveWriter::writeChunk($outFp, (int) $state['current_chunk_index'], $buf, $allowCompress, $state)) {
                                        $state['status'] = 'failed';
                                        $state['partial_reason'] = 'wbma_file_chunk_write_failed';
                                        return $state;
                                    }

                                    $len = strlen($buf);
                                    $state['current_chunk_index']++;
                                    $state['current_file_chunks']++;
                                    $state['current_file_offset'] += $len;
                                    $state['current_file_bytes'] += $len;
                                    $state['processed_bytes'] += (float) $len;
                                }
                            } finally {
                                @fclose($srcFp);
                            }
                        }

                        if (!WbmArchiveWriter::writeStreamEnd($outFp, WbmArchiveWriter::RECORD_FILE_END, (int) $state['current_file_chunks'], (int) $state['current_file_bytes'], $state)) {
                            $state['status'] = 'failed';
                            $state['partial_reason'] = 'wbma_file_end_write_failed';
                            return $state;
                        }

                        $entryMeta = [
                            'name'           => $relPath,
                            'size'           => $fileSize,
                            'rolling_sha256' => !empty($state['current_rolling_sha256']) ? (string) $state['current_rolling_sha256'] : hash('sha256', ''),
                        ];
                        if ($singlePassShaCtx !== null) {
                            $entryMeta['sha256'] = hash_final($singlePassShaCtx);
                        }
                        $entriesBuffer .= json_encode($entryMeta) . "\n";

                        $state['processed_files']++;
                        $state['in_file_stream'] = false;
                        $state['current_rel_path'] = '';
                        $state['current_full_path'] = '';
                        $state['current_rolling_sha256'] = '';

                        if (strlen($entriesBuffer) >= 32768) {
                            if (@file_put_contents($entriesLog, $entriesBuffer, FILE_APPEND) === false) {
                                $state['status'] = 'failed';
                                $state['partial_reason'] = 'entries_log_write_failed';
                                return $state;
                            }
                            $entriesBuffer = '';
                        }
                    }

                    if ($entriesBuffer !== '') {
                        if (@file_put_contents($entriesLog, $entriesBuffer, FILE_APPEND) === false) {
                            $state['status'] = 'failed';
                            $state['partial_reason'] = 'entries_log_write_failed';
                            return $state;
                        }
                        $entriesBuffer = '';
                    }
                    if (!@fflush($outFp)) {
                        $state['status'] = 'failed';
                        $state['partial_reason'] = 'wbma_flush_failed';
                        return $state;
                    }
                } finally {
                    if ($entriesBuffer !== '') {
                        @file_put_contents($entriesLog, $entriesBuffer, FILE_APPEND);
                    }
                    @fclose($outFp);
                    @fclose($idxFp);
                }

                if ($state['phase'] !== 'manifest') {
                    return $state;
                }
            }

            // =========================================================================
            // Phase 4: Streamed Manifest Generation & WBME Footer
            // =========================================================================
            if ($state['phase'] === 'manifest') {
                if (!$this->recoverPartFile($state, $activePartFile)) {
                    return $state;
                }

                $baseManifest = ManifestGenerator::generate($state, []);
                $baseManifest['package']['filesystem']['total_entries'] = (int) $state['processed_files'];
                $baseJson = wp_json_encode($baseManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

                $manifestTmp = $packageDir . '/manifest_' . $token . '.tmp';
                $mFp = @fopen($manifestTmp, 'wb');
                if (!$mFp) {
                    $state['status'] = 'failed';
                    $state['partial_reason'] = 'unable_to_open_manifest_temp';
                    return $state;
                }

                $entriesCount = 0;
                try {
                    $marker = '"entries": []';
                    $pos = strpos($baseJson, $marker);
                    if ($pos === false) {
                        $marker = '"entries":[]';
                        $pos = strpos($baseJson, $marker);
                    }

                    if ($pos === false) {
                        WbmArchiveWriter::writeAll($mFp, $baseJson);
                    } else {
                        WbmArchiveWriter::writeAll($mFp, substr($baseJson, 0, $pos) . "\"entries\": [\n");
                        if (file_exists($entriesLog)) {
                            $eFp = @fopen($entriesLog, 'rb');
                            if ($eFp) {
                                $first = true;
                                while (($line = fgets($eFp)) !== false) {
                                    $line = trim($line);
                                    if ($line === '') continue;
                                    WbmArchiveWriter::writeAll($mFp, ($first ? '        ' : ",\n        ") . $line);
                                    $first = false;
                                    $entriesCount++;
                                }
                                @fclose($eFp);
                            }
                        }
                        WbmArchiveWriter::writeAll($mFp, "\n    ]" . substr($baseJson, $pos + strlen($marker)));
                    }
                    @fflush($mFp);
                } finally {
                    @fclose($mFp);
                }

                $manifestJson = @file_get_contents($manifestTmp);
                @unlink($manifestTmp);
                if ($manifestJson === false) {
                    $state['status'] = 'failed';
                    $state['partial_reason'] = 'unable_to_read_streamed_manifest';
                    return $state;
                }

                $outFp = @fopen($activePartFile, 'r+b');
                if (!$outFp) {
                    $state['status'] = 'failed';
                    $state['partial_reason'] = 'manifest_wbma_open_failed';
                    return $state;
                }

                try {
                    @fseek($outFp, (int) $state['archive_offset']);
                    if (!WbmArchiveWriter::writeManifestAndFooter($outFp, $manifestJson, (int) $state['dir_count'], (int) $state['processed_files'], $state)) {
                        $state['status'] = 'failed';
                        $state['partial_reason'] = 'wbma_manifest_footer_write_failed';
                        return $state;
                    }
                } finally {
                    @fclose($outFp);
                }

                $manifestSummary = $baseManifest;
                unset($manifestSummary['entries']);
                $manifestSummary['entries_count'] = $entriesCount;
                $state['manifest'] = $manifestSummary;
                $state['phase'] = 'validating';
            }

            // =========================================================================
            // Phase 5: Finalization & Promotion
            // =========================================================================
            if ($state['phase'] === 'validating') {
                if (!empty($state['skip_full_validation'])) {
                    $hdrMeta = WbmArchiveReader::readHeaderAndFooter($activePartFile);
                    if (empty($hdrMeta['valid'])) {
                        $state['status'] = 'failed';
                        $state['partial_reason'] = 'footer_verification_failed: ' . ($hdrMeta['error'] ?? 'unknown');
                        return $state;
                    }
                } else {
                    $valResult = ArchiveValidator::validate($activePartFile, $state);
                    $state['validation_result'] = $valResult;
                    if (!$valResult['valid']) {
                        $state['status'] = 'failed';
                        $state['partial_reason'] = 'integrity_validation_failed: ' . implode('; ', $valResult['errors']);
                        return $state;
                    }
                }

                if (!file_exists($activePartFile)) {
                    $state['status'] = 'failed';
                    $state['partial_reason'] = 'final_archive_part_missing';
                    return $state;
                }

                $destArchive = $state['archive_file'];
                $prevBackup = null;
                if (file_exists($destArchive)) {
                    $prevBackup = $destArchive . '.wbm_prev_' . bin2hex(random_bytes(4));
                    if (!@rename($destArchive, $prevBackup)) {
                        $state['status'] = 'failed';
                        $state['partial_reason'] = 'final_archive_backup_failed';
                        return $state;
                    }
                }

                if (!@rename($activePartFile, $destArchive)) {
                    if ($prevBackup !== null && file_exists($prevBackup)) {
                        @rename($prevBackup, $destArchive);
                    }
                    $state['status'] = 'failed';
                    $state['partial_reason'] = 'final_archive_rename_failed';
                    return $state;
                }

                $cleanupWarnings = isset($state['cleanup_warnings']) && is_array($state['cleanup_warnings']) ? $state['cleanup_warnings'] : [];
                if ($prevBackup !== null && file_exists($prevBackup) && !@unlink($prevBackup)) {
                    $cleanupWarnings[] = 'Failed to remove previous archive backup: ' . basename($prevBackup);
                }

                $pkgSize = @filesize($destArchive);
                if ($pkgSize === false) {
                    $state['status'] = 'failed';
                    $state['partial_reason'] = 'final_archive_stat_failed';
                    return $state;
                }

                $state['package_size'] = (int) $pkgSize;
                // Bounded O(1) structural fingerprint derived from verified manifest/footer metadata
                $state['package_fingerprint'] = hash(
                    'sha256',
                    $state['archive_offset'] . '|' . ($state['manifest_offset'] ?? 0) . '|' . $state['dir_count'] . '|' . $state['processed_files'] . '|' . ($state['last_frame_crc32b'] ?? '')
                );
                $state['package_hash'] = null;
                $state['status'] = 'completed';
                $state['phase'] = 'completed';

                // Cleanup intermediate files safely with failure reporting
                foreach ([$state['sql_file'], $state['scan_index_file'], $entriesLog] as $tmpFile) {
                    if (!empty($tmpFile) && file_exists($tmpFile) && !is_link($tmpFile)) {
                        if (!@unlink($tmpFile)) {
                            $wMsg = 'Failed to remove temporary archive artifact: ' . basename($tmpFile);
                            $cleanupWarnings[] = $wMsg;
                            if (class_exists('\WBM\Core\Logger')) {
                                \WBM\Core\Logger::warning($wMsg, $state['job_id'] ?? null, 'archive_build');
                            }
                        }
                    }
                }
                $state['cleanup_warnings'] = $cleanupWarnings;
            }
        } finally {
            $state['elapsed_seconds'] += microtime(true) - $startTime;
        }

        return $state;
    }

    /**
     * Recover .wbma.part to last verified checkpoint, or restart cleanly if corrupted.
     *
     * @param array  $state
     * @param string $partFile
     * @return bool False if unrecoverable (either restarted for next slice or failed after max restarts).
     */
    private function recoverPartFile(array &$state, $partFile)
    {
        $rec = WbmArchiveWriter::recoverToCheckpoint($partFile, $state);
        if ($rec['status'] === 'aligned' || $rec['status'] === 'truncated') {
            return true;
        }

        $state['restart_count'] = isset($state['restart_count']) ? ((int) $state['restart_count'] + 1) : 1;
        if ($state['restart_count'] > self::MAX_RECOVERY_RESTARTS) {
            $state['status'] = 'failed';
            $state['partial_reason'] = 'recovery_failed_' . ($rec['error'] ?: 'unrecoverable');
            return false;
        }

        // Clean restart from init
        @unlink($partFile);
        if (!empty($state['scan_index_file']) && file_exists($state['scan_index_file'])) {
            @unlink($state['scan_index_file']);
        }
        $entriesLog = dirname($partFile) . '/wbma_entries_' . ($state['token'] ?? '') . '.jsonl';
        if (!empty($state['token']) && file_exists($entriesLog)) {
            @unlink($entriesLog);
        }
        $state['phase'] = 'init';
        $state['queue'] = [''];
        $state['scan_dir_cursor'] = null;
        $state['idx_offset'] = 0;
        $state['archive_offset'] = 0;
        $state['last_frame_offset'] = 0;
        $state['last_frame_type'] = 0;
        $state['last_frame_crc32b'] = '';
        $state['in_file_stream'] = false;
        $state['processed_files'] = 0;
        $state['processed_bytes'] = 0;
        $state['dir_count'] = 0;
        $state['db_header_written'] = false;
        $state['db_offset'] = 0;
        $state['db_chunks'] = 0;

        return false;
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
