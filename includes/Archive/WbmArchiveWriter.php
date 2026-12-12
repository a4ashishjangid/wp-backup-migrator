<?php

namespace WBM\Archive;

defined('ABSPATH') || exit;

/**
 * Native append-only, chunked archive writer for the .wbma format.
 *
 * Writes self-contained, CRC32b-verified 1 MiB frames sequentially with
 * PHP 7.4+ compatibility, zero external dependencies, bounded memory,
 * and content-verified checkpoint recovery.
 *
 * Note: PHP 7.4 lacks fsync(); fflush() flushes to the OS page cache.
 * Power-loss durability is not guaranteed, but torn/corrupted tails are
 * deterministically detected during recovery and validation.
 */
class WbmArchiveWriter
{
    const MAGIC_HEADER = 'WBMA';
    const MAGIC_FOOTER = 'WBME';
    const FORMAT_VERSION = 1;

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

    const DEFAULT_CHUNK_SIZE = 1048576; // 1 MiB
    const MAX_CHUNK_SIZE     = 4194304; // 4 MiB safety cap
    const MAX_PATH_LENGTH    = 4096;
    const COMPRESSION_LEVEL  = 2;

    /**
     * Write the 16-byte WBMA archive header to a new .wbma.part file.
     *
     * @param string $partFile
     * @return array{ok: bool, offset: int, error: string|null}
     */
    public static function initializeArchive($partFile)
    {
        $fp = @fopen($partFile, 'wb');
        if (!$fp) {
            return ['ok' => false, 'offset' => 0, 'error' => 'unable_to_create_wbma_part'];
        }

        $flags = function_exists('gzdeflate') ? 1 : 0;
        $header = pack('a4vvP', self::MAGIC_HEADER, self::FORMAT_VERSION, $flags, 0);

        $ok = self::writeAll($fp, $header);
        if ($ok) {
            @fflush($fp);
        }
        $offset = $ok ? (int) ftell($fp) : 0;
        @fclose($fp);

        if (!$ok || $offset !== self::HEADER_SIZE) {
            return ['ok' => false, 'offset' => 0, 'error' => 'wbma_header_write_failed'];
        }

        return ['ok' => true, 'offset' => $offset, 'error' => null];
    }

    /**
     * Verify the last committed frame and safely truncate any uncommitted tail bytes.
     *
     * @param string $partFile
     * @param array  $checkpoint
     * @return array{status: string, error: string|null} 'aligned'|'truncated'|'unrecoverable'
     */
    public static function recoverToCheckpoint($partFile, array $checkpoint)
    {
        if (!file_exists($partFile)) {
            return ['status' => 'unrecoverable', 'error' => 'part_file_missing'];
        }

        clearstatcache(true, $partFile);
        $actualSize = @filesize($partFile);
        if ($actualSize === false) {
            return ['status' => 'unrecoverable', 'error' => 'part_file_stat_failed'];
        }

        $expectedOffset = isset($checkpoint['archive_offset']) ? (int) $checkpoint['archive_offset'] : 0;
        if ($expectedOffset < self::HEADER_SIZE || $actualSize < $expectedOffset) {
            return ['status' => 'unrecoverable', 'error' => 'archive_shorter_than_checkpoint'];
        }

        $fp = @fopen($partFile, 'r+b');
        if (!$fp) {
            return ['status' => 'unrecoverable', 'error' => 'part_file_open_failed'];
        }

        try {
            // Verify 16-byte header
            $hdr = @fread($fp, self::HEADER_SIZE);
            if ($hdr === false || strlen($hdr) !== self::HEADER_SIZE || substr($hdr, 0, 4) !== self::MAGIC_HEADER) {
                return ['status' => 'unrecoverable', 'error' => 'invalid_wbma_header'];
            }

            // Verify last committed frame content if archive has progressed beyond header
            $lastFrameOffset = isset($checkpoint['last_frame_offset']) ? (int) $checkpoint['last_frame_offset'] : 0;
            $lastFrameCrc = isset($checkpoint['last_frame_crc32b']) ? (string) $checkpoint['last_frame_crc32b'] : '';
            $lastFrameType = isset($checkpoint['last_frame_type']) ? (int) $checkpoint['last_frame_type'] : 0;

            if ($expectedOffset > self::HEADER_SIZE) {
                if (
                    $lastFrameOffset < self::HEADER_SIZE
                    || $lastFrameOffset >= $expectedOffset
                    || $lastFrameType <= 0
                    || !preg_match('/^[a-f0-9]{8}$/i', $lastFrameCrc)
                ) {
                    return ['status' => 'unrecoverable', 'error' => 'corrupted_or_incomplete_checkpoint_metadata'];
                }

                if (@fseek($fp, $lastFrameOffset) !== 0) {
                    return ['status' => 'unrecoverable', 'error' => 'seek_last_frame_failed'];
                }
                $frameLen = $expectedOffset - $lastFrameOffset;
                if ($frameLen <= 0 || $frameLen > (self::MAX_CHUNK_SIZE + 8192)) {
                    return ['status' => 'unrecoverable', 'error' => 'invalid_last_frame_length'];
                }
                $frameData = self::readExact($fp, $frameLen);
                if ($frameData === false || ord($frameData[0]) !== $lastFrameType) {
                    return ['status' => 'unrecoverable', 'error' => 'last_frame_type_mismatch'];
                }
                $expectedCrcBin = @hex2bin($lastFrameCrc);
                if ($expectedCrcBin === false || hash('crc32b', $frameData, true) !== $expectedCrcBin) {
                    return ['status' => 'unrecoverable', 'error' => 'last_frame_crc_mismatch'];
                }
            }

            if ($actualSize > $expectedOffset) {
                if (!@ftruncate($fp, $expectedOffset)) {
                    return ['status' => 'unrecoverable', 'error' => 'truncate_failed'];
                }
                @fflush($fp);
                return ['status' => 'truncated', 'error' => null];
            }

            return ['status' => 'aligned', 'error' => null];
        } finally {
            @fclose($fp);
        }
    }

    /**
     * Append a directory record to the open archive handle.
     *
     * @param resource $fp
     * @param string   $relPath
     * @param int      $mode
     * @param int      $mtime
     * @param array    $checkpoint
     * @return bool
     */
    public static function writeDirRecord($fp, $relPath, $mode, $mtime, array &$checkpoint)
    {
        $pathBytes = (string) $relPath;
        $pathLen = strlen($pathBytes);
        if ($pathLen === 0 || $pathLen > self::MAX_PATH_LENGTH) {
            return false;
        }

        $frameOffset = (int) ftell($fp);
        $frame = pack('CVPv', self::RECORD_DIR, (int) $mode, (int) $mtime, $pathLen) . $pathBytes;

        if (!self::writeAll($fp, $frame)) {
            return false;
        }

        self::recordCheckpoint($fp, $frameOffset, self::RECORD_DIR, $frame, $checkpoint);
        return true;
    }

    /**
     * Append a FILE_START or DB_START record.
     *
     * @param resource $fp
     * @param int      $recordType RECORD_FILE_START or RECORD_DB_START
     * @param int      $mode
     * @param int      $mtime
     * @param int      $totalSize
     * @param int      $expectedChunks
     * @param string   $relPath Empty for DB_START
     * @param array    $checkpoint
     * @return bool
     */
    public static function writeStreamStart($fp, $recordType, $mode, $mtime, $totalSize, $expectedChunks, $relPath, array &$checkpoint)
    {
        $frameOffset = (int) ftell($fp);
        if ($recordType === self::RECORD_DB_START) {
            $frame = pack('CPV', self::RECORD_DB_START, (int) $totalSize, (int) $expectedChunks);
        } else {
            $pathBytes = (string) $relPath;
            $pathLen = strlen($pathBytes);
            if ($pathLen === 0 || $pathLen > self::MAX_PATH_LENGTH) {
                return false;
            }
            $frame = pack('CVPPVv', self::RECORD_FILE_START, (int) $mode, (int) $mtime, (int) $totalSize, (int) $expectedChunks, $pathLen) . $pathBytes;
        }

        if (!self::writeAll($fp, $frame)) {
            return false;
        }

        self::recordCheckpoint($fp, $frameOffset, $recordType, $frame, $checkpoint);
        return true;
    }

    /**
     * Append one uncompressed or gzdeflate-compressed chunk record.
     *
     * @param resource $fp
     * @param int      $chunkIndex
     * @param string   $rawBytes
     * @param bool     $allowCompress
     * @param array    $checkpoint
     * @return bool
     */
    public static function writeChunk($fp, $chunkIndex, $rawBytes, $allowCompress, array &$checkpoint)
    {
        $origLen = strlen($rawBytes);
        $crcRaw = hash('crc32b', $rawBytes, true);
        $compFlag = 0;
        $payload = $rawBytes;

        if ($allowCompress && $origLen > 0 && function_exists('gzdeflate')) {
            $deflated = @gzdeflate($rawBytes, self::COMPRESSION_LEVEL);
            // Only use compressed payload if it saves at least 2%
            if ($deflated !== false && strlen($deflated) < (int) ($origLen * 0.98)) {
                $compFlag = 1;
                $payload = $deflated;
            }
        }

        $compLen = strlen($payload);
        $frameOffset = (int) ftell($fp);
        $header = pack('CCVV', self::RECORD_CHUNK, $compFlag, (int) $chunkIndex, $origLen)
            . pack('V', $compLen)
            . $crcRaw;
        $frame = $header . $payload;

        if (!self::writeAll($fp, $frame)) {
            return false;
        }

        self::recordCheckpoint($fp, $frameOffset, self::RECORD_CHUNK, $frame, $checkpoint);
        return true;
    }

    /**
     * Append a FILE_END or DB_END completion record.
     *
     * @param resource $fp
     * @param int      $recordType RECORD_FILE_END or RECORD_DB_END
     * @param int      $actualChunks
     * @param int      $actualBytes
     * @param array    $checkpoint
     * @return bool
     */
    public static function writeStreamEnd($fp, $recordType, $actualChunks, $actualBytes, array &$checkpoint)
    {
        $frameOffset = (int) ftell($fp);
        $frame = pack('CVP', (int) $recordType, (int) $actualChunks, (int) $actualBytes);

        if (!self::writeAll($fp, $frame)) {
            return false;
        }

        self::recordCheckpoint($fp, $frameOffset, (int) $recordType, $frame, $checkpoint);
        return true;
    }

    /**
     * Write the MANIFEST record and 32-byte WBME footer, then flush.
     *
     * @param resource $fp
     * @param string   $manifestJson
     * @param int      $dirCount
     * @param int      $fileCount
     * @param array    $checkpoint
     * @return bool
     */
    public static function writeManifestAndFooter($fp, $manifestJson, $dirCount, $fileCount, array &$checkpoint)
    {
        $manifestOffset = (int) ftell($fp);
        $origLen = strlen($manifestJson);
        $crcRaw = hash('crc32b', $manifestJson, true);
        $compFlag = 0;
        $payload = $manifestJson;

        if ($origLen > 0 && function_exists('gzdeflate')) {
            $deflated = @gzdeflate($manifestJson, self::COMPRESSION_LEVEL);
            if ($deflated !== false && strlen($deflated) < $origLen) {
                $compFlag = 1;
                $payload = $deflated;
            }
        }

        $compLen = strlen($payload);
        $manifestFrame = pack('CCVV', self::RECORD_MANIFEST, $compFlag, $origLen, $compLen) . $crcRaw . $payload;
        if (!self::writeAll($fp, $manifestFrame)) {
            return false;
        }

        $footerOffset = (int) ftell($fp);
        $footerBody = pack('a4PPP', self::MAGIC_FOOTER, $manifestOffset, (int) $dirCount, (int) $fileCount);
        $footerCrc = hash('crc32b', $footerBody, true);
        $footerFrame = $footerBody . $footerCrc;

        if (!self::writeAll($fp, $footerFrame)) {
            return false;
        }

        @fflush($fp);
        $checkpoint['manifest_offset'] = $manifestOffset;
        $checkpoint['archive_offset'] = (int) ftell($fp);
        $checkpoint['last_frame_offset'] = $footerOffset;
        $checkpoint['last_frame_type'] = self::RECORD_FOOTER;
        $checkpoint['last_frame_crc32b'] = bin2hex($footerCrc);

        return true;
    }

    /**
     * Update in-memory checkpoint metadata for the last written frame.
     *
     * @param resource $fp
     * @param int      $frameOffset
     * @param int      $frameType
     * @param string   $frameBytes
     * @param array    $checkpoint
     * @return void
     */
    private static function recordCheckpoint($fp, $frameOffset, $frameType, $frameBytes, array &$checkpoint)
    {
        $checkpoint['archive_offset'] = (int) ftell($fp);
        $checkpoint['last_frame_offset'] = $frameOffset;
        $checkpoint['last_frame_type'] = $frameType;
        $checkpoint['last_frame_crc32b'] = hash('crc32b', $frameBytes);
    }

    /**
     * Write all bytes safely, handling partial fwrite() returns.
     *
     * @param resource $fp
     * @param string   $data
     * @return bool
     */
    public static function writeAll($fp, $data)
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
}
