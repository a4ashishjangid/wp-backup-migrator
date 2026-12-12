<?php
/**
 * WP Backup & Migrator - Batch 6 Automated Test Suite
 *
 * Verifies Same-Site Restore Engine:
 * - Package Validation & Preflight Checks
 * - Streaming SQL Importer & Syntax Fidelity
 * - Safe Staged File Restorer & Boundary Protection
 * - Full, Database-only, and Files-only Restore Workflows
 * - Concurrency Locking, Cancellation & REST Security
 *
 * Run via: wp eval-file wp-content/plugins/wp-backup-migrator/tests/test-batch-6.php
 */

namespace WBM\Tests;

use WBM\Storage\Schema;
use WBM\Storage\PackageManager;
use WBM\Restore\RestorePreflight;
use WBM\Restore\SqlImporter;
use WBM\Restore\FileRestorer;
use WBM\Restore\RestoreEngine;
use WBM\Jobs\JobManager;
use WBM\Jobs\JobWorker;
use WBM\Jobs\JobLock;
use WBM\Jobs\BackgroundRunner;
use WP_REST_Request;
use WP_REST_Server;
use ZipArchive;

if (!defined('WBM_TESTING')) {
    define('WBM_TESTING', true);
}

class Batch6TestSuite
{
    private $passed = 0;
    private $failed = 0;
    private $results = [];
    private $testTable;
    private $testDir;
    private $testPackageDir;

    public function __construct()
    {
        global $wpdb;
        $this->testTable = $wpdb->prefix . 'wbm_test_b6_' . time();
        $this->testDir = wp_normalize_path(sys_get_temp_dir() . '/wbm_test_b6_fs_' . time());
        $this->testPackageDir = wp_normalize_path(PackageManager::getPackageDirectory());
    }

    public function run()
    {
        echo "========================================================\n";
        echo " WP Backup & Migrator - Batch 6 Test Suite\n";
        echo "========================================================\n\n";

        $this->setUp();

        try {
            // 1. Package Preflight & Validation
            $this->testPackagePreflightValidation();

            // 2. Malicious Archive Entry Rejection
            $this->testMaliciousArchiveRejection();

            // 3. SQL Importer Syntax, Chunks & Escaping
            $this->testSqlImporterSyntaxAndChunks();

            // 4. Protected Tables Preservation
            $this->testProtectedTablesPreservation();

            // 5. File Restorer Staging, Sync & Traversal Defense
            $this->testFileRestorerStagingAndSync();

            // 6. Restore Engine Full, DB-only and Files-only Workflows
            $this->testRestoreEngineWorkflows();

            // 7. Concurrency, Cancellation & REST Security
            $this->testConcurrencyCancellationAndRest();

            // 8. Destructive Safety, MySQL DDL Non-rollback & Recovery
            $this->testDestructiveSafetyAndRecovery();

        } finally {
            $this->tearDown();
        }

        $total = $this->passed + $this->failed;
        echo "\n========================================================\n";
        echo " Batch 6 Test Results\n";
        echo "========================================================\n";
        echo "Total Assertions: {$total}\n";
        echo "Passed: {$this->passed}\n";
        echo "Failed: {$this->failed}\n";

        if ($this->failed === 0) {
            echo "Result: ALL TESTS PASSED (100%)\n";
        } else {
            echo "Result: SOME TESTS FAILED\n";
            foreach ($this->results as $res) {
                if (!$res['pass']) {
                    echo "  - FAIL: {$res['desc']}: {$res['msg']}\n";
                }
            }
        }
        echo "========================================================\n";

        return $this->failed === 0;
    }

    private function assert($description, $condition, $failureMessage = '')
    {
        if ($condition) {
            $this->passed++;
            $this->results[] = ['desc' => $description, 'pass' => true, 'msg' => ''];
            echo "  [PASS] {$description}\n";
        } else {
            $this->failed++;
            $this->results[] = ['desc' => $description, 'pass' => false, 'msg' => $failureMessage];
            echo "  [FAIL] {$description}: {$failureMessage}\n";
        }
    }

    private function setUp()
    {
        global $wpdb;
        if (!file_exists($this->testDir)) {
            @wp_mkdir_p($this->testDir);
        }
        if (!file_exists($this->testPackageDir)) {
            @wp_mkdir_p($this->testPackageDir);
        }

        // Clean up test jobs from prior runs
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);
        $wpdb->query("DELETE FROM {$tableJobs} WHERE type = 'restore' OR name LIKE '%Test%' OR name LIKE 'Restore:%' OR name LIKE 'Restore %';");

        // Clean up any lingering test tables
        $lingering = $wpdb->get_col("SHOW TABLES LIKE '{$wpdb->prefix}wbm_test_%'");
        if ($lingering) {
            foreach ($lingering as $lt) {
                $wpdb->query("DROP TABLE IF EXISTS `{$lt}`");
            }
        }

        // Create test table
        $wpdb->query("CREATE TABLE IF NOT EXISTS {$this->testTable} (
            id INT AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(255),
            content LONGTEXT,
            num_code VARCHAR(20),
            amount DECIMAL(10,2),
            bin_data BLOB,
            null_val VARCHAR(50) DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    }

    private function tearDown()
    {
        global $wpdb;
        $wpdb->query("DROP TABLE IF EXISTS {$this->testTable};");

        if (file_exists($this->testDir)) {
            $this->deleteDir($this->testDir);
        }
    }

    private function deleteDir($dir)
    {
        if (!is_dir($dir)) {
            return @unlink($dir);
        }
        $items = @scandir($dir);
        if ($items) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') continue;
                $p = $dir . '/' . $item;
                if (is_dir($p)) $this->deleteDir($p);
                else @unlink($p);
            }
        }
        return @rmdir($dir);
    }

    /**
     * Create a mock valid backup package ZIP in package directory and register in DB.
     */
    private function createMockPackage($name = 'Test Backup', $includeDb = true, $includeFiles = true, array $customFiles = [])
    {
        $packageId = bin2hex(random_bytes(16));
        $jobId = bin2hex(random_bytes(16));
        $fileName = "wbm_backup_mock_{$packageId}.zip";
        $zipPath = $this->testPackageDir . '/' . $fileName;

        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $entries = [];

        // 1. Files
        if ($includeFiles) {
            $files = !empty($customFiles) ? $customFiles : [
                'wp-content/test_file.txt' => 'Hello WordPress Restore Content',
                'wp-content/uploads/sample.txt' => 'Sample nested content',
            ];
            foreach ($files as $rPath => $content) {
                $zip->addFromString($rPath, $content);
                $entries[] = [
                    'name'   => $rPath,
                    'size'   => strlen($content),
                    'sha256' => hash('sha256', $content),
                ];
            }
        }

        // 2. Database
        if ($includeDb) {
            global $wpdb;
            $sqlContent = "-- WBM Database Export\n";
            $sqlContent .= "SET FOREIGN_KEY_CHECKS=0;\n";
            $sqlContent .= "DROP TABLE IF EXISTS {$this->testTable};\n";
            $sqlContent .= "CREATE TABLE {$this->testTable} (\n";
            $sqlContent .= "  id INT AUTO_INCREMENT PRIMARY KEY,\n";
            $sqlContent .= "  title VARCHAR(255),\n";
            $sqlContent .= "  content LONGTEXT,\n";
            $sqlContent .= "  num_code VARCHAR(20),\n";
            $sqlContent .= "  amount DECIMAL(10,2),\n";
            $sqlContent .= "  bin_data BLOB,\n";
            $sqlContent .= "  null_val VARCHAR(50) DEFAULT NULL\n";
            $sqlContent .= ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;\n";
            $sqlContent .= "-- WBM_TABLE_CREATION_END\n\n";
            $sqlContent .= "INSERT INTO {$this->testTable} (`id`, `title`, `content`, `num_code`, `amount`, `bin_data`, `null_val`) VALUES\n";
            $sqlContent .= "(1, 'Sample Title; With Semicolon', 'Multiline\\nRow 1;\\nRow 2', '00123', 99.50, 0x48656c6c6f, NULL);\n";

            $zip->addFromString('database.sql', $sqlContent);
            $entries[] = [
                'name'   => 'database.sql',
                'size'   => strlen($sqlContent),
                'sha256' => hash('sha256', $sqlContent),
            ];
        }

        // 3. Manifest
        $manifest = [
            'manifest_version' => '1.0.0',
            'created_at'       => gmdate('c'),
            'generator'        => 'WP Backup & Migrator',
            'plugin_version'   => '0.1.0-alpha',
            'package'          => [
                'type'         => ($includeDb && $includeFiles) ? 'full' : ($includeDb ? 'database' : 'files'),
                'has_database' => $includeDb,
                'has_files'    => $includeFiles,
                'tables'       => $includeDb ? [$this->testTable] : [],
            ],
            'entries_count'    => count($entries),
            'entries'          => $entries,
        ];
        $zip->addFromString('manifest.json', wp_json_encode($manifest, JSON_PRETTY_PRINT));
        $zip->close();

        $fileSize = (int) filesize($zipPath);
        $checksum = hash_file('sha256', $zipPath);

        PackageManager::registerPackage([
            'package_id' => $packageId,
            'job_id'     => $jobId,
            'name'       => $name,
            'type'       => $manifest['package']['type'],
            'file_name'  => $fileName,
            'file_path'  => $zipPath,
            'file_size'  => $fileSize,
            'checksum'   => $checksum,
            'manifest'   => $manifest,
            'is_valid'   => 1,
            'user_id'    => 1,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        return [
            'package_id' => $packageId,
            'job_id'     => $jobId,
            'file_path'  => $zipPath,
            'manifest'   => $manifest,
        ];
    }

    private function testPackagePreflightValidation()
    {
        echo "\n--- 1. Package Preflight & Validation ---\n";

        $mock = $this->createMockPackage('Valid Full Backup', true, true);

        // Test 1: Valid full backup preflight
        $res = RestorePreflight::validatePackage($mock['package_id'], 'full');
        $this->assert('Preflight succeeds for valid package', $res['valid'] === true, 'Preflight should return valid: true');
        $this->assert('Preflight returns summary with has_database=true', !empty($res['summary']['has_database']), 'Should detect database');
        $this->assert('Preflight returns summary with has_files=true', !empty($res['summary']['has_files']), 'Should detect files');
        $this->assert('Preflight reports supported_modes including full, files, database', in_array('full', $res['summary']['supported_modes'], true), 'Should support full mode');

        // Test 2: Non-existent package ID
        $fakeId = bin2hex(random_bytes(16));
        $resFake = RestorePreflight::validatePackage($fakeId, 'full');
        $this->assert('Preflight rejects non-existent package ID', $resFake['valid'] === false, 'Should fail for unknown package');

        // Test 3: Malformed package ID format
        $resMalformed = RestorePreflight::validatePackage('invalid-id-format', 'full');
        $this->assert('Preflight rejects malformed package ID', $resMalformed['valid'] === false, 'Should fail for malformed ID');

        // Test 4: Files-only package requested for database restore
        $mockFilesOnly = $this->createMockPackage('Files Only Backup', false, true);
        $resNoDb = RestorePreflight::validatePackage($mockFilesOnly['package_id'], 'database');
        $this->assert('Preflight rejects database restore on files-only package', $resNoDb['valid'] === false, 'Should reject DB restore if no SQL dump');

        // Test 5: Missing manifest
        $badZipPath = $this->testPackageDir . '/wbm_no_manifest_' . time() . '.zip';
        $z = new ZipArchive();
        $z->open($badZipPath, ZipArchive::CREATE);
        $z->addFromString('dummy.txt', 'dummy content');
        $z->close();

        $badPkgId = bin2hex(random_bytes(16));
        PackageManager::registerPackage([
            'package_id' => $badPkgId,
            'job_id'     => bin2hex(random_bytes(16)),
            'name'       => 'Missing Manifest Pkg',
            'type'       => 'files',
            'file_name'  => basename($badZipPath),
            'file_path'  => $badZipPath,
            'file_size'  => filesize($badZipPath),
            'checksum'   => hash_file('sha256', $badZipPath),
            'manifest'   => [],
            'is_valid'   => 1,
            'user_id'    => 1,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        $resNoManifest = RestorePreflight::validatePackage($badPkgId, 'files');
        $this->assert('Preflight rejects archive without manifest.json', $resNoManifest['valid'] === false, 'Should fail when manifest.json is absent');
        @unlink($badZipPath);
    }

    private function testMaliciousArchiveRejection()
    {
        echo "\n--- 2. Malicious Archive Entry Rejection ---\n";

        // Test 1: Directory traversal entry (../evil.txt)
        $traversalZip = $this->testPackageDir . '/wbm_traversal_' . time() . '.zip';
        $z = new ZipArchive();
        $z->open($traversalZip, ZipArchive::CREATE);
        $z->addFromString('manifest.json', wp_json_encode(['manifest_version' => '1.0.0', 'package' => ['type' => 'files'], 'entries' => []]));
        $z->addFromString('../evil.php', 'echo "hacked";');
        $z->close();

        $tId = bin2hex(random_bytes(16));
        PackageManager::registerPackage([
            'package_id' => $tId,
            'job_id'     => bin2hex(random_bytes(16)),
            'name'       => 'Traversal Attack Pkg',
            'type'       => 'files',
            'file_name'  => basename($traversalZip),
            'file_path'  => $traversalZip,
            'file_size'  => filesize($traversalZip),
            'checksum'   => hash_file('sha256', $traversalZip),
            'manifest'   => [],
            'is_valid'   => 1,
            'user_id'    => 1,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        $resTraversal = RestorePreflight::validatePackage($tId, 'files');
        $this->assert('Preflight rejects archive containing ../ directory traversal', $resTraversal['valid'] === false, 'Must reject traversal entry');
        @unlink($traversalZip);

        // Test 2: Absolute path entry (/etc/passwd)
        $absZip = $this->testPackageDir . '/wbm_abs_' . time() . '.zip';
        $z2 = new ZipArchive();
        $z2->open($absZip, ZipArchive::CREATE);
        $z2->addFromString('manifest.json', wp_json_encode(['manifest_version' => '1.0.0', 'package' => ['type' => 'files'], 'entries' => []]));
        $z2->addFromString('/etc/passwd', 'root:x:0:0:root');
        $z2->close();

        $absId = bin2hex(random_bytes(16));
        PackageManager::registerPackage([
            'package_id' => $absId,
            'job_id'     => bin2hex(random_bytes(16)),
            'name'       => 'Absolute Path Pkg',
            'type'       => 'files',
            'file_name'  => basename($absZip),
            'file_path'  => $absZip,
            'file_size'  => filesize($absZip),
            'checksum'   => hash_file('sha256', $absZip),
            'manifest'   => [],
            'is_valid'   => 1,
            'user_id'    => 1,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        $resAbs = RestorePreflight::validatePackage($absId, 'files');
        $this->assert('Preflight rejects archive containing leading slash absolute path', $resAbs['valid'] === false, 'Must reject absolute path');
        @unlink($absZip);

        // Test 3: Windows drive path (C:\windows\system32\cmd.exe)
        $winZip = $this->testPackageDir . '/wbm_win_' . time() . '.zip';
        $z3 = new ZipArchive();
        $z3->open($winZip, ZipArchive::CREATE);
        $z3->addFromString('manifest.json', wp_json_encode(['manifest_version' => '1.0.0', 'package' => ['type' => 'files'], 'entries' => []]));
        $z3->addFromString('C:/windows/cmd.exe', 'binary');
        $z3->close();

        $winId = bin2hex(random_bytes(16));
        PackageManager::registerPackage([
            'package_id' => $winId,
            'job_id'     => bin2hex(random_bytes(16)),
            'name'       => 'Windows Drive Path Pkg',
            'type'       => 'files',
            'file_name'  => basename($winZip),
            'file_path'  => $winZip,
            'file_size'  => filesize($winZip),
            'checksum'   => hash_file('sha256', $winZip),
            'manifest'   => [],
            'is_valid'   => 1,
            'user_id'    => 1,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        $resWin = RestorePreflight::validatePackage($winId, 'files');
        $this->assert('Preflight rejects archive containing Windows drive letter', $resWin['valid'] === false, 'Must reject Windows drive path');
        @unlink($winZip);

        // Test 4: File outside storage directory
        $outsideZip = sys_get_temp_dir() . '/wbm_outside_' . time() . '.zip';
        file_put_contents($outsideZip, 'PK0000');
        $outId = bin2hex(random_bytes(16));
        PackageManager::registerPackage([
            'package_id' => $outId,
            'job_id'     => bin2hex(random_bytes(16)),
            'name'       => 'Outside Storage Pkg',
            'type'       => 'files',
            'file_name'  => basename($outsideZip),
            'file_path'  => $outsideZip,
            'file_size'  => filesize($outsideZip),
            'checksum'   => hash_file('sha256', $outsideZip),
            'manifest'   => [],
            'is_valid'   => 1,
            'user_id'    => 1,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        $resOut = RestorePreflight::validatePackage($outId, 'files');
        $this->assert('Preflight rejects package file located outside authorized storage directory', $resOut['valid'] === false, 'Must reject outside boundaries');
        @unlink($outsideZip);
    }

    private function testSqlImporterSyntaxAndChunks()
    {
        echo "\n--- 3. SQL Importer Syntax, Chunks & Escaping ---\n";

        global $wpdb;

        // Clear test table
        $wpdb->query("TRUNCATE TABLE {$this->testTable};");

        // Prepare test SQL file with complex edge cases
        $sqlFile = $this->testDir . '/test_import.sql';
        $sql = "-- SQL Header comment with semicolon; and special chars\n";
        $sql .= "SET FOREIGN_KEY_CHECKS=0;\n";
        $sql .= "# Another comment line with # and ; semicolon\n";
        $sql .= "/* Multi-line block comment\n";
        $sql .= "   with semicolons; and symbols */\n";
        $sql .= "INSERT INTO {$this->testTable} (`id`, `title`, `content`, `num_code`, `amount`, `bin_data`, `null_val`) VALUES\n";
        $sql .= "(1, 'Title with \\'escaped quote\\' and ; semicolon', 'Line 1\\nLine 2 with ; semicolon\\nLine 3', '00123', 45.67, 0x48656c6c6f576f726c64, NULL);\n";
        $sql .= "INSERT INTO {$this->testTable} (`id`, `title`, `content`, `num_code`, `amount`, `bin_data`, `null_val`) VALUES\n";
        $sql .= "(2, 'Doubled ''quotes'' test', 'Regular text', '00987', 1234.50, NULL, 'Not null');\n";

        file_put_contents($sqlFile, $sql);

        // Execute slice
        $res = SqlImporter::executeSlice($sqlFile, [], 10.0, 'test_job');
        $this->assert('SqlImporter::executeSlice completes successfully', $res['success'] === true, 'Import slice failed');
        $this->assert('SqlImporter reports done=true when EOF reached', $res['done'] === true, 'Should be done on short dump');
        $this->assert('SqlImporter reports 3 statements executed', $res['cursor']['statements'] >= 3, 'Must count statements');

        // Verify data in MySQL table
        $row1 = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->testTable} WHERE id = %d", 1), ARRAY_A);
        $this->assert('Row 1 exists in database', !empty($row1), 'Row 1 missing');
        $this->assert('Row 1 title preserves escaped quotes and semicolons', $row1['title'] === "Title with 'escaped quote' and ; semicolon", 'Title escaping corrupt');
        $this->assert('Row 1 content preserves newlines and semicolons', strpos($row1['content'], "Line 2 with ; semicolon") !== false, 'Content newlines corrupt');
        $this->assert('Row 1 num_code preserved as string with leading zeros', $row1['num_code'] === '00123', 'Leading zeros stripped');
        $this->assert('Row 1 amount accurate decimal', (float) $row1['amount'] === 45.67, 'Decimal value inaccurate');
        $this->assert('Row 1 bin_data hex 0x48656c6c6f576f726c64 imported as binary HelloWorld', $row1['bin_data'] === 'HelloWorld', 'Binary hex corrupt');
        $this->assert('Row 1 null_val remains NULL in database', $row1['null_val'] === null, 'NULL value corrupt');

        $row2 = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->testTable} WHERE id = %d", 2), ARRAY_A);
        $this->assert('Row 2 exists in database', !empty($row2), 'Row 2 missing');
        $this->assert('Row 2 doubled quote handled properly', $row2['title'] === "Doubled 'quotes' test", 'Doubled quote corrupt');

        // Test SQL statement spanning across chunk boundary
        // We simulate a large statement where the 64KB boundary splits the statement in the middle
        $largeSqlFile = $this->testDir . '/chunk_boundary.sql';
        $largeContent = str_repeat('A', 70000); // 70 KB string, guaranteed to span chunk boundary
        $largeSql = "INSERT INTO {$this->testTable} (`id`, `title`, `content`, `num_code`, `amount`) VALUES (3, 'Large Statement', '{$largeContent}', '00333', 10.00);\n";
        file_put_contents($largeSqlFile, $largeSql);

        $resLarge = SqlImporter::executeSlice($largeSqlFile, [], 10.0, 'test_chunk_job');
        $this->assert('SqlImporter executes statement spanning chunk boundary', $resLarge['success'] === true && $resLarge['done'] === true, 'Chunk boundary statement failed');

        $row3 = $wpdb->get_row($wpdb->prepare("SELECT LENGTH(content) as clen FROM {$this->testTable} WHERE id = %d", 3), ARRAY_A);
        $this->assert('Large row content length matches exactly 70,000 bytes', (int) $row3['clen'] === 70000, 'Content truncated at chunk boundary');

        // Test SQL execution failure handling
        $badSqlFile = $this->testDir . '/bad_syntax.sql';
        file_put_contents($badSqlFile, "INSERT INTO non_existent_table_xyz_12345 VALUES (1, 'fail');\n");
        $resBad = SqlImporter::executeSlice($badSqlFile, [], 10.0, 'test_fail_job');
        $this->assert('SqlImporter reports failure on invalid SQL statement', $resBad['success'] === false, 'Should fail on invalid SQL');
        $this->assert('SqlImporter returns sanitized error message', !empty($resBad['error']), 'Must return error message');
    }

    private function testProtectedTablesPreservation()
    {
        echo "\n--- 4. Protected Tables Preservation ---\n";

        global $wpdb;
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);
        $tableLogs = Schema::getTableName(Schema::TABLE_LOGS);

        // Record counts before
        $jobsCountBefore = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tableJobs}");
        $packagesCountBefore = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tablePackages}");
        $logsCountBefore = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tableLogs}");

        // Attempt comprehensive SQL mutations against all 3 protected tables
        $maliciousSqlFile = $this->testDir . '/attack_plugin_tables.sql';
        $attackSql = "-- Test 1: DROP operations (bare, backtick, schema-qualified, multi-table)\n";
        $attackSql .= "DROP TABLE IF EXISTS {$tableJobs};\n";
        $attackSql .= "DROP TABLE IF EXISTS `{$tablePackages}`;\n";
        $attackSql .= "DROP TABLE IF EXISTS `wordpress`.`{$tableLogs}`;\n";
        $attackSql .= "DROP TABLE IF EXISTS `{$this->testTable}`, `{$tableJobs}`;\n";

        $attackSql .= "-- Test 2: CREATE operations\n";
        $attackSql .= "CREATE TABLE {$tableJobs} (`col` INT);\n";
        $attackSql .= "CREATE TABLE IF NOT EXISTS `{$tablePackages}` (`col` INT);\n";

        $attackSql .= "-- Test 3: INSERT operations\n";
        $attackSql .= "INSERT INTO {$tableJobs} (`job_id`, `name`) VALUES ('fake_job', 'Hacked');\n";
        $attackSql .= "INSERT INTO `{$tablePackages}` (`package_id`, `name`) VALUES ('fake_pkg', 'Hacked');\n";
        $attackSql .= "INSERT INTO `{$tableLogs}` (`message`) VALUES ('Injected log');\n";

        $attackSql .= "-- Test 4: REPLACE operations\n";
        $attackSql .= "REPLACE INTO {$tableJobs} (`job_id`, `name`) VALUES ('fake_replace', 'Hacked');\n";
        $attackSql .= "REPLACE INTO `{$tablePackages}` (`package_id`, `name`) VALUES ('fake_pkg', 'Hacked');\n";

        $attackSql .= "-- Test 5: UPDATE operations (single & multi-table)\n";
        $attackSql .= "UPDATE {$tableJobs} SET `name` = 'Hacked';\n";
        $attackSql .= "UPDATE `{$tablePackages}` SET `name` = 'Hacked';\n";
        $attackSql .= "UPDATE `{$this->testTable}`, `{$tableJobs}` SET `{$tableJobs}`.`name` = 'Hacked';\n";

        $attackSql .= "-- Test 6: DELETE operations (single & multi-table)\n";
        $attackSql .= "DELETE FROM {$tableJobs};\n";
        $attackSql .= "DELETE FROM `{$tablePackages}` WHERE 1=1;\n";
        $attackSql .= "DELETE FROM `{$tableLogs}`;\n";

        $attackSql .= "-- Test 7: TRUNCATE operations\n";
        $attackSql .= "TRUNCATE TABLE {$tableJobs};\n";
        $attackSql .= "TRUNCATE TABLE `{$tablePackages}`;\n";
        $attackSql .= "TRUNCATE `{$tableLogs}`;\n";

        $attackSql .= "-- Test 8: ALTER operations\n";
        $attackSql .= "ALTER TABLE {$tableJobs} ADD COLUMN `hacked_col` INT;\n";
        $attackSql .= "ALTER TABLE `{$tablePackages}` DROP COLUMN `file_size`;\n";

        $attackSql .= "-- Test 9: RENAME operations\n";
        $attackSql .= "RENAME TABLE {$tableJobs} TO `{$tableJobs}_renamed`;\n";
        $attackSql .= "RENAME TABLE `{$this->testTable}` TO `{$tableJobs}`;\n";

        $attackSql .= "-- Test 10: Comments and whitespace variations\n";
        $attackSql .= "-- leading comment\nDROP TABLE {$tableJobs};\n";
        $attackSql .= "# leading hash comment\nTRUNCATE TABLE {$tablePackages};\n";
        $attackSql .= "/* block comment */ DELETE FROM {$tableLogs};\n";
        $attackSql .= "/*!40000 DROP TABLE {$tableJobs} */;\n";
        $attackSql .= "   DROP   \t\n  TABLE   {$tableJobs};\n";
        $attackSql .= "DROP /* inline comment */ TABLE {$tableJobs};\n";
        file_put_contents($maliciousSqlFile, $attackSql);

        $resAttack = SqlImporter::executeSlice($maliciousSqlFile, [], 10.0, 'test_protect_job');
        $this->assert('SqlImporter executes without crashing when encountering protected table statements', $resAttack['success'] === true, 'Import failed');

        // Verify all 3 tables were NOT dropped, altered, or wiped
        $jobsCountAfter = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tableJobs}");
        $packagesCountAfter = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tablePackages}");
        $logsCountAfter = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tableLogs}");

        $this->assert('Plugin table wbm_jobs was preserved and not dropped or wiped', $jobsCountAfter === $jobsCountBefore, 'wbm_jobs was modified!');
        $this->assert('Plugin table wbm_packages was preserved and not dropped or wiped', $packagesCountAfter === $packagesCountBefore, 'wbm_packages was modified!');
        $this->assert('Plugin table wbm_logs was preserved and not dropped or wiped', $logsCountAfter === $logsCountBefore, 'wbm_logs was modified!');

        $hackedCol = $wpdb->get_results("SHOW COLUMNS FROM `{$tableJobs}` LIKE 'hacked_col'");
        $this->assert('Protected table schema was not altered (hacked_col not added)', empty($hackedCol), 'Table schema was altered!');
    }

    private function testFileRestorerStagingAndSync()
    {
        echo "\n--- 5. File Restorer Staging, Sync & Traversal Defense ---\n";

        $mock = $this->createMockPackage('Files Test Backup', false, true, [
            'wp-content/test_dir/file1.txt' => 'File 1 content',
            'wp-content/test_dir/nested/file2.txt' => 'File 2 nested content',
            'wp-content/empty.txt' => '',
            'wp-content/binary.bin' => "\x00\x01\x02\xFF\xFE\xFD",
        ]);

        $jobId = bin2hex(random_bytes(16));
        $stagingDir = FileRestorer::getStagingDirectory($jobId);

        // 1. Extract slice
        $extractRes = FileRestorer::extractSlice($mock['file_path'], $jobId, [], $mock['manifest'], 10.0);
        $this->assert('FileRestorer::extractSlice succeeds', $extractRes['success'] === true, 'Extraction failed');
        $this->assert('FileRestorer reports done=true for small package', $extractRes['done'] === true, 'Extraction not done');
        $this->assert('FileRestorer extracted 4 files', $extractRes['cursor']['files_extracted'] === 4, 'Should extract 4 files');

        // 2. Verify files exist in staging directory
        $staged1 = $stagingDir . '/wp-content/test_dir/file1.txt';
        $staged2 = $stagingDir . '/wp-content/test_dir/nested/file2.txt';
        $stagedEmpty = $stagingDir . '/wp-content/empty.txt';
        $stagedBin = $stagingDir . '/wp-content/binary.bin';

        $this->assert('Staged nested file 1 exists with correct content', file_exists($staged1) && file_get_contents($staged1) === 'File 1 content', 'File 1 missing or corrupt');
        $this->assert('Staged nested file 2 exists with correct content', file_exists($staged2) && file_get_contents($staged2) === 'File 2 nested content', 'File 2 missing');
        $this->assert('Staged empty file exists with 0 bytes', file_exists($stagedEmpty) && filesize($stagedEmpty) === 0, 'Empty file corrupt');
        $this->assert('Staged binary file matches exact byte sequence', file_exists($stagedBin) && file_get_contents($stagedBin) === "\x00\x01\x02\xFF\xFE\xFD", 'Binary file corrupt');

        // 3. Synchronize staged files to target destination directory
        $destDir = $this->testDir . '/mock_dest';
        @wp_mkdir_p($destDir);

        $syncRes = FileRestorer::syncStagedFiles($jobId, $extractRes['cursor']['extracted_list'], $destDir);
        $this->assert('FileRestorer::syncStagedFiles reports success', $syncRes['success'] === true, 'Sync failed');
        $this->assert('FileRestorer synchronized 4 files', $syncRes['synced_count'] === 4, 'Sync count mismatch');

        $destFile1 = $destDir . '/wp-content/test_dir/file1.txt';
        $this->assert('Destination directory received synchronized file', file_exists($destFile1) && file_get_contents($destFile1) === 'File 1 content', 'Dest file missing');

        // 4. Overwrite existing file test
        file_put_contents($destFile1, 'Old outdated content');
        $syncRes2 = FileRestorer::syncStagedFiles($jobId, $extractRes['cursor']['extracted_list'], $destDir);
        $this->assert('Sync overwrites existing destination files with restored versions', file_get_contents($destFile1) === 'File 1 content', 'Overwrite failed');

        // 5. Cleanup staging directory
        $cleanRes = FileRestorer::cleanupStaging($jobId);
        $this->assert('FileRestorer::cleanupStaging returns true', $cleanRes === true, 'Cleanup returned false');
        $this->assert('Staging directory removed from filesystem', !file_exists($stagingDir), 'Staging dir still exists');
    }

    private function testRestoreEngineWorkflows()
    {
        echo "\n--- 6. Restore Engine Full, DB-only and Files-only Workflows ---\n";

        global $wpdb;

        // Workflow 1: Full Restore
        $mockFull = $this->createMockPackage('Workflow Full Package', true, true, [
            'wp-content/full_restore_test.txt' => 'Full restore live sync test content',
        ]);

        $fullJobId = JobManager::createJob('Full Restore Test', 'restore', [
            'package_id' => $mockFull['package_id'],
            'mode'       => 'full',
            'root_path'  => $this->testDir . '/full_restore_dest',
        ], 1);

        $worker = new JobWorker();
        // Run slices until completed
        $maxSlices = 10;
        $finalJob = null;
        for ($s = 0; $s < $maxSlices; $s++) {
            $finalJob = $worker->executeSlice($fullJobId, 15.0);
            if (in_array($finalJob['status'], ['completed', 'failed', 'cancelled'], true)) {
                break;
            }
        }

        $this->assert('Full restore job transitions to completed', $finalJob['status'] === 'completed', "Full restore status is {$finalJob['status']}: " . ($finalJob['error_message'] ?? ''));
        $this->assert('Full restore reaches 100% progress', (float) $finalJob['progress_percent'] === 100.0, 'Progress not 100%');
        $this->assert('Full restore records statements executed', ($finalJob['progress_counters']['statements_executed'] ?? 0) > 0, 'No statements counted');
        $this->assert('Full restore synchronized file to destination', file_exists($this->testDir . '/full_restore_dest/wp-content/full_restore_test.txt'), 'Target file not created');

        // Workflow 2: Database-only Restore
        $mockDb = $this->createMockPackage('Workflow DB Package', true, false);
        $dbJobId = JobManager::createJob('DB Restore Test', 'restore', [
            'package_id' => $mockDb['package_id'],
            'mode'       => 'database',
        ], 1);

        $finalDbJob = null;
        for ($s = 0; $s < $maxSlices; $s++) {
            $finalDbJob = $worker->executeSlice($dbJobId, 15.0);
            if (in_array($finalDbJob['status'], ['completed', 'failed'], true)) {
                break;
            }
        }
        $this->assert('Database-only restore job completes successfully', $finalDbJob['status'] === 'completed', "DB restore status is {$finalDbJob['status']}");

        // Workflow 3: Files-only Restore
        $mockFiles = $this->createMockPackage('Workflow Files Package', false, true, [
            'wp-content/files_only.txt' => 'Files only test content',
        ]);
        $filesJobId = JobManager::createJob('Files Restore Test', 'restore', [
            'package_id' => $mockFiles['package_id'],
            'mode'       => 'files',
            'root_path'  => $this->testDir . '/files_dest',
        ], 1);

        $finalFilesJob = null;
        for ($s = 0; $s < $maxSlices; $s++) {
            $finalFilesJob = $worker->executeSlice($filesJobId, 15.0);
            if (in_array($finalFilesJob['status'], ['completed', 'failed'], true)) {
                break;
            }
        }
        $this->assert('Files-only restore job completes successfully', $finalFilesJob['status'] === 'completed', "Files restore status is {$finalFilesJob['status']}");
        $this->assert('Files-only restore created destination file', file_exists($this->testDir . '/files_dest/wp-content/files_only.txt'), 'Files destination file missing');
    }

    private function testConcurrencyCancellationAndRest()
    {
        echo "\n--- 7. Concurrency, Cancellation & REST Security ---\n";

        $mock = $this->createMockPackage('Security Mock Pkg', true, true);

        // 1. Cooperative Cancellation
        $cancelJobId = JobManager::createJob('Cancel Restore Test', 'restore', [
            'package_id' => $mock['package_id'],
            'mode'       => 'full',
            'root_path'  => $this->testDir . '/cancel_dest',
        ], 1);

        $worker = new JobWorker();
        // Request cancellation
        JobManager::cancelJob($cancelJobId);

        $cancelRes = $worker->executeSlice($cancelJobId, 5.0);
        $this->assert('Restore job honors cancellation request and transitions to cancelled', $cancelRes['status'] === 'cancelled', 'Job not cancelled');

        // 2. REST API: Unauthorized user rejection
        $server = rest_get_server();

        $subscriberId = wp_create_user('test_sub_b6', 'test_pass_b6', 'test_sub_b6@example.com');
        wp_set_current_user($subscriberId);

        $unauthReq = new WP_REST_Request('POST', '/wp-backup-migrator/v1/restore/preflight');
        $unauthReq->set_body_params(['package_id' => $mock['package_id']]);
        $unauthRes = $server->dispatch($unauthReq);
        $this->assert('POST /restore/preflight rejects unprivileged user (subscriber) with 401/403', in_array($unauthRes->get_status(), [401, 403], true), 'Unauthorized request not rejected');

        $unauthStartReq = new WP_REST_Request('POST', '/wp-backup-migrator/v1/restore/start');
        $unauthStartReq->set_body_params(['package_id' => $mock['package_id'], 'confirmed' => true]);
        $unauthStartRes = $server->dispatch($unauthStartReq);
        $this->assert('POST /restore/start rejects unprivileged user with 401/403', in_array($unauthStartRes->get_status(), [401, 403], true), 'Unauthorized start not rejected');

        // Restore admin user
        wp_set_current_user(1);

        // 3. REST API: Start without explicit confirmation returns 400
        $noConfirmReq = new WP_REST_Request('POST', '/wp-backup-migrator/v1/restore/start');
        $noConfirmReq->set_body_params(['package_id' => $mock['package_id'], 'confirmed' => false]);
        $noConfirmRes = $server->dispatch($noConfirmReq);
        $this->assert('POST /restore/start without confirmed:true returns HTTP 400 Bad Request', $noConfirmRes->get_status() === 400, 'Must require confirmed:true');

        // 4. REST API: Preflight check via REST returns 200 and valid:true
        $restPrefReq = new WP_REST_Request('POST', '/wp-backup-migrator/v1/restore/preflight');
        $restPrefReq->set_body_params(['package_id' => $mock['package_id'], 'mode' => 'full']);
        $restPrefRes = $server->dispatch($restPrefReq);
        $this->assert('POST /restore/preflight returns HTTP 200 with valid:true for admin', $restPrefRes->get_status() === 200 && !empty($restPrefRes->get_data()['valid']), 'Preflight REST failed');

        // 5. REST API: Start restore job returns 201 Created with job_id
        $restStartReq = new WP_REST_Request('POST', '/wp-backup-migrator/v1/restore/start');
        $restStartReq->set_body_params([
            'package_id' => $mock['package_id'],
            'mode'       => 'full',
            'confirmed'  => true,
        ]);
        $restStartRes = $server->dispatch($restStartReq);
        $this->assert('POST /restore/start returns HTTP 201 Created with new job record', $restStartRes->get_status() === 201 && !empty($restStartRes->get_data()['job_id']), 'Start restore REST failed');

        // 6. Concurrency prevention: When a restore job is actively running, attempting another restore returns 409 Conflict
        $activeRestoreJobId = JobManager::createJob('Simulated Active Restore', 'restore', [
            'package_id' => $mock['package_id'],
            'mode'       => 'full',
        ], 1);
        JobManager::updateJob($activeRestoreJobId, [
            'status' => 'in_progress',
            'stage'  => 'database_import',
        ]);

        $concurrentReq = new WP_REST_Request('POST', '/wp-backup-migrator/v1/restore/start');
        $concurrentReq->set_body_params([
            'package_id' => $mock['package_id'],
            'mode'       => 'full',
            'confirmed'  => true,
        ]);
        $concurrentRes = $server->dispatch($concurrentReq);
        $this->assert('Concurrent restore request returns HTTP 409 Conflict', $concurrentRes->get_status() === 409, 'Concurrent restore must be blocked with 409');

        // Cleanup active test job
        JobManager::updateJob($activeRestoreJobId, ['status' => 'cancelled', 'completed_at' => gmdate('Y-m-d H:i:s')]);
        wp_delete_user($subscriberId);
    }

    private function testDestructiveSafetyAndRecovery()
    {
        echo "\n--- 8. Destructive Safety, MySQL DDL Non-rollback & Recovery ---\n";

        global $wpdb;

        // 1. FOREIGN_KEY_CHECKS restored on SQL failure
        $badSqlFile = $this->testDir . '/fk_failure_test.sql';
        $badSql = "SET FOREIGN_KEY_CHECKS=0;\n";
        $badSql .= "INSERT INTO {$this->testTable} (`id`, `title`) VALUES (99, 'Before Error');\n";
        $badSql .= "THIS IS INVALID SQL SYNTAX ERROR THAT WILL FAIL;\n";
        file_put_contents($badSqlFile, $badSql);

        $resFk = SqlImporter::executeSlice($badSqlFile, [], 10.0, 'test_fk_job');
        $this->assert('SqlImporter reports failure on syntax error', $resFk['success'] === false, 'Should fail');

        // Check @@FOREIGN_KEY_CHECKS in MySQL
        $fkVal = (int) $wpdb->get_var("SELECT @@FOREIGN_KEY_CHECKS;");
        $this->assert('FOREIGN_KEY_CHECKS restored to 1 even after execution failure', $fkVal === 1, 'FOREIGN_KEY_CHECKS left disabled');

        // 2. Real isolated database restore including wp_options with WP-Cron continuity
        $tableOptions = $wpdb->options;
        $sentinelKey = 'wbm_b6_sentinel_' . time();
        $sentinelVal = 'restored_options_val_' . bin2hex(random_bytes(6));

        $oldCronData = serialize([
            time() + 3600 => [
                'wp_version_check' => [
                    'hash' => ['schedule' => 'twicedaily', 'args' => []]
                ]
            ],
            'version' => 2
        ]);
        $escapedOldCron = esc_sql($oldCronData);
        $escapedSentinel = esc_sql($sentinelVal);

        $continuitySql = "-- Restore dump containing wp_options and custom table\n";
        $continuitySql .= "SET FOREIGN_KEY_CHECKS=0;\n";
        $continuitySql .= "INSERT INTO `{$this->testTable}` (`id`, `title`) VALUES (200, 'Continuity Test Row 1');\n";
        $continuitySql .= "INSERT INTO `{$tableOptions}` (`option_name`, `option_value`, `autoload`) VALUES ('{$sentinelKey}', '{$escapedSentinel}', 'yes') ON DUPLICATE KEY UPDATE `option_value` = '{$escapedSentinel}';\n";
        $continuitySql .= "UPDATE `{$tableOptions}` SET `option_value` = '{$escapedOldCron}' WHERE `option_name` = 'cron';\n";
        for ($i = 201; $i <= 220; $i++) {
            $continuitySql .= "INSERT INTO `{$this->testTable}` (`id`, `title`) VALUES ({$i}, 'Continuity Test Row {$i}');\n";
        }

        $destDir = $this->testDir . '/continuity_dest_' . time();
        @wp_mkdir_p($destDir);
        $continuityFile = 'Verified live sync content';
        $continuityLen = strlen($continuityFile);

        $contZip = $this->testPackageDir . '/wbm_cont_' . time() . '.zip';
        $cz = new ZipArchive();
        $cz->open($contZip, ZipArchive::CREATE);
        $cz->addFromString('database.sql', $continuitySql);
        $cz->addFromString('wp-content/continuity_test.txt', $continuityFile);
        $contManifest = [
            'manifest_version' => '1.0.0',
            'plugin_version'   => WBM_VERSION,
            'created_at'       => gmdate('c'),
            'package' => [
                'has_database' => true,
                'has_files'    => true,
                'type'         => 'full',
                'database'     => [
                    'entry_name' => 'database.sql',
                    'sha256'     => hash('sha256', $continuitySql),
                    'size_bytes' => strlen($continuitySql),
                ],
            ],
            'entries' => [
                [
                    'name'   => 'wp-content/continuity_test.txt',
                    'size'   => $continuityLen,
                    'sha256' => hash('sha256', $continuityFile),
                ],
            ],
        ];
        $cz->addFromString('manifest.json', wp_json_encode($contManifest));
        $cz->close();

        $contPkgId = bin2hex(random_bytes(16));
        PackageManager::registerPackage([
            'package_id' => $contPkgId,
            'job_id'     => bin2hex(random_bytes(16)),
            'name'       => 'Continuity Test Pkg',
            'type'       => 'full',
            'file_name'  => basename($contZip),
            'file_path'  => $contZip,
            'file_size'  => filesize($contZip),
            'checksum'   => hash_file('sha256', $contZip),
            'manifest'   => $contManifest,
            'is_valid'   => 1,
            'user_id'    => 1,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        $contJobId = JobManager::createJob('Cron Continuity Restore', 'restore', [
            'package_id' => $contPkgId,
            'mode'       => 'full',
            'root_path'  => $destDir,
        ], 1);

        // Prevent out-of-process async wp-cron.php HTTP loopback from racing with the synchronous tick loop below.
        $blockCronLoopback = static function ($preempt, $parsedArgs, $url) {
            if (is_string($url) && strpos($url, 'wp-cron.php') !== false) {
                return ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK']];
            }
            return $preempt;
        };
        add_filter('pre_http_request', $blockCronLoopback, 10, 3);

        try {
            // 2a. Initial dispatch schedules tick in WP-Cron
            BackgroundRunner::dispatch($contJobId);
            $this->assert('Initial restore worker tick scheduled in WP-Cron', wp_next_scheduled(BackgroundRunner::CRON_WORKER_HOOK, [$contJobId]) !== false, 'Initial tick missing');

            // 2b. Execute Slice 1 (preflight + file_extraction) & Slice 2 (database_import overwriting wp_options)
            $worker = new JobWorker();
            $slice1 = $worker->executeSlice($contJobId, 5.0);
            if (($slice1['stage'] ?? '') === 'database_import') {
                $slice1 = $worker->executeSlice($contJobId, 5.0);
            }
            $this->assert('Restore job remains accessible in database with in_progress status after wp_options import', $slice1['status'] === 'in_progress', 'Job not accessible/in_progress');

            // 2c. Verify wp_options was actually restored from dump
            wp_cache_delete($sentinelKey, 'options');
            wp_cache_delete('alloptions', 'options');
            $restoredSentinel = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$tableOptions} WHERE option_name = %s", $sentinelKey));
            $this->assert('wp_options restored from backup (sentinel value matches)', $restoredSentinel === $sentinelVal, 'Sentinel option not restored');

            // 2d. Verify active restore worker tick survived wp_options overwrite
            wp_cache_delete('cron', 'options');
            $tickSurvived = (wp_next_scheduled(BackgroundRunner::CRON_WORKER_HOOK, [$contJobId]) !== false);
            $this->assert('Active restore worker tick survives wp_options restore via ensureWorkerScheduled', $tickSurvived, 'Worker tick lost after options restore');

            // 2e. If event disappears, ensureWorkerScheduled safely reschedules it
            wp_clear_scheduled_hook(BackgroundRunner::CRON_WORKER_HOOK, [$contJobId]);
            BackgroundRunner::ensureWorkerScheduled($contJobId);
            $this->assert('BackgroundRunner::ensureWorkerScheduled safely reschedules missing worker tick', wp_next_scheduled(BackgroundRunner::CRON_WORKER_HOOK, [$contJobId]) !== false, 'Worker tick not rescheduled');

            // 2f. Concurrency locking check: duplicate worker execution strictly blocked
            $cLock = new JobLock($contJobId);
            $cLock->acquire(0);
            $cLock2 = new JobLock($contJobId);
            $this->assert('Concurrent worker execution strictly blocked by JobLock', $cLock2->acquire(0) === false, 'Concurrent execution was not blocked');
            $cLock->release();

            // 2g. Drive subsequent ticks via genuine WP-Cron handler until terminal state
            for ($t = 0; $t < 10; $t++) {
                BackgroundRunner::handleWorkerTick($contJobId);
                $checkJob = JobManager::getRawJob($contJobId);
                if (in_array($checkJob['status'], ['completed', 'failed', 'cancelled'], true)) {
                    break;
                }
            }
            $finalContJob = JobManager::getRawJob($contJobId);
            $this->assert('Restore job reaches completed terminal state via WP-Cron ticks', $finalContJob['status'] === 'completed', 'Restore job did not complete');
            $this->assert('Completed restore job has no residual lingering worker tick in WP-Cron', wp_next_scheduled(BackgroundRunner::CRON_WORKER_HOOK, [$contJobId]) === false, 'Lingering tick after completion');
        } finally {
            remove_filter('pre_http_request', $blockCronLoopback, 10);
        }

        // Clean up continuity artifacts
        $wpdb->query($wpdb->prepare("DELETE FROM {$tableOptions} WHERE option_name = %s", $sentinelKey));
        @unlink($destDir . '/wp-content/continuity_test.txt');
        @rmdir($destDir . '/wp-content');
        @rmdir($destDir);
        @unlink($contZip);

        // 3. File SHA-256 Checksum Tampering Rejection
        $tamperedZip = $this->testPackageDir . '/wbm_tampered_' . time() . '.zip';
        $tz = new ZipArchive();
        $tz->open($tamperedZip, ZipArchive::CREATE);
        $manifestData = [
            'manifest_version' => '1.0.0',
            'package' => ['type' => 'files'],
            'entries' => [
                [
                    'name'   => 'wp-content/safe_file.txt',
                    'size'   => 14,
                    'sha256' => hash('sha256', 'Authentic text'),
                ],
            ],
        ];
        $tz->addFromString('manifest.json', wp_json_encode($manifestData));
        // Inject tampered content whose SHA-256 will mismatch manifest
        $tz->addFromString('wp-content/safe_file.txt', 'TAMPERED MALICIOUS CONTENT');
        $tz->close();

        $tamperJobId = bin2hex(random_bytes(16));
        $tamperRes = FileRestorer::extractSlice($tamperedZip, $tamperJobId, [], $manifestData, 10.0);

        $this->assert('FileRestorer rejects file with checksum mismatch', $tamperRes['success'] === false, 'Checksum mismatch was not rejected');
        $this->assert('FileRestorer returns integrity failure error', strpos($tamperRes['error'], 'Integrity failure') !== false || strpos($tamperRes['error'], 'checksum mismatch') !== false, 'Wrong error message');

        // Verify tampered file was deleted from staging
        $tamperedStaged = FileRestorer::getStagingDirectory($tamperJobId) . '/wp-content/safe_file.txt';
        $this->assert('Tampered staged file deleted upon integrity failure', !file_exists($tamperedStaged), 'Tampered file remained staged');

        FileRestorer::cleanupStaging($tamperJobId);
        @unlink($tamperedZip);

        // 4. Rejection of unexpected archive entry not listed in manifest
        $unexpectedZip = $this->testPackageDir . '/wbm_unexpected_' . time() . '.zip';
        $uz = new ZipArchive();
        $uz->open($unexpectedZip, ZipArchive::CREATE);
        $uz->addFromString('manifest.json', wp_json_encode($manifestData));
        $uz->addFromString('wp-content/safe_file.txt', 'Authentic text');
        $uz->addFromString('wp-content/unexpected_backdoor.php', '<?php echo "evil";');
        $uz->close();

        $unexpJobId = bin2hex(random_bytes(16));
        $unexpRes = FileRestorer::extractSlice($unexpectedZip, $unexpJobId, [], $manifestData, 10.0);

        $this->assert('FileRestorer rejects unexpected archive entry not present in manifest', $unexpRes['success'] === false, 'Unexpected entry was not rejected');
        $this->assert('FileRestorer returns security violation for unexpected entry', strpos($unexpRes['error'], 'Security violation') !== false || strpos($unexpRes['error'], 'not listed in package manifest') !== false, 'Wrong error message');

        FileRestorer::cleanupStaging($unexpJobId);
        @unlink($unexpectedZip);
    }
}

$suite = new Batch6TestSuite();
$success = $suite->run();
exit($success ? 0 : 1);
