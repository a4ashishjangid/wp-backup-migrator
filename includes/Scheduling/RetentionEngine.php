<?php

namespace WBM\Scheduling;

use WBM\Core\Logger;
use WBM\Jobs\JobManager;
use WBM\Storage\PackageManager;
use WBM\Storage\Schema;

defined('ABSPATH') || exit;

/**
 * Backup Retention Policy and Cleanup Engine.
 *
 * Implements configurable retention policies:
 * 1. Maximum backup count (prune oldest)
 * 2. Maximum backup age in days (expire older)
 * 3. Combined count and age policy evaluation
 * 4. Dry-run preview and safe bounded cleanup
 * 5. Active job, active restore, and minimum-backup safety protections
 */
class RetentionEngine
{
    const OPTION_RETENTION_POLICY = 'wbm_retention_policy';

    /**
     * Default retention policy settings.
     *
     * @var array
     */
    const DEFAULT_POLICY = [
        'max_count'     => 10,
        'max_age_days'  => 30,
        'delete_action' => 'delete',
    ];

    /**
     * Get active retention policy configuration.
     *
     * @return array
     */
    public static function getPolicy()
    {
        $saved = get_option(self::OPTION_RETENTION_POLICY, []);
        if (!is_array($saved)) {
            $saved = [];
        }

        return array_merge(self::DEFAULT_POLICY, $saved);
    }

    /**
     * Update retention policy configuration.
     *
     * @param array $data
     * @return array|\WP_Error
     */
    public static function updatePolicy(array $data)
    {
        $current = self::getPolicy();

        if (isset($data['max_count'])) {
            $count = (int) $data['max_count'];
            if ($count < 0) {
                return new \WP_Error('invalid_max_count', __('Maximum backup count must be 0 (unlimited) or greater.', 'wp-backup-migrator'), ['status' => 400]);
            }
            $current['max_count'] = $count;
        }

        if (isset($data['max_age_days'])) {
            $days = (int) $data['max_age_days'];
            if ($days < 0) {
                return new \WP_Error('invalid_max_age_days', __('Maximum backup age in days must be 0 (unlimited) or greater.', 'wp-backup-migrator'), ['status' => 400]);
            }
            $current['max_age_days'] = $days;
        }

        if (isset($data['delete_action']) && in_array($data['delete_action'], ['delete'], true)) {
            $current['delete_action'] = $data['delete_action'];
        }

        update_option(self::OPTION_RETENTION_POLICY, $current, false);

        Logger::info("Retention policy updated: max_count={$current['max_count']}, max_age_days={$current['max_age_days']}", null, 'retention');

        return $current;
    }

    /**
     * Preview retention cleanup without deleting any packages (Dry-Run).
     *
     * @param array|null $customPolicy Optional override policy.
     * @param string|null $scheduleId Optional schedule ID for schedule-specific retention.
     * @return array
     */
    public static function previewRetentionCleanup(?array $customPolicy = null, ?string $scheduleId = null)
    {
        $policy = $customPolicy ? array_merge(self::getPolicy(), $customPolicy) : self::getPolicy();

        // If a specific schedule is provided, check if it overrides retention rules
        if ($scheduleId) {
            $schedule = ScheduleManager::getSchedule($scheduleId);
            if ($schedule) {
                if (isset($schedule['retention_count']) && $schedule['retention_count'] !== null) {
                    $policy['max_count'] = (int) $schedule['retention_count'];
                }
                if (isset($schedule['retention_days']) && $schedule['retention_days'] !== null) {
                    $policy['max_age_days'] = (int) $schedule['retention_days'];
                }
            }
        }

        // Fetch all packages sorted by created_at DESC (newest first)
        global $wpdb;
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);
        $tableJobs     = Schema::getTableName(Schema::TABLE_JOBS);

        if (!Schema::verifyTablesExist()) {
            return [
                'to_delete'       => [],
                'to_keep'         => [],
                'bytes_freed'     => 0,
                'total_evaluated' => 0,
                'policy_applied'  => $policy,
            ];
        }

        $allPackages = $wpdb->get_results(
            "SELECT * FROM {$tablePackages} ORDER BY created_at DESC",
            ARRAY_A
        );

        if (!$allPackages || empty($allPackages)) {
            return [
                'to_delete'       => [],
                'to_keep'         => [],
                'bytes_freed'     => 0,
                'total_evaluated' => 0,
                'policy_applied'  => $policy,
            ];
        }

        // Determine protected package IDs from active jobs (in_progress, queued, preflight, cancel_requested)
        $protectedPackageIds = [];
        $activeJobs = JobManager::getActiveJobs();
        foreach ($activeJobs as $job) {
            if (!empty($job['package_id'])) {
                $protectedPackageIds[$job['package_id']] = true;
            }
            // Check if options contain package_id (e.g. restore jobs)
            if (!empty($job['options'])) {
                $opts = is_array($job['options']) ? $job['options'] : json_decode($job['options'], true);
                if (is_array($opts) && !empty($opts['package_id'])) {
                    $protectedPackageIds[$opts['package_id']] = true;
                }
            }
        }

        $now = time();
        $maxCount = (int) $policy['max_count'];
        $maxAgeDays = (int) $policy['max_age_days'];

        $toDelete = [];
        $toKeep = [];
        $bytesFreed = 0;

        // Group packages into candidates
        $protectedCandidates = [];
        $ageCandidates = [];
        $retainedCandidates = [];

        foreach ($allPackages as $pkg) {
            $pkgId = $pkg['package_id'];
            $createdAt = strtotime($pkg['created_at']);
            $fileSize = isset($pkg['file_size']) ? (float) $pkg['file_size'] : 0.0;

            // Check if protected by active job
            if (isset($protectedPackageIds[$pkgId])) {
                $pkg['protected'] = true;
                $pkg['protect_reason'] = 'active_job';
                $protectedCandidates[] = $pkg;
                continue;
            }

            // Safety protection: Protect backups created in the last 1 hour from age expiration
            $ageSeconds = $now - $createdAt;
            $isVeryRecent = ($ageSeconds < 3600);

            // 1. Age evaluation
            $isAgeExpired = false;
            if ($maxAgeDays > 0 && !$isVeryRecent) {
                if ($ageSeconds > ($maxAgeDays * 86400)) {
                    $isAgeExpired = true;
                }
            }

            if ($isAgeExpired) {
                $pkg['reason'] = 'age_exceeded';
                $ageCandidates[] = $pkg;
            } else {
                $retainedCandidates[] = $pkg;
            }
        }

        // 2. Count evaluation on non-age-expired packages
        $countCandidates = [];
        if ($maxCount > 0 && count($retainedCandidates) > $maxCount) {
            // Packages are already ordered newest to oldest.
            // Split: keep first $maxCount, trim the remaining
            $kept = array_slice($retainedCandidates, 0, $maxCount);
            $excess = array_slice($retainedCandidates, $maxCount);

            foreach ($excess as $pkg) {
                $pkg['reason'] = 'count_exceeded';
                $countCandidates[] = $pkg;
            }
            $retainedCandidates = $kept;
        }

        // Merge protected packages back into retained candidates (they can never be trimmed)
        $retainedCandidates = array_merge($protectedCandidates, $retainedCandidates);

        $toDeleteCandidates = array_merge($ageCandidates, $countCandidates);

        // Safety Guarantee: NEVER delete ALL backups. Always retain at least 1 newest valid backup.
        if (count($retainedCandidates) === 0 && !empty($toDeleteCandidates)) {
            // Pick newest candidate from toDeleteCandidates to retain
            usort($toDeleteCandidates, function ($a, $b) {
                return strcmp($b['created_at'], $a['created_at']);
            });
            $rescued = array_shift($toDeleteCandidates);
            $rescued['protected'] = true;
            $rescued['protect_reason'] = 'minimum_retained_backup';
            unset($rescued['reason']);
            $retainedCandidates[] = $rescued;
        }

        foreach ($toDeleteCandidates as $pkg) {
            $size = isset($pkg['file_size']) ? (int) $pkg['file_size'] : 0;
            $bytesFreed += $size;
            $toDelete[] = [
                'package_id'  => $pkg['package_id'],
                'name'        => $pkg['name'],
                'type'        => isset($pkg['type']) ? $pkg['type'] : 'full',
                'size'        => $size,
                'created_at'  => $pkg['created_at'],
                'reason'      => isset($pkg['reason']) ? $pkg['reason'] : 'policy_exceeded',
            ];
        }

        foreach ($retainedCandidates as $pkg) {
            $toKeep[] = [
                'package_id'     => $pkg['package_id'],
                'name'           => $pkg['name'],
                'type'           => isset($pkg['type']) ? $pkg['type'] : 'full',
                'size'           => isset($pkg['file_size']) ? (int) $pkg['file_size'] : 0,
                'created_at'     => $pkg['created_at'],
                'protected'      => !empty($pkg['protected']),
                'protect_reason' => isset($pkg['protect_reason']) ? $pkg['protect_reason'] : null,
            ];
        }

        return [
            'to_delete'       => $toDelete,
            'to_keep'         => $toKeep,
            'bytes_freed'     => $bytesFreed,
            'total_evaluated' => count($allPackages),
            'policy_applied'  => $policy,
        ];
    }

    /**
     * Execute retention cleanup and delete expired packages in bounded slices.
     *
     * @param string|null $scheduleId Optional schedule ID.
     * @param array|null $customPolicy Optional override policy.
     * @param int $limit Maximum number of packages to delete in this slice (default 20, 0 = unlimited).
     * @return array
     */
    public static function runRetentionCleanup(?string $scheduleId = null, ?array $customPolicy = null, int $limit = 20)
    {
        $preview = self::previewRetentionCleanup($customPolicy, $scheduleId);
        $deleted = [];
        $errors = [];
        $bytesFreed = 0;

        $itemsToDelete = $preview['to_delete'];
        $totalCandidates = count($itemsToDelete);

        // Limit deletion batch per slice to guarantee bounded execution time
        if ($limit > 0 && $totalCandidates > $limit) {
            $itemsToDelete = array_slice($itemsToDelete, 0, $limit);
        }

        foreach ($itemsToDelete as $pkg) {
            $pkgId = $pkg['package_id'];
            $res = PackageManager::deletePackage($pkgId);
            if ($res['success']) {
                $deleted[] = $pkg;
                $bytesFreed += (int) $pkg['size'];
                Logger::info(
                    "Retention cleanup deleted package {$pkgId} ('{$pkg['name']}'). Reason: {$pkg['reason']}.",
                    null,
                    'retention'
                );
            } else {
                $errors[] = [
                    'package_id' => $pkgId,
                    'error'      => $res['error'],
                ];
                Logger::warning(
                    "Retention cleanup could not delete package {$pkgId}: {$res['error']}.",
                    null,
                    'retention'
                );
            }
        }

        $remainingCount = max(0, $totalCandidates - count($deleted));
        $hasMore = $remainingCount > 0 && count($deleted) > 0;

        // Bounded cleanup of expired file logs & DB logs (protecting active jobs)
        $activeJobIds = [];
        if (class_exists(\WBM\Jobs\JobManager::class)) {
            $activeJobs = \WBM\Jobs\JobManager::getActiveJobs();
            foreach ($activeJobs as $aj) {
                if (!empty($aj['job_id'])) {
                    $activeJobIds[] = $aj['job_id'];
                }
            }
        }
        $logPrune = Logger::pruneFileLogs(14, 20, $activeJobIds);
        Logger::prune(14);

        return [
            'success'           => true,
            'deleted_count'     => count($deleted),
            'bytes_freed'       => $bytesFreed,
            'has_more'          => $hasMore,
            'remaining_count'   => $remainingCount,
            'total_candidates'  => $totalCandidates,
            'deleted'           => $deleted,
            'errors'            => $errors,
            'retained_count'    => count($preview['to_keep']),
            'logs_pruned_count' => $logPrune['deleted_count'],
        ];
    }

    /**
     * Post-backup retention evaluation hook.
     *
     * Automatically triggered by JobWorker upon successful backup package completion.
     *
     * @param array $job Completed job record.
     * @return array|null Result of cleanup or null if disabled.
     */
    public static function evaluatePostBackupRetention(array $job)
    {
        $options = isset($job['options']) && is_array($job['options'])
            ? $job['options']
            : (isset($job['options']) ? json_decode($job['options'], true) : []);

        $scheduleId = isset($options['schedule_id']) ? $options['schedule_id'] : null;

        // Check if retention policy has any active rule (max_count > 0 or max_age_days > 0)
        $policy = self::getPolicy();
        if ($scheduleId) {
            $sched = ScheduleManager::getSchedule($scheduleId);
            if ($sched) {
                if (isset($sched['retention_count']) && $sched['retention_count'] !== null) {
                    $policy['max_count'] = (int) $sched['retention_count'];
                }
                if (isset($sched['retention_days']) && $sched['retention_days'] !== null) {
                    $policy['max_age_days'] = (int) $sched['retention_days'];
                }
            }
        }

        if (empty($policy['max_count']) && empty($policy['max_age_days'])) {
            // Retention disabled
            return null;
        }

        Logger::info("Evaluating post-backup retention for job {$job['job_id']} (Schedule: " . ($scheduleId ?: 'global') . ").", $job['job_id'], 'retention');

        return self::runRetentionCleanup($scheduleId, $policy);
    }
}
