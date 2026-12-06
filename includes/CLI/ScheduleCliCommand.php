<?php

namespace WBM\CLI;

use WP_CLI;
use WP_CLI\Utils;
use WBM\Scheduling\ScheduleManager;

defined('ABSPATH') || exit;

/**
 * WP-CLI command suite for backup schedules: wp wbm schedule <subcommand>
 */
class ScheduleCliCommand
{
    /**
     * List automated backup schedules.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : Output format (table, json, yaml). Default: table.
     *
     * ## EXAMPLES
     *
     *     wp wbm schedule list
     *     wp wbm schedule list --format=json
     *
     * @subcommand list
     */
    public function list_($args = [], $assocArgs = [])
    {
        $format = $assocArgs['format'] ?? 'table';
        $schedules = ScheduleManager::getSchedules();

        if (empty($schedules)) {
            if ($format === 'json') {
                WP_CLI::line('[]');
            } else {
                WP_CLI::log('No backup schedules configured.');
            }
            return;
        }

        $rows = [];
        foreach ($schedules as $sched) {
            $nextRun = 'N/A';
            if (!empty($sched['next_run_at'])) {
                $nextRun = is_numeric($sched['next_run_at']) ? gmdate('Y-m-d H:i:s', (int) $sched['next_run_at']) . ' UTC' : $sched['next_run_at'];
            }
            $rows[] = [
                'id'          => $sched['id'],
                'name'        => $sched['name'],
                'frequency'   => ucfirst($sched['frequency']),
                'time'        => $sched['time'],
                'enabled'     => !empty($sched['enabled']) ? 'YES' : 'NO',
                'next_run'    => $nextRun,
                'last_status' => strtoupper($sched['last_status'] ?? 'PENDING'),
            ];
        }

        Utils\format_items($format, $rows, ['id', 'name', 'frequency', 'time', 'enabled', 'next_run', 'last_status']);
    }

    /**
     * Trigger immediate execution of a backup schedule.
     *
     * ## OPTIONS
     *
     * <schedule-id>
     * : Schedule identifier (e.g. sched_...).
     *
     * ## EXAMPLES
     *
     *     wp wbm schedule run sched_12345678
     *
     * @subcommand run
     */
    public function run($args = [], $assocArgs = [])
    {
        $scheduleId = $args[0] ?? '';
        if (empty($scheduleId)) {
            WP_CLI::error('Please provide a schedule ID.');
        }

        $schedule = ScheduleManager::getSchedule($scheduleId);
        if (!$schedule) {
            WP_CLI::error(sprintf('Schedule not found: %s', $scheduleId));
        }

        WP_CLI::line(sprintf('Triggering schedule "%s" (%s)...', $schedule['name'], $scheduleId));
        $res = ScheduleManager::handleScheduledBackup($scheduleId);

        if ($res) {
            $updated = ScheduleManager::getSchedule($scheduleId);
            WP_CLI::success(sprintf('Scheduled backup dispatched! Job ID: %s', $updated['last_job_id'] ?? 'unknown'));
        } else {
            WP_CLI::warning('Schedule execution was deferred or lock was busy. Check active jobs.');
        }
    }
}
