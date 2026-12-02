<?php

namespace WBM\Core;

defined('ABSPATH') || exit;

/**
 * Plugin deactivation lifecycle handler.
 */
class Deactivator
{
    /**
     * Execute clean deactivation actions.
     *
     * Deactivation strictly preserves:
     * - User configuration and settings.
     * - Existing backups and files.
     * - Custom database tables (when added in Batch 5).
     *
     * @return void
     */
    public static function deactivate()
    {
        // Clear active background worker tick from WP-Cron
        wp_clear_scheduled_hook('wbm_process_job_worker');

        // Clear active backup schedules from WP-Cron
        if (class_exists('WBM\\Scheduling\\ScheduleManager')) {
            $schedules = \WBM\Scheduling\ScheduleManager::getSchedules();
            if (is_array($schedules)) {
                foreach ($schedules as $sched) {
                    if (!empty($sched['id'])) {
                        wp_clear_scheduled_hook(\WBM\Scheduling\ScheduleManager::CRON_HOOK, [$sched['id']]);
                    }
                }
            }
        }
    }
}
