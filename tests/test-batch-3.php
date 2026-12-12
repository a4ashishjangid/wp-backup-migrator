<?php
/**
 * WP Backup & Migrator - Batch 3 Automated Test Suite
 *
 * Verifies Database Discovery, Table Selection & Validation, Schema Exporter,
 * Streaming Data Exporter, Escaping & Binary Handling, Chunking & Continuation,
 * Concurrency Locking, REST Endpoints, Source Database Safety, and Regressions.
 *
 * Run via: wp eval-file tests/test-batch-3.php --path="D:\wamp64\www\wp-test"
 */

namespace WBM\Tests;

if (!defined('WBM_TESTING')) {
    define('WBM_TESTING', true);
}

use WBM\Database\TableManager;
use WBM\Database\DatabaseLock;
use WBM\Database\ExportState;
use WBM\Database\SchemaExporter;
use WBM\Database\DataExporter;
use WBM\Database\DatabaseExporter;
use WBM\API\RestController;
use WBM\Core\Requirements;
use WP_REST_Request;
use WP_REST_Server;

defined('ABSPATH') || exit;

class Batch3TestSuite
{
    private $passed = 0;
    private $failed = 0;
    private $results = [];
    private $testTable = '';
    private $emptyTable = '';

    public function run()
    {
        echo "========================================================\n";
        echo " WP Backup & Migrator - Batch 3 Test Suite\n";
        echo "========================================================\n\n";

        try {
            $this->setupFixtures();

            $this->testTableDiscovery();
            $this->testTableValidationAndSanitization();
            $this->testSchemaExporter();
            $this->testDataExporterFormattingAndEscaping();
            $this->testEmptyTableHandling();
            $this->testChunkingAndContinuation();
            $this->testDatabaseLockingAndCollision();
            $this->testRestoreOrientedSqlExecution();
            $this->testRestEndpointsAndAuth();
            $this->testSourceDatabaseSafety();
            $this->testBatch1And2Regression();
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
        $prefix = isset($wpdb->prefix) ? $wpdb->prefix : 'wp_';
        $this->testTable = $prefix . 'wbm_test_chunking_' . bin2hex(random_bytes(4));
        $this->emptyTable = $prefix . 'wbm_test_empty_' . bin2hex(random_bytes(4));

        // Create temporary test table with 1,200 rows for chunking tests
        $wpdb->query("CREATE TABLE `{$this->testTable}` (
            `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            `title` varchar(255) NOT NULL,
            `content` longtext,
            `val_int` int(11) DEFAULT NULL,
            `val_float` double DEFAULT NULL,
            `val_bin` blob,
            `created_at` datetime NOT NULL,
            PRIMARY KEY (`id`),
            KEY `title_idx` (`title`(191))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Insert 1,200 rows in batches
        $rows = [];
        for ($i = 1; $i <= 1200; $i++) {
            $title = "Item {$i} with symbols and hash #";
            $content = "Multi-line content\nLine 2 for item {$i}";
            $valInt = ($i % 5 === 0) ? "NULL" : ($i * 10);
            $valFloat = ($i % 7 === 0) ? "NULL" : ($i * 1.5);
            $valBin = ($i === 1) ? "0x" . bin2hex("binary\0data") : "NULL";
            $date = gmdate('Y-m-d H:i:s');

            $rows[] = "('{$title}', '{$content}', {$valInt}, {$valFloat}, {$valBin}, '{$date}')";

            if (count($rows) >= 200) {
                $wpdb->query("INSERT INTO `{$this->testTable}` (`title`, `content`, `val_int`, `val_float`, `val_bin`, `created_at`) VALUES " . implode(',', $rows));
                $rows = [];
            }
        }
        if (!empty($rows)) {
            $wpdb->query("INSERT INTO `{$this->testTable}` (`title`, `content`, `val_int`, `val_float`, `val_bin`, `created_at`) VALUES " . implode(',', $rows));
        }

        // Create empty table
        $wpdb->query("CREATE TABLE `{$this->emptyTable}` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `note` varchar(100) DEFAULT NULL,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    private function cleanupFixtures()
    {
        global $wpdb;
        if (!empty($this->testTable)) {
            $wpdb->query("DROP TABLE IF EXISTS `{$this->testTable}`");
        }
        if (!empty($this->emptyTable)) {
            $wpdb->query("DROP TABLE IF EXISTS `{$this->emptyTable}`");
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
        $items = @scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->deleteDirRecursively($path);
            }
        }
        @rmdir($dir);
    }

    private function testTableDiscovery()
    {
        $tables = TableManager::discoverTables();

        $this->assert(
            'Table discovery returns non-empty array',
            is_array($tables) && count($tables) > 0,
            'Expected discovered tables'
        );

        $tableNames = array_column($tables, 'name');

        global $wpdb;
        $prefix = isset($wpdb->prefix) ? $wpdb->prefix : 'wp_';
        $coreOptions = $prefix . 'options';
        $corePosts = $prefix . 'posts';

        $this->assert(
            'Core table wp_options discovered and marked is_core=true',
            in_array($coreOptions, $tableNames, true),
            'wp_options must be in discovered tables'
        );

        foreach ($tables as $t) {
            if ($t['name'] === $coreOptions) {
                $this->assert(
                    'wp_options is flagged is_core=true',
                    $t['is_core'] === true,
                    'is_core must be true for wp_options'
                );
                $this->assert(
                    'wp_options has_prefix=true',
                    $t['has_prefix'] === true,
                    'has_prefix must be true for wp_options'
                );
                $this->assert(
                    'wp_options is_view=false',
                    $t['is_view'] === false,
                    'is_view must be false'
                );
            }
        }
    }

    private function testTableValidationAndSanitization()
    {
        global $wpdb;
        $prefix = isset($wpdb->prefix) ? $wpdb->prefix : 'wp_';
        $optionsTable = $prefix . 'options';

        $requested = [
            $optionsTable,
            'nonexistent_table_xyz',
            "{$optionsTable}; DROP TABLE users;",
            '../escaped/table',
            $this->testTable,
        ];

        $validated = TableManager::validateTables($requested);

        $this->assert(
            'Valid tables pass validation',
            in_array($optionsTable, $validated, true) && in_array($this->testTable, $validated, true),
            'Valid tables must be present'
        );

        $this->assert(
            'Nonexistent table is rejected',
            !in_array('nonexistent_table_xyz', $validated, true),
            'Nonexistent table must be stripped'
        );

        $this->assert(
            'SQL injection table name is rejected',
            !in_array("{$optionsTable}; DROP TABLE users;", $validated, true),
            'Injection string must be rejected'
        );

        $this->assert(
            'Path traversal table name is rejected',
            !in_array('../escaped/table', $validated, true),
            'Traversal name must be rejected'
        );
    }

    private function testSchemaExporter()
    {
        global $wpdb;
        $prefix = isset($wpdb->prefix) ? $wpdb->prefix : 'wp_';
        $optionsTable = $prefix . 'options';

        $exporter = new SchemaExporter();
        $memStream = fopen('php://memory', 'r+');

        $exporter->exportHeader($memStream, 'test_db');
        $exporter->exportTableSchema($memStream, $optionsTable);
        $exporter->exportSchemaEndMarker($memStream);

        rewind($memStream);
        $sql = stream_get_contents($memStream);
        fclose($memStream);

        $this->assert(
            'Schema export contains FOREIGN_KEY_CHECKS=0',
            strpos($sql, 'SET FOREIGN_KEY_CHECKS=0;') !== false,
            'Must disable foreign key checks'
        );

        $this->assert(
            'Schema export contains DROP TABLE IF EXISTS for table',
            strpos($sql, "DROP TABLE IF EXISTS `{$optionsTable}`;") !== false,
            'Must contain drop table statement'
        );

        $this->assert(
            'Schema export contains CREATE TABLE statement',
            strpos($sql, "CREATE TABLE `{$optionsTable}`") !== false,
            'Must contain create table statement'
        );

        $this->assert(
            'Schema export ends with ADR-011 schema end marker',
            strpos($sql, SchemaExporter::SCHEMA_END_MARKER) !== false,
            'Must contain schema end marker'
        );
    }

    private function testDataExporterFormattingAndEscaping()
    {
        $exporter = new DataExporter();

        $this->assert(
            'formatSqlValue null returns NULL',
            $exporter->formatSqlValue(null) === 'NULL',
            'Null must format as NULL'
        );

        $this->assert(
            'formatSqlValue integer returns bare integer',
            $exporter->formatSqlValue(42) === '42',
            'Integer must format as bare number'
        );

        $this->assert(
            'formatSqlValue float returns bare float',
            $exporter->formatSqlValue(3.1415) === '3.1415',
            'Float must format as bare number'
        );

        $escapedString = $exporter->formatSqlValue("O'Reilly \\ test");
        $this->assert(
            'formatSqlValue string escapes quotes and backslashes',
            strpos($escapedString, "\\'") !== false || strpos($escapedString, "''") !== false,
            'Quotes must be escaped safely'
        );

        $binValue = $exporter->formatSqlValue("bin\0ary");
        $this->assert(
            'formatSqlValue binary string with null byte returns hex literal',
            strpos($binValue, '0x') === 0,
            'Binary string with null byte must format as 0x hex'
        );

        // Column-type-aware formatting checks (addressing type-invariance and numeric string preservation)
        $stringMeta = ['name' => 'code', 'type' => 'varchar(50)', 'category' => 'string', 'nullable' => true];
        $this->assert(
            'formatSqlValue preserves string "00123" with quotes (not numeric)',
            $exporter->formatSqlValue('00123', $stringMeta) === "'00123'",
            'String "00123" must be quoted and retain leading zeros'
        );

        $this->assert(
            'formatSqlValue preserves literal string "NULL" with quotes (not SQL NULL)',
            $exporter->formatSqlValue('NULL', $stringMeta) === "'NULL'",
            'String "NULL" must be quoted and distinct from SQL NULL'
        );

        $this->assert(
            'formatSqlValue preserves string "1.25" with quotes (not float)',
            $exporter->formatSqlValue('1.25', $stringMeta) === "'1.25'",
            'String "1.25" must be quoted'
        );

        $numericMeta = ['name' => 'big_id', 'type' => 'bigint(20)', 'category' => 'numeric', 'nullable' => false];
        $this->assert(
            'formatSqlValue outputs BIGINT beyond PHP int precision as exact bare number',
            $exporter->formatSqlValue('9223372036854775800', $numericMeta) === '9223372036854775800',
            'BIGINT must format as bare number string without float conversion'
        );

        $binaryMeta = ['name' => 'data', 'type' => 'blob', 'category' => 'binary', 'nullable' => true];
        $this->assert(
            'formatSqlValue serializes binary data without null bytes as 0x hex literal',
            $exporter->formatSqlValue('plaintext', $binaryMeta) === '0x' . bin2hex('plaintext'),
            'Binary column must format as hex literal even without null bytes'
        );

        $this->assert(
            'formatSqlValue formats true null as bare NULL regardless of column type',
            $exporter->formatSqlValue(null, $stringMeta) === 'NULL' && $exporter->formatSqlValue(null, $binaryMeta) === 'NULL',
            'True null must format as bare NULL'
        );
    }

    private function testEmptyTableHandling()
    {
        $exporter = new DataExporter();
        $memStream = fopen('php://memory', 'r+');

        $result = $exporter->exportTableChunk($memStream, $this->emptyTable, 0, 500);

        rewind($memStream);
        $sql = stream_get_contents($memStream);
        fclose($memStream);

        $this->assert(
            'Empty table returns 0 rows exported and has_more=false',
            $result['rows_exported'] === 0 && $result['has_more'] === false,
            'Expected 0 rows and false has_more'
        );

        $this->assert(
            'Empty table exports comment notice without invalid INSERT statement',
            strpos($sql, "empty (0 rows)") !== false && strpos($sql, "INSERT INTO") === false,
            'Must not write broken INSERT statement for empty table'
        );
    }

    private function testChunkingAndContinuation()
    {
        $exporter = new DataExporter();
        $memStream = fopen('php://memory', 'r+');

        // Chunk 1: rows 0 to 500
        $chunk1 = $exporter->exportTableChunk($memStream, $this->testTable, 0, 500);
        $this->assert(
            'Chunk 1 exports 500 rows with has_more=true',
            $chunk1['rows_exported'] === 500 && $chunk1['has_more'] === true,
            'Expected 500 rows and true has_more'
        );

        // Chunk 2: rows 500 to 1000 using keyset cursor
        $chunk2 = $exporter->exportTableChunk($memStream, $this->testTable, 500, 500, $chunk1['last_pk']);
        $this->assert(
            'Chunk 2 exports 500 rows with has_more=true',
            $chunk2['rows_exported'] === 500 && $chunk2['has_more'] === true,
            'Expected 500 rows and true has_more'
        );

        // Chunk 3: rows 1000 to 1200 using keyset cursor
        $chunk3 = $exporter->exportTableChunk($memStream, $this->testTable, 1000, 500, $chunk2['last_pk']);
        $this->assert(
            'Chunk 3 exports remaining 200 rows with has_more=false',
            $chunk3['rows_exported'] === 200 && $chunk3['has_more'] === false,
            'Expected 200 rows and false has_more'
        );

        $totalExported = $chunk1['rows_exported'] + $chunk2['rows_exported'] + $chunk3['rows_exported'];
        $this->assert(
            'Total chunked rows equals exact fixture row count (1200)',
            $totalExported === 1200,
            'Expected exactly 1200 total rows'
        );

        fclose($memStream);
    }

    private function testDatabaseLockingAndCollision()
    {
        $token = ExportState::generateToken();
        $lock1 = new DatabaseLock($token);

        $acquired1 = $lock1->acquire(0);
        $this->assert(
            'DatabaseLock acquires successfully',
            $acquired1 === true,
            'First lock acquisition must succeed'
        );

        $lock2 = new DatabaseLock($token);
        $acquired2 = $lock2->acquire(0);
        $this->assert(
            'Concurrent DatabaseLock on same token fails (collision prevented)',
            $acquired2 === false,
            'Second lock on same token must fail'
        );

        $lock1->release();

        $acquiredAfter = $lock2->acquire(0);
        $this->assert(
            'DatabaseLock can be acquired after previous release',
            $acquiredAfter === true,
            'Subsequent acquisition must succeed'
        );

        $lock2->release();
    }

    private function testRestEndpointsAndAuth()
    {
        $controller = new RestController();
        $routes = rest_get_server()->get_routes();

        $this->assert(
            'REST route /database/tables is registered',
            isset($routes['/wp-backup-migrator/v1/database/tables']),
            'Route must be registered'
        );

        $this->assert(
            'REST route /database/export/start is registered',
            isset($routes['/wp-backup-migrator/v1/database/export/start']),
            'Route must be registered'
        );

        $this->assert(
            'REST route /database/export/slice is registered',
            isset($routes['/wp-backup-migrator/v1/database/export/slice']),
            'Route must be registered'
        );

        $this->assert(
            'REST route /database/export/status is registered',
            isset($routes['/wp-backup-migrator/v1/database/export/status']),
            'Route must be registered'
        );

        $this->assert(
            'REST route /database/export/download is registered',
            isset($routes['/wp-backup-migrator/v1/database/export/download']),
            'Route must be registered'
        );

        // Check permission callback rejects unauthenticated
        wp_set_current_user(0);
        $req = new WP_REST_Request('POST', '/wp-backup-migrator/v1/database/export/start');
        $this->assert(
            'Unauthenticated request to /database/export/start is rejected',
            is_wp_error($controller->checkPermissions($req)),
            'Must return WP_Error for unauthenticated'
        );

        $dlReq = new WP_REST_Request('GET', '/wp-backup-migrator/v1/database/export/download');
        $dlReq->set_param('token', '0123456789abcdef0123456789abcdef');
        $this->assert(
            'Unauthenticated request to /database/export/download is rejected',
            is_wp_error($controller->checkPermissions($dlReq)),
            'Must return WP_Error for unauthenticated download'
        );

        // Authorized administrator start request
        wp_set_current_user(1);
        $startReq = new WP_REST_Request('POST', '/wp-backup-migrator/v1/database/export/start');
        $startReq->set_body_params([
            'tables'         => [$this->emptyTable],
            'budget_seconds' => 10.0,
        ]);

        $res = $controller->startDatabaseExport($startReq);
        $this->assert(
            'Authorized export start returns valid response',
            !is_wp_error($res) && $res->get_status() === 200,
            'Expected 200 OK for export start'
        );

        $data = $res->get_data();
        $this->assert(
            'Export response contains token and status',
            isset($data['token'], $data['status'], $data['total_tables']),
            'Response payload structure invalid'
        );

        // Test download endpoint security matrix
        // A. Traversal / Malicious token format rejected
        $badReq = new WP_REST_Request('GET', '/wp-backup-migrator/v1/database/export/download');
        $badReq->set_param('token', '../../etc/passwd');
        $badRes = $controller->downloadDatabaseExport($badReq);
        $this->assert(
            'Path traversal in download token is blocked with invalid_token',
            is_wp_error($badRes) && $badRes->get_error_code() === 'invalid_token',
            'Must reject malicious token format'
        );

        // B. Nonexistent / expired token rejected
        $expiredReq = new WP_REST_Request('GET', '/wp-backup-migrator/v1/database/export/download');
        $expiredReq->set_param('token', '00000000000000000000000000000000');
        $expiredRes = $controller->downloadDatabaseExport($expiredReq);
        $this->assert(
            'Nonexistent or expired token is rejected with export_not_found',
            is_wp_error($expiredRes) && $expiredRes->get_error_code() === 'export_not_found',
            'Must return 404 for nonexistent token'
        );

        // C. Incomplete export blocked from downloading
        $incompleteToken = ExportState::generateToken();
        $incompleteState = ExportState::createInitialState($incompleteToken, 1, [$this->emptyTable], 'test.sql', 0);
        $incompleteState['status'] = 'exporting';
        ExportState::save($incompleteToken, $incompleteState);

        $incReq = new WP_REST_Request('GET', '/wp-backup-migrator/v1/database/export/download');
        $incReq->set_param('token', $incompleteToken);
        $incRes = $controller->downloadDatabaseExport($incReq);
        $this->assert(
            'Incomplete export download is rejected with export_not_ready',
            is_wp_error($incRes) && $incRes->get_error_code() === 'export_not_ready',
            'Incomplete export must not be downloadable'
        );
        ExportState::delete($incompleteToken);

        // D. Cross-user access blocked (User 2 requesting User 1 export)
        $createdTempUser2 = false;
        $user2Id = 2;
        if (!get_userdata($user2Id)) {
            $tmpUid = wp_create_user('wbm_test_user2_' . wp_generate_password(4, false), wp_generate_password(12, true), 'wbm_b3_u2_' . time() . '@example.org');
            if (!is_wp_error($tmpUid) && $tmpUid > 0) {
                $user2Id = (int) $tmpUid;
                $createdTempUser2 = true;
            }
        }
        wp_set_current_user($user2Id);
        $crossReq = new WP_REST_Request('GET', '/wp-backup-migrator/v1/database/export/download');
        $crossReq->set_param('token', $data['token']);
        $crossRes = $controller->downloadDatabaseExport($crossReq);
        $this->assert(
            'Cross-user access to export download is blocked with export_not_found',
            is_wp_error($crossRes) && $crossRes->get_error_code() === 'export_not_found',
            'User 2 must not be able to download User 1 export'
        );

        // Revert to User 1
        wp_set_current_user(1);
        if ($createdTempUser2) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
            wp_delete_user($user2Id);
        }

        // E. Authorized owner download succeeds
        $downloadReq = new WP_REST_Request('GET', '/wp-backup-migrator/v1/database/export/download');
        $downloadReq->set_param('token', $data['token']);
        $downloadRes = $controller->downloadDatabaseExport($downloadReq);

        $this->assert(
            'Authorized download request for completed export succeeds',
            !is_wp_error($downloadRes) && is_array($downloadRes->get_data()) && !empty($downloadRes->get_data()['success']),
            'Download request must return success'
        );

        // Clean up transient
        if (isset($data['token'])) {
            ExportState::delete($data['token']);
        }
    }

    private function testRestoreOrientedSqlExecution()
    {
        global $wpdb;
        $prefix = isset($wpdb->prefix) ? $wpdb->prefix : 'wp_';
        $sourceTable = $prefix . 'wbm_test_restore_src_' . bin2hex(random_bytes(4));
        $restoredTable = $prefix . 'wbm_test_restore_dst_' . bin2hex(random_bytes(4));

        try {
            // 1. Create source table with diverse column types
            $wpdb->query("CREATE TABLE `{$sourceTable}` (
                `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `varchar_num` varchar(50) NOT NULL,
                `varchar_null_str` varchar(50) NOT NULL,
                `val_decimal` decimal(10,2) NOT NULL,
                `val_bigint` bigint(20) NOT NULL,
                `val_text` text NOT NULL,
                `val_blob` blob NOT NULL,
                `val_null` varchar(50) DEFAULT NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            $rawBlob = chr(0) . chr(1) . chr(2) . "hello\0world" . chr(255);
            $specialText = "Line 1\nQuotes: 'single' and \"double\"\nBackslash: \\ path\\to\\file";

            $wpdb->insert($sourceTable, [
                'varchar_num'      => '00123',
                'varchar_null_str' => 'NULL',
                'val_decimal'      => '123.45',
                'val_bigint'       => '9223372036854775800',
                'val_text'         => $specialText,
                'val_blob'         => $rawBlob,
                'val_null'         => null,
            ]);

            // 2. Export table using DatabaseExporter
            $token = ExportState::generateToken();
            $exportDir = DatabaseExporter::getExportDirectory();
            $outputFile = $exportDir . '/' . $token . '.sql';
            $state = ExportState::createInitialState($token, 1, [$sourceTable], $outputFile, 1);

            $exporter = new DatabaseExporter();
            while ($state['status'] !== 'completed' && $state['status'] !== 'failed') {
                $exporter->executeSlice($state, 10.0);
            }

            $this->assert(
                'Restore test export completed successfully',
                $state['status'] === 'completed' && file_exists($outputFile),
                'State must be completed and SQL file must exist'
            );

            // 3. Inspect generated SQL content
            $sqlContent = file_get_contents($outputFile);

            $this->assert(
                'Exported SQL contains quoted string "00123" (preserves leading zero)',
                strpos($sqlContent, "'00123'") !== false,
                'Must export 00123 as string literal'
            );

            $this->assert(
                'Exported SQL contains quoted string "NULL" (preserves string value)',
                strpos($sqlContent, "'NULL'") !== false,
                'Must export literal NULL as string literal'
            );

            $this->assert(
                'Exported SQL contains bare decimal 123.45',
                strpos($sqlContent, "123.45") !== false,
                'Must export decimal as bare number'
            );

            $this->assert(
                'Exported SQL contains exact BIGINT 9223372036854775800',
                strpos($sqlContent, "9223372036854775800") !== false,
                'Must export BIGINT without precision loss'
            );

            $this->assert(
                'Exported SQL contains hex literal 0x... for blob data',
                strpos($sqlContent, '0x' . bin2hex($rawBlob)) !== false,
                'Must export binary column as hex literal'
            );

            // 4. Restore: Replace source table name with destination table name and execute
            $restoredSql = str_replace($sourceTable, $restoredTable, $sqlContent);

            $lines = explode("\n", $restoredSql);
            $queryBuffer = '';
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || strpos($trimmed, '--') === 0 || strpos($trimmed, '/*') === 0) {
                    continue;
                }
                $queryBuffer .= $line . "\n";
                if (substr(rtrim($trimmed), -1) === ';') {
                    $wpdb->query($queryBuffer);
                    $queryBuffer = '';
                }
            }

            // 5. Query restored table and assert exact value and type equality
            $restoredRow = $wpdb->get_row("SELECT * FROM `{$restoredTable}` WHERE `id` = 1");

            $this->assert(
                'Restored table row exists',
                $restoredRow !== null,
                'Restored row must exist'
            );

            if ($restoredRow) {
                $this->assert(
                    'Restored VARCHAR "00123" retains string type and leading zeros',
                    (string) $restoredRow->varchar_num === '00123',
                    'Leading zeros must be preserved upon restoration'
                );

                $this->assert(
                    'Restored VARCHAR "NULL" is literal string and not SQL NULL',
                    (string) $restoredRow->varchar_null_str === 'NULL' && $restoredRow->varchar_null_str !== null,
                    'String "NULL" must be restored as string, not database NULL'
                );

                $this->assert(
                    'Restored DECIMAL value matches exactly 123.45',
                    (float) $restoredRow->val_decimal === 123.45,
                    'Decimal value must match 123.45'
                );

                $this->assert(
                    'Restored BIGINT matches exact 9223372036854775800',
                    (string) $restoredRow->val_bigint === '9223372036854775800',
                    'BIGINT precision must be preserved'
                );

                $this->assert(
                    'Restored TEXT preserves newlines, quotes, and backslashes',
                    $restoredRow->val_text === $specialText,
                    'Text with quotes, newlines, and backslashes must match exactly'
                );

                $this->assert(
                    'Restored BLOB matches exact original binary byte sequence',
                    $restoredRow->val_blob === $rawBlob,
                    'Binary data with null bytes must match byte-for-byte'
                );

                $this->assert(
                    'Restored NULL column value is strictly null',
                    $restoredRow->val_null === null,
                    'Null column must remain null'
                );
            }

            // Cleanup export file
            if (file_exists($outputFile)) {
                @unlink($outputFile);
            }
        } finally {
            $wpdb->query("DROP TABLE IF EXISTS `{$sourceTable}`");
            $wpdb->query("DROP TABLE IF EXISTS `{$restoredTable}`");
        }
    }

    private function testSourceDatabaseSafety()
    {
        global $wpdb;

        // Verify source fixture table still contains exact 1,200 rows after export operations
        $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$this->testTable}`");

        $this->assert(
            'Source database table rows unchanged after export (1200 rows preserved)',
            $count === 1200,
            'Source rows must remain exactly 1200'
        );
    }

    private function testBatch1And2Regression()
    {
        // Batch 1 Diagnostics
        $diagnostics = Requirements::getDiagnostics();
        $this->assert(
            'Batch 1 diagnostics remain functional',
            isset($diagnostics['status'], $diagnostics['foundation_extensions']),
            'Diagnostics structure must remain intact'
        );

        // Batch 2 Scanner REST Routes
        $routes = rest_get_server()->get_routes();
        $this->assert(
            'Batch 2 /scan/start route remains registered',
            isset($routes['/wp-backup-migrator/v1/scan/start']),
            '/scan/start must be registered'
        );
    }
}

$suite = new Batch3TestSuite();
$success = $suite->run();
exit($success ? 0 : 1);
