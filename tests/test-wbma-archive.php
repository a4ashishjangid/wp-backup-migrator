<?php
/**
 * WP Backup & Migrator - .wbma Archive Format & Crash Recovery Test Suite
 *
 * Run via: wp eval-file wp-content/plugins/wp-backup-migrator/tests/test-wbma-archive.php
 */

namespace WBM\Tests;

if (!defined('WBM_TESTING')) {
    define('WBM_TESTING', true);
}

use ZipArchive;
use WBM\Archive\ArchiveEngine;
use WBM\Archive\ArchiveState;
use WBM\Archive\ArchiveValidator;
use WBM\Archive\WbmArchiveWriter;
use WBM\Archive\WbmArchiveReader;
use WBM\Installer\InstallerBuilder;
use WBM\Restore\FileRestorer;

class WbmaArchiveTestSuite
{
    private $passed = 0;
    private $failed = 0;
    private $testDir = '';
    private $restoreDir = '';

    public function run()
    {
        echo "========================================================\n";
        echo " WP Backup & Migrator - .wbma Archive Test Suite\n";
        echo "========================================================\n\n";

        $this->setUp();
        try {
            $this->testEmptyFilesAndDirs();
            $this->testMultiChunkRawAndCompressed();
            $this->testCorruptedChunkAndTruncatedFooter();
            $this->testMalformedPathsAndSymlinks();
            $this->testCrashRecoveryTrailingBytesAndCorruptCommit();
            $this->testStandaloneInstallerEmbedsReader();
            $this->testLegacyZipBackwardCompatibility();
            $this->testBoundedStateForSimulated8GbFileAndMultiSliceEquivalence();
        } finally {
            $this->tearDown();
        }

        echo "\n========================================================\n";
        echo sprintf(" Summary: %d Passed, %d Failed\n", $this->passed, $this->failed);
        echo "========================================================\n";

        return $this->failed === 0;
    }

    private function assert($name, $cond, $msg = '')
    {
        if ($cond) {
            $this->passed++;
            echo " [PASS] {$name}\n";
        } else {
            $this->failed++;
            echo " [FAIL] {$name}: {$msg}\n";
        }
    }

    private function setUp()
    {
        $base = str_replace('\\', '/', sys_get_temp_dir() . '/wbm_wbma_t_' . bin2hex(random_bytes(4)));
        $this->testDir = $base . '/src';
        $this->restoreDir = $base . '/dst';
        @mkdir($this->testDir . '/empty_dir', 0755, true);
        @mkdir($this->restoreDir, 0755, true);

        // Empty file
        file_put_contents($this->testDir . '/empty.txt', '');
        // Compressible text
        file_put_contents($this->testDir . '/compressible.txt', str_repeat("WBM compressible text block 0123456789\n", 2000));
        // Multi-chunk (~2.5 MiB) mixed/incompressible file
        $fp = fopen($this->testDir . '/multi_chunk.bin', 'wb');
        fwrite($fp, random_bytes(1048576));
        fwrite($fp, random_bytes(1048576));
        fwrite($fp, random_bytes(524288));
        fclose($fp);
    }

    private function tearDown()
    {
        $base = dirname($this->testDir);
        $this->rrmdir($base);
    }

    private function rrmdir($dir)
    {
        if (!is_dir($dir)) return;
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') continue;
            $p = $dir . '/' . $item;
            if (is_dir($p) && !is_link($p)) $this->rrmdir($p);
            else @unlink($p);
        }
        @rmdir($dir);
    }

    private function testEmptyFilesAndDirs()
    {
        $token = ArchiveState::generateToken();
        $engine = new ArchiveEngine(null, $this->testDir);
        $state = ArchiveState::createInitialState($token, 1, ['include_files' => true, 'include_database' => false]);
        while ($state['status'] !== 'completed' && $state['status'] !== 'failed') {
            $engine->executeSlice($state, 10.0);
        }

        $this->assert('Empty file & empty dir archive completes', $state['status'] === 'completed');
        $cursor = [];
        do {
            $ext = WbmArchiveReader::extractSlice($state['archive_file'], $this->restoreDir . '/t1', $cursor, 10.0);
        } while (!empty($ext['success']) && empty($ext['done']));

        $this->assert('Empty file restored with 0 bytes', file_exists($this->restoreDir . '/t1/empty.txt') && filesize($this->restoreDir . '/t1/empty.txt') === 0);
        $this->assert('Empty directory restored', is_dir($this->restoreDir . '/t1/empty_dir'));
        $this->assert(
            'Multi-chunk 2.5 MiB file SHA-256 matches original',
            hash_file('sha256', $this->restoreDir . '/t1/multi_chunk.bin') === hash_file('sha256', $this->testDir . '/multi_chunk.bin')
        );

        @unlink($state['archive_file']);
    }

    private function testMultiChunkRawAndCompressed()
    {
        $part = sys_get_temp_dir() . '/wbm_raw_comp_' . bin2hex(random_bytes(4)) . '.wbma';
        WbmArchiveWriter::initializeArchive($part);
        $fp = fopen($part, 'r+b');
        fseek($fp, WbmArchiveWriter::HEADER_SIZE);
        $ckpt = ['archive_offset' => WbmArchiveWriter::HEADER_SIZE];

        // 1. Incompressible random data -> should store raw (comp_flag=0)
        WbmArchiveWriter::writeStreamStart($fp, WbmArchiveWriter::RECORD_FILE_START, 0644, time(), 65536, 1, 'rand.bin', $ckpt);
        $posBefore = ftell($fp);
        WbmArchiveWriter::writeChunk($fp, 0, random_bytes(65536), true, $ckpt);
        fseek($fp, $posBefore + 1);
        $flagByte = ord(fread($fp, 1));
        fseek($fp, $ckpt['archive_offset']);
        $this->assert('Incompressible chunk stored raw (comp_flag=0)', $flagByte === 0);
        WbmArchiveWriter::writeStreamEnd($fp, WbmArchiveWriter::RECORD_FILE_END, 1, 65536, $ckpt);

        // 2. Compressible data -> should store deflated (comp_flag=1)
        WbmArchiveWriter::writeStreamStart($fp, WbmArchiveWriter::RECORD_FILE_START, 0644, time(), 65536, 1, 'text.txt', $ckpt);
        $posBefore2 = ftell($fp);
        WbmArchiveWriter::writeChunk($fp, 0, str_repeat('A', 65536), true, $ckpt);
        fseek($fp, $posBefore2 + 1);
        $flagByte2 = ord(fread($fp, 1));
        fseek($fp, $ckpt['archive_offset']);
        $this->assert('Compressible chunk stored deflated (comp_flag=1)', $flagByte2 === 1);
        WbmArchiveWriter::writeStreamEnd($fp, WbmArchiveWriter::RECORD_FILE_END, 1, 65536, $ckpt);

        $manifestJson = wp_json_encode(['manifest_version' => '1.0.0', 'package' => ['has_files' => true], 'entries' => []]);
        WbmArchiveWriter::writeManifestAndFooter($fp, $manifestJson, 0, 2, $ckpt);
        fclose($fp);

        $val = ArchiveValidator::validate($part);
        $this->assert('Mixed raw+compressed .wbma passes full validation', $val['valid'] === true);
        @unlink($part);
    }

    private function testCorruptedChunkAndTruncatedFooter()
    {
        $token = ArchiveState::generateToken();
        $engine = new ArchiveEngine(null, $this->testDir);
        $state = ArchiveState::createInitialState($token, 1, ['include_files' => true, 'include_database' => false]);
        while ($state['status'] !== 'completed' && $state['status'] !== 'failed') {
            $engine->executeSlice($state, 10.0);
        }
        $orig = $state['archive_file'];

        // 1. Truncated archive (missing footer)
        $trunc = $orig . '.trunc';
        copy($orig, $trunc);
        $fp = fopen($trunc, 'r+b');
        ftruncate($fp, filesize($trunc) - 10);
        fclose($fp);
        $valTrunc = ArchiveValidator::validate($trunc);
        $this->assert('Truncated .wbma missing footer is rejected', $valTrunc['valid'] === false);
        @unlink($trunc);

        // 2. Corrupted byte in FIRST committed chunk, MIDDLE committed chunk, and LAST committed chunk
        $chunkOffsets = $this->findChunkPayloadOffsets($orig);
        $this->assert('Archive fixture has >= 3 chunks for first/middle/last corruption tests', count($chunkOffsets) >= 3);
        if (count($chunkOffsets) >= 3) {
            $targets = [
                'first'  => $chunkOffsets[0],
                'middle' => $chunkOffsets[(int) floor(count($chunkOffsets) / 2)],
                'last'   => $chunkOffsets[count($chunkOffsets) - 1],
            ];
            foreach ($targets as $posLabel => $flipPos) {
                $corrupt = $orig . '.' . $posLabel;
                copy($orig, $corrupt);
                $fp = fopen($corrupt, 'r+b');
                fseek($fp, $flipPos);
                $b = fread($fp, 1);
                fseek($fp, $flipPos);
                fwrite($fp, chr(ord($b) ^ 0xFF));
                fclose($fp);
                $valCorrupt = ArchiveValidator::validate($corrupt);
                $this->assert("Corruption in {$posLabel} committed chunk rejected by ArchiveValidator", $valCorrupt['valid'] === false);
                @unlink($corrupt);
            }
        }

        // 3. File-level SHA-256 mismatch during extraction
        $manifest = WbmArchiveReader::readManifest($orig);
        $badHashes = ['compressible.txt' => str_repeat('0', 64)];
        $extCursor = [];
        $extRes = WbmArchiveReader::extractSlice($orig, $this->restoreDir . '/bad_sha', $extCursor, 10.0, ['manifest_hashes' => $badHashes]);
        $this->assert('File-level SHA-256 mismatch rejected during extraction', empty($extRes['success']));

        // 4. Multi-chunk rolling SHA-256 mismatch during extraction
        $badRolling = ['multi_chunk.bin' => str_repeat('f', 64)];
        $extCursor2 = [];
        $extRes2 = WbmArchiveReader::extractSlice($orig, $this->restoreDir . '/bad_rolling', $extCursor2, 10.0, ['manifest_rolling' => $badRolling]);
        $this->assert('Multi-chunk rolling SHA-256 mismatch rejected during extraction', empty($extRes2['success']));

        @unlink($orig);
    }

    private function findChunkPayloadOffsets($path)
    {
        $meta = WbmArchiveReader::readHeaderAndFooter($path);
        $offsets = [];
        $fp = fopen($path, 'rb');
        fseek($fp, WbmArchiveWriter::HEADER_SIZE);
        while (ftell($fp) < $meta['manifest_offset']) {
            $t = ord(fread($fp, 1));
            if ($t === WbmArchiveWriter::RECORD_DIR) {
                $u = unpack('Vmode/Pmtime/vpath_len', fread($fp, 14));
                fseek($fp, (int) $u['path_len'], SEEK_CUR);
            } elseif ($t === WbmArchiveWriter::RECORD_FILE_START) {
                $u = unpack('Vmode/Pmtime/Pfile_size/Vexpected_chunks/vpath_len', fread($fp, 26));
                fseek($fp, (int) $u['path_len'], SEEK_CUR);
            } elseif ($t === WbmArchiveWriter::RECORD_CHUNK) {
                $u = unpack('Ccomp_flag/Vchunk_index/Vorig_len/Vcomp_len/a4crc', fread($fp, 17));
                $offsets[] = ftell($fp) + 4;
                fseek($fp, (int) $u['comp_len'], SEEK_CUR);
            } elseif ($t === WbmArchiveWriter::RECORD_FILE_END || $t === WbmArchiveWriter::RECORD_DB_END || $t === WbmArchiveWriter::RECORD_DB_START) {
                fseek($fp, 12, SEEK_CUR);
            } else {
                break;
            }
        }
        fclose($fp);
        return $offsets;
    }

    private function testMalformedPathsAndSymlinks()
    {
        $this->assert('Path traversal ../ rejected', WbmArchiveReader::isSafeRelativePath('../wp-config.php') === false);
        $this->assert('Absolute path /etc/passwd rejected', WbmArchiveReader::isSafeRelativePath('/etc/passwd') === false);
        $this->assert('Windows drive C:\\ rejected', WbmArchiveReader::isSafeRelativePath('C:\\test.txt') === false);
        $this->assert('Null byte path rejected', WbmArchiveReader::isSafeRelativePath("a\0b.txt") === false);
        $this->assert('Normal relative path accepted', WbmArchiveReader::isSafeRelativePath('wp-content/uploads/a.jpg') === true);
    }

    private function testCrashRecoveryTrailingBytesAndCorruptCommit()
    {
        $part = sys_get_temp_dir() . '/wbm_ckpt_' . bin2hex(random_bytes(4)) . '.wbma.part';
        $init = WbmArchiveWriter::initializeArchive($part);
        $ckpt = [
            'archive_offset'    => $init['offset'],
            'last_frame_offset' => 0,
            'last_frame_type'   => 0,
            'last_frame_crc32b' => '',
        ];

        $fp = fopen($part, 'r+b');
        fseek($fp, $ckpt['archive_offset']);
        WbmArchiveWriter::writeDirRecord($fp, 'wp-content', 0755, time(), $ckpt);
        fflush($fp);
        // Simulate partial/uncommitted trailing bytes written before crash
        fwrite($fp, 'PARTIAL_UNCOMMITTED_CRASH_GARBAGE');
        fclose($fp);

        $rec = WbmArchiveWriter::recoverToCheckpoint($part, $ckpt);
        clearstatcache(true, $part);
        $this->assert('Uncommitted trailing bytes truncated back to checkpoint', $rec['status'] === 'truncated' && filesize($part) === $ckpt['archive_offset']);

        // Valid archive recovery: append valid file stream after truncation & validate
        $fp = fopen($part, 'r+b');
        fseek($fp, $ckpt['archive_offset']);
        WbmArchiveWriter::writeStreamStart($fp, WbmArchiveWriter::RECORD_FILE_START, 0644, time(), 5, 1, 'ok.txt', $ckpt);
        WbmArchiveWriter::writeChunk($fp, 0, 'hello', true, $ckpt);
        WbmArchiveWriter::writeStreamEnd($fp, WbmArchiveWriter::RECORD_FILE_END, 1, 5, $ckpt);
        $manifestJson = wp_json_encode(['manifest_version' => '1.0.0', 'package' => ['has_files' => true], 'entries' => []]);
        WbmArchiveWriter::writeManifestAndFooter($fp, $manifestJson, 1, 1, $ckpt);
        fclose($fp);
        $valRecovered = ArchiveValidator::validate($part);
        $this->assert('Recovered archive completes and passes full validation', $valRecovered['valid'] === true);

        // Simulate committed data corruption on disk (OS power loss / bit flip in last committed frame)
        $fp = fopen($part, 'r+b');
        fseek($fp, $ckpt['last_frame_offset'] + 2);
        fwrite($fp, "\xFF\xFF");
        fclose($fp);

        $recBad = WbmArchiveWriter::recoverToCheckpoint($part, $ckpt);
        $this->assert('Corrupted committed frame detected as unrecoverable', $recBad['status'] === 'unrecoverable');
        @unlink($part);
    }

    private function testStandaloneInstallerEmbedsReader()
    {
        $res = InstallerBuilder::generateInstaller(['package_id' => '0123456789abcdef0123456789abcdef']);
        $tmpInst = sys_get_temp_dir() . '/wbm_inst_check_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($tmpInst, $res['content']);
        $out = [];
        $code = 0;
        exec('php -l ' . escapeshellarg($tmpInst) . ' 2>&1', $out, $code);
        @unlink($tmpInst);

        $this->assert('Generated standalone installer embeds WbmArchiveReader', strpos($res['content'], 'class WbmArchiveReader') !== false);
        $this->assert('Generated standalone installer passes php -l', $code === 0, implode(' ', $out));
    }

    private function testLegacyZipBackwardCompatibility()
    {
        $zipPath = sys_get_temp_dir() . '/wbm_legacy_compat_' . bin2hex(random_bytes(4)) . '.zip';
        $z = new ZipArchive();
        $z->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $z->addFromString('hello.txt', 'legacy zip ok');
        $manifest = [
            'manifest_version' => '1.0.0',
            'package'          => ['has_database' => false, 'has_files' => true],
            'entries'          => [
                ['name' => 'hello.txt', 'size' => 13, 'sha256' => hash('sha256', 'legacy zip ok')],
            ],
        ];
        $z->addFromString('manifest.json', wp_json_encode($manifest));
        $z->close();

        $val = ArchiveValidator::validate($zipPath);
        $this->assert('Legacy .zip archive still validates cleanly', $val['valid'] === true);

        $cursor = [];
        $ext = FileRestorer::extractSlice($zipPath, 'wbma_zip_compat_' . bin2hex(random_bytes(3)), $cursor, $manifest, 10.0);
        $this->assert('FileRestorer extracts legacy .zip archive cleanly', !empty($ext['success']) && !empty($ext['done']));
        @unlink($zipPath);
    }

    private function testBoundedStateForSimulated8GbFileAndMultiSliceEquivalence()
    {
        // 1. Simulated 8 GB individual file (8,192 x 1 MiB chunk updates): stage_state must remain O(1) bounded
        $simState = ArchiveState::createInitialState(ArchiveState::generateToken(), 1);
        $chain = hash('sha256', '');
        $sampleChunkDigest = hash('sha256', '1MiB-simulated-chunk', true);
        for ($c = 0; $c < 8192; $c++) {
            $chain = hash('sha256', hex2bin($chain) . $sampleChunkDigest);
        }
        $simState['current_rolling_sha256'] = $chain;
        $simState['current_file_offset'] = 8589934592; // 8 GiB
        $simState['current_chunk_index'] = 8192;
        $serializedLen = strlen(wp_json_encode($simState));
        $this->assert(
            'Stage state stays bounded (< 4 KB) for simulated 8 GB individual file',
            strlen($simState['current_rolling_sha256']) === 64 && $serializedLen < 4096,
            "Serialized state len={$serializedLen}"
        );

        // 2. Multi-slice vs single-slice equivalence + restore verification
        $tSeq = ArchiveState::generateToken();
        $engSeq = new ArchiveEngine(null, $this->testDir);
        $sSeq = ArchiveState::createInitialState($tSeq, 1, ['include_files' => true, 'include_database' => false]);
        while ($sSeq['status'] !== 'completed' && $sSeq['status'] !== 'failed') {
            $engSeq->executeSlice($sSeq, 20.0);
        }

        $tMulti = ArchiveState::generateToken();
        $engMulti = new ArchiveEngine(null, $this->testDir);
        $sMulti = ArchiveState::createInitialState($tMulti, 1, ['include_files' => true, 'include_database' => false]);
        $sliceCount = 0;
        while ($sMulti['status'] !== 'completed' && $sMulti['status'] !== 'failed' && $sliceCount < 100) {
            $engMulti->executeSlice($sMulti, 0.01);
            $sliceCount++;
        }

        $mSeq = WbmArchiveReader::readManifest($sSeq['archive_file']);
        $mMulti = WbmArchiveReader::readManifest($sMulti['archive_file']);

        $rollingSeq = '';
        foreach ($mSeq['entries'] as $e) {
            if ($e['name'] === 'multi_chunk.bin') $rollingSeq = $e['rolling_sha256'] ?? '';
        }
        $rollingMulti = '';
        foreach ($mMulti['entries'] as $e) {
            if ($e['name'] === 'multi_chunk.bin') $rollingMulti = $e['rolling_sha256'] ?? '';
        }

        $this->assert(
            'Multi-slice and single-slice produce identical rolling_sha256',
            $rollingSeq !== '' && $rollingSeq === $rollingMulti,
            "seq={$rollingSeq}, multi={$rollingMulti}"
        );

        // Extract with full manifest_rolling verification
        $allRolling = [];
        foreach ($mMulti['entries'] as $e) {
            $allRolling[$e['name']] = $e['rolling_sha256'] ?? '';
        }
        $extCursor = [];
        do {
            $ext = WbmArchiveReader::extractSlice($sMulti['archive_file'], $this->restoreDir . '/multi_rolling', $extCursor, 10.0, [
                'manifest_rolling' => $allRolling,
            ]);
        } while (!empty($ext['success']) && empty($ext['done']));
        $this->assert('Restored multi-slice file passes rolling_sha256 verification', !empty($ext['done']) && !empty($ext['success']), $ext['error'] ?? '');

        @unlink($sSeq['archive_file']);
        @unlink($sMulti['archive_file']);
    }
}

$suite = new WbmaArchiveTestSuite();
$ok = $suite->run();
if (!$ok) {
    exit(1);
}
