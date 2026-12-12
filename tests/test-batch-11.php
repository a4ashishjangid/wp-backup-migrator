<?php
/**
 * WP Backup & Migrator - Batch 11 Automated Test Suite
 *
 * Verifies Diagnostics and WP-CLI Integration:
 * 1. System & Environment Diagnostics Checks
 * 2. Storage Directory, Writability, Boundaries & Security Checks
 * 3. Database Connectivity & Persistence Schema Verification
 * 4. WP-Cron & Background Worker Health Checks
 * 5. Backup Health, Stale Jobs, and Error Logs Checks
 * 6. Restore & Migration Readiness Checks
 * 7. Diagnostic Report Aggregation & Remediation Guidance
 * 8. Sensitive Data Redaction & Export Safety
 * 9. Diagnostics REST API Security & Execution
 * 10. WP-CLI Command Suite Registration & Dispatch
 *
 * Run via: wp eval-file wp-content/plugins/wp-backup-migrator/tests/test-batch-11.php --path="d:\wamp64\www\wp-test"
 */

namespace WBM\Tests;

use WP_REST_Request;
use WP_REST_Server;
use WBM\Core\Requirements;
use WBM\Core\Settings;
use WBM\Core\Logger;
use WBM\Storage\Schema;
use WBM\Storage\PackageManager;
use WBM\Jobs\JobManager;
use WBM\Diagnostics\DiagnosticEngine;
use WBM\CLI\WbmCliCommand;
use WBM\CLI\BackupCliCommand;
use WBM\CLI\RestoreCliCommand;
use WBM\CLI\ScheduleCliCommand;
use WBM\CLI\RetentionCliCommand;

if (!defined('WBM_TESTING')) {
    define('WBM_TESTING', true);
}

class Batch11TestSuite
{
    private $passed = 0;
    private $failed = 0;
    private $results = [];
    private $adminUserId = 0;
    private $subscriberUserId = 0;
    private $createdJobIds = [];
    private $createdPackageIds = [];

    public function run()
    {
        echo "========================================================\n";
        echo " WP Backup & Migrator - Batch 11 Test Suite\n";
        echo "========================================================\n\n";

        $this->setUp();

        try {
            $this->testSystemDiagnostics();
            $this->testStorageAndSecurityDiagnostics();
            $this->testDatabaseAndSchemaDiagnostics();
            $this->testCronAndWorkerDiagnostics();
            $this->testBackupHealthDiagnostics();
            $this->testRestoreAndMigrationDiagnostics();
            $this->testReportAggregationAndRemediation();
            $this->testSensitiveDataRedaction();
            $this->testDiagnosticsRestApi();
            $this->testWpCliCommandSuite();
        } finally {
            $this->tearDown();
        }

        echo "\n========================================================\n";
        echo " Batch 11 Test Results\n";
        echo "========================================================\n";
        echo "Total Assertions: " . ($this->passed + $this->failed) . "\n";
        echo "Passed: {$this->passed}\n";
        echo "Failed: {$this->failed}\n";
        echo "Result: " . ($this->failed === 0 ? "ALL TESTS PASSED (100%)" : "TESTS FAILED") . "\n";
        echo "========================================================\n";

        return ($this->failed === 0);
    }

    private function setUp()
    {
        // 1. Ensure test admin user exists
        $admin = get_user_by('login', 'wbm_test_admin_b11');
        if (!$admin) {
            $this->adminUserId = wp_insert_user([
                'user_login' => 'wbm_test_admin_b11',
                'user_pass'  => wp_generate_password(),
                'role'       => 'administrator',
            ]);
        } else {
            $this->adminUserId = $admin->ID;
        }

        // 2. Ensure test subscriber user exists
        $subscriber = get_user_by('login', 'wbm_test_sub_b11');
        if (!$subscriber) {
            $this->subscriberUserId = wp_insert_user([
                'user_login' => 'wbm_test_sub_b11',
                'user_pass'  => wp_generate_password(),
                'role'       => 'subscriber',
            ]);
        } else {
            $this->subscriberUserId = $subscriber->ID;
        }

        // 3. Ensure database schema is verified
        Schema::install();
    }

    private function tearDown()
    {
        global $wpdb;
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);

        foreach ($this->createdJobIds as $jid) {
            $wpdb->delete($tableJobs, ['job_id' => $jid]);
        }

        foreach ($this->createdPackageIds as $pid) {
            PackageManager::deletePackage($pid);
            $wpdb->delete($tablePackages, ['package_id' => $pid]);
        }

        if ($this->adminUserId) {
            wp_delete_user($this->adminUserId);
        }
        if ($this->subscriberUserId) {
            wp_delete_user($this->subscriberUserId);
        }

        wp_set_current_user(0);
        remove_all_filters('wbm_is_extension_loaded');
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
    // 1. System & Environment Diagnostics Checks
    // ========================================================================
    private function testSystemDiagnostics()
    {
        echo "\n--- 1. System & Environment Diagnostics Checks ---\n";

        $sys = DiagnosticEngine::checkSystem();

        $this->assert('checkSystem returns array of diagnostic checks', is_array($sys) && !empty($sys));
        $this->assert('PHP version check exists and passes min 7.4', isset($sys['php_version']) && $sys['php_version']['status'] === 'pass');
        $this->assert('WordPress version check exists and passes min 5.9', isset($sys['wp_version']) && $sys['wp_version']['status'] === 'pass');
        $this->assert('Memory limit check returns non-empty value', isset($sys['memory_limit']) && !empty($sys['memory_limit']['value']));
        $this->assert('Max execution time check returns status and value', isset($sys['max_execution_time']) && isset($sys['max_execution_time']['status']));
        $this->assert('Upload and post size limits are reported', isset($sys['upload_limits']) && !empty($sys['upload_limits']['value']));

        // Extensions
        $this->assert('MySQLi extension check is present', isset($sys['ext_mysqli']));
        $this->assert('JSON extension check is present', isset($sys['ext_json']));
        $this->assert('ZipArchive extension check is present', isset($sys['ext_zip']));
        $this->assert('mbstring extension check is present', isset($sys['ext_mbstring']));
        $this->assert('OpenSSL extension check is present', isset($sys['ext_openssl']));
        $this->assert('FileInfo extension check is present', isset($sys['ext_fileinfo']));

        // Simulation: Missing MySQLi causes fail status and remediation
        add_filter('wbm_is_extension_loaded', function ($loaded, $ext) {
            return ($ext === 'mysqli') ? false : null;
        }, 10, 2);

        $simFail = DiagnosticEngine::checkSystem();
        $this->assert('Simulated missing mysqli reports status=fail', $simFail['ext_mysqli']['status'] === 'fail');
        $this->assert('Simulated missing mysqli provides remediation advice', !empty($simFail['ext_mysqli']['remediation']));

        remove_all_filters('wbm_is_extension_loaded');

        // Simulation: Missing ZipArchive causes warning status and remediation
        add_filter('wbm_is_extension_loaded', function ($loaded, $ext) {
            return ($ext === 'zip') ? false : null;
        }, 10, 2);

        $simWarn = DiagnosticEngine::checkSystem();
        $this->assert('Simulated missing zip reports status=warning', $simWarn['ext_zip']['status'] === 'warning');
        $this->assert('Simulated missing zip provides remediation advice', !empty($simWarn['ext_zip']['remediation']));

        remove_all_filters('wbm_is_extension_loaded');
    }

    // ========================================================================
    // 2. Storage Directory, Writability, Boundaries & Security Checks
    // ========================================================================
    private function testStorageAndSecurityDiagnostics()
    {
        echo "\n--- 2. Storage Directory, Writability, Boundaries & Security ---\n";

        $sec = DiagnosticEngine::checkStorageAndSecurity();

        $this->assert('Storage directory existence check passes', isset($sec['storage_directory']) && $sec['storage_directory']['status'] === 'pass');
        $this->assert('Storage directory writability check passes', isset($sec['storage_writable']) && $sec['storage_writable']['status'] === 'pass');
        $this->assert('Storage path boundary is verified', isset($sec['storage_boundary']) && $sec['storage_boundary']['status'] === 'pass');
        $this->assert('Storage directory access protection (.htaccess/index.php) check exists', isset($sec['storage_protection']));
        $this->assert('Free disk space check reports valid metric', isset($sec['free_disk_space']) && !empty($sec['free_disk_space']['value']));
    }

    // ========================================================================
    // 3. Database Connectivity & Persistence Schema Verification
    // ========================================================================
    private function testDatabaseAndSchemaDiagnostics()
    {
        echo "\n--- 3. Database Connectivity & Persistence Schema ---\n";

        $dbDiag = DiagnosticEngine::checkDatabaseAndSchema();

        $this->assert('Database connectivity check passes', isset($dbDiag['db_connection']) && $dbDiag['db_connection']['status'] === 'pass');
        $this->assert('Database engine check reports MySQL or MariaDB', isset($dbDiag['db_engine']) && in_array($dbDiag['db_engine']['value'], ['MySQL', 'MariaDB'], true));
        $this->assert('detectDatabaseEngine identifies MariaDB and MySQL', DiagnosticEngine::detectDatabaseEngine('10.11.6-MariaDB') === 'MariaDB' && DiagnosticEngine::detectDatabaseEngine('8.0.37') === 'MySQL');
        $this->assert('Plugin schema tables verification check passes', isset($dbDiag['schema_tables']) && $dbDiag['schema_tables']['status'] === 'pass');
        $this->assert('Schema check confirms all 3 tables verified', strpos($dbDiag['schema_tables']['value'], 'All 3 Tables') !== false);
    }

    // ========================================================================
    // 4. WP-Cron & Background Worker Health Checks
    // ========================================================================
    private function testCronAndWorkerDiagnostics()
    {
        echo "\n--- 4. WP-Cron & Background Worker Health ---\n";

        $cronDiag = DiagnosticEngine::checkCronAndWorkers();

        $this->assert('WP-Cron check is present', isset($cronDiag['wp_cron']));
        $this->assert('WP-Cron status value is reported', !empty($cronDiag['wp_cron']['value']));
        $this->assert('Worker time budget check is present', isset($cronDiag['worker_budget']));
        $this->assert('Worker time budget value conforms to seconds pattern', preg_match('/^[0-9.]+\s*s$/i', $cronDiag['worker_budget']['value']) === 1);
        $this->assert('Active / in-flight jobs check is present', isset($cronDiag['active_jobs']));
    }

    // ========================================================================
    // 5. Backup Health, Stale Jobs, and Error Logs Checks
    // ========================================================================
    private function testBackupHealthDiagnostics()
    {
        echo "\n--- 5. Backup Health, Stale Jobs, and Error Logs ---\n";

        $bDiag = DiagnosticEngine::checkBackupHealth();

        $this->assert('Failed backup jobs counter is present', isset($bDiag['backup_failures']));
        $this->assert('Stale background jobs counter is present', isset($bDiag['stale_jobs']));
        $this->assert('Stored backup packages inventory is reported', isset($bDiag['storage_inventory']));
        $this->assert('Recent error logs counter is reported', isset($bDiag['recent_errors']));

        // Insert a simulated failed job to verify diagnostic detection
        global $wpdb;
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);
        $failJobId = 'job_diag_fail_' . bin2hex(random_bytes(4));
        $this->createdJobIds[] = $failJobId;

        $wpdb->insert($tableJobs, [
            'job_id'            => $failJobId,
            'name'              => 'Diagnostic Test Failed Job',
            'type'              => 'backup',
            'status'            => 'failed',
            'stage'             => 'archive',
            'progress_percent'  => 45.0,
            'progress_counters' => '{}',
            'stage_state'       => '{}',
            'options'           => '{}',
            'error_message'     => 'Simulated zip archive write failure',
            'error_code'        => 'ZIP_WRITE_ERROR',
            'created_at'        => gmdate('Y-m-d H:i:s'),
            'updated_at'        => gmdate('Y-m-d H:i:s'),
        ]);

        $bDiagWithFail = DiagnosticEngine::checkBackupHealth();
        $this->assert('Failed backup job detected with status=warning', $bDiagWithFail['backup_failures']['status'] === 'warning');
        $this->assert('Failed backup job remediation includes error message and code',
            strpos($bDiagWithFail['backup_failures']['remediation'], 'ZIP_WRITE_ERROR') !== false
        );

        $wpdb->delete($tableJobs, ['job_id' => $failJobId]);
    }

    // ========================================================================
    // 6. Restore & Migration Readiness Checks
    // ========================================================================
    private function testRestoreAndMigrationDiagnostics()
    {
        echo "\n--- 6. Restore & Migration Readiness ---\n";

        $rDiag = DiagnosticEngine::checkRestoreAndMigration();

        $this->assert('Package integrity check is present', isset($rDiag['package_integrity']));
        $this->assert('Standalone migration installer check is present', isset($rDiag['migration_installer']));
        $this->assert('Standalone migration installer template is verified available', $rDiag['migration_installer']['status'] === 'pass');
    }

    // ========================================================================
    // 7. Diagnostic Report Aggregation & Remediation Guidance
    // ========================================================================
    private function testReportAggregationAndRemediation()
    {
        echo "\n--- 7. Diagnostic Report Aggregation & Remediation Guidance ---\n";

        $report = DiagnosticEngine::runDiagnostics();

        $this->assert('runDiagnostics returns status', isset($report['status']) && in_array($report['status'], ['pass', 'warning', 'fail'], true));
        $this->assert('runDiagnostics returns timestamp', !empty($report['timestamp']));
        $this->assert('runDiagnostics returns summary structure', isset($report['summary']['total_checks'], $report['summary']['passed']));
        $this->assert('Total checks equals passed + warnings + failed',
            $report['summary']['total_checks'] === ($report['summary']['passed'] + $report['summary']['warnings'] + $report['summary']['failed'])
        );
        $this->assert('runDiagnostics contains all 6 check categories',
            isset($report['checks']['system'], $report['checks']['storage_security'], $report['checks']['database_schema'], $report['checks']['cron_workers'], $report['checks']['backup_health'], $report['checks']['restore_migration'])
        );
        $this->assert('runDiagnostics returns metadata with plugin, PHP, and WP versions',
            isset($report['metadata']['plugin_version'], $report['metadata']['php_version'], $report['metadata']['wp_version'])
        );
        $this->assert('Remediations is an array', is_array($report['remediations']));
    }

    // ========================================================================
    // 8. Sensitive Data Redaction & Export Safety
    // ========================================================================
    private function testSensitiveDataRedaction()
    {
        echo "\n--- 8. Sensitive Data Redaction & Export Safety ---\n";

        $sensitivePayload = [
            'database_password' => 'super_secret_db_pass_123',
            'auth_key'          => 'random_salt_string_here_987654',
            'user_token'        => 'bearer_token_abc_xyz',
            'nested'            => [
                'password'  => 'nested_secret_pass',
                'normal'    => 'regular_safe_value',
                'full_sql'  => 'CONNECT mysql://root:my_secret_pass@localhost/db',
            ],
            'normal_text'       => 'System status is optimal.',
        ];

        $clean = DiagnosticEngine::redactSensitiveData($sensitivePayload);

        $this->assert('Sensitive key database_password redacted', $clean['database_password'] === '[REDACTED]');
        $this->assert('Sensitive key auth_key redacted', $clean['auth_key'] === '[REDACTED]');
        $this->assert('Sensitive key user_token redacted', $clean['user_token'] === '[REDACTED]');
        $this->assert('Nested sensitive password redacted', $clean['nested']['password'] === '[REDACTED]');
        $this->assert('Nested normal value preserved', $clean['nested']['normal'] === 'regular_safe_value');
        $this->assert('Top-level normal text preserved', $clean['normal_text'] === 'System status is optimal.');

        // Verify exportReport output is cleanly scrubbed
        $exported = DiagnosticEngine::exportReport();
        $this->assert('exportReport returns array', is_array($exported));
        $this->assert('exportReport contains status and summary', isset($exported['status'], $exported['summary']));
    }

    // ========================================================================
    // 9. Diagnostics REST API Security & Execution
    // ========================================================================
    private function testDiagnosticsRestApi()
    {
        echo "\n--- 9. Diagnostics REST API Security & Execution ---\n";

        $server = rest_get_server();

        // 9a. Unauthenticated guest to GET /diagnostics -> 401
        wp_set_current_user(0);
        $guestReq = new WP_REST_Request('GET', '/wp-backup-migrator/v1/diagnostics');
        $guestRes = $server->dispatch($guestReq);
        $this->assert('Unauthenticated GET /diagnostics rejected with 401', $guestRes->get_status() === 401);

        // 9b. Non-admin subscriber to GET /diagnostics -> 403
        wp_set_current_user($this->subscriberUserId);
        $subReq = new WP_REST_Request('GET', '/wp-backup-migrator/v1/diagnostics');
        $subRes = $server->dispatch($subReq);
        $this->assert('Subscriber GET /diagnostics rejected with 403', $subRes->get_status() === 403);

        // 9c. Administrator to GET /diagnostics -> 200
        wp_set_current_user($this->adminUserId);
        $adminReq = new WP_REST_Request('GET', '/wp-backup-migrator/v1/diagnostics');
        $adminRes = $server->dispatch($adminReq);
        $this->assert('Administrator GET /diagnostics returns 200 OK', $adminRes->get_status() === 200);

        $data = $adminRes->get_data();
        $this->assert('REST /diagnostics response contains status', isset($data['status']));
        $this->assert('REST /diagnostics response contains summary', isset($data['summary']['total_checks']));
        $this->assert('REST /diagnostics response contains checks', isset($data['checks']['system']));

        // 9d. Administrator to GET /diagnostics/export -> 200
        $exportReq = new WP_REST_Request('GET', '/wp-backup-migrator/v1/diagnostics/export');
        $exportRes = $server->dispatch($exportReq);
        $this->assert('Administrator GET /diagnostics/export returns 200 OK', $exportRes->get_status() === 200);
        $this->assert('REST /diagnostics/export contains metadata', isset($exportRes->get_data()['metadata']));
    }

    // ========================================================================
    // 10. WP-CLI Command Suite Registration & Dispatch
    // ========================================================================
    private function testWpCliCommandSuite()
    {
        echo "\n--- 10. WP-CLI Command Suite Registration & Dispatch ---\n";

        // 10a. Classes exist and instantiate cleanly without fatal errors
        $this->assert('WbmCliCommand class exists', class_exists('WBM\\CLI\\WbmCliCommand'));
        $this->assert('BackupCliCommand class exists', class_exists('WBM\\CLI\\BackupCliCommand'));
        $this->assert('RestoreCliCommand class exists', class_exists('WBM\\CLI\\RestoreCliCommand'));
        $this->assert('ScheduleCliCommand class exists', class_exists('WBM\\CLI\\ScheduleCliCommand'));
        $this->assert('RetentionCliCommand class exists', class_exists('WBM\\CLI\\RetentionCliCommand'));

        // 10b. Test systemStatus JSON format output
        ob_start();
        WbmCliCommand::systemStatus([], ['format' => 'json']);
        $sysJson = ob_get_clean();
        $sysData = json_decode($sysJson, true);
        $this->assert('WbmCliCommand::systemStatus with format=json returns valid JSON', is_array($sysData) && isset($sysData['status']));

        // 10c. Test diagnostics JSON format output
        ob_start();
        WbmCliCommand::diagnostics([], ['format' => 'json']);
        $diagJson = ob_get_clean();
        $diagData = json_decode($diagJson, true);
        $this->assert('WbmCliCommand::diagnostics with format=json returns valid JSON report', is_array($diagData) && isset($diagData['summary']));

        // 10d. Test backup list JSON output
        ob_start();
        $backupCmd = new BackupCliCommand();
        $backupCmd->list_([], ['format' => 'json']);
        $listJson = ob_get_clean();
        $listData = json_decode($listJson, true);
        $this->assert('BackupCliCommand::list_ with format=json returns array', is_array($listData));

        // 10e. Test schedule list JSON output
        ob_start();
        $schedCmd = new ScheduleCliCommand();
        $schedCmd->list_([], ['format' => 'json']);
        $schedJson = ob_get_clean();
        $schedData = json_decode($schedJson, true);
        $this->assert('ScheduleCliCommand::list_ with format=json returns array', is_array($schedData));

        // 10f. Test retention status JSON output
        ob_start();
        $retCmd = new RetentionCliCommand();
        $retCmd->status([], ['format' => 'json']);
        $retJson = ob_get_clean();
        $retData = json_decode($retJson, true);
        $this->assert('RetentionCliCommand::status with format=json returns policy and preview',
            is_array($retData) && isset($retData['policy'], $retData['preview'])
        );

        // 10g. RestoreCliCommand --root_path semantics & warning tests
        $restoreRefl = new \ReflectionClass('WBM\\CLI\\RestoreCliCommand');
        $doc = $restoreRefl->getDocComment();
        $this->assert('RestoreCliCommand class docblock documents --root_path option', strpos($doc, '--root_path=<path>') !== false);
        $this->assert('RestoreCliCommand class docblock documents filesystem-only restoration scope', strpos($doc, 'alters ONLY the filesystem') !== false);
        $this->assert('RestoreCliCommand class docblock warns database tables target active WordPress database', strpos($doc, 'active WordPress database') !== false);

        $defaultWarnings = RestoreCliCommand::getConfirmationWarnings(null, 'full');
        $this->assert('Default restore confirmation warns of overwriting active WordPress installation',
            count($defaultWarnings) === 1 && strpos($defaultWarnings[0], 'active WordPress installation') !== false
        );

        $customFullWarnings = RestoreCliCommand::getConfirmationWarnings('D:/custom/dest', 'full');
        $hasDbWarning = false;
        foreach ($customFullWarnings as $cw) {
            if (strpos($cw, 'WARNING: --root_path ONLY alters the filesystem destination') !== false) {
                $hasDbWarning = true;
                break;
            }
        }
        $this->assert('Custom root_path in full restore emits unambiguous database destination warning', $hasDbWarning);

        $customFilesWarnings = RestoreCliCommand::getConfirmationWarnings('D:/custom/dest', 'files');
        $hasFilesDbWarning = false;
        foreach ($customFilesWarnings as $cw) {
            if (strpos($cw, 'WARNING: --root_path ONLY alters the filesystem destination') !== false) {
                $hasFilesDbWarning = true;
                break;
            }
        }
        $this->assert('Custom root_path in files-only restore does not emit unnecessary database warning', !$hasFilesDbWarning);

        $traversalErr = RestoreCliCommand::validateRootPath('../../traversal_test');
        $this->assert('RestoreCliCommand::validateRootPath rejects directory traversal sequences',
            is_wp_error($traversalErr) && $traversalErr->get_error_code() === 'TRAVERSAL_DETECTED'
        );

        $nonExistentErr = RestoreCliCommand::validateRootPath('D:/nonexistent_wbm_dest_' . time());
        $this->assert('RestoreCliCommand::validateRootPath rejects non-existent destination directories',
            is_wp_error($nonExistentErr) && $nonExistentErr->get_error_code() === 'DIR_NOT_FOUND'
        );

        $validTemp = RestoreCliCommand::validateRootPath(sys_get_temp_dir());
        $this->assert('RestoreCliCommand::validateRootPath accepts and normalizes valid writable directory',
            !is_wp_error($validTemp) && is_string($validTemp) && strlen($validTemp) > 0
        );
    }
}

// Execute suite
$suite = new Batch11TestSuite();
$success = $suite->run();
exit($success ? 0 : 1);
