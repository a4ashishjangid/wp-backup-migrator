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

            $options = !empty($job['options']) ? json_decode($job['options'], true) : [];
            $counters = !empty($job['progress_counters']) ? json_decode($job['progress_counters'], true) : [];
            $stageState = !empty($job['stage_state']) ? json_decode($job['stage_state'], true) : [];
            $warnings = !empty($job['warnings']) ? json_decode($job['warnings'], true) : [];

            // Execute stages sequentially within budget
            while ((microtime(true) - $startTime) < $budgetSeconds) {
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

                JobManager::updateJob($jobId, [
                    'status'            => $job['status'],
                    'stage'             => $job['stage'],
                    'progress_percent'  => $job['progress_percent'],
                    'progress_counters' => $counters,
                    'stage_state'       => $stageState,
                    'warnings'          => $warnings,
                ]);
            }

            // Re-check if cancellation was requested while the current slice was executing
            $latestJob = JobManager::getRawJob($jobId);
            if ($latestJob && $latestJob['status'] === 'cancel_requested') {
                $job['stage_state'] = wp_json_encode($stageState);
                $this->performCancellationCleanup($job);
                $updated = JobManager::getRawJob($jobId);
                return JobManager::formatJobResponse($updated);
            }

            // Save state updates
            $counters['elapsed_seconds'] = round((float) $counters['elapsed_seconds'] + (microtime(true) - $startTime), 2);
            JobManager::updateJob($jobId, [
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

            $this->cleanupIntermediateFiles($jobId, $stageState ?? []);

            $raw = JobManager::getRawJob($jobId);
            return JobManager::formatJobResponse($raw);
        } finally {
            $lock->release();
        }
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

        if ($dbState['status'] === 'failed') {
            $job['status'] = 'failed';
            $job['error_code'] = 'database_export_failed';
            $job['error_message'] = __('Database SQL export failed during processing.', 'wp-backup-migrator');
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
