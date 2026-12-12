<?php

namespace WBM\Restore;

use ZipArchive;
use WBM\Core\Logger;
use WBM\Storage\Schema;

defined('ABSPATH') || exit;

/**
 * Safe, bounded file restoration engine.
 *
 * Extracts archive entries into an isolated temporary staging directory,
 * validates entry paths and integrity against the manifest, synchronizes
 * files into the destination, and purges staging artifacts.
 */
class FileRestorer
{
    /**
     * Get isolated staging directory for a restore job.
     *
     * @param string $jobId
     * @return string
     */
    public static function getStagingDirectory($jobId)
    {
        $baseDir = Schema::ensureStorageDirectory();
        $stagingDir = wp_normalize_path($baseDir . '/temp/restore_' . preg_replace('/[^a-f0-9]/i', '', $jobId));
        if (!file_exists($stagingDir)) {
            @wp_mkdir_p($stagingDir);
        }
        return $stagingDir;
    }

    /**
     * Execute a time-bounded slice of file extraction to staging.
     *
     * @param string     $zipPath       Absolute path to backup ZIP archive.
     * @param string     $jobId         Job identifier.
     * @param array      $cursor        Current extraction cursor.
     * @param array|null $manifest      Package manifest array.
     * @param float      $budgetSeconds Execution time budget in seconds.
     * @return array Updated cursor and execution result.
     */
    public static function extractSlice($zipPath, $jobId, array $cursor = [], $manifest = null, $budgetSeconds = 15.0)
    {
        if (!file_exists($zipPath) || !is_readable($zipPath)) {
            return [
                'success' => false,
                'done'    => false,
                'error'   => 'Archive file is missing or unreadable: ' . basename($zipPath),
                'cursor'  => $cursor,
            ];
        }

        $stagingDir = self::getStagingDirectory($jobId);
        $entryIndex = isset($cursor['entry_index']) ? (int) $cursor['entry_index'] : 0;
        $filesExtracted = isset($cursor['files_extracted']) ? (int) $cursor['files_extracted'] : 0;
        $bytesExtracted = isset($cursor['bytes_extracted']) ? (float) $cursor['bytes_extracted'] : 0.0;
        $extractedList = isset($cursor['extracted_list']) && is_array($cursor['extracted_list']) ? $cursor['extracted_list'] : [];

        $isWbma = \WBM\Archive\WbmArchiveReader::isWbmaFile($zipPath);
        if ($isWbma && (!is_array($manifest) || empty($manifest['entries']))) {
            $loadedManifest = \WBM\Archive\WbmArchiveReader::readManifest($zipPath);
            if (is_array($loadedManifest)) {
                $manifest = $loadedManifest;
            }
        }

        $manifestHashes = [];
        $manifestRolling = [];
        if (is_array($manifest) && !empty($manifest['entries']) && is_array($manifest['entries'])) {
            foreach ($manifest['entries'] as $me) {
                if (isset($me['name'], $me['sha256'])) {
                    $manifestHashes[$me['name']] = $me['sha256'];
                }
                if (isset($me['name'], $me['rolling_sha256'])) {
                    $manifestRolling[$me['name']] = $me['rolling_sha256'];
                }
            }
        }

        if ($isWbma) {
            $wbmaCursor = $cursor;
            $res = \WBM\Archive\WbmArchiveReader::extractSlice($zipPath, $stagingDir, $wbmaCursor, $budgetSeconds, [
                'skip_regex'       => '/(?:^|\/)(?:wbm_backup_[a-f0-9_]+\.(?:zip|wbma)|wbm_installer_.*\.php|\.wbm_installer_done\.lock|\.(?:zip|wbma)\.part)$/i',
                'manifest_hashes'  => $manifestHashes,
                'manifest_rolling' => $manifestRolling,
            ]);
            if (empty($res['success'])) {
                Logger::error($res['error'] ?? 'WBMA extraction failed.', $jobId, 'file_extraction');
            }
            return $res;
        }

        $zip = new ZipArchive();
        $res = $zip->open($zipPath, ZipArchive::RDONLY);
        if ($res !== true) {
            return [
                'success' => false,
                'done'    => false,
                'error'   => "Failed to open archive for extraction (error code: {$res}).",
                'cursor'  => $cursor,
            ];
        }

        $startTime = microtime(true);
        $numFiles = $zip->numFiles;

        try {
            while ($entryIndex < $numFiles) {
                // Check time budget
                if ((microtime(true) - $startTime) >= $budgetSeconds) {
                    break;
                }

                $stat = $zip->statIndex($entryIndex);
                $entryIndex++;

                if (!$stat || !isset($stat['name'])) {
                    continue;
                }

                $entryName = $stat['name'];

                // Skip package metadata and database dump during file extraction
                if ($entryName === 'manifest.json' || $entryName === 'database.sql') {
                    continue;
                }

                // Skip recursive backup archives, temporary lock files, and installer scripts during restoration
                if (preg_match('/(?:^|\/)(?:wbm_backup_[a-f0-9_]+\.zip|wbm_installer_.*\.php|\.wbm_installer_done\.lock|\.zip\.part)$/i', $entryName)) {
                    $filesExtracted++;
                    continue;
                }

                // Path safety verification
                if (strpos($entryName, '../') !== false || strpos($entryName, '..\\') !== false ||
                    strpos($entryName, '/') === 0 || strpos($entryName, '\\') === 0 ||
                    preg_match('/^[a-zA-Z]:/', $entryName) || strpos($entryName, "\0") !== false) {
                    Logger::error("Security alert: rejected unsafe entry `{$entryName}` in job {$jobId}.", $jobId, 'file_extraction');
                    return [
                        'success' => false,
                        'done'    => false,
                        'error'   => "Malicious or unsafe path traversal entry detected: `{$entryName}`",
                        'cursor'  => $cursor,
                    ];
                }

                // Reject symbolic link entries (Unix mode S_IFLNK = 0120000 / 0xA000)
                $opsys = 0;
                $attr = 0;
                if (method_exists($zip, 'getExternalAttributesIndex') && $zip->getExternalAttributesIndex($entryIndex - 1, $opsys, $attr)) {
                    if ((($attr >> 16) & 0170000) === 0120000) {
                        Logger::error("Security violation: rejected symbolic link entry `{$entryName}` in job {$jobId}.", $jobId, 'file_extraction');
                        return [
                            'success' => false,
                            'done'    => false,
                            'error'   => "Security violation: symbolic link entries are not permitted in backup packages: `{$entryName}`",
                            'cursor'  => $cursor,
                        ];
                    }
                }

                $targetStagingPath = wp_normalize_path($stagingDir . '/' . $entryName);

                // Ensure target staging path stays strictly within stagingDir
                if (strpos($targetStagingPath, $stagingDir) !== 0) {
                    return [
                        'success' => false,
                        'done'    => false,
                        'error'   => "Path resolved outside staging directory: `{$entryName}`",
                        'cursor'  => $cursor,
                    ];
                }

                $isDir = substr($entryName, -1) === '/' || substr($entryName, -1) === '\\';

                if ($isDir) {
                    if (!file_exists($targetStagingPath)) {
                        @wp_mkdir_p($targetStagingPath);
                    }
                    continue;
                }

                // Ensure parent directory exists
                $parentDir = dirname($targetStagingPath);
                if (!file_exists($parentDir)) {
                    @wp_mkdir_p($parentDir);
                }

                // Extract file content via stream
                $stream = $zip->getStream($entryName);
                if (!$stream) {
                    Logger::error("Could not open stream for archive entry `{$entryName}`.", $jobId, 'file_extraction');
                    return [
                        'success' => false,
                        'done'    => false,
                        'error'   => "Could not open stream for archive entry `{$entryName}`.",
                        'cursor'  => $cursor,
                    ];
                }

                $outFp = @fopen($targetStagingPath, 'wb');
                if (!$outFp) {
                    fclose($stream);
                    return [
                        'success' => false,
                        'done'    => false,
                        'error'   => "Cannot open target file for writing: `{$entryName}`",
                        'cursor'  => $cursor,
                    ];
                }

                if (function_exists('set_time_limit')) {
                    @set_time_limit(60);
                }

                $chunkSize = 1048576; // 1MB chunks
                $copiedBytes = 0;
                $writeError = false;
                while (!feof($stream)) {
                    $buf = fread($stream, $chunkSize);
                    if ($buf === false) {
                        $writeError = true;
                        break;
                    }
                    if ($buf === '') {
                        break;
                    }
                    $expectedLen = strlen($buf);
                    $written = @fwrite($outFp, $buf);
                    if ($written === false || $written < $expectedLen) {
                        $writeError = true;
                        break;
                    }
                    $copiedBytes += $written;
                }
                fclose($stream);
                fclose($outFp);

                $actualDiskSize = @filesize($targetStagingPath);
                if ($writeError || $actualDiskSize === false || (int) $actualDiskSize !== $copiedBytes) {
                    @unlink($targetStagingPath);
                    Logger::error("Write verification failed while extracting `{$entryName}`.", $jobId, 'file_extraction');
                    return [
                        'success' => false,
                        'done'    => false,
                        'error'   => "Failed to write complete staged file for `{$entryName}`.",
                        'cursor'  => $cursor,
                    ];
                }

                // Verify file integrity against manifest if manifest entries are provided
                if (!empty($manifestHashes)) {
                    if (!isset($manifestHashes[$entryName])) {
                        @unlink($targetStagingPath);
                        Logger::error("Security violation: rejected unexpected archive entry `{$entryName}` not in package manifest.", $jobId, 'file_extraction');
                        return [
                            'success' => false,
                            'done'    => false,
                            'error'   => "Security violation: archive entry `{$entryName}` is not listed in package manifest.",
                            'cursor'  => $cursor,
                        ];
                    }

                    $actualHash = hash_file('sha256', $targetStagingPath);
                    $expectedHash = $manifestHashes[$entryName];
                    if ($actualHash !== $expectedHash) {
                        @unlink($targetStagingPath);
                        Logger::error("Integrity failure: checksum mismatch for `{$entryName}`. Expected: {$expectedHash}, computed: {$actualHash}.", $jobId, 'file_extraction');
                        return [
                            'success' => false,
                            'done'    => false,
                            'error'   => "Integrity failure: checksum mismatch for archive entry `{$entryName}`.",
                            'cursor'  => $cursor,
                        ];
                    }
                }

                $filesExtracted++;
                $bytesExtracted += (float) ($copiedBytes !== false ? $copiedBytes : 0);
                $extractedList[] = $entryName;
            }

            $isDone = ($entryIndex >= $numFiles);

            return [
                'success' => true,
                'done'    => $isDone,
                'cursor'  => [
                    'entry_index'     => $entryIndex,
                    'total_entries'   => $numFiles,
                    'files_extracted' => $filesExtracted,
                    'bytes_extracted' => $bytesExtracted,
                    'extracted_list'  => $extractedList,
                    'progress_pct'    => $numFiles > 0 ? min(100.0, round(($entryIndex / $numFiles) * 100, 1)) : 100.0,
                ],
            ];
        } finally {
            $zip->close();
        }
    }

    /**
     * Synchronize staged files to destination directory.
     *
     * @param string      $jobId           Job identifier.
     * @param array       $extractedList   List of extracted relative entry names.
     * @param string|null $destinationRoot Target root directory (default ABSPATH).
     * @return array ['success' => bool, 'synced_count' => int, 'error' => string|null]
     */
    public static function syncStagedFiles($jobId, array $extractedList, $destinationRoot = null)
    {
        $cursor = [];
        $res = self::syncStagedFilesSlice($jobId, $extractedList, $cursor, $destinationRoot, 0.0);
        return [
            'success'      => $res['success'],
            'synced_count' => $res['synced_count'],
            'error'        => $res['error'],
        ];
    }

    /**
     * Time-sliced synchronization of extracted staging files to the live destination.
     *
     * @param string      $jobId
     * @param array       $extractedList
     * @param array       $cursor
     * @param string|null $destinationRoot
     * @param float       $budgetSeconds 0 or negative for unbounded execution.
     * @return array ['success' => bool, 'done' => bool, 'synced_count' => int, 'error' => string|null, 'cursor' => array]
     */
    public static function syncStagedFilesSlice($jobId, array $extractedList, array &$cursor = [], $destinationRoot = null, $budgetSeconds = 15.0)
    {
        if (empty($destinationRoot)) {
            $destinationRoot = ABSPATH;
        }
        $destinationRoot = wp_normalize_path(rtrim($destinationRoot, '/\\'));
        $stagingDir = self::getStagingDirectory($jobId);

        $total = count($extractedList);
        $index = isset($cursor['index']) ? (int) $cursor['index'] : 0;
        $syncedCount = isset($cursor['synced_count']) ? (int) $cursor['synced_count'] : 0;
        $errors = isset($cursor['errors']) && is_array($cursor['errors']) ? $cursor['errors'] : [];

        // Protection patterns: paths that should NEVER be overwritten by restore
        $protectedPatterns = [
            'wp-content/uploads/wbm-backups/.locks',
            'wp-content/uploads/wbm-backups/temp',
            'wp-content/plugins/wp-backup-migrator',
        ];

        $startTime = microtime(true);
        $hasBudget = ($budgetSeconds > 0.0);
        $processedInSlice = 0;

        while ($index < $total) {
            if ($hasBudget && ($processedInSlice % 50 === 0) && (microtime(true) - $startTime) >= $budgetSeconds) {
                $cursor = [
                    'index'        => $index,
                    'total'        => $total,
                    'synced_count' => $syncedCount,
                    'errors'       => array_slice($errors, 0, 10),
                    'progress_pct' => $total > 0 ? round(($index / $total) * 100, 1) : 100.0,
                ];
                return [
                    'success'      => true,
                    'done'         => false,
                    'synced_count' => $syncedCount,
                    'error'        => null,
                    'cursor'       => $cursor,
                ];
            }

            $relPath = $extractedList[$index];
            $index++;
            $processedInSlice++;

            $cleanRel = ltrim(str_replace('\\', '/', $relPath), '/');

            // Skip protected plugin internal paths
            $isProtected = false;
            foreach ($protectedPatterns as $pattern) {
                if (strpos($cleanRel, $pattern) === 0) {
                    $isProtected = true;
                    break;
                }
            }
            if ($isProtected) {
                continue;
            }

            $sourcePath = wp_normalize_path($stagingDir . '/' . $cleanRel);
            $targetPath = wp_normalize_path($destinationRoot . '/' . $cleanRel);

            // Canonical boundary check: ensure target stays strictly within destinationRoot (avoiding prefix collision)
            $canonicalRoot = rtrim($destinationRoot, '/') . '/';
            if ($targetPath !== $destinationRoot && strpos($targetPath . '/', $canonicalRoot) !== 0) {
                Logger::error("Blocked attempt to write outside destination: {$targetPath}", $jobId, 'file_sync');
                continue;
            }

            // Symlink defenses: reject if target file or any parent directory is a symbolic link
            if (is_link($targetPath)) {
                Logger::error("Blocked attempt to write through symbolic link target: {$targetPath}", $jobId, 'file_sync');
                continue;
            }

            $parentCheck = dirname($targetPath);
            $hasSymlinkParent = false;
            while ($parentCheck && strlen($parentCheck) >= strlen($destinationRoot)) {
                if (is_link($parentCheck)) {
                    $hasSymlinkParent = true;
                    break;
                }
                $parent = dirname($parentCheck);
                if ($parent === $parentCheck) {
                    break;
                }
                $parentCheck = $parent;
            }
            if ($hasSymlinkParent) {
                Logger::error("Blocked attempt to write through symbolic link parent: {$targetPath}", $jobId, 'file_sync');
                continue;
            }

            if (!file_exists($sourcePath)) {
                $errors[] = "Staged source file missing for `{$cleanRel}`";
                continue;
            }

            $targetDir = dirname($targetPath);
            if (!file_exists($targetDir) && !@wp_mkdir_p($targetDir)) {
                if (count($errors) < 10) {
                    $errors[] = "Failed to create destination directory for `{$cleanRel}`";
                }
                continue;
            }

            $promoError = null;
            if (!self::promoteStagedFile($sourcePath, $targetPath, $promoError)) {
                if (count($errors) < 10) {
                    $errors[] = $promoError ?: "Failed to safely promote file `{$cleanRel}`";
                }
            } else {
                $syncedCount++;
            }
        }

        $cursor = [
            'index'        => $total,
            'total'        => $total,
            'synced_count' => $syncedCount,
            'errors'       => array_slice($errors, 0, 10),
            'progress_pct' => 100.0,
        ];

        if (!empty($errors)) {
            return [
                'success'       => false,
                'done'          => true,
                'synced_count'  => $syncedCount,
                'partial_files' => ($syncedCount > 0),
                'error'         => implode('; ', array_slice($errors, 0, 3)),
                'cursor'        => $cursor,
            ];
        }

        return [
            'success'       => true,
            'done'          => true,
            'synced_count'  => $syncedCount,
            'partial_files' => false,
            'error'         => null,
            'cursor'        => $cursor,
        ];
    }

    /**
     * Recursively delete the temporary staging directory for a job.
     *
     * @param string $jobId
     * @return bool
     */
    public static function cleanupStaging($jobId)
    {
        $baseDir = Schema::ensureStorageDirectory();
        $cleanJobId = preg_replace('/[^a-f0-9]/i', '', $jobId);
        if (empty($cleanJobId)) {
            return false;
        }

        $stagingDir = wp_normalize_path($baseDir . '/temp/restore_' . $cleanJobId);
        if (!file_exists($stagingDir) || !is_dir($stagingDir)) {
            return true;
        }

        return self::deleteDirectoryRecursive($stagingDir);
    }

    /**
     * Time-sliced cleanup of the temporary staging directory for a job.
     *
     * @param string $jobId
     * @param float  $budgetSeconds
     * @return array ['done' => bool, 'deleted_count' => int]
     */
    public static function cleanupStagingSlice($jobId, $budgetSeconds = 15.0)
    {
        $baseDir = Schema::ensureStorageDirectory();
        $cleanJobId = preg_replace('/[^a-f0-9]/i', '', $jobId);
        if (empty($cleanJobId)) {
            return ['done' => true, 'deleted_count' => 0];
        }

        $stagingDir = wp_normalize_path($baseDir . '/temp/restore_' . $cleanJobId);
        if (!file_exists($stagingDir) || !is_dir($stagingDir)) {
            return ['done' => true, 'deleted_count' => 0];
        }

        $startTime = microtime(true);
        $deletedCount = 0;
        $timedOut = false;

        $deleteSlice = function ($dir) use (&$deleteSlice, &$deletedCount, &$timedOut, $startTime, $budgetSeconds) {
            if ($timedOut) {
                return false;
            }
            $items = @scandir($dir);
            if ($items === false) {
                return false;
            }
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                if (($deletedCount % 100 === 0) && (microtime(true) - $startTime) >= $budgetSeconds) {
                    $timedOut = true;
                    return false;
                }
                $path = $dir . '/' . $item;
                if (is_dir($path) && !is_link($path)) {
                    $deleteSlice($path);
                    if ($timedOut) {
                        return false;
                    }
                } else {
                    @unlink($path);
                    $deletedCount++;
                }
            }
            if (!$timedOut) {
                @rmdir($dir);
                $deletedCount++;
            }
            return !$timedOut;
        };

        $deleteSlice($stagingDir);

        return [
            'done'          => !$timedOut && !file_exists($stagingDir),
            'deleted_count' => $deletedCount,
        ];
    }

    /**
     * Safe recursive directory deletion restricted to designated directory.
     *
     * @param string $dir
     * @return bool
     */
    private static function deleteDirectoryRecursive($dir)
    {
        if (!is_dir($dir)) {
            return @unlink($dir);
        }

        $items = @scandir($dir);
        if ($items === false) {
            return false;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                self::deleteDirectoryRecursive($path);
            } else {
                @unlink($path);
            }
        }

        return @rmdir($dir);
    }

    /**
     * Safely promote a single staged file into its destination path.
     *
     * Copies to a temporary file on the destination filesystem, validates byte
     * size and SHA-256 checksum, and only then replaces any existing file.
     *
     * @param string        $sourcePath
     * @param string        $targetPath
     * @param string|null   $error
     * @param callable|null $copyOverride Optional test hook for temp-copy fault injection.
     * @return bool
     */
    private static function promoteStagedFile($sourcePath, $targetPath, &$error = null, $copyOverride = null)
    {
        $error = null;
        $expectedSize = @filesize($sourcePath);
        $expectedHash = @hash_file('sha256', $sourcePath);
        if ($expectedSize === false || $expectedHash === false) {
            $error = 'Failed to read staged source metadata for `' . basename($targetPath) . '`';
            return false;
        }

        $tmpTarget = $targetPath . '.wbm_tmp_' . bin2hex(random_bytes(4));
        $actualHash = null;

        if ($copyOverride !== null) {
            $copiedOk = (bool) call_user_func($copyOverride, $sourcePath, $tmpTarget);
            $actualHash = ($copiedOk && file_exists($tmpTarget)) ? @hash_file('sha256', $tmpTarget) : false;
        } else {
            $copiedOk = self::streamCopyAndHash($sourcePath, $tmpTarget, $actualHash);
        }

        if (!$copiedOk || !file_exists($tmpTarget)) {
            @unlink($tmpTarget);
            $error = 'Temporary copy failed for `' . basename($targetPath) . '`';
            return false;
        }

        $actualSize = @filesize($tmpTarget);
        if (
            $actualSize === false
            || (int) $actualSize !== (int) $expectedSize
            || !is_string($actualHash)
            || !hash_equals($expectedHash, $actualHash)
        ) {
            @unlink($tmpTarget);
            $error = 'Temporary file size or SHA-256 verification failed for `' . basename($targetPath) . '`';
            return false;
        }

        if (!file_exists($targetPath)) {
            if (!@rename($tmpTarget, $targetPath)) {
                @unlink($tmpTarget);
                $error = 'Failed to place promoted file `' . basename($targetPath) . '`';
                return false;
            }
            return true;
        }

        if (is_dir($targetPath)) {
            @unlink($tmpTarget);
            $error = 'Destination path is an existing directory for `' . basename($targetPath) . '`';
            return false;
        }

        // Try direct rename first (atomic on POSIX and writable Windows targets).
        if (@rename($tmpTarget, $targetPath)) {
            return true;
        }

        // Fallback for Windows/WAMP when rename over an existing file fails:
        // move live file to backup first without deleting it, then promote temp.
        $backupPath = $targetPath . '.wbm_bak_' . bin2hex(random_bytes(4));
        if (!@rename($targetPath, $backupPath)) {
            @unlink($tmpTarget);
            $error = 'Failed to replace existing destination file `' . basename($targetPath) . '`';
            return false;
        }

        if (!@rename($tmpTarget, $targetPath)) {
            @rename($backupPath, $targetPath);
            @unlink($tmpTarget);
            $error = 'Failed to promote temporary file over `' . basename($targetPath) . '`';
            return false;
        }

        @unlink($backupPath);
        return true;
    }

    /**
     * Stream-copy a file in bounded chunks, detecting short writes and computing SHA-256.
     *
     * @param string      $src
     * @param string      $dst
     * @param string|null $outHash
     * @return bool
     */
    private static function streamCopyAndHash($src, $dst, &$outHash = null)
    {
        $outHash = null;
        $inFp = @fopen($src, 'rb');
        if (!$inFp) {
            return false;
        }

        $outFp = @fopen($dst, 'wb');
        if (!$outFp) {
            fclose($inFp);
            return false;
        }

        $hashCtx = hash_init('sha256');
        $ok = true;

        while (!feof($inFp)) {
            $chunk = @fread($inFp, 65536);
            if ($chunk === false) {
                $ok = false;
                break;
            }
            if ($chunk !== '') {
                $len = strlen($chunk);
                $written = @fwrite($outFp, $chunk);
                if ($written === false || $written !== $len) {
                    $ok = false;
                    break;
                }
                hash_update($hashCtx, $chunk);
            }
        }

        if ($ok && !@fflush($outFp)) {
            $ok = false;
        }

        fclose($outFp);
        fclose($inFp);

        if ($ok) {
            $outHash = hash_final($hashCtx);
        }

        return $ok;
    }
}
