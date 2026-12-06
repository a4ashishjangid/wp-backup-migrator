<?php

namespace WBM\CLI;

use WP_CLI;
use WP_CLI\Utils;
use WBM\Scheduling\RetentionEngine;

defined('ABSPATH') || exit;

/**
 * WP-CLI command suite for retention policy and cleanup: wp wbm retention <subcommand>
 */
class RetentionCliCommand
{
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
     * @subcommand status
     */
    public function status($args = [], $assocArgs = [])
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
            $preview['total_evaluated'] ?? 0,
            count($preview['to_keep']),
            count($preview['to_delete'])
        ));
        WP_CLI::line(sprintf('Estimated Reclaimable Space: %s', size_format($preview['bytes_freed'] ?? 0, 2)));

        if (!empty($preview['to_delete'])) {
            WP_CLI::line('');
            WP_CLI::line(WP_CLI::colorize('%Y=== Packages Eligible for Retention Cleanup ===%n'));
            $delRows = [];
            foreach ($preview['to_delete'] as $p) {
                $delRows[] = [
                    'package_id' => $p['package_id'],
                    'name'       => $p['name'],
                    'created_at' => $p['created_at'],
                    'size'       => size_format($p['size'] ?? 0, 2),
                    'reason'     => $p['reason'],
                ];
            }
            Utils\format_items('table', $delRows, ['package_id', 'name', 'created_at', 'size', 'reason']);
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
     * @subcommand cleanup
     */
    public function cleanup($args = [], $assocArgs = [])
    {
        $limit = isset($assocArgs['limit']) ? max(1, min(100, (int) $assocArgs['limit'])) : 20;
        $preview = RetentionEngine::previewRetentionCleanup();

        if (empty($preview['to_delete'])) {
            WP_CLI::success('No expired backup packages eligible for retention cleanup.');
            return;
        }

        $candCount = count($preview['to_delete']);
        $bytesStr = size_format($preview['bytes_freed'] ?? 0, 2);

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
