<?php
/**
 * WP Backup & Migrator - v0.0.2 Phase 3 Tests (Archive Integrity & Recovery)
 *
 * Run via: wp eval-file wp-content/plugins/wp-backup-migrator/tests/test-v002-phase3.php
 */

namespace WBM\Tests;

use WBM\Archive\ArchiveEngine;
use WBM\Archive\ArchiveState;
use WBM\Archive\ArchiveValidator;
use WBM\Archive\WbmArchiveReader;
use WBM\Archive\WbmArchiveWriter;

if (!defined('ABSPATH')) {
    exit(1);
}

$passed = 0;
$failed = 0;
$assert = static function (string $name, bool $cond, string $detail = '') use (&$passed, &$failed): void {
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}" . ($detail !== '' ? " - {$detail}" : '') . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " - {$detail}" : '') . PHP_EOL;
    }
};

$tmpRoot = sys_get_temp_dir() . '/wbm_p3_test_' . bin2hex(random_bytes(4));
@mkdir($tmpRoot, 0755, true);

$cleanupDir = static function (string $dir) use (&$cleanupDir): void {
    if (!file_exists($dir) && !is_link($dir)) {
        return;
    }
    if (is_link($dir)) {
        @unlink($dir);
        return;
    }
    $items = @scandir($dir);
    if (is_array($items)) {
        foreach (array_diff($items, ['.', '..']) as $item) {
            $p = $dir . DIRECTORY_SEPARATOR . $item;
            (is_dir($p) && !is_link($p)) ? $cleanupDir($p) : @unlink($p);
        }
    }
    @rmdir($dir);
};

// Helper to build a valid .wbma archive with customizable manifest / chunk hooks
$buildCustomWbma = static function (string $path, array $files, ?callable $manifestOverrideFn = null, ?callable $chunkHook = null): array {
    $init = WbmArchiveWriter::initializeArchive($path);
    if (empty($init['ok'])) {
        throw new \RuntimeException('Failed to initialize WBMA');
    }
    $fp = fopen($path, 'r+b');
    fseek($fp, WbmArchiveWriter::HEADER_SIZE);
    $ckpt = ['archive_offset' => WbmArchiveWriter::HEADER_SIZE, 'last_frame_offset' => 0, 'last_frame_type' => 0, 'last_frame_crc32b' => ''];
    $entries = [];

    foreach ($files as $rel => $chunks) {
        $allBytes = implode('', $chunks);
        $len = strlen($allBytes);
        $expectedChunks = count($chunks);
        WbmArchiveWriter::writeStreamStart($fp, WbmArchiveWriter::RECORD_FILE_START, 0644, time(), $len, $expectedChunks, $rel, $ckpt);
        $rolling = hash('sha256', '');
        foreach ($chunks as $idx => $chunkBytes) {
            $chunkIdx = $chunkHook ? $chunkHook($rel, $idx, $chunkBytes) : $idx;
            WbmArchiveWriter::writeChunk($fp, $chunkIdx, $chunkBytes, false, $ckpt);
            $rolling = hash('sha256', hex2bin($rolling) . hash('sha256', $chunkBytes, true));
        }
        WbmArchiveWriter::writeStreamEnd($fp, WbmArchiveWriter::RECORD_FILE_END, $expectedChunks, $len, $ckpt);
        $entries[] = [
            'name'           => $rel,
            'size'           => $len,
            'sha256'         => hash('sha256', $allBytes),
            'rolling_sha256' => $rolling,
        ];
    }

    $manifest = [
        'manifest_version' => '1.0.0',
        'plugin_version'   => '0.0.2',
        'created_at'       => gmdate('c'),
        'package'          => ['has_database' => false, 'has_files' => true],
        'entries'          => $entries,
    ];
    if ($manifestOverrideFn !== null) {
        $manifest = $manifestOverrideFn($manifest);
    }
    $manifestJson = is_string($manifest) ? $manifest : json_encode($manifest);
    WbmArchiveWriter::writeManifestAndFooter($fp, $manifestJson, 0, count($files), $ckpt);
    fclose($fp);
    return $ckpt;
};

try {
    // =========================================================================
    // 1. VALID ARCHIVE CREATION, VALIDATION & END-TO-END RESTORE
    // =========================================================================
    $srcSite = $tmpRoot . '/src_site';
    @mkdir($srcSite . '/sub', 0755, true);
    file_put_contents($srcSite . '/hello.txt', 'HELLO_PHASE3_VALID');
    file_put_contents($srcSite . '/sub/data.bin', random_bytes(4096));

    $token = 'p3e2e_' . bin2hex(random_bytes(4));
    $state = ArchiveState::createInitialState('job_' . $token, 1, [
        'include_files'          => true,
        'include_database'       => false,
        'use_default_exclusions' => false,
        'skip_full_validation'   => false,
    ]);
    $engine = new ArchiveEngine(null, $srcSite);
    for ($s = 0; $s < 10 && !in_array($state['status'], ['completed', 'failed'], true); $s++) {
        $state = $engine->executeSlice($state, 15.0);
    }
    $e2eArchive = $state['archive_file'] ?? '';
    $e2eVal = ($e2eArchive !== '' && file_exists($e2eArchive)) ? ArchiveValidator::validate($e2eArchive, $state) : ['valid' => false];

    $restoreDest = $tmpRoot . '/restore_e2e';
    @mkdir($restoreDest, 0755, true);
    $extCur = [];
    $extRes = WbmArchiveReader::extractSlice($e2eArchive, $restoreDest, $extCur, 15.0);
    $assert(
        'P03_A01_e2e_backup_validate_and_restore_valid_archive',
        $state['status'] === 'completed'
        && !empty($e2eVal['valid'])
        && !empty($extRes['done'])
        && !empty($extRes['success'])
        && file_get_contents($restoreDest . '/hello.txt') === 'HELLO_PHASE3_VALID'
        && hash_file('sha256', $restoreDest . '/sub/data.bin') === hash_file('sha256', $srcSite . '/sub/data.bin')
    );

    // =========================================================================
    // 2. CORRUPTED CHUNK CHECKSUM
    // =========================================================================
    $corruptPath = $tmpRoot . '/corrupt_chunk.wbma';
    $buildCustomWbma($corruptPath, ['a.txt' => ['CHUNK_PAYLOAD_ABCDE']]);
    $bytes = file_get_contents($corruptPath);
    $pos = strpos($bytes, 'CHUNK_PAYLOAD_ABCDE');
    $bytes[$pos + 3] = ($bytes[$pos + 3] === 'X') ? 'Y' : 'X';
    file_put_contents($corruptPath, $bytes);
    $valCorrupt = ArchiveValidator::validate($corruptPath);
    $assert('P03_A02_corrupted_chunk_checksum_rejected', $valCorrupt['valid'] === false);

    // =========================================================================
    // 3. TRUNCATED CHUNK
    // =========================================================================
    $truncPath = $tmpRoot . '/trunc_chunk.wbma';
    copy($corruptPath, $truncPath);
    // Re-build clean then truncate inside chunk payload
    $buildCustomWbma($truncPath, ['a.txt' => [str_repeat('T', 512)]]);
    $tFp = fopen($truncPath, 'r+b');
    ftruncate($tFp, 120);
    fclose($tFp);
    $valTrunc = ArchiveValidator::validate($truncPath);
    $assert('P03_A03_truncated_chunk_rejected', $valTrunc['valid'] === false);

    // =========================================================================
    // 4. MISSING CHUNK
    // =========================================================================
    $missingChunkPath = $tmpRoot . '/missing_chunk.wbma';
    $initMc = WbmArchiveWriter::initializeArchive($missingChunkPath);
    $fpMc = fopen($missingChunkPath, 'r+b');
    fseek($fpMc, WbmArchiveWriter::HEADER_SIZE);
    $ckMc = ['archive_offset' => WbmArchiveWriter::HEADER_SIZE, 'last_frame_offset' => 0, 'last_frame_type' => 0, 'last_frame_crc32b' => ''];
    WbmArchiveWriter::writeStreamStart($fpMc, WbmArchiveWriter::RECORD_FILE_START, 0644, time(), 20, 2, 'mc.txt', $ckMc);
    WbmArchiveWriter::writeChunk($fpMc, 0, '0123456789', false, $ckMc); // chunk 1 missing!
    WbmArchiveWriter::writeStreamEnd($fpMc, WbmArchiveWriter::RECORD_FILE_END, 2, 20, $ckMc);
    $mcManifest = json_encode(['manifest_version' => '1.0.0', 'package' => ['has_database' => false, 'has_files' => true], 'entries' => [['name' => 'mc.txt', 'size' => 20, 'sha256' => hash('sha256', str_repeat('0123456789', 2))]]]);
    WbmArchiveWriter::writeManifestAndFooter($fpMc, $mcManifest, 0, 1, $ckMc);
    fclose($fpMc);
    $valMc = ArchiveValidator::validate($missingChunkPath);
    $assert('P03_A04_missing_chunk_rejected', $valMc['valid'] === false);

    // =========================================================================
    // 5. INCORRECT CHUNK ORDERING
    // =========================================================================
    $orderPath = $tmpRoot . '/bad_order.wbma';
    $buildCustomWbma($orderPath, ['ord.txt' => ['AAAA', 'BBBB']], null, static function ($rel, $idx, $b) {
        return $idx === 0 ? 1 : 0; // swapped chunk indices 1 then 0
    });
    $valOrder = ArchiveValidator::validate($orderPath);
    $assert('P03_A05_incorrect_chunk_ordering_rejected', $valOrder['valid'] === false);

    // =========================================================================
    // 6. INCORRECT MANIFEST CHECKSUM (VALID MANIFEST CRC, WRONG FILE SHA-256)
    // =========================================================================
    $badShaPath = $tmpRoot . '/bad_manifest_sha.wbma';
    $buildCustomWbma($badShaPath, ['f.txt' => ['REAL_CONTENT']], static function ($m) {
        $m['entries'][0]['sha256'] = str_repeat('a', 64);
        return $m;
    });
    $valBadSha = ArchiveValidator::validate($badShaPath);
    $assert('P03_A06_incorrect_manifest_checksum_rejected', $valBadSha['valid'] === false);

    // =========================================================================
    // 7. INCORRECT DECLARED FILE SIZE
    // =========================================================================
    $badSizePath = $tmpRoot . '/bad_manifest_size.wbma';
    $buildCustomWbma($badSizePath, ['f.txt' => ['REAL_CONTENT']], static function ($m) {
        $m['entries'][0]['size'] = 9999;
        return $m;
    });
    $valBadSize = ArchiveValidator::validate($badSizePath);
    $assert('P03_A07_incorrect_declared_file_size_rejected', $valBadSize['valid'] === false);

    // =========================================================================
    // 8. MALFORMED MANIFEST (MISSING ENTRIES ARRAY)
    // =========================================================================
    $malManifestPath = $tmpRoot . '/malformed_manifest.wbma';
    $buildCustomWbma($malManifestPath, ['f.txt' => ['REAL_CONTENT']], static function ($m) {
        unset($m['entries']);
        return $m;
    });
    $valMal = ArchiveValidator::validate($malManifestPath);
    $assert('P03_A08_malformed_manifest_rejected', $valMal['valid'] === false);

    // =========================================================================
    // 9. DUPLICATE OR CONFLICTING ENTRIES
    // =========================================================================
    $dupPath = $tmpRoot . '/dup_entries.wbma';
    $buildCustomWbma($dupPath, ['Dup.txt' => ['ONE']], static function ($m) {
        $m['entries'][] = ['name' => 'dup.txt', 'size' => 3, 'sha256' => hash('sha256', 'ONE')];
        return $m;
    });
    $valDup = ArchiveValidator::validate($dupPath);
    $assert('P03_A09_duplicate_conflicting_manifest_entries_rejected', $valDup['valid'] === false);

    // =========================================================================
    // 10 & 11. INTERRUPTED ARCHIVE WRITING + RECOVERY FROM VALID CHECKPOINT
    // =========================================================================
    $recPart = $tmpRoot . '/recover.wbma.part';
    WbmArchiveWriter::initializeArchive($recPart);
    $fpRec = fopen($recPart, 'r+b');
    fseek($fpRec, WbmArchiveWriter::HEADER_SIZE);
    $recCkpt = ['archive_offset' => WbmArchiveWriter::HEADER_SIZE, 'last_frame_offset' => 0, 'last_frame_type' => 0, 'last_frame_crc32b' => ''];
    $data1 = 'FIRST_COMMITTED_FILE';
    WbmArchiveWriter::writeStreamStart($fpRec, WbmArchiveWriter::RECORD_FILE_START, 0644, time(), strlen($data1), 1, 'first.txt', $recCkpt);
    WbmArchiveWriter::writeChunk($fpRec, 0, $data1, false, $recCkpt);
    WbmArchiveWriter::writeStreamEnd($fpRec, WbmArchiveWriter::RECORD_FILE_END, 1, strlen($data1), $recCkpt);
    fflush($fpRec);
    // Simulate mid-write crash appending uncommitted torn garbage bytes after committed frame
    fwrite($fpRec, "\x03\x00TORN_UNCOMMITTED_TAIL_BYTES");
    fclose($fpRec);

    $recRes = WbmArchiveWriter::recoverToCheckpoint($recPart, $recCkpt);
    $assert('P03_A10_interrupted_write_tail_detected_and_truncated', ($recRes['status'] ?? '') === 'truncated');

    // Resume from checkpoint: append 2nd file + manifest + footer, then validate
    $fpRes = fopen($recPart, 'r+b');
    fseek($fpRes, $recCkpt['archive_offset']);
    $data2 = 'RESUMED_SECOND_FILE';
    WbmArchiveWriter::writeStreamStart($fpRes, WbmArchiveWriter::RECORD_FILE_START, 0644, time(), strlen($data2), 1, 'second.txt', $recCkpt);
    WbmArchiveWriter::writeChunk($fpRes, 0, $data2, false, $recCkpt);
    WbmArchiveWriter::writeStreamEnd($fpRes, WbmArchiveWriter::RECORD_FILE_END, 1, strlen($data2), $recCkpt);
    $resManifest = json_encode([
        'manifest_version' => '1.0.0',
        'package'          => ['has_database' => false, 'has_files' => true],
        'entries'          => [
            ['name' => 'first.txt', 'size' => strlen($data1), 'sha256' => hash('sha256', $data1)],
            ['name' => 'second.txt', 'size' => strlen($data2), 'sha256' => hash('sha256', $data2)],
        ],
    ]);
    WbmArchiveWriter::writeManifestAndFooter($fpRes, $resManifest, 0, 2, $recCkpt);
    fclose($fpRes);
    $valResumed = ArchiveValidator::validate($recPart);
    $assert('P03_A11_recovery_from_valid_checkpoint_produces_valid_archive', !empty($valResumed['valid']));

    // =========================================================================
    // 12. CORRUPTED OR STALE CHECKPOINT
    // =========================================================================
    $badCkpt1 = $recCkpt;
    $badCkpt1['last_frame_crc32b'] = 'not_hex!';
    $rBad1 = WbmArchiveWriter::recoverToCheckpoint($recPart, $badCkpt1);

    $badCkpt2 = $recCkpt;
    $badCkpt2['last_frame_offset'] = 0; // missing frame metadata when archive_offset > HEADER_SIZE
    $rBad2 = WbmArchiveWriter::recoverToCheckpoint($recPart, $badCkpt2);

    $badCkpt3 = $recCkpt;
    $badCkpt3['archive_offset'] = filesize($recPart) + 500; // stale offset beyond actual file size
    $rBad3 = WbmArchiveWriter::recoverToCheckpoint($recPart, $badCkpt3);

    $assert(
        'P03_A12_corrupted_or_stale_checkpoint_rejected',
        ($rBad1['status'] ?? '') === 'unrecoverable'
        && ($rBad2['status'] ?? '') === 'unrecoverable'
        && ($rBad3['status'] ?? '') === 'unrecoverable'
    );

    // =========================================================================
    // 13 & 14. FAILED FINALIZATION & EXISTING VALID ARCHIVE PRESERVED
    // =========================================================================
    $existingValidArchive = $e2eArchive; // from test 1
    $existingShaBefore = hash_file('sha256', $existingValidArchive);

    // Case A: Missing .wbma.part at finalization must fail cleanly without marking completed
    $failState = [
        'job_id'               => 'p3_fail_fin',
        'token'                => 'tok_fail_' . bin2hex(random_bytes(3)),
        'phase'                => 'validating',
        'status'               => 'in_progress',
        'skip_full_validation' => true,
        'archive_file'         => $existingValidArchive,
        'part_file'            => $tmpRoot . '/nonexistent_part.wbma.part',
        'sql_file'             => null,
        'scan_index_file'      => null,
        'archive_offset'       => 16,
        'dir_count'            => 0,
        'processed_files'      => 0,
        'elapsed_seconds'      => 0.0,
    ];
    $failOut = $engine->executeSlice($failState, 10.0);
    $assert(
        'P03_A13_failed_finalization_marks_failed_never_completed',
        $failOut['status'] === 'failed' && $failOut['phase'] !== 'completed'
    );
    $assert(
        'P03_A14_existing_valid_archive_preserved_after_failed_backup',
        file_exists($existingValidArchive) && hash_file('sha256', $existingValidArchive) === $existingShaBefore
    );

    // Case B: Corrupt .wbma.part fails Phase 5 validation and also preserves existing valid archive
    $failState2 = $failState;
    $failState2['skip_full_validation'] = false;
    $failState2['part_file'] = $corruptPath;
    $failOut2 = $engine->executeSlice($failState2, 10.0);
    $assert(
        'P03_A14b_validation_failure_in_finalization_preserves_existing_archive',
        $failOut2['status'] === 'failed' && hash_file('sha256', $existingValidArchive) === $existingShaBefore
    );

    // =========================================================================
    // 15. LARGE-FILE MULTI-SLICE SHA-256 INTEGRITY & BOUNDED MEMORY
    // =========================================================================
    // Build a 12-chunk (6 MiB) file using WbmArchiveWriter so it spans multiple slices at budget = 0.001s
    $largeChunks = [];
    for ($c = 0; $c < 12; $c++) {
        $largeChunks[] = str_repeat(chr(65 + $c), 524288); // 512 KiB per chunk = 6 MiB total
    }
    $largeValidPath = $tmpRoot . '/large_multislice_valid.wbma';
    $buildCustomWbma($largeValidPath, ['large.bin' => $largeChunks]);

    $memBefore = memory_get_usage(true);
    $lsCur = [];
    $lsSlices = 0;
    do {
        $lsRes = WbmArchiveReader::validateSlice($largeValidPath, $lsCur, 0.0001);
        $lsSlices++;
    } while (empty($lsRes['done']) && $lsSlices < 50);
    $memDelta = memory_get_usage(true) - $memBefore;

    $assert(
        'P03_A15_large_file_spans_multiple_slices_and_passes_sha256',
        $lsSlices >= 2 && !empty($lsRes['done']) && !empty($lsRes['valid'])
    );
    $assert(
        'P03_A16_large_file_multislice_validation_bounded_memory',
        $memDelta < 3145728 // delta < 3 MiB for a 6 MiB file
    );

    // Wrong manifest SHA-256 on multi-slice large file (rolling_sha256 omitted so only sha256 catches it)
    $largeBadShaPath = $tmpRoot . '/large_multislice_badsha.wbma';
    $buildCustomWbma($largeBadShaPath, ['large.bin' => $largeChunks], static function ($m) {
        unset($m['entries'][0]['rolling_sha256']);
        $m['entries'][0]['sha256'] = str_repeat('b', 64);
        return $m;
    });
    $lsBadCur = [];
    $lsBadSlices = 0;
    do {
        $lsBadRes = WbmArchiveReader::validateSlice($largeBadShaPath, $lsBadCur, 0.0001);
        $lsBadSlices++;
    } while (empty($lsBadRes['done']) && $lsBadSlices < 50);
    $assert(
        'P03_A17_large_file_multislice_rejects_wrong_manifest_sha256',
        $lsBadSlices >= 2 && !empty($lsBadRes['done']) && $lsBadRes['valid'] === false
        && stripos(implode(' ', $lsBadRes['errors'] ?? []), 'SHA-256') !== false
    );

    // Corrupted content in a later chunk (chunk #8) across slice boundaries
    $largeCorruptPath = $tmpRoot . '/large_multislice_corrupt.wbma';
    copy($largeValidPath, $largeCorruptPath);
    $rawLarge = file_get_contents($largeCorruptPath);
    $markerPos = strpos($rawLarge, str_repeat(chr(65 + 8), 32));
    $rawLarge[$markerPos + 10] = '!';
    file_put_contents($largeCorruptPath, $rawLarge);
    unset($rawLarge);
    $lsCorCur = [];
    $lsCorSlices = 0;
    do {
        $lsCorRes = WbmArchiveReader::validateSlice($largeCorruptPath, $lsCorCur, 0.0001);
        $lsCorSlices++;
    } while (empty($lsCorRes['done']) && $lsCorSlices < 50);
    $assert(
        'P03_A18_large_file_multislice_rejects_corrupted_later_chunk',
        !empty($lsCorRes['done']) && $lsCorRes['valid'] === false
    );
} catch (\Throwable $e) {
    echo '[ERROR] Uncaught exception: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . PHP_EOL;
    $failed++;
} finally {
    if (!empty($e2eArchive) && file_exists($e2eArchive)) {
        @unlink($e2eArchive);
    }
    $cleanupDir($tmpRoot);
}

echo "SUMMARY: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
