<?php

namespace WBM\Database;

defined('ABSPATH') || exit;

/**
 * Pure PHP Database Schema Exporter.
 *
 * Implements ADR-011 schema extraction: writes DROP TABLE IF EXISTS and CREATE TABLE
 * definitions for selected tables, terminated by the marker comment '-- WBM_TABLE_CREATION_END'.
 */
class SchemaExporter
{
    /**
     * Marker comment indicating end of table schema creations per ADR-011.
     *
     * @var string
     */
    const SCHEMA_END_MARKER = "-- WBM_TABLE_CREATION_END\n\n";

    /**
     * Export SQL file header.
     *
     * @param resource $handle Open writable file handle.
     * @param string   $dbName Current database name.
     * @return bool
     */
    public function exportHeader($handle, $dbName = '')
    {
        global $wpdb;
        $charset = !empty($wpdb->charset) ? $wpdb->charset : 'utf8mb4';
        $time = gmdate('Y-m-d H:i:s') . ' UTC';

        $header = "-- ========================================================\n"
            . "-- WP Backup & Migrator Database Dump\n"
            . "-- Generated: {$time}\n"
            . "-- Database: `{$dbName}`\n"
            . "-- ========================================================\n\n"
            . "SET FOREIGN_KEY_CHECKS=0;\n"
            . "SET SQL_MODE=\"NO_AUTO_VALUE_ON_ZERO\";\n"
            . "SET time_zone = \"+00:00\";\n"
            . "SET NAMES {$charset};\n\n";

        return fwrite($handle, $header) !== false;
    }

    /**
     * Export schema for a single table.
     *
     * @param resource $handle Open writable file handle.
     * @param string   $tableName Sanitized table name.
     * @return bool True on success, false on failure.
     */
    public function exportTableSchema($handle, $tableName)
    {
        global $wpdb;

        if (!isset($wpdb) || !is_object($wpdb)) {
            return false;
        }

        // Identifier safety check.
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $tableName)) {
            return false;
        }

        // Query CREATE TABLE statement.
        $createRow = $wpdb->get_row("SHOW CREATE TABLE `{$tableName}`", ARRAY_N);
        if (!is_array($createRow) || empty($createRow[1])) {
            return false;
        }

        $createSql = $createRow[1];

        $output = "-- --------------------------------------------------------\n"
            . "-- Table structure for table `{$tableName}`\n"
            . "-- --------------------------------------------------------\n\n"
            . "DROP TABLE IF EXISTS `{$tableName}`;\n"
            . $createSql . ";\n\n";

        return fwrite($handle, $output) !== false;
    }

    /**
     * Write schema completion marker comment.
     *
     * @param resource $handle Open writable file handle.
     * @return bool
     */
    public function exportSchemaEndMarker($handle)
    {
        return fwrite($handle, self::SCHEMA_END_MARKER) !== false;
    }
}
