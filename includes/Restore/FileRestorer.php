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

        $manifestHashes = [];
        if (is_array($manifest) && !empty($manifest['entries']) && is_array($manifest['entries'])) {
            foreach ($manifest['entries'] as $me) {
                if (isset($me['name'], $me['sha256'])) {
                    $manifestHashes[$me['name']] = $me['sha256'];
                }
            }
        }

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
                    Logger::warning("Could not open stream for archive entry `{$entryName}`.", $jobId, 'file_extraction');
                    continue;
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
                while (!feof($stream)) {
                    $buf = fread($stream, $chunkSize);
                    if ($buf === false || $buf === '') {
                        break;
                    }
                    $written = fwrite($outFp, $buf);
                    if ($written === false) {
                        break;
                    }
                    $copiedBytes += $written;
                }
                fclose($stream);
                fclose($outFp);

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
        if (empty($destinationRoot)) {
            $destinationRoot = ABSPATH;
        }
        $destinationRoot = wp_normalize_path(rtrim($destinationRoot, '/\\'));
        $stagingDir = self::getStagingDirectory($jobId);

        $syncedCount = 0;
        $errors = [];

        // Protection patterns: paths that should NEVER be overwritten by restore
        $protectedPatterns = [
            'wp-content/uploads/wbm-backups/.locks',
            'wp-content/uploads/wbm-backups/temp',
            'wp-content/plugins/wp-backup-migrator',
        ];

        foreach ($extractedList as $relPath) {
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
                continue;
            }

            $targetDir = dirname($targetPath);
            if (!file_exists($targetDir)) {
                @wp_mkdir_p($targetDir);
            }

            if (!@copy($sourcePath, $targetPath)) {
                $errors[] = "Failed to copy file to `{$cleanRel}`";
            } else {
                $syncedCount++;
            }
        }

        if (!empty($errors) && $syncedCount === 0) {
            return [
                'success'      => false,
                'synced_count' => 0,
                'error'        => implode('; ', array_slice($errors, 0, 3)),
            ];
        }

        return [
            'success'      => true,
            'synced_count' => $syncedCount,
            'error'        => null,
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
}
