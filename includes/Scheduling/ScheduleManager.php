<?php

namespace WBM\Scheduling;

use WBM\Core\Logger;
use WBM\Jobs\JobManager;
use WBM\Jobs\BackgroundRunner;

defined('ABSPATH') || exit;

/**
 * Backup Schedule Manager.
 *
 * Coordinates automated recurring backup schedules, schedule validation,
 * next-run timestamp calculation across timezones, and WP-Cron synchronization.
 */
class ScheduleManager
{
    const OPTION_SCHEDULES = 'wbm_schedules';
    const CRON_HOOK        = 'wbm_scheduled_backup';

    /**
     * Initialize cron hooks and listeners.
     */
    public static function init()
    {
        add_action(self::CRON_HOOK, [self::class, 'handleScheduledBackup'], 10, 1);

        // Reconcile cron events on request init
        self::reconcileCronEvents();
    }

    /**
     * Get all configured schedules.
     *
     * @return array
     */
    public static function getSchedules()
    {
        $schedules = get_option(self::OPTION_SCHEDULES, []);
        if (!is_array($schedules)) {
            $schedules = [];
        }

        // Return indexed array sorted by created_at DESC
        $list = array_values($schedules);
        usort($list, function ($a, $b) {
            return strcmp(isset($b['created_at']) ? $b['created_at'] : '', isset($a['created_at']) ? $a['created_at'] : '');
        });

        return $list;
    }

    /**
     * Get a single schedule by ID.
     *
     * @param string $scheduleId
     * @return array|null
     */
    public static function getSchedule($scheduleId)
    {
        $schedules = get_option(self::OPTION_SCHEDULES, []);
        if (!is_array($schedules) || !isset($schedules[$scheduleId])) {
            return null;
        }

        return $schedules[$scheduleId];
    }

    /**
     * Create a new backup schedule.
     *
     * @param array $data
     * @return array|\WP_Error
     */
    public static function createSchedule(array $data)
    {
        $validation = self::validateScheduleData($data);
        if (is_wp_error($validation)) {
            return $validation;
        }

        $scheduleId = 'sched_' . bin2hex(random_bytes(8));
        $now = gmdate('Y-m-d H:i:s');

        $schedule = [
            'id'              => $scheduleId,
            'name'            => sanitize_text_field($data['name']),
            'type'            => $data['type'],
            'frequency'       => $data['frequency'],
            'time'            => $data['time'],
            'day_of_week'     => isset($data['day_of_week']) ? (int) $data['day_of_week'] : 0,
            'day_of_month'    => isset($data['day_of_month']) ? (int) $data['day_of_month'] : 1,
            'enabled'         => isset($data['enabled']) ? (bool) $data['enabled'] : true,
            'retention_count' => isset($data['retention_count']) && $data['retention_count'] !== '' && $data['retention_count'] !== null ? max(0, (int) $data['retention_count']) : null,
            'retention_days'  => isset($data['retention_days']) && $data['retention_days'] !== '' && $data['retention_days'] !== null ? max(0, (int) $data['retention_days']) : null,
            'created_at'      => $now,
            'updated_at'      => $now,
            'last_run_at'     => null,
            'last_job_id'     => null,
            'last_status'     => 'pending',
            'next_run_at'     => null,
        ];

        // Calculate next execution time
        $nextRunTimestamp = self::calculateNextRun($schedule);
        $schedule['next_run_at'] = gmdate('Y-m-d H:i:s', $nextRunTimestamp);

        // Save
        $schedules = get_option(self::OPTION_SCHEDULES, []);
        if (!is_array($schedules)) {
            $schedules = [];
        }
        $schedules[$scheduleId] = $schedule;
        update_option(self::OPTION_SCHEDULES, $schedules, false);

        // Schedule cron event if enabled
        if ($schedule['enabled']) {
            wp_schedule_single_event($nextRunTimestamp, self::CRON_HOOK, [$scheduleId]);
        }

        Logger::info("Backup schedule '{$schedule['name']}' ({$scheduleId}) created. Frequency: {$schedule['frequency']}, Next run: {$schedule['next_run_at']}", null, 'scheduling');

        return $schedule;
    }

    /**
     * Update an existing backup schedule.
     *
     * @param string $scheduleId
     * @param array $data
     * @return array|\WP_Error
     */
    public static function updateSchedule($scheduleId, array $data)
    {
        $existing = self::getSchedule($scheduleId);
        if (!$existing) {
            return new \WP_Error('schedule_not_found', __('Schedule not found.', 'wp-backup-migrator'), ['status' => 404]);
        }

        $merged = array_merge($existing, $data);
        $validation = self::validateScheduleData($merged);
        if (is_wp_error($validation)) {
            return $validation;
        }

        $existing['name']            = sanitize_text_field($merged['name']);
        $existing['type']            = $merged['type'];
        $existing['frequency']       = $merged['frequency'];
        $existing['time']            = $merged['time'];
        $existing['day_of_week']     = isset($merged['day_of_week']) ? (int) $merged['day_of_week'] : 0;
        $existing['day_of_month']    = isset($merged['day_of_month']) ? (int) $merged['day_of_month'] : 1;
        $existing['enabled']         = isset($merged['enabled']) ? (bool) $merged['enabled'] : $existing['enabled'];
        $existing['retention_count'] = isset($merged['retention_count']) && $merged['retention_count'] !== '' && $merged['retention_count'] !== null ? max(0, (int) $merged['retention_count']) : null;
        $existing['retention_days']  = isset($merged['retention_days']) && $merged['retention_days'] !== '' && $merged['retention_days'] !== null ? max(0, (int) $merged['retention_days']) : null;
        $existing['updated_at']      = gmdate('Y-m-d H:i:s');

        // Recalculate next run
        $nextRunTimestamp = self::calculateNextRun($existing);
        $existing['next_run_at'] = gmdate('Y-m-d H:i:s', $nextRunTimestamp);

        // Update persistence
        $schedules = get_option(self::OPTION_SCHEDULES, []);
        $schedules[$scheduleId] = $existing;
        update_option(self::OPTION_SCHEDULES, $schedules, false);

        // Update WP-Cron event
        wp_clear_scheduled_hook(self::CRON_HOOK, [$scheduleId]);
        if ($existing['enabled']) {
            wp_schedule_single_event($nextRunTimestamp, self::CRON_HOOK, [$scheduleId]);
        }

        Logger::info("Backup schedule '{$existing['name']}' ({$scheduleId}) updated. Next run: {$existing['next_run_at']}", null, 'scheduling');

        return $existing;
    }

    /**
     * Delete a backup schedule.
     *
     * @param string $scheduleId
     * @return bool
     */
    public static function deleteSchedule($scheduleId)
    {
        $schedules = get_option(self::OPTION_SCHEDULES, []);
        if (!is_array($schedules) || !isset($schedules[$scheduleId])) {
            return false;
        }

        $name = isset($schedules[$scheduleId]['name']) ? $schedules[$scheduleId]['name'] : $scheduleId;
        unset($schedules[$scheduleId]);
        update_option(self::OPTION_SCHEDULES, $schedules, false);

        // Clear any scheduled WP-Cron event
        wp_clear_scheduled_hook(self::CRON_HOOK, [$scheduleId]);

        Logger::info("Backup schedule '{$name}' ({$scheduleId}) deleted.", null, 'scheduling');

        return true;
    }

    /**
     * Toggle a backup schedule between enabled and disabled.
     *
     * @param string $scheduleId
     * @return array|\WP_Error
     */
    public static function toggleSchedule($scheduleId)
    {
        $schedule = self::getSchedule($scheduleId);
        if (!$schedule) {
            return new \WP_Error('schedule_not_found', __('Schedule not found.', 'wp-backup-migrator'), ['status' => 404]);
        }

        $schedule['enabled'] = !$schedule['enabled'];
        $schedule['updated_at'] = gmdate('Y-m-d H:i:s');

        wp_clear_scheduled_hook(self::CRON_HOOK, [$scheduleId]);

        if ($schedule['enabled']) {
            $nextRunTimestamp = self::calculateNextRun($schedule);
            $schedule['next_run_at'] = gmdate('Y-m-d H:i:s', $nextRunTimestamp);
            wp_schedule_single_event($nextRunTimestamp, self::CRON_HOOK, [$scheduleId]);
        }

        $schedules = get_option(self::OPTION_SCHEDULES, []);
        $schedules[$scheduleId] = $schedule;
        update_option(self::OPTION_SCHEDULES, $schedules, false);

        $state = $schedule['enabled'] ? 'enabled' : 'disabled';
        Logger::info("Backup schedule '{$schedule['name']}' ({$scheduleId}) {$state}.", null, 'scheduling');

        return $schedule;
    }

    /**
     * Calculate next run timestamp in UTC Unix seconds for a schedule.
     *
     * @param array $schedule
     * @param int|null $fromTimestamp Reference timestamp in UTC (defaults to current time).
     * @param \DateTimeZone|null $timezone Optional explicit timezone (defaults to site wp_timezone()).
     * @return int UTC timestamp
     */
    public static function calculateNextRun(array $schedule, $fromTimestamp = null, $timezone = null)
    {
        if ($timezone instanceof \DateTimeZone) {
            $tz = $timezone;
        } elseif (isset($schedule['timezone']) && !empty($schedule['timezone'])) {
            $tz = is_string($schedule['timezone']) ? new \DateTimeZone($schedule['timezone']) : $schedule['timezone'];
        } elseif (function_exists('wp_timezone')) {
            $tz = wp_timezone();
        } else {
            $tz = new \DateTimeZone('UTC');
        }

        $now = new \DateTime('now', $tz);
        if ($fromTimestamp !== null) {
            $now->setTimestamp($fromTimestamp);
        }

        $timeStr = isset($schedule['time']) ? $schedule['time'] : '00:00';
        $parts = explode(':', $timeStr);
        $targetHour = isset($parts[0]) ? (int) $parts[0] : 0;
        $targetMinute = isset($parts[1]) ? (int) $parts[1] : 0;

        $frequency = isset($schedule['frequency']) ? $schedule['frequency'] : 'daily';

        if ($frequency === 'daily') {
            $target = clone $now;
            $target->setTime($targetHour, $targetMinute, 0);
            if ($target <= $now) {
                $target->modify('+1 day');
            }
        } elseif ($frequency === 'weekly') {
            $dayOfWeek = isset($schedule['day_of_week']) ? (int) $schedule['day_of_week'] : 0;
            $currentDow = (int) $now->format('w');
            $daysAhead = ($dayOfWeek - $currentDow + 7) % 7;

            $target = clone $now;
            $target->setTime($targetHour, $targetMinute, 0);

            if ($daysAhead === 0) {
                if ($target <= $now) {
                    $daysAhead = 7;
                }
            }

            if ($daysAhead > 0) {
                $target->modify("+{$daysAhead} days");
            }
        } elseif ($frequency === 'monthly') {
            $dayOfMonth = isset($schedule['day_of_month']) ? (int) $schedule['day_of_month'] : 1;
            $year = (int) $now->format('Y');
            $month = (int) $now->format('n');

            $maxDaysCurrent = (int) (new \DateTime("{$year}-{$month}-01", $tz))->format('t');
            $effectiveDay = min($dayOfMonth, $maxDaysCurrent);

            $target = new \DateTime(sprintf('%04d-%02d-%02d %02d:%02d:00', $year, $month, $effectiveDay, $targetHour, $targetMinute), $tz);

            if ($target <= $now) {
                $month++;
                if ($month > 12) {
                    $month = 1;
                    $year++;
                }
                $maxDaysNext = (int) (new \DateTime("{$year}-{$month}-01", $tz))->format('t');
                $effectiveDay = min($dayOfMonth, $maxDaysNext);
                $target = new \DateTime(sprintf('%04d-%02d-%02d %02d:%02d:00', $year, $month, $effectiveDay, $targetHour, $targetMinute), $tz);
            }
        } else {
            // Default fallback
            $target = clone $now;
            $target->modify('+1 day');
        }

        return $target->getTimestamp();
    }

    /**
     * WP-Cron action handler for scheduled backup execution.
     *
     * @param string $scheduleId
     * @return string|false Job ID on success, false on failure or deferral
     */
    public static function handleScheduledBackup($scheduleId)
    {
        if (empty($scheduleId)) {
            return false;
        }

        $schedule = self::getSchedule($scheduleId);
        if (!$schedule || empty($schedule['enabled'])) {
            return false;
        }

        // Acquire non-blocking lock to prevent duplicate concurrent invocations of this schedule
        $dispatchLock = new \WBM\Jobs\JobLock('sched_dispatch_' . $scheduleId);
        if (!$dispatchLock->acquire(0)) {
            Logger::warning("Scheduled backup '{$schedule['name']}' ({$scheduleId}) execution collided with another concurrent runner; skipping duplicate.", null, 'scheduling');
            return false;
        }

        try {
            // Clean up any stale abandoned jobs first
            JobManager::checkStaleJobs();

            // Check if an active backup or restore job is already running
            $activeJobs = JobManager::getActiveJobs();
            if (!empty($activeJobs)) {
                $runningId = $activeJobs[0]['job_id'];
                Logger::warning("Scheduled backup '{$schedule['name']}' ({$scheduleId}) deferred: job {$runningId} is currently active.", null, 'scheduling');

                // Reschedule check in 5 minutes
                wp_schedule_single_event(time() + 300, self::CRON_HOOK, [$scheduleId]);
                return false;
            }

            // Create backup job
            $jobName = sprintf(__('Scheduled: %s', 'wp-backup-migrator'), $schedule['name']);
            $jobOptions = [
                'schedule_id'     => $scheduleId,
                'retention_count' => isset($schedule['retention_count']) ? $schedule['retention_count'] : null,
                'retention_days'  => isset($schedule['retention_days']) ? $schedule['retention_days'] : null,
            ];

            $jobId = JobManager::createJob($jobName, $schedule['type'], $jobOptions);
            if (!$jobId) {
                Logger::error("Failed to create backup job for schedule {$scheduleId}.", null, 'scheduling');
                return false;
            }

            // Update schedule tracking
            $schedule['last_run_at'] = gmdate('Y-m-d H:i:s');
            $schedule['last_job_id'] = $jobId;
            $schedule['last_status'] = 'dispatched';

            // Calculate and schedule next occurrence
            $nextRunTimestamp = self::calculateNextRun($schedule);
            $schedule['next_run_at'] = gmdate('Y-m-d H:i:s', $nextRunTimestamp);

            $schedules = get_option(self::OPTION_SCHEDULES, []);
            $schedules[$scheduleId] = $schedule;
            update_option(self::OPTION_SCHEDULES, $schedules, false);

            wp_schedule_single_event($nextRunTimestamp, self::CRON_HOOK, [$scheduleId]);

            Logger::info("Scheduled backup '{$schedule['name']}' triggered job {$jobId}. Next run: {$schedule['next_run_at']}", $jobId, 'scheduling');

            // Dispatch background worker
            BackgroundRunner::dispatch($jobId);

            // Send scheduled backup start email notification if configured
            if (class_exists('WBM\\Core\\Notifier')) {
                \WBM\Core\Notifier::notifyScheduledBackupStarted($schedule, $jobId);
            }

            return $jobId;
        } finally {
            $dispatchLock->release();
        }
    }

    /**
     * Reconcile WP-Cron events against active schedules.
     *
     * Ensures all enabled schedules have an upcoming WP-Cron event registered,
     * corrects missed or past-due events, and clears orphaned hooks for disabled schedules.
     */
    public static function reconcileCronEvents()
    {
        $schedules = get_option(self::OPTION_SCHEDULES, []);
        if (!is_array($schedules) || empty($schedules)) {
            return;
        }

        $now = time();
        $updated = false;

        foreach ($schedules as $id => &$schedule) {
            $isScheduled = wp_next_scheduled(self::CRON_HOOK, [$id]);

            if (empty($schedule['enabled'])) {
                if ($isScheduled) {
                    wp_clear_scheduled_hook(self::CRON_HOOK, [$id]);
                }
                continue;
            }

            // If enabled, check if event is scheduled or past-due
            if (!$isScheduled || $isScheduled < ($now - 600)) {
                if ($isScheduled) {
                    wp_clear_scheduled_hook(self::CRON_HOOK, [$id]);
                }

                $nextRunTimestamp = self::calculateNextRun($schedule);
                $schedule['next_run_at'] = gmdate('Y-m-d H:i:s', $nextRunTimestamp);
                wp_schedule_single_event($nextRunTimestamp, self::CRON_HOOK, [$id]);
                $updated = true;
            }
        }
        unset($schedule);

        if ($updated) {
            update_option(self::OPTION_SCHEDULES, $schedules, false);
        }
    }

    /**
     * Validate schedule data payload.
     *
     * @param array $data
     * @return true|\WP_Error
     */
    public static function validateScheduleData(array $data)
    {
        $name = isset($data['name']) ? trim((string) $data['name']) : '';
        if ($name === '') {
            return new \WP_Error('invalid_name', __('Schedule name is required.', 'wp-backup-migrator'), ['status' => 400]);
        }

        if (mb_strlen($name) > 100) {
            return new \WP_Error('invalid_name_length', __('Schedule name must not exceed 100 characters.', 'wp-backup-migrator'), ['status' => 400]);
        }

        $type = isset($data['type']) ? $data['type'] : 'full';
        if (!in_array($type, ['full', 'files', 'database'], true)) {
            return new \WP_Error('invalid_type', __('Invalid backup type. Allowed types: full, files, database.', 'wp-backup-migrator'), ['status' => 400]);
        }

        $frequency = isset($data['frequency']) ? $data['frequency'] : 'daily';
        if (!in_array($frequency, ['daily', 'weekly', 'monthly'], true)) {
            return new \WP_Error('invalid_frequency', __('Invalid frequency. Allowed: daily, weekly, monthly.', 'wp-backup-migrator'), ['status' => 400]);
        }

        $time = isset($data['time']) ? trim((string) $data['time']) : '';
        if (!preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $time)) {
            return new \WP_Error('invalid_time', __('Time must be in 24-hour HH:MM format (00:00 - 23:59).', 'wp-backup-migrator'), ['status' => 400]);
        }

        if ($frequency === 'weekly') {
            $dow = isset($data['day_of_week']) ? (int) $data['day_of_week'] : -1;
            if ($dow < 0 || $dow > 6) {
                return new \WP_Error('invalid_day_of_week', __('Day of week must be between 0 (Sunday) and 6 (Saturday).', 'wp-backup-migrator'), ['status' => 400]);
            }
        }

        if ($frequency === 'monthly') {
            $dom = isset($data['day_of_month']) ? (int) $data['day_of_month'] : 0;
            if ($dom < 1 || $dom > 31) {
                return new \WP_Error('invalid_day_of_month', __('Day of month must be between 1 and 31.', 'wp-backup-migrator'), ['status' => 400]);
            }
        }

        if (isset($data['retention_count']) && $data['retention_count'] !== '' && $data['retention_count'] !== null) {
            $rc = (int) $data['retention_count'];
            if ($rc < 0) {
                return new \WP_Error('invalid_retention_count', __('Retention count must be a non-negative integer.', 'wp-backup-migrator'), ['status' => 400]);
            }
        }

        if (isset($data['retention_days']) && $data['retention_days'] !== '' && $data['retention_days'] !== null) {
            $rd = (int) $data['retention_days'];
            if ($rd < 0) {
                return new \WP_Error('invalid_retention_days', __('Retention days must be a non-negative integer.', 'wp-backup-migrator'), ['status' => 400]);
            }
        }

        return true;
    }
}
