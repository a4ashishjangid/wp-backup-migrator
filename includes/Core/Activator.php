<?php

namespace WBM\Core;

defined('ABSPATH') || exit;

/**
 * Plugin activation lifecycle handler.
 */
class Activator
{
    /**
     * Execute activation actions.
     *
     * In Batch 1, activation verifies foundation requirements.
     * Activation strictly does NOT:
     * - Create database tables.
     * - Create storage directories.
     * - Write backup files.
     * - Start background jobs.
     * - Schedule cron events.
     *
     * @return void
     */
    public static function activate()
    {
        // Verify foundation requirements before allowing activation.
        if (!Requirements::checkRequirements()) {
            $missing = Requirements::getMissingFoundationRequirements();
            $message = sprintf(
                '<h1>%s</h1><p>%s</p><ul>%s</ul>',
                esc_html__('WP Backup & Migrator Activation Failed', 'wp-backup-migrator'),
                esc_html__('The plugin cannot be activated because the server environment does not satisfy foundation requirements:', 'wp-backup-migrator'),
                '<li>' . implode('</li><li>', array_map('esc_html', $missing)) . '</li>'
            );

            // Abort activation.
            wp_die($message, esc_html__('Plugin Activation Error', 'wp-backup-migrator'), ['back_link' => true]);
        }

        // Install or upgrade persistence tables and storage directories (Batch 5).
        if (class_exists('WBM\\Storage\\Schema')) {
            \WBM\Storage\Schema::install();
        }
    }
}
