<?php

namespace WBM\Database;

defined('ABSPATH') || exit;

/**
 * Database table discovery and validation manager.
 *
 * Discovers tables in the active WordPress database, identifies core vs custom tables,
 * evaluates views and storage metrics, and provides server-side table selection validation.
 */
class TableManager
{
    /**
     * Standard WordPress core table suffixes.
     *
     * @var string[]
     */
    const CORE_TABLE_SUFFIXES = [
        'commentmeta',
        'comments',
        'links',
        'options',
        'postmeta',
        'posts',
        'term_relationships',
        'term_taxonomy',
        'termmeta',
        'terms',
        'usermeta',
        'users',
    ];

    /**
     * Get list of standard WordPress core tables for the current prefix.
     *
     * @return string[]
     */
    public static function getCoreTableNames()
    {
        global $wpdb;
        $prefix = isset($wpdb->prefix) ? $wpdb->prefix : 'wp_';

        $tables = [];
        foreach (self::CORE_TABLE_SUFFIXES as $suffix) {
            $tables[] = $prefix . $suffix;
        }

        return $tables;
    }

    /**
     * Get internal WP Backup & Migrator database tables that must never be exported.
     *
     * @return string[]
     */
    public static function getInternalPluginTables()
    {
        if (class_exists('WBM\\Storage\\Schema')) {
            return [
                \WBM\Storage\Schema::getTableName(\WBM\Storage\Schema::TABLE_JOBS),
                \WBM\Storage\Schema::getTableName(\WBM\Storage\Schema::TABLE_PACKAGES),
                \WBM\Storage\Schema::getTableName(\WBM\Storage\Schema::TABLE_LOGS),
            ];
        }

        global $wpdb;
        $prefix = isset($wpdb->prefix) ? $wpdb->prefix : 'wp_';

        return [
            $prefix . 'wbm_jobs',
            $prefix . 'wbm_packages',
            $prefix . 'wbm_logs',
        ];
    }

    /**
     * Check whether a table belongs to WP Backup & Migrator's internal state.
     *
     * @param string $tableName
     * @return bool
     */
    public static function isInternalPluginTable($tableName)
    {
        $needle = strtolower((string) $tableName);
        foreach (self::getInternalPluginTables() as $internal) {
            if (strtolower($internal) === $needle) {
                return true;
            }
        }

        return false;
    }

    /**
     * Discover all tables in the current WordPress database.
     *
     * @param bool $includeInternal Whether to include internal WBM state tables.
     * @return array[] Array of table metadata arrays.
     */
    public static function discoverTables($includeInternal = false)
    {
        global $wpdb;

        if (!isset($wpdb) || !is_object($wpdb)) {
            return [];
        }

        $coreTables = self::getCoreTableNames();
        $wpPrefix = isset($wpdb->prefix) ? $wpdb->prefix : 'wp_';

        // 1. Query full table types (BASE TABLE vs VIEW).
        $fullTables = $wpdb->get_results('SHOW FULL TABLES', ARRAY_N);
        $views = [];
        if (is_array($fullTables)) {
            foreach ($fullTables as $row) {
                if (isset($row[0], $row[1]) && strtoupper($row[1]) === 'VIEW') {
                    $views[] = $row[0];
                }
            }
        }

        // 2. Query table status for row counts, engines, sizes, and collations.
        $statusRows = $wpdb->get_results('SHOW TABLE STATUS', ARRAY_A);
        $tables = [];

        if (is_array($statusRows)) {
            foreach ($statusRows as $row) {
                $tableName = isset($row['Name']) ? $row['Name'] : '';
                if ($tableName === '') {
                    continue;
                }

                if (!$includeInternal && self::isInternalPluginTable($tableName)) {
                    continue;
                }

                $isView = in_array($tableName, $views, true) || (isset($row['Engine']) && $row['Engine'] === null);
                $isCore = in_array($tableName, $coreTables, true);
                $hasPrefix = strpos($tableName, $wpPrefix) === 0;

                $dataLength = isset($row['Data_length']) ? (float) $row['Data_length'] : 0.0;
                $indexLength = isset($row['Index_length']) ? (float) $row['Index_length'] : 0.0;
                $rows = isset($row['Rows']) ? (int) $row['Rows'] : 0;

                $tables[] = [
                    'name'            => $tableName,
                    'is_core'         => $isCore,
                    'is_view'         => $isView,
                    'has_prefix'      => $hasPrefix,
                    'engine'          => isset($row['Engine']) ? (string) $row['Engine'] : '',
                    'rows_estimated'  => $rows,
                    'data_size_bytes' => $dataLength,
                    'index_size_bytes'=> $indexLength,
                    'total_size_bytes'=> $dataLength + $indexLength,
                    'collation'       => isset($row['Collation']) ? (string) $row['Collation'] : '',
                ];
            }
        }

        return $tables;
    }

    /**
     * Validate and sanitize requested table names against discovered supported base tables.
     *
     * Never trusts raw client input. Rejects views, nonexistent tables, and SQL injection strings.
     *
     * @param array $requestedTables List of table names submitted by client.
     * @return string[] Array of valid, existing base table names.
     */
    public static function validateTables(array $requestedTables)
    {
        $discovered = self::discoverTables();
        $supportedBaseTables = [];

        foreach ($discovered as $table) {
            // Only base tables are supported for standard export; views are excluded.
            if (!$table['is_view']) {
                $supportedBaseTables[] = $table['name'];
            }
        }

        $valid = [];
        foreach ($requestedTables as $table) {
            if (!is_string($table)) {
                continue;
            }

            $table = trim($table);

            // Table identifier safety: alphanumeric and underscores only.
            if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
                continue;
            }

            // Never export internal WP Backup & Migrator tables (jobs, packages, logs).
            if (self::isInternalPluginTable($table)) {
                continue;
            }

            // Must strictly exist in discovered base tables for the active database.
            if (in_array($table, $supportedBaseTables, true)) {
                $valid[] = $table;
            }
        }

        return $valid;
    }

    /**
     * Get detailed column metadata and primary key information for a table.
     *
     * Used by DataExporter to enforce column-type-aware SQL literal formatting
     * and keyset pagination.
     *
     * @param string $tableName
     * @return array ['columns' => array, 'single_pk' => string|null]
     */
    public static function getTableColumns($tableName)
    {
        global $wpdb;

        if (!preg_match('/^[a-zA-Z0-9_]+$/', $tableName)) {
            return ['columns' => [], 'single_pk' => null, 'pk_columns' => [], 'unique_columns' => []];
        }

        $rows = $wpdb->get_results("SHOW COLUMNS FROM `{$tableName}`", ARRAY_A);
        if (!is_array($rows) || empty($rows)) {
            return ['columns' => [], 'single_pk' => null, 'pk_columns' => [], 'unique_columns' => []];
        }

        $columns = [];
        $primaryKey = null;
        $pkColumns = [];
        $pkCount = 0;

        foreach ($rows as $row) {
            $name = $row['Field'];
            $type = strtolower($row['Type']);
            $isNullable = strtoupper($row['Null']) === 'YES';
            $isPri = strtoupper($row['Key']) === 'PRI';

            if ($isPri) {
                $primaryKey = $name;
                $pkColumns[] = $name;
                $pkCount++;
            }

            // Extract base data type (strip length, unsigned, zerofill, etc.)
            $baseType = preg_replace('/[\(\s].*$/', '', $type);

            $category = 'string';
            if (in_array($baseType, ['tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double', 'numeric', 'real'], true)) {
                $category = 'numeric';
            } elseif (in_array($baseType, ['blob', 'tinyblob', 'mediumblob', 'longblob', 'binary', 'varbinary', 'bit'], true)) {
                $category = 'binary';
            }

            $columns[$name] = [
                'type'     => $baseType,
                'category' => $category,
                'nullable' => $isNullable,
                'is_pk'    => $isPri,
            ];
        }

        $uniqueColumns = [];
        if ($pkCount !== 1 && empty($pkColumns)) {
            $idxRows = $wpdb->get_results("SHOW INDEX FROM `{$tableName}` WHERE Non_unique = 0", ARRAY_A);
            if (is_array($idxRows) && !empty($idxRows)) {
                $byIndex = [];
                $disqualified = [];
                foreach ($idxRows as $idx) {
                    $keyName = (string) ($idx['Key_name'] ?? '');
                    if ($keyName === '') {
                        continue;
                    }
                    // Reject prefix-based indexes (Sub_part > 0) and functional/expression indexes (empty Column_name or non-empty Expression).
                    $subPart = $idx['Sub_part'] ?? null;
                    $colName = (string) ($idx['Column_name'] ?? '');
                    $expr = $idx['Expression'] ?? null;
                    if (
                        ($subPart !== null && $subPart !== '' && (int) $subPart > 0)
                        || $colName === ''
                        || ($expr !== null && $expr !== '')
                    ) {
                        $disqualified[$keyName] = true;
                        continue;
                    }
                    $seq = (int) ($idx['Seq_in_index'] ?? 0);
                    $byIndex[$keyName][$seq] = $colName;
                }
                foreach ($byIndex as $keyName => $colsBySeq) {
                    if (!empty($disqualified[$keyName])) {
                        continue;
                    }
                    ksort($colsBySeq);
                    $allNotNull = true;
                    foreach ($colsBySeq as $c) {
                        if (!isset($columns[$c]) || !empty($columns[$c]['nullable'])) {
                            $allNotNull = false;
                            break;
                        }
                    }
                    if ($allNotNull && !empty($colsBySeq)) {
                        $uniqueColumns = array_values($colsBySeq);
                        break;
                    }
                }
            }
        }

        return [
            'columns'        => $columns,
            'single_pk'      => ($pkCount === 1) ? $primaryKey : null,
            'pk_columns'     => $pkColumns,
            'unique_columns' => $uniqueColumns,
        ];
    }
}
