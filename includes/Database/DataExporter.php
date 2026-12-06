<?php

namespace WBM\Database;

defined('ABSPATH') || exit;

/**
 * Pure PHP Database Row Data Exporter.
 *
 * Implements column-type-aware SQL literal formatting, keyset pagination for single PK tables,
 * binary hex literals, exact string preservation (no numeric VARCHAR conversion), and direct streaming.
 */
class DataExporter
{
    /**
     * Default number of rows per query chunk.
     *
     * @var int
     */
    const DEFAULT_CHUNK_SIZE = 500;

    /**
     * Cache of column metadata for tables during export session.
     *
     * @var array<string, array>
     */
    private $columnMetaCache = [];

    /**
     * Export a bounded chunk of table rows to the SQL stream.
     *
     * Uses keyset pagination (WHERE pk > lastPk ORDER BY pk ASC) when a single primary key exists;
     * falls back to bounded LIMIT offset, chunkSize for composite or non-PK tables.
     *
     * @param resource $handle    Open writable file handle.
     * @param string   $tableName Sanitized table name.
     * @param int      $offset    Current row offset (used when keyset pagination is not possible).
     * @param int      $chunkSize Maximum rows in this chunk.
     * @param mixed    $lastPk    Last primary key value seen (for keyset pagination).
     * @return array ['rows_exported' => int, 'has_more' => bool, 'last_pk' => mixed]
     */
    public function exportTableChunk($handle, $tableName, $offset = 0, $chunkSize = self::DEFAULT_CHUNK_SIZE, $lastPk = null)
    {
        global $wpdb;

        if (!isset($wpdb) || !is_object($wpdb)) {
            return ['rows_exported' => 0, 'has_more' => false, 'last_pk' => null];
        }

        if (!preg_match('/^[a-zA-Z0-9_]+$/', $tableName)) {
            return ['rows_exported' => 0, 'has_more' => false, 'last_pk' => null];
        }

        $offset = max(0, (int) $offset);
        $chunkSize = max(50, min(2000, (int) $chunkSize));

        // Retrieve table column metadata and single PK if not cached.
        if (!isset($this->columnMetaCache[$tableName])) {
            $this->columnMetaCache[$tableName] = TableManager::getTableColumns($tableName);
        }

        $tableInfo = $this->columnMetaCache[$tableName];
        $columnsMeta = $tableInfo['columns'];
        $singlePk = $tableInfo['single_pk'];

        // Determine query: Keyset pagination vs Offset pagination.
        if ($singlePk !== null && isset($columnsMeta[$singlePk]) && ($lastPk !== null || $offset === 0)) {
            $pkMeta = $columnsMeta[$singlePk];
            if ($lastPk !== null) {
                $formattedLastPk = $this->formatSqlValue($lastPk, $pkMeta);
                $query = "SELECT * FROM `{$tableName}` WHERE `{$singlePk}` > {$formattedLastPk} ORDER BY `{$singlePk}` ASC LIMIT {$chunkSize}";
            } else {
                $query = "SELECT * FROM `{$tableName}` ORDER BY `{$singlePk}` ASC LIMIT {$chunkSize}";
            }
        } else {
            // Safe fallback pagination for tables without a single PK or when caller specifies offset without lastPk.
            $query = "SELECT * FROM `{$tableName}` LIMIT {$offset}, {$chunkSize}";
        }

        $rows = $wpdb->get_results($query, ARRAY_A);

        if (!is_array($rows) || empty($rows)) {
            if ($offset === 0 && $lastPk === null) {
                // Table is empty.
                fwrite($handle, "-- Table `{$tableName}` is empty (0 rows)\n\n");
            }
            return ['rows_exported' => 0, 'has_more' => false, 'last_pk' => $lastPk];
        }

        $rowCount = count($rows);

        // If at the beginning of the table, write table data header.
        if ($offset === 0 && $lastPk === null) {
            $tableHeader = "-- --------------------------------------------------------\n"
                . "-- Dumping data for table `{$tableName}`\n"
                . "-- --------------------------------------------------------\n\n";
            fwrite($handle, $tableHeader);
        }

        $columnNames = array_keys(reset($rows));
        $escapedColumns = array_map(function ($col) {
            return '`' . str_replace('`', '``', $col) . '`';
        }, $columnNames);
        $columnsSql = implode(', ', $escapedColumns);

        $rowSqlParts = [];
        $newLastPk = $lastPk;
        $optionsTable = isset($wpdb->options) ? $wpdb->options : (isset($wpdb->prefix) ? $wpdb->prefix . 'options' : 'wp_options');
        $isOptionsTable = (strtolower($tableName) === strtolower($optionsTable));

        foreach ($rows as $row) {
            if ($singlePk !== null && isset($row[$singlePk])) {
                $newLastPk = $row[$singlePk];
            }

            if ($isOptionsTable && isset($row['option_name']) && $this->isInternalPluginOption($row['option_name'])) {
                continue;
            }

            $valueParts = [];
            foreach ($columnNames as $col) {
                $val = array_key_exists($col, $row) ? $row[$col] : null;
                $colMeta = isset($columnsMeta[$col]) ? $columnsMeta[$col] : null;
                $valueParts[] = $this->formatSqlValue($val, $colMeta);
            }
            $rowSqlParts[] = '(' . implode(', ', $valueParts) . ')';
        }

        if (!empty($rowSqlParts)) {
            $insertSql = "INSERT INTO `{$tableName}` ({$columnsSql}) VALUES\n"
                . implode(",\n", $rowSqlParts) . ";\n\n";

            fwrite($handle, $insertSql);
        }

        $hasMore = $rowCount === $chunkSize;

        return [
            'rows_exported' => count($rowSqlParts),
            'has_more'      => $hasMore,
            'last_pk'       => $newLastPk,
        ];
    }

    /**
     * Check whether an option_name belongs to WP Backup & Migrator's internal state.
     *
     * @param string $optionName
     * @return bool
     */
    private function isInternalPluginOption($optionName)
    {
        $name = (string) $optionName;
        return (
            strpos($name, 'wbm_') === 0 ||
            strpos($name, '_transient_wbm_') === 0 ||
            strpos($name, '_transient_timeout_wbm_') === 0
        );
    }

    /**
     * Write database export footer to stream.
     *
     * @param resource $handle Open writable file handle.
     * @return bool
     */
    public function exportFooter($handle)
    {
        $footer = "SET FOREIGN_KEY_CHECKS=1;\n"
            . "-- ========================================================\n"
            . "-- WP Backup & Migrator Database Dump Completed\n"
            . "-- ========================================================\n";

        return fwrite($handle, $footer) !== false;
    }

    /**
     * Format a value for safe SQL insertion with column-type awareness.
     *
     * Guarantees:
     * - Strings (VARCHAR, TEXT) remain strings even if numeric ('00123' -> '00123').
     * - Binary columns (BLOB, BINARY, BIT) are serialized as 0x hex literals.
     * - Exact numerics and BIGINTs are output as numbers.
     * - Real SQL NULLs are output as NULL.
     *
     * @param mixed      $value      Value from database.
     * @param array|null $columnMeta Column metadata array from TableManager.
     * @return string Formatted SQL snippet.
     */
    public function formatSqlValue($value, $columnMeta = null)
    {
        if ($value === null) {
            return 'NULL';
        }

        // If column metadata is provided, format according to exact database type.
        if (is_array($columnMeta) && isset($columnMeta['category'])) {
            switch ($columnMeta['category']) {
                case 'binary':
                    // Always serialize binary types as hex literals.
                    return '0x' . bin2hex((string) $value);

                case 'numeric':
                    if ($value === '') {
                        return !empty($columnMeta['nullable']) ? 'NULL' : '0';
                    }
                    // For BIGINT, keep as string representation without float conversion.
                    return (string) $value;

                case 'string':
                default:
                    global $wpdb;
                    $str = (string) $value;
                    if (isset($wpdb) && is_object($wpdb) && method_exists($wpdb, '_real_escape')) {
                        $escaped = $wpdb->_real_escape($str);
                    } else {
                        $escaped = addslashes($str);
                    }
                    return "'" . $escaped . "'";
            }
        }

        // Fallback formatting if column metadata is not supplied.
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $str = (string) $value;
        if (strpos($str, "\0") !== false) {
            return '0x' . bin2hex($str);
        }

        global $wpdb;
        if (isset($wpdb) && is_object($wpdb) && method_exists($wpdb, '_real_escape')) {
            $escaped = $wpdb->_real_escape($str);
        } else {
            $escaped = addslashes($str);
        }

        return "'" . $escaped . "'";
    }
}
