<?php

namespace WBM\CLI;

use WP_CLI;
use WP_CLI\Utils;
use WBM\Jobs\JobManager;
use WBM\Jobs\JobWorker;
use WBM\Storage\PackageManager;

defined('ABSPATH') || exit;

/**
 * WP-CLI command suite for backup operations: wp wbm backup <subcommand>
 */
class BackupCliCommand
{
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
     * @subcommand list
     */
    public function list_($args = [], $assocArgs = [])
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

        Utils\format_items($format, $rows, ['package_id', 'name', 'type', 'file_size', 'created_at', 'is_valid']);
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
     */
    public function create($args = [], $assocArgs = [])
    {
        $rawType = strtolower($assocArgs['type'] ?? 'full');
        $typeMap = [
            'full'     => 'full',
            'database' => 'database',
            'db'       => 'database',
            'files'    => 'files',
        ];

        if (!isset($typeMap[$rawType])) {
            WP_CLI::error(sprintf('Invalid backup type "%s". Must be one of: full, db, database, files.', $rawType));
        }
        $type = $typeMap[$rawType];

        $name = $assocArgs['name'] ?? ('CLI ' . ucfirst($rawType) . ' Backup ' . gmdate('Y-m-d H:i'));
        $wait = !isset($assocArgs['wait']) || Utils\get_flag_value($assocArgs, 'wait', true);
        $budget = isset($assocArgs['budget']) ? (float) $assocArgs['budget'] : 15.0;

        $jobId = JobManager::createJob($name, $type, [
            'mode'   => $type,
            'source' => 'wp_cli',
        ]);

        if (empty($jobId)) {
            WP_CLI::error('Failed to create backup job.');
        }

        WP_CLI::log(sprintf('Created backup job: %s (Type: %s, Name: "%s")', $jobId, $type, $name));

        if (!$wait) {
            WP_CLI::success(sprintf('Backup job %s queued in background.', $jobId));
            return;
        }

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

            usleep(100000);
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
     */
    public function get($args = [], $assocArgs = [])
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

        Utils\format_items('table', $rows, ['Property', 'Value']);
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
     */
    public function delete($args = [], $assocArgs = [])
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
}
