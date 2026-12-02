<?php

namespace WBM\Restore;

use ZipArchive;
use WBM\Core\Logger;
use WBM\Jobs\JobManager;
use WBM\Storage\PackageManager;

defined('ABSPATH') || exit;

/**
 * Coordination engine for restore jobs.
 *
 * Coordinates execution across preflight, database import, file extraction,
 * file synchronization, and post-restore cleanup within time-bounded slices.
 */
class RestoreEngine
{
    /**
     * Execute a time-bounded slice for a restore job.
     *
     * @param array $job           Raw job record from database.
     * @param float $budgetSeconds Execution time budget in seconds.
     * @return array Updated job state formatted for response.
     */
    public static function executeSlice(array &$job, $budgetSeconds = 15.0)
    {
        $jobId = $job['job_id'];
        $options = !empty($job['options']) ? json_decode($job['options'], true) : [];
        $counters = !empty($job['progress_counters']) ? json_decode($job['progress_counters'], true) : [];
        $stageState = !empty($job['stage_state']) ? json_decode($job['stage_state'], true) : [];
        $warnings = !empty($job['warnings']) ? json_decode($job['warnings'], true) : [];

        $packageId = $job['package_id'] ?? ($options['package_id'] ?? null);
        $restoreMode = $options['mode'] ?? 'full';
        $destinationRoot = $options['root_path'] ?? ABSPATH;

        $startTime = microtime(true);

        while ((microtime(true) - $startTime) < $budgetSeconds) {
            $stage = $job['stage'];

            // 1. Stage: Preflight
            if ($stage === 'preflight' || $stage === 'queued') {
                $preflight = RestorePreflight::validatePackage($packageId, $restoreMode);

                if (!$preflight['valid']) {
                    $job['status'] = 'failed';
                    $job['stage'] = 'preflight';
                    $job['error_message'] = implode('; ', $preflight['errors']);
                    $job['error_code'] = 'RESTORE_PREFLIGHT_FAILED';
                    Logger::error("Restore preflight failed for job {$jobId}: " . $job['error_message'], $jobId, 'preflight');
                    FileRestorer::cleanupStaging($jobId);
                    break;
                }

                $job['stage'] = 'in_progress';
                $package = PackageManager::getRawPackage($packageId);
                $zipPath = $package['file_path'];

                $stageState['zip_path'] = $zipPath;
                $stageState['manifest'] = $preflight['manifest'];
                $stageState['summary'] = $preflight['summary'];

                // If restore includes database, extract database.sql to staging first
                if ($restoreMode === 'full' || $restoreMode === 'database') {
                    $stagingDir = FileRestorer::getStagingDirectory($jobId);
                    $sqlStagedPath = $stagingDir . '/database.sql';

                    $zip = new ZipArchive();
                    if ($zip->open($zipPath, ZipArchive::RDONLY) === true) {
                        $sqlStream = $zip->getStream('database.sql');
                        if ($sqlStream) {
                            $outFp = @fopen($sqlStagedPath, 'wb');
                            if ($outFp) {
                                stream_copy_to_stream($sqlStream, $outFp);
                                fclose($outFp);
                            }
                            fclose($sqlStream);
                        }
                        $zip->close();
                    }

                    if (!file_exists($sqlStagedPath)) {
                        $job['status'] = 'failed';
                        $job['stage'] = 'preflight';
                        $job['error_message'] = 'Failed to extract database.sql from backup package.';
                        $job['error_code'] = 'SQL_EXTRACTION_FAILED';
                        Logger::error($job['error_message'], $jobId, 'preflight');
                        FileRestorer::cleanupStaging($jobId);
                        break;
                    }

                    $stageState['sql_path'] = $sqlStagedPath;
                    $job['stage'] = 'database_import';
                    $job['progress_percent'] = 10.0;
                    Logger::info("Restore preflight passed. Starting database import.", $jobId, 'database_import');
                } else {
                    $job['stage'] = 'file_extraction';
                    $job['progress_percent'] = 10.0;
                    Logger::info("Restore preflight passed. Starting file extraction.", $jobId, 'file_extraction');
                }

                continue;
            }

            // 2. Stage: Database Import
            if ($stage === 'database_import') {
                $sqlPath = $stageState['sql_path'] ?? null;
                $sqlCursor = $stageState['sql_cursor'] ?? [];
                $remaining = $budgetSeconds - (microtime(true) - $startTime);

                $importResult = SqlImporter::executeSlice($sqlPath, $sqlCursor, max(3.0, $remaining), $jobId);

                $stageState['sql_cursor'] = $importResult['cursor'];
                $counters['statements_executed'] = $importResult['cursor']['statements'];
                $counters['tables_imported'] = count($importResult['cursor']['tables_imported']);

                if (!$importResult['success']) {
                    $job['status'] = 'failed';
                    $job['error_message'] = sprintf(
                        __('Database restore failed: %s. The database is in a partially restored state; automatic database rollback is not supported in MySQL.', 'wp-backup-migrator'),
                        $importResult['error']
                    );
                    $job['error_code'] = 'DATABASE_RESTORE_PARTIAL_FAILURE';
                    $stageState['partial_database'] = true;
                    Logger::error($job['error_message'], $jobId, 'database_import');
                    FileRestorer::cleanupStaging($jobId);
                    break;
                }

                // Ensure WP-Cron scheduling and cache continuity survive potential wp_options restore
                \WBM\Jobs\BackgroundRunner::ensureWorkerScheduled($jobId);

                if ($importResult['done']) {
                    Logger::info("Database import completed ({$counters['statements_executed']} statements executed).", $jobId, 'database_import');
                    if ($restoreMode === 'full') {
                        $job['stage'] = 'file_extraction';
                        $job['progress_percent'] = 50.0;
                    } else {
                        $job['stage'] = 'post_checks';
                        $job['progress_percent'] = 90.0;
                    }
                    break; // Yield slice upon completing database import
                } else {
                    $pct = $importResult['cursor']['progress_pct'] ?? 0;
                    $job['progress_percent'] = round(10.0 + ($pct * 0.4), 1);
                    Logger::info("Database import slice progress: {$pct}% ({$counters['statements_executed']} statements).", $jobId, 'database_import');
                    break; // Yield slice
                }
            }

            // 3. Stage: File Extraction
            if ($stage === 'file_extraction') {
                $zipPath = $stageState['zip_path'] ?? null;
                $manifest = $stageState['manifest'] ?? null;
                $extractCursor = $stageState['extract_cursor'] ?? [];
                $remaining = $budgetSeconds - (microtime(true) - $startTime);

                $extractResult = FileRestorer::extractSlice($zipPath, $jobId, $extractCursor, $manifest, max(3.0, $remaining));

                $stageState['extract_cursor'] = $extractResult['cursor'];
                $counters['files_extracted'] = $extractResult['cursor']['files_extracted'];
                $counters['bytes_extracted'] = $extractResult['cursor']['bytes_extracted'];

                if (!$extractResult['success']) {
                    $job['status'] = 'failed';
                    $job['error_message'] = $extractResult['error'];
                    $job['error_code'] = 'FILE_EXTRACTION_ERROR';
                    Logger::error("Restore file extraction failed: " . $extractResult['error'], $jobId, 'file_extraction');
                    FileRestorer::cleanupStaging($jobId);
                    break;
                }

                if ($extractResult['done']) {
                    Logger::info("File extraction to staging completed ({$counters['files_extracted']} files). Synchronizing to destination...", $jobId, 'file_extraction');

                    // Synchronize staged files to live site
                    $extractedList = $extractResult['cursor']['extracted_list'] ?? [];
                    $syncResult = FileRestorer::syncStagedFiles($jobId, $extractedList, $destinationRoot);

                    if (!$syncResult['success']) {
                        $job['status'] = 'failed';
                        $job['error_message'] = $syncResult['error'] ?? 'File synchronization failed.';
                        $job['error_code'] = 'FILE_SYNC_ERROR';
                        Logger::error("Restore file synchronization failed: " . $job['error_message'], $jobId, 'file_sync');
                        FileRestorer::cleanupStaging($jobId);
                        break;
                    }

                    $counters['files_synced'] = $syncResult['synced_count'];
                    Logger::info("File synchronization completed ({$counters['files_synced']} files synced to destination).", $jobId, 'file_sync');
                    $job['stage'] = 'post_checks';
                    $job['progress_percent'] = 95.0;
                } else {
                    $pct = $extractResult['cursor']['progress_pct'] ?? 0;
                    $basePct = ($restoreMode === 'full') ? 50.0 : 10.0;
                    $scale = ($restoreMode === 'full') ? 0.45 : 0.85;
                    $job['progress_percent'] = round($basePct + ($pct * $scale), 1);
                    Logger::info("File extraction slice progress: {$pct}% ({$counters['files_extracted']} files staged).", $jobId, 'file_extraction');
                    break; // Yield slice
                }

                continue;
            }

            // 4. Stage: Post Checks & Cleanup
            if ($stage === 'post_checks') {
                FileRestorer::cleanupStaging($jobId);

                // Flush cache if available
                if (function_exists('wp_cache_flush')) {
                    @wp_cache_flush();
                }

                $job['stage'] = 'completed';
                $job['status'] = 'completed';
                $job['progress_percent'] = 100.0;
                $job['completed_at'] = gmdate('Y-m-d H:i:s');

                Logger::info("Restore job {$jobId} completed successfully (mode: {$restoreMode}).", $jobId, 'completed');
                break;
            }

            break;
        }

        // Re-check if cancellation was requested while the current slice was executing
        $latestJob = JobManager::getRawJob($jobId);
        if ($latestJob && $latestJob['status'] === 'cancel_requested' && $job['status'] !== 'failed') {
            FileRestorer::cleanupStaging($jobId);
            $job['status'] = 'cancelled';
            $job['stage'] = 'cancelled';
            $job['completed_at'] = gmdate('Y-m-d H:i:s');
            Logger::info("Restore job {$jobId} cancelled and staging files purged.", $jobId, 'cancelled');
        }

        // Save counters & state
        $counters['elapsed_seconds'] = round((float) ($counters['elapsed_seconds'] ?? 0) + (microtime(true) - $startTime), 2);

        JobManager::updateJob($jobId, [
            'status'            => $job['status'],
            'stage'             => $job['stage'],
            'progress_percent'  => $job['progress_percent'],
            'progress_counters' => $counters,
            'stage_state'       => $stageState,
            'warnings'          => $warnings,
            'error_message'     => $job['error_message'] ?? null,
            'error_code'        => $job['error_code'] ?? null,
            'completed_at'      => $job['completed_at'] ?? null,
        ]);

        if (in_array($job['status'], ['completed', 'failed', 'cancelled'], true)) {
            wp_clear_scheduled_hook(\WBM\Jobs\BackgroundRunner::CRON_WORKER_HOOK, [$jobId]);
        }

        return JobManager::formatJobResponse(JobManager::getRawJob($jobId));
    }
}
