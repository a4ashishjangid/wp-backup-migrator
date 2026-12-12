<?php
/**
 * WP Backup & Migrator - v0.0.2 Phase 4 Tests (Background Worker Reliability)
 *
 * Run via: wp eval-file wp-content/plugins/wp-backup-migrator/tests/test-v002-phase4.php
 */

namespace WBM\Tests;

use WBM\Jobs\BackgroundRunner;
use WBM\Jobs\JobLock;
use WBM\Jobs\JobManager;
use WBM\Jobs\JobWorker;
use WBM\Storage\PackageManager;

if (!defined('ABSPATH')) {
    exit(1);
}

global $wpdb;

$passed = 0;
$failed = 0;
$assert = static function (string $name, bool $cond, string $detail = '') use (&$passed, &$failed): void {
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}" . ($detail !== '' ? " - {$detail}" : '') . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " - {$detail}" : '') . PHP_EOL;
    }
};

$createdJobIds = [];
$createdPkgIds = [];
$suffix = bin2hex(random_bytes(3));
$testTable = $wpdb->prefix . 'wbm_p4_tbl_' . $suffix;

// Prevent async wp-cron.php HTTP loopback from racing with synchronous CLI worker tests
$blockCronLoopback = static function ($preempt, $parsedArgs, $url) {
    if (is_string($url) && strpos($url, 'wp-cron.php') !== false) {
        return ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK']];
    }
    return $preempt;
};
add_filter('pre_http_request', $blockCronLoopback, 10, 3);

try {
    $wpdb->query("CREATE TABLE `{$testTable}` (`id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY, `v` VARCHAR(64) NOT NULL) ENGINE=InnoDB");
    for ($i = 1; $i <= 10; $i++) {
        $wpdb->insert($testTable, ['v' => "row_{$i}"]);
    }

    // Helper to count scheduled events for a hook + jobId
    $countCronForJob = static function (string $jobId): int {
        $arr = _get_cron_array();
        $cnt = 0;
        if (is_array($arr)) {
            foreach ($arr as $ts => $hooks) {
                if (!empty($hooks[BackgroundRunner::CRON_WORKER_HOOK])) {
                    foreach ($hooks[BackgroundRunner::CRON_WORKER_HOOK] as $sig => $ev) {
                        if (($ev['args'][0] ?? null) === $jobId) {
                            $cnt++;
                        }
                    }
                }
            }
        }
        return $cnt;
    };

    // 11. Schedule an unrelated WP-Cron event to verify preservation throughout all tests
    $unrelatedHook = 'wbm_p4_unrelated_hook_' . $suffix;
    $unrelatedTs = time() + 7200;
    wp_schedule_single_event($unrelatedTs, $unrelatedHook, ['stay']);

    // =========================================================================
    // 1. DUPLICATE SCHEDULING PREVENTION
    // =========================================================================
    $jobDup = JobManager::createJob('P4 Dup Schedule', 'database', ['tables' => [$testTable]], 1);
    $createdJobIds[] = $jobDup;
    BackgroundRunner::dispatch($jobDup);
    BackgroundRunner::dispatch($jobDup);
    BackgroundRunner::ensureWorkerScheduled($jobDup);
    $assert('P04_01_duplicate_scheduling_prevented', $countCronForJob($jobDup) === 1);
    wp_clear_scheduled_hook(BackgroundRunner::CRON_WORKER_HOOK, [$jobDup]);

    // =========================================================================
    // 2. SCHEDULING FAILURE REPORTED (NOT SILENTLY IGNORED)
    // =========================================================================
    $jobFailSched = JobManager::createJob('P4 Sched Fail', 'database', ['tables' => [$testTable]], 1);
    $createdJobIds[] = $jobFailSched;
    $blockSchedule = static function ($pre, $event) use ($jobFailSched) {
        if (isset($event->hook) && $event->hook === BackgroundRunner::CRON_WORKER_HOOK && (($event->args[0] ?? null) === $jobFailSched)) {
            return new \WP_Error('cron_blocked', 'Simulated WP-Cron scheduling failure');
        }
        return $pre;
    };
    add_filter('pre_schedule_event', $blockSchedule, 10, 2);
    $dispRes = BackgroundRunner::dispatch($jobFailSched);
    $ensRes = BackgroundRunner::ensureWorkerScheduled($jobFailSched);
    remove_filter('pre_schedule_event', $blockSchedule, 10);
    $assert('P04_02_scheduling_failure_returns_false', $dispRes === false && $ensRes === false);

    // =========================================================================
    // 3. CONCURRENT WORKER LOCK ACQUISITION
    // =========================================================================
    $jobLockTest = JobManager::createJob('P4 Lock Test', 'database', ['tables' => [$testTable]], 1);
    $createdJobIds[] = $jobLockTest;
    $l1 = new JobLock($jobLockTest);
    $l2 = new JobLock($jobLockTest);
    $acq1 = $l1->acquire(0);
    $acq2 = $l2->acquire(0);
    $worker = new JobWorker();
    $blockedRes = $worker->executeSlice($jobLockTest, 5.0);
    $l1->release();
    $acqAfter = $l2->acquire(0);
    $l2->release();
    $assert(
        'P04_03_concurrent_worker_lock_blocks_duplicate_execution_and_releases',
        $acq1 === true && $acq2 === false && ($blockedRes['status'] ?? '') === 'queued' && $acqAfter === true
    );

    // =========================================================================
    // 4. STALE LOCK RECOVERY & FENCING LEASE PROTECTION
    // =========================================================================
    $jobFence = JobManager::createJob('P4 Fence Test', 'database', ['tables' => [$testTable]], 1);
    $createdJobIds[] = $jobFence;
    $staleLease = 'stale_lease_1111';
    $newerLease = 'newer_lease_2222';
    JobManager::updateJob($jobFence, [
        'status'      => 'in_progress',
        'stage_state' => ['worker_lease' => $newerLease],
    ]);
    $assert(
        'P04_04_stale_worker_lease_rejected_newer_preserved',
        JobWorker::verifyWorkerLease($jobFence, $staleLease) === false
        && JobWorker::verifyWorkerLease($jobFence, $newerLease) === true
    );

    // =========================================================================
    // 5. WORKER INTERRUPTION & RESUME (REAL DATABASE BACKUP VIA JOBWORKER)
    // =========================================================================
    $jobReal = JobManager::createJob('P4 Real DB Backup', 'database', ['tables' => [$testTable]], 1);
    $createdJobIds[] = $jobReal;
    BackgroundRunner::dispatch($jobReal);
    for ($s = 0; $s < 15; $s++) {
        BackgroundRunner::handleWorkerTick($jobReal);
        $rawReal = JobManager::getRawJob($jobReal);
        if (in_array($rawReal['status'], ['completed', 'failed', 'cancelled'], true)) {
            break;
        }
    }
    $finalReal = JobManager::getRawJob($jobReal);
    if (!empty($finalReal['package_id'])) {
        $createdPkgIds[] = $finalReal['package_id'];
    }
    $assert(
        'P04_05_real_worker_interrupt_resume_completes_and_cleans_cron',
        $finalReal['status'] === 'completed'
        && $finalReal['stage'] === 'completed'
        && !empty($finalReal['package_id'])
        && $countCronForJob($jobReal) === 0
    );

    // =========================================================================
    // 6. RETRY COUNT & RETRY EXHAUSTION
    // =========================================================================
    $fakeJob = ['job_id' => 'p4_retry_sim', 'status' => 'in_progress'];
    $fakeState = [];
    $fakeWarnings = [];
    $r1 = JobWorker::applyTransientRetryOrFail($fakeJob, $fakeState, $fakeWarnings, 'transient_io_timeout', 'Disk busy 1');
    $r2 = JobWorker::applyTransientRetryOrFail($fakeJob, $fakeState, $fakeWarnings, 'transient_io_timeout', 'Disk busy 2');
    $r3 = JobWorker::applyTransientRetryOrFail($fakeJob, $fakeState, $fakeWarnings, 'transient_io_timeout', 'Disk busy 3');
    $r4 = JobWorker::applyTransientRetryOrFail($fakeJob, $fakeState, $fakeWarnings, 'transient_io_timeout', 'Disk busy 4');
    $assert(
        'P04_06_transient_retry_backoff_and_exhaustion',
        $r1 === true && $r2 === true && $r3 === true && $r4 === false
        && ($fakeState['retry_count'] ?? 0) === 3
        && !empty($fakeState['next_retry_at'])
        && $fakeJob['status'] === 'failed'
        && $fakeJob['error_code'] === 'retry_exhausted'
    );

    // =========================================================================
    // 7. PERMANENT FAILURE HANDLING (NO RETRY LOOP, SECRETS REDACTED)
    // =========================================================================
    $permJob = ['job_id' => 'p4_perm_sim', 'status' => 'in_progress'];
    $permState = [];
    $permWarnings = [];
    $pRes = JobWorker::applyTransientRetryOrFail($permJob, $permState, $permWarnings, 'database_export_failed', 'Export failed with password=SuperSecret123!');
    $assert(
        'P04_07_permanent_failure_immediate_terminal_and_redacted',
        $pRes === false
        && $permJob['status'] === 'failed'
        && $permJob['error_code'] === 'database_export_failed'
        && ($permState['retry_count'] ?? 0) === 0
        && strpos($permJob['error_message'], 'SuperSecret123!') === false
    );

    // =========================================================================
    // 8. NO-PROGRESS LOOP GUARD & TIMEOUT SLICE YIELDING
    // =========================================================================
    $jobNoop = JobManager::createJob('P4 Noop Loop', 'database', ['tables' => [$testTable]], 1);
    $createdJobIds[] = $jobNoop;
    JobManager::updateJob($jobNoop, [
        'status'      => 'in_progress',
        'stage'       => 'unknown_stalled_stage',
        'stage_state' => ['consecutive_noop_slices' => JobWorker::MAX_NOOP_SLICES - 1],
    ]);
    $noopRes = $worker->executeSlice($jobNoop, 3.0);
    $assert(
        'P04_08_no_progress_loop_fails_explicitly',
        ($noopRes['status'] ?? '') === 'failed' && ($noopRes['error_code'] ?? '') === 'worker_no_progress_loop'
    );

    // =========================================================================
    // 9. CORRUPTED JOB STATE FAILS EXPLICITLY & RELEASES LOCK
    // =========================================================================
    $jobCorrupt = JobManager::createJob('P4 Corrupt State', 'database', ['tables' => [$testTable]], 1);
    $createdJobIds[] = $jobCorrupt;
    $wpdb->update(
        $wpdb->prefix . 'wbm_jobs',
        ['status' => 'in_progress', 'stage' => 'scanning', 'stage_state' => '{corrupted_json_truncated'],
        ['job_id' => $jobCorrupt]
    );
    $corruptRes = $worker->executeSlice($jobCorrupt, 5.0);
    $lockAfterCorrupt = new JobLock($jobCorrupt);
    $lockFreeAfterCorrupt = $lockAfterCorrupt->acquire(0);
    $lockAfterCorrupt->release();
    $assert(
        'P04_09_corrupted_job_state_fails_explicitly_and_releases_lock',
        ($corruptRes['status'] ?? '') === 'failed'
        && ($corruptRes['error_code'] ?? '') === 'corrupted_job_state'
        && $lockFreeAfterCorrupt === true
    );

    // =========================================================================
    // 10. INDEPENDENT JOBS EXECUTE WITHOUT LOCK INTERFERENCE
    // =========================================================================
    $jobA = 'p4_ind_a_' . $suffix;
    $jobB = 'p4_ind_b_' . $suffix;
    $lockA = new JobLock($jobA);
    $lockB = new JobLock($jobB);
    $okA = $lockA->acquire(0);
    $okB = $lockB->acquire(0);
    $lockA->release();
    $lockB->release();
    $assert('P04_10_independent_jobs_acquire_locks_concurrently', $okA === true && $okB === true);

    // =========================================================================
    // 11 & 12. UNRELATED CRON PRESERVATION + STALE OBJECT-CACHE INVALIDATION
    // =========================================================================
    $dbOnlyHook = 'wbm_p4_db_only_hook_' . $suffix;
    $rawCron = $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'cron'");
    $cronArr = is_string($rawCron) ? maybe_unserialize($rawCron) : [];
    if (is_array($cronArr)) {
        $cronArr[$unrelatedTs + 120][$dbOnlyHook][md5(serialize([]))] = ['schedule' => false, 'args' => []];
        $wpdb->update($wpdb->options, ['option_value' => serialize($cronArr)], ['option_name' => 'cron']);
    }

    $jobCache = JobManager::createJob('P4 Cache Check', 'database', ['tables' => [$testTable]], 1);
    $createdJobIds[] = $jobCache;
    BackgroundRunner::dispatch($jobCache);
    $tickSet = wp_next_scheduled(BackgroundRunner::CRON_WORKER_HOOK, [$jobCache]) !== false;
    wp_clear_scheduled_hook(BackgroundRunner::CRON_WORKER_HOOK, [$jobCache]);

    $assert(
        'P04_11_12_unrelated_cron_and_persistent_cache_preserved',
        $tickSet
        && wp_next_scheduled($unrelatedHook, ['stay']) !== false
        && wp_next_scheduled($dbOnlyHook, []) !== false
    );

    wp_clear_scheduled_hook($unrelatedHook, ['stay']);
    wp_clear_scheduled_hook($dbOnlyHook, []);

    // =========================================================================
    // 13. TWO-JOB CRON ISOLATION ON TIMEOUT + PERSISTED SCHEDULE FAILURE
    // =========================================================================
    $rawSchedFail = JobManager::getRawJob($jobFailSched);
    $schedFailPersisted = ($rawSchedFail['error_code'] ?? '') === 'cron_schedule_failed';

    $jobT1 = JobManager::createJob('P4 Timeout Job 1', 'database', ['tables' => [$testTable]], 1);
    $jobT2 = JobManager::createJob('P4 Active Job 2', 'database', ['tables' => [$testTable]], 1);
    $createdJobIds[] = $jobT1;
    $createdJobIds[] = $jobT2;
    BackgroundRunner::dispatch($jobT1);
    BackgroundRunner::dispatch($jobT2);

    // Age only jobT1 past 6 minutes so checkStaleJobs() times out jobT1 only
    $wpdb->update(
        $wpdb->prefix . 'wbm_jobs',
        ['status' => 'in_progress', 'updated_at' => gmdate('Y-m-d H:i:s', time() - 400)],
        ['job_id' => $jobT1]
    );
    JobManager::checkStaleJobs();
    $t1Cleared = wp_next_scheduled(BackgroundRunner::CRON_WORKER_HOOK, [$jobT1]) === false;
    $t2Preserved = wp_next_scheduled(BackgroundRunner::CRON_WORKER_HOOK, [$jobT2]) !== false;
    wp_clear_scheduled_hook(BackgroundRunner::CRON_WORKER_HOOK, [$jobT2]);
    $assert(
        'P04_13_two_job_cron_isolation_and_schedule_failure_persisted',
        $schedFailPersisted && $t1Cleared && $t2Preserved
    );

    // =========================================================================
    // 14. DETERMINISTIC TWO-WORKER FENCING & LOCK OWNERSHIP
    // =========================================================================
    $jobTwoW = JobManager::createJob('P4 Two Worker Fence', 'database', ['tables' => [$testTable]], 1);
    $createdJobIds[] = $jobTwoW;
    JobManager::updateJob($jobTwoW, ['status' => 'in_progress', 'progress_percent' => 10.0]);

    $lockOwner = new JobLock($jobTwoW);
    $lockOther = new JobLock($jobTwoW);
    $ownerAcq = $lockOwner->acquire(0);
    $otherAcq = $lockOther->acquire(0);
    // Non-owning lock instance must NOT release owner's lock
    $nonOwnerReleased = $lockOther->release();
    $stillLocked = !(new JobLock($jobTwoW))->acquire(0);
    $lockOwner->release();

    // Worker A claims leaseA, then becomes stale
    $leaseA = 'lease_a_' . $suffix;
    $leaseB = 'lease_b_' . $suffix;
    $leaseC = 'lease_c_' . $suffix;
    $claimA = JobManager::claimWorkerLease($jobTwoW, $leaseA, 120);
    $claimCBlocked = JobManager::claimWorkerLease($jobTwoW, $leaseC, 120); // blocked while unexpired

    // Expire Worker A's lease
    $rawTwoW = JobManager::getRawJob($jobTwoW);
    $stTwoW = json_decode($rawTwoW['stage_state'], true);
    $stTwoW['worker_lease_expires_at'] = time() - 10;
    $wpdb->update($wpdb->prefix . 'wbm_jobs', ['stage_state' => wp_json_encode($stTwoW)], ['job_id' => $jobTwoW]);

    // Worker B claims leaseB and advances progress to 55.0
    $claimB = JobManager::claimWorkerLease($jobTwoW, $leaseB, 120);
    $updB = JobManager::updateJobWithLease($jobTwoW, $leaseB, ['progress_percent' => 55.0]);

    // Stale Worker A tries to overwrite progress to 99.0 and release Worker B's lock -> both rejected
    $updA = JobManager::updateJobWithLease($jobTwoW, $leaseA, ['progress_percent' => 99.0]);
    $afterA = JobManager::getRawJob($jobTwoW);
    $afterAState = json_decode((string) $afterA['stage_state'], true);

    // Worker B can still update the job after Worker A's rejected attempts
    $updB2 = JobManager::updateJobWithLease($jobTwoW, $leaseB, ['progress_percent' => 70.0]);
    $finalTwoW = JobManager::getRawJob($jobTwoW);

    $assert(
        'P04_14_atomic_two_worker_fencing_and_lock_ownership',
        $ownerAcq === true && $otherAcq === false && $nonOwnerReleased === false && $stillLocked === true
        && $claimA === true && $claimCBlocked === false && $claimB === true && $updB === true
        && $updA === false && (float) $afterA['progress_percent'] === 55.0
        && ($afterAState['worker_lease'] ?? '') === $leaseB
        && $updB2 === true && (float) $finalTwoW['progress_percent'] === 70.0
    );

    // =========================================================================
    // 15. FATAL SHUTDOWN HANDLING (NORMAL, STALE-WORKER, ACTIVE-LEASE)
    // =========================================================================
    $shutNormal = JobWorker::handleFatalShutdown($jobTwoW, $leaseB, null, ['type' => E_NOTICE, 'message' => 'harmless notice']);
    $shutStale = JobWorker::handleFatalShutdown($jobTwoW, $leaseA, null, ['type' => E_ERROR, 'message' => 'stale crash']);
    $afterStaleShut = JobManager::getRawJob($jobTwoW);

    BackgroundRunner::dispatch($jobTwoW);
    $shutActive = JobWorker::handleFatalShutdown($jobTwoW, $leaseB, null, ['type' => E_ERROR, 'message' => 'OOM password=SecretPass99!']);
    $afterActiveShut = JobManager::getRawJob($jobTwoW);

    $assert(
        'P04_15_fatal_shutdown_respects_lease_and_redacts_secrets',
        $shutNormal === false
        && $shutStale === false
        && $afterStaleShut['status'] === 'in_progress'
        && $shutActive === true
        && $afterActiveShut['status'] === 'failed'
        && $afterActiveShut['error_code'] === 'worker_fatal_shutdown'
        && strpos((string) $afterActiveShut['error_message'], 'SecretPass99!') === false
        && wp_next_scheduled(BackgroundRunner::CRON_WORKER_HOOK, [$jobTwoW]) === false
    );

    // =========================================================================
    // 16. AMBIGUOUS & PERMANENT ERROR RETRY CLASSIFICATION
    // =========================================================================
    $ambJob = ['job_id' => 'p4_amb', 'status' => 'in_progress'];
    $ambState = [];
    $ambWarn = [];
    $ambOk = JobWorker::applyTransientRetryOrFail($ambJob, $ambState, $ambWarn, 'ambiguous_dml_connection_loss', 'Lost connection during INSERT');
    $assert(
        'P04_16_ambiguous_and_integrity_errors_never_retried',
        JobWorker::isTransientError('ambiguous_dml_connection_loss') === false
        && JobWorker::isTransientError('integrity_validation_failed') === false
        && JobWorker::isTransientError('corrupted_job_state') === false
        && $ambOk === false && $ambJob['status'] === 'failed' && ($ambState['retry_count'] ?? 0) === 0
    );

    // =========================================================================
    // 17. MEMORY LIMIT CALCULATION EDGE CASES
    // =========================================================================
    $assert(
        'P04_17_memory_limit_handles_unlimited_malformed_and_thresholds',
        JobWorker::isMemoryNearLimit('-1', 999999999) === false
        && JobWorker::isMemoryNearLimit('0', 999999999) === false
        && JobWorker::isMemoryNearLimit('', 999999999) === false
        && JobWorker::isMemoryNearLimit('invalid_limit', 999999999) === false
        && JobWorker::isMemoryNearLimit('128M', 10 * 1048576) === false
        && JobWorker::isMemoryNearLimit('128M', 120 * 1048576) === true
    );

    // =========================================================================
    // 18. RAW CAS COMPATIBILITY (NO JSON_VALID / JSON_EXTRACT SQL DEPENDENCY)
    // =========================================================================
    $jmSrc = file_get_contents(dirname(__DIR__) . '/includes/Jobs/JobManager.php');
    $noJsonSql = (stripos($jmSrc, 'JSON_VALID') === false && stripos($jmSrc, 'JSON_EXTRACT') === false && stripos($jmSrc, 'JSON_UNQUOTE') === false);
    // Pretty-printed JSON in stage_state (with whitespace) still works with raw CAS
    $jobCas = JobManager::createJob('P4 Raw CAS', 'database', ['tables' => [$testTable]], 1);
    $createdJobIds[] = $jobCas;
    $prettyLease = 'pretty_' . $suffix;
    $prettyJson = wp_json_encode(['worker_lease' => $prettyLease, 'note' => '"worker_lease":"fake"'], JSON_PRETTY_PRINT);
    $wpdb->update($wpdb->prefix . 'wbm_jobs', ['stage_state' => $prettyJson], ['job_id' => $jobCas]);
    $fakeRejected = JobManager::updateJobWithLease($jobCas, 'fake', ['progress_percent' => 88.0]);
    $prettyOk = JobManager::updateJobWithLease($jobCas, $prettyLease, ['progress_percent' => 42.0]);
    $assert(
        'P04_18_raw_cas_fencing_without_json_sql_functions',
        $noJsonSql && $fakeRejected === false && $prettyOk === true
    );

    // =========================================================================
    // 19. NO-OP UPDATE WITH VALID LEASE RETURNS TRUE (SAME-SECOND RE-WRITE)
    // =========================================================================
    // Re-run the exact same progress_percent=42.0 within the same second so MySQL rows_affected=0
    $noopSameSecond = JobManager::updateJobWithLease($jobCas, $prettyLease, ['progress_percent' => 42.0]);
    // Stale token still rejected even on identical value
    $noopStale = JobManager::updateJobWithLease($jobCas, 'stale_tok', ['progress_percent' => 42.0]);
    $assert(
        'P04_19_noop_update_with_valid_lease_returns_true',
        $noopSameSecond === true && $noopStale === false
    );
} catch (\Throwable $e) {
    echo '[ERROR] Uncaught exception: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . PHP_EOL;
    $failed++;
} finally {
    remove_filter('pre_http_request', $blockCronLoopback, 10);
    $wpdb->query("DROP TABLE IF EXISTS `{$testTable}`");
    foreach ($createdJobIds as $jid) {
        wp_clear_scheduled_hook(BackgroundRunner::CRON_WORKER_HOOK, [$jid]);
        $wpdb->delete($wpdb->prefix . 'wbm_jobs', ['job_id' => $jid]);
    }
    foreach ($createdPkgIds as $pid) {
        PackageManager::deletePackage($pid);
    }
}

echo "SUMMARY: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
