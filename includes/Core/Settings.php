<?php

namespace WBM\Core;

defined('ABSPATH') || exit;

/**
 * Settings repository and validator for WP Backup & Migrator.
 */
class Settings
{
    const OPTION_NAME = 'wbm_settings';

    /**
     * Default configuration values.
     *
     * @var array
     */
    private static $defaults = [
        'storage_path'              => '', // Empty uses default wp-content/uploads/wbm-backups
        'worker_time_budget'        => 15.0, // Seconds (5 - 30)
        'server_throttle_ms'        => 0,    // Milliseconds delay between batch slices (0 - 500)
        'compression'               => 'deflate', // 'deflate' or 'store'
        'log_level'                 => 'info',    // 'debug', 'info', 'warning', 'error'
        'delete_data_on_uninstall'  => false,     // Safe by default: preserve all backups and tables on uninstall
        'http_auth_username'          => '',        // Optional HTTP Basic Auth username for loopback WP-Cron
        'http_auth_password'          => '',        // Encrypted HTTP Basic Auth password
        'notification_email'          => '',        // Comma-separated email address(es) for backup alerts
        'notify_on_scheduled_start'   => true,      // Send email when scheduled auto backup starts
        'notify_on_backup_failed'     => true,      // Send email when backup job fails
    ];

    /**
     * Get all settings with defaults applied.
     *
     * @return array
     */
    public static function getAll()
    {
        $saved = get_option(self::OPTION_NAME, []);
        if (!is_array($saved)) {
            $saved = [];
        }

        return wp_parse_args($saved, self::$defaults);
    }

    /**
     * Get a specific setting value.
     *
     * @param string $key
     * @param mixed  $default
     * @return mixed
     */
    public static function get($key, $default = null)
    {
        $all = self::getAll();
        if (array_key_exists($key, $all)) {
            return $all[$key];
        }
        return $default !== null ? $default : (isset(self::$defaults[$key]) ? self::$defaults[$key] : null);
    }

    /**
     * Update settings with validation.
     *
     * @param array $newSettings
     * @return array Updated settings array.
     */
    public static function update(array $newSettings)
    {
        $current = self::getAll();
        $sanitized = [];

        // Worker time budget
        if (isset($newSettings['worker_time_budget'])) {
            $budget = (float) $newSettings['worker_time_budget'];
            $sanitized['worker_time_budget'] = max(5.0, min(30.0, $budget));
        } else {
            $sanitized['worker_time_budget'] = $current['worker_time_budget'];
        }

        // Server throttle delay in milliseconds
        if (isset($newSettings['server_throttle_ms'])) {
            $throttle = (int) $newSettings['server_throttle_ms'];
            $sanitized['server_throttle_ms'] = max(0, min(500, $throttle));
        } else {
            $sanitized['server_throttle_ms'] = $current['server_throttle_ms'];
        }

        // Compression mode
        if (isset($newSettings['compression'])) {
            $comp = (string) $newSettings['compression'];
            $sanitized['compression'] = ($comp === 'store') ? 'store' : 'deflate';
        } else {
            $sanitized['compression'] = $current['compression'];
        }

        // Log level
        if (isset($newSettings['log_level'])) {
            $level = strtolower((string) $newSettings['log_level']);
            $validLevels = ['debug', 'info', 'warning', 'error'];
            $sanitized['log_level'] = in_array($level, $validLevels, true) ? $level : 'info';
        } else {
            $sanitized['log_level'] = $current['log_level'];
        }

        // Delete data on uninstall (explicit opt-in, default false)
        if (isset($newSettings['delete_data_on_uninstall'])) {
            $sanitized['delete_data_on_uninstall'] = (bool) $newSettings['delete_data_on_uninstall'];
        } else {
            $sanitized['delete_data_on_uninstall'] = $current['delete_data_on_uninstall'] ?? false;
        }

        // Storage path (optional custom path)
        if (isset($newSettings['storage_path'])) {
            $path = trim((string) $newSettings['storage_path']);
            if ($path === '') {
                $sanitized['storage_path'] = '';
            } else {
                // Must be an existing, writable directory
                if (is_dir($path) && is_writable($path)) {
                    $sanitized['storage_path'] = wp_normalize_path($path);
                } else {
                    $sanitized['storage_path'] = $current['storage_path'];
                }
            }
        } else {
            $sanitized['storage_path'] = $current['storage_path'];
        }

        // HTTP Basic Auth credentials (for loopback WP-Cron behind .htpasswd)
        if (!empty($newSettings['clear_http_auth'])) {
            $sanitized['http_auth_username'] = '';
            $sanitized['http_auth_password'] = '';
        } else {
            if (isset($newSettings['http_auth_username'])) {
                $sanitized['http_auth_username'] = sanitize_text_field(trim((string) $newSettings['http_auth_username']));
            } else {
                $sanitized['http_auth_username'] = $current['http_auth_username'] ?? '';
            }

            if (isset($newSettings['http_auth_password']) && $newSettings['http_auth_password'] !== '') {
                $sanitized['http_auth_password'] = self::encryptSecret((string) $newSettings['http_auth_password']);
            } else {
                $sanitized['http_auth_password'] = $current['http_auth_password'] ?? '';
            }
        }

        // Email notification settings
        if (isset($newSettings['notification_email'])) {
            $rawEmail = trim((string) $newSettings['notification_email']);
            if ($rawEmail === '') {
                $sanitized['notification_email'] = '';
            } else {
                $validEmails = Notifier::parseEmailList($rawEmail);
                $sanitized['notification_email'] = !empty($validEmails)
                    ? implode(', ', $validEmails)
                    : ($current['notification_email'] ?? '');
            }
        } else {
            $sanitized['notification_email'] = $current['notification_email'] ?? '';
        }

        if (isset($newSettings['notify_on_scheduled_start'])) {
            $sanitized['notify_on_scheduled_start'] = (bool) $newSettings['notify_on_scheduled_start'];
        } else {
            $sanitized['notify_on_scheduled_start'] = $current['notify_on_scheduled_start'] ?? true;
        }

        if (isset($newSettings['notify_on_backup_failed'])) {
            $sanitized['notify_on_backup_failed'] = (bool) $newSettings['notify_on_backup_failed'];
        } else {
            $sanitized['notify_on_backup_failed'] = $current['notify_on_backup_failed'] ?? true;
        }

        update_option(self::OPTION_NAME, $sanitized);
        return $sanitized;
    }

    /**
     * Get settings safe for REST API / UI consumption (password masked).
     *
     * @return array
     */
    public static function getPublicAll()
    {
        $all = self::getAll();
        $hasPassword = !empty($all['http_auth_password']);
        $all['http_auth_password'] = '';
        $all['has_http_auth_password'] = $hasPassword;
        return $all;
    }

    /**
     * Get decrypted HTTP Basic Auth credentials for same-site loopback requests.
     *
     * @return array{username: string, password: string}
     */
    public static function getHttpAuthCredentials()
    {
        $all = self::getAll();
        $username = isset($all['http_auth_username']) ? (string) $all['http_auth_username'] : '';
        $rawPass = isset($all['http_auth_password']) ? (string) $all['http_auth_password'] : '';
        $password = $rawPass !== '' ? self::decryptSecret($rawPass) : '';

        return [
            'username' => $username,
            'password' => $password,
        ];
    }

    /**
     * Encrypt a secret for storage in wp_options.
     *
     * @param string $plaintext
     * @return string
     */
    private static function encryptSecret($plaintext)
    {
        if ($plaintext === '') {
            return '';
        }
        if (function_exists('openssl_encrypt') && function_exists('wp_salt')) {
            $key = hash('sha256', wp_salt('auth'), true);
            $iv = openssl_random_pseudo_bytes(16);
            $cipher = openssl_encrypt($plaintext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
            if ($cipher !== false) {
                return 'enc:' . base64_encode($iv . $cipher);
            }
        }
        return 'b64:' . base64_encode($plaintext);
    }

    /**
     * Decrypt a stored secret.
     *
     * @param string $stored
     * @return string
     */
    private static function decryptSecret($stored)
    {
        if ($stored === '') {
            return '';
        }
        if (strpos($stored, 'enc:') === 0 && function_exists('openssl_decrypt') && function_exists('wp_salt')) {
            $raw = base64_decode(substr($stored, 4), true);
            if ($raw !== false && strlen($raw) > 16) {
                $key = hash('sha256', wp_salt('auth'), true);
                $iv = substr($raw, 0, 16);
                $cipher = substr($raw, 16);
                $plain = openssl_decrypt($cipher, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
                if ($plain !== false) {
                    return $plain;
                }
            }
            return '';
        }
        if (strpos($stored, 'b64:') === 0) {
            $decoded = base64_decode(substr($stored, 4), true);
            return $decoded !== false ? $decoded : '';
        }
        return $stored;
    }
}
