<?php
/**
 * Database Search and Replace Engine
 *
 * Coordinates table discovery, column type inspection, dry-run previews,
 * and chunked, serialization-safe database search & replace across
 * WordPress database tables while strictly protecting WBM persistence tables.
 *
 * @package WP_Backup_Migrator
 * @subpackage Migration
 */

namespace WBM\Migration;

use WBM\Storage\Schema;

defined('ABSPATH') || exit;

class SearchReplaceEngine
{
    /**
     * Optional custom mysqli connection (e.g. for standalone installer).
     * @var \mysqli|null
     */
    private $mysqli;

    /**
     * Constructor.
     *
     * @param \mysqli|null $mysqli Optional mysqli instance. If null, uses global $wpdb.
     */
    public function __construct($mysqli = null)
    {
        $this->mysqli = $mysqli;
    }

    /**
     * Execute a SQL query and return results as associative arrays.
     *
     * @param string $query
     * @return array
     */
    private function queryRows(string $query): array
    {
        if ($this->mysqli instanceof \mysqli) {
            $res = $this->mysqli->query($query);
            if (!$res || !($res instanceof \mysqli_result)) {
                return [];
            }
            $rows = [];
            while ($row = $res->fetch_assoc()) {
                $rows[] = $row;
            }
            $res->free();
            return $rows;
        }

        global $wpdb;
        $results = $wpdb->get_results($query, ARRAY_A);
        return is_array($results) ? $results : [];
    }

    /**
     * Execute a SQL statement without returning rows.
     *
     * @param string $query
     * @return bool
     */
    private function execute(string $query): bool
    {
        if ($this->mysqli instanceof \mysqli) {
            return (bool) $this->mysqli->query($query);
        }

        global $wpdb;
        return $wpdb->query($query) !== false;
    }

    /**
     * Escape string for SQL query.
     *
     * @param string $value
     * @return string
     */
    private function escape(string $value): string
    {
        if ($this->mysqli instanceof \mysqli) {
            return "'" . $this->mysqli->real_escape_string($value) . "'";
        }

        global $wpdb;
        return $wpdb->prepare('%s', $value);
    }

    /**
     * Get list of protected table names that must NEVER be modified.
     *
     * @return array
     */
    public static function getProtectedTables(): array
    {
        return [
            Schema::getTableName(Schema::TABLE_JOBS),
            Schema::getTableName(Schema::TABLE_PACKAGES),
            Schema::getTableName(Schema::TABLE_LOGS),
        ];
    }

    /**
     * Get eligible tables for search and replace.
     * Strictly filters out WBM persistence tables and temporary probe tables.
     *
     * @param string|null $prefix Optional prefix filter.
     * @return array
     */
    public function getEligibleTables(?string $prefix = null): array
    {
        $protected = self::getProtectedTables();
        $protectedMap = array_fill_keys($protected, true);

        $allTables = [];
        $rows = $this->queryRows("SHOW TABLES");

        foreach ($rows as $row) {
            $tableName = reset($row);
            if (!$tableName || !is_string($tableName)) {
                continue;
            }

            // Exclude protected WBM tables
            if (isset($protectedMap[$tableName])) {
                continue;
            }

            // Exclude probe tables
            if (strpos($tableName, 'wbm_probe_') !== false) {
                continue;
            }

            // If a prefix filter is provided, enforce it
            if (!empty($prefix) && strpos($tableName, $prefix) !== 0) {
                continue;
            }

            $allTables[] = $tableName;
        }

        return $allTables;
    }

    /**
     * Inspect a table and return its text-based columns and primary key.
     *
     * @param string $table
     * @return array ['text_columns' => string[], 'primary_key' => string|null]
     */
    public function getTableColumns(string $table): array
    {
        // Sanitize table identifier
        $cleanTable = preg_replace('/[^a-zA-Z0-9_$]/', '', $table);
        $rows = $this->queryRows("SHOW FULL COLUMNS FROM `{$cleanTable}`");

        $textColumns = [];
        $allColumns = [];
        $colTypes = [];
        $colNullable = [];
        $pkColumns = [];

        foreach ($rows as $col) {
            $field = $col['Field'] ?? '';
            $type = strtolower($col['Type'] ?? '');
            $key = $col['Key'] ?? '';
            $nullable = strtoupper((string) ($col['Null'] ?? '')) === 'YES';

            if ($field !== '') {
                $allColumns[] = $field;
                $colTypes[$field] = $type;
                $colNullable[$field] = $nullable;
            }

            if ($key === 'PRI' && $field !== '') {
                $pkColumns[] = $field;
            }

            // Target text-based columns
            if (
                strpos($type, 'char') !== false ||
                strpos($type, 'text') !== false
            ) {
                $textColumns[] = $field;
            }
        }

        $singlePk = (count($pkColumns) === 1) ? $pkColumns[0] : null;
        $uniqueColumns = [];
        if (empty($pkColumns) && !empty($allColumns)) {
            $idxRows = $this->queryRows("SHOW INDEX FROM `{$cleanTable}` WHERE Non_unique = 0");
            $byIndex = [];
            $disqualified = [];
            foreach ($idxRows as $idx) {
                $keyName = (string) ($idx['Key_name'] ?? '');
                if ($keyName === '') {
                    continue;
                }
                $subPart = $idx['Sub_part'] ?? null;
                $colName = (string) ($idx['Column_name'] ?? '');
                $expr = $idx['Expression'] ?? null;
                if (($subPart !== null && $subPart !== '' && (int) $subPart > 0) || $colName === '' || ($expr !== null && $expr !== '')) {
                    $disqualified[$keyName] = true;
                    continue;
                }
                $byIndex[$keyName][(int) ($idx['Seq_in_index'] ?? 0)] = $colName;
            }
            foreach ($byIndex as $keyName => $colsBySeq) {
                if (!empty($disqualified[$keyName])) {
                    continue;
                }
                ksort($colsBySeq);
                $allNotNull = true;
                foreach ($colsBySeq as $c) {
                    if (!isset($colNullable[$c]) || $colNullable[$c]) {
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

        return [
            'text_columns'   => $textColumns,
            'all_columns'    => $allColumns,
            'col_types'      => $colTypes,
            'primary_key'    => $singlePk,
            'pk_columns'     => $pkColumns,
            'unique_columns' => $uniqueColumns,
        ];
    }

    /**
     * Format a column value for SQL comparison, preserving string types (never casting string PKs to int).
     *
     * @param mixed  $val
     * @param string $colType
     * @return string
     */
    private function formatKeyLiteral($val, string $colType): string
    {
        $baseType = preg_replace('/[\(\s].*$/', '', strtolower($colType));
        if (in_array($baseType, ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'], true) && is_numeric($val)) {
            return (string) $val;
        }
        return $this->escape((string) $val);
    }

    /**
     * Perform a bounded dry-run preview across eligible tables.
     * Counts rows containing search terms without updating database rows.
     *
     * @param array $rawPairs Search => Replace mapping.
     * @param array $options Optional filters ('prefix' => string, 'tables' => array).
     * @return array
     */
    public function preview(array $rawPairs, array $options = []): array
    {
        $normalizedPairs = SerializationReplacer::normalizePairs($rawPairs);
        if (empty($normalizedPairs)) {
            return [
                'success'         => false,
                'error'           => 'No valid search and replace pairs provided.',
                'tables_count'    => 0,
                'matching_tables' => [],
                'total_matches'   => 0,
                'pairs'           => [],
            ];
        }

        $prefix = $options['prefix'] ?? null;
        $tables = !empty($options['tables']) ? (array) $options['tables'] : $this->getEligibleTables($prefix);

        $matchingTables = [];
        $totalMatches = 0;
        $searchKeys = array_keys($normalizedPairs);

        // Limit search keys in SQL query to primary non-escaped strings for preview performance
        $primaryKeys = array_slice($searchKeys, 0, 4);

        foreach ($tables as $table) {
            $cleanTable = preg_replace('/[^a-zA-Z0-9_$]/', '', $table);
            $info = $this->getTableColumns($cleanTable);
            $textCols = $info['text_columns'];

            if (empty($textCols)) {
                continue;
            }

            // Build WHERE clause
            $colWheres = [];
            foreach ($textCols as $col) {
                $cleanCol = preg_replace('/[^a-zA-Z0-9_$]/', '', $col);
                $keyWheres = [];
                foreach ($primaryKeys as $key) {
                    $keyWheres[] = "`{$cleanCol}` LIKE '%" . addcslashes($key, '%_\\') . "%'";
                }
                if (!empty($keyWheres)) {
                    $colWheres[] = '(' . implode(' OR ', $keyWheres) . ')';
                }
            }

            if (empty($colWheres)) {
                continue;
            }

            $whereSql = implode(' OR ', $colWheres);
            $countRes = $this->queryRows("SELECT COUNT(*) as `cnt` FROM `{$cleanTable}` WHERE {$whereSql}");
            $cnt = isset($countRes[0]['cnt']) ? (int) $countRes[0]['cnt'] : 0;

            if ($cnt > 0) {
                $matchingTables[$table] = [
                    'matches' => $cnt,
                    'columns' => $textCols,
                ];
                $totalMatches += $cnt;
            }
        }

        return [
            'success'         => true,
            'tables_count'    => count($tables),
            'matching_tables' => $matchingTables,
            'total_matches'   => $totalMatches,
            'pairs'           => $normalizedPairs,
        ];
    }

    /**
     * Execute a single bounded slice of search & replace.
     *
     * @param array $rawPairs Search => Replace pairs.
     * @param array $state Execution state (persisted between slices).
     * @param float $timeBudget Maximum seconds allowed per slice (default 4.5s).
     * @return array
     */
    public function runSlice(array $rawPairs, array $state = [], float $timeBudget = 4.5): array
    {
        $startTime = microtime(true);
        $normalizedPairs = SerializationReplacer::normalizePairs($rawPairs);

        if (empty($normalizedPairs)) {
            return [
                'success' => false,
                'error'   => 'No valid replacement pairs supplied.',
                'done'    => true,
            ];
        }

        // Initialize state if not present
        if (!isset($state['tables']) || !is_array($state['tables'])) {
            $prefix = $state['prefix'] ?? null;
            $state['tables'] = $this->getEligibleTables($prefix);
            $state['table_index'] = 0;
            $state['last_pk'] = null;
            $state['offset'] = 0;
            $state['tables_processed'] = 0;
            $state['rows_examined'] = 0;
            $state['rows_updated'] = 0;
            $state['cells_replaced'] = 0;
            $state['warnings'] = [];
        }

        $tables          = $state['tables'];
        $totalTables     = count($tables);
        $tableIndex      = (int) ($state['table_index'] ?? 0);
        $lastPk          = array_key_exists('last_pk', $state) ? $state['last_pk'] : null;
        $offset          = (int) ($state['offset'] ?? 0);
        $tablesProcessed = (int) ($state['tables_processed'] ?? 0);
        $rowsExamined    = (int) ($state['rows_examined'] ?? 0);
        $rowsUpdated     = (int) ($state['rows_updated'] ?? 0);
        $cellsReplaced   = (int) ($state['cells_replaced'] ?? 0);
        $warnings        = isset($state['warnings']) && is_array($state['warnings']) ? $state['warnings'] : [];

        $chunkSize = 250; // Bounded batch size

        while ($tableIndex < $totalTables && (microtime(true) - $startTime) < $timeBudget) {
            $table = $tables[$tableIndex];
            $cleanTable = preg_replace('/[^a-zA-Z0-9_$]/', '', $table);
            $colInfo = $this->getTableColumns($cleanTable);
            $textCols = $colInfo['text_columns'];
            $pk = $colInfo['primary_key'];
            $pkColumns = $colInfo['pk_columns'];
            $uniqueColumns = $colInfo['unique_columns'];
            $allColumns = $colInfo['all_columns'];
            $colTypes = $colInfo['col_types'];

            if (empty($textCols)) {
                $tableIndex++;
                $tablesProcessed++;
                $lastPk = null;
                $offset = 0;
                continue;
            }

            // Query batch of rows using keyset (single PK) or deterministic ORDER BY (composite/unique/full-row)
            if (!empty($pk)) {
                $cleanPk = preg_replace('/[^a-zA-Z0-9_$]/', '', $pk);
                if ($lastPk !== null) {
                    $escapedPk = $this->formatKeyLiteral($lastPk, $colTypes[$pk] ?? '');
                    $rows = $this->queryRows("SELECT * FROM `{$cleanTable}` WHERE `{$cleanPk}` > {$escapedPk} ORDER BY `{$cleanPk}` ASC LIMIT {$chunkSize}");
                } else {
                    $rows = $this->queryRows("SELECT * FROM `{$cleanTable}` ORDER BY `{$cleanPk}` ASC LIMIT {$chunkSize}");
                }
            } else {
                if (!empty($pkColumns)) {
                    $orderCols = $pkColumns;
                } elseif (!empty($uniqueColumns)) {
                    $orderCols = $uniqueColumns;
                } else {
                    // Order by non-text columns first so text replacements do not shift sort order across slices
                    $nonTextCols = array_values(array_diff($allColumns, $textCols));
                    $orderCols = array_merge($nonTextCols, $textCols);
                    if ($offset === 0) {
                        $warnMsg = "Table `{$cleanTable}` has no primary or non-null unique key; exact-once processing cannot be guaranteed across slice boundaries if duplicate rows exist or sorted text columns are modified.";
                        if (!in_array($warnMsg, $warnings, true)) {
                            $warnings[] = $warnMsg;
                        }
                    }
                }
                $orderParts = array_map(function ($c) {
                    return '`' . preg_replace('/[^a-zA-Z0-9_$]/', '', $c) . '` ASC';
                }, $orderCols);
                $orderSql = !empty($orderParts) ? (' ORDER BY ' . implode(', ', $orderParts)) : '';
                $rows = $this->queryRows("SELECT * FROM `{$cleanTable}`{$orderSql} LIMIT {$chunkSize} OFFSET {$offset}");
            }

            if (empty($rows)) {
                // Table finished
                $tableIndex++;
                $tablesProcessed++;
                $lastPk = null;
                $offset = 0;
                continue;
            }

            foreach ($rows as $row) {
                $rowsExamined++;
                $updates = [];

                foreach ($textCols as $col) {
                    if (!isset($row[$col]) || null === $row[$col]) {
                        continue;
                    }

                    $originalVal = $row[$col];
                    $replacedVal = SerializationReplacer::replace($originalVal, $normalizedPairs);

                    if ($replacedVal !== $originalVal) {
                        $updates[$col] = $replacedVal;
                        $cellsReplaced++;
                    }
                }

                if (!empty($updates)) {
                    $setParts = [];
                    foreach ($updates as $col => $val) {
                        $cleanCol = preg_replace('/[^a-zA-Z0-9_$]/', '', $col);
                        $escapedVal = $this->escape($val);
                        $setParts[] = "`{$cleanCol}` = {$escapedVal}";
                    }
                    $setSql = implode(', ', $setParts);

                    $whereCols = !empty($pkColumns) ? $pkColumns : (!empty($uniqueColumns) ? $uniqueColumns : $allColumns);
                    $whereParts = [];
                    foreach ($whereCols as $wCol) {
                        $cleanW = preg_replace('/[^a-zA-Z0-9_$]/', '', $wCol);
                        if (!array_key_exists($wCol, $row) || $row[$wCol] === null) {
                            $whereParts[] = "`{$cleanW}` IS NULL";
                        } else {
                            $whereParts[] = "`{$cleanW}` = " . $this->formatKeyLiteral($row[$wCol], $colTypes[$wCol] ?? '');
                        }
                    }

                    if (!empty($whereParts)) {
                        $whereSql = implode(' AND ', $whereParts);
                        $updateSql = "UPDATE `{$cleanTable}` SET {$setSql} WHERE {$whereSql} LIMIT 1";
                        if ($this->execute($updateSql)) {
                            $rowsUpdated++;
                        } else {
                            $warnings[] = "Failed to update row in table `{$cleanTable}`.";
                        }
                    }
                }

                if (!empty($pk) && array_key_exists($pk, $row)) {
                    $lastPk = $row[$pk];
                }
                $offset++;
            }
        }

        $isDone = ($tableIndex >= $totalTables);
        $progress = ($totalTables > 0) ? min(100, round(($tableIndex / $totalTables) * 100)) : 100;
        if ($isDone) {
            $progress = 100;
        }

        $state['table_index']      = $tableIndex;
        $state['last_pk']          = $lastPk;
        $state['offset']           = $offset;
        $state['tables_processed'] = $tablesProcessed;
        $state['rows_examined']    = $rowsExamined;
        $state['rows_updated']     = $rowsUpdated;
        $state['cells_replaced']   = $cellsReplaced;
        $state['warnings']         = $warnings;

        $currentTable = ($tableIndex < $totalTables) ? $tables[$tableIndex] : 'Completed';

        return [
            'success'          => true,
            'done'             => $isDone,
            'progress'         => $progress,
            'current_table'    => $currentTable,
            'tables_processed' => $tablesProcessed,
            'total_tables'     => $totalTables,
            'rows_examined'    => $rowsExamined,
            'rows_updated'     => $rowsUpdated,
            'cells_replaced'   => $cellsReplaced,
            'warnings'         => $warnings,
            'state'            => $state,
        ];
    }
}
