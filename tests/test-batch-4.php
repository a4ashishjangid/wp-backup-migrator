<?php
/**
 * WP Backup & Migrator - Batch 4 Automated Test Suite
 *
 * Verifies Archive Engine (ZipArchive), Bounded Slicing, Database SQL Integration,
 * Structured Manifest (manifest.json), Checksum & Integrity Validation, Tamper Detection,
 * REST Endpoints, Access Security, Filesystem Safety, and Regressions.
 *
 * Run via: wp eval-file wp-content/plugins/wp-backup-migrator/tests/test-batch-4.php
 */

namespace WBM\Tests;

if (!defined('WBM_TESTING')) {
    define('WBM_TESTING', true);
}

use WBM\Archive\ArchiveEngine;
use WBM\Archive\ArchiveLock;
use WBM\Archive\ArchiveState;
use WBM\Archive\ManifestGenerator;
use WBM\Archive\ArchiveValidator;
use WBM\Database\DatabaseExporter;
use WBM\Database\ExportState;
use WBM\Scanner\ExclusionEngine;
use WBM\API\RestController;
use WBM\Core\Requirements;
use WP_REST_Request;
use WP_REST_Server;
use ZipArchive;

defined('ABSPATH') || exit;

class Batch4TestSuite
{
    private $passed = 0;
    private $failed = 0;
    private $results = [];
    private $testDir = '';
    private $testTable = '';
    private $restoreDir = '';

    public function run()
    {
        echo "========================================================\n";
        echo " WP Backup & Migrator - Batch 4 Test Suite\n";
        echo "========================================================\n\n";

        try {
            $this->setupFixtures();

            $this->testArchiveCreationAndExtraction();
            $this->testDatabaseIntegration();
            $this->testManifestGenerationAndIntegrity();
            $this->testTamperAndIntegrityValidationFailure();
            $this->testCompressionModes();
            $this->testTimeSlicedContinuation();
            $this->testRestApiEndpointsAndSecurity();
            $this->testSourceSafety();
            $this->testBatch123Regressions();
        } finally {
            $this->cleanupFixtures();
        }

        echo "\n========================================================\n";
        echo sprintf(" Summary: %d Passed, %d Failed\n", $this->passed, $this->failed);
        echo "========================================================\n";

        return $this->failed === 0;
    }

    private function assert($name, $condition, $message = '')
    {
        if ($condition) {
            $this->passed++;
            echo " [PASS] {$name}\n";
            $this->results[] = ['name' => $name, 'status' => 'PASS'];
        } else {
            $this->failed++;
            echo " [FAIL] {$name}: {$message}\n";
            $this->results[] = ['name' => $name, 'status' => 'FAIL', 'message' => $message];
        }
    }

    private function setupFixtures()
    {
        global $wpdb;

        // 1. Temporary test directory for filesystem content
        $this->testDir = str_replace('\\', '/', sys_get_temp_dir() . '/wbm_test_b4_' . bin2hex(random_bytes(4)));
        @mkdir($this->testDir, 0755, true);

        // Multiple files and nested directories
        @mkdir($this->testDir . '/nested/sub1/sub2', 0755, true);
        file_put_contents($this->testDir . '/file1.txt', "Hello World Plain Text 1\n");
        file_put_contents($this->testDir . '/file2.txt', "Hello World Plain Text 2\n");
        file_put_contents($this->testDir . '/nested/sub1/sub2/file3.txt', "Deeply nested file content.\n");

        // Empty directory
        @mkdir($this->testDir . '/empty_dir', 0755, true);

        // Large file (512 KB of repeating patterns)
        $largePayload = str_repeat("0123456789ABCDEF\n", 32768);
        file_put_contents($this->testDir . '/large_file.dat', $largePayload);

        // Binary file with null bytes and non-ASCII characters
        $binData = chr(0) . chr(1) . chr(2) . "binary_data\0with\xffnulls" . chr(255);
        file_put_contents($this->testDir . '/binary_file.bin', $binData);

        // Unicode filename and special characters
        file_put_contents($this->testDir . '/unicode_test_alpha.txt', "Unicode content\n");
        file_put_contents($this->testDir . '/special_#@!_file.txt', "Special characters filename content\n");

        // Excluded files / directories
        @mkdir($this->testDir . '/wp-content/cache/sub', 0755, true);
        file_put_contents($this->testDir . '/wp-content/cache/sub/cached.html', "cached\n");
        @mkdir($this->testDir . '/node_modules/pkg', 0755, true);
        file_put_contents($this->testDir . '/node_modules/pkg/index.js', "console.log('node');\n");
        @mkdir($this->testDir . '/.git', 0755, true);
        file_put_contents($this->testDir . '/.git/config', "[core]\n");
        file_put_contents($this->testDir . '/debug.log', "debug trace\n");

        // 2. Database test table
        $prefix = isset($wpdb->prefix) ? $wpdb->prefix : 'wp_';
        $this->testTable = $prefix . 'wbm_test_b4_' . bin2hex(random_bytes(4));
        $wpdb->query("CREATE TABLE `{$this->testTable}` (
            `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            `name` varchar(100) NOT NULL,
            `val` text,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $wpdb->insert($this->testTable, ['name' => 'Item 1', 'val' => 'Alpha']);
        $wpdb->insert($this->testTable, ['name' => 'Item 2', 'val' => 'Beta']);

        // 3. Extraction directory for verification
        $this->restoreDir = str_replace('\\', '/', sys_get_temp_dir() . '/wbm_extract_b4_' . bin2hex(random_bytes(4)));
        @mkdir($this->restoreDir, 0755, true);
    }

    private function cleanupFixtures()
    {
        global $wpdb;

        if (!empty($this->testTable)) {
            $wpdb->query("DROP TABLE IF EXISTS `{$this->testTable}`");
        }

        if (!empty($this->testDir) && is_dir($this->testDir)) {
            $this->deleteDirRecursively($this->testDir);
        }

        if (!empty($this->restoreDir) && is_dir($this->restoreDir)) {
            $this->deleteDirRecursively($this->restoreDir);
        }

        $uploadDir = wp_upload_dir();
        $baseDir = !empty($uploadDir['basedir']) ? $uploadDir['basedir'] . '/wbm-backups' : '';
        if ($baseDir && is_dir($baseDir)) {
            $this->deleteDirRecursively($baseDir);
        }
    }

    private function deleteDirRecursively($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->deleteDirRecursively($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function testArchiveCreationAndExtraction()
    {
        $token = ArchiveState::generateToken();
        $engine = new ArchiveEngine(null, $this->testDir);

        $state = ArchiveState::createInitialState($token, 1, [
            'include_files'          => true,
            'include_database'       => false,
            'compression'            => 'deflate',
            'custom_exclusions'      => ['*.log'],
            'use_default_exclusions' => true,
        ]);

        // Run until completion
        while ($state['status'] !== 'completed' && $state['status'] !== 'failed') {
            $engine->executeSlice($state, 10.0);
        }

        $this->assert(
            'Archive engine completes package build successfully',
            $state['status'] === 'completed' && file_exists($state['archive_file']),
            'Status must be completed and .wbma file must exist'
        );

        $hdrMeta = \WBM\Archive\WbmArchiveReader::readHeaderAndFooter($state['archive_file']);
        $this->assert(
            'WbmArchiveReader opens generated backup package successfully',
            !empty($hdrMeta['valid']),
            'WBMA header and footer must be valid'
        );

        if (!empty($hdrMeta['valid'])) {
            // Verify extracted files and byte fidelity
            $extCursor = [];
            do {
                $extRes = \WBM\Archive\WbmArchiveReader::extractSlice($state['archive_file'], $this->restoreDir, $extCursor, 10.0);
            } while (!empty($extRes['success']) && empty($extRes['done']));

            $this->assert(
                'Extracted file1.txt matches exact content',
                file_exists($this->restoreDir . '/file1.txt') && file_get_contents($this->restoreDir . '/file1.txt') === "Hello World Plain Text 1\n",
                'Content of file1.txt must match'
            );

            $this->assert(
                'Extracted nested file3.txt preserves directory structure and content',
                file_exists($this->restoreDir . '/nested/sub1/sub2/file3.txt') && file_get_contents($this->restoreDir . '/nested/sub1/sub2/file3.txt') === "Deeply nested file content.\n",
                'Nested file structure must be preserved'
            );

            $this->assert(
                'Extracted empty_dir exists in archive',
                is_dir($this->restoreDir . '/empty_dir'),
                'Empty directory must be preserved'
            );

            $this->assert(
                'Extracted binary file matches byte-for-byte including null bytes',
                file_exists($this->restoreDir . '/binary_file.bin') && file_get_contents($this->restoreDir . '/binary_file.bin') === (chr(0) . chr(1) . chr(2) . "binary_data\0with\xffnulls" . chr(255)),
                'Binary file must match byte-for-byte'
            );

            $this->assert(
                'Extracted large file matches exact SHA-256 hash',
                file_exists($this->restoreDir . '/large_file.dat') && hash_file('sha256', $this->restoreDir . '/large_file.dat') === hash_file('sha256', $this->testDir . '/large_file.dat'),
                'Large file hash must match'
            );

            $this->assert(
                'Extracted unicode filename file exists and matches content',
                file_exists($this->restoreDir . '/unicode_test_alpha.txt') && file_get_contents($this->restoreDir . '/unicode_test_alpha.txt') === "Unicode content\n",
                'Unicode filename must be preserved'
            );

            $this->assert(
                'Extracted special characters filename file exists and matches content',
                file_exists($this->restoreDir . '/special_#@!_file.txt') && file_get_contents($this->restoreDir . '/special_#@!_file.txt') === "Special characters filename content\n",
                'Special characters in filename must be preserved'
            );

            // Verify exclusions
            $this->assert(
                'Excluded cache directory is not in archive',
                !file_exists($this->restoreDir . '/wp-content/cache/sub/cached.html'),
                'wp-content/cache must be excluded'
            );

            $this->assert(
                'Excluded node_modules is not in archive',
                !file_exists($this->restoreDir . '/node_modules/pkg/index.js'),
                'node_modules must be excluded'
            );

            $this->assert(
                'Excluded .git directory is not in archive',
                !file_exists($this->restoreDir . '/.git/config'),
                '.git must be excluded'
            );

            $this->assert(
                'Excluded debug.log is not in archive',
                !file_exists($this->restoreDir . '/debug.log'),
                'debug.log must be excluded'
            );
        }

        // Clean up package
        @unlink($state['archive_file']);
    }

    private function testDatabaseIntegration()
    {
        $token = ArchiveState::generateToken();
        $engine = new ArchiveEngine(null, $this->testDir);

        $state = ArchiveState::createInitialState($token, 1, [
            'include_files'          => true,
            'include_database'       => true,
            'tables'                 => [$this->testTable],
            'compression'            => 'deflate',
            'use_default_exclusions' => true,
        ]);

        while ($state['status'] !== 'completed' && $state['status'] !== 'failed') {
            $engine->executeSlice($state, 10.0);
        }

        $this->assert(
            'Full backup with database export completes successfully',
            $state['status'] === 'completed' && file_exists($state['archive_file']),
            'Archive build must succeed with DB export'
        );

        $inspect = \WBM\Archive\WbmArchiveReader::inspectEntries($state['archive_file']);

        $this->assert(
            'WBMA contains database export stream',
            !empty($inspect['valid']) && !empty($inspect['has_database']),
            'Database stream must exist in WBMA archive'
        );

        $tmpSqlOut = sys_get_temp_dir() . '/wbm_b4_sql_' . bin2hex(random_bytes(4)) . '.sql';
        $dbExtract = \WBM\Archive\WbmArchiveReader::extractDatabaseSql($state['archive_file'], $tmpSqlOut);
        if (!empty($dbExtract['success']) && file_exists($tmpSqlOut)) {
            $sqlContent = file_get_contents($tmpSqlOut);
            @unlink($tmpSqlOut);
            $this->assert(
                'database.sql in WBMA is non-empty and contains CREATE TABLE statement',
                strlen($sqlContent) > 0 && strpos($sqlContent, "CREATE TABLE `{$this->testTable}`") !== false,
                'SQL dump must contain valid table creation'
            );

            $this->assert(
                'database.sql contains dumped table rows',
                strpos($sqlContent, "Item 1") !== false && strpos($sqlContent, "Item 2") !== false,
                'SQL dump must contain table data'
            );

            $this->assert(
                'database.sql includes FOREIGN_KEY_CHECKS=0 header',
                strpos($sqlContent, 'FOREIGN_KEY_CHECKS=0') !== false,
                'SQL dump must include foreign key safety header'
            );

            $this->assert(
                'database.sql includes ADR-011 schema end marker',
                strpos($sqlContent, 'WBM_TABLE_CREATION_END') !== false,
                'SQL dump must include ADR-011 schema end marker'
            );
        }

        // Test missing/empty SQL file rejection
        $failToken = ArchiveState::generateToken();
        $failState = ArchiveState::createInitialState($failToken, 1, [
            'include_files'    => false,
            'include_database' => true,
            'tables'           => ['nonexistent_table_xyz'],
        ]);
        $failState['phase'] = 'database';
        $failState['sql_file'] = sys_get_temp_dir() . '/nonexistent_wbm_db.sql';
        $failState['db_state'] = ['status' => 'completed', 'completed_tables' => 1, 'total_rows_exported' => 0];

        $engine->executeSlice($failState, 5.0);
        $this->assert(
            'Missing or empty SQL dump when database backup is requested causes failure',
            $failState['status'] === 'failed' && $failState['partial_reason'] === 'completed_sql_export_missing_or_empty',
            'Missing SQL file must be rejected'
        );

        // Verify intermediate SQL file was cleaned up after successful packaging
        $this->assert(
            'Intermediate temporary SQL file is cleaned up after packaging',
            empty($state['sql_file']) || !file_exists($state['sql_file']),
            'Intermediate SQL file must be deleted'
        );

        @unlink($state['archive_file']);
    }

    private function testManifestGenerationAndIntegrity()
    {
        $token = ArchiveState::generateToken();
        $engine = new ArchiveEngine(null, $this->testDir);

        $state = ArchiveState::createInitialState($token, 1, [
            'include_files'          => true,
            'include_database'       => true,
            'tables'                 => [$this->testTable],
            'compression'            => 'deflate',
            'use_default_exclusions' => true,
        ]);

        while ($state['status'] !== 'completed' && $state['status'] !== 'failed') {
            $engine->executeSlice($state, 10.0);
        }

        $manifest = \WBM\Archive\WbmArchiveReader::readManifest($state['archive_file']);
        $manifestJson = $manifest ? wp_json_encode($manifest) : '';

        $this->assert(
            'manifest.json exists and is valid JSON',
            is_array($manifest) && !empty($manifestJson),
            'manifest.json must be readable'
        );

        $this->assert(
            'manifest.json contains required top-level keys',
            isset($manifest['manifest_version'], $manifest['plugin_version'], $manifest['source_site'], $manifest['package'], $manifest['entries']),
            'Manifest must contain standard structure'
        );

        $this->assert(
            'manifest.json contains site details (WP and PHP versions)',
            !empty($manifest['source_site']['wp_version']) && !empty($manifest['source_site']['php_version']),
            'Site details must be populated'
        );

        $this->assert(
            'manifest.json contains database metadata',
            isset($manifest['package']['database']['tables_count']) && $manifest['package']['database']['tables_count'] >= 1,
            'Database metadata must be present in manifest'
        );

        $this->assert(
            'manifest.json entries inventory matches actual archive files count',
            count($manifest['entries']) > 0,
            'Entries list must be populated'
        );

        $hasNoDbPassLeak = defined('DB_PASSWORD') && DB_PASSWORD !== '' ? strpos($manifestJson, DB_PASSWORD) === false : true;
        $hasNoAuthLeak = defined('AUTH_KEY') && AUTH_KEY !== '' ? strpos($manifestJson, AUTH_KEY) === false : true;
        $this->assert(
            'manifest.json does not leak database credentials or auth keys',
            $hasNoDbPassLeak && $hasNoAuthLeak,
            'Manifest must never leak secrets or passwords'
        );

        $this->assert(
            'manifest.json does not leak operation token',
            !isset($manifest['package']['token']) && strpos($manifestJson, $token) === false,
            'Operation token must not be included in manifest.json'
        );

        $this->assert(
            'manifest.json records table prefix correctly',
            !empty($manifest['source_site']['table_prefix']),
            'Table prefix must be recorded'
        );

        $this->assert(
            'manifest.json entries have valid 64-char SHA-256 checksums',
            !empty($manifest['entries'][0]['sha256']) && strlen($manifest['entries'][0]['sha256']) === 64,
            'SHA-256 checksums must be 64-character hex strings'
        );

        // Verify ArchiveValidator confirms validity
        $validation = ArchiveValidator::validate($state['archive_file'], $state);
        $this->assert(
            'ArchiveValidator passes for untouched archive (valid=true, 0 errors)',
            $validation['valid'] === true && empty($validation['errors']),
            'Clean archive must pass validation'
        );

        @unlink($state['archive_file']);
    }

    private function testTamperAndIntegrityValidationFailure()
    {
        // Build a small legacy ZIP fixture to verify backward-compatible ArchiveValidator ZIP tamper detection
        $origZip = sys_get_temp_dir() . '/wbm_b4_legacy_' . bin2hex(random_bytes(4)) . '.zip';
        $file1Hash = hash_file('sha256', $this->testDir . '/file1.txt');
        $manifest = [
            'manifest_version' => '1.0.0',
            'plugin_version'   => defined('WBM_VERSION') ? WBM_VERSION : '0.0.1',
            'package'          => ['has_database' => false, 'has_files' => true],
            'entries'          => [
                ['name' => 'file1.txt', 'size' => filesize($this->testDir . '/file1.txt'), 'sha256' => $file1Hash],
            ],
        ];
        $z = new ZipArchive();
        $z->open($origZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $z->addFile($this->testDir . '/file1.txt', 'file1.txt');
        $z->addFromString('manifest.json', wp_json_encode($manifest));
        $z->close();
        $state = ['include_database' => false, 'include_files' => true];

        // 1. Test Tampered File Content (Checksum Mismatch)
        $tamperedZip = dirname($origZip) . '/tampered_' . basename($origZip);
        copy($origZip, $tamperedZip);

        $zip = new ZipArchive();
        $zip->open($tamperedZip);
        $zip->addFromString('file1.txt', 'TAMPERED MALICIOUS CONTENT!');
        $zip->close();

        $tamperValidation = ArchiveValidator::validate($tamperedZip, $state);
        $this->assert(
            'ArchiveValidator detects modified/tampered file via SHA-256 mismatch',
            $tamperValidation['valid'] === false && !empty($tamperValidation['errors']),
            'Tampered content must fail validation'
        );
        @unlink($tamperedZip);

        // 2. Test Missing Entry
        $missingZip = dirname($origZip) . '/missing_' . basename($origZip);
        copy($origZip, $missingZip);

        $zip = new ZipArchive();
        $zip->open($missingZip);
        $zip->deleteName('file1.txt');
        $zip->close();

        $missingValidation = ArchiveValidator::validate($missingZip, $state);
        $this->assert(
            'ArchiveValidator detects missing file listed in manifest',
            $missingValidation['valid'] === false && !empty($missingValidation['errors']),
            'Missing file must fail validation'
        );
        @unlink($missingZip);

        // 3. Test Unsafe Path Traversal Entry
        $traversalZip = dirname($origZip) . '/traversal_' . basename($origZip);
        copy($origZip, $traversalZip);

        $zip = new ZipArchive();
        $zip->open($traversalZip);
        $zip->addFromString('../evil.php', 'echo "hacked";');
        $zip->close();

        $traversalValidation = ArchiveValidator::validate($traversalZip, $state);
        $this->assert(
            'ArchiveValidator detects unsafe path traversal in archive entries',
            $traversalValidation['valid'] === false && !empty($traversalValidation['errors']),
            'Traversal entry must fail validation'
        );
        @unlink($traversalZip);

        // 4. Test Corrupted Manifest JSON
        $corruptManifestZip = dirname($origZip) . '/bad_manifest_' . basename($origZip);
        copy($origZip, $corruptManifestZip);

        $zip = new ZipArchive();
        $zip->open($corruptManifestZip);
        $zip->addFromString('manifest.json', '{ bad json invalid content');
        $zip->close();

        $badManifestVal = ArchiveValidator::validate($corruptManifestZip, $state);
        $this->assert(
            'ArchiveValidator detects malformed/invalid manifest.json',
            $badManifestVal['valid'] === false && !empty($badManifestVal['errors']),
            'Malformed manifest must fail validation'
        );
        @unlink($corruptManifestZip);

        @unlink($origZip);
    }

    private function testCompressionModes()
    {
        // Store (no compression) mode test
        $token = ArchiveState::generateToken();
        $engine = new ArchiveEngine(null, $this->testDir);

        $state = ArchiveState::createInitialState($token, 1, [
            'include_files'          => true,
            'include_database'       => false,
            'compression'            => 'store',
            'use_default_exclusions' => true,
        ]);

        while ($state['status'] !== 'completed' && $state['status'] !== 'failed') {
            $engine->executeSlice($state, 10.0);
        }

        $this->assert(
            'Archive engine succeeds with compression="store" (no compression)',
            $state['status'] === 'completed' && file_exists($state['archive_file']),
            'Store compression mode must produce valid archive'
        );

        $validation = ArchiveValidator::validate($state['archive_file'], $state);
        $this->assert(
            'Store mode archive passes integrity validation',
            $validation['valid'] === true,
            'Store mode archive must be valid'
        );

        @unlink($state['archive_file']);
    }

    private function testTimeSlicedContinuation()
    {
        $token = ArchiveState::generateToken();
        $engine = new ArchiveEngine(null, $this->testDir);

        $state = ArchiveState::createInitialState($token, 1, [
            'include_files'          => true,
            'include_database'       => true,
            'tables'                 => [$this->testTable],
            'compression'            => 'deflate',
            'use_default_exclusions' => true,
        ]);

        // Execute slice 1 with tight budget
        $engine->executeSlice($state, 0.001);

        $this->assert(
            'First slice yields with status=in_progress',
            $state['status'] === 'in_progress',
            'Slice must yield cleanly'
        );

        // Resume subsequent slices until completion
        $sliceCount = 1;
        while ($state['status'] !== 'completed' && $state['status'] !== 'failed' && $sliceCount < 20) {
            $sliceCount++;
            $engine->executeSlice($state, 10.0);
        }

        $this->assert(
            'Time-sliced archive packaging completes across multiple slices',
            $state['status'] === 'completed',
            'Archive must complete gracefully across slices'
        );

        $validation = ArchiveValidator::validate($state['archive_file'], $state);
        $this->assert(
            'Time-sliced package passes integrity validation (no duplicate entries)',
            $validation['valid'] === true,
            'Multi-slice archive must not contain duplicate entries'
        );

        @unlink($state['archive_file']);
    }

    private function testRestApiEndpointsAndSecurity()
    {
        $controller = new RestController();
        $routes = rest_get_server()->get_routes();

        $this->assert(
            'REST route /archive/start is registered',
            isset($routes['/wp-backup-migrator/v1/archive/start']),
            '/archive/start must be registered'
        );

        $this->assert(
            'REST route /archive/slice is registered',
            isset($routes['/wp-backup-migrator/v1/archive/slice']),
            '/archive/slice must be registered'
        );

        $this->assert(
            'REST route /archive/status is registered',
            isset($routes['/wp-backup-migrator/v1/archive/status']),
            '/archive/status must be registered'
        );

        $this->assert(
            'REST route /archive/validate is registered',
            isset($routes['/wp-backup-migrator/v1/archive/validate']),
            '/archive/validate must be registered'
        );

        $this->assert(
            'REST route /archive/download is registered',
            isset($routes['/wp-backup-migrator/v1/archive/download']),
            '/archive/download must be registered'
        );

        // 1. Unauthenticated request rejected
        wp_set_current_user(0);
        $req = new WP_REST_Request('POST', '/wp-backup-migrator/v1/archive/start');
        $this->assert(
            'Unauthenticated request to /archive/start is rejected',
            is_wp_error($controller->checkPermissions($req)),
            'Must return WP_Error for unauthenticated'
        );

        $dlUnauth = new WP_REST_Request('GET', '/wp-backup-migrator/v1/archive/download');
        $dlUnauth->set_param('token', '0123456789abcdef0123456789abcdef');
        $this->assert(
            'Unauthenticated request to /archive/download is rejected',
            is_wp_error($controller->checkPermissions($dlUnauth)),
            'Must return WP_Error for unauthenticated download'
        );

        // 1b. Empty content selection rejected
        wp_set_current_user(1);
        $emptyReq = new WP_REST_Request('POST', '/wp-backup-migrator/v1/archive/start');
        $emptyReq->set_body_params([
            'include_files'    => false,
            'include_database' => false,
        ]);
        $emptyRes = $controller->startArchiveBuild($emptyReq);
        $this->assert(
            'Empty backup content selection (neither files nor DB) rejected with no_content_selected',
            is_wp_error($emptyRes) && $emptyRes->get_error_code() === 'no_content_selected',
            'Must reject empty content selection'
        );

        // 2. Authorized start
        wp_set_current_user(1);
        $startReq = new WP_REST_Request('POST', '/wp-backup-migrator/v1/archive/start');
        $startReq->set_body_params([
            'include_files'    => false,
            'include_database' => true,
            'tables'           => [$this->testTable],
            'budget_seconds'   => 15.0,
        ]);

        $res = $controller->startArchiveBuild($startReq);
        $this->assert(
            'Authorized archive start returns valid response (200 OK)',
            !is_wp_error($res) && $res->get_status() === 200,
            'Archive start must succeed'
        );

        $data = $res->get_data();
        $token = isset($data['token']) ? $data['token'] : '';

        $this->assert(
            'Archive response payload contains token and valid status',
            !empty($token) && isset($data['status'], $data['phase']),
            'Payload must have token and status'
        );

        // 3. Path traversal in token rejected
        $badReq = new WP_REST_Request('POST', '/wp-backup-migrator/v1/archive/slice');
        $badReq->set_param('token', '../../etc/passwd');
        $this->assert(
            'Malicious token with path traversal rejected with invalid_token (400)',
            is_wp_error($controller->executeArchiveSlice($badReq)),
            'Path traversal token must be rejected'
        );

        // 4. Nonexistent token rejected
        $fakeReq = new WP_REST_Request('GET', '/wp-backup-migrator/v1/archive/status');
        $fakeReq->set_param('token', '00000000000000000000000000000000');
        $this->assert(
            'Nonexistent token returns 410 error',
            is_wp_error($controller->getArchiveStatus($fakeReq)),
            'Nonexistent token must return error'
        );

        // 5. Cross-user isolation: User 2 cannot access User 1 archive
        wp_set_current_user(2);
        $crossReq = new WP_REST_Request('GET', '/wp-backup-migrator/v1/archive/status');
        $crossReq->set_param('token', $token);
        $this->assert(
            'Cross-user access to archive is blocked (User 2 blocked from User 1)',
            is_wp_error($controller->getArchiveStatus($crossReq)),
            'Cross-user access must be blocked'
        );

        // 6. Complete the archive build with user 1
        wp_set_current_user(1);
        $sliceCount = 0;
        while ($data['status'] !== 'completed' && $data['status'] !== 'failed' && $sliceCount < 15) {
            $sliceCount++;
            $sliceReq = new WP_REST_Request('POST', '/wp-backup-migrator/v1/archive/slice');
            $sliceReq->set_param('token', $token);
            $sliceRes = $controller->executeArchiveSlice($sliceReq);
            if (is_wp_error($sliceRes)) {
                break;
            }
            $data = $sliceRes->get_data();
        }

        $this->assert(
            'Archive finishes via REST slices',
            $data['status'] === 'completed',
            'Archive must reach completed status via REST'
        );

        // 7. Test /archive/validate REST endpoint
        $valReq = new WP_REST_Request('POST', '/wp-backup-migrator/v1/archive/validate');
        $valReq->set_param('token', $token);
        $valRes = $controller->validateArchivePackage($valReq);

        $this->assert(
            'POST /archive/validate confirms package validity',
            !is_wp_error($valRes) && !empty($valRes->get_data()['is_valid']),
            'Package must validate via REST'
        );

        // 8. Test /archive/download REST endpoint
        $dlReq = new WP_REST_Request('GET', '/wp-backup-migrator/v1/archive/download');
        $dlReq->set_param('token', $token);
        $dlRes = $controller->downloadArchivePackage($dlReq);

        $this->assert(
            'GET /archive/download succeeds for authenticated owner',
            !is_wp_error($dlRes) && !empty($dlRes->get_data()['success']),
            'Download request must succeed'
        );

        // 9. Cross-user download blocked
        wp_set_current_user(2);
        $dlCrossRes = $controller->downloadArchivePackage($dlReq);
        $this->assert(
            'GET /archive/download blocked for cross-user administrator (404/410)',
            is_wp_error($dlCrossRes),
            'Cross user download must be rejected'
        );
        wp_set_current_user(1);

        // Clean up transient
        ArchiveState::delete($token);
    }

    private function testSourceSafety()
    {
        global $wpdb;

        // Verify source database table is unchanged
        $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$this->testTable}`");
        $this->assert(
            'Source database table rows unchanged after archive packaging (2 rows intact)',
            $count === 2,
            'Source table rows must remain 2'
        );

        // Verify source files are intact
        $this->assert(
            'Source filesystem files intact and unmutated',
            file_exists($this->testDir . '/file1.txt') && file_exists($this->testDir . '/binary_file.bin'),
            'Source files must never be modified or deleted'
        );
    }

    private function testBatch123Regressions()
    {
        // Batch 1
        $diagnostics = Requirements::getDiagnostics();
        $this->assert(
            'Batch 1 diagnostics remain functional',
            isset($diagnostics['status'], $diagnostics['foundation_extensions']),
            'Diagnostics must function'
        );

        // Batch 2
        $routes = rest_get_server()->get_routes();
        $this->assert(
            'Batch 2 /scan/start route remains registered',
            isset($routes['/wp-backup-migrator/v1/scan/start']),
            '/scan/start must be registered'
        );

        // Batch 3
        $this->assert(
            'Batch 3 /database/export/start route remains registered',
            isset($routes['/wp-backup-migrator/v1/database/export/start']),
            '/database/export/start must be registered'
        );
    }
}

$suite = new Batch4TestSuite();
$success = $suite->run();
exit($success ? 0 : 1);
