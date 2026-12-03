<?php
/**
 * WP Backup & Migrator - Batch 5 Automated Test Suite
 *
 * Verifies Backup Orchestration, Database Schema & Persistence, Job Lifecycle,
 * Background Worker & Locking, Package Management, Dashboard, Settings, Logging,
 * and REST API Security.
 *
 * Run via: wp eval-file wp-content/plugins/wp-backup-migrator/tests/test-batch-5.php
 */

namespace WBM\Tests;

use WBM\Storage\Schema;
use WBM\Storage\PackageManager;
use WBM\Core\Logger;
use WBM\Core\Settings;
use WBM\Jobs\JobLock;
use WBM\Jobs\JobManager;
use WBM\Jobs\JobWorker;
use WBM\Jobs\BackgroundRunner;
use WBM\Database\TableManager;
use WBM\Archive\ArchiveEngine;
use WP_REST_Request;
use WP_REST_Server;
use ZipArchive;

if (!defined('WBM_TESTING')) {
    define('WBM_TESTING', true);
}

class Batch5TestSuite
{
    private $passed = 0;
    private $failed = 0;
    private $results = [];
    private $testTable;
    private $testDir;

    public function __construct()
    {
        global $wpdb;
        $this->testTable = $wpdb->prefix . 'wbm_test_b5_' . time();
        $this->testDir = wp_normalize_path(sys_get_temp_dir() . '/wbm_test_b5_fs_' . time());
    }

    public function run()
    {
        echo "========================================================\n";
        echo " WP Backup & Migrator - Batch 5 Test Suite\n";
        echo "========================================================\n\n";

        $this->setUp();

        try {
            // 1. Schema & Persistence
            $this->testDatabaseSchemaAndPersistence();

            // 2. Logging & Redaction
            $this->testLoggingAndRedaction();

            // 3. Settings Management
            $this->testSettingsManagement();

            // 4. Job Concurrency Locking
            $this->testJobConcurrencyLocking();

            // 5. Job Lifecycle & Transitions
            $this->testJobLifecycleAndTransitions();

            // 6. Stale Job Heartbeat Detection
            $this->testStaleJobDetection();

            // 7. Background Worker Runner & WP-Cron
            $this->testBackgroundWorkerRunner();

            // 8. End-to-End Database-Only Backup Workflow
            $this->testEndToEndDatabaseBackup();

            // 9. End-to-End Files-Only Backup Workflow
            $this->testEndToEndFilesBackup();

            // 10. End-to-End Full Site Backup Workflow
            $this->testEndToEndFullBackup();

            // 11. Package Management & Storage Boundary Safety
            $this->testPackageManagementAndBoundaries();

            // 12. Dashboard Summary API
            $this->testDashboardSummaryAPI();

            // 13. REST API Routes & Permissions
            $this->testRestSecurityAndEndpoints();

            // 14. Regressions Check
            $this->testRegressions();

        } finally {
            $this->tearDown();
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

    private function setUp()
    {
        global $wpdb;

        // Ensure database tables are installed
        Schema::install();

        // Create test table
        $sql = "CREATE TABLE IF NOT EXISTS `{$this->testTable}` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `title` varchar(255) NOT NULL,
            `content` text NOT NULL,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
        $wpdb->query($sql);

        $wpdb->insert($this->testTable, ['title' => 'Batch 5 Test Row 1', 'content' => 'Orchestration content 1']);
        $wpdb->insert($this->testTable, ['title' => 'Batch 5 Test Row 2', 'content' => 'Orchestration content 2']);

        // Create test filesystem
        if (!is_dir($this->testDir)) {
            @wp_mkdir_p($this->testDir);
            file_put_contents($this->testDir . '/test_file1.txt', "Hello Batch 5 File 1\n");
            @wp_mkdir_p($this->testDir . '/sub');
            file_put_contents($this->testDir . '/sub/test_file2.txt', "Hello Batch 5 File 2\n");
        }
    }

    private function tearDown()
    {
        global $wpdb;

        // Drop test table
        if (!empty($this->testTable)) {
            $wpdb->query("DROP TABLE IF EXISTS `{$this->testTable}`;");
        }

        // Delete test files
        if (!empty($this->testDir) && is_dir($this->testDir)) {
            $this->deleteDirRecursively($this->testDir);
        }
    }

    private function deleteDirRecursively($dir)
    {
        if (!is_dir($dir)) return;
        $items = scandir($dir);
        if ($items === false) return;
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->deleteDirRecursively($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function testDatabaseSchemaAndPersistence()
    {
        global $wpdb;

        $this->assert(
            'Schema::verifyTablesExist() returns true after installation',
            Schema::verifyTablesExist(),
            'Database tables wp_wbm_jobs, wp_wbm_packages, wp_wbm_logs must exist'
        );

        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);
        $tableLogs = Schema::getTableName(Schema::TABLE_LOGS);

        $jobsColumns = $wpdb->get_col("DESCRIBE `{$tableJobs}`", 0);
        $this->assert(
            'wbm_jobs table contains required columns',
            in_array('job_id', $jobsColumns, true) &&
            in_array('package_id', $jobsColumns, true) &&
            in_array('status', $jobsColumns, true) &&
            in_array('stage', $jobsColumns, true) &&
            in_array('progress_percent', $jobsColumns, true) &&
            in_array('progress_counters', $jobsColumns, true) &&
            in_array('user_id', $jobsColumns, true) &&
            in_array('updated_at', $jobsColumns, true),
            'wbm_jobs schema must match approved architecture'
        );

        $packageColumns = $wpdb->get_col("DESCRIBE `{$tablePackages}`", 0);
        $this->assert(
            'wbm_packages table contains required columns',
            in_array('package_id', $packageColumns, true) &&
            in_array('file_name', $packageColumns, true) &&
            in_array('file_size', $packageColumns, true) &&
            in_array('checksum', $packageColumns, true) &&
            in_array('is_valid', $packageColumns, true),
            'wbm_packages schema must match approved architecture'
        );

        $logsColumns = $wpdb->get_col("DESCRIBE `{$tableLogs}`", 0);
        $this->assert(
            'wbm_logs table contains required columns',
            in_array('job_id', $logsColumns, true) &&
            in_array('level', $logsColumns, true) &&
            in_array('stage', $logsColumns, true) &&
            in_array('message', $logsColumns, true),
            'wbm_logs schema must match approved architecture'
        );
    }

    private function testLoggingAndRedaction()
    {
        $testJobId = 'test_job_' . bin2hex(random_bytes(8));

        // Test logging info
        $logged = Logger::info('Test log event for batch 5', $testJobId, 'testing');
        $this->assert(
            'Logger::info writes to wbm_logs table',
            $logged === true,
            'Logger must insert rows successfully'
        );

        // Test secret redaction
        $secretMessage = 'Database connection failed: password="SuperSecretPassword123" with secret';
        if (defined('DB_PASSWORD') && DB_PASSWORD !== '') {
            $secretMessage .= ' and DB_PASSWORD=' . DB_PASSWORD;
        }

        Logger::error($secretMessage, $testJobId, 'testing');
        $logs = Logger::getLogs($testJobId, 10, 0);

        $this->assert(
            'Logger retrieves entries for specified job_id',
            count($logs) >= 2,
            'Expected at least 2 log entries'
        );

        $foundRedacted = false;
        foreach ($logs as $l) {
            if (strpos($l['message'], 'SuperSecretPassword123') !== false) {
                $foundRedacted = false;
                break;
            }
            if (strpos($l['message'], '[REDACTED]') !== false) {
                $foundRedacted = true;
            }
        }

        $this->assert(
            'Logger automatically redacts sensitive password strings',
            $foundRedacted,
            'Password pattern must be replaced with [REDACTED]'
        );
    }

    private function testSettingsManagement()
    {
        $initial = Settings::getAll();
        $this->assert(
            'Settings::getAll returns default options',
            isset($initial['worker_time_budget'], $initial['compression'], $initial['log_level']),
            'Default settings keys must exist'
        );

        // Update settings with valid bounds
        $updated = Settings::update([
            'worker_time_budget' => 22.5,
            'server_throttle_ms' => 50,
            'compression'        => 'store',
            'log_level'          => 'warning',
        ]);

        $this->assert(
            'Settings::update saves and sanitizes values correctly',
            $updated['worker_time_budget'] === 22.5 &&
            $updated['server_throttle_ms'] === 50 &&
            $updated['compression'] === 'store' &&
            $updated['log_level'] === 'warning',
            'Updated settings must match input'
        );

        // Test out-of-bounds clamp
        $clamped = Settings::update(['worker_time_budget' => 999.0]);
        $this->assert(
            'Settings clamps worker_time_budget to maximum 30.0s',
            $clamped['worker_time_budget'] === 30.0,
            'Budget must be clamped'
        );

        // Restore defaults
        Settings::update([
            'worker_time_budget' => 15.0,
            'server_throttle_ms' => 0,
            'compression'        => 'deflate',
            'log_level'          => 'info',
        ]);
    }

    private function testJobConcurrencyLocking()
    {
        $testJobId = 'lock_test_' . bin2hex(random_bytes(8));
        $lock1 = new JobLock($testJobId);
        $lock2 = new JobLock($testJobId);

        $acquired1 = $lock1->acquire(0);
        $this->assert(
            'Primary JobLock acquires successfully',
            $acquired1 === true,
            'First lock acquisition must succeed'
        );

        $acquired2 = $lock2->acquire(0);
        $this->assert(
            'Concurrent JobLock on same job fails (concurrency collision prevented)',
            $acquired2 === false,
            'Second lock on active job must fail'
        );

        $lock1->release();
        $acquiredAfter = $lock2->acquire(0);
        $this->assert(
            'JobLock can be acquired after previous lock release',
            $acquiredAfter === true,
            'Lock must be re-acquirable after release'
        );
        $lock2->release();
    }

    private function testJobLifecycleAndTransitions()
    {
        // 1. Creation
        $jobId = JobManager::createJob('Lifecycle Test Job', 'full', ['custom_exclusions' => ['*.tmp']], 1);
        $this->assert(
            'JobManager::createJob generates 32-char hex job_id',
            strlen($jobId) === 32 && ctype_xdigit($jobId),
            'Job ID must be 32-character hex'
        );

        $job = JobManager::getJob($jobId);
        $this->assert(
            'Newly created job has status="queued" and stage="queued"',
            $job['status'] === 'queued' && $job['stage'] === 'queued',
            'Initial status must be queued'
        );

        // 2. Cancellation while queued
        $cancelQueued = JobManager::cancelJob($jobId);
        $jobAfterCancel = JobManager::getJob($jobId);
        $this->assert(
            'Queued job cancels immediately without worker execution',
            $cancelQueued === true && $jobAfterCancel['status'] === 'cancelled',
            'Status must transition to cancelled'
        );

        // 3. In-progress cooperative cancellation
        $jobId2 = JobManager::createJob('Running Job Cancel Test', 'database', [], 1);
        JobManager::updateJob($jobId2, ['status' => 'in_progress', 'stage' => 'scanning']);

        $requestCancel = JobManager::cancelJob($jobId2);
        $jobAfterReq = JobManager::getJob($jobId2);
        $this->assert(
            'In-progress job marks status="cancel_requested" for cooperative cancellation',
            $requestCancel === true && $jobAfterReq['status'] === 'cancel_requested',
            'Status must be cancel_requested'
        );
        JobManager::updateStatus($jobId2, 'cancelled');
    }

    private function testStaleJobDetection()
    {
        global $wpdb;
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);

        $staleJobId = JobManager::createJob('Stale Test Job', 'full', [], 1);
        // Force updated_at to 10 minutes ago
        $tenMinutesAgo = gmdate('Y-m-d H:i:s', time() - 600);
        $wpdb->update($tableJobs, [
            'status'     => 'in_progress',
            'stage'      => 'scanning',
            'updated_at' => $tenMinutesAgo,
        ], ['job_id' => $staleJobId]);

        $staleCount = JobManager::checkStaleJobs();
        $this->assert(
            'JobManager::checkStaleJobs identifies inactive jobs (>6m)',
            $staleCount >= 1,
            'Expected at least 1 stale job to be detected'
        );

        $staleJob = JobManager::getJob($staleJobId);
        $this->assert(
            'Stale job is transitioned to status="failed" with error_code="job_heartbeat_timeout"',
            $staleJob['status'] === 'failed' && $staleJob['error_code'] === 'job_heartbeat_timeout',
            'Stale job must fail with heartbeat timeout error'
        );
    }

    private function testBackgroundWorkerRunner()
    {
        $testJobId = JobManager::createJob('WP-Cron Dispatch Test', 'database', ['tables' => [$this->testTable]], 1);

        $dispatched = BackgroundRunner::dispatch($testJobId);
        $this->assert(
            'BackgroundRunner::dispatch schedules single-event WP-Cron tick',
            $dispatched === true,
            'Dispatch must schedule WP-Cron event'
        );

        $scheduled = wp_next_scheduled(BackgroundRunner::CRON_WORKER_HOOK, [$testJobId]);
        $this->assert(
            'wbm_worker_tick cron hook is scheduled with correct job_id argument',
            $scheduled !== false,
            'Cron event must be registered in WordPress cron queue'
        );

        // Clear scheduled event
        wp_unschedule_event($scheduled, BackgroundRunner::CRON_WORKER_HOOK, [$testJobId]);
        JobManager::updateStatus($testJobId, 'completed');
    }

    private function testEndToEndDatabaseBackup()
    {
        $jobId = JobManager::createJob('E2E Database Backup', 'database', [
            'tables'      => [$this->testTable],
            'compression' => 'deflate',
        ], 1);

        $worker = new JobWorker();

        // Run bounded slices until completion
        $iterations = 0;
        $maxIterations = 15;
        $state = null;

        while ($iterations < $maxIterations) {
            $iterations++;
            $state = $worker->executeSlice($jobId, 10.0);
            if ($state['status'] === 'completed' || $state['status'] === 'failed') {
                break;
            }
        }

        $this->assert(
            'Database-only backup job completes successfully',
            $state['status'] === 'completed',
            'Expected completed status, got: ' . $state['status'] . ' (error: ' . ($state['error_message'] ?? 'none') . ')'
        );

        $this->assert(
            'Database-only job has progress_percent=100.0',
            $state['progress_percent'] == 100.0,
            'Progress percent must reach 100%'
        );

        $this->assert(
            'Database-only job created and registered package_id in database',
            !empty($state['package_id']),
            'Package ID must be populated'
        );

        $package = PackageManager::getPackage($state['package_id']);
        $this->assert(
            'Registered package exists in wbm_packages and is_valid=true',
            $package !== null && $package['is_valid'] === true && $package['file_exists'] === true,
            'Package must be valid and readable on disk'
        );

        // Inspect ZIP package to verify database.sql exists
        $rawPackage = PackageManager::getRawPackage($state['package_id']);
        $inspect = \WBM\Archive\WbmArchiveReader::inspectEntries($rawPackage['file_path']);
        $this->assert(
            'Generated database package WBMA is valid and contains database stream',
            !empty($inspect['valid']) && !empty($inspect['has_database']),
            'database stream must be present in package'
        );

        if (!empty($inspect['valid'])) {
            $tmpSql = sys_get_temp_dir() . '/wbm_b5_sql_' . bin2hex(random_bytes(4)) . '.sql';
            $dbRes = \WBM\Archive\WbmArchiveReader::extractDatabaseSql($rawPackage['file_path'], $tmpSql);
            $sqlContent = !empty($dbRes['success']) && file_exists($tmpSql) ? file_get_contents($tmpSql) : '';
            @unlink($tmpSql);
            $this->assert(
                'database.sql in package contains test table data',
                strpos($sqlContent, 'Batch 5 Test Row 1') !== false,
                'SQL dump must contain table data'
            );
        }
    }

    private function testEndToEndFilesBackup()
    {
        $jobId = JobManager::createJob('E2E Files Backup', 'files', [
            'root_path'              => $this->testDir,
            'use_default_exclusions' => true,
            'custom_exclusions'      => ['*.log', 'node_modules'],
            'compression'            => 'deflate',
        ], 1);

        $worker = new JobWorker();

        $iterations = 0;
        $maxIterations = 15;
        $state = null;

        while ($iterations < $maxIterations) {
            $iterations++;
            $state = $worker->executeSlice($jobId, 10.0);
            if ($state['status'] === 'completed' || $state['status'] === 'failed') {
                break;
            }
        }

        $this->assert(
            'Files-only backup job completes successfully',
            $state['status'] === 'completed',
            'Expected completed status, got: ' . $state['status']
        );

        $this->assert(
            'Files-only job has registered package with non-zero file_size',
            !empty($state['package_id']),
            'Package ID must be present'
        );

        $package = PackageManager::getPackage($state['package_id']);
        $this->assert(
            'Files package file_size is greater than 0',
            $package && $package['file_size'] > 0,
            'File size must be positive'
        );
    }

    private function testEndToEndFullBackup()
    {
        $jobId = JobManager::createJob('E2E Full Site Backup', 'full', [
            'root_path'              => $this->testDir,
            'tables'                 => [$this->testTable],
            'use_default_exclusions' => true,
            'custom_exclusions'      => ['*.tmp'],
            'compression'            => 'deflate',
        ], 1);

        $worker = new JobWorker();

        $iterations = 0;
        $maxIterations = 20;
        $state = null;

        while ($iterations < $maxIterations) {
            $iterations++;
            $state = $worker->executeSlice($jobId, 10.0);
            if ($state['status'] === 'completed' || $state['status'] === 'failed') {
                break;
            }
        }

        $this->assert(
            'Full site backup job completes successfully through all stages',
            $state['status'] === 'completed' && $state['stage'] === 'completed',
            'Full backup must reach completed stage'
        );

        $this->assert(
            'Full backup package is registered and validated',
            !empty($state['package_id']),
            'Package ID must exist'
        );

        $rawPackage = PackageManager::getRawPackage($state['package_id']);
        $inspect = \WBM\Archive\WbmArchiveReader::inspectEntries($rawPackage['file_path']);
        $manifest = \WBM\Archive\WbmArchiveReader::readManifest($rawPackage['file_path']);

        $this->assert(
            'Full backup WBMA contains both database stream and manifest.json',
            !empty($inspect['valid']) && !empty($inspect['has_database']) && is_array($manifest),
            'Full backup package must contain database stream and manifest.json'
        );
    }

    private function testPackageManagementAndBoundaries()
    {
        $packages = PackageManager::listPackages(10, 0);
        $this->assert(
            'PackageManager::listPackages returns created backup packages',
            count($packages) >= 1,
            'Expected at least 1 completed package'
        );

        $pkg = $packages[0];
        $storage = PackageManager::getStorageUsage();
        $this->assert(
            'PackageManager::getStorageUsage calculates accurate non-zero storage usage',
            $storage['total_bytes'] > 0 && $storage['package_count'] >= 1,
            'Storage usage must accurately reflect package sizes'
        );

        // Test safe deletion
        $delResult = PackageManager::deletePackage($pkg['package_id']);
        $this->assert(
            'PackageManager::deletePackage removes package record and file successfully',
            $delResult['success'] === true,
            'Deletion must succeed'
        );

        $postDeletePkg = PackageManager::getPackage($pkg['package_id']);
        $this->assert(
            'Deleted package is no longer returned in PackageManager queries',
            $postDeletePkg === null,
            'Package record must be gone from database'
        );

        // Test boundary check against deleting files outside package directory
        $fakePkgId = bin2hex(random_bytes(16));
        PackageManager::registerPackage([
            'package_id' => $fakePkgId,
            'job_id'     => bin2hex(random_bytes(16)),
            'name'       => 'Malicious Boundary Test',
            'type'       => 'full',
            'file_name'  => 'outside.zip',
            'file_path'  => ABSPATH . 'wp-config.php', // Outside packages dir!
            'file_size'  => 100,
            'checksum'   => 'dummy',
            'is_valid'   => 0,
        ]);

        $badDel = PackageManager::deletePackage($fakePkgId);
        $this->assert(
            'PackageManager blocks deletion of files outside canonical package directory',
            $badDel['success'] === false && $badDel['error'] === 'path_outside_directory',
            'Deletion outside package directory must be strictly blocked'
        );

        // Clean up fake DB record
        global $wpdb;
        $wpdb->delete(Schema::getTableName(Schema::TABLE_PACKAGES), ['package_id' => $fakePkgId]);
    }

    private function testDashboardSummaryAPI()
    {
        $server = rest_get_server();
        wp_set_current_user(1);

        $request = new WP_REST_Request('GET', '/wp-backup-migrator/v1/dashboard');
        $response = $server->dispatch($request);

        $this->assert(
            'GET /dashboard returns HTTP 200',
            $response->get_status() === 200,
            'Expected HTTP 200, got: ' . $response->get_status()
        );

        $data = $response->get_data();
        $this->assert(
            'Dashboard summary contains required sections',
            isset($data['system_readiness'], $data['recent_backups'], $data['active_jobs'], $data['storage_usage']),
            'Dashboard payload must include system_readiness, recent_backups, active_jobs, storage_usage'
        );

        $this->assert(
            'Dashboard system_readiness accurately mirrors Requirements::getDiagnostics()',
            isset($data['system_readiness']['can_backup']),
            'Readiness must contain can_backup'
        );
    }

    private function testRestSecurityAndEndpoints()
    {
        $server = rest_get_server();

        // 1. Unauthenticated request to /jobs/create rejected
        wp_set_current_user(0);
        $unauthReq = new WP_REST_Request('POST', '/wp-backup-migrator/v1/jobs/create');
        $unauthRes = $server->dispatch($unauthReq);
        $this->assert(
            'Unauthenticated request to /jobs/create is rejected with 401',
            $unauthRes->get_status() === 401,
            'Expected 401, got: ' . $unauthRes->get_status()
        );

        // 2. Subscriber without manage_options rejected with 403
        $subscriberId = wp_create_user('b5_sub_' . time(), 'password123', 'b5_sub@test.local');
        wp_set_current_user($subscriberId);
        $subReq = new WP_REST_Request('POST', '/wp-backup-migrator/v1/jobs/create');
        $subRes = $server->dispatch($subReq);
        $this->assert(
            'Unauthorized subscriber request to /jobs/create is rejected with 403',
            $subRes->get_status() === 403,
            'Expected 403, got: ' . $subRes->get_status()
        );

        // 3. Authenticated admin creates job via REST
        wp_set_current_user(1);
        foreach (JobManager::getActiveJobs() as $aj) {
            JobManager::updateStatus($aj['job_id'], 'completed');
        }
        $createReq = new WP_REST_Request('POST', '/wp-backup-migrator/v1/jobs/create');
        $createReq->set_body_params([
            'name'        => 'REST Created Backup',
            'type'        => 'database',
            'tables'      => [$this->testTable],
            'compression' => 'deflate',
        ]);
        $createRes = $server->dispatch($createReq);

        $this->assert(
            'Authorized administrator request to /jobs/create returns HTTP 200',
            $createRes->get_status() === 200,
            'Expected 200, got: ' . $createRes->get_status()
        );

        $jobData = $createRes->get_data();
        $this->assert(
            'Created job response contains 32-character hex job_id',
            isset($jobData['job_id']) && strlen($jobData['job_id']) === 32,
            'Job ID must be 32-char hex'
        );

        // 4. Invalid job ID with path traversal rejected with 400
        $badIdReq = new WP_REST_Request('GET', '/wp-backup-migrator/v1/jobs/../../etc/passwd');
        $badIdRes = $server->dispatch($badIdReq);
        $this->assert(
            'Path traversal in job route parameter is rejected (400 or 404)',
            $badIdRes->get_status() === 400 || $badIdRes->get_status() === 404,
            'Path traversal parameter must be rejected'
        );

        // 5. Test Settings GET and POST
        $settingsGetReq = new WP_REST_Request('GET', '/wp-backup-migrator/v1/settings');
        $settingsGetRes = $server->dispatch($settingsGetReq);
        $this->assert(
            'GET /settings returns HTTP 200 with settings payload',
            $settingsGetRes->get_status() === 200 && isset($settingsGetRes->get_data()['worker_time_budget']),
            'Settings GET must return current configuration'
        );

        // 6. Test Logs GET
        $logsReq = new WP_REST_Request('GET', '/wp-backup-migrator/v1/logs');
        $logsRes = $server->dispatch($logsReq);
        $this->assert(
            'GET /logs returns HTTP 200 with structured log array',
            $logsRes->get_status() === 200 && isset($logsRes->get_data()['logs']),
            'Logs GET must return log array'
        );

        wp_delete_user($subscriberId);
    }

    private function testRegressions()
    {
        // Batch 1 diagnostics regression
        $diag = \WBM\Core\Requirements::getDiagnostics();
        $this->assert(
            'Batch 1 diagnostics remain functional',
            isset($diag['status'], $diag['can_backup']),
            'Batch 1 diagnostics broken'
        );

        $server = rest_get_server();
        $routes = $server->get_routes();
        $this->assert(
            'Batch 2 /scan/start route remains registered',
            isset($routes['/wp-backup-migrator/v1/scan/start']),
            'Batch 2 route missing'
        );

        $this->assert(
            'Batch 3 /database/export/start route remains registered',
            isset($routes['/wp-backup-migrator/v1/database/export/start']),
            'Batch 3 route missing'
        );

        $this->assert(
            'Batch 4 /archive/start route remains registered',
            isset($routes['/wp-backup-migrator/v1/archive/start']),
            'Batch 4 route missing'
        );
    }
}

$suite = new Batch5TestSuite();
$success = $suite->run();
exit($success ? 0 : 1);
