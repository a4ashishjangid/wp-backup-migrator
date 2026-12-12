<?php

namespace WBM\Restore;

use ZipArchive;
use WBM\Storage\PackageManager;
use WBM\Archive\ArchiveValidator;
use WBM\Core\Logger;

defined('ABSPATH') || exit;

/**
 * Restore preflight validator.
 *
 * Verifies package existence, canonical filesystem boundaries, ZIP integrity,
 * manifest schema, entry path safety, traversal attacks, and mode compatibility.
 */
class RestorePreflight
{
    /**
     * Validate a package for restoration.
     *
     * @param string      $packageId       Package identifier (32-char hex).
     * @param string      $mode            Requested restore mode ('full', 'files', 'database').
     * @param string|null $destinationRoot Target destination directory for files.
     * @return array Preflight validation result.
     */
    public static function validatePackage($packageId, $mode = 'full', $destinationRoot = null)
    {
        $destinationRoot = ($destinationRoot !== null && $destinationRoot !== '') ? $destinationRoot : ABSPATH;
        $errors = [];
        $warnings = [];

        // 1. Validate package ID format
        if (!is_string($packageId) || !preg_match('/^[a-f0-9]{32}$/i', $packageId)) {
            return [
                'valid'    => false,
                'errors'   => ['Invalid package identifier format.'],
                'warnings' => [],
                'package'  => null,
                'summary'  => [],
                'manifest' => null,
            ];
        }

        // 2. Fetch raw package record from DB
        $rawPackage = PackageManager::getRawPackage($packageId);
        if (!$rawPackage) {
            return [
                'valid'    => false,
                'errors'   => ['Backup package record not found in database.'],
                'warnings' => [],
                'package'  => null,
                'summary'  => [],
                'manifest' => null,
            ];
        }

        $zipPath = $rawPackage['file_path'];
        $packageDir = wp_normalize_path(PackageManager::getPackageDirectory());

        // 3. Verify canonical path lies inside the configured package directory
        if (!file_exists($zipPath)) {
            return [
                'valid'    => false,
                'errors'   => ['Package archive file does not exist on disk.'],
                'warnings' => [],
                'package'  => PackageManager::formatPackageResponse($rawPackage),
                'summary'  => [],
                'manifest' => null,
            ];
        }

        $realZipPath = wp_normalize_path((string) realpath($zipPath));
        if (strpos($realZipPath, $packageDir) !== 0) {
            Logger::error("Security alert: Package path {$realZipPath} outside package directory {$packageDir}", null, 'preflight');
            return [
                'valid'    => false,
                'errors'   => ['Package archive resolves outside authorized storage boundaries.'],
                'warnings' => [],
                'package'  => null,
                'summary'  => [],
                'manifest' => null,
            ];
        }

        if (!is_readable($zipPath)) {
            return [
                'valid'    => false,
                'errors'   => ['Package archive file is not readable by PHP process.'],
                'warnings' => [],
                'package'  => PackageManager::formatPackageResponse($rawPackage),
                'summary'  => [],
                'manifest' => null,
            ];
        }

        // 4. Archive and Manifest validation via ArchiveValidator
        $validationResult = ArchiveValidator::validate($zipPath);
        if (!$validationResult['valid']) {
            return [
                'valid'    => false,
                'errors'   => array_merge(['Archive integrity check failed.'], $validationResult['errors']),
                'warnings' => [],
                'package'  => PackageManager::formatPackageResponse($rawPackage),
                'summary'  => [],
                'manifest' => null,
            ];
        }

        $manifest = $validationResult['manifest'];
        if (!$manifest || !is_array($manifest)) {
            return [
                'valid'    => false,
                'errors'   => ['Package manifest.json could not be loaded or parsed.'],
                'warnings' => [],
                'package'  => PackageManager::formatPackageResponse($rawPackage),
                'summary'  => [],
                'manifest' => null,
            ];
        }

        // 5. Deep inspection of archive entries for path safety (dual-format: .wbma and .zip)
        $hasDatabase = false;
        $hasFiles = false;
        $filesCount = 0;
        $uncompressedBytes = 0;
        $seenNormalizedPaths = [];

        if (\WBM\Archive\WbmArchiveReader::isWbmaFile($zipPath)) {
            $inspect = \WBM\Archive\WbmArchiveReader::inspectEntries($zipPath);
            if (empty($inspect['valid'])) {
                $errors = array_merge($errors, $inspect['errors']);
            } else {
                $hasDatabase = !empty($inspect['has_database']);
                $hasFiles = !empty($inspect['has_files']);
                $filesCount = (int) $inspect['files_count'];
                $uncompressedBytes = (int) $inspect['uncompressed_bytes'];
            }
        } else {
            $zip = new ZipArchive();
            $openRes = $zip->open($zipPath, ZipArchive::RDONLY);
            if ($openRes !== true) {
                return [
                    'valid'    => false,
                    'errors'   => ["Failed to open archive for entry verification (code: {$openRes})."],
                    'warnings' => [],
                    'package'  => PackageManager::formatPackageResponse($rawPackage),
                    'summary'  => [],
                    'manifest' => null,
                ];
            }

            try {
                $numFiles = $zip->numFiles;
                for ($i = 0; $i < $numFiles; $i++) {
                    $stat = $zip->statIndex($i);
                    if (!$stat || !isset($stat['name'])) {
                        continue;
                    }
                    $entryName = $stat['name'];

                    // Reject null bytes
                    if (strpos($entryName, "\0") !== false) {
                        $errors[] = "Archive entry contains illegal null byte: `{$entryName}`";
                        break;
                    }

                    // Reject path traversal
                    if (strpos($entryName, '../') !== false || strpos($entryName, '..\\') !== false) {
                        $errors[] = "Directory traversal detected in archive entry: `{$entryName}`";
                        break;
                    }

                    // Reject absolute paths, Windows drive letters, UNC paths
                    if (strpos($entryName, '/') === 0 || strpos($entryName, '\\') === 0) {
                        $errors[] = "Absolute entry path detected: `{$entryName}`";
                        break;
                    }
                    if (preg_match('/^[a-zA-Z]:\\\\/i', $entryName) || (DIRECTORY_SEPARATOR === '\\' && preg_match('/^[a-zA-Z]:/i', $entryName))) {
                        $errors[] = "Windows drive path detected in archive entry: `{$entryName}`";
                        break;
                    }
                    if (strpos($entryName, '\\\\') === 0 || strpos($entryName, '//') === 0) {
                        $errors[] = "UNC network path detected in archive entry: `{$entryName}`";
                        break;
                    }

                    // Normalized uniqueness check
                    $normalized = str_replace('\\', '/', trim($entryName, '/\\'));
                    if (isset($seenNormalizedPaths[strtolower($normalized)])) {
                        $errors[] = "Duplicate normalized archive entry detected: `{$entryName}`";
                        break;
                    }
                    $seenNormalizedPaths[strtolower($normalized)] = true;

                    if ($entryName === 'database.sql') {
                        $hasDatabase = true;
                    } elseif ($entryName !== 'manifest.json') {
                        $hasFiles = true;
                        $filesCount++;
                    }

                    $uncompressedBytes += (int) ($stat['size'] ?? 0);
                }
            } finally {
                $zip->close();
            }
        }

        if (!empty($errors)) {
            return [
                'valid'    => false,
                'errors'   => $errors,
                'warnings' => $warnings,
                'package'  => PackageManager::formatPackageResponse($rawPackage),
                'summary'  => [],
                'manifest' => $manifest,
            ];
        }

        // 6. Check mode compatibility
        $mode = in_array($mode, ['full', 'files', 'database'], true) ? $mode : 'full';
        $supportedModes = [];
        if ($hasFiles && $hasDatabase) {
            $supportedModes = ['full', 'files', 'database'];
        } elseif ($hasFiles) {
            $supportedModes = ['files'];
        } elseif ($hasDatabase) {
            $supportedModes = ['database'];
        }

        if ($mode === 'full') {
            if (!$hasDatabase || !$hasFiles) {
                $errors[] = 'Full restore requires both site files and a database dump (database.sql). Select Database Only or Files Only for partial packages.';
            }
        } elseif ($mode === 'database') {
            if (!$hasDatabase) {
                $errors[] = 'Package does not contain a database dump (database.sql). Database restore cannot proceed.';
            }
        } elseif ($mode === 'files') {
            if (!$hasFiles) {
                $errors[] = 'Package does not contain any site files for files-only restore.';
            }
        }

        // 7. Verify destination writability and disk space before destructive operations
        if (in_array($mode, ['full', 'files'], true)) {
            $checkDir = $destinationRoot;
            while (!file_exists($checkDir)) {
                $parent = dirname($checkDir);
                if ($parent === $checkDir) {
                    break;
                }
                $checkDir = $parent;
            }
            if (!is_dir($checkDir) || !is_writable($checkDir)) {
                $errors[] = sprintf('Destination directory is not writable: %s', $destinationRoot);
            }
        }

        $freeSpace = null;
        $diskTarget = $destinationRoot;
        while (!file_exists($diskTarget)) {
            $parent = dirname($diskTarget);
            if ($parent === $diskTarget) {
                break;
            }
            $diskTarget = $parent;
        }
        $free = function_exists('disk_free_space') ? @disk_free_space($diskTarget) : false;
        if (function_exists('apply_filters')) {
            $free = apply_filters('wbm_restore_preflight_free_space', $free, $destinationRoot);
        }
        if ($free !== false && $free !== null) {
            $freeSpace = (int) $free;
            if ($uncompressedBytes > 0 && $freeSpace < $uncompressedBytes) {
                $errors[] = sprintf(
                    'Insufficient disk space (%s available, %s required for extraction).',
                    size_format($freeSpace),
                    size_format($uncompressedBytes)
                );
            } else {
                // Check if uncompressed bytes exceeds free space (with 50MB safety margin)
                $requiredSpace = $uncompressedBytes + (50 * 1024 * 1024);
                if ($freeSpace < $requiredSpace) {
                    $warnings[] = sprintf(
                        'Available disk space (%s) is lower than recommended buffer for extraction (%s).',
                        size_format($freeSpace),
                        size_format($requiredSpace)
                    );
                }
            }
        }

        // Extract table information from manifest
        $tablesCount = 0;
        if (isset($manifest['package']['database']['tables_count'])) {
            $tablesCount = (int) $manifest['package']['database']['tables_count'];
        } elseif (isset($manifest['database']['tables_count'])) {
            $tablesCount = (int) $manifest['database']['tables_count'];
        } elseif (isset($manifest['package']['tables']) && is_array($manifest['package']['tables'])) {
            $tablesCount = count($manifest['package']['tables']);
        } elseif (isset($manifest['entries'])) {
            foreach ($manifest['entries'] as $entry) {
                if (isset($entry['type']) && $entry['type'] === 'table') {
                    $tablesCount++;
                }
            }
        }

        $summary = [
            'mode'               => $mode,
            'supported_modes'    => $supportedModes,
            'has_files'          => $hasFiles,
            'has_database'       => $hasDatabase,
            'files_count'        => $filesCount,
            'tables_count'       => $tablesCount,
            'uncompressed_bytes' => $uncompressedBytes,
            'free_disk_bytes'    => $freeSpace,
        ];

        return [
            'valid'    => empty($errors),
            'errors'   => $errors,
            'warnings' => $warnings,
            'package'  => PackageManager::formatPackageResponse($rawPackage),
            'summary'  => $summary,
            'manifest' => $manifest,
        ];
    }
}
