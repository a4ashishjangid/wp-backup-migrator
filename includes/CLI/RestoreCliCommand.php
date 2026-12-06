<?php

namespace WBM\CLI;

use WP_CLI;
use WP_CLI\Utils;
use WBM\Jobs\JobManager;
use WBM\Jobs\JobWorker;
use WBM\Restore\RestorePreflight;

defined('ABSPATH') || exit;

/**
 * Restore a backup package or run restore preflight validation.
 *
 * NOTE: The --root_path option alters ONLY the filesystem restoration destination.
 * It does NOT redirect or isolate database restoration. When restoring in 'full' or 'database'
 * mode, database tables are always imported directly into the active WordPress database ($wpdb).
 *
 * ## OPTIONS
 *
 * [<action>]
 * : Optional action ('preflight' or package ID).
 *
 * [<package-id>]
 * : 32-character hexadecimal package ID (required if action is 'preflight').
 *
 * [--mode=<mode>]
 * : Restore mode (full, db, files). Default: full.
 *
 * [--root_path=<path>]
 * : Target directory for filesystem restoration only. NOTE: Does NOT redirect or isolate database restoration; database tables are still restored directly into the active WordPress database.
 *
 * [--yes]
 * : Answer yes to the confirmation prompt.
 *
 * ## EXAMPLES
 *
 *     wp wbm restore preflight a1b2c3d4...
 *     wp wbm restore a1b2c3d4...
 *     wp wbm restore a1b2c3d4... --mode=db --yes
 *     wp wbm restore a1b2c3d4... --root_path=/custom/staging --yes
 */
class RestoreCliCommand
{
    /**
     * Restore a backup package or run restore preflight validation.
     *
     * NOTE: The --root_path option alters ONLY the filesystem restoration destination.
     * It does NOT redirect or isolate database restoration. When restoring in 'full' or 'database'
     * mode, database tables are always imported directly into the active WordPress database ($wpdb).
     *
     * ## OPTIONS
     *
     * [<action>]
     * : Optional action ('preflight' or package ID).
     *
     * [<package-id>]
     * : 32-character hexadecimal package ID (required if action is 'preflight').
     *
     * [--mode=<mode>]
     * : Restore mode (full, db, files). Default: full.
     *
     * [--root_path=<path>]
     * : Target directory for filesystem restoration only. NOTE: Does NOT redirect or isolate database restoration; database tables are still restored directly into the active WordPress database.
     *
     * [--yes]
     * : Answer yes to the confirmation prompt.
     *
     * ## EXAMPLES
     *
     *     wp wbm restore preflight a1b2c3d4...
     *     wp wbm restore a1b2c3d4...
     *     wp wbm restore a1b2c3d4... --mode=db --yes
     *     wp wbm restore a1b2c3d4... --root_path=/custom/staging --yes
     *
     * @param array $args
     * @param array $assocArgs
     */
    public function __invoke($args = [], $assocArgs = [])
    {
        if (empty($args)) {
            WP_CLI::error('Please provide a package ID or action. Example: wp wbm restore preflight <pkg-id> OR wp wbm restore <pkg-id>');
        }

        // Check if first arg is 'preflight'
        if (strtolower($args[0]) === 'preflight') {
            $packageId = $args[1] ?? '';
            return $this->runPreflight($packageId, $assocArgs);
        }

        // Otherwise first arg is the package ID
        $packageId = $args[0];
        return $this->runRestore($packageId, $assocArgs);
    }

    /**
     * Run restore preflight.
     *
     * @param string $packageId
     * @param array  $assocArgs
     */
    private function runPreflight($packageId, $assocArgs = [])
    {
        if (empty($packageId)) {
            WP_CLI::error('Please provide a package ID for preflight validation: wp wbm restore preflight <package-id>');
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
                Utils\format_items('table', $rows, ['Property', 'Value']);
            }
        } else {
            WP_CLI::line('');
            WP_CLI::error(sprintf('Restore preflight FAILED: %s', implode('; ', $result['errors'])));
        }
    }

    /**
     * Run full restore process.
     *
     * @param string $packageId
     * @param array  $assocArgs
     */
    private function runRestore($packageId, $assocArgs = [])
    {
        if (empty($packageId)) {
            WP_CLI::error('Please provide a package ID: wp wbm restore <package-id>');
        }

        $mode = $assocArgs['mode'] ?? 'full';

        // 1. Run preflight first
        $preflight = RestorePreflight::validatePackage($packageId, $mode);
        if (!$preflight['valid']) {
            WP_CLI::error(sprintf('Preflight validation failed: %s', implode('; ', $preflight['errors'])));
        }

        // Validate custom root_path if provided
        $customRoot = null;
        if (!empty($assocArgs['root_path'])) {
            $rootValidation = self::validateRootPath($assocArgs['root_path']);
            if (is_wp_error($rootValidation)) {
                WP_CLI::error($rootValidation->get_error_message());
            }
            $customRoot = $rootValidation;
        }

        // 2. Destructive confirmation
        WP_CLI::line(WP_CLI::colorize('%R*** DESTRUCTIVE OPERATION WARNING ***%n'));
        $confirmWarnings = self::getConfirmationWarnings($customRoot, $mode);
        foreach ($confirmWarnings as $w) {
            if (strpos($w, 'WARNING:') === 0) {
                WP_CLI::line(WP_CLI::colorize('%Y' . $w . '%n'));
            } else {
                WP_CLI::line($w);
            }
        }
        WP_CLI::confirm('Are you sure you want to proceed with the restoration?', $assocArgs);

        // 3. Create restore job
        $restoreOptions = [
            'package_id' => $packageId,
            'mode'       => $mode,
            'source'     => 'wp_cli',
        ];
        if ($customRoot !== null) {
            $restoreOptions['root_path'] = $customRoot;
        }

        $jobId = JobManager::createJob('CLI Restore', 'restore', $restoreOptions);

        if (empty($jobId)) {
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
     * Validate custom root_path destination for filesystem restoration.
     *
     * @param string $rawRoot
     * @return string|\WP_Error Normalized canonical path on success, WP_Error on validation failure.
     */
    public static function validateRootPath($rawRoot)
    {
        if (empty($rawRoot)) {
            return new \WP_Error('EMPTY_PATH', 'root_path cannot be empty.');
        }

        // Reject traversal sequences
        if (strpos($rawRoot, '..') !== false) {
            return new \WP_Error('TRAVERSAL_DETECTED', 'Invalid root_path: directory traversal sequences are not permitted.');
        }

        $realRoot = realpath($rawRoot);
        if ($realRoot === false || !is_dir($realRoot)) {
            return new \WP_Error('DIR_NOT_FOUND', sprintf('Invalid root_path: directory does not exist or is not accessible: %s', $rawRoot));
        }

        if (is_link($realRoot) || is_link($rawRoot)) {
            return new \WP_Error('SYMLINK_REJECTED', 'Security violation: root_path cannot be a symbolic link.');
        }

        if (!is_writable($realRoot)) {
            return new \WP_Error('DIR_NOT_WRITABLE', sprintf('Invalid root_path: directory is not writable: %s', $realRoot));
        }

        return wp_normalize_path($realRoot);
    }

    /**
     * Build warning message lines for restore confirmation.
     *
     * @param string|null $customRoot
     * @param string      $mode
     * @return array List of warning message lines.
     */
    public static function getConfirmationWarnings($customRoot, $mode)
    {
        global $wpdb;
        $lines = [];
        if ($customRoot !== null) {
            $lines[] = sprintf('Filesystem destination is set to custom directory: %s', $customRoot);
            if ($mode === 'full' || $mode === 'database') {
                $dbName = isset($wpdb->dbname) ? $wpdb->dbname : 'current database';
                $lines[] = "WARNING: --root_path ONLY alters the filesystem destination. The database WILL STILL BE RESTORED into the active WordPress database ({$dbName}).";
            }
        } else {
            $lines[] = 'Restoring this package will overwrite existing database tables and/or site files in the active WordPress installation.';
        }
        return $lines;
    }
}
