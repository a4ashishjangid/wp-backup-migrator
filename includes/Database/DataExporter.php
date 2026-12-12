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
     * Default maximum byte size per generated INSERT statement (1 MiB).
     *
     * @var int
     */
    const DEFAULT_MAX_INSERT_BYTES = 1048576;

    /**
     * Cache of column metadata for tables during export session.
     *
     * @var array<string, array>
     */
    private $columnMetaCache = [];

    /**
     * Cached server max_allowed_packet in bytes.
     *
     * @var int|null
     */
    private $serverMaxPacket = null;

    /**
     * Export a bounded chunk of table rows to the SQL stream.
     *
     * Uses keyset pagination (WHERE pk > lastPk ORDER BY pk ASC) when a single primary key exists;
     * uses deterministic ORDER BY + LIMIT offset, chunkSize for composite or non-PK tables.
     * Splits multi-row INSERT statements to stay within the effective safe byte limit.
     *
     * @param resource $handle         Open writable file handle.
     * @param string   $tableName      Sanitized table name.
     * @param int      $offset         Current row offset (used when keyset pagination is not possible).
     * @param int      $chunkSize      Maximum rows in this chunk.
     * @param mixed    $lastPk         Last primary key value seen (for keyset pagination).
     * @param int|null $maxInsertBytes Optional configured INSERT byte cap (defaults to DEFAULT_MAX_INSERT_BYTES).
     * @return array ['rows_exported' => int, 'has_more' => bool, 'last_pk' => mixed]
     */
    public function exportTableChunk($handle, $tableName, $offset = 0, $chunkSize = self::DEFAULT_CHUNK_SIZE, $lastPk = null, $maxInsertBytes = null, $serverPacketOverride = null)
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
        $pkColumns = isset($tableInfo['pk_columns']) && is_array($tableInfo['pk_columns']) ? $tableInfo['pk_columns'] : [];
        $uniqueColumns = isset($tableInfo['unique_columns']) && is_array($tableInfo['unique_columns']) ? $tableInfo['unique_columns'] : [];
        $paginationWarning = null;

        // Determine query: Keyset pagination vs unique ordered OFFSET pagination vs best-effort fallback.
        if ($singlePk !== null && isset($columnsMeta[$singlePk]) && ($lastPk !== null || $offset === 0)) {
            $pkMeta = $columnsMeta[$singlePk];
            if ($lastPk !== null) {
                $formattedLastPk = $this->formatSqlValue($lastPk, $pkMeta);
                $query = "SELECT * FROM `{$tableName}` WHERE `{$singlePk}` > {$formattedLastPk} ORDER BY `{$singlePk}` ASC LIMIT {$chunkSize}";
            } else {
                $query = "SELECT * FROM `{$tableName}` ORDER BY `{$singlePk}` ASC LIMIT {$chunkSize}";
            }
        } else {
            // Prefer genuinely unique keys (composite PK or non-null UNIQUE index).
            if (!empty($pkColumns)) {
                $orderCols = $pkColumns;
            } elseif (!empty($uniqueColumns)) {
                $orderCols = $uniqueColumns;
            } else {
                // No primary or non-null unique key: order by all columns as best-effort and emit explicit warning.
                $orderCols = array_keys($columnsMeta);
                $paginationWarning = "Table `{$tableName}` has no primary or non-null unique key; completeness cannot be guaranteed across page boundaries if identical duplicate rows or concurrent writes occur.";
                if ($offset === 0 && class_exists('\WBM\Core\Logger')) {
                    \WBM\Core\Logger::warning($paginationWarning, null, 'database_export');
                }
            }

            $orderBySql = '';
            if (!empty($orderCols)) {
                $orderParts = array_map(function ($col) {
                    return '`' . str_replace('`', '``', $col) . '` ASC';
                }, $orderCols);
                $orderBySql = ' ORDER BY ' . implode(', ', $orderParts);
            }
            $query = "SELECT * FROM `{$tableName}`{$orderBySql} LIMIT {$offset}, {$chunkSize}";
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

        $serverSafeCap = $this->getServerSafePacketCap($serverPacketOverride);
        $configuredMaxBytes = $this->getConfiguredMaxInsertBytes($maxInsertBytes);
        $effectiveMaxBytes = ($serverSafeCap > 0) ? min($configuredMaxBytes, $serverSafeCap) : $configuredMaxBytes;
        $insertPrefix = "INSERT INTO `{$tableName}` ({$columnsSql}) VALUES\n";
        $prefixLen = strlen($insertPrefix);
        $batchParts = [];
        $batchBytes = $prefixLen;
        $rowsExported = 0;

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

            $tupleSql = '(' . implode(', ', $valueParts) . ')';
            $tupleLen = strlen($tupleSql);
            $singleRowStmtBytes = $prefixLen + $tupleLen + 3;

            // If a single row exceeds the effective server packet limit, fail explicitly rather than
            // emitting an unimportable statement or silently skipping/truncating the row.
            if ($serverSafeCap > 0 && $singleRowStmtBytes > $serverSafeCap) {
                if (!empty($batchParts)) {
                    fwrite($handle, $insertPrefix . implode(",\n", $batchParts) . ";\n\n");
                }
                return [
                    'success'            => false,
                    'rows_exported'      => $rowsExported,
                    'has_more'           => false,
                    'last_pk'            => $newLastPk,
                    'error'              => "Row in table `{$tableName}` requires {$singleRowStmtBytes} bytes, exceeding effective server packet limit ({$serverSafeCap} bytes).",
                    'pagination_warning' => $paginationWarning,
                ];
            }

            $sepLen = empty($batchParts) ? 0 : 2; // ",\n"

            // Flush current batch before exceeding the effective batch byte limit.
            // A single row larger than configuredMaxBytes (but <= serverSafeCap) is emitted intact.
            if (!empty($batchParts) && ($batchBytes + $sepLen + $tupleLen + 3) > $effectiveMaxBytes) {
                fwrite($handle, $insertPrefix . implode(",\n", $batchParts) . ";\n\n");
                $batchParts = [];
                $batchBytes = $prefixLen;
                $sepLen = 0;
            }

            $batchParts[] = $tupleSql;
            $batchBytes += $sepLen + $tupleLen;
            $rowsExported++;
        }

        if (!empty($batchParts)) {
            fwrite($handle, $insertPrefix . implode(",\n", $batchParts) . ";\n\n");
        }

        $hasMore = $rowCount === $chunkSize;

        return [
            'success'            => true,
            'rows_exported'      => $rowsExported,
            'has_more'           => $hasMore,
            'last_pk'            => $newLastPk,
            'error'              => null,
            'pagination_warning' => $paginationWarning,
        ];
    }

    /**
     * Compute configured INSERT statement byte limit.
     *
     * @param int|null $configuredMaxBytes
     * @return int
     */
    private function getConfiguredMaxInsertBytes($configuredMaxBytes = null)
    {
        $limit = ($configuredMaxBytes !== null && (int) $configuredMaxBytes > 0)
            ? (int) $configuredMaxBytes
            : self::DEFAULT_MAX_INSERT_BYTES;

        if (function_exists('apply_filters') && $configuredMaxBytes === null) {
            $limit = (int) apply_filters('wbm_export_max_insert_bytes', $limit);
        }

        return max(4096, $limit);
    }

    /**
     * Compute effective safe server max_allowed_packet cap (80% of server limit).
     *
     * @param int|null $serverPacketOverride
     * @return int 0 when server limit is unknown.
     */
    private function getServerSafePacketCap($serverPacketOverride = null)
    {
        global $wpdb;

        if ($serverPacketOverride !== null && (int) $serverPacketOverride > 0) {
            return max(1024, (int) floor((int) $serverPacketOverride * 0.8));
        }

        if ($this->serverMaxPacket === null && isset($wpdb) && is_object($wpdb) && method_exists($wpdb, 'get_var')) {
            $pkt = $wpdb->get_var('SELECT @@max_allowed_packet');
            $this->serverMaxPacket = ($pkt !== null && (int) $pkt > 0) ? (int) $pkt : 0;
        }

        if ($this->serverMaxPacket > 0) {
            return max(1024, (int) floor($this->serverMaxPacket * 0.8));
        }

        return 0;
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
                    // Empty non-null binary must emit '' (never invalid 0x).
                    $binStr = (string) $value;
                    if ($binStr === '') {
                        return "''";
                    }
                    // Always serialize non-empty binary types as hex literals.
                    return '0x' . bin2hex($binStr);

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
