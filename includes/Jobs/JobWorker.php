<?php

namespace WBM\Jobs;

use WBM\Core\Logger;
use WBM\Core\Settings;
use WBM\Storage\Schema;
use WBM\Storage\PackageManager;
use WBM\Scanner\FileScanner;
use WBM\Scanner\ExclusionEngine;
use WBM\Database\DatabaseExporter;
use WBM\Database\ExportState;
use WBM\Database\TableManager;
use WBM\Archive\ArchiveEngine;
use WBM\Archive\ArchiveState;
use WBM\Archive\ArchiveValidator;

defined('ABSPATH') || exit;

/**
 * Core backup orchestration worker.
 *
 * Coordinates multi-stage backup execution across time-bounded slices:
 * Preflight -> Scanning -> Database Export -> Archive Build -> Validation -> Completion.
 */
class JobWorker
{
    const MAX_TRANSIENT_RETRIES = 3;
    const MAX_NOOP_SLICES       = 10;

    /**
     * Execute a single bounded execution slice for the specified job.
     *
     * @param string     $jobId
     * @param float|null $budgetSeconds
     * @return array Updated job state formatted for response.
     */
    public function executeSlice($jobId, $budgetSeconds = null)
    {
        if ($budgetSeconds === null || $budgetSeconds <= 0) {
            $budgetSeconds = (float) Settings::get('worker_time_budget', 15.0);
        }
        $budgetSeconds = max(3.0, min(30.0, (float) $budgetSeconds));

        $lock = new JobLock($jobId);
        if (!$lock->acquire(0)) {
            Logger::warning("Concurrent slice attempt blocked by lock for job {$jobId}.", $jobId);
            $raw = JobManager::getRawJob($jobId);
            return $raw ? JobManager::formatJobResponse($raw) : ['error' => 'locked'];
        }

        $sliceActive = true;
        $leaseToken = bin2hex(random_bytes(8));
        register_shutdown_function(static function () use ($jobId, $leaseToken, $lock, &$sliceActive) {
            if (!$sliceActive) {
                return;
            }
            self::handleFatalShutdown($jobId, $leaseToken, $lock, error_get_last());
        });

        try {
            $job = JobManager::getRawJob($jobId);
            if (!$job) {
                return ['error' => 'job_not_found'];
            }

            Logger::setJobContext($jobId, $job['type'] === 'restore' ? 'restore' : 'backup');

            // Check if job is already terminated
            if (in_array($job['status'], ['completed', 'failed', 'cancelled'], true)) {
                return JobManager::formatJobResponse($job);
            }

            // Check for cooperative cancellation request
            if ($job['status'] === 'cancel_requested') {
                $this->performCancellationCleanup($job);
                $updated = JobManager::getRawJob($jobId);
                return JobManager::formatJobResponse($updated);
            }

            $startTime = microtime(true);

            // If job was just queued, mark started
            if ($job['status'] === 'queued') {
                $job['status'] = 'in_progress';
                $job['stage'] = 'preflight';
                $job['started_at'] = gmdate('Y-m-d H:i:s');
                JobManager::updateJob($jobId, [
                    'status'     => 'in_progress',
                    'stage'      => 'preflight',
                    'started_at' => $job['started_at'],
                ]);
                Logger::info("Job {$jobId} started execution (type: {$job['type']}).", $jobId, 'preflight');
            }

            // Route restore jobs to RestoreEngine
            if ($job['type'] === 'restore') {
                return \WBM\Restore\RestoreEngine::executeSlice($job, $budgetSeconds);
            }

            $options = self::decodeJsonField($job['options'] ?? '', true, $optOk);
            $counters = self::decodeJsonField($job['progress_counters'] ?? '', true, $cntOk);
            $stageState = self::decodeJsonField($job['stage_state'] ?? '', true, $stOk);
            $warnings = self::decodeJsonField($job['warnings'] ?? '', true, $warnOk);

            if (!$optOk || !$cntOk || !$stOk || !$warnOk) {
                $errMsg = __('Corrupted or invalid persisted job state prevented safe resume.', 'wp-backup-migrator');
                Logger::error($errMsg, $jobId, $job['stage'] ?? null);
                JobManager::updateJob($jobId, [
                    'status'        => 'failed',
                    'error_code'    => 'corrupted_job_state',
                    'error_message' => $errMsg,
                    'completed_at'  => gmdate('Y-m-d H:i:s'),
                ]);
                if (function_exists('wp_clear_scheduled_hook')) {
                    wp_clear_scheduled_hook(BackgroundRunner::CRON_WORKER_HOOK, [$jobId]);
                }
                return JobManager::formatJobResponse(JobManager::getRawJob($jobId));
            }

            // Atomically claim fencing lease token so a stale worker cannot overwrite a newer worker's progress
            if (!JobManager::claimWorkerLease($jobId, $leaseToken, 120)) {
                Logger::warning("Failed to claim worker lease for job {$jobId}; another active lease may exist.", $jobId, $job['stage'] ?? null);
                return JobManager::formatJobResponse(JobManager::getRawJob($jobId));
            }
            $stageState['worker_lease'] = $leaseToken;
            $stageState['worker_lease_expires_at'] = time() + 120;

            $stageBeforeSlice = (string) $job['stage'];
            $progressBeforeSlice = (float) $job['progress_percent'];
            $countersBeforeSlice = $counters;
            $stageStateBeforeSlice = self::stripLeaseFields($stageState);

            // Execute stages sequentially within budget
            while ((microtime(true) - $startTime) < $budgetSeconds) {
                if (self::isMemoryNearLimit()) {
                    Logger::warning("Worker approaching PHP memory_limit; yielding slice safely for job {$jobId}.", $jobId, $job['stage']);
                    break;
                }
                // Re-check cancellation between stages
                $currentStatus = JobManager::getRawJob($jobId)['status'];
                if ($currentStatus === 'cancel_requested') {
                    $this->performCancellationCleanup($job);
                    $updated = JobManager::getRawJob($jobId);
                    return JobManager::formatJobResponse($updated);
                }

                $stage = $job['stage'];

                if ($stage === 'preflight') {
                    $this->runStagePreflight($job, $options, $counters, $stageState, $warnings);
                } elseif ($stage === 'scanning') {
                    $remaining = $budgetSeconds - (microtime(true) - $startTime);
                    $done = $this->runStageScanning($job, $options, $counters, $stageState, $warnings, $remaining);
                    if (!$done) {
                        break; // Yield slice
                    }
                } elseif ($stage === 'database_export') {
                    $remaining = $budgetSeconds - (microtime(true) - $startTime);
                    $done = $this->runStageDatabaseExport($job, $options, $counters, $stageState, $warnings, $remaining);
                    if (!$done) {
                        break; // Yield slice
                    }
                } elseif ($stage === 'archive_build') {
                    $remaining = $budgetSeconds - (microtime(true) - $startTime);
                    $done = $this->runStageArchiveBuild($job, $options, $counters, $stageState, $warnings, $remaining);
                    if (!$done) {
                        break; // Yield slice
                    }
                } elseif ($stage === 'validating') {
                    $remaining = $budgetSeconds - (microtime(true) - $startTime);
                    $done = $this->runStageValidating($job, $options, $counters, $stageState, $warnings, max(2.0, $remaining));
                    if (!$done) {
                        break; // Yield slice
                    }
                    break;
                } elseif ($stage === 'completed') {
                    break;
                } else {
                    break;
                }

                // If job reached completion or failed, break loop
                if (in_array($job['status'], ['completed', 'failed', 'cancelled'], true)) {
                    break;
                }

                // Persist intermediate stage transition so UI polling sees live progress
                $latest = JobManager::getRawJob($jobId);
                if ($latest && $latest['status'] === 'cancel_requested') {
                    $job['stage_state'] = wp_json_encode($stageState);
                    $this->performCancellationCleanup($job);
                    $updated = JobManager::getRawJob($jobId);
                    return JobManager::formatJobResponse($updated);
                }

                $stageState['worker_lease_expires_at'] = time() + 120;
                $persisted = JobManager::updateJobWithLease($jobId, $leaseToken, [
                    'status'            => $job['status'],
                    'stage'             => $job['stage'],
                    'progress_percent'  => $job['progress_percent'],
                    'progress_counters' => $counters,
                    'stage_state'       => $stageState,
                    'warnings'          => $warnings,
                ]);
                if (!$persisted) {
                    Logger::warning("Stale worker lease rejected at SQL persistence boundary during stage transition for job {$jobId}.", $jobId, $job['stage']);
                    return JobManager::formatJobResponse(JobManager::getRawJob($jobId));
                }
            }

            // Re-check if cancellation was requested while the current slice was executing
            $latestJob = JobManager::getRawJob($jobId);
            if ($latestJob && $latestJob['status'] === 'cancel_requested') {
                $job['stage_state'] = wp_json_encode($stageState);
                $this->performCancellationCleanup($job);
                $updated = JobManager::getRawJob($jobId);
                return JobManager::formatJobResponse($updated);
            }

            // Detect no-progress infinite worker loops on active jobs (including stage_state cursor changes)
            if ($job['status'] === 'in_progress') {
                $madeProgress = ($job['stage'] !== $stageBeforeSlice)
                    || ((float) $job['progress_percent'] !== $progressBeforeSlice)
                    || ($counters !== $countersBeforeSlice)
                    || (self::stripLeaseFields($stageState) !== $stageStateBeforeSlice);
                $stageState['consecutive_noop_slices'] = $madeProgress
                    ? 0
                    : ((int) ($stageState['consecutive_noop_slices'] ?? 0) + 1);

                if ((int) $stageState['consecutive_noop_slices'] >= self::MAX_NOOP_SLICES) {
                    $job['status'] = 'failed';
                    $job['error_code'] = 'worker_no_progress_loop';
                    $job['error_message'] = __('Worker made no forward progress across consecutive slices; aborted to prevent an endless loop.', 'wp-backup-migrator');
                    $job['completed_at'] = gmdate('Y-m-d H:i:s');
                    Logger::error($job['error_message'], $jobId, $job['stage']);
                }
            }

            // Save state updates atomically fenced by worker lease, and release lease on clean slice exit
            // so the next scheduled slice can immediately claim its own lease token.
            $counters['elapsed_seconds'] = round((float) ($counters['elapsed_seconds'] ?? 0) + (microtime(true) - $startTime), 2);
            $stageState['worker_lease'] = '';
            $stageState['worker_lease_expires_at'] = 0;
            $savedFinal = JobManager::updateJobWithLease($jobId, $leaseToken, [
                'status'            => $job['status'],
                'stage'             => $job['stage'],
                'progress_percent'  => $job['progress_percent'],
                'progress_counters' => $counters,
                'stage_state'       => $stageState,
                'warnings'          => $warnings,
                'error_message'     => $job['error_message'],
                'error_code'        => $job['error_code'],
                'completed_at'      => $job['completed_at'],
                'package_id'        => isset($job['package_id']) ? $job['package_id'] : null,
            ]);
            if (!$savedFinal) {
                Logger::warning("Stale worker lease rejected at final slice persistence boundary for job {$jobId}.", $jobId, $job['stage']);
                return JobManager::formatJobResponse(JobManager::getRawJob($jobId));
            }

            if (in_array($job['status'], ['completed', 'failed', 'cancelled'], true)) {
                wp_clear_scheduled_hook(\WBM\Jobs\BackgroundRunner::CRON_WORKER_HOOK, [$jobId]);

                // Update schedule tracking status if triggered by schedule (Batch 9)
                if (!empty($options['schedule_id']) && class_exists('WBM\\Scheduling\\ScheduleManager')) {
                    $sched = \WBM\Scheduling\ScheduleManager::getSchedule($options['schedule_id']);
                    if ($sched) {
                        $sched['last_status'] = $job['status'];
                        $allScheds = get_option(\WBM\Scheduling\ScheduleManager::OPTION_SCHEDULES, []);
                        $allScheds[$options['schedule_id']] = $sched;
                        update_option(\WBM\Scheduling\ScheduleManager::OPTION_SCHEDULES, $allScheds, false);
                    }
                }
            }

            // Server throttle delay if configured
            $throttleMs = (int) Settings::get('server_throttle_ms', 0);
            if ($throttleMs > 0) {
                usleep($throttleMs * 1000);
            }

            return JobManager::formatJobResponse(JobManager::getRawJob($jobId));
        } catch (\Throwable $e) {
            Logger::error("Job {$jobId} encountered uncaught exception: " . $e->getMessage(), $jobId, $job['stage'] ?? null, [
                'trace' => Logger::redactSensitiveData($e->getTraceAsString()),
            ]);

            JobManager::updateJob($jobId, [
                'status'        => 'failed',
                'error_code'    => 'uncaught_exception',
                'error_message' => Logger::redactSensitiveData($e->getMessage()),
                'completed_at'  => gmdate('Y-m-d H:i:s'),
            ]);

            $this->cleanupIntermediateFiles($jobId, is_array($stageState ?? null) ? $stageState : []);
            if (function_exists('wp_clear_scheduled_hook')) {
                wp_clear_scheduled_hook(BackgroundRunner::CRON_WORKER_HOOK, [$jobId]);
            }

            $raw = JobManager::getRawJob($jobId);
            return JobManager::formatJobResponse($raw);
        } finally {
            $sliceActive = false;
            $lock->release();
        }
    }

    /**
     * Decode a JSON job column safely, distinguishing empty from corrupted JSON.
     *
     * @param string $raw
     * @param bool   $allowEmpty
     * @param bool   $ok
     * @return array
     */
    private static function decodeJsonField($raw, $allowEmpty, &$ok)
    {
        $ok = true;
        if ($raw === null || $raw === '') {
            return $allowEmpty ? [] : [];
        }
        $decoded = json_decode((string) $raw, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            $ok = false;
            return [];
        }
        return $decoded;
    }

    /**
     * Verify this worker still holds the active lease token for the job.
     *
     * @param string $jobId
     * @param string $leaseToken
     * @return bool
     */
    public static function verifyWorkerLease($jobId, $leaseToken)
    {
        $latest = JobManager::getRawJob($jobId);
        if (!$latest) {
            return false;
        }
        $st = !empty($latest['stage_state']) ? json_decode($latest['stage_state'], true) : [];
        return is_array($st) && (($st['worker_lease'] ?? '') === $leaseToken);
    }

    /**
     * Classify whether an error code is safe for bounded transient retry.
     *
     * @param string $errorCode
     * @return bool
     */
    public static function isTransientError($errorCode)
    {
        return in_array((string) $errorCode, [
            'worker_lock_contention',
            'transient_io_timeout',
            'cron_schedule_retry',
            'transient_db_disconnect',
        ], true);
    }

    /**
     * Apply bounded transient retry with backoff, or transition to permanent failed state.
     *
     * @param array  $job
     * @param array  $stageState
     * @param array  $warnings
     * @param string $errorCode
     * @param string $errorMessage
     * @return bool True if scheduled for retry; false if permanent/exhausted failure.
     */
    public static function applyTransientRetryOrFail(array &$job, array &$stageState, array &$warnings, $errorCode, $errorMessage)
    {
        $safeMsg = Logger::redactSensitiveData((string) $errorMessage);
        $retryCount = (int) ($stageState['retry_count'] ?? 0);

        if (self::isTransientError($errorCode) && $retryCount < self::MAX_TRANSIENT_RETRIES) {
            $retryCount++;
            $backoff = min(60, 5 * (1 << ($retryCount - 1)));
            $stageState['retry_count'] = $retryCount;
            $stageState['next_retry_at'] = time() + $backoff;
            $stageState['last_transient_error'] = $safeMsg;
            $job['status'] = 'in_progress';
            $warnings[] = "Transient failure ({$errorCode}), retry {$retryCount}/" . self::MAX_TRANSIENT_RETRIES . " scheduled in {$backoff}s.";
            return true;
        }

        $job['status'] = 'failed';
        $job['error_code'] = self::isTransientError($errorCode) ? 'retry_exhausted' : (string) $errorCode;
        $job['error_message'] = $safeMsg;
        $job['completed_at'] = gmdate('Y-m-d H:i:s');
        return false;
    }

    /**
     * Handle fatal PHP shutdown during an active worker slice.
     *
     * Respects the worker lease so a stale worker crashing cannot overwrite a newer worker's state,
     * and guards database calls against unavailable connections.
     *
     * @param string       $jobId
     * @param string       $leaseToken
     * @param JobLock|null $lock
     * @param array|null   $lastError
     * @return bool True if fatal recovery updated the job, false otherwise.
     */
    public static function handleFatalShutdown($jobId, $leaseToken, $lock = null, $lastError = null)
    {
        $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
        if (!is_array($lastError) || !in_array((int) ($lastError['type'] ?? 0), $fatalTypes, true)) {
            return false;
        }

        $updated = false;
        try {
            global $wpdb;
            if ($wpdb && method_exists($wpdb, 'check_connection')) {
                @$wpdb->check_connection(false);
            }
            $msg = Logger::redactSensitiveData('Worker fatal shutdown: ' . ($lastError['message'] ?? 'unknown error'));
            $updated = JobManager::updateJobWithLease($jobId, $leaseToken, [
                'status'        => 'failed',
                'error_code'    => 'worker_fatal_shutdown',
                'error_message' => $msg,
                'completed_at'  => gmdate('Y-m-d H:i:s'),
            ]);
            if ($updated && function_exists('wp_clear_scheduled_hook')) {
                wp_clear_scheduled_hook(BackgroundRunner::CRON_WORKER_HOOK, [$jobId]);
            }
        } catch (\Throwable $e) {
            $updated = false;
        } finally {
            if ($lock instanceof JobLock) {
                $lock->release();
            }
        }

        return $updated;
    }

    /**
     * Strip internal lease/control keys from stage_state when comparing forward progress.
     *
     * @param array $stageState
     * @return array
     */
    private static function stripLeaseFields(array $stageState)
    {
        unset(
            $stageState['worker_lease'],
            $stageState['worker_lease_expires_at'],
            $stageState['consecutive_noop_slices'],
            $stageState['retry_count'],
            $stageState['next_retry_at']
        );
        return $stageState;
    }

    /**
     * Check whether PHP memory usage is >= 85% of configured memory_limit.
     *
     * Handles -1, 0, empty, and malformed values safely.
     *
     * @param string|null $limitStrOverride
     * @param int|null    $usedBytesOverride
     * @return bool
     */
    public static function isMemoryNearLimit($limitStrOverride = null, $usedBytesOverride = null)
    {
        $limitStr = trim((string) ($limitStrOverride !== null ? $limitStrOverride : ini_get('memory_limit')));
        if ($limitStr === '' || $limitStr === '-1') {
            return false;
        }
        if (!preg_match('/^(\d+)\s*([gmk])?$/i', $limitStr, $m)) {
            return false;
        }
        $val = (int) $m[1];
        if ($val <= 0) {
            return false;
        }
        $unit = isset($m[2]) ? strtolower($m[2]) : '';
        if ($unit === 'g') {
            $val *= 1073741824;
        } elseif ($unit === 'm') {
            $val *= 1048576;
        } elseif ($unit === 'k') {
            $val *= 1024;
        }
        $used = $usedBytesOverride !== null ? (int) $usedBytesOverride : memory_get_usage(true);
        return $used >= (int) floor($val * 0.85);
    }

    /**
     * Stage 1: Preflight environment and permission checks.
     */
    private function runStagePreflight(array &$job, array &$options, array &$counters, array &$stageState, array &$warnings)
    {
        $packageDir = PackageManager::getPackageDirectory();
        if (!is_dir($packageDir) || !is_writable($packageDir)) {
            $job['status'] = 'failed';
            $job['error_code'] = 'storage_not_writable';
            $job['error_message'] = __('Backup package storage directory is not writable.', 'wp-backup-migrator');
            $job['completed_at'] = gmdate('Y-m-d H:i:s');
            Logger::error($job['error_message'], $job['job_id'], 'preflight');
            return;
        }

        // Check database connection if database backup is included
        $includeDb = ($job['type'] === 'full' || $job['type'] === 'database');
        if ($includeDb) {
            global $wpdb;
            if (!$wpdb || !$wpdb->check_connection()) {
                $job['status'] = 'failed';
                $job['error_code'] = 'database_connection_failed';
                $job['error_message'] = __('Database connection unavailable during preflight check.', 'wp-backup-migrator');
                $job['completed_at'] = gmdate('Y-m-d H:i:s');
                Logger::error($job['error_message'], $job['job_id'], 'preflight');
                return;
            }
        }

        $includeFiles = ($job['type'] === 'full' || $job['type'] === 'files');

        // Transition to next stage
        if ($includeFiles) {
            $job['stage'] = 'scanning';
            $job['progress_percent'] = 5.0;
        } elseif ($includeDb) {
            $job['stage'] = 'database_export';
            $job['progress_percent'] = 10.0;
        } else {
            $job['stage'] = 'archive_build';
            $job['progress_percent'] = 20.0;
        }

        Logger::info("Preflight checks passed. Transitioning to {$job['stage']}.", $job['job_id'], 'preflight');
    }

    /**
     * Stage 2: Filesystem scanning & exclusion resolution.
     */
    private function runStageScanning(array &$job, array &$options, array &$counters, array &$stageState, array &$warnings, $budgetSeconds)
    {
        $rootPath = !empty($options['root_path']) && is_dir($options['root_path']) ? wp_normalize_path($options['root_path']) : wp_normalize_path(ABSPATH);

        if (empty($stageState['scanner'])) {
            $customExclusions = isset($options['custom_exclusions']) ? (array) $options['custom_exclusions'] : [];
            $useDefaultExclusions = isset($options['use_default_exclusions']) ? (bool) $options['use_default_exclusions'] : true;

            $customDirs = [];
            $customFiles = [];
            $customPatterns = [];

            foreach ($customExclusions as $item) {
                if (!is_string($item)) {
                    continue;
                }
                $item = trim($item);
                if (strpos($item, '*') !== false) {
                    $customPatterns[] = $item;
                } elseif (is_dir($rootPath . '/' . ltrim($item, '/\\'))) {
                    $customDirs[] = $item;
                } else {
                    $customFiles[] = $item;
                }
            }

            $engine = new ExclusionEngine($customDirs, $customFiles, $customPatterns, $useDefaultExclusions);
            $stageState['scanner'] = [
                'token'           => $job['job_id'],
                'root'            => $rootPath,
                'status'          => 'in_progress',
                'is_partial'      => false,
                'partial_reason'  => null,
                'elapsed_seconds' => 0.0,
                'queue'           => [''],
                'accounting'      => [
                    'eligible_files'         => 0,
                    'eligible_bytes'         => 0.0,
                    'unreadable_files'       => 0,
                    'unreadable_bytes'       => null,
                    'excluded_files'         => 0,
                    'pruned_directory_trees' => 0,
                    'pruned_bytes'           => null,
                    'symlinks_skipped'       => 0,
                ],
                'exclusions'      => [
                    'custom_dirs'     => $customDirs,
                    'custom_files'    => $customFiles,
                    'custom_patterns' => $customPatterns,
                    'use_defaults'    => $useDefaultExclusions,
                ],
                'warnings'        => [],
            ];
        }

        $exclusionConfig = $stageState['scanner']['exclusions'];
        $engine = new ExclusionEngine(
            $exclusionConfig['custom_dirs'],
            $exclusionConfig['custom_files'],
            $exclusionConfig['custom_patterns'],
            $exclusionConfig['use_defaults']
        );

        $scanner = new FileScanner($engine, $rootPath);
        $scanner->executeSlice($stageState['scanner'], $budgetSeconds);

        $acc = $stageState['scanner']['accounting'];
        $counters['files_total'] = (int) $acc['eligible_files'];
        $counters['bytes_total'] = (float) $acc['eligible_bytes'];

        if (!empty($stageState['scanner']['warnings'])) {
            $warnings = array_merge($warnings, $stageState['scanner']['warnings']);
        }

        if ($stageState['scanner']['status'] === 'completed' || $stageState['scanner']['status'] === 'partial') {
            Logger::info("Scanning completed with {$acc['eligible_files']} eligible files (" . size_format($acc['eligible_bytes']) . ").", $job['job_id'], 'scanning');

            // Require 64-bit PHP for multi-GB backups (>= 2 GB)
            if (PHP_INT_SIZE < 8 && (float) $acc['eligible_bytes'] >= 2147483648.0) {
                $job['status'] = 'failed';
                $job['error_code'] = '64bit_php_required';
                $job['error_message'] = __('64-bit PHP is required to create backups 2 GB or larger.', 'wp-backup-migrator');
                $job['completed_at'] = gmdate('Y-m-d H:i:s');
                Logger::error($job['error_message'], $job['job_id'], 'scanning');
                return true;
            }

            // Check available disk space before proceeding
            if (function_exists('disk_free_space')) {
                $packageDir = PackageManager::getPackageDirectory();
                $freeBytes = @disk_free_space($packageDir);
                $requiredBytes = (float) $acc['eligible_bytes'] + (50 * 1048576);
                if ($freeBytes !== false && (float) $freeBytes < $requiredBytes) {
                    $job['status'] = 'failed';
                    $job['error_code'] = 'insufficient_disk_space';
                    $job['error_message'] = sprintf(
                        __('Insufficient disk space (%1$s free, %2$s recommended).', 'wp-backup-migrator'),
                        size_format((float) $freeBytes),
                        size_format($requiredBytes)
                    );
                    $job['completed_at'] = gmdate('Y-m-d H:i:s');
                    Logger::error($job['error_message'], $job['job_id'], 'scanning');
                    return true;
                }
            }

            $includeDb = ($job['type'] === 'full' || $job['type'] === 'database');
            if ($includeDb) {
                $job['stage'] = 'database_export';
                $job['progress_percent'] = 25.0;
            } else {
                $job['stage'] = 'archive_build';
                $job['progress_percent'] = 30.0;
            }
            return true;
        }

        // More scanning remains
        $job['progress_percent'] = min(20.0, 5.0 + ((int)$acc['eligible_files'] > 0 ? 10.0 : 0.0));
        return false;
    }

    /**
     * Stage 3: Database export.
     */
    private function runStageDatabaseExport(array &$job, array &$options, array &$counters, array &$stageState, array &$warnings, $budgetSeconds)
    {
        if (empty($stageState['database'])) {
            $requestedTables = isset($options['tables']) ? (array) $options['tables'] : [];
            if (empty($requestedTables)) {
                $discovered = TableManager::discoverTables();
                foreach ($discovered as $t) {
                    if (!$t['is_view']) {
                        $requestedTables[] = $t['name'];
                    }
                }
            }
            $validTables = TableManager::validateTables($requestedTables);

            if (empty($validTables)) {
                $job['status'] = 'failed';
                $job['error_code'] = 'no_valid_tables';
                $job['error_message'] = __('No valid database tables found to export.', 'wp-backup-migrator');
                $job['completed_at'] = gmdate('Y-m-d H:i:s');
                Logger::error($job['error_message'], $job['job_id'], 'database_export');
                return true;
            }

            $storageDir = Schema::ensureStorageDirectory();
            $sqlFile = $storageDir . '/database/' . $job['job_id'] . '.sql';

            $discovered = TableManager::discoverTables();
            $rowsEstimated = 0;
            foreach ($discovered as $t) {
                if (in_array($t['name'], $validTables, true)) {
                    $rowsEstimated += $t['rows_estimated'];
                }
            }

            $counters['tables_total'] = count($validTables);
            $counters['rows_total'] = $rowsEstimated;

            $stageState['database'] = ExportState::createInitialState(
                $job['job_id'],
                $job['user_id'],
                $validTables,
                $sqlFile,
                $rowsEstimated
            );
            $stageState['sql_file'] = $sqlFile;
        }

        $exporter = new DatabaseExporter();
        $exporter->executeSlice($stageState['database'], $budgetSeconds);

        $dbState = $stageState['database'];
        $counters['tables_processed'] = (int) $dbState['completed_tables'];
        $counters['rows_exported'] = (int) $dbState['total_rows_exported'];

        if (!empty($dbState['warnings']) && is_array($dbState['warnings'])) {
            foreach ($dbState['warnings'] as $w) {
                if (!in_array($w, $warnings, true)) {
                    $warnings[] = $w;
                }
            }
        }

        if ($dbState['status'] === 'failed') {
            $job['status'] = 'failed';
            $job['error_code'] = 'database_export_failed';
            $job['error_message'] = !empty($dbState['error'])
                ? (string) $dbState['error']
                : __('Database SQL export failed during processing.', 'wp-backup-migrator');
            $job['completed_at'] = gmdate('Y-m-d H:i:s');
            Logger::error($job['error_message'], $job['job_id'], 'database_export');
            return true;
        }

        if ($dbState['status'] === 'completed') {
            Logger::info("Database export completed ({$dbState['completed_tables']} tables, {$dbState['total_rows_exported']} rows).", $job['job_id'], 'database_export');
            $job['stage'] = 'archive_build';
            $job['progress_percent'] = ($job['type'] === 'database') ? 70.0 : 50.0;
            return true;
        }

        // Calculate progress in database stage
        $totalTables = max(1, (int) $dbState['total_tables']);
        $completedTables = (int) $dbState['completed_tables'];
        $tableProgress = ($completedTables / $totalTables);
        if ($job['type'] === 'database') {
            $job['progress_percent'] = 10.0 + ($tableProgress * 60.0);
        } else {
            $job['progress_percent'] = 25.0 + ($tableProgress * 25.0);
        }

        return false;
    }

    /**
     * Stage 4: Archive building.
     */
    private function runStageArchiveBuild(array &$job, array &$options, array &$counters, array &$stageState, array &$warnings, $budgetSeconds)
    {
        if (empty($stageState['archive'])) {
            $archiveOptions = [
                'include_files'          => ($job['type'] === 'full' || $job['type'] === 'files'),
                'include_database'       => ($job['type'] === 'full' || $job['type'] === 'database'),
                'compression'            => isset($options['compression']) ? $options['compression'] : 'deflate',
                'tables'                 => isset($options['tables']) ? (array) $options['tables'] : [],
                'custom_exclusions'      => isset($options['custom_exclusions']) ? (array) $options['custom_exclusions'] : [],
                'use_default_exclusions' => isset($options['use_default_exclusions']) ? (bool) $options['use_default_exclusions'] : true,
                'skip_full_validation'   => true,
            ];

            $archiveState = ArchiveState::createInitialState($job['job_id'], $job['user_id'], $archiveOptions);

            // Link intermediate SQL export if database was dumped
            if (!empty($stageState['sql_file']) && file_exists($stageState['sql_file'])) {
                $archiveState['sql_file'] = $stageState['sql_file'];
                $archiveState['db_state'] = [
                    'status'               => 'completed',
                    'completed_tables'     => isset($counters['tables_processed']) ? $counters['tables_processed'] : 0,
                    'total_rows_exported'  => isset($counters['rows_exported']) ? $counters['rows_exported'] : 0,
                ];
            }

            $stageState['archive'] = $archiveState;
            $stageState['last_logged_pct'] = 0;
            Logger::info("Archive packaging started (format: wbma, compression: {$archiveOptions['compression']}).", $job['job_id'], 'archive_build');
        }

        $rootPath = !empty($options['root_path']) && is_dir($options['root_path']) ? wp_normalize_path($options['root_path']) : wp_normalize_path(ABSPATH);
        $archiveEngine = new ArchiveEngine(null, $rootPath);
        $archiveEngine->executeSlice($stageState['archive'], $budgetSeconds);

        $arcState = $stageState['archive'];
        $counters['files_processed'] = (int) $arcState['processed_files'];
        $counters['bytes_processed'] = (float) $arcState['processed_bytes'];
        if (!empty($arcState['scan_indexed_files']) && (int) $arcState['scan_indexed_files'] > (int) ($counters['files_total'] ?? 0)) {
            $counters['files_total'] = (int) $arcState['scan_indexed_files'];
        }
        if ($counters['files_processed'] > (int) ($counters['files_total'] ?? 0)) {
            $counters['files_total'] = $counters['files_processed'];
        }

        if (!empty($arcState['warnings'])) {
            $warnings = array_merge($warnings, $arcState['warnings']);
        }

        if ($arcState['status'] === 'failed') {
            $reason = !empty($arcState['partial_reason']) ? (string) $arcState['partial_reason'] : 'archive_build_failed';
            $shortCode = explode(':', $reason, 2)[0];
            $job['status'] = 'failed';
            $job['error_code'] = substr(trim($shortCode) ?: 'archive_build_failed', 0, 64);
            $job['error_message'] = sprintf(
                __('Archive packaging failed during execution (%s).', 'wp-backup-migrator'),
                $reason
            );
            $job['completed_at'] = gmdate('Y-m-d H:i:s');
            Logger::error($job['error_message'], $job['job_id'], 'archive_build');
            return true;
        }

        if ($arcState['status'] === 'completed') {
            $job['stage'] = 'validating';
            $job['progress_percent'] = 95.0;
            Logger::info("Archive packaging completed ({$counters['files_processed']} files). Starting integrity validation.", $job['job_id'], 'archive_build');
            return true;
        }

        // Calculate progress in archive build stage (by bytes when known, fallback to file count)
        $bytesTotal = isset($counters['bytes_total']) ? (float) $counters['bytes_total'] : 0.0;
        $bytesDone = (float) $counters['bytes_processed'];
        $filesTotal = max(1, (int) $counters['files_total']);
        $filesDone = (int) $counters['files_processed'];
        $fraction = $bytesTotal > 0 ? min(1.0, $bytesDone / $bytesTotal) : min(1.0, $filesDone / $filesTotal);

        if ($job['type'] === 'database') {
            $job['progress_percent'] = 70.0 + ($fraction * 25.0);
        } elseif ($job['type'] === 'files') {
            $job['progress_percent'] = 30.0 + ($fraction * 65.0);
        } else {
            $job['progress_percent'] = 50.0 + ($fraction * 45.0);
        }

        $pctStep = (int) (floor($fraction * 10) * 10);
        $lastLogged = isset($stageState['last_logged_pct']) ? (int) $stageState['last_logged_pct'] : 0;
        if ($pctStep >= ($lastLogged + 10) && $pctStep < 100) {
            $stageState['last_logged_pct'] = $pctStep;
            Logger::info(
                sprintf(
                    'Archive packaging %d%% (%d/%d files, %s).',
                    $pctStep,
                    $filesDone,
                    $filesTotal,
                    size_format($bytesDone)
                ),
                $job['job_id'],
                'archive_build'
            );
        }

        return false;
    }

    /**
     * Stage 5: Time-sliced integrity validation and package registration.
     */
    private function runStageValidating(array &$job, array &$options, array &$counters, array &$stageState, array &$warnings, $budgetSeconds = 15.0)
    {
        $arcState = $stageState['archive'];
        $archiveFile = isset($arcState['archive_file']) ? $arcState['archive_file'] : '';

        if (!file_exists($archiveFile)) {
            $job['status'] = 'failed';
            $job['error_code'] = 'package_file_missing';
            $job['error_message'] = __('Generated archive package file was not found on server.', 'wp-backup-migrator');
            $job['completed_at'] = gmdate('Y-m-d H:i:s');
            Logger::error($job['error_message'], $job['job_id'], 'validating');
            return true;
        }

        if (!isset($stageState['validate_cursor']) || !is_array($stageState['validate_cursor'])) {
            $stageState['validate_cursor'] = [];
        }

        $validation = ArchiveValidator::validateSlice($archiveFile, $stageState['validate_cursor'], $arcState, $budgetSeconds);

        if (empty($validation['done'])) {
            $vOffset = isset($validation['stats']['offset']) ? (float) $validation['stats']['offset'] : 0.0;
            $vTotal = max(1.0, isset($validation['stats']['manifest_offset']) ? (float) $validation['stats']['manifest_offset'] : 1.0);
            $job['progress_percent'] = 95.0 + min(4.9, ($vOffset / $vTotal) * 4.9);
            return false;
        }

        if (!$validation['valid']) {
            $job['status'] = 'failed';
            $job['error_code'] = 'validation_failed';
            $job['error_message'] = sprintf(
                __('Archive integrity validation failed: %s', 'wp-backup-migrator'),
                implode('; ', $validation['errors'])
            );
            $job['completed_at'] = gmdate('Y-m-d H:i:s');
            Logger::error($job['error_message'], $job['job_id'], 'validating');
            @unlink($archiveFile);
            return true;
        }

        // Package verified! Generate package_id and register in wp_wbm_packages
        $fingerprint = !empty($arcState['package_fingerprint']) ? $arcState['package_fingerprint'] : ($arcState['package_hash'] ?? '');
        Logger::info("Archive chunk integrity, manifest, and footer verified (fingerprint: {$fingerprint}).", $job['job_id'], 'validating');
        $packageId = bin2hex(random_bytes(16));
        $fileSize = (int) filesize($archiveFile);
        $fileName = basename($archiveFile);

        $registered = PackageManager::registerPackage([
            'package_id' => $packageId,
            'job_id'     => $job['job_id'],
            'name'       => $job['name'],
            'type'       => $job['type'],
            'file_name'  => $fileName,
            'file_path'  => $archiveFile,
            'file_size'  => $fileSize,
            'checksum'   => $fingerprint,
            'manifest'   => $arcState['manifest'],
            'is_valid'   => 1,
            'user_id'    => $job['user_id'],
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        if (!$registered) {
            $job['status'] = 'failed';
            $job['error_code'] = 'package_registration_failed';
            $job['error_message'] = __('Failed to register completed package in database.', 'wp-backup-migrator');
            $job['completed_at'] = gmdate('Y-m-d H:i:s');
            Logger::error($job['error_message'], $job['job_id'], 'validating');
            return true;
        }

        // Successful completion!
        $job['status'] = 'completed';
        $job['stage'] = 'completed';
        $job['progress_percent'] = 100.0;
        $job['package_id'] = $packageId;
        $job['completed_at'] = gmdate('Y-m-d H:i:s');

        // Cleanup intermediate SQL export file
        if (!empty($stageState['sql_file']) && file_exists($stageState['sql_file'])) {
            @unlink($stageState['sql_file']);
        }

        Logger::info(
            "Backup job {$job['job_id']} completed successfully. Package ID: {$packageId} (" . size_format($fileSize) . ").",
            $job['job_id'],
            'completed'
        );

        // Post-backup retention evaluation (Batch 9)
        if (class_exists('WBM\\Scheduling\\RetentionEngine')) {
            try {
                \WBM\Scheduling\RetentionEngine::evaluatePostBackupRetention($job);
            } catch (\Throwable $retentionEx) {
                Logger::warning("Retention cleanup encountered error: " . $retentionEx->getMessage(), $job['job_id'], 'retention');
            }
        }

        return true;
    }

    /**
     * Perform cooperative cancellation cleanup.
     */
    private function performCancellationCleanup(array &$job)
    {
        $stageState = !empty($job['stage_state']) ? json_decode($job['stage_state'], true) : [];
        $this->cleanupIntermediateFiles($job['job_id'], $stageState);

        JobManager::updateJob($job['job_id'], [
            'status'        => 'cancelled',
            'error_message' => __('Backup job was cancelled by user.', 'wp-backup-migrator'),
            'completed_at'  => gmdate('Y-m-d H:i:s'),
        ]);

        Logger::info("Backup job {$job['job_id']} cancelled and intermediate files purged.", $job['job_id'], 'cancelled');
    }

    /**
     * Clean up intermediate temporary files for a job.
     */
    private function cleanupIntermediateFiles($jobId, array $stageState = [])
    {
        // Delete temporary SQL dump if present
        if (!empty($stageState['sql_file']) && file_exists($stageState['sql_file'])) {
            @unlink($stageState['sql_file']);
        }

        // Delete .part and intermediate archive files if present
        $storageDir = Schema::ensureStorageDirectory();
        $packageDir = PackageManager::getPackageDirectory();
        $siteName = sanitize_file_name(get_bloginfo('name') ?: 'site');
        $candidates = [
            $storageDir . '/packages/wbm_backup_' . $jobId . '.zip.part',
            $storageDir . '/packages/wbm_backup_' . $jobId . '.wbma.part',
            $packageDir . '/wbm_backup_' . $jobId . '.wbma.part',
            $packageDir . '/scan_' . $jobId . '.idx',
            $packageDir . '/entries_' . $jobId . '.jsonl',
            $packageDir . '/manifest_' . $jobId . '.tmp',
            $packageDir . '/wbm_backup_' . $siteName . '_' . $jobId . '.zip.part',
        ];
        foreach ($candidates as $cand) {
            if (file_exists($cand)) {
                @unlink($cand);
            }
        }

        // Clean up restore staging if present
        \WBM\Restore\FileRestorer::cleanupStaging($jobId);
    }
}
