<?php
/**
 * WP Backup & Migrator - Safe Uninstaller
 *
 * Triggered only when the administrator explicitly deletes the plugin via WordPress Admin.
 *
 * DATA SAFETY POLICY (ADR-004 & Release Specification):
 * - By default, user backups, database tables, and settings are strictly PRESERVED.
 * - Data is ONLY purged if the administrator has explicitly opted in via
 *   the 'delete_data_on_uninstall' setting in 'wbm_settings'.
 *
 * @package WP_Backup_Migrator
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Clear all scheduled cron events regardless of data deletion preference
wp_clear_scheduled_hook('wbm_process_job_worker');
$schedules = get_option('wbm_schedules', []);
if (is_array($schedules)) {
    foreach ($schedules as $sched) {
        if (!empty($sched['id'])) {
            wp_clear_scheduled_hook('wbm_scheduled_backup', [$sched['id']]);
        }
    }
}

// Check explicit user opt-in setting (default is false: preserve all data)
$settings = get_option('wbm_settings', []);
$deleteData = is_array($settings) && !empty($settings['delete_data_on_uninstall']);

if (!$deleteData) {
    // Preserve all backup archives, metadata tables, and settings
    return;
}

// Administrator explicitly opted in: drop custom plugin tables
global $wpdb;
$tableLogs = $wpdb->prefix . 'wbm_logs';
$tablePackages = $wpdb->prefix . 'wbm_packages';
$tableJobs = $wpdb->prefix . 'wbm_jobs';

$wpdb->query("DROP TABLE IF EXISTS `{$tableLogs}`");
$wpdb->query("DROP TABLE IF EXISTS `{$tablePackages}`");
$wpdb->query("DROP TABLE IF EXISTS `{$tableJobs}`");

// Delete options
delete_option('wbm_settings');
delete_option('wbm_schedules');
delete_option('wbm_retention_policy');
delete_option('wbm_schema_version');

// Delete transients
$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%_transient_wbm_%' OR option_name LIKE '%_transient_timeout_wbm_%'");
