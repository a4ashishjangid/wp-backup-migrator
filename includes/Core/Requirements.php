<?php

namespace WBM\Core;

defined('ABSPATH') || exit;

/**
 * Environment requirements and diagnostic preflight checker.
 */
class Requirements
{
    const MIN_PHP_VERSION = '7.4';
    const MIN_WP_VERSION = '5.9';

    /**
     * Check if the host environment satisfies foundation requirements.
     *
     * @return bool
     */
    public static function checkRequirements()
    {
        $missing = self::getMissingFoundationRequirements();
        return empty($missing);
    }

    /**
     * Get missing foundation requirements that block plugin operation.
     *
     * @return array
     */
    public static function getMissingFoundationRequirements()
    {
        global $wp_version;
        $missing = [];

        // PHP version check.
        if (version_compare(PHP_VERSION, self::MIN_PHP_VERSION, '<')) {
            $missing[] = sprintf(
                /* translators: 1: Required PHP version, 2: Current PHP version */
                __('PHP %1$s or higher is required. Your server is running PHP %2$s.', 'wp-backup-migrator'),
                self::MIN_PHP_VERSION,
                PHP_VERSION
            );
        }

        // WordPress version check.
        $clean_wp_version = isset($wp_version) ? preg_replace('/-.*$/', '', $wp_version) : '0';
        if (version_compare($clean_wp_version, self::MIN_WP_VERSION, '<')) {
            $missing[] = sprintf(
                /* translators: 1: Required WordPress version, 2: Current WordPress version */
                __('WordPress %1$s or higher is required. Your site is running WordPress %2$s.', 'wp-backup-migrator'),
                self::MIN_WP_VERSION,
                esc_html($wp_version)
            );
        }

        // Foundation extension: mysqli.
        if (!self::isExtensionLoaded('mysqli')) {
            $missing[] = __('The PHP mysqli extension is required for WordPress database communication.', 'wp-backup-migrator');
        }

        // Foundation extension: json.
        if (!self::isExtensionLoaded('json')) {
            $missing[] = __('The PHP json extension is required for REST API data processing.', 'wp-backup-migrator');
        }

        return $missing;
    }

    /**
     * Check if a PHP extension is loaded, supporting filterable simulation.
     *
     * @param string $extension
     * @return bool
     */
    public static function isExtensionLoaded($extension)
    {
        /**
         * Filter extension loaded check for testing.
         *
         * @param bool|null $loaded    Override value or null to use extension_loaded().
         * @param string    $extension Extension name being checked.
         */
        $filtered = apply_filters('wbm_is_extension_loaded', null, $extension);
        if (null !== $filtered) {
            return (bool) $filtered;
        }

        return extension_loaded($extension);
    }

    /**
     * Render administrative notice when foundation requirements fail.
     *
     * @return void
     */
    public static function renderAdminNotice()
    {
        if (!current_user_can('activate_plugins')) {
            return;
        }

        $missing = self::getMissingFoundationRequirements();
        if (empty($missing)) {
            return;
        }

        ?>
        <div class="notice notice-error">
            <p><strong><?php esc_html_e('WP Backup & Migrator could not be loaded:', 'wp-backup-migrator'); ?></strong></p>
            <ul style="list-style: disc; margin-left: 20px;">
                <?php foreach ($missing as $item) : ?>
                    <li><?php echo esc_html($item); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php
    }

    /**
     * Retrieve structured diagnostic information for the environment.
     *
     * @return array
     */
    public static function getDiagnostics()
    {
        global $wp_version, $wpdb;

        $clean_wp_version = isset($wp_version) ? preg_replace('/-.*$/', '', $wp_version) : '0';

        // Foundation requirements status.
        $php_ok = version_compare(PHP_VERSION, self::MIN_PHP_VERSION, '>=');
        $wp_ok = version_compare($clean_wp_version, self::MIN_WP_VERSION, '>=');
        $mysqli_ok = self::isExtensionLoaded('mysqli');
        $json_ok = self::isExtensionLoaded('json');

        // Backup & Restore requirements status (actionable diagnostic warnings, not activation blockers).
        $mbstring_ok = self::isExtensionLoaded('mbstring');
        $zip_ok = self::isExtensionLoaded('zip') && class_exists('ZipArchive');
        $openssl_ok = self::isExtensionLoaded('openssl');
        $fileinfo_ok = self::isExtensionLoaded('fileinfo');

        // Optional extensions.
        $zlib_ok = self::isExtensionLoaded('zlib');
        $curl_ok = self::isExtensionLoaded('curl');

        // Database version & engine.
        $db_version = $wpdb->get_var('SELECT VERSION()');
        $db_comment = $db_version ? (string) $wpdb->get_var('SELECT @@version_comment') : '';
        $db_engine = $db_version
            ? ((stripos((string) $db_version, 'mariadb') !== false || stripos($db_comment, 'mariadb') !== false) ? 'MariaDB' : 'MySQL')
            : '';

        return [
            'status' => ($php_ok && $wp_ok && $mysqli_ok && $json_ok) ? 'ok' : 'error',
            'can_backup' => ($zip_ok && $openssl_ok && $fileinfo_ok),
            'environment' => [
                'php_version' => [
                    'label' => 'PHP Version',
                    'value' => PHP_VERSION,
                    'required' => self::MIN_PHP_VERSION,
                    'status' => $php_ok ? 'pass' : 'fail',
                ],
                'wp_version' => [
                    'label' => 'WordPress Version',
                    'value' => $wp_version,
                    'required' => self::MIN_WP_VERSION,
                    'status' => $wp_ok ? 'pass' : 'fail',
                ],
                'db_version' => [
                    'label' => 'Database Version',
                    'value' => $db_version ? ($db_engine . ' ' . $db_version) : 'Unknown',
                    'required' => '5.7+ / 10.3+',
                    'status' => 'info',
                ],
                'web_server' => [
                    'label' => 'Web Server',
                    'value' => isset($_SERVER['SERVER_SOFTWARE']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'])) : 'Unknown',
                    'status' => 'info',
                ],
                'memory_limit' => [
                    'label' => 'PHP Memory Limit',
                    'value' => ini_get('memory_limit') ? ini_get('memory_limit') : 'Not set',
                    'status' => 'info',
                ],
                'max_execution_time' => [
                    'label' => 'Max Execution Time',
                    'value' => ini_get('max_execution_time') ? ini_get('max_execution_time') . 's' : 'Not set',
                    'status' => 'info',
                ],
            ],
            'foundation_extensions' => [
                'mysqli' => [
                    'label' => 'MySQLi Driver',
                    'available' => $mysqli_ok,
                    'status' => $mysqli_ok ? 'pass' : 'fail',
                    'message' => $mysqli_ok ? __('Available', 'wp-backup-migrator') : __('Required for database connectivity.', 'wp-backup-migrator'),
                ],
                'json' => [
                    'label' => 'JSON',
                    'available' => $json_ok,
                    'status' => $json_ok ? 'pass' : 'fail',
                    'message' => $json_ok ? __('Available', 'wp-backup-migrator') : __('Required for API transport.', 'wp-backup-migrator'),
                ],
            ],
            'backup_extensions' => [
                'mbstring' => [
                    'label' => 'Multibyte String (mbstring)',
                    'available' => $mbstring_ok,
                    'status' => $mbstring_ok ? 'pass' : 'warning',
                    'message' => $mbstring_ok ? __('Available', 'wp-backup-migrator') : __('Recommended for multibyte text handling in future migration and search-and-replace workflows.', 'wp-backup-migrator'),
                ],
                'zip' => [
                    'label' => 'ZipArchive Extension',
                    'available' => $zip_ok,
                    'status' => $zip_ok ? 'pass' : 'warning',
                    'message' => $zip_ok ? __('Available', 'wp-backup-migrator') : __('Required before building backup archives.', 'wp-backup-migrator'),
                ],
                'openssl' => [
                    'label' => 'OpenSSL',
                    'available' => $openssl_ok,
                    'status' => $openssl_ok ? 'pass' : 'warning',
                    'message' => $openssl_ok ? __('Available', 'wp-backup-migrator') : __('Required for token generation and checksums.', 'wp-backup-migrator'),
                ],
                'fileinfo' => [
                    'label' => 'Fileinfo',
                    'available' => $fileinfo_ok,
                    'status' => $fileinfo_ok ? 'pass' : 'warning',
                    'message' => $fileinfo_ok ? __('Available', 'wp-backup-migrator') : __('Required for safe file scanning.', 'wp-backup-migrator'),
                ],
            ],
            'optional_extensions' => [
                'zlib' => [
                    'label' => 'Zlib Compression',
                    'available' => $zlib_ok,
                    'status' => $zlib_ok ? 'pass' : 'info',
                    'message' => $zlib_ok ? __('Available', 'wp-backup-migrator') : __('Optional for gzip compression.', 'wp-backup-migrator'),
                ],
                'curl' => [
                    'label' => 'cURL Transport',
                    'available' => $curl_ok,
                    'status' => $curl_ok ? 'pass' : 'info',
                    'message' => $curl_ok ? __('Available', 'wp-backup-migrator') : __('Optional for outbound HTTP.', 'wp-backup-migrator'),
                ],
            ],
        ];
    }
}
