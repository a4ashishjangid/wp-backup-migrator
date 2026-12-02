<?php

namespace WBM\Storage;

use WBM\Core\Logger;
use WBM\Core\Settings;
use WBM\Archive\ArchiveEngine;

defined('ABSPATH') || exit;

/**
 * Package manager for managing completed backup packages and physical storage.
 */
class PackageManager
{
    /**
     * Get the canonical package directory path.
     *
     * @return string
     */
    public static function getPackageDirectory()
    {
        $customPath = Settings::get('storage_path');
        if (!empty($customPath) && is_dir($customPath) && is_writable($customPath)) {
            $baseDir = wp_normalize_path($customPath);
        } else {
            $baseDir = Schema::ensureStorageDirectory();
        }

        $packageDir = $baseDir . '/packages';
        if (!file_exists($packageDir)) {
            @wp_mkdir_p($packageDir);
        }

        return $packageDir;
    }

    /**
     * List completed packages from database.
     *
     * @param int $limit
     * @param int $offset
     * @return array
     */
    public static function listPackages($limit = 50, $offset = 0)
    {
        global $wpdb;
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);

        if (!Schema::verifyTablesExist()) {
            Schema::install();
        }

        $limit = max(1, min(100, (int) $limit));
        $offset = max(0, (int) $offset);

        $sql = $wpdb->prepare(
            "SELECT * FROM {$tablePackages} ORDER BY created_at DESC LIMIT %d OFFSET %d",
            $limit,
            $offset
        );

        $rows = $wpdb->get_results($sql, ARRAY_A);
        if (!$rows) {
            return [];
        }

        $packages = [];
        foreach ($rows as $row) {
            $packages[] = self::formatPackageResponse($row);
        }

        return $packages;
    }

    /**
     * Get a single package by its unique package_id.
     *
     * @param string $packageId
     * @return array|null
     */
    public static function getPackage($packageId)
    {
        global $wpdb;
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);

        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$tablePackages} WHERE package_id = %s", $packageId),
            ARRAY_A
        );

        if (!$row) {
            return null;
        }

        return self::formatPackageResponse($row);
    }

    /**
     * Get raw package record from DB (including internal file_path).
     *
     * @param string $packageId
     * @return array|null
     */
    public static function getRawPackage($packageId)
    {
        global $wpdb;
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);

        return $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$tablePackages} WHERE package_id = %s", $packageId),
            ARRAY_A
        );
    }

    /**
     * Register a completed package in the database.
     *
     * @param array $packageData
     * @return bool
     */
    public static function registerPackage(array $packageData)
    {
        global $wpdb;
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);

        if (!Schema::verifyTablesExist()) {
            Schema::install();
        }

        $insertData = [
            'package_id' => $packageData['package_id'],
            'job_id'     => $packageData['job_id'],
            'name'       => $packageData['name'],
            'type'       => $packageData['type'],
            'file_name'  => $packageData['file_name'],
            'file_path'  => $packageData['file_path'],
            'file_size'  => (int) $packageData['file_size'],
            'checksum'   => $packageData['checksum'],
            'manifest'   => !empty($packageData['manifest']) ? wp_json_encode($packageData['manifest']) : null,
            'is_valid'   => !empty($packageData['is_valid']) ? 1 : 0,
            'user_id'    => isset($packageData['user_id']) ? (int) $packageData['user_id'] : get_current_user_id(),
            'created_at' => !empty($packageData['created_at']) ? $packageData['created_at'] : gmdate('Y-m-d H:i:s'),
        ];

        $res = $wpdb->replace($tablePackages, $insertData);
        return $res !== false;
    }

    /**
     * Delete a package and remove its physical file safely.
     *
     * @param string $packageId
     * @return array ['success' => bool, 'error' => string|null]
     */
    public static function deletePackage($packageId)
    {
        global $wpdb;
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);
        $tableJobs     = Schema::getTableName(Schema::TABLE_JOBS);

        $package = self::getRawPackage($packageId);
        if (!$package) {
            return ['success' => false, 'error' => 'package_not_found'];
        }

        // Check if associated job is currently running or package is actively in use (e.g. restore/migration)
        $escapedPkgId = $wpdb->esc_like($packageId);
        $activeJob = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$tableJobs} WHERE (job_id = %s OR package_id = %s OR options LIKE %s) AND status IN ('queued', 'preflight', 'in_progress', 'cancel_requested')",
            $package['job_id'],
            $packageId,
            '%' . $escapedPkgId . '%'
        ));

        if ((int) $activeJob > 0) {
            return ['success' => false, 'error' => 'job_active'];
        }

        // Verify physical path is inside designated package directory
        $rawPackageDir = realpath(self::getPackageDirectory());
        $packageDir = $rawPackageDir ? rtrim($rawPackageDir, '/\\') . DIRECTORY_SEPARATOR : '';
        $realFile = realpath($package['file_path']);

        if ($realFile) {
            if (empty($packageDir) || strpos($realFile, $packageDir) !== 0) {
                Logger::error('Attempted to delete file outside package directory: ' . $realFile, $package['job_id']);
                return ['success' => false, 'error' => 'path_outside_directory'];
            }

            if (is_file($realFile)) {
                $unlinked = @unlink($realFile);
                if (!$unlinked && file_exists($realFile)) {
                    Logger::error('Failed to delete physical file: ' . $realFile, $package['job_id']);
                    return ['success' => false, 'error' => 'file_delete_failed'];
                }
            }
        }

        // Remove from database
        $wpdb->delete($tablePackages, ['package_id' => $packageId], ['%s']);

        Logger::info("Package {$packageId} ({$package['name']}) deleted.", $package['job_id']);

        return ['success' => true, 'error' => null];
    }

    /**
     * Calculate total storage usage by completed backup packages.
     *
     * @return array
     */
    public static function getStorageUsage()
    {
        global $wpdb;
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);

        if (!Schema::verifyTablesExist()) {
            return ['total_bytes' => 0, 'package_count' => 0];
        }

        $row = $wpdb->get_row(
            "SELECT COUNT(*) as package_count, SUM(file_size) as total_bytes FROM {$tablePackages}",
            ARRAY_A
        );

        return [
            'total_bytes'   => $row && $row['total_bytes'] !== null ? (float) $row['total_bytes'] : 0.0,
            'package_count' => $row ? (int) $row['package_count'] : 0,
        ];
    }

    /**
     * Format package row for REST response (stripping internal absolute filesystem paths).
     *
     * @param array $row
     * @return array
     */
    public static function formatPackageResponse(array $row)
    {
        $fileExists = !empty($row['file_path']) && file_exists($row['file_path']);

        return [
            'package_id'    => $row['package_id'],
            'job_id'        => $row['job_id'],
            'name'          => $row['name'],
            'type'          => $row['type'],
            'file_name'     => $row['file_name'],
            'file_size'     => (int) $row['file_size'],
            'checksum'      => $row['checksum'],
            'manifest'      => !empty($row['manifest']) ? json_decode($row['manifest'], true) : null,
            'is_valid'      => (bool) $row['is_valid'],
            'file_exists'   => $fileExists,
            'user_id'       => (int) $row['user_id'],
            'created_at'    => $row['created_at'],
            'has_log'       => Logger::logFileExists('backup', $row['job_id']),
        ];
    }
}
