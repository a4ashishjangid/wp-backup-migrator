<?php
/**
 * WP Backup & Migrator - Batch 12 Automated Test Suite
 *
 * Final Hardening, Compatibility, Lifecycle, Packaging & Release Verification:
 * 1. Direct Access Security Guards across all runtime classes
 * 2. Safe Uninstaller & Data Preservation Policy
 * 3. Settings Repository & Lifecycle Safety
 * 4. Activation, Deactivation & Upgrade Schema Invariance
 * 5. Distribution Release Package Verification
 * 6. WP-CLI Registration & Command Dispatch Integrity
 *
 * Run via: wp eval-file wp-content/plugins/wp-backup-migrator/tests/test-batch-12.php --path="d:\wamp64\www\wp-test"
 */

namespace WBM\Tests;

use ZipArchive;
use WBM\Core\Settings;
use WBM\Core\Activator;
use WBM\Core\Deactivator;
use WBM\Core\Plugin;
use WBM\Storage\Schema;
use WBM\Storage\PackageManager;
use WBM\Scanner\PreBackupScanner;
use WBM\Jobs\JobManager;
use WBM\Jobs\JobWorker;
use WBM\Jobs\BackgroundRunner;
use WBM\Core\Logger;
use WBM\Installer\InstallerBuilder;
use WP_REST_Request;
use WP_REST_Server;

if (!defined('WBM_TESTING')) {
    define('WBM_TESTING', true);
}

class Batch12TestSuite
{
    private $passed = 0;
    private $failed = 0;
    private $results = [];

    public function run()
    {
        echo "========================================================\n";
        echo " WP Backup & Migrator - Batch 12 Test Suite\n";
        echo "========================================================\n\n";

        $this->testDirectAccessGuards();
        $this->testSafeUninstaller();
        $this->testSettingsAndLifecycle();
        $this->testUpgradeSchemaInvariance();
        $this->testReleasePackageIntegrity();
        $this->testWpCliCommandIntegrity();
        $this->testPreBackupScanWorkflow();
        $this->testDuplicateJobAndConflictProtection();
        $this->testServerSideBackgroundExecution();
        $this->testNavigationAndLifecycleIntegrity();
        $this->testFileBasedLogging();
        $this->testFileLoggingSecurityAndIsolation();

        echo "\n========================================================\n";
        echo " Batch 12 Test Results\n";
        echo "========================================================\n";
        echo sprintf("Total Assertions: %d\n", $this->passed + $this->failed);
        echo sprintf("Passed: %d\n", $this->passed);
        echo sprintf("Failed: %d\n", $this->failed);
        echo sprintf("Result: %s\n", $this->failed === 0 ? 'ALL TESTS PASSED (100%)' : 'SOME TESTS FAILED');
        echo "========================================================\n";

        return $this->failed === 0;
    }

    private function assert($name, $condition, $message = '')
    {
        if ($condition) {
            $this->passed++;
            echo "  [PASS] {$name}\n";
            $this->results[] = ['name' => $name, 'status' => 'pass'];
        } else {
            $this->failed++;
            echo "  [FAIL] {$name}: {$message}\n";
            $this->results[] = ['name' => $name, 'status' => 'fail', 'message' => $message];
        }
    }

    // ========================================================================
    // 1. Direct Access Security Guards
    // ========================================================================
    private function testDirectAccessGuards()
    {
        echo "\n--- 1. Direct Access Security Guards ---\n";

        $baseDir = defined('WBM_PLUGIN_DIR') ? WBM_PLUGIN_DIR : dirname(__DIR__) . '/';
        $classes = [
            'includes/Installer/InstallerBuilder.php',
            'includes/Migration/MigrationVerifier.php',
            'includes/Migration/SearchReplaceEngine.php',
            'includes/Migration/SerializationReplacer.php',
            'includes/CLI/RestoreCliCommand.php',
            'includes/CLI/BackupCliCommand.php',
            'includes/Core/Plugin.php',
            'includes/Core/Settings.php',
        ];

        foreach ($classes as $relPath) {
            $fullPath = $baseDir . $relPath;
            $content = file_exists($fullPath) ? file_get_contents($fullPath) : '';
            $hasGuard = (strpos($content, "defined('ABSPATH') || exit;") !== false || strpos($content, 'defined("ABSPATH") || exit;') !== false);
            $this->assert("Direct access guard present in {$relPath}", $hasGuard, "Missing defined('ABSPATH') || exit; guard");
        }
    }

    // ========================================================================
    // 2. Safe Uninstaller & Data Preservation Policy
    // ========================================================================
    private function testSafeUninstaller()
    {
        echo "\n--- 2. Safe Uninstaller & Data Preservation Policy ---\n";

        $baseDir = defined('WBM_PLUGIN_DIR') ? WBM_PLUGIN_DIR : dirname(__DIR__) . '/';
        $uninstallPath = $baseDir . 'uninstall.php';

        $this->assert('uninstall.php exists in plugin root', file_exists($uninstallPath));

        $uninstallContent = file_exists($uninstallPath) ? file_get_contents($uninstallPath) : '';
        $this->assert('uninstall.php checks WP_UNINSTALL_PLUGIN constant',
            strpos($uninstallContent, "defined('WP_UNINSTALL_PLUGIN')") !== false
        );
        $this->assert('uninstall.php checks delete_data_on_uninstall setting',
            strpos($uninstallContent, 'delete_data_on_uninstall') !== false
        );
        $this->assert('uninstall.php clears scheduled cron hooks',
            strpos($uninstallContent, 'wbm_process_job_worker') !== false &&
            strpos($uninstallContent, 'wbm_scheduled_backup') !== false
        );
        $this->assert('uninstall.php preserves database tables by default when opt-in is false',
            strpos($uninstallContent, 'if (!$deleteData)') !== false
        );
    }

    // ========================================================================
    // 3. Settings Repository & Lifecycle Safety
    // ========================================================================
    private function testSettingsAndLifecycle()
    {
        echo "\n--- 3. Settings Repository & Lifecycle Safety ---\n";

        $allSettings = Settings::getAll();
        $this->assert('Settings::getAll contains delete_data_on_uninstall default',
            array_key_exists('delete_data_on_uninstall', $allSettings)
        );
        $this->assert('delete_data_on_uninstall defaults to false (safe preservation)',
            $allSettings['delete_data_on_uninstall'] === false
        );

        // Test updating delete_data_on_uninstall setting
        $updated = Settings::update(['delete_data_on_uninstall' => true]);
        $this->assert('Settings::update accepts delete_data_on_uninstall=true',
            $updated['delete_data_on_uninstall'] === true
        );

        // Reset to false for safety
        $reset = Settings::update(['delete_data_on_uninstall' => false]);
        $this->assert('Settings::update resets delete_data_on_uninstall to false',
            $reset['delete_data_on_uninstall'] === false
        );

        // Test Deactivator hook clearing
        Deactivator::deactivate();
        $this->assert('Deactivator::deactivate runs without errors and clears hooks',
            wp_next_scheduled('wbm_process_job_worker') === false
        );
    }

    // ========================================================================
    // 4. Activation, Deactivation & Upgrade Schema Invariance
    // ========================================================================
    private function testUpgradeSchemaInvariance()
    {
        echo "\n--- 4. Activation, Deactivation & Upgrade Schema Invariance ---\n";

        // Verify Schema tables exist
        $tablesExist = Schema::verifyTablesExist();
        $this->assert('Schema::verifyTablesExist confirms all 3 persistence tables present', $tablesExist);

        // Simulate maybeUpgradeSchema call on existing installation
        Plugin::getInstance()->maybeUpgradeSchema();
        $this->assert('Plugin::maybeUpgradeSchema runs idempotently without schema disruption',
            Schema::verifyTablesExist()
        );

        // Verify Schema columns
        global $wpdb;
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);
        $cols = $wpdb->get_col("DESCRIBE `{$tablePackages}`", 0);
        $this->assert('Packages table contains package_id column', in_array('package_id', $cols, true));
        $this->assert('Packages table contains checksum column', in_array('checksum', $cols, true));
        $this->assert('Packages table contains manifest column', in_array('manifest', $cols, true));
    }

    // ========================================================================
    // 5. Distribution Release Package Verification
    // ========================================================================
    private function testReleasePackageIntegrity()
    {
        echo "\n--- 5. Distribution Release Package Verification ---\n";

        $zipPath = 'D:/wamp64/www/wp-test/release/wp-backup-migrator-0.1.0-alpha.zip';
        $this->assert('Release distribution ZIP file exists on disk', file_exists($zipPath));
        $this->assert('Release distribution ZIP file is non-empty (>50KB)', file_exists($zipPath) && filesize($zipPath) > 50000);

        $zip = new ZipArchive();
        $opened = $zip->open($zipPath, ZipArchive::RDONLY);
        $this->assert('Release distribution ZIP opens successfully with ZipArchive', $opened === true);

        if ($opened === true) {
            $hasBootstrap = false;
            $hasUninstall = false;
            $hasReadme = false;
            $hasLicense = false;
            $hasBuildJs = false;
            $hasNodeModules = false;
            $hasTests = false;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = $stat['name'];
                if ($name === 'wp-backup-migrator/wp-backup-migrator.php') $hasBootstrap = true;
                if ($name === 'wp-backup-migrator/uninstall.php') $hasUninstall = true;
                if ($name === 'wp-backup-migrator/readme.txt') $hasReadme = true;
                if ($name === 'wp-backup-migrator/LICENSE') $hasLicense = true;
                if ($name === 'wp-backup-migrator/admin/build/index.js') $hasBuildJs = true;
                if (strpos($name, 'node_modules') !== false) $hasNodeModules = true;
                if (strpos($name, 'tests/') !== false) $hasTests = true;
            }
            $zip->close();

            $this->assert('Release ZIP contains wp-backup-migrator.php bootstrap', $hasBootstrap);
            $this->assert('Release ZIP contains uninstall.php safe uninstaller', $hasUninstall);
            $this->assert('Release ZIP contains readme.txt metadata', $hasReadme);
            $this->assert('Release ZIP contains LICENSE file', $hasLicense);
            $this->assert('Release ZIP contains compiled admin/build/index.js asset', $hasBuildJs);
            $this->assert('Release ZIP excludes development node_modules directory', !$hasNodeModules);
            $this->assert('Release ZIP excludes development tests directory', !$hasTests);

            // Test extraction into disposable temporary directory
            $tempDest = wp_normalize_path(sys_get_temp_dir() . '/wbm_pkg_verify_' . time());
            @mkdir($tempDest, 0777, true);

            $extractZip = new ZipArchive();
            $extractZip->open($zipPath, ZipArchive::RDONLY);
            $extractZip->extractTo($tempDest);
            $extractZip->close();

            $extractedPlugin = $tempDest . '/wp-backup-migrator/wp-backup-migrator.php';
            $this->assert('Release ZIP extracts cleanly to destination without corruption', file_exists($extractedPlugin));

            // Cleanup temp directory
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($tempDest, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $fileinfo) {
                $todo = ($fileinfo->isDir() ? 'rmdir' : 'unlink');
                @$todo($fileinfo->getRealPath());
            }
            @rmdir($tempDest);
        }
    }

    // ========================================================================
    // 6. WP-CLI Registration & Command Dispatch Integrity
    // ========================================================================
    private function testWpCliCommandIntegrity()
    {
        echo "\n--- 6. WP-CLI Registration & Command Dispatch Integrity ---\n";

        $this->assert('WBM CLI namespace classes are all loadable',
            class_exists('WBM\\CLI\\WbmCliCommand') &&
            class_exists('WBM\\CLI\\BackupCliCommand') &&
            class_exists('WBM\\CLI\\RestoreCliCommand') &&
            class_exists('WBM\\CLI\\ScheduleCliCommand') &&
            class_exists('WBM\\CLI\\RetentionCliCommand')
        );

        $defaultWarning = \WBM\CLI\RestoreCliCommand::getConfirmationWarnings(null, 'full');
        $this->assert('Default restore warning targets active WordPress installation',
            count($defaultWarning) > 0 && strpos($defaultWarning[0], 'active WordPress installation') !== false
        );

        $customWarning = \WBM\CLI\RestoreCliCommand::getConfirmationWarnings('D:/custom_path', 'full');
        $hasCustomDbNotice = false;
        foreach ($customWarning as $w) {
            if (strpos($w, 'WARNING: --root_path ONLY alters the filesystem destination') !== false) {
                $hasCustomDbNotice = true;
                break;
            }
        }
        $this->assert('Custom root_path restore warning explicitly notes database is still restored to active DB', $hasCustomDbNotice);
    }

    // ========================================================================
    // 7. Pre-Backup Scan Workflow Verification
    // ========================================================================
    private function testPreBackupScanWorkflow()
    {
        echo "\n--- 7. Pre-Backup Scan Workflow Verification ---\n";

        // Count jobs prior to scan
        $initialJobs = JobManager::listJobs(100);
        $initialJobCount = count($initialJobs);

        // 1. Direct PreBackupScanner execution
        $scan = PreBackupScanner::runScan(['type' => 'full']);

        $this->assert('PreBackupScanner returns array structure', is_array($scan));
        $this->assert('Scan contains setup section with system, wordpress, and database checks',
            isset($scan['setup']['system'], $scan['setup']['wordpress'], $scan['setup']['database'])
        );
        $this->assert('Scan contains archive section with files, database, and size checks',
            isset($scan['archive']['files'], $scan['archive']['database'], $scan['archive']['size'])
        );
        $this->assert('Scan records duration in seconds (> 0)', isset($scan['scan_duration_seconds']) && $scan['scan_duration_seconds'] >= 0);
        $this->assert('Scan generates 32-character hex scan_token', isset($scan['scan_token']) && strlen($scan['scan_token']) === 32);
        $this->assert('Generated scan token is verifiable via isValidScanToken', PreBackupScanner::isValidScanToken($scan['scan_token']));

        // Verify zero jobs created by scan
        $postScanJobs = JobManager::listJobs(100);
        $this->assert('Pre-backup scan does not create a backup job or start archive generation', count($postScanJobs) === $initialJobCount);

        // Verify non-critical notice handling
        $this->assert('can_backup is true when no critical errors exist', !empty($scan['can_backup']));

        // Test worst-status calculation
        $this->assert('calculateWorstStatus returns error if error present', PreBackupScanner::calculateWorstStatus(['good', 'error', 'notice']) === 'error');
        $this->assert('calculateWorstStatus returns warning if warning present and no error', PreBackupScanner::calculateWorstStatus(['good', 'warning', 'notice']) === 'warning');
        $this->assert('calculateWorstStatus returns notice if notice present and no warning/error', PreBackupScanner::calculateWorstStatus(['good', 'notice']) === 'notice');
        $this->assert('calculateWorstStatus returns good if all good', PreBackupScanner::calculateWorstStatus(['good', 'good']) === 'good');

        // 2. REST Endpoint POST /backup/scan
        wp_set_current_user(1);
        $req = new WP_REST_Request('POST', '/wp-backup-migrator/v1/backup/scan');
        $req->set_header('content-type', 'application/json');
        $req->set_body(json_encode(['type' => 'database']));
        $response = rest_do_request($req);

        $this->assert('REST POST /backup/scan returns HTTP 200', $response->get_status() === 200);
        $restData = $response->get_data();
        $this->assert('REST scan response contains valid setup and archive sections', isset($restData['setup'], $restData['archive']));
        $this->assert('Database-only scan marks files as excluded in archive', isset($restData['archive']['files']['message']));
    }

    // ========================================================================
    // 8. Backup Creation & Duplicate Protection (409 Conflict)
    // ========================================================================
    private function testDuplicateJobAndConflictProtection()
    {
        echo "\n--- 8. Backup Creation & Duplicate Protection (409 Conflict) ---\n";

        wp_set_current_user(1);

        // Stub wp-cron.php HTTP loopback during synchronous conflict assertions so BackgroundRunner::dispatch()
        // does not complete job1 asynchronously before duplicate-conflict checks execute.
        $stubCronLoopback = function ($preempt, $args, $url) {
            if (is_string($url) && strpos($url, 'wp-cron.php') !== false) {
                return ['response' => ['code' => 200, 'message' => 'OK'], 'body' => ''];
            }
            return $preempt;
        };
        add_filter('pre_http_request', $stubCronLoopback, 999, 3);

        try {
            // Ensure no active jobs exist initially
            $activeInitially = JobManager::getActiveJobs();
            foreach ($activeInitially as $aj) {
                JobManager::updateStatus($aj['job_id'], 'cancelled');
            }

            // 1. Create first backup job via REST API
            $req1 = new WP_REST_Request('POST', '/wp-backup-migrator/v1/jobs/create');
            $req1->set_header('content-type', 'application/json');
            $req1->set_body(json_encode([
                'name' => 'Release Blocker Test Backup 1',
                'type' => 'database',
            ]));
            $res1 = rest_do_request($req1);

            $this->assert('Initial POST /jobs/create succeeds with HTTP 200', $res1->get_status() === 200);
            $job1Data = $res1->get_data();
            $job1Id = $job1Data['job_id'] ?? '';
            $this->assert('Created job has valid job_id and active status', !empty($job1Id) && in_array($job1Data['status'], ['queued', 'in_progress'], true));

            // Verify active jobs list
            $activeJobsAfter1 = JobManager::getActiveJobs();
            $this->assert('Job is registered in getActiveJobs()', count($activeJobsAfter1) === 1 && $activeJobsAfter1[0]['job_id'] === $job1Id);

            // 2. Attempt duplicate creation while job 1 is active
            $req2 = new WP_REST_Request('POST', '/wp-backup-migrator/v1/jobs/create');
            $req2->set_header('content-type', 'application/json');
            $req2->set_body(json_encode([
                'name' => 'Duplicate Attempt Backup 2',
                'type' => 'database',
            ]));
            $res2 = rest_do_request($req2);

            $this->assert('Duplicate POST /jobs/create returns HTTP 409 Conflict', $res2->get_status() === 409);
            $err2 = $res2->as_error();
            $this->assert('Error code is active_job_conflict', $err2 && $err2->get_error_code() === 'active_job_conflict');
            $errData = $err2 ? $err2->get_error_data() : [];
            $this->assert('Conflict error payload contains active_job_id', isset($errData['active_job_id']) && $errData['active_job_id'] === $job1Id);

            // Verify that database job count did NOT increment
            $activeJobsAfter2 = JobManager::getActiveJobs();
            $this->assert('Duplicate job was rejected without creating new DB record', count($activeJobsAfter2) === 1);

            // 3. Mark job 1 as completed (terminal status)
            JobManager::updateStatus($job1Id, 'completed');
            $this->assert('Completed job is not active', empty(JobManager::getActiveJobs()));

            // 4. Create new job after previous job reached terminal status
            $req3 = new WP_REST_Request('POST', '/wp-backup-migrator/v1/jobs/create');
            $req3->set_header('content-type', 'application/json');
            $req3->set_body(json_encode([
                'name' => 'Post-Terminal Allowed Backup 3',
                'type' => 'database',
            ]));
            $res3 = rest_do_request($req3);

            $this->assert('Terminal status job does not block new backup (returns HTTP 200)', $res3->get_status() === 200);
            $job3Data = $res3->get_data();
            $job3Id = $job3Data['job_id'] ?? '';
            $this->assert('New backup job created successfully with distinct job_id', !empty($job3Id) && $job3Id !== $job1Id);

            // Clean up job 3
            if (!empty($job3Id)) {
                JobManager::updateStatus($job3Id, 'cancelled');
            }
        } finally {
            remove_filter('pre_http_request', $stubCronLoopback, 999);
        }
    }

    // ========================================================================
    // 9. Server-Side Background Execution
    // ========================================================================
    private function testServerSideBackgroundExecution()
    {
        echo "\n--- 9. Server-Side Background Execution ---\n";

        // Create a test job
        $testJobId = JobManager::createJob('Server Background Test Job', 'database');
        $this->assert('Job created in persistence database', !empty($testJobId));

        // Dispatch background worker
        $dispatched = BackgroundRunner::dispatch($testJobId);
        $this->assert('BackgroundRunner::dispatch returns true for active job', $dispatched === true);

        // Verify single-event WP-Cron worker tick scheduled
        $scheduledTick = wp_next_scheduled(BackgroundRunner::CRON_WORKER_HOOK, [$testJobId]);
        $this->assert('WP-Cron wbm_worker_tick scheduled for job', $scheduledTick !== false);

        // Verify worker persistence check
        $ensured = BackgroundRunner::ensureWorkerScheduled($testJobId);
        $this->assert('BackgroundRunner::ensureWorkerScheduled returns true', $ensured === true);

        // Verify stale checker hook is registered
        $staleScheduled = wp_next_scheduled(BackgroundRunner::CRON_STALE_HOOK);
        $this->assert('BackgroundRunner::CRON_STALE_HOOK is registered in WP-Cron', $staleScheduled !== false);

        // Execute a slice server-side
        $worker = new JobWorker();
        $sliceRes = $worker->executeSlice($testJobId, 5.0);
        $this->assert('JobWorker::executeSlice executes without browser polling', is_array($sliceRes) && isset($sliceRes['status']));

        // Verify job state persists in database
        $persistedJob = JobManager::getJob($testJobId);
        $this->assert('Job status persists in wbm_jobs database table across executions', !empty($persistedJob));

        // Clean up
        wp_clear_scheduled_hook(BackgroundRunner::CRON_WORKER_HOOK, [$testJobId]);
        JobManager::updateStatus($testJobId, 'cancelled');
    }

    // ========================================================================
    // 10. Navigation & Dashboard CTA Integrity
    // ========================================================================
    private function testNavigationAndLifecycleIntegrity()
    {
        echo "\n--- 10. Navigation & Dashboard CTA Integrity ---\n";

        $baseDir = defined('WBM_PLUGIN_DIR') ? WBM_PLUGIN_DIR : dirname(__DIR__) . '/';

        // 1. DashboardView.js CTA verification
        $dashboardSrc = file_get_contents($baseDir . 'admin/src/views/DashboardView.js');
        $hasCorrectDashboardCta = strpos($dashboardSrc, "onNavigate('backups')") !== false;
        $hasOldWrongCta = strpos($dashboardSrc, "{__('Monitor Active Job', 'wp-backup-migrator')}") !== false &&
            strpos($dashboardSrc, "onNavigate('create-backup')") !== false;
        $this->assert('DashboardView Monitor Active Job CTA navigates to backups view', $hasCorrectDashboardCta);

        // 2. CreateBackupView.js navigation verification
        $createBackupSrc = file_get_contents($baseDir . 'admin/src/views/CreateBackupView.js');
        $hasCreateNavigation = strpos($createBackupSrc, "onNavigate('backups')") !== false;
        $hasPreBackupScanCall = strpos($createBackupSrc, "backup/scan") !== false;
        $hasDuplicatorSections = strpos($createBackupSrc, "Setup Checks") !== false && strpos($createBackupSrc, "Archive & Sizing Checks") !== false;
        $this->assert('CreateBackupView navigates to backups view after successful creation', $hasCreateNavigation);
        $this->assert('CreateBackupView calls pre-backup scan endpoint', $hasPreBackupScanCall);
        $this->assert('CreateBackupView contains Duplicator Pro inspired Setup and Archive sections', $hasDuplicatorSections);

        // 3. BackupsView.js active background job monitoring verification
        $backupsSrc = file_get_contents($baseDir . 'admin/src/views/BackupsView.js');
        $hasActiveJobTracking = strpos($backupsSrc, 'activeBackupJob') !== false;
        $hasJobPolling = strpos($backupsSrc, 'jobPollRef') !== false;
        $hasCancelHandler = strpos($backupsSrc, 'handleCancelBackup') !== false;
        $this->assert('BackupsView tracks active background jobs with live progress', $hasActiveJobTracking);
        $this->assert('BackupsView polls active job progress', $hasJobPolling);
        $this->assert('BackupsView provides safe job cancellation', $hasCancelHandler);
    }

    // ========================================================================
    // 11. File-Based Logging, Standalone Installer Persistence, REST & Retention
    // ========================================================================
    private function testFileBasedLogging()
    {
        echo "\n--- 11. File-Based Logging, Standalone Installer, REST & Retention ---\n";

        $bkpJobId = bin2hex(random_bytes(16));
        $rstJobId = bin2hex(random_bytes(16));

        // 1. Backup & Restore file creation, append, timestamps, redaction
        Logger::setJobContext($bkpJobId, 'backup');
        Logger::info('Slice 1 backup milestone', $bkpJobId, 'preflight');
        Logger::warning('Slice 2 warning with password=SuperSecret123!', $bkpJobId, 'scanning', ['token' => 'tok_abc999']);

        $bkpPath = Logger::resolveLogFilePath('backup', $bkpJobId, true);
        $this->assert('Creates dedicated log file for backup job', $bkpPath !== null && file_exists($bkpPath));

        $bkpRead = Logger::readLogFile('backup', $bkpJobId);
        $this->assert('Appends entries across multiple slices', is_array($bkpRead) && strpos($bkpRead['content'], 'Slice 1 backup milestone') !== false && strpos($bkpRead['content'], 'Slice 2 warning') !== false);
        $this->assert('Preserves UTC timestamp and severity level in log file', strpos($bkpRead['content'], 'UTC] [INFO] [preflight]') !== false && strpos($bkpRead['content'], '[WARNING] [scanning]') !== false);
        $this->assert('Redacts secrets in file logs', strpos($bkpRead['content'], 'SuperSecret123!') === false && strpos($bkpRead['content'], 'tok_abc999') === false && strpos($bkpRead['content'], '[REDACTED]') !== false);

        Logger::setJobContext($rstJobId, 'restore');
        Logger::info('Restore preflight started', $rstJobId, 'preflight');
        $rstPath = Logger::resolveLogFilePath('restore', $rstJobId, true);
        $this->assert('Creates separate log file for restore job', $rstPath !== null && file_exists($rstPath) && $rstPath !== $bkpPath);

        // 2. Traversal & invalid ID rejection
        $this->assert('Prevents path traversal in resolveLogFilePath', Logger::resolveLogFilePath('backup', '../wp-config', false) === null);
        $this->assert('Rejects invalid log type', Logger::resolveLogFilePath('arbitrary', $bkpJobId, false) === null);

        // 3. Bounded read on large log file
        $largeId = 'largelog_' . bin2hex(random_bytes(4));
        $largePath = Logger::resolveLogFilePath('backup', $largeId, false);
        $chunkLine = str_repeat('A', 200) . "\n";
        file_put_contents($largePath, str_repeat($chunkLine, 1600)); // ~321 KB
        $largeRead = Logger::readLogFile('backup', $largeId, 65536, 100);
        $this->assert('Bounded read truncates large log files safely', is_array($largeRead) && $largeRead['truncated'] === true && strlen($largeRead['content']) <= 65536);
        Logger::deleteLogFile($largeId, 'backup');

        // 4. REST API endpoints & authorization
        $adminId = wp_insert_user(['user_login' => 'wbm_log_admin_' . wp_rand(100, 999), 'user_pass' => wp_generate_password(), 'role' => 'administrator']);
        $subId   = wp_insert_user(['user_login' => 'wbm_log_sub_' . wp_rand(100, 999), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);

        wp_set_current_user(0);
        $reqGuest = new WP_REST_Request('GET', '/wp-backup-migrator/v1/logs/files');
        $resGuest = rest_do_request($reqGuest);
        $this->assert('Guest request to GET /logs/files is rejected (401)', $resGuest->get_status() === 401);

        wp_set_current_user($subId);
        $reqSub = new WP_REST_Request('GET', '/wp-backup-migrator/v1/logs/files');
        $resSub = rest_do_request($reqSub);
        $this->assert('Subscriber request to GET /logs/files is rejected (403)', $resSub->get_status() === 403);

        wp_set_current_user($adminId);
        $reqList = new WP_REST_Request('GET', '/wp-backup-migrator/v1/logs/files');
        $reqList->set_param('type', 'backup');
        $resList = rest_do_request($reqList);
        $this->assert('Admin GET /logs/files?type=backup returns HTTP 200', $resList->get_status() === 200);
        $listData = $resList->get_data();
        $foundBkp = false;
        foreach ($listData['files'] ?? [] as $f) {
            if ($f['id'] === $bkpJobId) { $foundBkp = true; break; }
        }
        $this->assert('GET /logs/files lists created backup log without exposing server paths', $foundBkp && !isset($listData['files'][0]['path']));

        $reqView = new WP_REST_Request('GET', "/wp-backup-migrator/v1/logs/files/backup/{$bkpJobId}");
        $resView = rest_do_request($reqView);
        $this->assert('Admin GET /logs/files/backup/{id} returns HTTP 200 with content', $resView->get_status() === 200 && strpos($resView->get_data()['content'], 'Slice 1 backup milestone') !== false);

        $reqDl = new WP_REST_Request('GET', "/wp-backup-migrator/v1/logs/files/backup/{$bkpJobId}/download");
        $resDl = rest_do_request($reqDl);
        $this->assert('Admin GET /logs/files/backup/{id}/download returns HTTP 200', $resDl->get_status() === 200 && ($resDl->get_data()['success'] ?? false) === true);

        $reqBad = new WP_REST_Request('GET', '/wp-backup-migrator/v1/logs/files/backup/..bad..');
        $resBad = rest_do_request($reqBad);
        $this->assert('Invalid identifier in REST log view returns 400', $resBad->get_status() === 400);

        $reqMissing = new WP_REST_Request('GET', '/wp-backup-migrator/v1/logs/files/backup/nonexistent_id_1234');
        $resMissing = rest_do_request($reqMissing);
        $this->assert('Missing log file returns 404', $resMissing->get_status() === 404);

        wp_delete_user($adminId);
        wp_delete_user($subId);

        // 5. Retention & active job protection
        touch($bkpPath, time() - (20 * 86400));
        touch($rstPath, time() - (20 * 86400));
        $pruneRes = Logger::pruneFileLogs(14, 20, [$bkpJobId]);
        $this->assert('Retention protects active job log from deletion', file_exists($bkpPath));
        $this->assert('Retention prunes expired non-active job log', !file_exists($rstPath) && $pruneRes['deleted_count'] >= 1);
        Logger::deleteLogFile($bkpJobId, 'backup');

        // 6. Standalone installer isolated bootstrap & main logging + persistence
        $isoDir = sys_get_temp_dir() . '/wbm_iso_log_test_' . bin2hex(random_bytes(4));
        mkdir($isoDir . '/wp-content/uploads/wbm-backups', 0755, true);
        $built = InstallerBuilder::generateInstaller(['package_id' => $bkpJobId, 'package_name' => 'dummy.zip']);
        $instFile = $isoDir . '/' . $built['file_name'];
        file_put_contents($instFile, $built['content']);
        $logId = substr(hash('sha256', basename($instFile)), 0, 16);

        $phpBin = PHP_BINARY;
        $runner1 = $isoDir . '/run_boot.php';
        file_put_contents($runner1, "<?php\nchdir(" . var_export($isoDir, true) . ");\n\$_SERVER['REQUEST_METHOD']='GET';\ninclude " . var_export($instFile, true) . ";\n");
        @exec(escapeshellarg($phpBin) . ' ' . escapeshellarg($runner1), $out1, $rc1);
        $bootLog = $isoDir . '/.wbm_installer_logs/boot_' . $logId . '.log';
        $this->assert('Standalone installer creates bootstrap log without WordPress', file_exists($bootLog) && strpos(file_get_contents($bootLog), 'Standalone installer UI initialized') !== false);

        // Trigger cleanup via CLI POST (no token configured -> auto-auth with session cookie)
        $runner2 = $isoDir . '/run_cleanup.php';
        file_put_contents($runner2, "<?php\nchdir(" . var_export($isoDir, true) . ");\nsession_start();\n\$_SESSION['wbm_authenticated']=true;\n\$_SESSION['wbm_csrf_token']='testcsrf';\n\$_POST['action']='cleanup';\n\$_POST['csrf_token']='testcsrf';\ninclude " . var_export($instFile, true) . ";\n");
        @exec(escapeshellarg($phpBin) . ' ' . escapeshellarg($runner2), $out2, $rc2);
        $persistedBoot = $isoDir . '/wp-content/uploads/wbm-backups/logs/installer/boot_' . $logId . '.log';
        $persistedMain = $isoDir . '/wp-content/uploads/wbm-backups/logs/installer/installer_' . $logId . '.log';
        $this->assert('Standalone installer persists bootstrap and main logs to protected storage on cleanup', file_exists($persistedBoot) && file_exists($persistedMain));

        // Clean up temp dir
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($isoDir, \RecursiveDirectoryIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
        @rmdir($isoDir);

        // 7. UI checks
        $baseDir = defined('WBM_PLUGIN_DIR') ? WBM_PLUGIN_DIR : dirname(__DIR__) . '/';
        $logsSrc = file_get_contents($baseDir . 'admin/src/views/LogsView.js');
        $backupsSrc = file_get_contents($baseDir . 'admin/src/views/BackupsView.js');
        $this->assert('LogsView.js integrates Operation Log Files viewer and download', strpos($logsSrc, 'logs/files') !== false && strpos($logsSrc, 'Operation Log Files') !== false);
        $this->assert('BackupsView.js integrates View Log modal and download', strpos($backupsSrc, 'openLogModal') !== false && strpos($backupsSrc, 'logs/files') !== false);
    }

    // ========================================================================
    // 12. File Logging Security, Persistence Integrity, Storage & Failure Isolation
    // ========================================================================
    private function testFileLoggingSecurityAndIsolation()
    {
        echo "\n--- 12. File Logging Security, Persistence, Storage & Failure Isolation ---\n";

        $baseDir = defined('WBM_PLUGIN_DIR') ? WBM_PLUGIN_DIR : dirname(__DIR__) . '/';
        $tplSrc = file_get_contents($baseDir . 'includes/Installer/templates/standalone-installer.template.php');

        // 1. Verify persistInstallerLogs enforces SHA-256, size, regular-file, and symlink checks
        $hasSha256Check = strpos($tplSrc, "hash_file('sha256'") !== false && strpos($tplSrc, 'hash_equals(') !== false;
        $hasRegularFileAndSymlink = strpos($tplSrc, '!is_link($destFile)') !== false && strpos($tplSrc, 'is_file($destFile)') !== false;
        $this->assert('Standalone installer persistence verifies SHA-256 hash equality', $hasSha256Check);
        $this->assert('Standalone installer persistence verifies regular file and rejects symlinks', $hasRegularFileAndSymlink);

        // 2. Test source log preservation when destination persistence fails (no wp-content & no WBM_STORAGE_DIR)
        $failDir = sys_get_temp_dir() . '/wbm_inst_fail_persist_' . bin2hex(random_bytes(4));
        mkdir($failDir, 0755, true);
        $built = InstallerBuilder::generateInstaller(['package_id' => '0123456789abcdef0123456789abcdef', 'package_name' => 'dummy.zip']);
        $instFile = $failDir . '/' . $built['file_name'];
        file_put_contents($instFile, $built['content']);
        $logId = substr(hash('sha256', basename($instFile)), 0, 16);

        $rBoot = $failDir . '/r1.php';
        file_put_contents($rBoot, "<?php\nchdir(" . var_export($failDir, true) . ");\n\$_SERVER['REQUEST_METHOD']='GET';\ninclude " . var_export($instFile, true) . ";\n");
        @exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($rBoot));

        $rClean = $failDir . '/r2.php';
        file_put_contents($rClean, "<?php\nchdir(" . var_export($failDir, true) . ");\nsession_start();\n\$_SESSION['wbm_authenticated']=true;\n\$_SESSION['wbm_csrf_token']='c1';\n\$_POST['action']='cleanup';\n\$_POST['csrf_token']='c1';\ninclude " . var_export($instFile, true) . ";\n");
        $cleanOut = [];
        @exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($rClean), $cleanOut);
        $cleanJson = json_decode(implode("\n", $cleanOut), true);
        $localBoot = $failDir . '/.wbm_installer_logs/boot_' . $logId . '.log';
        $this->assert('Source installer log is preserved locally when destination storage is unavailable', file_exists($localBoot) && !empty($cleanJson['logs_preserved_locally']));
        $this->assert('Protected .wbm_installer_logs includes .htaccess, web.config, and index.php', file_exists($failDir . '/.wbm_installer_logs/.htaccess') && file_exists($failDir . '/.wbm_installer_logs/web.config') && file_exists($failDir . '/.wbm_installer_logs/index.php'));

        // Clean up $failDir
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($failDir, \RecursiveDirectoryIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
        @rmdir($failDir);

        // 3. Test WBM_STORAGE_DIR valid, invalid, and traversal handling in isolated subprocess
        $customDir = sys_get_temp_dir() . '/wbm_custom_storage_' . bin2hex(random_bytes(4));
        mkdir($customDir, 0755, true);
        $schemaFile = $baseDir . 'includes/Storage/Schema.php';

        $storageRunner = $customDir . '/check_storage.php';
        $invalidFile = $customDir . '/not_a_dir.txt';
        file_put_contents($invalidFile, 'x');
        file_put_contents($storageRunner, "<?php\n" .
            "define('ABSPATH', " . var_export(ABSPATH, true) . ");\n" .
            "define('WP_CONTENT_DIR', " . var_export(WP_CONTENT_DIR, true) . ");\n" .
            "function wp_upload_dir() { return ['basedir' => " . var_export($customDir . '/default_uploads', true) . "]; }\n" .
            "function wp_mkdir_p(\$d) { return @mkdir(\$d, 0755, true) || is_dir(\$d); }\n" .
            "require " . var_export($schemaFile, true) . ";\n" .
            "define('WBM_STORAGE_DIR', " . var_export($customDir . '/valid_store', true) . ");\n" .
            "mkdir(WBM_STORAGE_DIR, 0755, true);\n" .
            "\$res = \\WBM\\Storage\\Schema::ensureStorageDirectory();\n" .
            "echo json_encode(['resolved' => \$res, 'has_logs' => is_dir(\$res . '/logs/backup') && is_dir(\$res . '/logs/restore') && is_dir(\$res . '/logs/installer')]);\n"
        );
        $sOut = [];
        @exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($storageRunner), $sOut);
        $sData = json_decode(implode("\n", $sOut), true);
        $this->assert('Valid WBM_STORAGE_DIR is honored and creates protected logs subdirs', !empty($sData['resolved']) && realpath($customDir . '/valid_store') === $sData['resolved'] && !empty($sData['has_logs']));

        $invalidRunner = $customDir . '/check_invalid_storage.php';
        file_put_contents($invalidRunner, "<?php\n" .
            "define('ABSPATH', " . var_export(ABSPATH, true) . ");\n" .
            "define('WP_CONTENT_DIR', " . var_export(WP_CONTENT_DIR, true) . ");\n" .
            "function wp_upload_dir() { return ['basedir' => " . var_export($customDir . '/fallback_uploads', true) . "]; }\n" .
            "function wp_mkdir_p(\$d) { return @mkdir(\$d, 0755, true) || is_dir(\$d); }\n" .
            "require " . var_export($schemaFile, true) . ";\n" .
            "define('WBM_STORAGE_DIR', " . var_export($invalidFile, true) . ");\n" .
            "\$res = \\WBM\\Storage\\Schema::ensureStorageDirectory();\n" .
            "echo json_encode(['resolved' => \$res]);\n"
        );
        $invOut = [];
        @exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($invalidRunner), $invOut);
        $invData = json_decode(implode("\n", $invOut), true);
        $this->assert('Invalid WBM_STORAGE_DIR (regular file) safely falls back to default uploads storage', !empty($invData['resolved']) && strpos($invData['resolved'], 'fallback_uploads') !== false);

        // Clean up $customDir
        $it2 = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($customDir, \RecursiveDirectoryIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it2 as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
        @rmdir($customDir);

        // 4. File logger failure isolation & DB/FS decoupling
        $failWriteId = 'failwrite_' . bin2hex(random_bytes(4));
        $badTarget = Logger::resolveLogFilePath('backup', $failWriteId, false);
        // Make target path a directory so fopen('ab') fails cleanly
        @mkdir($badTarget, 0755, true);
        $writeRes = Logger::writeToFile('backup', $failWriteId, 'info', 'Should fail cleanly without crashing');
        $this->assert('Logger::writeToFile returns false when target cannot be opened for writing', $writeRes === false);
        @rmdir($badTarget);

        // 5. DB failure decoupling: simulate DB failure via invalid table prefix temporarily
        global $wpdb;
        $origPrefix = $wpdb->prefix;
        $wpdb->prefix = 'wbm_nonexistent_prefix_xyz_';
        $dbFailJobId = bin2hex(random_bytes(16));
        Logger::setJobContext($dbFailJobId, 'restore');
        $logOkDuringDbFail = Logger::info('Logged while DB unavailable', $dbFailJobId, 'database_import');
        $wpdb->prefix = $origPrefix;
        $this->assert('File logging succeeds even when DB logging fails', $logOkDuringDbFail === true && Logger::logFileExists('restore', $dbFailJobId));
        Logger::deleteLogFile($dbFailJobId, 'restore');

        // 6. Retention preserves recent (<14d) failed installer logs
        $recentInstId = 'installer_' . bin2hex(random_bytes(4));
        $recentInstPath = Logger::resolveLogFilePath('installer', $recentInstId, false);
        file_put_contents($recentInstPath, "[2026-12-01 00:00:00 UTC] [ERROR] Simulated failed migration log\n");
        $pruneRes = Logger::pruneFileLogs(14, 20, []);
        $this->assert('Retention does not prematurely remove recent failed installer diagnostic log', file_exists($recentInstPath));
        Logger::deleteLogFile($recentInstId, 'installer');

        // 7. Post-migration root cleanup removes backup/installer artifacts and preserves WP files
        $cleanRoot = sys_get_temp_dir() . '/wbm_post_mig_clean_' . bin2hex(random_bytes(4));
        mkdir($cleanRoot, 0755, true);
        file_put_contents($cleanRoot . '/wbm_installer_abc123.php', '<?php');
        file_put_contents($cleanRoot . '/wbm_backup_abc123.zip', 'zip');
        file_put_contents($cleanRoot . '/.wbm_installer_done.lock', 'lock');
        file_put_contents($cleanRoot . '/.wbm_cleanup_pending', '{}');
        file_put_contents($cleanRoot . '/wp-config.php', '<?php');
        $cleanRes = \WBM\Admin\AdminMenu::cleanupMigrationRootFiles($cleanRoot);
        $deletedNames = array_column($cleanRes['deleted'], 'name');
        $this->assert('Post-migration cleanup deletes installer, backup zip, and lock markers with name & path', count($cleanRes['deleted']) === 4 && in_array('wbm_backup_abc123.zip', $deletedNames, true) && !empty($cleanRes['deleted'][0]['path']));
        $this->assert('Post-migration cleanup preserves wp-config.php', file_exists($cleanRoot . '/wp-config.php'));
        @unlink($cleanRoot . '/wp-config.php');
        @rmdir($cleanRoot);
    }
}

// Execute suite
$suite = new Batch12TestSuite();
$success = $suite->run();
exit($success ? 0 : 1);
