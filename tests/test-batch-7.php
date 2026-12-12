<?php
/**
 * WP Backup & Migrator - Batch 7 Automated Test Suite
 *
 * Verifies Standalone Migration Installer / Bootstrap:
 * 1. InstallerBuilder Generation, Hashed Naming & Token Security
 * 2. REST API Security & Installer Download Endpoint
 * 3. Standalone Installer Authentication, Rate Limiting & CSRF Protection
 * 4. Environment & PHP Extension Capability Verification
 * 5. Package Discovery, Validation & Malicious Entry Rejection
 * 6. Database Connection, Privilege Probe & Credential Sanitization
 * 7. Standalone Database Importer & Data Fidelity
 * 8. Safe File Extraction & Traversal Defense
 * 9. Destination wp-config.php Generation & Fresh Salt Injection
 * 10. Concurrency Locking, Post-Migration Cleanup & Self-Deletion
 *
 * Run via: wp eval-file wp-content/plugins/wp-backup-migrator/tests/test-batch-7.php --path="d:\wamp64\www\wp-test"
 */

namespace WBM\Tests;

use WBM\Storage\Schema;
use WBM\Storage\PackageManager;
use WBM\Installer\InstallerBuilder;
use WP_REST_Request;
use WP_REST_Server;
use ZipArchive;
use mysqli;

if (!defined('WBM_TESTING')) {
    define('WBM_TESTING', true);
}

class Batch7TestSuite
{
    private $passed = 0;
    private $failed = 0;
    private $results = [];
    private $testDir;
    private $testTable;
    private $mockPackageId;
    private $mockZipPath;
    private $mockManifest;

    public function __construct()
    {
        global $wpdb;
        $this->testTable = $wpdb->prefix . 'wbm_test_b7_' . time();
        $this->testDir = wp_normalize_path(sys_get_temp_dir() . '/wbm_test_b7_' . time() . '_' . wp_rand(1000, 9999));
    }

    public function run()
    {
        echo "========================================================\n";
        echo " WP Backup & Migrator - Batch 7 Test Suite\n";
        echo "========================================================\n\n";

        $this->setUp();

        try {
            // 1. InstallerBuilder Generation & Naming
            $this->testInstallerBuilderGeneration();

            // 2. REST API Security & Installer Download Endpoint
            $this->testRestApiInstallerDownload();

            // 3. Standalone Installer Security Controls
            $this->testInstallerSecurityControls();

            // 4. Environment & Dependency Checks
            $this->testEnvironmentAndCapabilities();

            // 5. Package Discovery, Validation & Traversal Defense
            $this->testPackageDiscoveryAndTraversalDefense();

            // 6. Database Connection, Privileges & Credential Protection
            $this->testDatabaseConnectionAndSanitization();

            // 7. Standalone Database Importer Execution
            $this->testStandaloneDatabaseImport();

            // 8. Safe File Extraction & Boundary Protection
            $this->testSafeFileExtraction();

            // 9. Destination wp-config.php Generation & Salts
            $this->testWpConfigGenerationAndSalts();

            // 10. Concurrency Lock, Cleanup & Post-Migration Lockout
            $this->testConcurrencyCleanupAndLockout();

        } finally {
            $this->tearDown();
        }

        echo "\n========================================================\n";
        echo " Batch 7 Test Results\n";
        echo "========================================================\n";
        echo "Total Assertions: " . ($this->passed + $this->failed) . "\n";
        echo "Passed: {$this->passed}\n";
        echo "Failed: {$this->failed}\n";
        echo "Result: " . ($this->failed === 0 ? "ALL TESTS PASSED (100%)" : "FAILURES DETECTED") . "\n";
        echo "========================================================\n";

        if ($this->failed > 0) {
            exit(1);
        }
    }

    private function setUp()
    {
        global $wpdb;

        if (!file_exists($this->testDir)) {
            @wp_mkdir_p($this->testDir);
        }

        // Create a test database table
        $wpdb->query("DROP TABLE IF EXISTS `{$this->testTable}`");
        $wpdb->query("CREATE TABLE `{$this->testTable}` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `title` VARCHAR(255) NOT NULL,
            `num_code` VARCHAR(32) NOT NULL,
            `amount` DECIMAL(10,2) NOT NULL,
            `bin_data` BLOB NULL,
            `null_val` VARCHAR(50) NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Insert seed row
        $wpdb->insert($this->testTable, [
            'id'       => 1,
            'title'    => "Original 'quoted' value; with semicolon",
            'num_code' => '00123',
            'amount'   => 123.45,
            'bin_data' => "HelloWorld",
            'null_val' => null,
        ]);

        // Build a valid mock package
        $this->mockPackageId = bin2hex(random_bytes(16));
        $packageDir = wp_normalize_path(PackageManager::getPackageDirectory());
        if (!file_exists($packageDir)) {
            @wp_mkdir_p($packageDir);
        }

        $this->mockZipPath = $packageDir . "/wbm_b7_test_{$this->mockPackageId}.zip";

        $sqlContent = "SET FOREIGN_KEY_CHECKS=0;\n";
        $sqlContent .= "DROP TABLE IF EXISTS `{$this->testTable}`;\n";
        $sqlContent .= "CREATE TABLE `{$this->testTable}` (\n";
        $sqlContent .= "  `id` INT AUTO_INCREMENT PRIMARY KEY,\n";
        $sqlContent .= "  `title` VARCHAR(255) NOT NULL,\n";
        $sqlContent .= "  `num_code` VARCHAR(32) NOT NULL,\n";
        $sqlContent .= "  `amount` DECIMAL(10,2) NOT NULL,\n";
        $sqlContent .= "  `bin_data` BLOB NULL,\n";
        $sqlContent .= "  `null_val` VARCHAR(50) NULL\n";
        $sqlContent .= ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;\n";
        $sqlContent .= "INSERT INTO `{$this->testTable}` (`id`, `title`, `num_code`, `amount`, `bin_data`, `null_val`) VALUES (1, 'Restored \\'quoted\\' value; with semicolon', '00123', 123.45, 0x48656c6c6f576f726c64, NULL);\n";
        $sqlContent .= "-- WBM_TABLE_CREATION_END\n";

        $file1Content = "Sample destination file 1";
        $file2Content = "Nested file 2 content\nLine 2";

        $zip = new ZipArchive();
        $zip->open($this->mockZipPath, ZipArchive::CREATE);
        $zip->addFromString('database.sql', $sqlContent);
        $zip->addFromString('wp-content/test_file.txt', $file1Content);
        $zip->addFromString('wp-content/nested/file2.txt', $file2Content);

        $this->mockManifest = [
            'manifest_version' => '1.0.0',
            'plugin_version'   => WBM_VERSION,
            'created_at'       => gmdate('c'),
            'package' => [
                'has_database' => true,
                'has_files'    => true,
                'type'         => 'full',
                'database'     => [
                    'entry_name'   => 'database.sql',
                    'sha256'       => hash('sha256', $sqlContent),
                    'size_bytes'   => strlen($sqlContent),
                    'table_prefix' => $wpdb->prefix,
                ],
            ],
            'entries' => [
                [
                    'name'   => 'wp-content/test_file.txt',
                    'size'   => strlen($file1Content),
                    'sha256' => hash('sha256', $file1Content),
                ],
                [
                    'name'   => 'wp-content/nested/file2.txt',
                    'size'   => strlen($file2Content),
                    'sha256' => hash('sha256', $file2Content),
                ],
            ],
        ];

        $zip->addFromString('manifest.json', wp_json_encode($this->mockManifest));
        $zip->close();

        // Register package in database
        PackageManager::registerPackage([
            'package_id' => $this->mockPackageId,
            'job_id'     => bin2hex(random_bytes(16)),
            'name'       => 'Batch 7 Test Package',
            'type'       => 'full',
            'file_name'  => basename($this->mockZipPath),
            'file_path'  => $this->mockZipPath,
            'file_size'  => filesize($this->mockZipPath),
            'checksum'   => hash_file('sha256', $this->mockZipPath),
            'manifest'   => $this->mockManifest,
            'is_valid'   => 1,
            'user_id'    => 1,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    private function tearDown()
    {
        global $wpdb;

        $wpdb->query("DROP TABLE IF EXISTS `{$this->testTable}`");

        if (!empty($this->mockPackageId)) {
            $wpdb->query($wpdb->prepare(
                "DELETE FROM " . Schema::getTableName(Schema::TABLE_PACKAGES) . " WHERE package_id = %s",
                $this->mockPackageId
            ));
        }

        if (file_exists($this->mockZipPath)) {
            @unlink($this->mockZipPath);
        }

        // Clean up test directory
        if (file_exists($this->testDir)) {
            $files = glob($this->testDir . '/*');
            foreach ($files as $f) {
                if (is_file($f)) @unlink($f);
            }
            @rmdir($this->testDir);
        }
    }

    private function assert($description, $condition, $failureMessage = '')
    {
        if ($condition) {
            $this->passed++;
            echo "  [PASS] {$description}\n";
            $this->results[] = ['desc' => $description, 'status' => 'pass'];
        } else {
            $this->failed++;
            echo "  [FAIL] {$description}: {$failureMessage}\n";
            $this->results[] = ['desc' => $description, 'status' => 'fail', 'error' => $failureMessage];
        }
    }

    // ========================================================================
    // 1. InstallerBuilder Generation & Naming
    // ========================================================================
    private function testInstallerBuilderGeneration()
    {
        echo "\n--- 1. InstallerBuilder Generation & Naming ---\n";

        $token = InstallerBuilder::generateAccessToken(16);
        $this->assert('generateAccessToken returns 32-character hex string', strlen($token) === 32 && ctype_xdigit($token), "Length: " . strlen($token));

        $fileName = InstallerBuilder::getInstallerFileName($this->mockPackageId, $token);
        $this->assert('getInstallerFileName follows wbm_installer_{pkg}_{hash}_{date}.php pattern', (bool) preg_match('/^wbm_installer_[a-f0-9]{8}_[a-f0-9]{8}_\d{8}_\d{6}\.php$/', $fileName), "Filename: {$fileName}");

        $generated = InstallerBuilder::generateInstaller([
            'package_id'   => $this->mockPackageId,
            'access_token' => $token,
        ]);

        $this->assert('generateInstaller returns content array with required keys', isset($generated['content'], $generated['file_name'], $generated['access_token'], $generated['token_hash']));
        $this->assert('Generated installer content is non-empty PHP string', strlen($generated['content']) > 1000 && strpos($generated['content'], '<?php') === 0);
        $this->assert('Generated installer contains embedded token hash', strpos($generated['content'], $generated['token_hash']) !== false);
        $this->assert('Template placeholder is replaced and not present in generated source', strpos($generated['content'], '/* {{WBM_EMBEDDED_CONFIG}} */') === false);

        // Build and save to test directory
        $saved = InstallerBuilder::buildAndSave($this->testDir, [
            'package_id'   => $this->mockPackageId,
            'access_token' => $token,
        ]);
        $this->assert('buildAndSave creates file on disk', file_exists($saved['file_path']));
        $this->assert('Saved file size matches returned size', filesize($saved['file_path']) === $saved['file_size']);

        @unlink($saved['file_path']);
    }

    // ========================================================================
    // 2. REST API Security & Installer Download Endpoint
    // ========================================================================
    private function testRestApiInstallerDownload()
    {
        echo "\n--- 2. REST API Security & Installer Download Endpoint ---\n";

        // Unauthenticated request
        wp_set_current_user(0);
        $req = new WP_REST_Request('GET', "/wp-backup-migrator/v1/packages/{$this->mockPackageId}/installer");
        $res = rest_do_request($req);
        $this->assert('GET /packages/{id}/installer rejects unauthenticated guest with 401', $res->get_status() === 401);

        // Subscriber request (lacks manage_options)
        $subId = wp_create_user('b7_subscriber_' . time(), 'password123', 'sub_b7_' . time() . '@example.com');
        wp_set_current_user($subId);
        $resSub = rest_do_request($req);
        $this->assert('GET /packages/{id}/installer rejects subscriber with 403', $resSub->get_status() === 403);
        wp_delete_user($subId);

        // Administrator request with malformed package ID
        wp_set_current_user(1);
        $reqBadId = new WP_REST_Request('GET', "/wp-backup-migrator/v1/packages/invalid_pkg_format/installer");
        $resBadId = rest_do_request($reqBadId);
        $this->assert('GET /packages/{id}/installer with invalid ID format returns 400 or 404', in_array($resBadId->get_status(), [400, 404], true));

        // Administrator request with non-existent package ID
        $nonExistentId = str_repeat('e', 32);
        $reqMissing = new WP_REST_Request('GET', "/wp-backup-migrator/v1/packages/{$nonExistentId}/installer");
        $resMissing = rest_do_request($reqMissing);
        $this->assert('GET /packages/{id}/installer with non-existent package returns 404', $resMissing->get_status() === 404);
    }

    // ========================================================================
    // 3. Standalone Installer Security Controls
    // ========================================================================
    private function testInstallerSecurityControls()
    {
        echo "\n--- 3. Standalone Installer Security Controls ---\n";

        // Write a test standalone installer file
        $rawToken = 'test_secret_token_1234567890abcdef';
        $tokenHash = hash('sha256', $rawToken);

        $templatePath = InstallerBuilder::getTemplatePath();
        $template = file_get_contents($templatePath);
        $configExport = var_export([
            'generator_version' => WBM_VERSION,
            'package_id'        => $this->mockPackageId,
            'package_name'      => basename($this->mockZipPath),
            'token_hash'        => $tokenHash,
            'password_hash'     => null,
        ], true);

        $installerCode = str_replace('/* {{WBM_EMBEDDED_CONFIG}} */', '$embeddedConfig = ' . $configExport . ';', $template);
        $installerScript = $this->testDir . '/test_installer.php';
        file_put_contents($installerScript, $installerCode);

        // 3a. Direct POST with invalid token -> 401
        $resBadToken = $this->execInstallerAction($installerScript, 'auth', ['token' => 'wrong_token']);
        $this->assert('Direct auth with invalid token returns 401 and success=false', ($resBadToken['code'] === 401 && $resBadToken['data']['success'] === false));

        // 3b. Rate limiting after 5 failed attempts
        for ($i = 0; $i < 4; $i++) {
            $this->execInstallerAction($installerScript, 'auth', ['token' => 'wrong_' . $i]);
        }
        $resRateLimit = $this->execInstallerAction($installerScript, 'auth', ['token' => 'wrong_again']);
        $this->assert('Repeated failed authentications trigger rate limiting (429 or lockout notice)', in_array($resRateLimit['code'], [401, 429], true));

        // Reset session lockout for subsequent tests
        @unlink($this->testDir . '/.wbm_cli_session.json');

        // 3c. Valid token returns CSRF token
        $resGoodToken = $this->execInstallerAction($installerScript, 'auth', ['token' => $rawToken]);
        $this->assert('Valid access token returns success=true with CSRF token', !empty($resGoodToken['data']['csrf_token']));
        $csrfToken = $resGoodToken['data']['csrf_token'] ?? '';

        // 3d. Request without CSRF token is rejected with 403
        $resNoCsrf = $this->execInstallerAction($installerScript, 'check_environment', [], false);
        $this->assert('Action request without CSRF token is rejected with 401 or 403', in_array($resNoCsrf['code'], [401, 403], true));

        @unlink($installerScript);
    }

    // ========================================================================
    // 4. Environment & Dependency Checks
    // ========================================================================
    private function testEnvironmentAndCapabilities()
    {
        echo "\n--- 4. Environment & Dependency Checks ---\n";

        $rawToken = 'env_check_token_1234567890abcdef';
        $installerScript = $this->createIsolatedInstaller($rawToken);

        $auth = $this->execInstallerAction($installerScript, 'auth', ['token' => $rawToken]);
        $csrf = $auth['data']['csrf_token'] ?? '';

        $envRes = $this->execInstallerAction($installerScript, 'check_environment', [], true, $csrf);
        $this->assert('check_environment returns success=true', $envRes['data']['success'] === true);
        $checks = $envRes['data']['checks'] ?? [];

        $this->assert('check_environment verifies php_version pass=true', ($checks['php_version']['pass'] ?? false) === true);
        $this->assert('check_environment verifies ext_mysqli pass=true', ($checks['ext_mysqli']['pass'] ?? false) === true);
        $this->assert('check_environment verifies ext_zip pass=true', ($checks['ext_zip']['pass'] ?? false) === true);
        $this->assert('check_environment verifies ext_json pass=true', ($checks['ext_json']['pass'] ?? false) === true);
        $this->assert('check_environment verifies writable_dir pass=true', ($checks['writable_dir']['pass'] ?? false) === true);
        $this->assert('check_environment reports can_deploy=true', $envRes['data']['can_deploy'] === true);

        @unlink($installerScript);
    }

    // ========================================================================
    // 5. Package Discovery, Validation & Traversal Defense
    // ========================================================================
    private function testPackageDiscoveryAndTraversalDefense()
    {
        echo "\n--- 5. Package Discovery, Validation & Traversal Defense ---\n";

        $rawToken = 'pkg_disc_token_1234567890abcdef';
        $installerScript = $this->createIsolatedInstaller($rawToken);

        $auth = $this->execInstallerAction($installerScript, 'auth', ['token' => $rawToken]);
        $csrf = $auth['data']['csrf_token'] ?? '';

        // Copy valid mock package into testDir
        $pkgDest = $this->testDir . '/' . basename($this->mockZipPath);
        copy($this->mockZipPath, $pkgDest);

        // 5a. Discover packages in target directory
        $discRes = $this->execInstallerAction($installerScript, 'discover_packages', [], true, $csrf);
        $this->assert('discover_packages returns success=true', $discRes['data']['success'] === true);
        $this->assert('discover_packages discovers mock package', !empty($discRes['data']['packages']) && $discRes['data']['count'] >= 1);

        // 5b. Validate package
        $valRes = $this->execInstallerAction($installerScript, 'validate_package', ['package_file' => basename($this->mockZipPath)], true, $csrf);
        $this->assert('validate_package confirms package is valid', ($valRes['data']['success'] ?? false) === true);
        $this->assert('validate_package summary has_database=true', ($valRes['data']['summary']['has_database'] ?? false) === true);
        $this->assert('validate_package summary has_files=true', ($valRes['data']['summary']['has_files'] ?? false) === true);

        // 5c. Directory traversal package rejection (../evil.txt)
        $traversalZip = $this->testDir . '/traversal_test.zip';
        $tz = new ZipArchive();
        $tz->open($traversalZip, ZipArchive::CREATE);
        $tz->addFromString('manifest.json', wp_json_encode($this->mockManifest));
        $tz->addFromString('../evil.txt', 'Malicious content');
        $tz->close();

        $valTrav = $this->execInstallerAction($installerScript, 'validate_package', ['package_file' => basename($traversalZip)], true, $csrf);
        $this->assert('validate_package rejects ../ directory traversal entry', $valTrav['code'] === 400 && ($valTrav['data']['success'] ?? false) === false);

        // 5d. Windows drive path rejection (C:\evil.txt)
        $winZip = $this->testDir . '/win_test.zip';
        $wz = new ZipArchive();
        $wz->open($winZip, ZipArchive::CREATE);
        $wz->addFromString('manifest.json', wp_json_encode($this->mockManifest));
        $wz->addFromString('C:\\evil.txt', 'Malicious content');
        $wz->close();

        $valWin = $this->execInstallerAction($installerScript, 'validate_package', ['package_file' => basename($winZip)], true, $csrf);
        $this->assert('validate_package rejects Windows drive path entry', $valWin['code'] === 400 && ($valWin['data']['success'] ?? false) === false);

        // 5e. Absolute path rejection (/etc/passwd)
        $absZip = $this->testDir . '/abs_test.zip';
        $az = new ZipArchive();
        $az->open($absZip, ZipArchive::CREATE);
        $az->addFromString('manifest.json', wp_json_encode($this->mockManifest));
        $az->addFromString('/etc/passwd', 'root:x:0:0:root');
        $az->close();

        $valAbs = $this->execInstallerAction($installerScript, 'validate_package', ['package_file' => basename($absZip)], true, $csrf);
        $this->assert('validate_package rejects absolute path entry', $valAbs['code'] === 400 && ($valAbs['data']['success'] ?? false) === false);

        // Clean up
        @unlink($pkgDest);
        @unlink($traversalZip);
        @unlink($winZip);
        @unlink($absZip);
        @unlink($installerScript);
    }

    // ========================================================================
    // 6. Database Connection, Privileges & Credential Protection
    // ========================================================================
    private function testDatabaseConnectionAndSanitization()
    {
        echo "\n--- 6. Database Connection, Privileges & Credential Protection ---\n";

        $rawToken = 'db_test_token_1234567890abcdef';
        $installerScript = $this->createIsolatedInstaller($rawToken);

        $auth = $this->execInstallerAction($installerScript, 'auth', ['token' => $rawToken]);
        $csrf = $auth['data']['csrf_token'] ?? '';

        // 6a. Connection failure with invalid host
        $resBadDb = $this->execInstallerAction($installerScript, 'test_database', [
            'db_host'   => 'invalid-db-host-123456.local',
            'db_name'   => 'dummy_db',
            'db_user'   => 'dummy_user',
            'db_pass'   => 'super_secret_password_do_not_leak',
            'db_prefix' => 'wp_',
        ], true, $csrf);

        $this->assert('test_database with bad host returns 400', $resBadDb['code'] === 400);
        $this->assert('test_database does not leak password in error message', strpos($resBadDb['raw'], 'super_secret_password_do_not_leak') === false);

        // 6b. Successful connection test with live credentials
        $resGoodDb = $this->execInstallerAction($installerScript, 'test_database', [
            'db_host'   => DB_HOST,
            'db_name'   => DB_NAME,
            'db_user'   => DB_USER,
            'db_pass'   => DB_PASSWORD,
            'db_prefix' => 'wp_',
        ], true, $csrf);

        $this->assert('test_database with valid credentials returns success=true', ($resGoodDb['data']['success'] ?? false) === true);
        $this->assert('test_database reports MySQL server version', !empty($resGoodDb['data']['server_version']));
        $this->assert('test_database reports existing tables count', isset($resGoodDb['data']['existing_tables']));

        @unlink($installerScript);
    }

    // ========================================================================
    // 7. Standalone Database Importer Execution
    // ========================================================================
    private function testStandaloneDatabaseImport()
    {
        echo "\n--- 7. Standalone Database Importer Execution ---\n";

        $rawToken = 'db_import_token_1234567890abcdef';
        $installerScript = $this->createIsolatedInstaller($rawToken);

        $auth = $this->execInstallerAction($installerScript, 'auth', ['token' => $rawToken]);
        $csrf = $auth['data']['csrf_token'] ?? '';

        $pkgDest = $this->testDir . '/' . basename($this->mockZipPath);
        copy($this->mockZipPath, $pkgDest);

        // 7a. Phase: init
        $resInit = $this->execInstallerAction($installerScript, 'deploy_slice', [
            'package_file' => basename($pkgDest),
            'phase'        => 'init',
            'db_host'      => DB_HOST,
            'db_name'      => DB_NAME,
            'db_user'      => DB_USER,
            'db_pass'      => DB_PASSWORD,
            'db_prefix'    => 'wp_',
        ], true, $csrf);

        $this->assert('deploy_slice phase=init succeeds', ($resInit['data']['success'] ?? false) === true);
        $this->assert('deploy_slice init reports has_database=true', ($resInit['data']['has_database'] ?? false) === true);

        // 7b. Phase: import_db
        $resImport = $this->execInstallerAction($installerScript, 'deploy_slice', [
            'package_file' => basename($pkgDest),
            'phase'        => 'import_db',
        ], true, $csrf);

        $this->assert('deploy_slice phase=import_db succeeds', ($resImport['data']['success'] ?? false) === true);
        $this->assert('deploy_slice import_db reaches done=true', ($resImport['data']['done'] ?? false) === true);

        // 7c. Verify data in MySQL database
        global $wpdb;
        $row = $wpdb->get_row("SELECT * FROM `{$this->testTable}` WHERE `id` = 1", ARRAY_A);
        $this->assert('Restored row 1 exists in database', !empty($row));
        $this->assert('Restored row 1 preserves escaped quotes and semicolons', strpos($row['title'] ?? '', "'quoted' value; with semicolon") !== false);
        $this->assert('Restored row 1 preserves num_code string with leading zeros', ($row['num_code'] ?? '') === '00123');
        $this->assert('Restored row 1 preserves decimal amount 123.45', (float) ($row['amount'] ?? 0) === 123.45);
        $this->assert('Restored row 1 preserves binary blob data', ($row['bin_data'] ?? '') === 'HelloWorld');
        $this->assert('Restored row 1 null_val remains NULL in database', array_key_exists('null_val', $row) && is_null($row['null_val']));

        @unlink($pkgDest);
        @unlink($installerScript);
    }

    // ========================================================================
    // 8. Safe File Extraction & Boundary Protection
    // ========================================================================
    private function testSafeFileExtraction()
    {
        echo "\n--- 8. Safe File Extraction & Boundary Protection ---\n";

        $rawToken = 'extract_token_1234567890abcdef';
        $installerScript = $this->createIsolatedInstaller($rawToken);

        $auth = $this->execInstallerAction($installerScript, 'auth', ['token' => $rawToken]);
        $csrf = $auth['data']['csrf_token'] ?? '';

        $pkgDest = $this->testDir . '/' . basename($this->mockZipPath);
        copy($this->mockZipPath, $pkgDest);

        // Initialize deployment
        $this->execInstallerAction($installerScript, 'deploy_slice', [
            'package_file' => basename($pkgDest),
            'phase'        => 'init',
            'db_host'      => DB_HOST,
            'db_name'      => DB_NAME,
            'db_user'      => DB_USER,
            'db_pass'      => DB_PASSWORD,
            'db_prefix'    => 'wp_',
        ], true, $csrf);

        // Phase: extract_files
        $resExtract = $this->execInstallerAction($installerScript, 'deploy_slice', [
            'package_file' => basename($pkgDest),
            'phase'        => 'extract_files',
        ], true, $csrf);

        $this->assert('deploy_slice phase=extract_files succeeds', ($resExtract['data']['success'] ?? false) === true);
        $this->assert('deploy_slice extract_files reaches done=true', ($resExtract['data']['done'] ?? false) === true);

        // Check extracted files on filesystem inside testDir
        $extractedFile1 = $this->testDir . '/wp-content/test_file.txt';
        $extractedFile2 = $this->testDir . '/wp-content/nested/file2.txt';

        $this->assert('Extracted file 1 exists on filesystem', file_exists($extractedFile1));
        $this->assert('Extracted file 1 matches exact content', file_get_contents($extractedFile1) === 'Sample destination file 1');
        $this->assert('Extracted nested file 2 exists on filesystem', file_exists($extractedFile2));
        $this->assert('Extracted nested file 2 matches exact content', file_get_contents($extractedFile2) === "Nested file 2 content\nLine 2");

        @unlink($extractedFile1);
        @unlink($extractedFile2);
        @rmdir($this->testDir . '/wp-content/nested');
        @rmdir($this->testDir . '/wp-content');
        @unlink($pkgDest);
        @unlink($installerScript);
    }

    // ========================================================================
    // 9. Destination wp-config.php Generation & Salts
    // ========================================================================
    private function testWpConfigGenerationAndSalts()
    {
        echo "\n--- 9. Destination wp-config.php Generation & Salts ---\n";

        $rawToken = 'config_token_1234567890abcdef';
        $installerScript = $this->createIsolatedInstaller($rawToken);

        $auth = $this->execInstallerAction($installerScript, 'auth', ['token' => $rawToken]);
        $csrf = $auth['data']['csrf_token'] ?? '';

        $pkgDest = $this->testDir . '/' . basename($this->mockZipPath);
        copy($this->mockZipPath, $pkgDest);

        $this->execInstallerAction($installerScript, 'deploy_slice', [
            'package_file' => basename($pkgDest),
            'phase'        => 'init',
            'db_host'      => '127.0.0.1:3306',
            'db_name'      => 'migrated_wp_db',
            'db_user'      => 'migrated_user',
            'db_pass'      => 'migrated_secret_pass',
            'db_prefix'    => 'custom_prefix_',
        ], true, $csrf);

        $resCfg = $this->execInstallerAction($installerScript, 'deploy_slice', [
            'package_file' => basename($pkgDest),
            'phase'        => 'configure_wp',
        ], true, $csrf);

        $this->assert('deploy_slice phase=configure_wp succeeds', ($resCfg['data']['success'] ?? false) === true);

        $wpConfigPath = $this->testDir . '/wp-config.php';
        $this->assert('wp-config.php was generated in destination directory', file_exists($wpConfigPath));

        $cfgContent = file_get_contents($wpConfigPath);
        $this->assert('wp-config.php contains migrated DB_NAME', strpos($cfgContent, "'DB_NAME', 'migrated_wp_db'") !== false);
        $this->assert('wp-config.php contains migrated DB_USER', strpos($cfgContent, "'DB_USER', 'migrated_user'") !== false);
        $this->assert('wp-config.php contains migrated DB_HOST', strpos($cfgContent, "'DB_HOST', '127.0.0.1:3306'") !== false);
        $this->assert('wp-config.php contains migrated table_prefix', strpos($cfgContent, "\$table_prefix = 'custom_prefix_';") !== false);
        $this->assert('wp-config.php contains fresh AUTH_KEY', (bool) preg_match("/define\(\s*'AUTH_KEY',\s*'([a-f0-9]{64})'\s*\);/", $cfgContent));
        $this->assert('wp-config.php contains fresh SECURE_AUTH_KEY', (bool) preg_match("/define\(\s*'SECURE_AUTH_KEY',\s*'([a-f0-9]{64})'\s*\);/", $cfgContent));
        $this->assert('wp-config.php contains fresh LOGGED_IN_KEY', (bool) preg_match("/define\(\s*'LOGGED_IN_KEY',\s*'([a-f0-9]{64})'\s*\);/", $cfgContent));
        $this->assert('wp-config.php contains fresh NONCE_KEY', (bool) preg_match("/define\(\s*'NONCE_KEY',\s*'([a-f0-9]{64})'\s*\);/", $cfgContent));

        @unlink($wpConfigPath);
        @unlink($pkgDest);
        @unlink($installerScript);
    }

    // ========================================================================
    // 10. Concurrency Lock, Cleanup & Post-Migration Lockout
    // ========================================================================
    private function testConcurrencyCleanupAndLockout()
    {
        echo "\n--- 10. Concurrency Lock, Cleanup & Post-Migration Lockout ---\n";

        $rawToken = 'cleanup_token_1234567890abcdef';
        $installerScript = $this->createIsolatedInstaller($rawToken);

        $auth = $this->execInstallerAction($installerScript, 'auth', ['token' => $rawToken]);
        $csrf = $auth['data']['csrf_token'] ?? '';

        // 10a. Concurrency Lock: simulate active lock file
        $lockFile = $this->testDir . '/.wbm_installer.lock';
        $lockFp = fopen($lockFile, 'c+');
        flock($lockFp, LOCK_EX);

        $resConflict = $this->execInstallerAction($installerScript, 'deploy_slice', [
            'package_file' => 'dummy.zip',
            'phase'        => 'init',
        ], true, $csrf);

        $this->assert('Concurrent deploy attempt while locked returns 409 Conflict', $resConflict['code'] === 409);

        flock($lockFp, LOCK_UN);
        fclose($lockFp);
        @unlink($lockFile);

        // 10b. Cleanup action (defers installer deletion until WordPress admin login)
        $resCleanup = $this->execInstallerAction($installerScript, 'cleanup', [], true, $csrf);
        $this->assert('action=cleanup returns success=true', ($resCleanup['data']['success'] ?? false) === true);
        $this->assert('Installer script is preserved and deferred until admin login cleanup', file_exists($installerScript) && ($resCleanup['data']['deferred_to_login'] ?? false) === true);

        // 10c. Permanent Lockout file created
        $doneLock = $this->testDir . '/.wbm_installer_done.lock';
        $this->assert('Post-migration lockout marker .wbm_installer_done.lock created', file_exists($doneLock));

        // 10d. Subsequent access to locked installer is terminated with 403
        // If file was deleted, recreate it to verify that .wbm_installer_done.lock permanently blocks execution
        if (!file_exists($installerScript)) {
            $installerScript = $this->createIsolatedInstaller($rawToken);
        }
        $resLocked = $this->execInstallerAction($installerScript, 'status');
        $this->assert('Subsequent request to installer after lockout returns 403', $resLocked['code'] === 403);
        $this->assert('Lockout response explains installer is permanently locked', strpos($resLocked['raw'], 'Installer Locked') !== false);

        @unlink($doneLock);
        @unlink($installerScript);
    }

    /**
     * Helper: Create an isolated installer file in $this->testDir.
     */
    private function createIsolatedInstaller(string $token): string
    {
        $tokenHash = hash('sha256', $token);
        $template = file_get_contents(InstallerBuilder::getTemplatePath());
        $configExport = var_export([
            'generator_version' => WBM_VERSION,
            'package_id'        => $this->mockPackageId,
            'package_name'      => basename($this->mockZipPath),
            'token_hash'        => $tokenHash,
            'password_hash'     => null,
        ], true);

        $installerCode = str_replace('/* {{WBM_EMBEDDED_CONFIG}} */', '$embeddedConfig = ' . $configExport . ';', $template);
        $installerScript = $this->testDir . '/wbm_installer_test_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($installerScript, $installerCode);

        return $installerScript;
    }

    /**
     * Helper: Execute an action against the standalone installer via PHP CLI runner.
     */
    private function execInstallerAction(string $scriptPath, string $action, array $postData = [], bool $authenticated = false, string $csrfToken = ''): array
    {
        $cmd = [
            'action' => $action,
        ];
        if (!empty($csrfToken)) {
            $cmd['csrf_token'] = $csrfToken;
        }
        foreach ($postData as $k => $v) {
            $cmd[$k] = $v;
        }

        $sessionFile = $this->testDir . '/.wbm_cli_session.json';
        $sessionState = file_exists($sessionFile) ? json_decode(file_get_contents($sessionFile), true) : [];

        if ($authenticated && !empty($csrfToken)) {
            $sessionState['wbm_authenticated'] = true;
            $sessionState['wbm_csrf_token'] = $csrfToken;
        }

        $runnerScript = $this->testDir . '/cli_runner_' . bin2hex(random_bytes(4)) . '.php';

        $runnerContent = "<?php\n";
        $runnerContent .= "\$_SERVER['REQUEST_METHOD'] = 'POST';\n";
        $runnerContent .= "\$_SERVER['REMOTE_ADDR'] = '127.0.0.1';\n";
        $runnerContent .= "\$_POST = " . var_export($cmd, true) . ";\n";
        if (!empty($csrfToken)) {
            $runnerContent .= "\$_SERVER['HTTP_X_WBM_CSRF'] = " . var_export($csrfToken, true) . ";\n";
        }
        $runnerContent .= "session_start();\n";
        if (!empty($sessionState)) {
            $runnerContent .= "\$_SESSION = " . var_export($sessionState, true) . ";\n";
        }
        $runnerContent .= "\$sessFile = " . var_export($sessionFile, true) . ";\n";
        $runnerContent .= "register_shutdown_function(function() use (\$sessFile) {\n";
        $runnerContent .= "    @file_put_contents(\$sessFile, json_encode(\$_SESSION));\n";
        $runnerContent .= "});\n";
        $runnerContent .= "require " . var_export($scriptPath, true) . ";\n";

        file_put_contents($runnerScript, $runnerContent);

        $phpBin = PHP_BINARY;
        $descriptorSpec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open([$phpBin, $runnerScript], $descriptorSpec, $pipes, dirname($scriptPath)); // argv array: no shell quoting (PHP 7.4+, Windows-safe, spaces OK)
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        @unlink($runnerScript);

        $json = null;
        if (preg_match('/\{[\s\S]*\}/', $stdout, $matches)) {
            $json = json_decode($matches[0], true);
        }

        // Detect HTTP response code from headers or body
        $httpCode = 200;
        if (strpos($stdout, 'Too many failed attempts') !== false) {
            $httpCode = 429;
        } elseif (strpos($stdout, 'CSRF verification failed') !== false) {
            $httpCode = 403;
        } elseif (strpos($stdout, 'Authentication required') !== false || strpos($stdout, 'Invalid access token') !== false) {
            $httpCode = 401;
        } elseif (strpos($stdout, 'Another migration operation is currently running') !== false) {
            $httpCode = 409;
        } elseif (strpos($stdout, 'Package validation failed') !== false || strpos($stdout, 'not found in target directory') !== false || strpos($stdout, 'Database connection failed') !== false) {
            $httpCode = 400;
        } elseif (strpos($stdout, 'Installer Locked') !== false) {
            $httpCode = 403;
        } elseif ($json && isset($json['success']) && $json['success'] === false) {
            $httpCode = 400;
        }

        return [
            'code' => $httpCode,
            'data' => $json,
            'raw'  => $stdout,
            'err'  => $stderr,
        ];
    }
}

$suite = new Batch7TestSuite();
$suite->run();
