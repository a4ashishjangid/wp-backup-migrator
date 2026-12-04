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
                $manifestForState = $preflight['manifest'];
                if (is_array($manifestForState) && \WBM\Archive\WbmArchiveReader::isWbmaFile($zipPath)) {
                    unset($manifestForState['entries']);
                }
                $stageState['manifest'] = $manifestForState;
                $stageState['summary'] = $preflight['summary'];
                $counters['files_total'] = (int) ($preflight['summary']['files_count'] ?? 0);
                $counters['bytes_total'] = (float) ($preflight['summary']['uncompressed_bytes'] ?? 0);
                $counters['files_processed'] = 0;
                $counters['bytes_processed'] = 0.0;

                // If restore includes database, extract database.sql to staging first
                if ($restoreMode === 'full' || $restoreMode === 'database') {
                    $stagingDir = FileRestorer::getStagingDirectory($jobId);
                    $sqlStagedPath = $stagingDir . '/database.sql';

                    if (\WBM\Archive\WbmArchiveReader::isWbmaFile($zipPath)) {
                        \WBM\Archive\WbmArchiveReader::extractDatabaseSql($zipPath, $sqlStagedPath);
                    } else {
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
                $counters['files_processed'] = (int) $extractResult['cursor']['files_extracted'];
                $counters['bytes_processed'] = (float) $extractResult['cursor']['bytes_extracted'];
                if (!empty($extractResult['cursor']['total_entries'])) {
                    $counters['files_total'] = (int) $extractResult['cursor']['total_entries'];
                }

                if (!$extractResult['success']) {
                    $job['status'] = 'failed';
                    $job['error_message'] = $extractResult['error'];
                    $job['error_code'] = 'FILE_EXTRACTION_ERROR';
                    Logger::error("Restore file extraction failed: " . $extractResult['error'], $jobId, 'file_extraction');
                    FileRestorer::cleanupStaging($jobId);
                    break;
                }

                if ($extractResult['done']) {
                    $extractedList = $extractResult['cursor']['extracted_list'] ?? [];
                    $stageState['extracted_list'] = $extractedList;
                    $stageState['sync_cursor'] = [];
                    if (isset($stageState['extract_cursor']['extracted_list'])) {
                        $stageState['extract_cursor']['extracted_list'] = [];
                    }
                    if (isset($stageState['extract_cursor']['seen_paths'])) {
                        $stageState['extract_cursor']['seen_paths'] = [];
                    }

                    $job['stage'] = 'file_sync';
                    $job['progress_percent'] = ($restoreMode === 'full') ? 85.0 : 80.0;
                    Logger::info("File extraction to staging completed ({$counters['files_extracted']} files). Starting file synchronization to destination...", $jobId, 'file_extraction');
                    break; // Yield slice so UI immediately reflects file_sync stage
                } else {
                    $pct = $extractResult['cursor']['progress_pct'] ?? 0;
                    $basePct = ($restoreMode === 'full') ? 50.0 : 10.0;
                    $scale = ($restoreMode === 'full') ? 0.35 : 0.70;
                    $job['progress_percent'] = round($basePct + ($pct * $scale), 1);
                    Logger::info("File extraction slice progress: {$pct}% ({$counters['files_extracted']} files staged).", $jobId, 'file_extraction');
                    break; // Yield slice
                }
            }

            // 3b. Stage: Time-sliced File Synchronization (staging -> live destination)
            if ($stage === 'file_sync') {
                $extractedList = $stageState['extracted_list'] ?? [];
                $syncCursor = $stageState['sync_cursor'] ?? [];
                $remaining = $budgetSeconds - (microtime(true) - $startTime);

                $syncResult = FileRestorer::syncStagedFilesSlice($jobId, $extractedList, $syncCursor, $destinationRoot, max(3.0, $remaining));
                $stageState['sync_cursor'] = $syncResult['cursor'];
                $counters['files_synced'] = $syncResult['synced_count'];
                $counters['files_processed'] = (int) $syncResult['synced_count'];
                if (!empty($syncResult['cursor']['total'])) {
                    $counters['files_total'] = (int) $syncResult['cursor']['total'];
                }

                if (!$syncResult['success']) {
                    $job['status'] = 'failed';
                    $job['error_message'] = $syncResult['error'] ?? 'File synchronization failed.';
                    $job['error_code'] = 'FILE_SYNC_ERROR';
                    Logger::error("Restore file synchronization failed: " . $job['error_message'], $jobId, 'file_sync');
                    FileRestorer::cleanupStaging($jobId);
                    break;
                }

                if ($syncResult['done']) {
                    unset($stageState['extracted_list'], $stageState['sync_cursor']);
                    Logger::info("File synchronization completed ({$counters['files_synced']} files synced to destination). Cleaning up temporary staging files...", $jobId, 'file_sync');
                    $job['stage'] = 'post_checks';
                    $job['progress_percent'] = 95.0;
                    break; // Yield slice so UI immediately reflects post_checks cleanup
                } else {
                    $pct = $syncResult['cursor']['progress_pct'] ?? 0;
                    $totalToSync = (int) ($syncResult['cursor']['total'] ?? count($extractedList));
                    $basePct = ($restoreMode === 'full') ? 85.0 : 80.0;
                    $scale = ($restoreMode === 'full') ? 0.10 : 0.15;
                    $job['progress_percent'] = round($basePct + ($pct * $scale), 1);
                    Logger::info("File synchronization progress: {$pct}% ({$counters['files_synced']}/{$totalToSync} files synced).", $jobId, 'file_sync');
                    break; // Yield slice
                }
            }

            // 4. Stage: Post Checks & Time-sliced Staging Cleanup
            if ($stage === 'post_checks') {
                $remaining = $budgetSeconds - (microtime(true) - $startTime);
                $cleanRes = FileRestorer::cleanupStagingSlice($jobId, max(3.0, $remaining));
                $counters['staging_files_cleaned'] = (int) ($counters['staging_files_cleaned'] ?? 0) + (int) $cleanRes['deleted_count'];

                if (!$cleanRes['done']) {
                    $currentPct = (float) ($job['progress_percent'] ?? 95.0);
                    $job['progress_percent'] = min(99.0, round(max(95.0, $currentPct) + 0.5, 1));
                    Logger::info("Cleaning up temporary staging files ({$counters['staging_files_cleaned']} items removed so far)...", $jobId, 'post_checks');
                    break; // Yield slice
                }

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
