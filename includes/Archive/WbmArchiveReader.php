<?php

namespace WBM\Archive;

defined('ABSPATH') || exit;

/**
 * Self-contained streaming reader, validator, and extractor for .wbma archives.
 *
 * Uses zero WordPress or external dependencies so InstallerBuilder can embed
 * this exact class into the standalone migration installer without duplication.
 */
class WbmArchiveReader
{
    const MAGIC_HEADER = 'WBMA';
    const MAGIC_FOOTER = 'WBME';
    const MAX_SUPPORTED_VERSION = 1;

    const HEADER_SIZE = 16;
    const FOOTER_SIZE = 32;

    const RECORD_DIR        = 0x01;
    const RECORD_FILE_START = 0x02;
    const RECORD_CHUNK      = 0x03;
    const RECORD_FILE_END   = 0x04;
    const RECORD_DB_START   = 0x05;
    const RECORD_DB_END     = 0x06;
    const RECORD_MANIFEST   = 0x07;
    const RECORD_FOOTER     = 0x08;

    const MAX_CHUNK_SIZE  = 4194304; // 4 MiB
    const MAX_PATH_LENGTH = 4096;
    const MAX_MANIFEST_SZ = 67108864; // 64 MiB

    /**
     * Check whether a file is a .wbma archive by magic header (or extension fallback).
     *
     * @param string $path
     * @return bool
     */
    public static function isWbmaFile($path)
    {
        if (is_file($path) && is_readable($path)) {
            $fp = @fopen($path, 'rb');
            if ($fp) {
                $magic = @fread($fp, 4);
                @fclose($fp);
                if ($magic === self::MAGIC_HEADER) {
                    return true;
                }
            }
        }
        return (bool) preg_match('/\.wbma$/i', (string) $path);
    }

    /**
     * Validate and parse the 16-byte header and 32-byte trailing WBME footer.
     *
     * @param string $path
     * @return array{valid: bool, error?: string, version?: int, flags?: int, manifest_offset?: int, dir_count?: int, file_count?: int, file_size?: int}
     */
    public static function readHeaderAndFooter($path)
    {
        if (!file_exists($path) || !is_readable($path)) {
            return ['valid' => false, 'error' => 'Archive file does not exist or is not readable on disk.'];
        }

        clearstatcache(true, $path);
        $fileSize = @filesize($path);
        if ($fileSize === false || $fileSize < (self::HEADER_SIZE + self::FOOTER_SIZE)) {
            return ['valid' => false, 'error' => 'Archive file is truncated or smaller than minimum .wbma size.'];
        }

        $fp = @fopen($path, 'rb');
        if (!$fp) {
            return ['valid' => false, 'error' => 'Unable to open .wbma archive for reading.'];
        }

        try {
            $hdrBytes = self::readExact($fp, self::HEADER_SIZE);
            if ($hdrBytes === false) {
                return ['valid' => false, 'error' => 'Failed to read .wbma header.'];
            }
            $hdr = unpack('a4magic/vversion/vflags/Preserved', $hdrBytes);
            if (!$hdr || $hdr['magic'] !== self::MAGIC_HEADER) {
                return ['valid' => false, 'error' => 'Invalid .wbma magic header.'];
            }
            if ((int) $hdr['version'] < 1 || (int) $hdr['version'] > self::MAX_SUPPORTED_VERSION) {
                return ['valid' => false, 'error' => 'Unsupported .wbma format version: ' . (int) $hdr['version']];
            }

            if (@fseek($fp, $fileSize - self::FOOTER_SIZE) !== 0) {
                return ['valid' => false, 'error' => 'Failed to seek to .wbma footer.'];
            }
            $ftrBytes = self::readExact($fp, self::FOOTER_SIZE);
            if ($ftrBytes === false) {
                return ['valid' => false, 'error' => 'Failed to read .wbma footer.'];
            }

            $ftrBody = substr($ftrBytes, 0, 28);
            $ftrCrc = substr($ftrBytes, 28, 4);
            $ftr = unpack('a4magic/Pmanifest_offset/Pdir_count/Pfile_count', $ftrBody);
            if (!$ftr || $ftr['magic'] !== self::MAGIC_FOOTER) {
                return ['valid' => false, 'error' => 'Missing or invalid WBME archive footer (archive incomplete or truncated).'];
            }
            if (hash('crc32b', $ftrBody, true) !== $ftrCrc) {
                return ['valid' => false, 'error' => 'WBME footer checksum mismatch (archive corrupted).'];
            }

            $manifestOffset = (int) $ftr['manifest_offset'];
            if ($manifestOffset < self::HEADER_SIZE || $manifestOffset >= ($fileSize - self::FOOTER_SIZE)) {
                return ['valid' => false, 'error' => 'Invalid manifest_offset in WBME footer.'];
            }

            return [
                'valid'           => true,
                'version'         => (int) $hdr['version'],
                'flags'           => (int) $hdr['flags'],
                'manifest_offset' => $manifestOffset,
                'dir_count'       => (int) $ftr['dir_count'],
                'file_count'      => (int) $ftr['file_count'],
                'file_size'       => (int) $fileSize,
            ];
        } finally {
            @fclose($fp);
        }
    }

    /**
     * Seek directly to manifest_offset in O(1) and decode manifest.json.
     *
     * @param string $path
     * @return array|null
     */
    public static function readManifest($path)
    {
        $meta = self::readHeaderAndFooter($path);
        if (empty($meta['valid'])) {
            return null;
        }

        $fp = @fopen($path, 'rb');
        if (!$fp) {
            return null;
        }

        try {
            if (@fseek($fp, $meta['manifest_offset']) !== 0) {
                return null;
            }
            $hdrBytes = self::readExact($fp, 14);
            if ($hdrBytes === false) {
                return null;
            }
            $hdr = unpack('Ctype/Ccomp_flag/Vorig_len/Vcomp_len/a4crc', $hdrBytes);
            if (!$hdr || (int) $hdr['type'] !== self::RECORD_MANIFEST) {
                return null;
            }

            $origLen = (int) $hdr['orig_len'];
            $compLen = (int) $hdr['comp_len'];
            if ($origLen <= 0 || $origLen > self::MAX_MANIFEST_SZ || $compLen <= 0 || $compLen > self::MAX_MANIFEST_SZ) {
                return null;
            }

            $payload = self::readExact($fp, $compLen);
            if ($payload === false) {
                return null;
            }

            $rawJson = self::decodePayload($payload, (int) $hdr['comp_flag'], $origLen, $hdr['crc']);
            if ($rawJson === false) {
                return null;
            }

            $decoded = json_decode($rawJson, true);
            return is_array($decoded) ? $decoded : null;
        } finally {
            @fclose($fp);
        }
    }

    /**
     * Inspect archive entries sequentially (skipping chunk payloads) for preflight checks.
     *
     * @param string $path
     * @return array{valid: bool, errors: string[], has_database: bool, has_files: bool, files_count: int, dir_count: int, uncompressed_bytes: int}
     */
    public static function inspectEntries($path)
    {
        $meta = self::readHeaderAndFooter($path);
        if (empty($meta['valid'])) {
            return [
                'valid'              => false,
                'errors'             => [$meta['error'] ?? 'Invalid .wbma archive.'],
                'has_database'       => false,
                'has_files'          => false,
                'files_count'        => 0,
                'dir_count'          => 0,
                'uncompressed_bytes' => 0,
            ];
        }

        $fp = @fopen($path, 'rb');
        if (!$fp) {
            return [
                'valid'              => false,
                'errors'             => ['Unable to open .wbma archive for entry inspection.'],
                'has_database'       => false,
                'has_files'          => false,
                'files_count'        => 0,
                'dir_count'          => 0,
                'uncompressed_bytes' => 0,
            ];
        }

        $errors = [];
        $hasDatabase = false;
        $hasFiles = false;
        $filesCount = 0;
        $dirCount = 0;
        $uncompressedBytes = 0;
        $seenPaths = [];

        try {
            @fseek($fp, self::HEADER_SIZE);
            $manifestOffset = $meta['manifest_offset'];

            while (ftell($fp) < $manifestOffset) {
                $typeByte = @fread($fp, 1);
                if ($typeByte === false || $typeByte === '') {
                    $errors[] = 'Unexpected EOF before manifest_offset.';
                    break;
                }
                $type = ord($typeByte);

                if ($type === self::RECORD_DIR) {
                    $hdr = self::readExact($fp, 14);
                    if ($hdr === false) {
                        $errors[] = 'Truncated DIR record.';
                        break;
                    }
                    $u = unpack('Vmode/Pmtime/vpath_len', $hdr);
                    $pathLen = (int) $u['path_len'];
                    if ($pathLen <= 0 || $pathLen > self::MAX_PATH_LENGTH) {
                        $errors[] = "Invalid directory path length: {$pathLen}";
                        break;
                    }
                    $relPath = self::readExact($fp, $pathLen);
                    if ($relPath === false || !self::isSafeRelativePath($relPath)) {
                        $errors[] = 'Unsafe or unreadable directory path in archive.';
                        break;
                    }
                    $dirCount++;
                } elseif ($type === self::RECORD_FILE_START) {
                    $hdr = self::readExact($fp, 26);
                    if ($hdr === false) {
                        $errors[] = 'Truncated FILE_START record.';
                        break;
                    }
                    $u = unpack('Vmode/Pmtime/Pfile_size/Vexpected_chunks/vpath_len', $hdr);
                    $pathLen = (int) $u['path_len'];
                    if ($pathLen <= 0 || $pathLen > self::MAX_PATH_LENGTH) {
                        $errors[] = "Invalid file path length: {$pathLen}";
                        break;
                    }
                    $relPath = self::readExact($fp, $pathLen);
                    if ($relPath === false || !self::isSafeRelativePath($relPath)) {
                        $errors[] = 'Unsafe file path detected: ' . (string) $relPath;
                        break;
                    }
                    $normKey = strtolower(str_replace('\\', '/', trim($relPath, '/\\')));
                    if (isset($seenPaths[$normKey])) {
                        $errors[] = "Duplicate archive entry detected: `{$relPath}`";
                        break;
                    }
                    $seenPaths[$normKey] = true;
                    $hasFiles = true;
                    $filesCount++;
                    $uncompressedBytes += (int) $u['file_size'];
                } elseif ($type === self::RECORD_CHUNK) {
                    $hdr = self::readExact($fp, 17);
                    if ($hdr === false) {
                        $errors[] = 'Truncated CHUNK header.';
                        break;
                    }
                    $u = unpack('Ccomp_flag/Vchunk_index/Vorig_len/Vcomp_len/a4crc', $hdr);
                    $compLen = (int) $u['comp_len'];
                    if ($compLen < 0 || $compLen > (self::MAX_CHUNK_SIZE + 4096)) {
                        $errors[] = "Invalid chunk compressed length: {$compLen}";
                        break;
                    }
                    if ($compLen > 0 && @fseek($fp, $compLen, SEEK_CUR) !== 0) {
                        $errors[] = 'Failed to seek past chunk payload.';
                        break;
                    }
                } elseif ($type === self::RECORD_FILE_END || $type === self::RECORD_DB_END) {
                    $hdr = self::readExact($fp, 12);
                    if ($hdr === false) {
                        $errors[] = 'Truncated stream end record.';
                        break;
                    }
                } elseif ($type === self::RECORD_DB_START) {
                    $hdr = self::readExact($fp, 12);
                    if ($hdr === false) {
                        $errors[] = 'Truncated DB_START record.';
                        break;
                    }
                    $u = unpack('Psql_size/Vexpected_chunks', $hdr);
                    $hasDatabase = true;
                    $uncompressedBytes += (int) $u['sql_size'];
                } else {
                    $errors[] = "Unknown record type byte: 0x" . dechex($type);
                    break;
                }
            }
        } finally {
            @fclose($fp);
        }

        return [
            'valid'              => empty($errors),
            'errors'             => $errors,
            'has_database'       => $hasDatabase,
            'has_files'          => $hasFiles,
            'files_count'        => $filesCount,
            'dir_count'          => $dirCount,
            'uncompressed_bytes' => $uncompressedBytes,
        ];
    }

    /**
     * Time-sliced full integrity validation: verifies every chunk CRC32b, sequence, and footer counts.
     *
     * @param string $path
     * @param array  $cursor
     * @param float  $budgetSeconds
     * @return array{valid: bool, done: bool, errors: string[], manifest: array|null, stats: array, cursor: array}
     */
    public static function validateSlice($path, array &$cursor = [], $budgetSeconds = 15.0)
    {
        $startTime = microtime(true);
        $budget = max(0.0001, (float) $budgetSeconds);

        $meta = self::readHeaderAndFooter($path);
        if (empty($meta['valid'])) {
            return [
                'valid'    => false,
                'done'     => true,
                'errors'   => [$meta['error'] ?? 'Invalid .wbma header/footer.'],
                'manifest' => null,
                'stats'    => [],
                'cursor'   => $cursor,
            ];
        }

        $manifest = self::readManifest($path);
        if (
            !is_array($manifest)
            || empty($manifest['manifest_version'])
            || !is_string($manifest['manifest_version'])
            || !isset($manifest['package'])
            || !is_array($manifest['package'])
            || !isset($manifest['entries'])
            || !is_array($manifest['entries'])
        ) {
            return [
                'valid'    => false,
                'done'     => true,
                'errors'   => ['Missing, malformed, or incomplete manifest inside .wbma archive.'],
                'manifest' => null,
                'stats'    => [],
                'cursor'   => $cursor,
            ];
        }

        $manifestEntries = [];
        $manifestErrors = [];
        foreach ($manifest['entries'] as $idx => $entry) {
            if (!is_array($entry) || empty($entry['name']) || !is_string($entry['name'])) {
                $manifestErrors[] = "Malformed manifest entry at index {$idx}.";
                break;
            }
            if (!self::isSafeRelativePath($entry['name'])) {
                $manifestErrors[] = 'Unsafe path in manifest entry: ' . $entry['name'];
                break;
            }
            $norm = strtolower(str_replace('\\', '/', trim($entry['name'], '/\\')));
            if (isset($manifestEntries[$norm])) {
                $manifestErrors[] = "Duplicate or conflicting manifest entry: `{$entry['name']}`";
                break;
            }
            if (!isset($entry['size']) || !is_numeric($entry['size']) || (int) $entry['size'] < 0) {
                $manifestErrors[] = "Invalid declared size in manifest for `{$entry['name']}`.";
                break;
            }
            if (isset($entry['sha256']) && $entry['sha256'] !== '' && !preg_match('/^[a-f0-9]{64}$/i', (string) $entry['sha256'])) {
                $manifestErrors[] = "Invalid SHA-256 format in manifest for `{$entry['name']}`.";
                break;
            }
            if (isset($entry['rolling_sha256']) && $entry['rolling_sha256'] !== '' && !preg_match('/^[a-f0-9]{64}$/i', (string) $entry['rolling_sha256'])) {
                $manifestErrors[] = "Invalid rolling SHA-256 format in manifest for `{$entry['name']}`.";
                break;
            }
            $manifestEntries[$norm] = [
                'name'           => $entry['name'],
                'size'           => (int) $entry['size'],
                'sha256'         => isset($entry['sha256']) ? strtolower((string) $entry['sha256']) : '',
                'rolling_sha256' => isset($entry['rolling_sha256']) ? strtolower((string) $entry['rolling_sha256']) : '',
            ];
        }

        if (empty($manifestErrors) && !empty($manifest['package']['has_database']) && isset($manifest['package']['database']) && is_array($manifest['package']['database'])) {
            $dbMeta = $manifest['package']['database'];
            if (isset($dbMeta['size_bytes']) && (!is_numeric($dbMeta['size_bytes']) || (int) $dbMeta['size_bytes'] < 0)) {
                $manifestErrors[] = 'Invalid database size_bytes in manifest.';
            } elseif (!empty($dbMeta['sha256']) && !preg_match('/^[a-f0-9]{64}$/i', (string) $dbMeta['sha256'])) {
                $manifestErrors[] = 'Invalid database sha256 format in manifest.';
            }
        }

        if (!empty($manifestErrors)) {
            return [
                'valid'    => false,
                'done'     => true,
                'errors'   => $manifestErrors,
                'manifest' => $manifest,
                'stats'    => [],
                'cursor'   => $cursor,
            ];
        }

        if (empty($cursor['initialized'])) {
            $seenFile = $path . '.valseen.' . bin2hex(random_bytes(4));
            $cursor = [
                'initialized'         => true,
                'offset'              => self::HEADER_SIZE,
                'manifest_offset'     => $meta['manifest_offset'],
                'expected_dirs'       => $meta['dir_count'],
                'expected_files'      => $meta['file_count'],
                'dir_count'           => 0,
                'file_count'          => 0,
                'in_stream'           => null, // null|'file'|'db'
                'current_key'         => '',
                'current_name'        => '',
                'expected_chunks'     => 0,
                'expected_bytes'      => 0,
                'chunk_index'         => 0,
                'stream_bytes'        => 0,
                'stream_start_offset' => 0,
                'rolling_sha'         => hash('sha256', ''),
                'strict_entries'      => (!empty($manifestEntries) || isset($manifest['package']['filesystem'])),
                'seen_file'           => $seenFile,
            ];
        }

        $seenFile = isset($cursor['seen_file']) ? (string) $cursor['seen_file'] : '';
        $seenPaths = [];
        $matchedEntries = [];
        if ($seenFile !== '' && file_exists($seenFile)) {
            $lines = @file($seenFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (is_array($lines)) {
                foreach ($lines as $line) {
                    if (strncmp($line, 'S:', 2) === 0) {
                        $seenPaths[substr($line, 2)] = true;
                    } elseif (strncmp($line, 'M:', 2) === 0) {
                        $matchedEntries[substr($line, 2)] = true;
                    }
                }
            }
        }
        $newStateLines = [];

        $fp = @fopen($path, 'rb');
        if (!$fp) {
            if ($seenFile !== '' && file_exists($seenFile)) {
                @unlink($seenFile);
            }
            return [
                'valid'    => false,
                'done'     => true,
                'errors'   => ['Unable to open .wbma archive for validation.'],
                'manifest' => $manifest,
                'stats'    => [],
                'cursor'   => $cursor,
            ];
        }

        $errors = [];
        $manifestOffset = (int) $cursor['manifest_offset'];
        $streamShaCtx = null;
        $streamShaComplete = false;
        $processedInSlice = 0;

        try {
            @fseek($fp, (int) $cursor['offset']);

            while ((int) ftell($fp) < $manifestOffset) {
                $elapsed = microtime(true) - $startTime;
                if ($processedInSlice > 0 && $elapsed >= $budget) {
                    if ($seenFile !== '' && !empty($newStateLines)) {
                        @file_put_contents($seenFile, implode("\n", $newStateLines) . "\n", FILE_APPEND | LOCK_EX);
                    }
                    $cursor['offset'] = (int) ftell($fp);
                    return [
                        'valid'    => true,
                        'done'     => false,
                        'errors'   => [],
                        'manifest' => null,
                        'stats'    => [
                            'offset'          => $cursor['offset'],
                            'manifest_offset' => $manifestOffset,
                            'dir_count'       => $cursor['dir_count'],
                            'file_count'      => $cursor['file_count'],
                        ],
                        'cursor'   => $cursor,
                    ];
                }

                $typeByte = @fread($fp, 1);
                if ($typeByte === false || $typeByte === '') {
                    $errors[] = 'Unexpected EOF during .wbma validation.';
                    break;
                }
                $type = ord($typeByte);
                $processedInSlice++;

                if ($type === self::RECORD_DIR) {
                    if ($cursor['in_stream'] !== null) {
                        $errors[] = 'Unexpected DIR record inside open stream.';
                        break;
                    }
                    $hdr = self::readExact($fp, 14);
                    if ($hdr === false) {
                        $errors[] = 'Truncated DIR record.';
                        break;
                    }
                    $u = unpack('Vmode/Pmtime/vpath_len', $hdr);
                    $pathLen = (int) $u['path_len'];
                    if ($pathLen <= 0 || $pathLen > self::MAX_PATH_LENGTH) {
                        $errors[] = "Invalid DIR path length: {$pathLen}";
                        break;
                    }
                    $relPath = self::readExact($fp, $pathLen);
                    if ($relPath === false || !self::isSafeRelativePath($relPath)) {
                        $errors[] = 'Unsafe directory path in .wbma archive.';
                        break;
                    }
                    $cursor['dir_count']++;
                } elseif ($type === self::RECORD_FILE_START) {
                    if ($cursor['in_stream'] !== null) {
                        $errors[] = 'Nested FILE_START without FILE_END.';
                        break;
                    }
                    $hdr = self::readExact($fp, 26);
                    if ($hdr === false) {
                        $errors[] = 'Truncated FILE_START record.';
                        break;
                    }
                    $u = unpack('Vmode/Pmtime/Pfile_size/Vexpected_chunks/vpath_len', $hdr);
                    $pathLen = (int) $u['path_len'];
                    if ($pathLen <= 0 || $pathLen > self::MAX_PATH_LENGTH) {
                        $errors[] = "Invalid FILE_START path length: {$pathLen}";
                        break;
                    }
                    $relPath = self::readExact($fp, $pathLen);
                    if ($relPath === false || !self::isSafeRelativePath($relPath)) {
                        $errors[] = 'Unsafe file path detected: ' . (string) $relPath;
                        break;
                    }
                    $normKey = strtolower(str_replace('\\', '/', trim($relPath, '/\\')));
                    if (isset($seenPaths[$normKey])) {
                        $errors[] = "Duplicate archive path: `{$relPath}`";
                        break;
                    }
                    $seenPaths[$normKey] = true;
                    $newStateLines[] = 'S:' . $normKey;
                    $cursor['in_stream'] = 'file';
                    $cursor['current_key'] = $normKey;
                    $cursor['current_name'] = $relPath;
                    $cursor['expected_bytes'] = (int) $u['file_size'];
                    $cursor['expected_chunks'] = (int) $u['expected_chunks'];
                    $cursor['chunk_index'] = 0;
                    $cursor['stream_bytes'] = 0;
                    $cursor['stream_start_offset'] = (int) ftell($fp);
                    $cursor['rolling_sha'] = hash('sha256', '');
                    $streamShaCtx = hash_init('sha256');
                    $streamShaComplete = true;
                } elseif ($type === self::RECORD_DB_START) {
                    if ($cursor['in_stream'] !== null) {
                        $errors[] = 'Nested DB_START inside open stream.';
                        break;
                    }
                    $hdr = self::readExact($fp, 12);
                    if ($hdr === false) {
                        $errors[] = 'Truncated DB_START record.';
                        break;
                    }
                    $u = unpack('Psql_size/Vexpected_chunks', $hdr);
                    $cursor['in_stream'] = 'db';
                    $cursor['current_key'] = '__database__';
                    $cursor['current_name'] = 'database.sql';
                    $cursor['expected_bytes'] = (int) $u['sql_size'];
                    $cursor['expected_chunks'] = (int) $u['expected_chunks'];
                    $cursor['chunk_index'] = 0;
                    $cursor['stream_bytes'] = 0;
                    $cursor['stream_start_offset'] = (int) ftell($fp);
                    $cursor['rolling_sha'] = hash('sha256', '');
                    $streamShaCtx = hash_init('sha256');
                    $streamShaComplete = true;
                } elseif ($type === self::RECORD_CHUNK) {
                    if ($cursor['in_stream'] === null) {
                        $errors[] = 'Orphan CHUNK record outside stream.';
                        break;
                    }
                    $hdr = self::readExact($fp, 17);
                    if ($hdr === false) {
                        $errors[] = 'Truncated CHUNK header.';
                        break;
                    }
                    $u = unpack('Ccomp_flag/Vchunk_index/Vorig_len/Vcomp_len/a4crc', $hdr);
                    $chunkIndex = (int) $u['chunk_index'];
                    $origLen = (int) $u['orig_len'];
                    $compLen = (int) $u['comp_len'];

                    if ($chunkIndex !== (int) $cursor['chunk_index']) {
                        $errors[] = "Chunk sequence mismatch: expected {$cursor['chunk_index']}, got {$chunkIndex}.";
                        break;
                    }
                    if ($origLen <= 0 || $origLen > self::MAX_CHUNK_SIZE || $compLen <= 0 || $compLen > (self::MAX_CHUNK_SIZE + 4096)) {
                        $errors[] = "Invalid chunk length bounds ({$origLen} / {$compLen}).";
                        break;
                    }
                    $payload = self::readExact($fp, $compLen);
                    if ($payload === false) {
                        $errors[] = 'Truncated CHUNK payload.';
                        break;
                    }
                    $raw = self::decodePayload($payload, (int) $u['comp_flag'], $origLen, $u['crc']);
                    if ($raw === false) {
                        $errors[] = "Chunk decompression or CRC32b mismatch at chunk #{$chunkIndex}.";
                        break;
                    }
                    if ($streamShaComplete && $streamShaCtx !== null) {
                        hash_update($streamShaCtx, $raw);
                    }
                    $cursor['rolling_sha'] = hash('sha256', hex2bin($cursor['rolling_sha']) . hash('sha256', $raw, true));
                    $cursor['chunk_index']++;
                    $cursor['stream_bytes'] += $origLen;
                } elseif ($type === self::RECORD_FILE_END || $type === self::RECORD_DB_END) {
                    $expectedStream = ($type === self::RECORD_FILE_END) ? 'file' : 'db';
                    if ($cursor['in_stream'] !== $expectedStream) {
                        $errors[] = 'Mismatched stream end record.';
                        break;
                    }
                    $hdr = self::readExact($fp, 12);
                    if ($hdr === false) {
                        $errors[] = 'Truncated stream end record.';
                        break;
                    }
                    $u = unpack('Vactual_chunks/Pactual_bytes', $hdr);
                    if ((int) $u['actual_chunks'] !== (int) $cursor['chunk_index'] ||
                        (int) $u['actual_chunks'] !== (int) $cursor['expected_chunks'] ||
                        (int) $u['actual_bytes'] !== (int) $cursor['stream_bytes'] ||
                        (int) $u['actual_bytes'] !== (int) $cursor['expected_bytes']) {
                        $errors[] = 'Stream end size or chunk count mismatch.';
                        break;
                    }

                    if ($streamShaComplete && $streamShaCtx !== null) {
                        $actualSha = hash_final($streamShaCtx);
                    } else {
                        $actualSha = self::computeStreamSha256($path, (int) ($cursor['stream_start_offset'] ?? 0), (int) $cursor['expected_chunks']);
                    }
                    $streamShaCtx = null;
                    $streamShaComplete = false;

                    if ($actualSha === false) {
                        $errors[] = 'Failed to recompute SHA-256 for multi-slice stream `' . ($cursor['current_name'] ?? 'unknown') . '`.';
                        break;
                    }

                    if ($type === self::RECORD_FILE_END) {
                        $fKey = $cursor['current_key'];
                        $fName = $cursor['current_name'];
                        if (!empty($cursor['strict_entries'])) {
                            if (!isset($manifestEntries[$fKey])) {
                                $errors[] = "Unmanifested file in archive: `{$fName}`.";
                                break;
                            }
                            $mEntry = $manifestEntries[$fKey];
                            if ((int) $mEntry['size'] !== (int) $cursor['stream_bytes']) {
                                $errors[] = "Declared file size mismatch for `{$fName}` (manifest {$mEntry['size']}, archive {$cursor['stream_bytes']}).";
                                break;
                            }
                            if ($mEntry['sha256'] !== '' && !hash_equals($mEntry['sha256'], $actualSha)) {
                                $errors[] = "Manifest SHA-256 mismatch for `{$fName}`.";
                                break;
                            }
                            if ($mEntry['rolling_sha256'] !== '' && !hash_equals($mEntry['rolling_sha256'], $cursor['rolling_sha'])) {
                                $errors[] = "Manifest rolling SHA-256 mismatch for `{$fName}`.";
                                break;
                            }
                            $matchedEntries[$fKey] = true;
                            $newStateLines[] = 'M:' . $fKey;
                        }
                        $cursor['file_count']++;
                    } else {
                        $dbMeta = $manifest['package']['database'] ?? null;
                        if (is_array($dbMeta)) {
                            if (isset($dbMeta['size_bytes']) && (int) $dbMeta['size_bytes'] > 0 && (int) $dbMeta['size_bytes'] !== (int) $cursor['stream_bytes']) {
                                $errors[] = "Declared database size mismatch (manifest {$dbMeta['size_bytes']}, archive {$cursor['stream_bytes']}).";
                                break;
                            }
                            if (!empty($dbMeta['sha256']) && !hash_equals(strtolower((string) $dbMeta['sha256']), $actualSha)) {
                                $errors[] = 'Manifest database SHA-256 mismatch.';
                                break;
                            }
                        }
                    }
                    $cursor['in_stream'] = null;
                } else {
                    $errors[] = "Unknown record type 0x" . dechex($type);
                    break;
                }
            }
        } finally {
            @fclose($fp);
        }

        if (empty($errors)) {
            if ($cursor['in_stream'] !== null) {
                $errors[] = 'Archive ended with unclosed file or database stream.';
            } elseif ((int) $cursor['dir_count'] !== (int) $cursor['expected_dirs'] ||
                      (int) $cursor['file_count'] !== (int) $cursor['expected_files']) {
                $errors[] = sprintf(
                    'Archive count mismatch: footer expects %d dirs / %d files, found %d dirs / %d files.',
                    $cursor['expected_dirs'],
                    $cursor['expected_files'],
                    $cursor['dir_count'],
                    $cursor['file_count']
                );
            } else {
                foreach ($manifestEntries as $mKey => $mInfo) {
                    if (empty($matchedEntries[$mKey])) {
                        $errors[] = "Manifest entry missing from archive: `{$mInfo['name']}`.";
                        break;
                    }
                }
            }
        }

        if ($seenFile !== '' && file_exists($seenFile)) {
            @unlink($seenFile);
        }

        return [
            'valid'    => empty($errors),
            'done'     => true,
            'errors'   => $errors,
            'manifest' => $manifest,
            'stats'    => [
                'dir_count'  => $cursor['dir_count'],
                'file_count' => $cursor['file_count'],
            ],
            'cursor'   => $cursor,
        ];
    }

    /**
     * Extract the database export stream (DB_START..DB_END) into a destination SQL file.
     *
     * @param string $path
     * @param string $destSqlPath
     * @return array{success: bool, bytes: int, error: string|null}
     */
    public static function extractDatabaseSql($path, $destSqlPath)
    {
        $meta = self::readHeaderAndFooter($path);
        if (empty($meta['valid'])) {
            return ['success' => false, 'bytes' => 0, 'error' => $meta['error'] ?? 'Invalid .wbma archive.'];
        }

        $fp = @fopen($path, 'rb');
        if (!$fp) {
            return ['success' => false, 'bytes' => 0, 'error' => 'Unable to open .wbma archive.'];
        }

        $outFp = null;
        $inDb = false;
        $foundDb = false;
        $chunkIndex = 0;
        $writtenBytes = 0;
        $expectedBytes = 0;
        $expectedChunks = 0;

        try {
            @fseek($fp, self::HEADER_SIZE);
            $manifestOffset = $meta['manifest_offset'];

            while (ftell($fp) < $manifestOffset) {
                $typeByte = @fread($fp, 1);
                if ($typeByte === false || $typeByte === '') {
                    break;
                }
                $type = ord($typeByte);

                if ($type === self::RECORD_DB_START) {
                    $hdr = self::readExact($fp, 12);
                    if ($hdr === false) {
                        return ['success' => false, 'bytes' => 0, 'error' => 'Truncated DB_START record.'];
                    }
                    $u = unpack('Psql_size/Vexpected_chunks', $hdr);
                    $expectedBytes = (int) $u['sql_size'];
                    $expectedChunks = (int) $u['expected_chunks'];
                    $outFp = @fopen($destSqlPath, 'wb');
                    if (!$outFp) {
                        return ['success' => false, 'bytes' => 0, 'error' => 'Cannot open destination SQL file for writing.'];
                    }
                    $inDb = true;
                    $foundDb = true;
                    $chunkIndex = 0;
                    $writtenBytes = 0;
                } elseif ($type === self::RECORD_CHUNK) {
                    $hdr = self::readExact($fp, 17);
                    if ($hdr === false) {
                        return ['success' => false, 'bytes' => 0, 'error' => 'Truncated chunk header.'];
                    }
                    $u = unpack('Ccomp_flag/Vchunk_index/Vorig_len/Vcomp_len/a4crc', $hdr);
                    $origLen = (int) $u['orig_len'];
                    $compLen = (int) $u['comp_len'];
                    if ($origLen <= 0 || $origLen > self::MAX_CHUNK_SIZE || $compLen <= 0 || $compLen > (self::MAX_CHUNK_SIZE + 4096)) {
                        return ['success' => false, 'bytes' => 0, 'error' => 'Invalid chunk length bounds.'];
                    }
                    if ($inDb) {
                        if ((int) $u['chunk_index'] !== $chunkIndex) {
                            return ['success' => false, 'bytes' => 0, 'error' => 'Database chunk sequence mismatch.'];
                        }
                        $payload = self::readExact($fp, $compLen);
                        if ($payload === false) {
                            return ['success' => false, 'bytes' => 0, 'error' => 'Truncated database chunk payload.'];
                        }
                        $raw = self::decodePayload($payload, (int) $u['comp_flag'], $origLen, $u['crc']);
                        if ($raw === false) {
                            return ['success' => false, 'bytes' => 0, 'error' => 'Database chunk CRC32b or decompression failure.'];
                        }
                        if (!self::writeAll($outFp, $raw)) {
                            return ['success' => false, 'bytes' => 0, 'error' => 'Failed writing extracted SQL bytes.'];
                        }
                        $chunkIndex++;
                        $writtenBytes += $origLen;
                    } else {
                        @fseek($fp, $compLen, SEEK_CUR);
                    }
                } elseif ($type === self::RECORD_DB_END) {
                    $hdr = self::readExact($fp, 12);
                    if ($hdr === false) {
                        return ['success' => false, 'bytes' => 0, 'error' => 'Truncated DB_END record.'];
                    }
                    $u = unpack('Vactual_chunks/Pactual_bytes', $hdr);
                    if ($outFp) {
                        @fclose($outFp);
                        $outFp = null;
                    }
                    if ((int) $u['actual_chunks'] !== $expectedChunks || (int) $u['actual_bytes'] !== $expectedBytes || $writtenBytes !== $expectedBytes) {
                        @unlink($destSqlPath);
                        return ['success' => false, 'bytes' => 0, 'error' => 'Database stream size or chunk count mismatch.'];
                    }
                    return ['success' => true, 'bytes' => $writtenBytes, 'error' => null];
                } elseif ($type === self::RECORD_DIR) {
                    $hdr = self::readExact($fp, 14);
                    if ($hdr === false) break;
                    $u = unpack('Vmode/Pmtime/vpath_len', $hdr);
                    @fseek($fp, (int) $u['path_len'], SEEK_CUR);
                } elseif ($type === self::RECORD_FILE_START) {
                    $hdr = self::readExact($fp, 26);
                    if ($hdr === false) break;
                    $u = unpack('Vmode/Pmtime/Pfile_size/Vexpected_chunks/vpath_len', $hdr);
                    @fseek($fp, (int) $u['path_len'], SEEK_CUR);
                } elseif ($type === self::RECORD_FILE_END) {
                    @fseek($fp, 12, SEEK_CUR);
                } else {
                    break;
                }
            }
        } finally {
            if ($outFp) {
                @fclose($outFp);
            }
            @fclose($fp);
        }

        if (!$foundDb) {
            return ['success' => false, 'bytes' => 0, 'error' => 'Archive does not contain a database export stream.'];
        }
        return ['success' => false, 'bytes' => 0, 'error' => 'Database stream ended without DB_END record.'];
    }

    /**
     * Time-sliced extraction of filesystem entries into a destination directory.
     *
     * @param string $path
     * @param string $destDir
     * @param array  $cursor
     * @param float  $budgetSeconds
     * @param array  $options Optional ['skip_regex' => string, 'manifest_hashes' => array<string,string>]
     * @return array{success: bool, done: bool, error?: string, cursor: array}
     */
    public static function extractSlice($path, $destDir, array &$cursor = [], $budgetSeconds = 15.0, array $options = [])
    {
        $meta = self::readHeaderAndFooter($path);
        if (empty($meta['valid'])) {
            return ['success' => false, 'done' => false, 'error' => $meta['error'] ?? 'Invalid .wbma archive.', 'cursor' => $cursor];
        }

        $destDir = rtrim(str_replace('\\', '/', (string) $destDir), '/');
        if (!is_dir($destDir) && !@mkdir($destDir, 0755, true)) {
            return ['success' => false, 'done' => false, 'error' => 'Unable to create destination directory.', 'cursor' => $cursor];
        }

        if (empty($cursor['initialized'])) {
            $cursor = [
                'initialized'      => true,
                'archive_offset'   => self::HEADER_SIZE,
                'manifest_offset'  => $meta['manifest_offset'],
                'total_entries'    => (int) $meta['file_count'],
                'files_extracted'  => 0,
                'bytes_extracted'  => 0.0,
                'in_stream'        => null, // null|'file'|'db'
                'current_rel_path' => '',
                'current_mode'     => 0644,
                'current_mtime'    => 0,
                'expected_chunks'  => 0,
                'expected_bytes'   => 0,
                'chunk_index'           => 0,
                'stream_bytes'          => 0,
                'current_rolling_sha256'=> '',
                'skip_current'          => false,
                'seen_paths'       => [],
                'extracted_list'   => [],
                'progress_pct'     => 0.0,
            ];
        }

        $fp = @fopen($path, 'rb');
        if (!$fp) {
            return ['success' => false, 'done' => false, 'error' => 'Unable to open .wbma archive for extraction.', 'cursor' => $cursor];
        }

        $startTime = microtime(true);
        $budget = max(0.0001, (float) $budgetSeconds);
        $manifestOffset = (int) $cursor['manifest_offset'];
        $skipRegex = isset($options['skip_regex']) ? (string) $options['skip_regex'] : '';
        $manifestHashes = isset($options['manifest_hashes']) && is_array($options['manifest_hashes']) ? $options['manifest_hashes'] : [];
        $manifestRolling = isset($options['manifest_rolling']) && is_array($options['manifest_rolling']) ? $options['manifest_rolling'] : [];

        $outFp = null;
        $openOutPath = '';

        try {
            @fseek($fp, (int) $cursor['archive_offset']);

            if ($cursor['in_stream'] === 'file' && !$cursor['skip_current'] && $cursor['current_rel_path'] !== '') {
                $openOutPath = $destDir . '/' . $cursor['current_rel_path'];
                $outFp = @fopen($openOutPath, 'r+b');
                if (!$outFp) {
                    return ['success' => false, 'done' => false, 'error' => "Cannot reopen target file: `{$cursor['current_rel_path']}`", 'cursor' => $cursor];
                }
                @fseek($outFp, (int) $cursor['stream_bytes']);
            }

            while ((int) ftell($fp) < $manifestOffset) {
                if ((microtime(true) - $startTime) >= $budget) {
                    $cursor['archive_offset'] = (int) ftell($fp);
                    $total = max(1, (int) $cursor['total_entries']);
                    $cursor['progress_pct'] = min(99.9, round(($cursor['files_extracted'] / $total) * 100, 1));
                    return ['success' => true, 'done' => false, 'cursor' => $cursor];
                }

                $typeByte = @fread($fp, 1);
                if ($typeByte === false || $typeByte === '') {
                    return ['success' => false, 'done' => false, 'error' => 'Unexpected EOF during extraction.', 'cursor' => $cursor];
                }
                $type = ord($typeByte);

                if ($type === self::RECORD_DIR) {
                    $hdr = self::readExact($fp, 14);
                    if ($hdr === false) {
                        return ['success' => false, 'done' => false, 'error' => 'Truncated DIR record.', 'cursor' => $cursor];
                    }
                    $u = unpack('Vmode/Pmtime/vpath_len', $hdr);
                    $pathLen = (int) $u['path_len'];
                    if ($pathLen <= 0 || $pathLen > self::MAX_PATH_LENGTH) {
                        return ['success' => false, 'done' => false, 'error' => 'Invalid DIR path length.', 'cursor' => $cursor];
                    }
                    $relPath = self::readExact($fp, $pathLen);
                    if ($relPath === false || !self::isSafeRelativePath($relPath)) {
                        return ['success' => false, 'done' => false, 'error' => 'Unsafe directory path in archive.', 'cursor' => $cursor];
                    }
                    $targetDir = $destDir . '/' . $relPath;
                    if (!self::verifyNoSymlinkInPath($destDir, $relPath)) {
                        return ['success' => false, 'done' => false, 'error' => "Security violation: symlink in path `{$relPath}`", 'cursor' => $cursor];
                    }
                    if (!file_exists($targetDir)) {
                        @mkdir($targetDir, 0755, true);
                    }
                } elseif ($type === self::RECORD_FILE_START) {
                    $hdr = self::readExact($fp, 26);
                    if ($hdr === false) {
                        return ['success' => false, 'done' => false, 'error' => 'Truncated FILE_START record.', 'cursor' => $cursor];
                    }
                    $u = unpack('Vmode/Pmtime/Pfile_size/Vexpected_chunks/vpath_len', $hdr);
                    $pathLen = (int) $u['path_len'];
                    if ($pathLen <= 0 || $pathLen > self::MAX_PATH_LENGTH) {
                        return ['success' => false, 'done' => false, 'error' => 'Invalid file path length.', 'cursor' => $cursor];
                    }
                    $relPath = self::readExact($fp, $pathLen);
                    if ($relPath === false || !self::isSafeRelativePath($relPath)) {
                        return ['success' => false, 'done' => false, 'error' => 'Unsafe file path in archive.', 'cursor' => $cursor];
                    }
                    $normKey = strtolower(str_replace('\\', '/', trim($relPath, '/\\')));
                    if (isset($cursor['seen_paths'][$normKey])) {
                        return ['success' => false, 'done' => false, 'error' => "Duplicate file path in archive: `{$relPath}`", 'cursor' => $cursor];
                    }
                    $cursor['seen_paths'][$normKey] = true;

                    if ((!empty($manifestHashes) || !empty($manifestRolling)) && !isset($manifestHashes[$relPath]) && !isset($manifestRolling[$relPath])) {
                        return ['success' => false, 'done' => false, 'error' => "Security violation: unexpected entry `{$relPath}` not in manifest.", 'cursor' => $cursor];
                    }

                    $skip = ($skipRegex !== '' && preg_match($skipRegex, $relPath));
                    $cursor['in_stream'] = 'file';
                    $cursor['current_rel_path'] = $relPath;
                    $cursor['current_mode'] = (int) $u['mode'];
                    $cursor['current_mtime'] = (int) $u['mtime'];
                    $cursor['expected_bytes'] = (int) $u['file_size'];
                    $cursor['expected_chunks'] = (int) $u['expected_chunks'];
                    $cursor['chunk_index'] = 0;
                    $cursor['stream_bytes'] = 0;
                    $cursor['current_rolling_sha256'] = hash('sha256', '');
                    $cursor['skip_current'] = $skip;

                    if (!$skip) {
                        if (!self::verifyNoSymlinkInPath($destDir, $relPath)) {
                            return ['success' => false, 'done' => false, 'error' => "Security violation: symlink in path `{$relPath}`", 'cursor' => $cursor];
                        }
                        $openOutPath = $destDir . '/' . $relPath;
                        $parent = dirname($openOutPath);
                        if (!file_exists($parent)) {
                            @mkdir($parent, 0755, true);
                        }
                        if (is_link($openOutPath)) {
                            @unlink($openOutPath);
                            return ['success' => false, 'done' => false, 'error' => "Security violation: destination is symlink `{$relPath}`", 'cursor' => $cursor];
                        }
                        $outFp = @fopen($openOutPath, 'wb');
                        if (!$outFp) {
                            return ['success' => false, 'done' => false, 'error' => "Cannot open target file for writing: `{$relPath}`", 'cursor' => $cursor];
                        }
                    }
                } elseif ($type === self::RECORD_DB_START) {
                    $hdr = self::readExact($fp, 12);
                    if ($hdr === false) {
                        return ['success' => false, 'done' => false, 'error' => 'Truncated DB_START record.', 'cursor' => $cursor];
                    }
                    $u = unpack('Psql_size/Vexpected_chunks', $hdr);
                    $cursor['in_stream'] = 'db';
                    $cursor['expected_bytes'] = (int) $u['sql_size'];
                    $cursor['expected_chunks'] = (int) $u['expected_chunks'];
                    $cursor['chunk_index'] = 0;
                    $cursor['stream_bytes'] = 0;
                    $cursor['skip_current'] = true;
                } elseif ($type === self::RECORD_CHUNK) {
                    $hdr = self::readExact($fp, 17);
                    if ($hdr === false) {
                        return ['success' => false, 'done' => false, 'error' => 'Truncated CHUNK header.', 'cursor' => $cursor];
                    }
                    $u = unpack('Ccomp_flag/Vchunk_index/Vorig_len/Vcomp_len/a4crc', $hdr);
                    $chunkIndex = (int) $u['chunk_index'];
                    $origLen = (int) $u['orig_len'];
                    $compLen = (int) $u['comp_len'];

                    if ($chunkIndex !== (int) $cursor['chunk_index'] || $origLen <= 0 || $origLen > self::MAX_CHUNK_SIZE || $compLen <= 0 || $compLen > (self::MAX_CHUNK_SIZE + 4096)) {
                        return ['success' => false, 'done' => false, 'error' => 'Invalid chunk sequence or length.', 'cursor' => $cursor];
                    }

                    if ($cursor['skip_current']) {
                        if (@fseek($fp, $compLen, SEEK_CUR) !== 0) {
                            return ['success' => false, 'done' => false, 'error' => 'Failed to skip chunk.', 'cursor' => $cursor];
                        }
                    } else {
                        $payload = self::readExact($fp, $compLen);
                        if ($payload === false) {
                            return ['success' => false, 'done' => false, 'error' => 'Truncated CHUNK payload.', 'cursor' => $cursor];
                        }
                        $raw = self::decodePayload($payload, (int) $u['comp_flag'], $origLen, $u['crc']);
                        if ($raw === false) {
                            return ['success' => false, 'done' => false, 'error' => "Corrupt chunk #{$chunkIndex} in `{$cursor['current_rel_path']}`.", 'cursor' => $cursor];
                        }
                        if (!$outFp || !self::writeAll($outFp, $raw)) {
                            return ['success' => false, 'done' => false, 'error' => "Failed writing `{$cursor['current_rel_path']}`.", 'cursor' => $cursor];
                        }
                        if (isset($manifestRolling[$cursor['current_rel_path']])) {
                            $prevChain = !empty($cursor['current_rolling_sha256']) ? (string) $cursor['current_rolling_sha256'] : hash('sha256', '');
                            $cursor['current_rolling_sha256'] = hash('sha256', hex2bin($prevChain) . hash('sha256', $raw, true));
                        }
                    }
                    $cursor['chunk_index']++;
                    $cursor['stream_bytes'] += $origLen;
                } elseif ($type === self::RECORD_FILE_END) {
                    $hdr = self::readExact($fp, 12);
                    if ($hdr === false) {
                        return ['success' => false, 'done' => false, 'error' => 'Truncated FILE_END record.', 'cursor' => $cursor];
                    }
                    $u = unpack('Vactual_chunks/Pactual_bytes', $hdr);
                    if ($outFp) {
                        @fclose($outFp);
                        $outFp = null;
                    }
                    if ((int) $u['actual_chunks'] !== (int) $cursor['expected_chunks'] ||
                        (int) $u['actual_bytes'] !== (int) $cursor['expected_bytes'] ||
                        (int) $cursor['stream_bytes'] !== (int) $cursor['expected_bytes']) {
                        if ($openOutPath !== '' && file_exists($openOutPath)) {
                            @unlink($openOutPath);
                        }
                        return ['success' => false, 'done' => false, 'error' => "File size or chunk count mismatch for `{$cursor['current_rel_path']}`.", 'cursor' => $cursor];
                    }
                    if (!$cursor['skip_current'] && $openOutPath !== '') {
                        if (isset($manifestHashes[$cursor['current_rel_path']]) && $manifestHashes[$cursor['current_rel_path']] !== '') {
                            $actualSha = @hash_file('sha256', $openOutPath);
                            if ($actualSha !== $manifestHashes[$cursor['current_rel_path']]) {
                                @unlink($openOutPath);
                                return ['success' => false, 'done' => false, 'error' => "SHA-256 checksum mismatch for `{$cursor['current_rel_path']}`.", 'cursor' => $cursor];
                            }
                        } elseif (isset($manifestRolling[$cursor['current_rel_path']]) && $manifestRolling[$cursor['current_rel_path']] !== '') {
                            $actualRolling = !empty($cursor['current_rolling_sha256']) ? (string) $cursor['current_rolling_sha256'] : hash('sha256', '');
                            if ($actualRolling !== $manifestRolling[$cursor['current_rel_path']]) {
                                @unlink($openOutPath);
                                return ['success' => false, 'done' => false, 'error' => "Rolling SHA-256 checksum mismatch for `{$cursor['current_rel_path']}`.", 'cursor' => $cursor];
                            }
                        }
                        if ((int) $cursor['current_mtime'] > 0) {
                            @touch($openOutPath, (int) $cursor['current_mtime']);
                        }
                        $cursor['files_extracted']++;
                        $cursor['bytes_extracted'] += (float) $cursor['expected_bytes'];
                        $cursor['extracted_list'][] = $cursor['current_rel_path'];
                    } elseif ($cursor['skip_current']) {
                        $cursor['files_extracted']++;
                    }
                    $cursor['in_stream'] = null;
                    $cursor['current_rel_path'] = '';
                    $openOutPath = '';
                } elseif ($type === self::RECORD_DB_END) {
                    $hdr = self::readExact($fp, 12);
                    if ($hdr === false) {
                        return ['success' => false, 'done' => false, 'error' => 'Truncated DB_END record.', 'cursor' => $cursor];
                    }
                    $cursor['in_stream'] = null;
                    $cursor['skip_current'] = false;
                } else {
                    return ['success' => false, 'done' => false, 'error' => 'Unknown record type 0x' . dechex($type), 'cursor' => $cursor];
                }
            }
        } finally {
            if ($outFp) {
                @fclose($outFp);
            }
            @fclose($fp);
        }

        $cursor['archive_offset'] = $manifestOffset;
        $cursor['progress_pct'] = 100.0;
        return ['success' => true, 'done' => true, 'cursor' => $cursor];
    }

    /**
     * Validate a relative archive path against traversal, null bytes, and absolute/drive paths.
     *
     * @param string $relPath
     * @return bool
     */
    public static function isSafeRelativePath($relPath)
    {
        if (!is_string($relPath) || $relPath === '') {
            return false;
        }
        if (strpos($relPath, "\0") !== false) {
            return false;
        }
        if (strpos($relPath, '../') !== false || strpos($relPath, '..\\') !== false || $relPath === '..' || preg_match('/(?:^|[\/\\\\])\.\.(?:$|[\/\\\\])/', $relPath)) {
            return false;
        }
        if (strpos($relPath, '/') === 0 || strpos($relPath, '\\') === 0 || preg_match('/^[a-zA-Z]:/', $relPath)) {
            return false;
        }
        return true;
    }

    /**
     * Ensure no parent component under $baseDir is a symlink.
     *
     * @param string $baseDir
     * @param string $relPath
     * @return bool
     */
    private static function verifyNoSymlinkInPath($baseDir, $relPath)
    {
        $parts = explode('/', str_replace('\\', '/', $relPath));
        array_pop($parts);
        $cur = $baseDir;
        foreach ($parts as $seg) {
            if ($seg === '') continue;
            $cur .= '/' . $seg;
            if (is_link($cur)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Decompress (if compFlag == 1) and verify CRC32b against uncompressed bytes.
     *
     * @param string $payload
     * @param int    $compFlag
     * @param int    $origLen
     * @param string $expectedCrcRaw
     * @return string|false
     */
    private static function decodePayload($payload, $compFlag, $origLen, $expectedCrcRaw)
    {
        if ($compFlag === 1) {
            if (!function_exists('gzinflate')) {
                return false;
            }
            $raw = @gzinflate($payload);
        } elseif ($compFlag === 0) {
            $raw = $payload;
        } else {
            return false;
        }

        if ($raw === false || strlen($raw) !== $origLen) {
            return false;
        }
        if (hash('crc32b', $raw, true) !== $expectedCrcRaw) {
            return false;
        }
        return $raw;
    }

    /**
     * Read exact byte count from stream.
     *
     * @param resource $fp
     * @param int      $length
     * @return string|false
     */
    private static function readExact($fp, $length)
    {
        if ($length === 0) {
            return '';
        }
        $buf = '';
        while (strlen($buf) < $length) {
            $part = @fread($fp, $length - strlen($buf));
            if ($part === false || $part === '') {
                return false;
            }
            $buf .= $part;
        }
        return $buf;
    }

    /**
     * Recompute full-stream SHA-256 in bounded O(1) memory for a stream that spanned multiple validation slices.
     *
     * @param string $path
     * @param int    $streamStartOffset Byte offset immediately after FILE_START or DB_START.
     * @param int    $expectedChunks
     * @return string|false Lowercase 64-char SHA-256 hex digest, or false on read/chunk error.
     */
    private static function computeStreamSha256($path, $streamStartOffset, $expectedChunks)
    {
        if ($streamStartOffset < self::HEADER_SIZE || $expectedChunks < 0) {
            return false;
        }

        $fp = @fopen($path, 'rb');
        if (!$fp) {
            return false;
        }

        try {
            if (@fseek($fp, $streamStartOffset) !== 0) {
                return false;
            }
            $ctx = hash_init('sha256');
            for ($c = 0; $c < $expectedChunks; $c++) {
                $tByte = @fread($fp, 1);
                if ($tByte === false || $tByte === '' || ord($tByte) !== self::RECORD_CHUNK) {
                    return false;
                }
                $hdr = self::readExact($fp, 17);
                if ($hdr === false) {
                    return false;
                }
                $u = unpack('Ccomp_flag/Vchunk_index/Vorig_len/Vcomp_len/a4crc', $hdr);
                if ((int) $u['chunk_index'] !== $c) {
                    return false;
                }
                $origLen = (int) $u['orig_len'];
                $compLen = (int) $u['comp_len'];
                if ($origLen <= 0 || $origLen > self::MAX_CHUNK_SIZE || $compLen <= 0 || $compLen > (self::MAX_CHUNK_SIZE + 4096)) {
                    return false;
                }
                $payload = self::readExact($fp, $compLen);
                if ($payload === false) {
                    return false;
                }
                $raw = self::decodePayload($payload, (int) $u['comp_flag'], $origLen, $u['crc']);
                if ($raw === false) {
                    return false;
                }
                hash_update($ctx, $raw);
            }
            return hash_final($ctx);
        } finally {
            @fclose($fp);
        }
    }

    /**
     * Write all bytes safely.
     *
     * @param resource $fp
     * @param string   $data
     * @return bool
     */
    private static function writeAll($fp, $data)
    {
        $total = strlen($data);
        $written = 0;
        while ($written < $total) {
            $chunk = $written === 0 ? $data : substr($data, $written);
            $n = @fwrite($fp, $chunk);
            if ($n === false || $n === 0) {
                return false;
            }
            $written += $n;
        }
        return true;
    }
}
