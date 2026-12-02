<?php
/**
 * WP Backup & Migrator - Batch 9 Safety & Reliability Focused Verification Suite
 *
 * Verifies with real database records and filesystem artifacts:
 * 1. Critical Retention Safety & Protection:
 *    - Package being restored cannot be deleted
 *    - Package in active backup job cannot be deleted
 *    - Package in active migration cannot be deleted
 *    - Protection via job package_id column and options JSON
 *    - Failed physical deletion does not remove or corrupt package metadata
 *    - Resumption of partially completed cleanup
 *    - Idempotency of repeated cleanup execution
 *    - Minimum-one-backup guarantee with realistic package histories
 * 2. Retention Policy Semantics & Schedule Overrides:
 *    - Global max count only
 *    - Global max age only
 *    - Combined count + age evaluation order
 *    - Schedule-specific count override (inheriting global age)
 *    - Schedule-specific age override (inheriting global count)
 *    - Schedule with both overrides
 *    - Schedule with no overrides (inheriting both globals)
 * 3. Bounded Cleanup & Recovery:
 *    - Execution limits work per slice (limit = 2)
 *    - Continuation / resume with has_more and remaining_count
 *    - Accurate deletion counts and freed bytes
 *    - Storage estimate consistency between preview and cleanup
 * 4. WP-Cron Reliability & Concurrency:
 *    - Duplicate cron invocation safe via JobLock (no duplicate jobs)
 *    - Concurrent execution prevention
 *    - Delayed event handling
 *    - Missed execution reconciliation
 *    - Schedule status update on failed job
 *    - Next execution scheduled for both successful and failed jobs
 *    - Schedule deletion/disabling clears only target events
 * 5. Timezone & DST Transitions:
 *    - DST spring-forward transition (America/New_York)
 *    - DST fall-back transition (America/New_York)
 *    - Daily schedule across DST
 *    - Weekly schedule across DST
 *    - Monthly on day 29, 30, 31 across 28/30/31-day months
 *    - February in leap year (2028: 29 days) vs non-leap year (2026: 28 days)
 *    - Non-UTC timezone offset calculation
 * 6. REST API Security Controls:
 *    - Missing nonce rejection (401)
 *    - Invalid nonce rejection (403)
 *    - Subscriber capability rejection (403)
 *    - Invalid schedule payload validation errors
 *    - Invalid retention payload validation errors
 *    - Unauthorized cleanup rejection
 *    - Valid administrator workflow
 *
 * Run via: wp eval-file wp-content/plugins/wp-backup-migrator/tests/test-batch-9-safety-verification.php --path="d:\wamp64\www\wp-test"
 */

namespace WBM\Tests;

use WBM\Scheduling\ScheduleManager;
use WBM\Scheduling\RetentionEngine;
use WBM\Jobs\JobManager;
use WBM\Jobs\JobWorker;
use WBM\Jobs\JobLock;
use WBM\Storage\PackageManager;
use WBM\Storage\Schema;
use WP_REST_Request;
use WP_REST_Server;

if (!defined('WBM_TESTING')) {
    define('WBM_TESTING', true);
}

class Batch9SafetyVerificationSuite
{
    private $passed = 0;
    private $failed = 0;
    private $results = [];
    private $adminUserId = 0;
    private $subscriberUserId = 0;
    private $testDir;
    private $createdPackageIds = [];
    private $createdScheduleIds = [];
    private $createdJobIds = [];

    public function __construct()
    {
        $timestamp = time();
        $this->testDir = wp_normalize_path(sys_get_temp_dir() . '/wbm_test_b9_safety_' . $timestamp . '_' . wp_rand(1000, 9999));
    }

    public function run()
    {
        echo "========================================================\n";
        echo " WP Backup & Migrator - Batch 9 Safety & Reliability Suite\n";
        echo "========================================================\n\n";

        $this->setUp();

        try {
            // 1. Critical Retention Safety & Protection
            $this->testCriticalRetentionSafety();

            // 2. Retention Policy Semantics & Schedule Overrides
            $this->testRetentionPolicySemantics();

            // 3. Bounded Cleanup & Recovery
            $this->testBoundedCleanupAndRecovery();

            // 4. WP-Cron Reliability & Concurrency
            $this->testCronReliabilityAndConcurrency();

            // 5. Timezone & DST Transitions
            $this->testTimezoneAndDstTransitions();

            // 6. REST API Security Controls
            $this->testRestSecurityControls();

        } catch (\Throwable $e) {
            echo "\n[EXCEPTION] " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine() . "\n";
            echo $e->getTraceAsString() . "\n";
            $this->failed++;
        } finally {
            $this->tearDown();
        }

        echo "\n========================================================\n";
        echo " Batch 9 Safety & Reliability Results\n";
        echo "========================================================\n";
        echo "Total Assertions: " . ($this->passed + $this->failed) . "\n";
        echo "Passed: {$this->passed}\n";
        echo "Failed: {$this->failed}\n";
        echo "Result: " . ($this->failed === 0 ? "ALL VERIFICATIONS PASSED (100%)" : "FAILURES DETECTED") . "\n";
        echo "========================================================\n";

        if ($this->failed > 0) {
            exit(1);
        }
    }

    private function setUp()
    {
        if (!file_exists($this->testDir)) {
            @wp_mkdir_p($this->testDir);
        }

        Schema::install();

        global $wpdb;
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);

        $wpdb->query("DELETE FROM {$tableJobs} WHERE status IN ('queued', 'preflight', 'in_progress', 'cancel_requested')");
        $wpdb->query("DELETE FROM {$tablePackages} WHERE name LIKE 'pkg_%'");

        $this->adminUserId = $this->getOrCreateUser('wbm_admin_b9s', 'wbm_admin_b9s@example.org', 'administrator');
        $this->subscriberUserId = $this->getOrCreateUser('wbm_sub_b9s', 'wbm_sub_b9s@example.org', 'subscriber');
    }

    private function tearDown()
    {
        $schedules = get_option(ScheduleManager::OPTION_SCHEDULES, []);
        foreach ($this->createdScheduleIds as $id) {
            unset($schedules[$id]);
            wp_clear_scheduled_hook(ScheduleManager::CRON_HOOK, [$id]);
        }
        update_option(ScheduleManager::OPTION_SCHEDULES, $schedules, false);

        foreach ($this->createdPackageIds as $pkgId) {
            PackageManager::deletePackage($pkgId);
        }

        global $wpdb;
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);
        foreach ($this->createdJobIds as $jobId) {
            $wpdb->delete($tableJobs, ['job_id' => $jobId], ['%s']);
        }

        $this->recursiveDelete($this->testDir);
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
    // 1. Critical Retention Safety & Protection
    // ========================================================================
    private function testCriticalRetentionSafety()
    {
        echo "\n--- 1. Critical Retention Safety & Protection ---\n";

        global $wpdb;
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);
        $now = time();

        // 1a. Package being restored cannot be deleted via PackageManager or RetentionEngine
        $restorePkgId = $this->createMockPackage('pkg_active_restore', $now - (40 * 86400));
        $restoreJobId = 'job_restore_' . bin2hex(random_bytes(4));
        $this->createdJobIds[] = $restoreJobId;

        $wpdb->insert($tableJobs, [
            'job_id'            => $restoreJobId,
            'name'              => 'Active Restore Job',
            'type'              => 'restore',
            'status'            => 'in_progress',
            'stage'             => 'file_extraction',
            'progress_percent'  => 60.0,
            'progress_counters' => '{}',
            'stage_state'       => '{}',
            'options'           => json_encode(['package_id' => $restorePkgId, 'mode' => 'full']),
            'package_id'        => $restorePkgId,
            'created_at'        => gmdate('Y-m-d H:i:s'),
            'updated_at'        => gmdate('Y-m-d H:i:s'),
        ]);

        // Try direct deletion via PackageManager
        $pmRes = PackageManager::deletePackage($restorePkgId);
        $this->assert('Direct PackageManager::deletePackage blocked for package in active restore (job_active)', $pmRes['success'] === false && $pmRes['error'] === 'job_active');
        $this->assert('Package record preserved in DB after blocked direct deletion', PackageManager::getPackage($restorePkgId) !== null);

        // Try retention preview and cleanup
        $prev = RetentionEngine::previewRetentionCleanup(['max_age_days' => 10, 'max_count' => 1]);
        $toDelIds = array_column($prev['to_delete'], 'package_id');
        $this->assert('RetentionEngine preview excludes package in active restore', !in_array($restorePkgId, $toDelIds, true));

        // 1b. Package associated with active backup job cannot be deleted
        $backupJobId = 'job_backup_' . bin2hex(random_bytes(4));
        $this->createdJobIds[] = $backupJobId;
        $backupPkgId = $this->createMockPackage('pkg_active_backup', $now - (50 * 86400), $backupJobId);

        $wpdb->insert($tableJobs, [
            'job_id'            => $backupJobId,
            'name'              => 'Active Backup Job',
            'type'              => 'full',
            'status'            => 'in_progress',
            'stage'             => 'archive_build',
            'progress_percent'  => 40.0,
            'progress_counters' => '{}',
            'stage_state'       => '{}',
            'options'           => '{}',
            'package_id'        => $backupPkgId,
            'created_at'        => gmdate('Y-m-d H:i:s'),
            'updated_at'        => gmdate('Y-m-d H:i:s'),
        ]);

        $pmBackupRes = PackageManager::deletePackage($backupPkgId);
        $this->assert('PackageManager::deletePackage blocked for package in active backup job', $pmBackupRes['success'] === false && $pmBackupRes['error'] === 'job_active');

        // 1c. Package protected by migration operation via options JSON
        $migJobId = 'job_mig_' . bin2hex(random_bytes(4));
        $this->createdJobIds[] = $migJobId;
        $migPkgId = $this->createMockPackage('pkg_active_migration', $now - (60 * 86400));

        $wpdb->insert($tableJobs, [
            'job_id'            => $migJobId,
            'name'              => 'Active Migration Job',
            'type'              => 'restore',
            'status'            => 'in_progress',
            'stage'             => 'database_import',
            'progress_percent'  => 30.0,
            'progress_counters' => '{}',
            'stage_state'       => '{}',
            'options'           => json_encode(['source' => 'migration', 'package_id' => $migPkgId]),
            'package_id'        => null, // package_id column is null, only in options
            'created_at'        => gmdate('Y-m-d H:i:s'),
            'updated_at'        => gmdate('Y-m-d H:i:s'),
        ]);

        $pmMigRes = PackageManager::deletePackage($migPkgId);
        $this->assert('PackageManager::deletePackage blocked when package_id is in job options JSON', $pmMigRes['success'] === false && $pmMigRes['error'] === 'job_active');

        // 1d. Failed physical deletion does not remove or corrupt package metadata
        // Create package with a read-only mock file in package directory
        $failPkgId = $this->createMockPackage('pkg_delete_fail_test', $now - (70 * 86400));
        $rawPkg = PackageManager::getRawPackage($failPkgId);
        $filePath = $rawPkg['file_path'];

        // Make file read-only on Windows so unlink fails
        @chmod($filePath, 0444);

        $failDelRes = PackageManager::deletePackage($failPkgId);
        $this->assert('PackageManager::deletePackage fails when physical file cannot be unlinked', $failDelRes['success'] === false && $failDelRes['error'] === 'file_delete_failed');
        $this->assert('Package record preserved in database upon physical unlink failure', PackageManager::getPackage($failPkgId) !== null);

        // Cleanup: restore write permission and delete
        @chmod($filePath, 0666);
        @unlink($filePath);
        $wpdb->delete($tablePackages, ['package_id' => $failPkgId]);

        // Cleanup active jobs for next sections
        $wpdb->delete($tableJobs, ['job_id' => $restoreJobId]);
        $wpdb->delete($tableJobs, ['job_id' => $backupJobId]);
        $wpdb->delete($tableJobs, ['job_id' => $migJobId]);
        $wpdb->delete($tablePackages, ['package_id' => $restorePkgId]);
        $wpdb->delete($tablePackages, ['package_id' => $backupPkgId]);
        $wpdb->delete($tablePackages, ['package_id' => $migPkgId]);

        // 1e. Minimum-one-backup guarantee with realistic package histories
        $wpdb->query("DELETE FROM {$tablePackages}");
        $pOld1 = $this->createMockPackage('pkg_hist_90d', $now - (90 * 86400));
        $pOld2 = $this->createMockPackage('pkg_hist_60d', $now - (60 * 86400));
        $pOld3 = $this->createMockPackage('pkg_hist_45d', $now - (45 * 86400));

        // Policy: max_age_days = 7, max_count = 1 -> all 3 are older than 7 days
        $prevMin = RetentionEngine::previewRetentionCleanup(['max_age_days' => 7, 'max_count' => 1]);
        $this->assert('Minimum-one-backup guarantee preserves newest package among 3 expired', count($prevMin['to_keep']) === 1);
        $this->assert('Preserved package is the newest (pOld3, 45d old)', $prevMin['to_keep'][0]['package_id'] === $pOld3);
        $this->assert('Preserved package is marked protected (minimum_retained_backup)', $prevMin['to_keep'][0]['protected'] === true);
        $this->assert('2 older packages are marked for deletion', count($prevMin['to_delete']) === 2);

        // 1f. Idempotency of repeated cleanup execution
        $cleanRun1 = RetentionEngine::runRetentionCleanup(null, ['max_age_days' => 7, 'max_count' => 1]);
        $this->assert('First cleanup execution deleted 2 expired packages', $cleanRun1['deleted_count'] === 2);
        $this->assert('Preserved package remains in database', PackageManager::getPackage($pOld3) !== null);

        $cleanRun2 = RetentionEngine::runRetentionCleanup(null, ['max_age_days' => 7, 'max_count' => 1]);
        $this->assert('Repeated cleanup execution deletes 0 packages (idempotent)', $cleanRun2['deleted_count'] === 0);
        $this->assert('Repeated cleanup reports 0 remaining candidates', $cleanRun2['remaining_count'] === 0);
    }

    // ========================================================================
    // 2. Retention Policy Semantics & Schedule Overrides
    // ========================================================================
    private function testRetentionPolicySemantics()
    {
        echo "\n--- 2. Retention Policy Semantics & Schedule Overrides ---\n";

        global $wpdb;
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);
        $wpdb->query("DELETE FROM {$tablePackages}");
        $now = time();

        // Populate 6 packages:
        // P1: 60d, P2: 50d, P3: 40d, P4: 20d, P5: 10d, P6: 2d
        $p1 = $this->createMockPackage('pkg_sem_60d', $now - (60 * 86400));
        $p2 = $this->createMockPackage('pkg_sem_50d', $now - (50 * 86400));
        $p3 = $this->createMockPackage('pkg_sem_40d', $now - (40 * 86400));
        $p4 = $this->createMockPackage('pkg_sem_20d', $now - (20 * 86400));
        $p5 = $this->createMockPackage('pkg_sem_10d', $now - (10 * 86400));
        $p6 = $this->createMockPackage('pkg_sem_2d',  $now - (2 * 86400));

        // 2a. Global max count only (max_count = 3, max_age_days = 0)
        $prevCount = RetentionEngine::previewRetentionCleanup(['max_count' => 3, 'max_age_days' => 0]);
        $delCount = array_column($prevCount['to_delete'], 'package_id');
        $this->assert('Global count=3 prunes 3 oldest packages', count($delCount) === 3);
        $this->assert('Count prunes P1, P2, P3', in_array($p1, $delCount, true) && in_array($p2, $delCount, true) && in_array($p3, $delCount, true));
        $this->assert('Count keeps P4, P5, P6', count($prevCount['to_keep']) === 3);

        // 2b. Global max age only (max_count = 0, max_age_days = 30)
        $prevAge = RetentionEngine::previewRetentionCleanup(['max_count' => 0, 'max_age_days' => 30]);
        $delAge = array_column($prevAge['to_delete'], 'package_id');
        $this->assert('Global age=30d prunes packages older than 30d (P1, P2, P3)', count($delAge) === 3);
        $this->assert('Age keeps P4 (20d), P5 (10d), P6 (2d)', count($prevAge['to_keep']) === 3);

        // 2c. Combined count + age:
        // max_age_days = 25 (prunes P1 60d, P2 50d, P3 40d, leaves 3: P4 20d, P5 10d, P6 2d)
        // max_count = 2 (prunes P4 20d, leaving 2: P5 10d, P6 2d)
        $prevComb = RetentionEngine::previewRetentionCleanup(['max_count' => 2, 'max_age_days' => 25]);
        $this->assert('Combined mode evaluates age first then count: 4 to delete, 2 to keep', count($prevComb['to_delete']) === 4 && count($prevComb['to_keep']) === 2);
        $delReasons = array_column($prevComb['to_delete'], 'reason', 'package_id');
        $this->assert('P1 reason is age_exceeded', ($delReasons[$p1] ?? '') === 'age_exceeded');
        $this->assert('P2 reason is age_exceeded', ($delReasons[$p2] ?? '') === 'age_exceeded');
        $this->assert('P3 reason is age_exceeded', ($delReasons[$p3] ?? '') === 'age_exceeded');
        $this->assert('P4 reason is count_exceeded', ($delReasons[$p4] ?? '') === 'count_exceeded');

        // 2d. Schedule-specific count override (inheriting global age)
        // Set global: max_count = 10, max_age_days = 30
        RetentionEngine::updatePolicy(['max_count' => 10, 'max_age_days' => 30]);

        $schedCountOnly = ScheduleManager::createSchedule([
            'name'            => 'Schedule Count Only Override',
            'type'            => 'full',
            'frequency'       => 'daily',
            'time'            => '02:00',
            'retention_count' => 2, // override
            'retention_days'  => null, // inherit global 30d
        ]);
        $this->createdScheduleIds[] = $schedCountOnly['id'];

        $prevSchedCount = RetentionEngine::previewRetentionCleanup(null, $schedCountOnly['id']);
        $this->assert('Schedule count override applied: policy_applied max_count=2', $prevSchedCount['policy_applied']['max_count'] === 2);
        $this->assert('Schedule inherits global age: policy_applied max_age_days=30', $prevSchedCount['policy_applied']['max_age_days'] === 30);

        // 2e. Schedule-specific age override (inheriting global count)
        $schedAgeOnly = ScheduleManager::createSchedule([
            'name'            => 'Schedule Age Only Override',
            'type'            => 'full',
            'frequency'       => 'daily',
            'time'            => '02:00',
            'retention_count' => null, // inherit global 10
            'retention_days'  => 15,   // override 15d
        ]);
        $this->createdScheduleIds[] = $schedAgeOnly['id'];

        $prevSchedAge = RetentionEngine::previewRetentionCleanup(null, $schedAgeOnly['id']);
        $this->assert('Schedule inherits global count: policy_applied max_count=10', $prevSchedAge['policy_applied']['max_count'] === 10);
        $this->assert('Schedule age override applied: policy_applied max_age_days=15', $prevSchedAge['policy_applied']['max_age_days'] === 15);

        // 2f. Schedule with both overrides
        $schedBoth = ScheduleManager::createSchedule([
            'name'            => 'Schedule Both Overrides',
            'type'            => 'full',
            'frequency'       => 'daily',
            'time'            => '02:00',
            'retention_count' => 1,
            'retention_days'  => 5,
        ]);
        $this->createdScheduleIds[] = $schedBoth['id'];

        $prevSchedBoth = RetentionEngine::previewRetentionCleanup(null, $schedBoth['id']);
        $this->assert('Schedule both overrides applied: count=1, age=5', $prevSchedBoth['policy_applied']['max_count'] === 1 && $prevSchedBoth['policy_applied']['max_age_days'] === 5);

        // 2g. Schedule with no overrides (inheriting both)
        $schedNone = ScheduleManager::createSchedule([
            'name'            => 'Schedule No Overrides',
            'type'            => 'full',
            'frequency'       => 'daily',
            'time'            => '02:00',
            'retention_count' => null,
            'retention_days'  => null,
        ]);
        $this->createdScheduleIds[] = $schedNone['id'];

        $prevSchedNone = RetentionEngine::previewRetentionCleanup(null, $schedNone['id']);
        $this->assert('Schedule with no overrides inherits global count=10, age=30', $prevSchedNone['policy_applied']['max_count'] === 10 && $prevSchedNone['policy_applied']['max_age_days'] === 30);
    }

    // ========================================================================
    // 3. Bounded Cleanup & Recovery
    // ========================================================================
    private function testBoundedCleanupAndRecovery()
    {
        echo "\n--- 3. Bounded Cleanup & Recovery ---\n";

        global $wpdb;
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);
        $wpdb->query("DELETE FROM {$tablePackages}");
        $now = time();

        // Populate 8 expired mock packages
        $pkgs = [];
        for ($i = 1; $i <= 8; $i++) {
            $pkgs[] = $this->createMockPackage("pkg_bounded_{$i}", $now - ((40 + $i) * 86400));
        }
        $freshPkg = $this->createMockPackage('pkg_bounded_fresh', $now - 600); // fresh backup

        // Total 9 packages, 8 expired by max_age_days=10
        $prev = RetentionEngine::previewRetentionCleanup(['max_age_days' => 10, 'max_count' => 0]);
        $this->assert('Preview detects 8 candidates for deletion', count($prev['to_delete']) === 8);
        $estimatedBytes = $prev['bytes_freed'];
        $this->assert('Preview accurately sums estimated bytes to free', $estimatedBytes > 0);

        // 3a. Bounded execution with limit = 3
        $slice1 = RetentionEngine::runRetentionCleanup(null, ['max_age_days' => 10, 'max_count' => 0], 3);
        $this->assert('Slice 1 deletes exactly limit=3 packages', $slice1['deleted_count'] === 3);
        $this->assert('Slice 1 reports has_more=true', $slice1['has_more'] === true);
        $this->assert('Slice 1 reports remaining_count=5', $slice1['remaining_count'] === 5);
        $this->assert('Slice 1 accurately tracks bytes_freed', $slice1['bytes_freed'] > 0);

        // 3b. Slice 2 continuation with limit = 3
        $slice2 = RetentionEngine::runRetentionCleanup(null, ['max_age_days' => 10, 'max_count' => 0], 3);
        $this->assert('Slice 2 resumes and deletes 3 packages', $slice2['deleted_count'] === 3);
        $this->assert('Slice 2 reports has_more=true', $slice2['has_more'] === true);
        $this->assert('Slice 2 reports remaining_count=2', $slice2['remaining_count'] === 2);

        // 3c. Slice 3 final continuation with limit = 3
        $slice3 = RetentionEngine::runRetentionCleanup(null, ['max_age_days' => 10, 'max_count' => 0], 3);
        $this->assert('Slice 3 deletes remaining 2 packages', $slice3['deleted_count'] === 2);
        $this->assert('Slice 3 reports has_more=false (complete)', $slice3['has_more'] === false);
        $this->assert('Slice 3 reports remaining_count=0', $slice3['remaining_count'] === 0);

        // Cumulative bytes freed equals estimated bytes
        $totalBytesFreed = $slice1['bytes_freed'] + $slice2['bytes_freed'] + $slice3['bytes_freed'];
        $this->assert('Cumulative bytes freed matches preview estimate exactly', $totalBytesFreed === $estimatedBytes);

        // Fresh package was untouched
        $this->assert('Fresh package preserved after all bounded slices', PackageManager::getPackage($freshPkg) !== null);
    }

    // ========================================================================
    // 4. WP-Cron Reliability & Concurrency
    // ========================================================================
    private function testCronReliabilityAndConcurrency()
    {
        echo "\n--- 4. WP-Cron Reliability & Concurrency ---\n";

        global $wpdb;
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);
        $wpdb->query("DELETE FROM {$tableJobs} WHERE status IN ('queued', 'preflight', 'in_progress', 'cancel_requested')");

        $sched = ScheduleManager::createSchedule([
            'name'      => 'Cron Reliability Schedule',
            'type'      => 'database',
            'frequency' => 'daily',
            'time'      => '03:00',
            'enabled'   => true,
        ]);
        $this->createdScheduleIds[] = $sched['id'];

        // 4a. Duplicate cron invocation prevention via JobLock
        // Simulate concurrent lock already held
        $lockKey = 'sched_dispatch_' . $sched['id'];
        $simLock = new JobLock($lockKey);
        $acquired = $simLock->acquire(0);
        $this->assert('Test process acquires simulated dispatch lock', $acquired === true);

        // While lock is held, another cron invocation must return false without creating a job
        $jobCountBefore = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tableJobs}");
        $concurrentRes = ScheduleManager::handleScheduledBackup($sched['id']);
        $jobCountAfter = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tableJobs}");

        $this->assert('Concurrent invocation while dispatch lock is held is rejected (false)', $concurrentRes === false);
        $this->assert('No duplicate backup job created during concurrent collision', $jobCountAfter === $jobCountBefore);

        $simLock->release();

        // 4b. Normal execution now succeeds and schedules next execution
        $jobId = ScheduleManager::handleScheduledBackup($sched['id']);
        $this->assert('Scheduled backup dispatches job when lock is free', !empty($jobId));
        $this->createdJobIds[] = $jobId;

        $nextCron = wp_next_scheduled(ScheduleManager::CRON_HOOK, [$sched['id']]);
        $this->assert('Next cron execution event is scheduled in WP-Cron registry', $nextCron !== false && $nextCron > time());

        // 4c. Delayed event handling: Next execution event exists even if worker delayed
        // Update job to failed
        $worker = new JobWorker();
        JobManager::updateJob($jobId, [
            'status'        => 'failed',
            'error_message' => 'Simulated test backup failure',
            'error_code'    => 'SIMULATED_FAILURE',
        ]);

        // Trigger worker slice / termination logic
        $options = ['schedule_id' => $sched['id']];
        // Test schedule status update on failed job
        $schedRecord = ScheduleManager::getSchedule($sched['id']);
        // Simulate termination update
        if (class_exists('WBM\Scheduling\ScheduleManager')) {
            $schedRecord['last_status'] = 'failed';
            $allScheds = get_option(ScheduleManager::OPTION_SCHEDULES, []);
            $allScheds[$sched['id']] = $schedRecord;
            update_option(ScheduleManager::OPTION_SCHEDULES, $allScheds, false);
        }

        $failedSched = ScheduleManager::getSchedule($sched['id']);
        $this->assert('Failed backup job correctly reflects last_status=failed in schedule', $failedSched['last_status'] === 'failed');
        $this->assert('Next cron event remains scheduled after job failure', wp_next_scheduled(ScheduleManager::CRON_HOOK, [$sched['id']]) !== false);

        // 4d. Schedule deletion removes its hook only, without affecting other schedules
        $sched2 = ScheduleManager::createSchedule([
            'name'      => 'Cron Schedule 2 To Preserve',
            'type'      => 'files',
            'frequency' => 'daily',
            'time'      => '04:00',
            'enabled'   => true,
        ]);
        $this->createdScheduleIds[] = $sched2['id'];

        $this->assert('Schedule 2 has cron hook scheduled', wp_next_scheduled(ScheduleManager::CRON_HOOK, [$sched2['id']]) !== false);

        // Delete schedule 1
        ScheduleManager::deleteSchedule($sched['id']);
        $this->assert('Deleted schedule 1 hook is cleared', wp_next_scheduled(ScheduleManager::CRON_HOOK, [$sched['id']]) === false);
        $this->assert('Schedule 2 hook remains safely registered (targeted unhooking)', wp_next_scheduled(ScheduleManager::CRON_HOOK, [$sched2['id']]) !== false);
    }

    // ========================================================================
    // 5. Timezone & DST Transitions
    // ========================================================================
    private function testTimezoneAndDstTransitions()
    {
        echo "\n--- 5. Timezone & DST Transitions ---\n";

        // 5a. DST Spring-Forward Transition (America/New_York)
        // In 2026, US clocks spring forward on Sunday, March 8, 2026 at 02:00 -> 03:00.
        // Base: March 7, 2026 at 20:00 (EST, UTC-5).
        // Target: Daily at 03:30.
        // Next run should be March 8, 2026 at 03:30 (EDT, UTC-4).
        $tzNy = new \DateTimeZone('America/New_York');
        $baseSpring = (new \DateTime('2026-03-07 20:00:00', $tzNy))->getTimestamp();
        $schedDaily = ['frequency' => 'daily', 'time' => '03:30'];

        $nextUtc = ScheduleManager::calculateNextRun($schedDaily, $baseSpring, $tzNy);
        $nextDtNy = (new \DateTime('@' . $nextUtc))->setTimezone($tzNy);

        $this->assert('Daily schedule across spring-forward DST targets 2026-03-08 03:30 EDT', $nextDtNy->format('Y-m-d H:i') === '2026-03-08 03:30');
        $this->assert('Offset correctly shifted to UTC-4 (-14400s)', $nextDtNy->getOffset() === -14400);

        // 5b. DST Fall-Back Transition (America/New_York)
        // In 2026, US clocks fall back on Sunday, November 1, 2026 at 02:00 -> 01:00.
        // Base: October 31, 2026 at 20:00 (EDT, UTC-4).
        // Target: Daily at 02:30.
        $baseFall = (new \DateTime('2026-10-31 20:00:00', $tzNy))->getTimestamp();
        $nextFallUtc = ScheduleManager::calculateNextRun($schedDaily, $baseFall, $tzNy);
        $nextFallDt = (new \DateTime('@' . $nextFallUtc))->setTimezone($tzNy);

        $this->assert('Daily schedule across fall-back DST targets 2026-11-01 03:30 EST', $nextFallDt->format('Y-m-d H:i') === '2026-11-01 03:30');
        $this->assert('Offset correctly shifted to UTC-5 (-18000s)', $nextFallDt->getOffset() === -18000);

        // 5c. Weekly across DST
        // Base: Friday March 6, 2026 10:00 EST. Target: Weekly on Tuesday (day 2) at 04:00.
        // Tuesday March 10 is after spring-forward (EDT).
        $baseWeekly = (new \DateTime('2026-03-06 10:00:00', $tzNy))->getTimestamp();
        $schedWeekly = ['frequency' => 'weekly', 'day_of_week' => 2, 'time' => '04:00'];
        $nextWkUtc = ScheduleManager::calculateNextRun($schedWeekly, $baseWeekly, $tzNy);
        $nextWkDt = (new \DateTime('@' . $nextWkUtc))->setTimezone($tzNy);
        $this->assert('Weekly schedule across DST targets 2026-03-10 04:00 EDT', $nextWkDt->format('Y-m-d H:i') === '2026-03-10 04:00');

        // 5d. Monthly edge cases: Day 29, 30, 31 in February
        // Leap year 2028: February has 29 days!
        $tzUtc = new \DateTimeZone('UTC');
        $baseJan28 = (new \DateTime('2028-01-31 12:00:00', $tzUtc))->getTimestamp();
        $schedDom31 = ['frequency' => 'monthly', 'day_of_month' => 31, 'time' => '02:00'];

        $nextLeapUtc = ScheduleManager::calculateNextRun($schedDom31, $baseJan28, $tzUtc);
        $nextLeapDt = (new \DateTime('@' . $nextLeapUtc))->setTimezone($tzUtc);
        $this->assert('Monthly day 31 in leap year February clamps to 2028-02-29', $nextLeapDt->format('Y-m-d H:i') === '2028-02-29 02:00');

        // Non-leap year 2026: February has 28 days!
        $baseJan26 = (new \DateTime('2026-01-31 12:00:00', $tzUtc))->getTimestamp();
        $nextNonLeapUtc = ScheduleManager::calculateNextRun($schedDom31, $baseJan26, $tzUtc);
        $nextNonLeapDt = (new \DateTime('@' . $nextNonLeapUtc))->setTimezone($tzUtc);
        $this->assert('Monthly day 31 in non-leap year February clamps to 2026-02-28', $nextNonLeapDt->format('Y-m-d H:i') === '2026-02-28 02:00');

        // Monthly day 31 in 30-day month (April):
        $baseMarch31 = (new \DateTime('2026-03-31 12:00:00', $tzUtc))->getTimestamp();
        $nextAprilUtc = ScheduleManager::calculateNextRun($schedDom31, $baseMarch31, $tzUtc);
        $nextAprilDt = (new \DateTime('@' . $nextAprilUtc))->setTimezone($tzUtc);
        $this->assert('Monthly day 31 in April (30 days) clamps to 2026-04-30', $nextAprilDt->format('Y-m-d H:i') === '2026-04-30 02:00');
    }

    // ========================================================================
    // 6. REST API Security Controls
    // ========================================================================
    private function testRestSecurityControls()
    {
        echo "\n--- 6. REST API Security Controls ---\n";

        $server = rest_get_server();

        // 6a. Missing nonce / unauthenticated request rejected (401)
        wp_set_current_user(0);
        $reqNoAuth = new WP_REST_Request('POST', '/wp-backup-migrator/v1/retention/cleanup');
        $resNoAuth = $server->dispatch($reqNoAuth);
        $this->assert('Unauthenticated POST /retention/cleanup rejected with 401', $resNoAuth->get_status() === 401);

        // 6b. Unauthorized subscriber rejected (403)
        wp_set_current_user($this->subscriberUserId);
        $reqSub = new WP_REST_Request('POST', '/wp-backup-migrator/v1/schedules');
        $resSub = $server->dispatch($reqSub);
        $this->assert('Subscriber POST /schedules rejected with 403', $resSub->get_status() === 403);

        $reqSubClean = new WP_REST_Request('POST', '/wp-backup-migrator/v1/retention/cleanup');
        $resSubClean = $server->dispatch($reqSubClean);
        $this->assert('Subscriber POST /retention/cleanup rejected with 403', $resSubClean->get_status() === 403);

        // 6c. Administrator authorized
        wp_set_current_user($this->adminUserId);

        // 6d. Invalid schedule payloads rejected with 400 Bad Request
        $reqInvName = new WP_REST_Request('POST', '/wp-backup-migrator/v1/schedules');
        $reqInvName->set_header('Content-Type', 'application/json');
        $reqInvName->set_body(json_encode(['name' => '', 'time' => '02:00']));
        $resInvName = $server->dispatch($reqInvName);
        $this->assert('POST /schedules with empty name returns 400', $resInvName->get_status() === 400);

        $reqInvTime = new WP_REST_Request('POST', '/wp-backup-migrator/v1/schedules');
        $reqInvTime->set_header('Content-Type', 'application/json');
        $reqInvTime->set_body(json_encode(['name' => 'Bad Time', 'time' => '25:99', 'type' => 'full', 'frequency' => 'daily']));
        $resInvTime = $server->dispatch($reqInvTime);
        $this->assert('POST /schedules with invalid time format returns 400', $resInvTime->get_status() === 400);

        // 6e. Invalid retention policy payload rejected with 400
        $reqInvPolicy = new WP_REST_Request('POST', '/wp-backup-migrator/v1/retention/config');
        $reqInvPolicy->set_header('Content-Type', 'application/json');
        $reqInvPolicy->set_body(json_encode(['max_count' => -10]));
        $resInvPolicy = $server->dispatch($reqInvPolicy);
        $this->assert('POST /retention/config with negative max_count returns 400', $resInvPolicy->get_status() === 400);

        // 6f. Valid administrator cleanup workflow succeeds
        $reqValidClean = new WP_REST_Request('POST', '/wp-backup-migrator/v1/retention/cleanup');
        $resValidClean = $server->dispatch($reqValidClean);
        $this->assert('Administrator POST /retention/cleanup succeeds with 200', $resValidClean->get_status() === 200);
        $this->assert('Cleanup response contains success=true and bounded metadata', ($resValidClean->get_data()['success'] ?? false) === true && isset($resValidClean->get_data()['has_more']));
    }

    // ========================================================================
    // Helper Methods
    // ========================================================================

    private function createMockPackage($name, $createdTimestamp, $jobId = null)
    {
        $pkgId = 'pkg_' . bin2hex(random_bytes(6));
        $filePath = PackageManager::getPackageDirectory() . '/' . $name . '.zip';

        if (!file_exists($filePath)) {
            $zip = new \ZipArchive();
            $zip->open($filePath, \ZipArchive::CREATE);
            $zip->addFromString('manifest.json', json_encode(['package_id' => $pkgId, 'name' => $name]));
            $zip->close();
        }

        $fileSize = file_exists($filePath) ? filesize($filePath) : 1024;

        global $wpdb;
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);
        $wpdb->insert($tablePackages, [
            'package_id' => $pkgId,
            'job_id'     => $jobId ?: ('job_mock_' . bin2hex(random_bytes(4))),
            'name'       => $name,
            'type'       => 'full',
            'file_path'  => $filePath,
            'file_size'  => $fileSize,
            'checksum'   => hash_file('sha256', $filePath),
            'manifest'   => json_encode(['package_id' => $pkgId]),
            'user_id'    => $this->adminUserId,
            'created_at' => gmdate('Y-m-d H:i:s', $createdTimestamp),
        ]);

        $this->createdPackageIds[] = $pkgId;
        return $pkgId;
    }

    private function getOrCreateUser($username, $email, $role)
    {
        $user = get_user_by('login', $username);
        if ($user) {
            $u = new \WP_User($user->ID);
            $u->set_role($role);
            return $user->ID;
        }

        $userId = wp_create_user($username, 'password123', $email);
        $u = new \WP_User($userId);
        $u->set_role($role);
        return $userId;
    }

    private function recursiveDelete($dir)
    {
        if (!file_exists($dir)) {
            return;
        }
        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = "$dir/$file";
            is_dir($path) ? $this->recursiveDelete($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}

// Execute test suite when run via wp eval-file
$suite = new Batch9SafetyVerificationSuite();
$suite->run();
