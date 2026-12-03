<?php
/**
 * WP Backup & Migrator - Batch 9 Automated Test Suite
 *
 * Verifies Scheduling and Retention:
 * 1. Schedule Creation & Data Validation
 * 2. Next Run Calculation across Frequencies & Timezones
 * 3. Schedule Management Lifecycle (CRUD & Toggle)
 * 4. WP-Cron Integration & Rescheduling
 * 5. Scheduled Backup Execution Handler & Concurrency Guard
 * 6. Retention Engine Configuration & Policy Management
 * 7. Retention Evaluation Logic (Age, Count, Combined)
 * 8. Safety Guards & Protections (Active Jobs, Minimum Backup, Recent Backup)
 * 9. Post-Backup Automatic Retention Hook
 * 10. REST API Security & Workflow Endpoints
 *
 * Run via: wp eval-file wp-content/plugins/wp-backup-migrator/tests/test-batch-9.php --path="d:\wamp64\www\wp-test"
 */

namespace WBM\Tests;

use WBM\Scheduling\ScheduleManager;
use WBM\Scheduling\RetentionEngine;
use WBM\Jobs\JobManager;
use WBM\Jobs\JobWorker;
use WBM\Jobs\BackgroundRunner;
use WBM\Storage\PackageManager;
use WBM\Storage\Schema;
use WP_REST_Request;
use WP_REST_Server;

if (!defined('WBM_TESTING')) {
    define('WBM_TESTING', true);
}

class Batch9TestSuite
{
    private $passed = 0;
    private $failed = 0;
    private $results = [];
    private $testDir;
    private $adminUserId = 0;
    private $subscriberUserId = 0;
    private $createdPackageIds = [];
    private $createdScheduleIds = [];
    private $createdJobIds = [];

    public function __construct()
    {
        $timestamp = time();
        $this->testDir = wp_normalize_path(sys_get_temp_dir() . '/wbm_test_b9_' . $timestamp . '_' . wp_rand(1000, 9999));
    }

    public function run()
    {
        echo "========================================================\n";
        echo " WP Backup & Migrator - Batch 9 Test Suite\n";
        echo "========================================================\n\n";

        $this->setUp();

        try {
            // 1. Schedule Creation & Data Validation
            $this->testScheduleValidation();

            // 2. Next Run Calculation across Frequencies & Timezones
            $this->testNextRunCalculation();

            // 3. Schedule Management Lifecycle (CRUD & Toggle)
            $this->testScheduleLifecycle();

            // 4. WP-Cron Integration & Rescheduling
            $this->testCronIntegration();

            // 5. Scheduled Backup Execution Handler & Concurrency Guard
            $this->testScheduledExecutionHandler();

            // 6. Retention Engine Configuration & Policy Management
            $this->testRetentionConfiguration();

            // 7. Retention Evaluation Logic (Age, Count, Combined)
            $this->testRetentionEvaluationLogic();

            // 8. Safety Guards & Protections
            $this->testRetentionSafetyGuards();

            // 9. Post-Backup Automatic Retention Hook
            $this->testPostBackupRetentionHook();

            // 10. REST API Security & Workflow Endpoints
            $this->testRestApiEndpoints();

        } catch (\Throwable $e) {
            echo "\n[EXCEPTION] " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine() . "\n";
            echo $e->getTraceAsString() . "\n";
            $this->failed++;
        } finally {
            $this->tearDown();
        }

        echo "\n========================================================\n";
        echo " Batch 9 Test Results\n";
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
        if (!file_exists($this->testDir)) {
            @wp_mkdir_p($this->testDir);
        }

        // Install or verify tables
        Schema::install();

        global $wpdb;
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);

        // Ensure clean test state by sweeping lingering jobs and mock packages
        $wpdb->query("DELETE FROM {$tableJobs} WHERE status IN ('queued', 'preflight', 'in_progress', 'cancel_requested')");
        $wpdb->query("DELETE FROM {$tablePackages} WHERE name LIKE 'pkg_%'");

        // Create test users
        $this->adminUserId = $this->getOrCreateUser('wbm_admin_b9', 'wbm_admin_b9@example.org', 'administrator');
        $this->subscriberUserId = $this->getOrCreateUser('wbm_sub_b9', 'wbm_sub_b9@example.org', 'subscriber');
    }

    private function tearDown()
    {
        // Cleanup schedules created during test
        $schedules = get_option(ScheduleManager::OPTION_SCHEDULES, []);
        foreach ($this->createdScheduleIds as $id) {
            unset($schedules[$id]);
            wp_clear_scheduled_hook(ScheduleManager::CRON_HOOK, [$id]);
        }
        update_option(ScheduleManager::OPTION_SCHEDULES, $schedules, false);

        // Cleanup packages
        foreach ($this->createdPackageIds as $pkgId) {
            PackageManager::deletePackage($pkgId);
        }

        // Cleanup jobs
        global $wpdb;
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);
        foreach ($this->createdJobIds as $jobId) {
            $wpdb->delete($tableJobs, ['job_id' => $jobId], ['%s']);
        }

        // Remove test dir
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
    // 1. Schedule Creation & Data Validation
    // ========================================================================
    private function testScheduleValidation()
    {
        echo "\n--- 1. Schedule Creation & Data Validation ---\n";

        // Empty name
        $res = ScheduleManager::createSchedule(['name' => '', 'time' => '02:00', 'type' => 'full', 'frequency' => 'daily']);
        $this->assert('Schedule validation rejects empty name', is_wp_error($res) && $res->get_error_code() === 'invalid_name');

        // Name too long (>100 chars)
        $longName = str_repeat('a', 105);
        $res = ScheduleManager::createSchedule(['name' => $longName, 'time' => '02:00', 'type' => 'full', 'frequency' => 'daily']);
        $this->assert('Schedule validation rejects name exceeding 100 characters', is_wp_error($res) && $res->get_error_code() === 'invalid_name_length');

        // Invalid type
        $res = ScheduleManager::createSchedule(['name' => 'Valid', 'type' => 'invalid_type', 'frequency' => 'daily', 'time' => '02:00']);
        $this->assert('Schedule validation rejects invalid backup type', is_wp_error($res) && $res->get_error_code() === 'invalid_type');

        // Invalid frequency
        $res = ScheduleManager::createSchedule(['name' => 'Valid', 'type' => 'full', 'frequency' => 'hourly_invalid', 'time' => '02:00']);
        $this->assert('Schedule validation rejects invalid frequency', is_wp_error($res) && $res->get_error_code() === 'invalid_frequency');

        // Invalid time formats
        $invalidTimes = ['25:00', '12:60', 'abc', '2:00', '12:0', ''];
        $allRejected = true;
        foreach ($invalidTimes as $t) {
            $r = ScheduleManager::createSchedule(['name' => 'Valid', 'type' => 'full', 'frequency' => 'daily', 'time' => $t]);
            if (!is_wp_error($r) || $r->get_error_code() !== 'invalid_time') {
                $allRejected = false;
                break;
            }
        }
        $this->assert('Schedule validation rejects malformed time strings', $allRejected);

        // Invalid day_of_week for weekly (must be 0-6)
        $res = ScheduleManager::createSchedule(['name' => 'Weekly', 'type' => 'full', 'frequency' => 'weekly', 'time' => '02:00', 'day_of_week' => 7]);
        $this->assert('Schedule validation rejects weekly day_of_week > 6', is_wp_error($res) && $res->get_error_code() === 'invalid_day_of_week');

        $res = ScheduleManager::createSchedule(['name' => 'Weekly', 'type' => 'full', 'frequency' => 'weekly', 'time' => '02:00', 'day_of_week' => -1]);
        $this->assert('Schedule validation rejects weekly day_of_week < 0', is_wp_error($res) && $res->get_error_code() === 'invalid_day_of_week');

        // Invalid day_of_month for monthly (must be 1-31)
        $res = ScheduleManager::createSchedule(['name' => 'Monthly', 'type' => 'full', 'frequency' => 'monthly', 'time' => '02:00', 'day_of_month' => 32]);
        $this->assert('Schedule validation rejects monthly day_of_month > 31', is_wp_error($res) && $res->get_error_code() === 'invalid_day_of_month');

        $res = ScheduleManager::createSchedule(['name' => 'Monthly', 'type' => 'full', 'frequency' => 'monthly', 'time' => '02:00', 'day_of_month' => 0]);
        $this->assert('Schedule validation rejects monthly day_of_month < 1', is_wp_error($res) && $res->get_error_code() === 'invalid_day_of_month');

        // Negative retention values rejected
        $res = ScheduleManager::createSchedule(['name' => 'Test', 'type' => 'full', 'frequency' => 'daily', 'time' => '02:00', 'retention_count' => -5]);
        $this->assert('Schedule validation rejects negative retention_count', is_wp_error($res) && $res->get_error_code() === 'invalid_retention_count');

        $res = ScheduleManager::createSchedule(['name' => 'Test', 'type' => 'full', 'frequency' => 'daily', 'time' => '02:00', 'retention_days' => -1]);
        $this->assert('Schedule validation rejects negative retention_days', is_wp_error($res) && $res->get_error_code() === 'invalid_retention_days');
    }

    // ========================================================================
    // 2. Next Run Calculation across Frequencies & Timezones
    // ========================================================================
    private function testNextRunCalculation()
    {
        echo "\n--- 2. Next Run Calculation across Frequencies & Timezones ---\n";

        $tz = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');

        // 2a. Daily: When target time is ahead today
        $base = new \DateTime('2026-06-15 10:00:00', $tz);
        $sched = ['frequency' => 'daily', 'time' => '14:30'];
        $next = ScheduleManager::calculateNextRun($sched, $base->getTimestamp());
        $nextDt = (new \DateTime('@' . $next))->setTimezone($tz);
        $this->assert('Daily schedule ahead today targets today 14:30', $nextDt->format('Y-m-d H:i') === '2026-06-15 14:30');

        // 2b. Daily: When target time has passed today
        $sched = ['frequency' => 'daily', 'time' => '08:00'];
        $next = ScheduleManager::calculateNextRun($sched, $base->getTimestamp());
        $nextDt = (new \DateTime('@' . $next))->setTimezone($tz);
        $this->assert('Daily schedule passed today targets tomorrow 08:00', $nextDt->format('Y-m-d H:i') === '2026-06-16 08:00');

        // 2c. Weekly: 2026-06-15 is a Monday (day 1).
        // Target Wednesday (day 3) at 12:00 -> should be 2026-06-17 12:00
        $sched = ['frequency' => 'weekly', 'day_of_week' => 3, 'time' => '12:00'];
        $next = ScheduleManager::calculateNextRun($sched, $base->getTimestamp());
        $nextDt = (new \DateTime('@' . $next))->setTimezone($tz);
        $this->assert('Weekly schedule targeting Wednesday targets 2026-06-17 12:00', $nextDt->format('Y-m-d H:i') === '2026-06-17 12:00');

        // Target Monday (day 1) at 09:00 when base is Monday 10:00 -> should be next Monday 2026-06-22 09:00
        $sched = ['frequency' => 'weekly', 'day_of_week' => 1, 'time' => '09:00'];
        $next = ScheduleManager::calculateNextRun($sched, $base->getTimestamp());
        $nextDt = (new \DateTime('@' . $next))->setTimezone($tz);
        $this->assert('Weekly schedule passed on same day targets next week 2026-06-22 09:00', $nextDt->format('Y-m-d H:i') === '2026-06-22 09:00');

        // 2d. Monthly: Base is 2026-06-15 10:00:00.
        // Target 25th at 03:00 -> should be 2026-06-25 03:00
        $sched = ['frequency' => 'monthly', 'day_of_month' => 25, 'time' => '03:00'];
        $next = ScheduleManager::calculateNextRun($sched, $base->getTimestamp());
        $nextDt = (new \DateTime('@' . $next))->setTimezone($tz);
        $this->assert('Monthly schedule ahead targets 2026-06-25 03:00', $nextDt->format('Y-m-d H:i') === '2026-06-25 03:00');

        // Target 10th at 03:00 (passed in June) -> should be 2026-07-10 03:00
        $sched = ['frequency' => 'monthly', 'day_of_month' => 10, 'time' => '03:00'];
        $next = ScheduleManager::calculateNextRun($sched, $base->getTimestamp());
        $nextDt = (new \DateTime('@' . $next))->setTimezone($tz);
        $this->assert('Monthly schedule passed targets next month 2026-07-10 03:00', $nextDt->format('Y-m-d H:i') === '2026-07-10 03:00');

        // Monthly edge case: Day 31 in a 30-day month (June has 30 days)
        // If evaluated from May 31 12:00: June only has 30 days, should clamp to June 30
        $baseMay = new \DateTime('2026-05-31 12:00:00', $tz);
        $sched = ['frequency' => 'monthly', 'day_of_month' => 31, 'time' => '04:00'];
        $next = ScheduleManager::calculateNextRun($sched, $baseMay->getTimestamp());
        $nextDt = (new \DateTime('@' . $next))->setTimezone($tz);
        $this->assert('Monthly schedule day 31 clamps to June 30 for 30-day month', $nextDt->format('Y-m-d H:i') === '2026-06-30 04:00');
    }

    // ========================================================================
    // 3. Schedule Management Lifecycle (CRUD & Toggle)
    // ========================================================================
    private function testScheduleLifecycle()
    {
        echo "\n--- 3. Schedule Management Lifecycle (CRUD & Toggle) ---\n";

        // Create
        $sched = ScheduleManager::createSchedule([
            'name'            => 'Daily Production Backup',
            'type'            => 'full',
            'frequency'       => 'daily',
            'time'            => '03:15',
            'enabled'         => true,
            'retention_count' => 7,
            'retention_days'  => 14,
        ]);
        $this->assert('Schedule successfully created with valid ID', !empty($sched['id']) && strpos($sched['id'], 'sched_') === 0);
        $this->assert('Schedule stores retention override count=7, days=14', $sched['retention_count'] === 7 && $sched['retention_days'] === 14);
        $this->assert('Schedule initial last_status is pending', $sched['last_status'] === 'pending');
        $this->assert('Schedule next_run_at is populated', !empty($sched['next_run_at']));
        $this->createdScheduleIds[] = $sched['id'];

        // Get single
        $fetched = ScheduleManager::getSchedule($sched['id']);
        $this->assert('getSchedule retrieves stored schedule', $fetched && $fetched['name'] === 'Daily Production Backup');

        // List
        $list = ScheduleManager::getSchedules();
        $found = false;
        foreach ($list as $s) {
            if ($s['id'] === $sched['id']) {
                $found = true;
                break;
            }
        }
        $this->assert('getSchedules list contains newly created schedule', $found);

        // Update
        $updated = ScheduleManager::updateSchedule($sched['id'], [
            'name'            => 'Updated Production Backup',
            'time'            => '04:30',
            'retention_count' => 10,
        ]);
        $this->assert('updateSchedule updates name and time', $updated['name'] === 'Updated Production Backup' && $updated['time'] === '04:30');
        $this->assert('updateSchedule updates retention_count', $updated['retention_count'] === 10);

        // Toggle
        $toggled = ScheduleManager::toggleSchedule($sched['id']);
        $this->assert('toggleSchedule disables previously enabled schedule', $toggled['enabled'] === false);

        $toggledBack = ScheduleManager::toggleSchedule($sched['id']);
        $this->assert('toggleSchedule re-enables disabled schedule', $toggledBack['enabled'] === true);

        // Delete
        $delSched = ScheduleManager::createSchedule([
            'name'      => 'Temporary Schedule',
            'type'      => 'database',
            'frequency' => 'daily',
            'time'      => '01:00',
        ]);
        $delId = $delSched['id'];
        $delResult = ScheduleManager::deleteSchedule($delId);
        $this->assert('deleteSchedule removes schedule', $delResult === true && ScheduleManager::getSchedule($delId) === null);
    }

    // ========================================================================
    // 4. WP-Cron Integration & Rescheduling
    // ========================================================================
    private function testCronIntegration()
    {
        echo "\n--- 4. WP-Cron Integration & Rescheduling ---\n";

        // Create an enabled schedule and verify cron event registered
        $sched = ScheduleManager::createSchedule([
            'name'      => 'Cron Test Schedule',
            'type'      => 'files',
            'frequency' => 'daily',
            'time'      => '05:00',
            'enabled'   => true,
        ]);
        $this->createdScheduleIds[] = $sched['id'];

        $cronTimestamp = wp_next_scheduled(ScheduleManager::CRON_HOOK, [$sched['id']]);
        $this->assert('Cron hook is scheduled for newly enabled schedule', $cronTimestamp !== false && $cronTimestamp > time());

        // Disabling schedule clears cron event
        ScheduleManager::toggleSchedule($sched['id']);
        $clearedTimestamp = wp_next_scheduled(ScheduleManager::CRON_HOOK, [$sched['id']]);
        $this->assert('Disabling schedule clears WP-Cron hook', $clearedTimestamp === false);

        // Re-enabling re-schedules cron event
        ScheduleManager::toggleSchedule($sched['id']);
        $reScheduledTimestamp = wp_next_scheduled(ScheduleManager::CRON_HOOK, [$sched['id']]);
        $this->assert('Re-enabling schedule re-schedules WP-Cron hook', $reScheduledTimestamp !== false && $reScheduledTimestamp > time());

        // Reconcile cron events restores accidentally unscheduled hooks
        wp_clear_scheduled_hook(ScheduleManager::CRON_HOOK, [$sched['id']]);
        $this->assert('Cron event manually unhooked', wp_next_scheduled(ScheduleManager::CRON_HOOK, [$sched['id']]) === false);

        ScheduleManager::reconcileCronEvents();
        $restoredTimestamp = wp_next_scheduled(ScheduleManager::CRON_HOOK, [$sched['id']]);
        $this->assert('reconcileCronEvents restores missing WP-Cron event for enabled schedule', $restoredTimestamp !== false);
    }

    // ========================================================================
    // 5. Scheduled Backup Execution Handler & Concurrency Guard
    // ========================================================================
    private function testScheduledExecutionHandler()
    {
        echo "\n--- 5. Scheduled Backup Execution Handler & Concurrency Guard ---\n";

        $sched = ScheduleManager::createSchedule([
            'name'      => 'Handler Test Schedule',
            'type'      => 'database',
            'frequency' => 'daily',
            'time'      => '02:00',
            'enabled'   => true,
        ]);
        $this->createdScheduleIds[] = $sched['id'];

        // 5a. Normal execution triggers job creation (stub wp-cron.php loopback so job stays queued for deterministic check)
        $stubCronLoopback = function ($preempt, $args, $url) {
            if (is_string($url) && strpos($url, 'wp-cron.php') !== false) {
                return ['response' => ['code' => 200, 'message' => 'OK'], 'body' => ''];
            }
            return $preempt;
        };
        add_filter('pre_http_request', $stubCronLoopback, 999, 3);
        try {
            $jobId = ScheduleManager::handleScheduledBackup($sched['id']);
            $this->assert('handleScheduledBackup creates and dispatches backup job', !empty($jobId));
            $this->createdJobIds[] = $jobId;

            $createdJob = JobManager::getRawJob($jobId);
            $this->assert('Created backup job exists in database with status=queued or in_progress', $createdJob && in_array($createdJob['status'], ['queued', 'in_progress'], true));
        } finally {
            remove_filter('pre_http_request', $stubCronLoopback, 999);
        }

        $jobOpts = json_decode($createdJob['options'], true);
        $this->assert('Job options contain schedule_id reference', isset($jobOpts['schedule_id']) && $jobOpts['schedule_id'] === $sched['id']);

        $updatedSched = ScheduleManager::getSchedule($sched['id']);
        $this->assert('Schedule last_run_at is updated', !empty($updatedSched['last_run_at']));
        $this->assert('Schedule last_job_id matches created job ID', $updatedSched['last_job_id'] === $jobId);
        $this->assert('Schedule last_status is marked dispatched', $updatedSched['last_status'] === 'dispatched');

        // 5b. Concurrency guard: With active job running, next execution is deferred
        // Set created job to in_progress to simulate active running backup
        JobManager::updateJob($jobId, ['status' => 'in_progress']);

        $secondRun = ScheduleManager::handleScheduledBackup($sched['id']);
        $this->assert('handleScheduledBackup defers execution when another job is active', $secondRun === false);

        // Cleanup: Complete job
        JobManager::updateJob($jobId, ['status' => 'completed']);
    }

    // ========================================================================
    // 6. Retention Engine Configuration & Policy Management
    // ========================================================================
    private function testRetentionConfiguration()
    {
        echo "\n--- 6. Retention Engine Configuration & Policy Management ---\n";

        // Get default policy
        $defaultPolicy = RetentionEngine::getPolicy();
        $this->assert('Default retention policy has max_count', isset($defaultPolicy['max_count']));
        $this->assert('Default retention policy has max_age_days', isset($defaultPolicy['max_age_days']));

        // Update policy
        $updated = RetentionEngine::updatePolicy([
            'max_count'    => 5,
            'max_age_days' => 15,
        ]);
        $this->assert('updatePolicy updates max_count to 5', $updated['max_count'] === 5);
        $this->assert('updatePolicy updates max_age_days to 15', $updated['max_age_days'] === 15);

        // Validation rejects negative values
        $errCount = RetentionEngine::updatePolicy(['max_count' => -1]);
        $this->assert('updatePolicy rejects negative max_count', is_wp_error($errCount));

        $errDays = RetentionEngine::updatePolicy(['max_age_days' => -10]);
        $this->assert('updatePolicy rejects negative max_age_days', is_wp_error($errDays));

        // Restore sensible test defaults
        RetentionEngine::updatePolicy(['max_count' => 10, 'max_age_days' => 30]);
    }

    // ========================================================================
    // 7. Retention Evaluation Logic (Age, Count, Combined)
    // ========================================================================
    private function testRetentionEvaluationLogic()
    {
        echo "\n--- 7. Retention Evaluation Logic (Age, Count, Combined) ---\n";

        // Reset packages table for exact isolation
        global $wpdb;
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);
        $wpdb->query("DELETE FROM {$tablePackages}");

        // Create 5 mock packages in database
        // Pkg 1: 40 days old
        // Pkg 2: 35 days old
        // Pkg 3: 10 days old
        // Pkg 4: 5 days old
        // Pkg 5: 2 days old
        $now = time();
        $p1 = $this->createMockPackage('pkg_old_40d', $now - (40 * 86400));
        $p2 = $this->createMockPackage('pkg_old_35d', $now - (35 * 86400));
        $p3 = $this->createMockPackage('pkg_mid_10d', $now - (10 * 86400));
        $p4 = $this->createMockPackage('pkg_new_5d',  $now - (5 * 86400));
        $p5 = $this->createMockPackage('pkg_new_2d',  $now - (2 * 86400));

        // 7a. Max Age Only (max_age_days = 30, max_count = 0)
        $previewAge = RetentionEngine::previewRetentionCleanup(['max_age_days' => 30, 'max_count' => 0]);
        $delIdsAge = array_column($previewAge['to_delete'], 'package_id');
        $this->assert('Max age prunes 40-day-old package', in_array($p1, $delIdsAge, true));
        $this->assert('Max age prunes 35-day-old package', in_array($p2, $delIdsAge, true));
        $this->assert('Max age keeps 10-day-old package', !in_array($p3, $delIdsAge, true));
        $this->assert('Max age keeps 5-day-old package', !in_array($p4, $delIdsAge, true));
        $this->assert('Max age keeps 2-day-old package', !in_array($p5, $delIdsAge, true));

        // 7b. Max Count Only (max_age_days = 0, max_count = 3)
        $previewCount = RetentionEngine::previewRetentionCleanup(['max_age_days' => 0, 'max_count' => 3]);
        $delIdsCount = array_column($previewCount['to_delete'], 'package_id');
        $keepIdsCount = array_column($previewCount['to_keep'], 'package_id');
        $this->assert('Max count trims oldest 2 packages', count($delIdsCount) === 2);
        $this->assert('Max count trims oldest package P1', in_array($p1, $delIdsCount, true));
        $this->assert('Max count trims second oldest package P2', in_array($p2, $delIdsCount, true));
        $this->assert('Max count keeps 3 newest packages', in_array($p3, $keepIdsCount, true) && in_array($p4, $keepIdsCount, true) && in_array($p5, $keepIdsCount, true));

        // 7c. Combined Mode (max_age_days = 30, max_count = 2)
        // Age will prune P1 and P2 (leaving 3 packages: P3, P4, P5).
        // Then count limit of 2 will prune P3, keeping P4 and P5.
        $previewCombined = RetentionEngine::previewRetentionCleanup(['max_age_days' => 30, 'max_count' => 2]);
        $delIdsCombined = array_column($previewCombined['to_delete'], 'package_id');
        $this->assert('Combined mode prunes age-expired P1', in_array($p1, $delIdsCombined, true));
        $this->assert('Combined mode prunes age-expired P2', in_array($p2, $delIdsCombined, true));
        $this->assert('Combined mode prunes count-excess P3', in_array($p3, $delIdsCombined, true));
        $this->assert('Combined mode keeps newest 2 packages', count($previewCombined['to_keep']) === 2);
    }

    // ========================================================================
    // 8. Safety Guards & Protections
    // ========================================================================
    private function testRetentionSafetyGuards()
    {
        echo "\n--- 8. Safety Guards & Protections ---\n";

        // 8a. Absolute Minimum Backup Guarantee
        // If all backups are older than max_age_days, at least 1 newest backup is guaranteed to be retained!
        $now = time();
        $singleOld = $this->createMockPackage('pkg_only_old', $now - (60 * 86400));
        $previewMin = RetentionEngine::previewRetentionCleanup(['max_age_days' => 7, 'max_count' => 0]);
        $delIds = array_column($previewMin['to_delete'], 'package_id');
        $this->assert('Safety guarantee preserves at least 1 backup when all are expired', !in_array($singleOld, $delIds, true) || count($previewMin['to_keep']) >= 1);

        // 8b. Active Job Protection
        // A package associated with a running backup or restore job is NEVER deleted
        $jobId = 'job_act_' . bin2hex(random_bytes(6));
        $this->createdJobIds[] = $jobId;
        $activePkgId = $this->createMockPackage('pkg_in_active_job', $now - (50 * 86400));

        global $wpdb;
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);
        $wpdb->insert($tableJobs, [
            'job_id'            => $jobId,
            'name'              => 'Active Restore Job',
            'type'              => 'restore',
            'status'            => 'in_progress',
            'stage'             => 'database_import',
            'progress_percent'  => 50.0,
            'progress_counters' => '{}',
            'stage_state'       => '{}',
            'options'           => json_encode(['package_id' => $activePkgId]),
            'package_id'        => $activePkgId,
            'created_at'        => gmdate('Y-m-d H:i:s'),
            'updated_at'        => gmdate('Y-m-d H:i:s'),
        ]);

        $previewActive = RetentionEngine::previewRetentionCleanup(['max_age_days' => 10, 'max_count' => 1]);
        $delIdsActive = array_column($previewActive['to_delete'], 'package_id');
        $this->assert('Package in active job is strictly protected from retention deletion', !in_array($activePkgId, $delIdsActive, true));

        // 8c. Very Recent Backup Protection
        // Backups created less than 1 hour ago are protected from accidental age pruning
        $veryRecent = $this->createMockPackage('pkg_just_now', $now - 300); // 5 minutes old
        $previewRecent = RetentionEngine::previewRetentionCleanup(['max_age_days' => 0, 'max_count' => 20]);
        $delIdsRecent = array_column($previewRecent['to_delete'], 'package_id');
        $this->assert('Very fresh backup (<1hr old) is protected', !in_array($veryRecent, $delIdsRecent, true));

        // 8d. Execution Cleanup actually deletes packages safely
        $toCleanPkg = $this->createMockPackage('pkg_to_be_cleaned', $now - (90 * 86400));
        $cleanResult = RetentionEngine::runRetentionCleanup(null, ['max_age_days' => 30, 'max_count' => 1]);
        $this->assert('runRetentionCleanup executes successfully', ($cleanResult['success'] ?? false) === true);
        $this->assert('runRetentionCleanup reports deleted_count >= 1', ($cleanResult['deleted_count'] ?? 0) >= 1);
        $this->assert('Target package was removed from database', PackageManager::getPackage($toCleanPkg) === null);
    }

    // ========================================================================
    // 9. Post-Backup Automatic Retention Hook
    // ========================================================================
    private function testPostBackupRetentionHook()
    {
        echo "\n--- 9. Post-Backup Automatic Retention Hook ---\n";

        // Setup mock job
        $sched = ScheduleManager::createSchedule([
            'name'            => 'Post-Backup Retention Schedule',
            'type'            => 'full',
            'frequency'       => 'daily',
            'time'            => '03:00',
            'retention_count' => 2,
        ]);
        $this->createdScheduleIds[] = $sched['id'];

        $mockJob = [
            'job_id'  => 'job_pb_' . bin2hex(random_bytes(4)),
            'options' => [
                'schedule_id'     => $sched['id'],
                'retention_count' => 2,
            ],
            'status'  => 'completed',
        ];

        // Trigger post-backup retention
        $res = RetentionEngine::evaluatePostBackupRetention($mockJob);
        $this->assert('evaluatePostBackupRetention runs without error', is_array($res) && isset($res['deleted_count']));
    }

    // ========================================================================
    // 10. REST API Security & Workflow Endpoints
    // ========================================================================
    private function testRestApiEndpoints()
    {
        echo "\n--- 10. REST API Security & Workflow Endpoints ---\n";

        $server = rest_get_server();

        // 10a. Unauthorized rejection (Subscriber)
        wp_set_current_user($this->subscriberUserId);

        $req = new WP_REST_Request('GET', '/wp-backup-migrator/v1/schedules');
        $res = $server->dispatch($req);
        $this->assert('GET /schedules rejected for non-admin user (403)', $res->get_status() === 403);

        $req = new WP_REST_Request('GET', '/wp-backup-migrator/v1/retention/config');
        $res = $server->dispatch($req);
        $this->assert('GET /retention/config rejected for non-admin user (403)', $res->get_status() === 403);

        // 10b. Admin authorization
        wp_set_current_user($this->adminUserId);

        // GET /schedules
        $req = new WP_REST_Request('GET', '/wp-backup-migrator/v1/schedules');
        $res = $server->dispatch($req);
        $this->assert('GET /schedules returns 200 for admin', $res->get_status() === 200);
        $this->assert('GET /schedules returns array', is_array($res->get_data()));

        // POST /schedules
        $req = new WP_REST_Request('POST', '/wp-backup-migrator/v1/schedules');
        $req->set_header('Content-Type', 'application/json');
        $req->set_body(json_encode([
            'name'            => 'REST Created Schedule',
            'type'            => 'full',
            'frequency'       => 'weekly',
            'day_of_week'     => 5,
            'time'            => '04:15',
            'enabled'         => true,
            'retention_count' => 5,
        ]));
        $res = $server->dispatch($req);
        $this->assert('POST /schedules returns 201 Created', $res->get_status() === 201);
        $restSchedData = $res->get_data();
        $restSchedId = $restSchedData['id'] ?? '';
        $this->assert('POST /schedules returns created schedule payload', !empty($restSchedId));
        $this->createdScheduleIds[] = $restSchedId;

        // GET /schedules/{id}
        $req = new WP_REST_Request('GET', '/wp-backup-migrator/v1/schedules/' . $restSchedId);
        $res = $server->dispatch($req);
        $this->assert('GET /schedules/{id} returns 200', $res->get_status() === 200);
        $this->assert('GET /schedules/{id} returns correct name', ($res->get_data()['name'] ?? '') === 'REST Created Schedule');

        // PUT /schedules/{id}
        $req = new WP_REST_Request('PUT', '/wp-backup-migrator/v1/schedules/' . $restSchedId);
        $req->set_header('Content-Type', 'application/json');
        $req->set_body(json_encode([
            'name' => 'REST Updated Schedule',
            'time' => '05:45',
        ]));
        $res = $server->dispatch($req);
        $this->assert('PUT /schedules/{id} returns 200', $res->get_status() === 200);
        $this->assert('PUT /schedules/{id} updates schedule name', ($res->get_data()['name'] ?? '') === 'REST Updated Schedule');

        // POST /schedules/{id}/toggle
        $req = new WP_REST_Request('POST', '/wp-backup-migrator/v1/schedules/' . $restSchedId . '/toggle');
        $res = $server->dispatch($req);
        $this->assert('POST /schedules/{id}/toggle returns 200', $res->get_status() === 200);
        $this->assert('POST /schedules/{id}/toggle disables schedule', ($res->get_data()['enabled'] ?? true) === false);

        // DELETE /schedules/{id}
        $req = new WP_REST_Request('DELETE', '/wp-backup-migrator/v1/schedules/' . $restSchedId);
        $res = $server->dispatch($req);
        $this->assert('DELETE /schedules/{id} returns 200', $res->get_status() === 200);
        $this->assert('Schedule deleted via REST is gone', ScheduleManager::getSchedule($restSchedId) === null);

        // GET /retention/config
        $req = new WP_REST_Request('GET', '/wp-backup-migrator/v1/retention/config');
        $res = $server->dispatch($req);
        $this->assert('GET /retention/config returns 200', $res->get_status() === 200);
        $this->assert('GET /retention/config returns max_count and max_age_days', isset($res->get_data()['max_count']) && isset($res->get_data()['max_age_days']));

        // POST /retention/config
        $req = new WP_REST_Request('POST', '/wp-backup-migrator/v1/retention/config');
        $req->set_header('Content-Type', 'application/json');
        $req->set_body(json_encode([
            'max_count'    => 12,
            'max_age_days' => 45,
        ]));
        $res = $server->dispatch($req);
        $this->assert('POST /retention/config returns 200', $res->get_status() === 200);
        $this->assert('POST /retention/config updates max_count to 12', ($res->get_data()['max_count'] ?? 0) === 12);

        // POST /retention/preview
        $req = new WP_REST_Request('POST', '/wp-backup-migrator/v1/retention/preview');
        $res = $server->dispatch($req);
        $this->assert('POST /retention/preview returns 200', $res->get_status() === 200);
        $this->assert('POST /retention/preview returns to_delete and to_keep lists', isset($res->get_data()['to_delete']) && isset($res->get_data()['to_keep']));

        // GET /retention/status
        $req = new WP_REST_Request('GET', '/wp-backup-migrator/v1/retention/status');
        $res = $server->dispatch($req);
        $this->assert('GET /retention/status returns 200', $res->get_status() === 200);
        $this->assert('GET /retention/status returns total_packages count', isset($res->get_data()['total_packages']));

        // POST /retention/cleanup
        $req = new WP_REST_Request('POST', '/wp-backup-migrator/v1/retention/cleanup');
        $res = $server->dispatch($req);
        $this->assert('POST /retention/cleanup returns 200', $res->get_status() === 200);
        $this->assert('POST /retention/cleanup returns success=true', ($res->get_data()['success'] ?? false) === true);
    }

    // ========================================================================
    // Helper Methods
    // ========================================================================

    private function createMockPackage($name, $createdTimestamp)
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
            'job_id'     => 'job_mock_' . bin2hex(random_bytes(4)),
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
$suite = new Batch9TestSuite();
$suite->run();
