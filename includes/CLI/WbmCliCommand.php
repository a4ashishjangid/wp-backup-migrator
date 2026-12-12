<?php

namespace WBM\CLI;

use WP_CLI;
use WP_CLI\Utils;
use WBM\Core\Requirements;
use WBM\Core\Settings;
use WBM\Diagnostics\DiagnosticEngine;
use WBM\Jobs\JobManager;
use WBM\Jobs\JobWorker;
use WBM\Storage\PackageManager;
use WBM\Restore\RestorePreflight;
use WBM\Scheduling\ScheduleManager;
use WBM\Scheduling\RetentionEngine;

defined('ABSPATH') || exit;

/**
 * Top-level WP-CLI command coordinator for WP Backup & Migrator.
 */
class WbmCliCommand
{
    /**
     * Register all WBM commands with WP-CLI.
     *
     * @return void
     */
    public static function register()
    {
        if (!defined('WP_CLI') || !WP_CLI) {
            return;
        }

        // System & Diagnostics
        WP_CLI::add_command('wbm system-status', [self::class, 'systemStatus']);
        WP_CLI::add_command('wbm diagnostics', [self::class, 'diagnostics']);

        // Subcommand Suites
        WP_CLI::add_command('wbm backup', BackupCliCommand::class);
        WP_CLI::add_command('wbm restore', RestoreCliCommand::class);
        WP_CLI::add_command('wbm schedule', ScheduleCliCommand::class);
        WP_CLI::add_command('wbm retention', RetentionCliCommand::class);
    }

    /**
     * Display environment and extension status.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : Output format (table, json, yaml, csv). Default: table.
     *
     * ## EXAMPLES
     *
     *     wp wbm system-status
     *     wp wbm system-status --format=json
     *
     * @param array $args
     * @param array $assocArgs
     */
    public static function systemStatus($args = [], $assocArgs = [])
    {
        $format = $assocArgs['format'] ?? 'table';
        $diag = Requirements::getDiagnostics();

        if ($format === 'json') {
            WP_CLI::line(json_encode($diag, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return;
        }

        WP_CLI::line(WP_CLI::colorize('%B=== WP Backup & Migrator - System Status ===%n'));
        WP_CLI::line(sprintf('Overall Foundation Status: %s', $diag['status'] === 'ok' ? WP_CLI::colorize('%GOK%n') : WP_CLI::colorize('%RERROR%n')));
        WP_CLI::line(sprintf('Backup Ready: %s', $diag['can_backup'] ? WP_CLI::colorize('%GYES%n') : WP_CLI::colorize('%YYELLOW%n')));
        WP_CLI::line('');

        $envRows = [];
        foreach ($diag['environment'] as $key => $item) {
            $envRows[] = [
                'Property' => $item['label'] ?? $key,
                'Value'    => $item['value'] ?? '',
                'Status'   => strtoupper($item['status'] ?? 'INFO'),
            ];
        }
        WP_CLI\Utils\format_items('table', $envRows, ['Property', 'Value', 'Status']);

        WP_CLI::line('');
        WP_CLI::line(WP_CLI::colorize('%B=== Required & Backup Extensions ===%n'));
        $extRows = [];
        foreach (array_merge($diag['foundation_extensions'], $diag['backup_extensions']) as $key => $item) {
            $extRows[] = [
                'Extension' => $item['label'] ?? $key,
                'Available' => !empty($item['available']) ? 'YES' : 'NO',
                'Status'    => strtoupper($item['status'] ?? 'INFO'),
            ];
        }
        WP_CLI\Utils\format_items('table', $extRows, ['Extension', 'Available', 'Status']);
    }

    /**
     * Run full diagnostics and troubleshooting health checks.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : Output format (table, json). Default: table.
     *
     * [--output=<file>]
     * : Save full redacted JSON diagnostic report to a file.
     *
     * ## EXAMPLES
     *
     *     wp wbm diagnostics
     *     wp wbm diagnostics --format=json
     *     wp wbm diagnostics --output=diagnostics-report.json
     *
     * @param array $args
     * @param array $assocArgs
     */
    public static function diagnostics($args = [], $assocArgs = [])
    {
        $format = $assocArgs['format'] ?? 'table';
        $outputFile = $assocArgs['output'] ?? null;

        if ($format !== 'json') {
            WP_CLI::line('Running WP Backup & Migrator comprehensive diagnostics...');
        }
        $report = DiagnosticEngine::runDiagnostics();

        // If file export requested
        if (!empty($outputFile)) {
            $redacted = DiagnosticEngine::exportReport();
            $json = json_encode($redacted, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            $bytes = @file_put_contents($outputFile, $json);
            if ($bytes === false) {
                WP_CLI::error(sprintf('Failed to write diagnostic report to file: %s', $outputFile));
            } else {
                WP_CLI::success(sprintf('Diagnostic report successfully exported to: %s (%s)', $outputFile, size_format($bytes)));
            }
        }

        if ($format === 'json') {
            WP_CLI::line(json_encode(DiagnosticEngine::exportReport(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return;
        }

        // Summary
        $statusColor = '%G';
        if ($report['status'] === 'fail') {
            $statusColor = '%R';
        } elseif ($report['status'] === 'warning') {
            $statusColor = '%Y';
        }

        WP_CLI::line('');
        WP_CLI::line(WP_CLI::colorize(sprintf('%%B=== Diagnostic Report ===%%n (Status: %s%s%%n)', $statusColor, strtoupper($report['status']))));
        WP_CLI::line(sprintf('Timestamp: %s | Total: %d | Passed: %d | Warnings: %d | Failed: %d',
            $report['timestamp'],
            $report['summary']['total_checks'],
            $report['summary']['passed'],
            $report['summary']['warnings'],
            $report['summary']['failed']
        ));
        WP_CLI::line('');

        // Flatten all checks for display
        $allChecks = [];
        foreach ($report['checks'] as $category => $items) {
            foreach ($items as $k => $c) {
                $st = strtoupper($c['status'] ?? 'PASS');
                $allChecks[] = [
                    'Category' => ucwords(str_replace('_', ' ', $category)),
                    'Check'    => $c['label'] ?? $k,
                    'Value'    => $c['value'] ?? '',
                    'Status'   => $st,
                ];
            }
        }
        WP_CLI\Utils\format_items('table', $allChecks, ['Category', 'Check', 'Value', 'Status']);

        // Print Remediations if any exist
        if (!empty($report['remediations'])) {
            WP_CLI::line('');
            WP_CLI::line(WP_CLI::colorize('%R=== Actionable Remediation Guidance ===%n'));
            foreach ($report['remediations'] as $i => $rem) {
                $sev = ($rem['severity'] === 'fail') ? WP_CLI::colorize('%R[CRITICAL]%n') : WP_CLI::colorize('%Y[WARNING]%n');
                WP_CLI::line(sprintf('%d. %s %s: %s', $i + 1, $sev, $rem['title'], $rem['remediation']));
            }
        } else {
            WP_CLI::line('');
            WP_CLI::success('All diagnostic checks passed. System is fully operational.');
        }

        if ($report['status'] === 'fail') {
            WP_CLI::warning('One or more critical diagnostic checks failed.');
        }
    }

    /**
     * List all existing backup packages.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : Output format (table, json, csv, yaml). Default: table.
     *
     * ## EXAMPLES
     *
     *     wp wbm backup list
     *     wp wbm backup list --format=json
     *
     * @param array $args
     * @param array $assocArgs
     */
    public static function backupList($args = [], $assocArgs = [])
    {
        $format = $assocArgs['format'] ?? 'table';
        $packages = PackageManager::listPackages();

        if (empty($packages)) {
            if ($format === 'json') {
                WP_CLI::line('[]');
            } else {
                WP_CLI::log('No backup packages found.');
            }
            return;
        }

        $rows = [];
        foreach ($packages as $pkg) {
            $rows[] = [
                'package_id' => $pkg['package_id'],
                'name'       => $pkg['name'],
                'type'       => $pkg['type'],
                'file_size'  => size_format($pkg['file_size'] ?? 0, 2),
                'created_at' => $pkg['created_at'],
                'is_valid'   => !empty($pkg['is_valid']) ? 'YES' : 'NO',
            ];
        }

        WP_CLI\Utils\format_items($format, $rows, ['package_id', 'name', 'type', 'file_size', 'created_at', 'is_valid']);
    }

    /**
     * Create and run a new backup job.
     *
     * ## OPTIONS
     *
     * [--type=<type>]
     * : Backup type (full, db, files). Default: full.
     *
     * [--name=<name>]
     * : Custom backup job name.
     *
     * [--wait]
     * : Wait for backup completion in real time. Default: true.
     *
     * [--budget=<budget>]
     * : Execution slice time budget in seconds (3-30). Default: 15.
     *
     * ## EXAMPLES
     *
     *     wp wbm backup create
     *     wp wbm backup create --type=db --name="Pre-Update DB"
     *     wp wbm backup create --type=files --no-wait
     *
     * @param array $args
     * @param array $assocArgs
     */
    public static function backupCreate($args = [], $assocArgs = [])
    {
        $type = strtolower($assocArgs['type'] ?? 'full');
        $validTypes = ['full', 'db', 'files'];
        if (!in_array($type, $validTypes, true)) {
            WP_CLI::error(sprintf('Invalid backup type "%s". Must be one of: full, db, files.', $type));
        }

        $name = $assocArgs['name'] ?? ('CLI ' . ucfirst($type) . ' Backup ' . gmdate('Y-m-d H:i'));
        $wait = !isset($assocArgs['wait']) || Utils\get_flag_value($assocArgs, 'wait', true);
        $budget = isset($assocArgs['budget']) ? (float) $assocArgs['budget'] : 15.0;

        $jobType = ($type === 'db') ? 'database' : $type;
        $jobId = JobManager::createJob($name, $jobType, [
            'mode'   => $jobType,
            'source' => 'wp_cli',
        ]);

        if (empty($jobId) || !is_string($jobId)) {
            WP_CLI::error('Failed to create backup job.');
        }

        WP_CLI::log(sprintf('Created backup job: %s (Type: %s, Name: "%s")', $jobId, $type, $name));

        if (!$wait) {
            WP_CLI::success(sprintf('Backup job %s queued in background.', $jobId));
            return;
        }

        // Execute in real time slice by slice
        WP_CLI::log('Executing backup job...');
        $worker = new JobWorker();
        $startTime = time();

        do {
            $slice = $worker->executeSlice($jobId, $budget);

            if (isset($slice['error']) && $slice['error'] === 'locked') {
                WP_CLI::log('Worker lock collision; waiting 1 second...');
                sleep(1);
                continue;
            }

            $stage = $slice['stage'] ?? 'unknown';
            $percent = $slice['progress_percent'] ?? 0.0;
            WP_CLI::log(sprintf('  [Stage: %s] Progress: %5.1f%%', str_pad($stage, 16), $percent));

            if (in_array($slice['status'], ['completed', 'failed', 'cancelled'], true)) {
                break;
            }

            usleep(100000); // 100ms pause between CLI slices
        } while (true);

        $elapsed = time() - $startTime;

        if ($slice['status'] === 'completed') {
            WP_CLI::success(sprintf(
                'Backup completed successfully in %ds! Package ID: %s (Size: %s)',
                $elapsed,
                $slice['package_id'] ?? 'unknown',
                size_format($slice['file_size'] ?? 0, 2)
            ));
        } else {
            WP_CLI::error(sprintf(
                'Backup failed at stage "%s": %s (Code: %s)',
                $slice['stage'] ?? 'unknown',
                $slice['error_message'] ?? 'Unknown error',
                $slice['error_code'] ?? 'none'
            ));
        }
    }

    /**
     * Get details of a specific backup or restore job.
     *
     * ## OPTIONS
     *
     * <job-id>
     * : 32-character hexadecimal job ID.
     *
     * [--format=<format>]
     * : Output format (table, json, yaml). Default: table.
     *
     * ## EXAMPLES
     *
     *     wp wbm backup get a1b2c3d4e5f6...
     *     wp wbm backup get a1b2c3d4e5f6... --format=json
     *
     * @param array $args
     * @param array $assocArgs
     */
    public static function backupGet($args = [], $assocArgs = [])
    {
        $jobId = $args[0] ?? '';
        if (empty($jobId)) {
            WP_CLI::error('Please provide a job ID.');
        }

        $job = JobManager::getJob($jobId);
        if (!$job) {
            WP_CLI::error(sprintf('Job not found: %s', $jobId));
        }

        $format = $assocArgs['format'] ?? 'table';
        if ($format === 'json') {
            WP_CLI::line(json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return;
        }

        $rows = [
            ['Property' => 'Job ID', 'Value' => $job['job_id']],
            ['Property' => 'Name', 'Value' => $job['name']],
            ['Property' => 'Type', 'Value' => $job['type']],
            ['Property' => 'Status', 'Value' => strtoupper($job['status'])],
            ['Property' => 'Stage', 'Value' => $job['stage']],
            ['Property' => 'Progress', 'Value' => sprintf('%.1f%%', $job['progress_percent'])],
            ['Property' => 'Package ID', 'Value' => $job['package_id'] ?: 'N/A'],
            ['Property' => 'Created At', 'Value' => $job['created_at']],
            ['Property' => 'Updated At', 'Value' => $job['updated_at']],
        ];

        if (!empty($job['error_message'])) {
            $rows[] = ['Property' => 'Error Message', 'Value' => $job['error_message']];
            $rows[] = ['Property' => 'Error Code', 'Value' => $job['error_code'] ?: 'none'];
        }

        WP_CLI\Utils\format_items('table', $rows, ['Property', 'Value']);
    }

    /**
     * Delete a backup package and its archive file from disk.
     *
     * ## OPTIONS
     *
     * <package-id>
     * : 32-character hexadecimal package ID.
     *
     * [--yes]
     * : Answer yes to the confirmation prompt.
     *
     * ## EXAMPLES
     *
     *     wp wbm backup delete a1b2c3d4...
     *     wp wbm backup delete a1b2c3d4... --yes
     *
     * @param array $args
     * @param array $assocArgs
     */
    public static function backupDelete($args = [], $assocArgs = [])
    {
        $packageId = $args[0] ?? '';
        if (empty($packageId)) {
            WP_CLI::error('Please provide a package ID.');
        }

        $package = PackageManager::getPackage($packageId);
        if (!$package) {
            WP_CLI::error(sprintf('Backup package not found: %s', $packageId));
        }

        WP_CLI::confirm(
            sprintf('Are you sure you want to permanently delete package "%s" (%s, %s)?',
                $package['name'],
                $packageId,
                size_format($package['file_size'] ?? 0, 2)
            ),
            $assocArgs
        );

        $res = PackageManager::deletePackage($packageId);
        if ($res['success']) {
            WP_CLI::success(sprintf('Package %s deleted successfully.', $packageId));
        } else {
            WP_CLI::error(sprintf('Failed to delete package: %s', $res['error'] ?? 'unknown_error'));
        }
    }

    /**
     * Run preflight integrity validation on a backup package.
     *
     * ## OPTIONS
     *
     * <package-id>
     * : 32-character hexadecimal package ID.
     *
     * [--mode=<mode>]
     * : Restore mode to validate for (full, db, files). Default: full.
     *
     * ## EXAMPLES
     *
     *     wp wbm restore preflight a1b2c3d4...
     *     wp wbm restore preflight a1b2c3d4... --mode=db
     *
     * @param array $args
     * @param array $assocArgs
     */
    public static function restorePreflight($args = [], $assocArgs = [])
    {
        $packageId = $args[0] ?? '';
        if (empty($packageId)) {
            WP_CLI::error('Please provide a package ID.');
        }

        $mode = $assocArgs['mode'] ?? 'full';
        WP_CLI::line(sprintf('Validating package %s for mode "%s"...', $packageId, $mode));

        $result = RestorePreflight::validatePackage($packageId, $mode);

        if ($result['valid']) {
            WP_CLI::success('Restore preflight PASSED: Package is valid and ready for restoration.');
            if (!empty($result['warnings'])) {
                foreach ($result['warnings'] as $w) {
                    WP_CLI::warning($w);
                }
            }
            if (!empty($result['summary'])) {
                $rows = [];
                foreach ($result['summary'] as $k => $v) {
                    $rows[] = ['Property' => ucwords(str_replace('_', ' ', $k)), 'Value' => is_bool($v) ? ($v ? 'YES' : 'NO') : (is_array($v) ? implode(', ', $v) : (string) $v)];
                }
                WP_CLI\Utils\format_items('table', $rows, ['Property', 'Value']);
            }
        } else {
            WP_CLI::line('');
            WP_CLI::error(sprintf('Restore preflight FAILED: %s', implode('; ', $result['errors'])));
        }
    }

    /**
     * Restore a backup package onto the current WordPress site.
     *
     * ## OPTIONS
     *
     * <package-id>
     * : 32-character hexadecimal package ID.
     *
     * [--mode=<mode>]
     * : Restore mode (full, db, files). Default: full.
     *
     * [--yes]
     * : Answer yes to the confirmation prompt.
     *
     * ## EXAMPLES
     *
     *     wp wbm restore a1b2c3d4...
     *     wp wbm restore a1b2c3d4... --mode=db --yes
     *
     * @param array $args
     * @param array $assocArgs
     */
    public static function restorePackage($args = [], $assocArgs = [])
    {
        $packageId = $args[0] ?? '';
        if (empty($packageId)) {
            WP_CLI::error('Please provide a package ID.');
        }

        $mode = $assocArgs['mode'] ?? 'full';

        // 1. Run preflight first
        $preflight = RestorePreflight::validatePackage($packageId, $mode);
        if (!$preflight['valid']) {
            WP_CLI::error(sprintf('Preflight validation failed: %s', implode('; ', $preflight['errors'])));
        }

        // 2. Destructive confirmation
        WP_CLI::line(WP_CLI::colorize('%R*** DESTRUCTIVE OPERATION WARNING ***%n'));
        WP_CLI::line('Restoring this package will overwrite existing database tables and/or site files.');
        WP_CLI::confirm('Are you sure you want to proceed with the restoration?', $assocArgs);

        // 3. Create restore job
        $jobId = JobManager::createJob('CLI Restore', 'restore', [
            'package_id' => $packageId,
            'mode'       => $mode,
            'source'     => 'wp_cli',
        ]);

        if (empty($jobId) || !is_string($jobId)) {
            WP_CLI::error('Failed to create restore job.');
        }

        WP_CLI::log(sprintf('Created restore job: %s', $jobId));

        // 4. Execute slices in CLI until complete
        $worker = new JobWorker();
        $startTime = time();

        do {
            $slice = $worker->executeSlice($jobId, 15.0);

            if (isset($slice['error']) && $slice['error'] === 'locked') {
                sleep(1);
                continue;
            }

            $stage = $slice['stage'] ?? 'unknown';
            $percent = $slice['progress_percent'] ?? 0.0;
            WP_CLI::log(sprintf('  [Stage: %s] Progress: %5.1f%%', str_pad($stage, 18), $percent));

            if (in_array($slice['status'], ['completed', 'failed', 'cancelled'], true)) {
                break;
            }

            usleep(100000);
        } while (true);

        $elapsed = time() - $startTime;

        if ($slice['status'] === 'completed') {
            WP_CLI::success(sprintf('Restore completed successfully in %ds! Site restored to package state.', $elapsed));
        } else {
            WP_CLI::error(sprintf('Restore failed at stage "%s": %s', $slice['stage'] ?? 'unknown', $slice['error_message'] ?? 'Unknown error'));
        }
    }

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
     * @param array $args
     * @param array $assocArgs
     */
    public static function scheduleList($args = [], $assocArgs = [])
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
            $nextRun = !empty($sched['next_run_at']) ? gmdate('Y-m-d H:i:s', $sched['next_run_at']) . ' UTC' : 'N/A';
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

        WP_CLI\Utils\format_items($format, $rows, ['id', 'name', 'frequency', 'time', 'enabled', 'next_run', 'last_status']);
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
     * @param array $args
     * @param array $assocArgs
     */
    public static function scheduleRun($args = [], $assocArgs = [])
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

    /**
     * Display retention policy and current backup package status.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : Output format (table, json). Default: table.
     *
     * ## EXAMPLES
     *
     *     wp wbm retention status
     *
     * @param array $args
     * @param array $assocArgs
     */
    public static function retentionStatus($args = [], $assocArgs = [])
    {
        $policy = RetentionEngine::getPolicy();
        $preview = RetentionEngine::previewRetentionCleanup();

        $format = $assocArgs['format'] ?? 'table';
        if ($format === 'json') {
            WP_CLI::line(json_encode([
                'policy'  => $policy,
                'preview' => $preview,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return;
        }

        WP_CLI::line(WP_CLI::colorize('%B=== Retention Policy & Storage Status ===%n'));
        WP_CLI::line(sprintf('Max Backups Count: %d | Max Age: %d days', $policy['max_count'], $policy['max_age_days']));
        WP_CLI::line(sprintf('Total Packages: %d | Packages to Keep: %d | Candidates to Delete: %d',
            $preview['total_packages'],
            count($preview['to_keep']),
            count($preview['to_delete'])
        ));
        WP_CLI::line(sprintf('Estimated Reclaimable Space: %s', size_format($preview['bytes_to_free'], 2)));

        if (!empty($preview['to_delete'])) {
            WP_CLI::line('');
            WP_CLI::line(WP_CLI::colorize('%Y=== Packages Eligible for Retention Cleanup ===%n'));
            $delRows = [];
            foreach ($preview['to_delete'] as $p) {
                $delRows[] = [
                    'package_id' => $p['package_id'],
                    'name'       => $p['name'],
                    'age_days'   => $p['age_days'],
                    'size'       => size_format($p['file_size'] ?? 0, 2),
                    'reason'     => $p['reason'],
                ];
            }
            WP_CLI\Utils\format_items('table', $delRows, ['package_id', 'name', 'age_days', 'size', 'reason']);
        }
    }

    /**
     * Run retention cleanup to prune expired backup packages.
     *
     * ## OPTIONS
     *
     * [--limit=<limit>]
     * : Maximum number of packages to delete in this slice (1-100). Default: 20.
     *
     * [--yes]
     * : Answer yes to the confirmation prompt.
     *
     * ## EXAMPLES
     *
     *     wp wbm retention cleanup
     *     wp wbm retention cleanup --limit=10 --yes
     *
     * @param array $args
     * @param array $assocArgs
     */
    public static function retentionCleanup($args = [], $assocArgs = [])
    {
        $limit = isset($assocArgs['limit']) ? max(1, min(100, (int) $assocArgs['limit'])) : 20;
        $preview = RetentionEngine::previewRetentionCleanup();

        if (empty($preview['to_delete'])) {
            WP_CLI::success('No expired backup packages eligible for retention cleanup.');
            return;
        }

        $candCount = count($preview['to_delete']);
        $bytesStr = size_format($preview['bytes_to_free'], 2);

        WP_CLI::confirm(
            sprintf('Found %d expired package(s) taking %s. Permanently delete up to %d package(s)?', $candCount, $bytesStr, $limit),
            $assocArgs
        );

        $result = RetentionEngine::runRetentionCleanup(null, null, $limit);

        WP_CLI::success(sprintf(
            'Retention cleanup executed: %d package(s) deleted, %s freed. (Remaining candidates: %d)',
            $result['deleted_count'],
            size_format($result['bytes_freed'], 2),
            $result['remaining_count']
        ));

        if (!empty($result['errors'])) {
            foreach ($result['errors'] as $err) {
                WP_CLI::warning(sprintf('Package %s: %s', $err['package_id'] ?? 'unknown', $err['error'] ?? ''));
            }
        }
    }
}
