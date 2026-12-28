<?php

namespace WBM\Jobs;

use WBM\Storage\Schema;
use WBM\Core\Logger;

defined('ABSPATH') || exit;

/**
 * Job manager for creating, querying, and updating backup job states.
 */
class JobManager
{
    /**
     * Generate high-entropy 32-character hexadecimal job ID.
     *
     * @return string
     */
    public static function generateJobId()
    {
        try {
            return bin2hex(random_bytes(16));
        } catch (\Exception $e) {
            return md5(uniqid('wbm_job_', true) . wp_rand());
        }
    }

    /**
     * Create a new backup job.
     *
     * @param string $name User backup name.
     * @param string $type Backup type ('full', 'files', 'database').
     * @param array  $options Configuration options (tables, exclusions, compression).
     * @param int    $userId Current user ID.
     * @return string Generated job ID.
     */
    public static function createJob($name, $type = 'full', array $options = [], $userId = 0)
    {
        global $wpdb;
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);

        if (!Schema::verifyTablesExist()) {
            Schema::install();
        }

        $jobId = self::generateJobId();
        $name = trim((string) $name);
        if ($name === '') {
            $name = sprintf(__('Backup %s', 'wp-backup-migrator'), gmdate('Y-m-d H:i:s'));
        }

        $type = in_array($type, ['full', 'files', 'database', 'restore'], true) ? $type : 'full';
        $now = gmdate('Y-m-d H:i:s');

        $initialCounters = [
            'files_total'      => 0,
            'files_processed'  => 0,
            'bytes_total'      => 0.0,
            'bytes_processed'  => 0.0,
            'tables_total'     => 0,
            'tables_processed' => 0,
            'rows_total'       => 0,
            'rows_exported'    => 0,
            'elapsed_seconds'  => 0.0,
        ];

        $insertData = [
            'job_id'            => $jobId,
            'package_id'        => isset($options['package_id']) ? $options['package_id'] : null,
            'name'              => $name,
            'type'              => $type,
            'status'            => 'queued',
            'stage'             => 'queued',
            'progress_percent'  => 0.0,
            'progress_counters' => wp_json_encode($initialCounters),
            'stage_state'       => wp_json_encode([]),
            'options'           => wp_json_encode($options),
            'error_message'     => null,
            'error_code'        => null,
            'warnings'          => wp_json_encode([]),
            'user_id'           => (int) $userId,
            'created_at'        => $now,
            'started_at'        => null,
            'updated_at'        => $now,
            'completed_at'      => null,
        ];

        $wpdb->insert($tableJobs, $insertData);

        Logger::setJobContext($jobId, $type === 'restore' ? 'restore' : 'backup');
        Logger::info("Created {$type} job '{$name}' (type: {$type})", $jobId, 'queued');

        return $jobId;
    }

    /**
     * Get job record formatted for REST responses (internal paths stripped).
     *
     * @param string $jobId
     * @return array|null
     */
    public static function getJob($jobId)
    {
        $raw = self::getRawJob($jobId);
        if (!$raw) {
            return null;
        }

        return self::formatJobResponse($raw);
    }

    /**
     * Get raw job record directly from the database.
     *
     * @param string $jobId
     * @return array|null
     */
    public static function getRawJob($jobId)
    {
        global $wpdb;
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);

        return $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$tableJobs} WHERE job_id = %s", $jobId),
            ARRAY_A
        );
    }

    /**
     * Update an existing job record.
     *
     * @param string $jobId
     * @param array  $data Fields to update.
     * @return bool
     */
    public static function updateJob($jobId, array $data)
    {
        global $wpdb;
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);

        $data['updated_at'] = gmdate('Y-m-d H:i:s');

        if (isset($data['error_code']) && $data['error_code'] !== null) {
            $data['error_code'] = substr((string) $data['error_code'], 0, 64);
        }

        // Encode arrays if passed
        foreach (['progress_counters', 'stage_state', 'options', 'warnings'] as $jsonField) {
            if (isset($data[$jsonField]) && is_array($data[$jsonField])) {
                $encoded = wp_json_encode($data[$jsonField]);
                if ($encoded === false && defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
                    $encoded = wp_json_encode($data[$jsonField], JSON_INVALID_UTF8_SUBSTITUTE);
                }
                if ($encoded === false) {
                    $encoded = '{}';
                }
                $data[$jsonField] = $encoded;
            }
        }

        $isTransitionToFailed = (isset($data['status']) && $data['status'] === 'failed');
        $previousStatus = null;
        if ($isTransitionToFailed) {
            $previousStatus = $wpdb->get_var($wpdb->prepare("SELECT status FROM {$tableJobs} WHERE job_id = %s", $jobId));
        }

        $res = $wpdb->update($tableJobs, $data, ['job_id' => $jobId]);
        if ($res === false && isset($data['status']) && in_array($data['status'], ['failed', 'cancelled'], true)) {
            // Fallback minimal status update so a terminal failure never remains stuck in_progress
            $fallback = [
                'status'        => $data['status'],
                'updated_at'    => $data['updated_at'],
                'completed_at'  => isset($data['completed_at']) ? $data['completed_at'] : gmdate('Y-m-d H:i:s'),
                'error_code'    => isset($data['error_code']) ? substr((string) $data['error_code'], 0, 64) : 'update_failed',
                'error_message' => isset($data['error_message']) ? substr((string) $data['error_message'], 0, 1000) : 'Job failed.',
            ];
            $res = $wpdb->update($tableJobs, $fallback, ['job_id' => $jobId]);
        }

        if ($res !== false && $isTransitionToFailed && $previousStatus !== 'failed' && class_exists('WBM\\Core\\Notifier')) {
            $updatedJob = self::getRawJob($jobId);
            if ($updatedJob) {
                \WBM\Core\Notifier::notifyBackupFailed($updatedJob);
            }
        }

        return $res !== false;
    }

    /**
     * Update job status helper.
     *
     * @param string $jobId
     * @param string $status
     * @return bool
     */
    public static function updateStatus($jobId, $status)
    {
        return self::updateJob($jobId, ['status' => (string) $status]);
    }

    /**
     * List backup jobs.
     *
     * @param int         $limit
     * @param int         $offset
     * @param string|null $status
     * @return array
     */
    public static function listJobs($limit = 50, $offset = 0, $status = null)
    {
        global $wpdb;
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);

        if (!Schema::verifyTablesExist()) {
            Schema::install();
        }

        $limit = max(1, min(100, (int) $limit));
        $offset = max(0, (int) $offset);

        $cols = 'job_id, package_id, name, type, status, stage, progress_percent, progress_counters, options, error_message, error_code, warnings, user_id, created_at, started_at, updated_at, completed_at';

        if ($status) {
            $sql = $wpdb->prepare(
                "SELECT {$cols} FROM {$tableJobs} WHERE status = %s ORDER BY created_at DESC LIMIT %d OFFSET %d",
                $status,
                $limit,
                $offset
            );
        } else {
            $sql = $wpdb->prepare(
                "SELECT {$cols} FROM {$tableJobs} ORDER BY created_at DESC LIMIT %d OFFSET %d",
                $limit,
                $offset
            );
        }

        $rows = $wpdb->get_results($sql, ARRAY_A);
        if (!$rows) {
            return [];
        }

        $jobs = [];
        foreach ($rows as $row) {
            $jobs[] = self::formatJobResponse($row);
        }

        return $jobs;
    }

    /**
     * Get all currently active jobs.
     *
     * @return array
     */
    public static function getActiveJobs()
    {
        global $wpdb;
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);

        if (!Schema::verifyTablesExist()) {
            return [];
        }

        $cols = 'job_id, package_id, name, type, status, stage, progress_percent, progress_counters, options, error_message, error_code, warnings, user_id, created_at, started_at, updated_at, completed_at';
        $rows = $wpdb->get_results(
            "SELECT {$cols} FROM {$tableJobs} WHERE status IN ('queued', 'preflight', 'in_progress', 'cancel_requested') ORDER BY created_at ASC",
            ARRAY_A
        );

        if (!$rows) {
            return [];
        }

        $jobs = [];
        foreach ($rows as $row) {
            $jobs[] = self::formatJobResponse($row);
        }

        return $jobs;
    }

    /**
     * Request safe cancellation of a job.
     *
     * @param string $jobId
     * @return bool
     */
    public static function cancelJob($jobId)
    {
        $job = self::getRawJob($jobId);
        if (!$job) {
            return false;
        }

        if (in_array($job['status'], ['completed', 'failed', 'cancelled'], true)) {
            return false;
        }

        if ($job['status'] === 'queued') {
            self::updateJob($jobId, [
                'status'        => 'cancelled',
                'completed_at'  => gmdate('Y-m-d H:i:s'),
                'error_message' => __('Job cancelled before execution started.', 'wp-backup-migrator'),
            ]);
            Logger::info("Job {$jobId} cancelled while queued.", $jobId, 'cancelled');
            return true;
        }

        // Set to cancel_requested for cooperative cancellation during slice execution
        self::updateJob($jobId, [
            'status' => 'cancel_requested',
        ]);
        Logger::info("Cancellation requested for job {$jobId}.", $jobId, $job['stage']);
        return true;
    }

    /**
     * Check for stale jobs that haven't updated in > 6 minutes (360 seconds).
     *
     * @return int Number of stale jobs marked as failed.
     */
    public static function checkStaleJobs()
    {
        global $wpdb;
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);

        if (!Schema::verifyTablesExist()) {
            return 0;
        }

        $cutoff = gmdate('Y-m-d H:i:s', time() - 360);

        $staleJobs = $wpdb->get_col($wpdb->prepare(
            "SELECT job_id FROM {$tableJobs} WHERE status IN ('queued', 'preflight', 'in_progress', 'cancel_requested') AND updated_at < %s",
            $cutoff
        ));

        if (empty($staleJobs)) {
            return 0;
        }

        foreach ($staleJobs as $jobId) {
            self::updateJob($jobId, [
                'status'        => 'failed',
                'error_code'    => 'job_heartbeat_timeout',
                'error_message' => __('Job timed out due to worker inactivity (>6 minutes).', 'wp-backup-migrator'),
                'completed_at'  => gmdate('Y-m-d H:i:s'),
            ]);
            if (function_exists('wp_clear_scheduled_hook')) {
                wp_clear_scheduled_hook(BackgroundRunner::CRON_WORKER_HOOK, [$jobId]);
            }
            Logger::error("Job {$jobId} marked failed due to heartbeat timeout (>6m inactivity).", $jobId);
        }

        return count($staleJobs);
    }

    /**
     * Atomically claim or renew a worker lease inside stage_state.
     *
     * Fails safely if another active worker holds an unexpired lease.
     *
     * @param string $jobId
     * @param string $leaseToken
     * @param int    $ttlSeconds
     * @return bool
     */
    public static function claimWorkerLease($jobId, $leaseToken, $ttlSeconds = 120)
    {
        global $wpdb;

        if (!$wpdb || !method_exists($wpdb, 'query')) {
            return false;
        }

        $job = self::getRawJob($jobId);
        if (!$job || in_array($job['status'], ['completed', 'failed', 'cancelled'], true)) {
            return false;
        }

        $rawStageState = (string) ($job['stage_state'] ?? '');
        $stageState = $rawStageState !== '' ? json_decode($rawStageState, true) : [];
        if ($rawStageState !== '' && (json_last_error() !== JSON_ERROR_NONE || !is_array($stageState))) {
            return false;
        }

        $now = time();
        $existingLease = (string) ($stageState['worker_lease'] ?? '');
        $existingExp = (int) ($stageState['worker_lease_expires_at'] ?? 0);
        if ($existingLease !== '' && $existingLease !== $leaseToken && $existingExp > $now) {
            return false;
        }

        $stageState['worker_lease'] = (string) $leaseToken;
        $stageState['worker_lease_expires_at'] = $now + max(10, (int) $ttlSeconds);
        $newJson = wp_json_encode($stageState);

        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);
        $suppress = $wpdb->suppress_errors(true);
        if ($rawStageState === '') {
            $res = $wpdb->query($wpdb->prepare(
                "UPDATE {$tableJobs} SET stage_state = %s, updated_at = %s WHERE job_id = %s AND (stage_state IS NULL OR stage_state = '')",
                $newJson,
                gmdate('Y-m-d H:i:s'),
                $jobId
            ));
        } else {
            $res = $wpdb->query($wpdb->prepare(
                "UPDATE {$tableJobs} SET stage_state = %s, updated_at = %s WHERE job_id = %s AND stage_state = %s",
                $newJson,
                gmdate('Y-m-d H:i:s'),
                $jobId,
                $rawStageState
            ));
        }
        $wpdb->suppress_errors($suppress);

        return ($res !== false && (int) $wpdb->rows_affected === 1);
    }

    /**
     * Persist job updates only if the caller's leaseToken still owns the job in MySQL.
     *
     * Enforces fencing atomically at the SQL persistence boundary.
     *
     * @param string $jobId
     * @param string $leaseToken
     * @param array  $data
     * @return bool
     */
    public static function updateJobWithLease($jobId, $leaseToken, array $data)
    {
        global $wpdb;

        if (!$wpdb || !method_exists($wpdb, 'query') || $leaseToken === '') {
            return false;
        }

        $job = self::getRawJob($jobId);
        if (!$job) {
            return false;
        }

        $rawStageState = (string) ($job['stage_state'] ?? '');
        if ($rawStageState === '') {
            return false;
        }

        $curState = json_decode($rawStageState, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($curState)) {
            return false;
        }

        if (($curState['worker_lease'] ?? '') !== (string) $leaseToken) {
            return false;
        }

        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);
        $data['updated_at'] = gmdate('Y-m-d H:i:s');

        $sets = [];
        $params = [];
        foreach ($data as $key => $val) {
            if (!preg_match('/^[a-zA-Z0-9_]+$/', $key)) {
                continue;
            }
            if (is_array($val)) {
                $val = wp_json_encode($val);
            }
            if ($val === null) {
                $sets[] = "`{$key}` = NULL";
            } else {
                $sets[] = "`{$key}` = %s";
                $params[] = (string) $val;
            }
        }

        if (empty($sets)) {
            return false;
        }

        $params[] = (string) $jobId;
        $params[] = $rawStageState;

        $sql = "UPDATE {$tableJobs} SET " . implode(', ', $sets) . " WHERE job_id = %s AND stage_state = %s";
        $suppress = $wpdb->suppress_errors(true);
        $res = $wpdb->query($wpdb->prepare($sql, $params));
        $wpdb->suppress_errors($suppress);

        if ($res === false) {
            return false;
        }
        if ((int) $wpdb->rows_affected === 1) {
            return true;
        }

        // rows_affected === 0 can occur on a legitimate no-op update within the same second.
        // Confirm the exact stage_state (and thus lease ownership) is unchanged before returning true.
        $after = self::getRawJob($jobId);
        return ($after && (string) ($after['stage_state'] ?? '') === $rawStageState);
    }

    /**
     * Get information about the last successful backup.
     *
     * @return array|null
     */
    public static function getLastSuccessfulBackup()
    {
        global $wpdb;
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);

        if (!Schema::verifyTablesExist()) {
            return null;
        }

        $row = $wpdb->get_row(
            "SELECT * FROM {$tablePackages} WHERE is_valid = 1 ORDER BY created_at DESC LIMIT 1",
            ARRAY_A
        );

        if (!$row) {
            return null;
        }

        return \WBM\Storage\PackageManager::formatPackageResponse($row);
    }

    /**
     * Format job record for REST response.
     *
     * @param array $row
     * @return array
     */
    public static function formatJobResponse(array $row)
    {
        $counters = !empty($row['progress_counters']) ? json_decode($row['progress_counters'], true) : [];
        $options  = !empty($row['options']) ? json_decode($row['options'], true) : [];
        $warnings = !empty($row['warnings']) ? json_decode($row['warnings'], true) : [];

        $duration = null;
        if (!empty($row['started_at'])) {
            $endTime = !empty($row['completed_at']) ? strtotime($row['completed_at']) : time();
            $duration = max(0, $endTime - strtotime($row['started_at']));
        }

        return [
            'job_id'            => $row['job_id'],
            'package_id'        => $row['package_id'],
            'name'              => $row['name'],
            'type'              => $row['type'],
            'status'            => $row['status'],
            'stage'             => $row['stage'],
            'progress_percent'  => round((float) $row['progress_percent'], 1),
            'progress_counters' => $counters,
            'files_processed'   => isset($counters['files_processed']) ? (int) $counters['files_processed'] : 0,
            'files_total'       => isset($counters['files_total']) ? (int) $counters['files_total'] : 0,
            'bytes_processed'   => isset($counters['bytes_processed']) ? (float) $counters['bytes_processed'] : 0.0,
            'bytes_total'       => isset($counters['bytes_total']) ? (float) $counters['bytes_total'] : 0.0,
            'options'           => $options,
            'error_message'     => $row['error_message'],
            'error_code'        => $row['error_code'],
            'warnings'          => $warnings,
            'user_id'           => (int) $row['user_id'],
            'created_at'        => $row['created_at'],
            'started_at'        => $row['started_at'],
            'updated_at'        => $row['updated_at'],
            'completed_at'      => $row['completed_at'],
            'duration_seconds'  => $duration,
            'has_log'           => Logger::logFileExists($row['type'] === 'restore' ? 'restore' : 'backup', $row['job_id']),
        ];
    }
}
