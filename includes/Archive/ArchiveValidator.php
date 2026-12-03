<?php

namespace WBM\Archive;

use ZipArchive;

defined('ABSPATH') || exit;

/**
 * Package integrity validator for WP Backup & Migrator archives.
 *
 * Verifies archive readability, manifest JSON presence and schema validity,
 * required entries, size equality, SHA-256 streamed checksum match,
 * and detects malicious path traversal or duplicate entry names.
 */
class ArchiveValidator
{
    /**
     * Time-sliced integrity validation supporting both .wbma and .zip archives.
     *
     * @param string $archivePath
     * @param array  $cursor
     * @param array  $state
     * @param float  $budgetSeconds
     * @return array{valid: bool, done: bool, errors: string[], manifest: array|null, stats: array, cursor: array}
     */
    public static function validateSlice($archivePath, array &$cursor = [], array $state = [], $budgetSeconds = 15.0)
    {
        if (WbmArchiveReader::isWbmaFile($archivePath)) {
            $res = WbmArchiveReader::validateSlice($archivePath, $cursor, $budgetSeconds);
            if ($res['done'] && $res['valid']) {
                $manifest = $res['manifest'];
                $hasDb = !empty($manifest['package']['has_database']) || (!empty($state) && !empty($state['include_database']));
                if ($hasDb) {
                    $inspect = WbmArchiveReader::inspectEntries($archivePath);
                    if (empty($inspect['has_database'])) {
                        $res['valid'] = false;
                        $res['errors'][] = 'Required database stream is missing from .wbma archive despite database selection.';
                    }
                }
            }
            return $res;
        }

        $legacy = self::validate($archivePath, $state);
        return [
            'valid'    => $legacy['valid'],
            'done'     => true,
            'errors'   => $legacy['errors'],
            'manifest' => $legacy['manifest'],
            'stats'    => $legacy['stats'],
            'cursor'   => $cursor,
        ];
    }

    /**
     * Validate integrity of a generated backup ZIP or WBMA archive.
     *
     * @param string $zipPath Absolute path to ZIP archive.
     * @param array  $state   Optional archive state for cross-checking requirements.
     * @return array ['valid' => bool, 'errors' => string[], 'manifest' => array|null, 'stats' => array]
     */
    public static function validate($zipPath, array $state = [])
    {
        if (WbmArchiveReader::isWbmaFile($zipPath)) {
            $cursor = [];
            do {
                $res = self::validateSlice($zipPath, $cursor, $state, 15.0);
            } while (empty($res['done']));
            return [
                'valid'    => $res['valid'],
                'errors'   => $res['errors'],
                'manifest' => $res['manifest'],
                'stats'    => $res['stats'],
            ];
        }

        $errors = [];

        if (!file_exists($zipPath) || !is_readable($zipPath)) {
            return [
                'valid'    => false,
                'errors'   => ['Archive file does not exist or is not readable on disk.'],
                'manifest' => null,
                'stats'    => [],
            ];
        }

        $zip = new ZipArchive();
        $openResult = $zip->open($zipPath, ZipArchive::RDONLY);

        if ($openResult !== true) {
            return [
                'valid'    => false,
                'errors'   => ["ZipArchive open failed with error code: {$openResult}"],
                'manifest' => null,
                'stats'    => [],
            ];
        }

        try {
            $numFiles = $zip->numFiles;
            $actualEntryNames = [];
            $duplicateEntries = [];

            // 1. Check all ZIP entry names for path traversal, unsafe paths, and duplicates
            for ($i = 0; $i < $numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (!$stat || !isset($stat['name'])) {
                    continue;
                }
                $name = $stat['name'];

                // Check duplicate entry names in archive
                if (isset($actualEntryNames[$name])) {
                    $duplicateEntries[] = $name;
                }
                $actualEntryNames[$name] = $stat;

                // Path traversal and unsafe entry name check
                if (strpos($name, '../') !== false || strpos($name, '..\\') !== false) {
                    $errors[] = "Unsafe archive entry path traversal detected: `{$name}`";
                }
                if (strpos($name, '/') === 0 || strpos($name, '\\') === 0 || preg_match('/^[a-zA-Z]:\\\\/', $name)) {
                    $errors[] = "Unsafe absolute archive entry path detected: `{$name}`";
                } elseif (preg_match('/^([a-zA-Z]:)\//', $name, $driveMatch)) {
                    // On non-Windows hosts, a top-level folder like "D:" can be a real relative directory under ABSPATH.
                    $isRealRelativeDir = (DIRECTORY_SEPARATOR === '/')
                        && defined('ABSPATH')
                        && is_dir(rtrim((string) ABSPATH, '/') . '/' . $driveMatch[1]);
                    if (!$isRealRelativeDir) {
                        $errors[] = "Unsafe absolute archive entry path detected: `{$name}`";
                    }
                }
            }

            if (!empty($duplicateEntries)) {
                $errors[] = 'Duplicate archive entry names detected: ' . implode(', ', array_slice($duplicateEntries, 0, 5));
            }

            // 2. Verify manifest.json exists
            if (!isset($actualEntryNames['manifest.json'])) {
                $errors[] = 'Required `manifest.json` is missing from root of archive.';
                return [
                    'valid'    => false,
                    'errors'   => $errors,
                    'manifest' => null,
                    'stats'    => ['num_files' => $numFiles],
                ];
            }

            // 3. Extract and parse manifest.json
            $manifestContent = $zip->getFromName('manifest.json');
            if ($manifestContent === false) {
                $errors[] = 'Failed to read `manifest.json` from archive.';
                return [
                    'valid'    => false,
                    'errors'   => $errors,
                    'manifest' => null,
                    'stats'    => ['num_files' => $numFiles],
                ];
            }

            $manifest = json_decode($manifestContent, true);
            if (!is_array($manifest) || !isset($manifest['manifest_version'], $manifest['package'], $manifest['entries'])) {
                $errors[] = '`manifest.json` is malformed, invalid JSON, or missing required top-level keys.';
                return [
                    'valid'    => false,
                    'errors'   => $errors,
                    'manifest' => null,
                    'stats'    => ['num_files' => $numFiles],
                ];
            }

            // 4. Verify database SQL entry if database is included
            $hasDatabase = !empty($manifest['package']['has_database']) || (!empty($state) && !empty($state['include_database']));
            if ($hasDatabase) {
                if (!isset($actualEntryNames['database.sql'])) {
                    $errors[] = 'Required `database.sql` entry is missing from archive despite database selection.';
                } else {
                    $dbStat = $actualEntryNames['database.sql'];
                    if ($dbStat['size'] <= 0) {
                        $errors[] = '`database.sql` entry in archive is empty (0 bytes).';
                    }
                }
            }

            // 5. Cross-check manifest entries against archive contents
            $manifestEntries = $manifest['entries'];
            foreach ($manifestEntries as $expectedEntry) {
                $name = $expectedEntry['name'];
                if (!isset($actualEntryNames[$name])) {
                    $errors[] = "Manifest entry `{$name}` was not found in the actual archive.";
                    continue;
                }

                $stat = $actualEntryNames[$name];

                // Size verification
                if (isset($expectedEntry['size']) && (int) $stat['size'] !== (int) $expectedEntry['size']) {
                    $errors[] = "Size mismatch for entry `{$name}`: manifest reports {$expectedEntry['size']} bytes, archive has {$stat['size']} bytes.";
                }

                // SHA-256 verification (streamed check)
                if (isset($expectedEntry['sha256']) && !empty($expectedEntry['sha256'])) {
                    $stream = $zip->getStream($name);
                    if (!$stream) {
                        $errors[] = "Unable to open stream for checksum verification of `{$name}`.";
                    } else {
                        $hashCtx = hash_init('sha256');
                        while (!feof($stream)) {
                            $chunk = fread($stream, 65536);
                            if ($chunk !== false && strlen($chunk) > 0) {
                                hash_update($hashCtx, $chunk);
                            }
                        }
                        fclose($stream);
                        $computedHash = hash_final($hashCtx);

                        if ($computedHash !== strtolower($expectedEntry['sha256'])) {
                            $errors[] = "SHA-256 checksum mismatch for `{$name}`: expected {$expectedEntry['sha256']}, computed {$computedHash}.";
                        }
                    }
                }
            }

            $isValid = empty($errors);

            return [
                'valid'       => $isValid,
                'errors'      => $errors,
                'manifest'    => $manifest,
                'stats'       => [
                    'num_files'      => $numFiles,
                    'manifest_items' => count($manifestEntries),
                    'has_database'   => $hasDatabase,
                ],
            ];
        } finally {
            $zip->close();
        }
    }
}
