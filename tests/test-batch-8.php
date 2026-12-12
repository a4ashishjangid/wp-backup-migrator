<?php
/**
 * WP Backup & Migrator - Batch 8 Automated Test Suite
 *
 * Verifies URL/Path Replacement and Migration Checks:
 * 1. Serialization-Safe URL Replacement (Ordinary, Trailing Slash, HTTP->HTTPS, Serialized s:len, Nested Arrays)
 * 2. Complex Serialized & JSON Structures (JSON Escaped Slashes, Mixed Objects, Length Recalculation)
 * 3. Non-String & Binary Invariance (NULL, Booleans, Numbers, Binary Blobs Intact)
 * 4. Filesystem Path Normalization & Replacement (Windows, Unix, Spaces, Traversal Defense)
 * 5. Database Discovery, Table Filtering & Protected Table Security (wp_wbm_* Tables Excluded)
 * 6. Database Search & Replace Dry-Run Preview
 * 7. Bounded Sliced Execution, State Persistence & Resume Handling
 * 8. Destination Migration Verification Engine (DB, Core Tables, URLs, Remaining References, Uploads)
 * 9. REST API Endpoints Security & Workflow (Config, Validate, Preview, Replace, Verify)
 * 10. Standalone Installer Search & Replace and Verification Integration
 *
 * Run via: wp eval-file wp-content/plugins/wp-backup-migrator/tests/test-batch-8.php --path="d:\wamp64\www\wp-test"
 */

namespace WBM\Tests;

use WBM\Storage\Schema;
use WBM\Migration\SerializationReplacer;
use WBM\Migration\SearchReplaceEngine;
use WBM\Migration\MigrationVerifier;
use WBM\Installer\InstallerBuilder;
use WP_REST_Request;
use WP_REST_Server;
use mysqli;

if (!defined('WBM_TESTING')) {
    define('WBM_TESTING', true);
}

class Batch8TestSuite
{
    private $passed = 0;
    private $failed = 0;
    private $results = [];
    private $testTable;
    private $testTableLarge;
    private $testDir;

    public function __construct()
    {
        global $wpdb;
        $timestamp = time();
        $this->testTable = $wpdb->prefix . 'wbm_test_b8_' . $timestamp;
        $this->testTableLarge = $wpdb->prefix . 'wbm_test_b8_large_' . $timestamp;
        $this->testDir = wp_normalize_path(sys_get_temp_dir() . '/wbm_test_b8_' . $timestamp . '_' . wp_rand(1000, 9999));
    }

    public function run()
    {
        echo "========================================================\n";
        echo " WP Backup & Migrator - Batch 8 Test Suite\n";
        echo "========================================================\n\n";

        $this->setUp();

        try {
            // 1. Serialization-Safe URL Replacement
            $this->testUrlReplacement();

            // 2. Complex Serialized & JSON Structures
            $this->testComplexSerializedAndJson();

            // 3. Non-String & Binary Invariance
            $this->testNonStringAndBinaryInvariance();

            // 4. Filesystem Path Normalization & Replacement
            $this->testFilesystemPathReplacement();

            // 5. Database Discovery & Protected Table Security
            $this->testDatabaseDiscoveryAndProtectedTables();

            // 6. Database Search & Replace Dry-Run Preview
            $this->testDryRunPreview();

            // 7. Bounded Sliced Execution & Resume Handling
            $this->testBoundedSlicedExecution();

            // 8. Destination Migration Verification Engine
            $this->testMigrationVerificationEngine();

            // 9. REST API Security & Workflow Endpoints
            $this->testRestApiEndpoints();

            // 10. Standalone Installer Integration
            $this->testStandaloneInstallerIntegration();

        } catch (\Throwable $e) {
            echo "\n[EXCEPTION] " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine() . "\n";
            echo $e->getTraceAsString() . "\n";
            $this->failed++;
        } finally {
            $this->tearDown();
        }

        echo "\n========================================================\n";
        echo " Batch 8 Test Results\n";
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

        // Create standard test table
        $wpdb->query("DROP TABLE IF EXISTS `{$this->testTable}`");
        $wpdb->query("CREATE TABLE `{$this->testTable}` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `title` VARCHAR(255) NOT NULL,
            `url_field` VARCHAR(255) NOT NULL,
            `content` LONGTEXT NOT NULL,
            `serialized_meta` LONGTEXT NOT NULL,
            `json_meta` LONGTEXT NOT NULL,
            `num_val` INT NOT NULL,
            `null_val` VARCHAR(100) NULL,
            `binary_col` BLOB NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Create large test table for sliced processing
        $wpdb->query("DROP TABLE IF EXISTS `{$this->testTableLarge}`");
        $wpdb->query("CREATE TABLE `{$this->testTableLarge}` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `post_title` VARCHAR(255) NOT NULL,
            `post_content` LONGTEXT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    private function tearDown()
    {
        global $wpdb;

        $wpdb->query("DROP TABLE IF EXISTS `{$this->testTable}`");
        $wpdb->query("DROP TABLE IF EXISTS `{$this->testTableLarge}`");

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
    // 1. Serialization-Safe URL Replacement
    // ========================================================================
    private function testUrlReplacement()
    {
        echo "\n--- 1. Serialization-Safe URL Replacement ---\n";

        $oldUrl = 'http://old-example.com';
        $newUrl = 'https://new-destination-domain.org/subpath';
        $pairs = SerializationReplacer::normalizePairs([$oldUrl => $newUrl]);

        // 1a. Ordinary plain text URL replacement
        $plain = "Welcome to http://old-example.com for more info.";
        $resPlain = SerializationReplacer::replace($plain, $pairs);
        $this->assert('Ordinary plain text URL replaced', $resPlain === "Welcome to https://new-destination-domain.org/subpath for more info.");

        // 1b. Trailing slash preservation
        $plainSlash = "Link: http://old-example.com/about/ and root http://old-example.com/";
        $resSlash = SerializationReplacer::replace($plainSlash, $pairs);
        $this->assert('Trailing slash URL replaced with destination trailing slash', strpos($resSlash, 'https://new-destination-domain.org/subpath/') !== false);

        // 1c. HTTP to HTTPS migration
        $httpPairs = SerializationReplacer::normalizePairs(['http://my-site.com' => 'https://my-site.com']);
        $resHttp = SerializationReplacer::replace('Check http://my-site.com/feed', $httpPairs);
        $this->assert('HTTP to HTTPS migration replaces scheme correctly', $resHttp === 'Check https://my-site.com/feed');

        // 1d. URLs appearing inside serialized strings (string length recalculated)
        $serializedStr = serialize('http://old-example.com');
        $resSer = SerializationReplacer::replace($serializedStr, $pairs);
        $unSer = @unserialize($resSer);
        $this->assert('Serialized string replaces URL and recalculates byte header', $unSer === $newUrl);
        $this->assert('Serialized string length header matches new byte length', strpos($resSer, 's:' . strlen($newUrl) . ':"' . $newUrl . '";') !== false);

        // 1e. Nested serialized arrays
        $nestedData = [
            'level1' => [
                'level2' => [
                    'url'  => $oldUrl . '/nested/page',
                    'text' => 'Stay safe',
                ],
            ],
            'direct' => $oldUrl,
        ];
        $nestedSer = serialize($nestedData);
        $resNested = SerializationReplacer::replace($nestedSer, $pairs);
        $unNested = @unserialize($resNested);
        $this->assert('Nested serialized array successfully unserializes after replacement', is_array($unNested) && isset($unNested['level1']['level2']['url']));
        $this->assert('Nested array URL value correctly updated', $unNested['level1']['level2']['url'] === $newUrl . '/nested/page');
        $this->assert('Nested array sibling values preserved', $unNested['level1']['level2']['text'] === 'Stay safe');
    }

    // ========================================================================
    // 2. Complex Serialized & JSON Structures
    // ========================================================================
    private function testComplexSerializedAndJson()
    {
        echo "\n--- 2. Complex Serialized & JSON Structures ---\n";

        $oldUrl = 'http://old-test.com';
        $newUrl = 'https://new-test.com/wp';
        $pairs = SerializationReplacer::normalizePairs([$oldUrl => $newUrl]);

        // 2a. JSON values containing raw and escaped slashes
        $jsonData = [
            'api_endpoint' => $oldUrl . '/wp-json/v1',
            'home'         => $oldUrl,
            'id'           => 1234,
        ];
        $jsonStr = json_encode($jsonData);
        $resJson = SerializationReplacer::replace($jsonStr, $pairs);
        $unJson = json_decode($resJson, true);
        $this->assert('JSON string remains valid JSON after replacement', json_last_error() === JSON_ERROR_NONE);
        $this->assert('JSON endpoint replaced correctly', $unJson['api_endpoint'] === $newUrl . '/wp-json/v1');
        $this->assert('JSON non-string properties preserved', $unJson['id'] === 1234);

        // 2b. Serialized string inside serialized array (Double-serialization)
        $innerSerialized = serialize(['inner_url' => $oldUrl . '/deep']);
        $outerData = [
            'plugin_option' => $innerSerialized,
            'status'        => 'active',
        ];
        $outerSer = serialize($outerData);
        $resOuter = SerializationReplacer::replace($outerSer, $pairs);
        $unOuter = @unserialize($resOuter);
        $this->assert('Outer serialized structure successfully unserializes', is_array($unOuter));
        $unInner = @unserialize($unOuter['plugin_option']);
        $this->assert('Double-serialized inner structure successfully unserializes', is_array($unInner));
        $this->assert('Double-serialized inner URL replaced', $unInner['inner_url'] === $newUrl . '/deep');

        // 2c. Multibyte UTF-8 string with length recalculation
        $utf8Data = [
            'german' => 'München ' . $oldUrl,
            'japan'  => '東京 ' . $oldUrl,
        ];
        $serUtf8 = serialize($utf8Data);
        $resUtf8 = SerializationReplacer::replace($serUtf8, $pairs);
        $unUtf8 = @unserialize($resUtf8);
        $this->assert('Multibyte UTF-8 serialized array preserves characters and lengths', is_array($unUtf8));
        $this->assert('Multibyte German value matches', $unUtf8['german'] === 'München ' . $newUrl);
        $this->assert('Multibyte Japanese value matches', $unUtf8['japan'] === '東京 ' . $newUrl);

        // 2d. Incomplete class instance handled via token fallback without PHP 8.2 fatal error
        $incompleteSer = 'O:15:"CustomOldPlugin":1:{s:8:"home_url";s:19:"http://old-test.com";}';
        $resIncomplete = SerializationReplacer::replace($incompleteSer, $pairs);
        $this->assert('Undefined class instance serialized string successfully modified', strpos($resIncomplete, $newUrl) !== false);
        $unIncomplete = @unserialize($resIncomplete);
        $this->assert('Undefined class instance successfully unserializes into __PHP_Incomplete_Class', $unIncomplete instanceof \__PHP_Incomplete_Class);
    }

    // ========================================================================
    // 3. Non-String & Binary Invariance
    // ========================================================================
    private function testNonStringAndBinaryInvariance()
    {
        echo "\n--- 3. Non-String & Binary Invariance ---\n";

        $pairs = SerializationReplacer::normalizePairs(['http://old.com' => 'https://new.com']);

        // 3a. NULL values preserved
        $this->assert('NULL value preserved as NULL', SerializationReplacer::replace(null, $pairs) === null);

        // 3b. Integers and floats preserved
        $this->assert('Integer preserved unchanged', SerializationReplacer::replace(123456, $pairs) === 123456);
        $this->assert('Float preserved unchanged', SerializationReplacer::replace(99.95, $pairs) === 99.95);

        // 3c. Booleans preserved
        $this->assert('Boolean true preserved', SerializationReplacer::replace(true, $pairs) === true);
        $this->assert('Boolean false preserved', SerializationReplacer::replace(false, $pairs) === false);

        // 3d. Binary blobs with null bytes preserved without mutation
        $binaryBlob = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDRhttp://old.com\x00\x00";
        $resBinary = SerializationReplacer::replace($binaryBlob, $pairs);
        $this->assert('Raw binary blob with null bytes left unmutated', $resBinary === $binaryBlob);

        // 3e. Unrelated string without search terms untouched
        $unrelated = "This is completely unrelated content without any URLs.";
        $this->assert('Unrelated string content untouched', SerializationReplacer::replace($unrelated, $pairs) === $unrelated);
    }

    // ========================================================================
    // 4. Filesystem Path Normalization & Replacement
    // ========================================================================
    private function testFilesystemPathReplacement()
    {
        echo "\n--- 4. Filesystem Path Normalization & Replacement ---\n";

        $oldPathWin = 'D:\\wamp64\\www\\old-site';
        $newPathUnix = '/var/www/vhosts/new-site/public_html';
        $pathPairs = SerializationReplacer::normalizePairs([$oldPathWin => $newPathUnix]);

        // 4a. Windows backslash path replaced
        $sampleWin = "Uploads path: D:\\wamp64\\www\\old-site\\wp-content\\uploads";
        $resWin = SerializationReplacer::replace($sampleWin, $pathPairs);
        $this->assert('Windows backslash path replaced', strpos($resWin, '/var/www/vhosts/new-site/public_html') !== false);

        // 4b. Forward slash path variant replaced
        $sampleUnix = "Config path: D:/wamp64/www/old-site/wp-config.php";
        $resUnix = SerializationReplacer::replace($sampleUnix, $pathPairs);
        $this->assert('Forward slash normalized path variant replaced', strpos($resUnix, '/var/www/vhosts/new-site/public_html/wp-config.php') !== false);

        // 4c. Path containing spaces
        $spacePairs = SerializationReplacer::normalizePairs(['C:\\Program Files\\Old WordPress' => '/home/user/public_html']);
        $resSpace = SerializationReplacer::replace('Path: C:\\Program Files\\Old WordPress\\uploads', $spacePairs);
        $this->assert('Path containing spaces replaced cleanly', strpos($resSpace, '/home/user/public_html') !== false);

        // 4d. Path traversal input rejection in REST validation
        $valReq = new WP_REST_Request('POST', '/wp-backup-migrator/v1/migration/validate');
        $valReq->set_body_params([
            'source_path'      => '/var/www/oldsite/../../etc',
            'destination_path' => '/var/www/newsite',
        ]);
        $controller = new \WBM\API\RestController();
        $valRes = $controller->validateMigrationConfig($valReq);
        $this->assert('Path traversal in migration paths rejected with 400', $valRes->get_status() === 400);

        // 4e. Null byte in paths rejected
        $valReqNull = new WP_REST_Request('POST', '/wp-backup-migrator/v1/migration/validate');
        $valReqNull->set_body_params([
            'source_path'      => "/var/www/oldsite\0/malicious",
            'destination_path' => '/var/www/newsite',
        ]);
        $valResNull = $controller->validateMigrationConfig($valReqNull);
        $this->assert('Null byte in migration paths rejected with 400', $valResNull->get_status() === 400);
    }

    // ========================================================================
    // 5. Database Discovery & Protected Table Security
    // ========================================================================
    private function testDatabaseDiscoveryAndProtectedTables()
    {
        echo "\n--- 5. Database Discovery & Protected Table Security ---\n";

        global $wpdb;
        $engine = new SearchReplaceEngine();
        $tables = $engine->getEligibleTables($wpdb->prefix);

        // 5a. Eligible tables discovered
        $this->assert('Eligible tables discovered', !empty($tables) && in_array($this->testTable, $tables, true));

        // 5b. Protected WBM persistence tables strictly excluded
        $protectedTables = SearchReplaceEngine::getProtectedTables();
        $hasProtected = false;
        foreach ($protectedTables as $pt) {
            if (in_array($pt, $tables, true)) {
                $hasProtected = true;
                break;
            }
        }
        $this->assert('WBM persistence tables strictly excluded from search and replace', !$hasProtected);

        // 5c. Table columns inspected correctly
        $colInfo = $engine->getTableColumns($this->testTable);
        $this->assert('Primary key detected correctly (id)', ($colInfo['primary_key'] ?? '') === 'id');
        $this->assert('Text columns identified (url_field, content, serialized_meta, json_meta)', in_array('url_field', $colInfo['text_columns'], true) && in_array('serialized_meta', $colInfo['text_columns'], true));
        $this->assert('Non-text columns excluded (num_val, id)', !in_array('num_val', $colInfo['text_columns'], true) && !in_array('id', $colInfo['text_columns'], true));
    }

    // ========================================================================
    // 6. Database Search & Replace Dry-Run Preview
    // ========================================================================
    private function testDryRunPreview()
    {
        echo "\n--- 6. Database Search & Replace Dry-Run Preview ---\n";

        global $wpdb;

        $oldUrl = 'http://preview-target-test.org';
        $newUrl = 'https://preview-destination.org';

        // Insert seed rows into testTable
        $wpdb->insert($this->testTable, [
            'id'              => 1,
            'title'           => 'Preview Row 1',
            'url_field'       => $oldUrl . '/link',
            'content'         => 'Content containing ' . $oldUrl . ' in body',
            'serialized_meta' => serialize(['url' => $oldUrl]),
            'json_meta'       => json_encode(['site' => $oldUrl]),
            'num_val'         => 10,
            'null_val'        => null,
            'binary_col'      => "\x00\x01\x02",
        ]);

        $wpdb->insert($this->testTable, [
            'id'              => 2,
            'title'           => 'Preview Row 2 Unrelated',
            'url_field'       => 'https://unrelated.com',
            'content'         => 'No matches here',
            'serialized_meta' => serialize(['flag' => true]),
            'json_meta'       => '{}',
            'num_val'         => 20,
            'null_val'        => null,
            'binary_col'      => null,
        ]);

        $engine = new SearchReplaceEngine();
        $preview = $engine->preview([$oldUrl => $newUrl], ['prefix' => $wpdb->prefix]);

        $this->assert('Preview returns success=true', ($preview['success'] ?? false) === true);
        $this->assert('Preview detects matching table', isset($preview['matching_tables'][$this->testTable]));
        $this->assert('Preview total matches count is accurate (at least 1 row)', ($preview['total_matches'] ?? 0) >= 1);

        // Verify that preview DID NOT modify database values
        $row1 = $wpdb->get_row("SELECT * FROM `{$this->testTable}` WHERE `id` = 1", ARRAY_A);
        $this->assert('Preview dry-run did not alter database rows', $row1['url_field'] === $oldUrl . '/link');
    }

    // ========================================================================
    // 7. Bounded Sliced Execution & Resume Handling
    // ========================================================================
    private function testBoundedSlicedExecution()
    {
        echo "\n--- 7. Bounded Sliced Execution & Resume Handling ---\n";

        global $wpdb;

        $oldUrl = 'http://preview-target-test.org';
        $newUrl = 'https://preview-destination.org';

        // Seed 10 rows in testTableLarge
        for ($i = 1; $i <= 10; $i++) {
            $wpdb->insert($this->testTableLarge, [
                'id'           => $i,
                'post_title'   => "Batch Post {$i}",
                'post_content' => "Post {$i} body with {$oldUrl}/item/{$i}",
            ]);
        }

        $engine = new SearchReplaceEngine();
        $rawPairs = [$oldUrl => $newUrl];

        // 7a. Execute slice on specific table
        $state = [
            'tables' => [$this->testTable, $this->testTableLarge],
        ];

        $sliceRes = $engine->runSlice($rawPairs, $state, 10.0);

        $this->assert('runSlice returns success=true', ($sliceRes['success'] ?? false) === true);
        $this->assert('runSlice reaches done=true', ($sliceRes['done'] ?? false) === true);
        $this->assert('runSlice rows_updated is greater than 0', ($sliceRes['rows_updated'] ?? 0) >= 10);
        $this->assert('runSlice cells_replaced is greater than 0', ($sliceRes['cells_replaced'] ?? 0) >= 10);

        // 7b. Verify database data fidelity after slice execution
        $row1 = $wpdb->get_row("SELECT * FROM `{$this->testTable}` WHERE `id` = 1", ARRAY_A);
        $this->assert('Database plain URL field updated correctly', $row1['url_field'] === $newUrl . '/link');

        $unSer = @unserialize($row1['serialized_meta']);
        $this->assert('Database serialized column updated and valid', is_array($unSer) && $unSer['url'] === $newUrl);

        $unJson = json_decode($row1['json_meta'], true);
        $this->assert('Database JSON column updated and valid', is_array($unJson) && $unJson['site'] === $newUrl);

        $this->assert('NULL value preserved in database', $row1['null_val'] === null);
        $this->assert('Numeric value preserved in database', (int)$row1['num_val'] === 10);
        $this->assert('Binary column preserved in database', $row1['binary_col'] === "\x00\x01\x02");

        // 7c. Verify large table rows updated
        $largeRow5 = $wpdb->get_row("SELECT * FROM `{$this->testTableLarge}` WHERE `id` = 5", ARRAY_A);
        $this->assert('Large table row content updated', strpos($largeRow5['post_content'], $newUrl . '/item/5') !== false);
    }

    // ========================================================================
    // 8. Destination Migration Verification Engine
    // ========================================================================
    private function testMigrationVerificationEngine()
    {
        echo "\n--- 8. Destination Migration Verification Engine ---\n";

        global $wpdb;
        $verifier = new MigrationVerifier(null, ABSPATH);

        // 8a. Verify live WordPress site
        $report = $verifier->verify([
            'destination_url' => site_url(),
            'source_url'      => 'http://non-existent-source-url.com',
            'table_prefix'    => $wpdb->prefix,
        ]);

        $this->assert('MigrationVerifier returns success=true', ($report['success'] ?? false) === true);
        $this->assert('MigrationVerifier overall_status is pass or warning', in_array($report['overall_status'], ['pass', 'warning'], true));
        $this->assert('Verification checks count is 7 or more', count($report['checks']) >= 7);

        // Check specific individual checks
        $checkMap = [];
        foreach ($report['checks'] as $c) {
            $checkMap[$c['id']] = $c;
        }

        $this->assert('db_connectivity check passes', ($checkMap['db_connectivity']['status'] ?? '') === 'pass');
        $this->assert('required_tables check passes on live core tables', ($checkMap['required_tables']['status'] ?? '') === 'pass');
        $this->assert('url_consistency check passes for matching site_url', ($checkMap['url_consistency']['status'] ?? '') === 'pass');
        $this->assert('remaining_references check passes for zero occurrences', ($checkMap['remaining_references']['status'] ?? '') === 'pass');
        $this->assert('wp_config check passes for existing wp-config.php', ($checkMap['wp_config']['status'] ?? '') === 'pass');
        $this->assert('admin_user check passes for existing accounts', ($checkMap['admin_user']['status'] ?? '') === 'pass');

        // 8b. Mismatched URL triggers warning
        $mismatchReport = $verifier->verify([
            'destination_url' => 'https://completely-different-domain.org',
            'table_prefix'    => $wpdb->prefix,
        ]);
        $mismatchCheck = [];
        foreach ($mismatchReport['checks'] as $c) {
            if ($c['id'] === 'url_consistency') $mismatchCheck = $c;
        }
        $this->assert('Mismatched destination URL triggers warning status', ($mismatchCheck['status'] ?? '') === 'warning');

        // 8c. Missing required tables triggers fail status
        $badVerifier = new MigrationVerifier(null, ABSPATH);
        $badTableReport = $badVerifier->verify([
            'table_prefix' => 'nonexistent_prefix_',
        ]);
        $badTableCheck = [];
        foreach ($badTableReport['checks'] as $c) {
            if ($c['id'] === 'required_tables') $badTableCheck = $c;
        }
        $this->assert('Missing core tables triggers fail status', ($badTableCheck['status'] ?? '') === 'fail');
        $this->assert('Overall status becomes fail when required tables missing', $badTableReport['overall_status'] === 'fail');
    }

    // ========================================================================
    // 9. REST API Security & Workflow Endpoints
    // ========================================================================
    private function testRestApiEndpoints()
    {
        echo "\n--- 9. REST API Security & Workflow Endpoints ---\n";

        // 9a. Unauthenticated guest rejected
        wp_set_current_user(0);
        $reqGuest = new WP_REST_Request('GET', '/wp-backup-migrator/v1/migration/config');
        $resGuest = rest_do_request($reqGuest);
        $this->assert('GET /migration/config rejects guest with 401', $resGuest->get_status() === 401);

        // 9b. Non-admin subscriber rejected
        $subscriberId = $this->getOrCreateUser('wbm_sub_b8', 'subscriber');
        wp_set_current_user($subscriberId);
        $reqSub = new WP_REST_Request('GET', '/wp-backup-migrator/v1/migration/config');
        $resSub = rest_do_request($reqSub);
        $this->assert('GET /migration/config rejects subscriber with 403', $resSub->get_status() === 403);

        // 9c. Administrator authorized
        $adminId = $this->getOrCreateUser('wbm_admin_b8', 'administrator');
        wp_set_current_user($adminId);

        // GET /migration/config
        $reqCfg = new WP_REST_Request('GET', '/wp-backup-migrator/v1/migration/config');
        $resCfg = rest_do_request($reqCfg);
        $this->assert('GET /migration/config succeeds for administrator (200)', $resCfg->get_status() === 200);
        $cfgData = $resCfg->get_data();
        $this->assert('GET /migration/config contains current_site_url', !empty($cfgData['current_site_url']));
        $this->assert('GET /migration/config contains current_root_path', !empty($cfgData['current_root_path']));

        // POST /migration/validate with identical URLs rejected
        $reqValBad = new WP_REST_Request('POST', '/wp-backup-migrator/v1/migration/validate');
        $reqValBad->set_body_params([
            'source_url'      => 'https://identical.com',
            'destination_url' => 'https://identical.com',
        ]);
        $resValBad = rest_do_request($reqValBad);
        $this->assert('POST /migration/validate rejects identical URLs with 400', $resValBad->get_status() === 400);

        // POST /migration/validate with valid parameters succeeds
        $reqValGood = new WP_REST_Request('POST', '/wp-backup-migrator/v1/migration/validate');
        $reqValGood->set_body_params([
            'source_url'      => 'http://oldsite.com',
            'destination_url' => 'https://newsite.com',
        ]);
        $resValGood = rest_do_request($reqValGood);
        $this->assert('POST /migration/validate accepts valid URL pair (200)', $resValGood->get_status() === 200);
        $this->assert('POST /migration/validate returns normalized pairs', !empty($resValGood->get_data()['pairs']));

        // POST /migration/preview returns 200
        $reqPrev = new WP_REST_Request('POST', '/wp-backup-migrator/v1/migration/preview');
        $reqPrev->set_body_params([
            'source_url'      => 'http://preview-target-test.org',
            'destination_url' => 'https://preview-destination.org',
        ]);
        $resPrev = rest_do_request($reqPrev);
        $this->assert('POST /migration/preview succeeds (200)', $resPrev->get_status() === 200);

        // GET /migration/verify returns 200
        $reqVer = new WP_REST_Request('GET', '/wp-backup-migrator/v1/migration/verify');
        $resVer = rest_do_request($reqVer);
        $this->assert('GET /migration/verify succeeds (200)', $resVer->get_status() === 200);
        $this->assert('GET /migration/verify returns checks summary', isset($resVer->get_data()['summary']));
    }

    // ========================================================================
    // 10. Standalone Installer Integration
    // ========================================================================
    private function testStandaloneInstallerIntegration()
    {
        echo "\n--- 10. Standalone Installer Integration ---\n";

        $rawToken = 'b8_installer_token_1234567890abcdef';
        $tokenHash = hash('sha256', $rawToken);
        $template = file_get_contents(InstallerBuilder::getTemplatePath());

        $configExport = var_export([
            'generator_version' => '0.1.0',
            'package_id'        => 'b8_mock_pkg',
            'package_name'      => 'b8_mock_pkg.zip',
            'token_hash'        => $tokenHash,
            'password_hash'     => null,
        ], true);

        $installerCode = str_replace('/* {{WBM_EMBEDDED_CONFIG}} */', '$embeddedConfig = ' . $configExport . ';', $template);
        $installerScript = $this->testDir . '/installer_b8_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($installerScript, $installerCode);

        // 10a. Authenticate with standalone installer
        $auth = $this->execInstallerAction($installerScript, 'auth', ['token' => $rawToken]);
        $csrf = $auth['data']['csrf_token'] ?? '';
        $this->assert('Standalone installer authenticates and issues CSRF token', !empty($csrf));

        // 10b. Standalone migration_preview action
        $prevRes = $this->execInstallerAction($installerScript, 'migration_preview', [
            'db_host'    => DB_HOST,
            'db_name'    => DB_NAME,
            'db_user'    => DB_USER,
            'db_pass'    => DB_PASSWORD,
            'db_prefix'  => 'wp_',
            'source_url' => 'http://preview-target-test.org',
            'dest_url'   => 'https://preview-destination.org',
        ], true, $csrf);
        $this->assert('Standalone installer migration_preview succeeds (200)', ($prevRes['data']['success'] ?? false) === true);
        $this->assert('Standalone migration_preview returns tables_count', isset($prevRes['data']['tables_count']));

        // Create valid mock package ZIP for installer testing
        $mockPkgName = 'b8_mock_pkg.zip';
        $mockPkgPath = $this->testDir . '/' . $mockPkgName;
        $zip = new \ZipArchive();
        $zip->open($mockPkgPath, \ZipArchive::CREATE);
        $manifest = [
            'format_version' => '1.0',
            'created_at'     => gmdate('Y-m-d H:i:s'),
            'type'           => 'full',
            'database'       => ['table_prefix' => 'wp_', 'tables_count' => 1],
            'files'          => ['total_files' => 1, 'uncompressed_bytes' => 10],
            'source_site'    => ['url' => 'http://preview-target-test.org', 'root_path' => 'D:/old-site'],
        ];
        $zip->addFromString('manifest.json', json_encode($manifest));
        $zip->addFromString('database.sql', "SELECT 1;\n");
        $zip->close();

        // 10c. Standalone deploy_slice phase=search_replace
        // First initialize deployment state in installer session
        $this->execInstallerAction($installerScript, 'deploy_slice', [
            'package_file' => $mockPkgName,
            'phase'        => 'init',
            'db_host'      => DB_HOST,
            'db_name'      => DB_NAME,
            'db_user'      => DB_USER,
            'db_pass'      => DB_PASSWORD,
            'db_prefix'    => 'wp_',
            'source_url'   => 'http://preview-target-test.org',
            'dest_url'     => 'https://preview-destination.org',
        ], true, $csrf);

        $srRes = $this->execInstallerAction($installerScript, 'deploy_slice', [
            'package_file' => $mockPkgName,
            'phase'        => 'search_replace',
        ], true, $csrf);
        $this->assert('Standalone installer deploy_slice phase=search_replace succeeds', ($srRes['data']['success'] ?? false) === true);
        $this->assert('Standalone search_replace reaches done=true', ($srRes['data']['done'] ?? false) === true);
        $this->assert('Standalone search_replace sets next_phase=configure_wp', ($srRes['data']['next_phase'] ?? '') === 'configure_wp');

        // 10d. Standalone deploy_slice phase=verify_migration
        // verify_migration now structurally verifies wp-config.php; provide one carrying the destination credentials
        file_put_contents(
            $this->testDir . '/wp-config.php',
            "<?php\ndefine( 'DB_NAME', " . var_export(DB_NAME, true) . " );\ndefine( 'DB_USER', " . var_export(DB_USER, true) . " );\n"
            . "define( 'DB_PASSWORD', " . var_export(DB_PASSWORD, true) . " );\ndefine( 'DB_HOST', " . var_export(DB_HOST, true) . " );\n\$table_prefix = 'wp_';\n"
        );
        $verSliceRes = $this->execInstallerAction($installerScript, 'deploy_slice', [
            'package_file' => $mockPkgName,
            'phase'        => 'verify_migration',
        ], true, $csrf);
        $this->assert('Standalone installer deploy_slice phase=verify_migration succeeds', ($verSliceRes['data']['success'] ?? false) === true);
        $this->assert('Standalone verify_migration contains structured report', isset($verSliceRes['data']['verification']['summary']));
        $this->assert('Standalone verify_migration sets next_phase=cleanup', ($verSliceRes['data']['next_phase'] ?? '') === 'cleanup');

        // 10e. Standalone migration_verify action
        $verActRes = $this->execInstallerAction($installerScript, 'migration_verify', [
            'db_host'   => DB_HOST,
            'db_name'   => DB_NAME,
            'db_user'   => DB_USER,
            'db_pass'   => DB_PASSWORD,
            'db_prefix' => 'wp_',
            'dest_url'  => site_url(),
        ], true, $csrf);
        $this->assert('Standalone installer action=migration_verify succeeds (200)', ($verActRes['data']['success'] ?? false) === true);
        $this->assert('Standalone action=migration_verify returns verification payload', isset($verActRes['data']['verification']['checks']));

        @unlink($installerScript);
    }

    private function getOrCreateUser(string $username, string $role): int
    {
        $user = get_user_by('login', $username);
        if ($user) {
            $user->set_role($role);
            return $user->ID;
        }
        $userId = (int) wp_create_user($username, 'Password123!', "{$username}@example.com");
        $u = new \WP_User($userId);
        $u->set_role($role);
        return $userId;
    }

    private function execInstallerAction(string $scriptPath, string $action, array $postData = [], bool $authenticated = false, string $csrfToken = ''): array
    {
        $cmd = ['action' => $action];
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
        fclose($pipes[0]); fclose($pipes[1]); fclose($pipes[2]);
        $exitCode = proc_close($process);

        @unlink($runnerScript);

        $json = null;
        if (preg_match('/\{[\s\S]*\}/', $stdout, $matches)) {
            $json = json_decode($matches[0], true);
        }

        return [
            'code'   => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'data'   => $json,
        ];
    }
}

// Execute test suite when run via wp eval-file
$suite = new Batch8TestSuite();
$suite->run();
