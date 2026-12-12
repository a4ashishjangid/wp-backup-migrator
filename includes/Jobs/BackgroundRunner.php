<?php

namespace WBM\Jobs;

use WBM\Core\Logger;
use WBM\Core\Settings;

defined('ABSPATH') || exit;

/**
 * Background worker dispatcher and WP-Cron integration.
 *
 * Implements ADR-008 dual-mode background worker execution:
 * 1. Interactive browser polling via REST API
 * 2. Unattended background single-event WP-Cron dispatcher
 */
class BackgroundRunner
{
    const CRON_WORKER_HOOK   = 'wbm_worker_tick';
    const CRON_STALE_HOOK    = 'wbm_check_stale_jobs';
    const CRON_SCHEDULE_HOOK = 'wbm_scheduled_backup';

    /**
     * Initialize cron hooks and listeners.
     */
    public static function init()
    {
        add_action(self::CRON_WORKER_HOOK, [self::class, 'handleWorkerTick'], 10, 1);
        add_action(self::CRON_STALE_HOOK, [self::class, 'handleStaleCheck']);
        add_filter('cron_request', [self::class, 'filterCronRequest'], 10, 1);

        // Register recurring schedule for stale check if not already scheduled
        if (!wp_next_scheduled(self::CRON_STALE_HOOK)) {
            wp_schedule_event(time(), 'hourly', self::CRON_STALE_HOOK);
        }
    }

    /**
     * Schedule an immediate background worker tick for a job.
     *
     * @param string $jobId
     * @return bool
     */
    public static function dispatch($jobId)
    {
        $job = JobManager::getRawJob($jobId);
        if (!$job || in_array($job['status'], ['completed', 'failed', 'cancelled'], true)) {
            return false;
        }

        // Flush cron/options cache so persistent object caches see authoritative schedule state
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete('cron', 'options');
        }

        // Check if a tick event is already scheduled for this job
        $existing = wp_next_scheduled(self::CRON_WORKER_HOOK, [$jobId]);
        if (!$existing) {
            $scheduled = wp_schedule_single_event(time(), self::CRON_WORKER_HOOK, [$jobId], true);
            if ($scheduled === false || (function_exists('is_wp_error') && is_wp_error($scheduled))) {
                $errMsg = (function_exists('is_wp_error') && is_wp_error($scheduled))
                    ? $scheduled->get_error_message()
                    : 'wp_schedule_single_event returned false';
                Logger::error("Failed to schedule worker tick for job {$jobId}: {$errMsg}", $jobId);
                $existingWarnings = !empty($job['warnings']) ? json_decode((string) $job['warnings'], true) : [];
                if (!is_array($existingWarnings)) {
                    $existingWarnings = [];
                }
                $warnText = "WP-Cron scheduling failed: {$errMsg}";
                if (!in_array($warnText, $existingWarnings, true)) {
                    $existingWarnings[] = $warnText;
                }
                JobManager::updateJob($jobId, [
                    'error_code'    => 'cron_schedule_failed',
                    'error_message' => $warnText,
                    'warnings'      => $existingWarnings,
                ]);
                return false;
            }
        }

        // Spawn WP-Cron non-blocking loopback request if possible
        self::spawnCron();

        return true;
    }

    /**
     * Handle single-event worker tick from WP-Cron.
     *
     * @param string $jobId
     */
    public static function handleWorkerTick($jobId)
    {
        if (empty($jobId)) {
            return;
        }

        $job = JobManager::getRawJob($jobId);
        if (!$job || in_array($job['status'], ['completed', 'failed', 'cancelled'], true)) {
            if (function_exists('wp_cache_delete')) {
                wp_cache_delete('alloptions', 'options');
                wp_cache_delete('cron', 'options');
            }
            wp_clear_scheduled_hook(self::CRON_WORKER_HOOK, [$jobId]);
            return;
        }

        $worker = new JobWorker();
        $res = $worker->executeSlice($jobId);

        if (function_exists('wp_cache_delete')) {
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete('cron', 'options');
        }

        // If job is still in progress, re-schedule the next tick without creating duplicates
        $updatedJob = JobManager::getRawJob($jobId);
        if ($updatedJob && in_array($updatedJob['status'], ['queued', 'in_progress', 'cancel_requested'], true)) {
            $stageState = !empty($updatedJob['stage_state']) ? json_decode($updatedJob['stage_state'], true) : [];
            $nextRun = (is_array($stageState) && !empty($stageState['next_retry_at']))
                ? max(time(), (int) $stageState['next_retry_at'])
                : time();

            if (!wp_next_scheduled(self::CRON_WORKER_HOOK, [$jobId])) {
                $scheduled = wp_schedule_single_event($nextRun, self::CRON_WORKER_HOOK, [$jobId], true);
                if ($scheduled === false || (function_exists('is_wp_error') && is_wp_error($scheduled))) {
                    $errMsg = (function_exists('is_wp_error') && is_wp_error($scheduled))
                        ? $scheduled->get_error_message()
                        : 'wp_schedule_single_event returned false';
                    Logger::error("Failed to re-schedule worker tick for job {$jobId}: {$errMsg}", $jobId);
                    return;
                }
            }
            if ($nextRun <= time()) {
                self::spawnCron();
            }
        } else {
            wp_clear_scheduled_hook(self::CRON_WORKER_HOOK, [$jobId]);
        }
    }

    /**
     * Handle periodic stale job detection.
     */
    public static function handleStaleCheck()
    {
        JobManager::checkStaleJobs();
    }

    /**
     * Ensure the worker tick event is scheduled and survives wp_options restoration.
     *
     * Flushes options memory cache, checks if CRON_WORKER_HOOK is present in
     * the active cron registry, and reschedules if missing.
     *
     * @param string $jobId
     * @return bool
     */
    public static function ensureWorkerScheduled($jobId)
    {
        if (empty($jobId)) {
            return false;
        }

        // Flush in-memory options cache so freshly restored options are loaded
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete('cron', 'options');
        }

        // If job is already terminated, ensure no ticks are lingering and return
        $job = JobManager::getRawJob($jobId);
        if ($job && in_array($job['status'], ['completed', 'failed', 'cancelled'], true)) {
            wp_clear_scheduled_hook(self::CRON_WORKER_HOOK, [$jobId]);
            return false;
        }

        // Re-check scheduled worker tick
        $existing = wp_next_scheduled(self::CRON_WORKER_HOOK, [$jobId]);
        if (!$existing) {
            $scheduled = wp_schedule_single_event(time(), self::CRON_WORKER_HOOK, [$jobId], true);
            if ($scheduled === false || (function_exists('is_wp_error') && is_wp_error($scheduled))) {
                return false;
            }
        }

        // Also ensure stale checker is present
        if (!wp_next_scheduled(self::CRON_STALE_HOOK)) {
            wp_schedule_event(time(), 'hourly', self::CRON_STALE_HOOK);
        }

        return true;
    }

    /**
     * Inject configured HTTP Basic Auth credentials into same-site WP-Cron loopback requests.
     *
     * @param array $cronRequest
     * @return array
     */
    public static function filterCronRequest($cronRequest)
    {
        if (!is_array($cronRequest) || empty($cronRequest['url'])) {
            return $cronRequest;
        }

        $creds = Settings::getHttpAuthCredentials();
        if ($creds['username'] === '' || $creds['password'] === '') {
            return $cronRequest;
        }

        $reqHost = strtolower((string) parse_url($cronRequest['url'], PHP_URL_HOST));
        $siteHost = strtolower((string) parse_url(site_url(), PHP_URL_HOST));
        $homeHost = strtolower((string) parse_url(home_url(), PHP_URL_HOST));

        if ($reqHost === '' || ($reqHost !== $siteHost && $reqHost !== $homeHost)) {
            return $cronRequest;
        }

        if (!isset($cronRequest['args']) || !is_array($cronRequest['args'])) {
            $cronRequest['args'] = [];
        }
        if (!isset($cronRequest['args']['headers']) || !is_array($cronRequest['args']['headers'])) {
            $cronRequest['args']['headers'] = [];
        }

        if (empty($cronRequest['args']['headers']['Authorization'])) {
            $cronRequest['args']['headers']['Authorization'] = 'Basic ' . base64_encode($creds['username'] . ':' . $creds['password']);
        }

        return $cronRequest;
    }

    /**
     * Non-blocking trigger of wp-cron.php.
     */
    private static function spawnCron()
    {
        if (defined('DOING_CRON') && DOING_CRON && function_exists('delete_transient')) {
            // Clear doing_cron lock so the next slice can chain immediately without waiting 60s
            delete_transient('doing_cron');
        }
        if (function_exists('spawn_cron')) {
            spawn_cron();
        }
    }
}
