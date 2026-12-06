<?php

namespace WBM\Restore;

use WBM\Core\Logger;
use WBM\Storage\Schema;

defined('ABSPATH') || exit;

/**
 * Controlled SQL import engine for WP Backup & Migrator database dumps.
 *
 * Processes SQL dumps in bounded, streaming chunks without loading the entire
 * file into memory. Correctly parses statements across chunk boundaries,
 * quoted strings, multiline values, escaped quotes, comments, and hex literals.
 */
class SqlImporter
{
    /**
     * Read buffer size in bytes (64 KB).
     */
    const CHUNK_SIZE = 65536;

    /**
     * Execute a time-bounded slice of SQL import.
     *
     * @param string     $sqlFilePath   Absolute path to database.sql file.
     * @param array      $cursor        Current import cursor ['offset' => int, 'statements' => int, ...].
     * @param float      $budgetSeconds Execution time budget in seconds.
     * @param string|null $jobId         Associated job ID for logging.
     * @return array Updated cursor and execution result.
     */
    public static function executeSlice($sqlFilePath, array $cursor = [], $budgetSeconds = 15.0, $jobId = null)
    {
        global $wpdb;

        if (!file_exists($sqlFilePath) || !is_readable($sqlFilePath)) {
            return [
                'success' => false,
                'done'    => false,
                'error'   => 'SQL dump file does not exist or is not readable: ' . basename($sqlFilePath),
                'cursor'  => $cursor,
            ];
        }

        $fileSize = (int) filesize($sqlFilePath);
        $offset = isset($cursor['offset']) ? (int) $cursor['offset'] : 0;
        $statementsCount = isset($cursor['statements']) ? (int) $cursor['statements'] : 0;
        $tablesImported = isset($cursor['tables_imported']) && is_array($cursor['tables_imported']) ? $cursor['tables_imported'] : [];

        if ($fileSize === 0) {
            return [
                'success' => true,
                'done'    => true,
                'cursor'  => [
                    'offset'          => 0,
                    'file_size'       => 0,
                    'statements'      => 0,
                    'tables_imported' => [],
                    'progress_pct'    => 100.0,
                ],
            ];
        }

        $fp = @fopen($sqlFilePath, 'rb');
        if (!$fp) {
            return [
                'success' => false,
                'done'    => false,
                'error'   => 'Failed to open SQL dump file handle.',
                'cursor'  => $cursor,
            ];
        }

        // Seek to last completed offset
        if ($offset > 0) {
            if (fseek($fp, $offset) !== 0) {
                fclose($fp);
                return [
                    'success' => false,
                    'done'    => false,
                    'error'   => "Failed to seek to byte offset {$offset} in SQL dump.",
                    'cursor'  => $cursor,
                ];
            }
        }

        // Ensure session foreign key checks and SQL mode are configured for this slice
        $wpdb->query('SET FOREIGN_KEY_CHECKS=0;');
        $wpdb->query('SET SQL_MODE="NO_AUTO_VALUE_ON_ZERO";');

        $startTime = microtime(true);
        $lastCompletedOffset = $offset;
        $currentBytePos = $offset;

        $inSingleQuote = false;
        $inDoubleQuote = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;
        $escapeNext = false;
        $pendingSingleQuote = false;
        $pendingDoubleQuote = false;

        $statementBuffer = '';
        $bufferStartOffset = $offset;
        $currentTable = isset($cursor['current_table']) ? (string) $cursor['current_table'] : '';
        $optionsTable = isset($wpdb->options) ? strtolower($wpdb->options) : strtolower($wpdb->prefix . 'options');

        // Plugin persistence tables to preserve
        $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);
        $tablePackages = Schema::getTableName(Schema::TABLE_PACKAGES);
        $tableLogs = Schema::getTableName(Schema::TABLE_LOGS);
        $protectedTables = [
            strtolower($tableJobs),
            strtolower($tablePackages),
            strtolower($tableLogs),
        ];

        try {
            while (!feof($fp)) {
                // Check time budget before reading next chunk (never yield mid-wp_options so WP-Cron can boot)
                $elapsedNow = microtime(true) - $startTime;
                $inOptionsTable = ($currentTable !== '' && strtolower($currentTable) === $optionsTable);
                if ($elapsedNow >= $budgetSeconds && $lastCompletedOffset > $offset && (!$inOptionsTable || $elapsedNow >= 45.0)) {
                    break;
                }

                $chunk = fread($fp, self::CHUNK_SIZE);
                if ($chunk === false || strlen($chunk) === 0) {
                    break;
                }

                $chunkLen = strlen($chunk);

                for ($i = 0; $i < $chunkLen; $i++) {
                    $char = $chunk[$i];
                    $currentBytePos++;

                    // 1. Line Comment Handling (-- or #)
                    if ($inLineComment) {
                        if ($char === "\n" || $char === "\r") {
                            $inLineComment = false;
                            // If statement buffer is only comments/whitespace, reset buffer start
                            if (trim($statementBuffer) === '') {
                                $statementBuffer = '';
                                $lastCompletedOffset = $currentBytePos;
                                $bufferStartOffset = $currentBytePos;
                            }
                        }
                        continue;
                    }

                    // 2. Block Comment Handling (/* ... */)
                    if ($inBlockComment) {
                        if ($char === '*' && ($i + 1 < $chunkLen) && $chunk[$i + 1] === '/') {
                            $inBlockComment = false;
                            $i++;
                            $currentBytePos++;
                            if (trim($statementBuffer) === '') {
                                $statementBuffer = '';
                                $lastCompletedOffset = $currentBytePos;
                                $bufferStartOffset = $currentBytePos;
                            }
                        }
                        continue;
                    }

                    // 3. String & Identifier Literal Handling
                    if ($inSingleQuote) {
                        if ($pendingSingleQuote) {
                            $pendingSingleQuote = false;
                            if ($char === "'") {
                                $statementBuffer .= "'";
                                continue;
                            }
                            $inSingleQuote = false;
                            // Fall through to process $char outside single quote
                        } else {
                            $statementBuffer .= $char;
                            if ($escapeNext) {
                                $escapeNext = false;
                                continue;
                            }
                            if ($char === '\\') {
                                if ($i + 1 < $chunkLen) {
                                    $i++;
                                    $currentBytePos++;
                                    $statementBuffer .= $chunk[$i];
                                } else {
                                    $escapeNext = true;
                                }
                            } elseif ($char === "'") {
                                if ($i + 1 < $chunkLen) {
                                    if ($chunk[$i + 1] === "'") {
                                        $i++;
                                        $currentBytePos++;
                                        $statementBuffer .= "'";
                                    } else {
                                        $inSingleQuote = false;
                                    }
                                } else {
                                    $pendingSingleQuote = true;
                                }
                            }
                            continue;
                        }
                    }

                    if ($inDoubleQuote) {
                        if ($pendingDoubleQuote) {
                            $pendingDoubleQuote = false;
                            if ($char === '"') {
                                $statementBuffer .= '"';
                                continue;
                            }
                            $inDoubleQuote = false;
                            // Fall through to process $char outside double quote
                        } else {
                            $statementBuffer .= $char;
                            if ($escapeNext) {
                                $escapeNext = false;
                                continue;
                            }
                            if ($char === '\\') {
                                if ($i + 1 < $chunkLen) {
                                    $i++;
                                    $currentBytePos++;
                                    $statementBuffer .= $chunk[$i];
                                } else {
                                    $escapeNext = true;
                                }
                            } elseif ($char === '"') {
                                if ($i + 1 < $chunkLen) {
                                    if ($chunk[$i + 1] === '"') {
                                        $i++;
                                        $currentBytePos++;
                                        $statementBuffer .= '"';
                                    } else {
                                        $inDoubleQuote = false;
                                    }
                                } else {
                                    $pendingDoubleQuote = true;
                                }
                            }
                            continue;
                        }
                    }

                    if ($inBacktick) {
                        $statementBuffer .= $char;
                        if ($char === '`') {
                            $inBacktick = false;
                        }
                        continue;
                    }

                    // 4. Comment Start Detection outside strings
                    if ($char === '#') {
                        $inLineComment = true;
                        continue;
                    }

                    if ($char === '-' && ($i + 1 < $chunkLen) && $chunk[$i + 1] === '-') {
                        // SQL standard line comment: -- followed by whitespace or EOF
                        $afterDash = ($i + 2 < $chunkLen) ? $chunk[$i + 2] : "\n";
                        if ($afterDash === ' ' || $afterDash === "\t" || $afterDash === "\n" || $afterDash === "\r") {
                            $inLineComment = true;
                            $i++;
                            $currentBytePos++;
                            continue;
                        }
                    }

                    if ($char === '/' && ($i + 1 < $chunkLen) && $chunk[$i + 1] === '*') {
                        // Check if MySQL conditional comment /*!40101 ... */
                        if ($i + 2 < $chunkLen && $chunk[$i + 2] === '!') {
                            // Conditional comment, keep as part of statement
                            $statementBuffer .= '/*';
                            $i++;
                            $currentBytePos++;
                            continue;
                        } else {
                            $inBlockComment = true;
                            $i++;
                            $currentBytePos++;
                            continue;
                        }
                    }

                    // 5. Quote Start Detection
                    if ($char === "'") {
                        $inSingleQuote = true;
                        $statementBuffer .= $char;
                        continue;
                    }

                    if ($char === '"') {
                        $inDoubleQuote = true;
                        $statementBuffer .= $char;
                        continue;
                    }

                    if ($char === '`') {
                        $inBacktick = true;
                        $statementBuffer .= $char;
                        continue;
                    }

                    // 6. Statement Delimiter (Semicolon)
                    if ($char === ';') {
                        $rawSql = trim($statementBuffer);
                        $statementBuffer = '';
                        $lastCompletedOffset = $currentBytePos;
                        $bufferStartOffset = $currentBytePos;

                        if ($rawSql !== '') {
                            // Filter statements affecting protected plugin tables
                            if (self::isProtectedTableStatement($rawSql, $protectedTables)) {
                                $shouldExecute = false;
                            } else {
                                $shouldExecute = true;
                            }

                            if ($shouldExecute) {
                                // Track table name if this creates/inserts into a table
                                if (preg_match('/(?:CREATE\s+TABLE|INSERT\s+INTO|DROP\s+TABLE\s+IF\s+EXISTS)\s+[`\'"]?([a-zA-Z0-9_]+)[`\'"]?/i', $rawSql, $tMatch)) {
                                    $tableName = $tMatch[1];
                                    $currentTable = $tableName;
                                    if (!in_array($tableName, $tablesImported, true)) {
                                        $tablesImported[] = $tableName;
                                    }
                                }

                                $result = $wpdb->query($rawSql);
                                if ($result === false && stripos((string) $wpdb->last_error, 'Duplicate entry') !== false && preg_match('/^INSERT\s+INTO\s+/i', $rawSql)) {
                                    Logger::warning("Duplicate key encountered during SQL import ({$wpdb->last_error}); retrying with REPLACE INTO.", $jobId, 'database_import');
                                    $replaceSql = preg_replace('/^INSERT\s+INTO\s+/i', 'REPLACE INTO ', $rawSql, 1);
                                    $result = $wpdb->query($replaceSql);
                                }
                                if ($result === false) {
                                    $dbError = $wpdb->last_error;
                                    Logger::error("Database import error: {$dbError}", $jobId, 'database_import', [
                                        'sql_snippet' => substr($rawSql, 0, 120),
                                        'byte_offset' => $lastCompletedOffset,
                                    ]);
                                    fclose($fp);
                                    return [
                                        'success' => false,
                                        'done'    => false,
                                        'error'   => 'SQL import query failed: ' . $dbError,
                                        'cursor'  => [
                                            'offset'          => $lastCompletedOffset,
                                            'file_size'       => $fileSize,
                                            'statements'      => $statementsCount,
                                            'tables_imported' => $tablesImported,
                                            'progress_pct'    => round(($lastCompletedOffset / max(1, $fileSize)) * 100, 1),
                                        ],
                                    ];
                                }
                            }

                            $statementsCount++;
                        }

                        // Check if time budget reached after completing a statement (never yield mid-wp_options)
                        $elapsedNow = microtime(true) - $startTime;
                        $inOptionsTable = ($currentTable !== '' && strtolower($currentTable) === $optionsTable);
                        if ($elapsedNow >= $budgetSeconds && (!$inOptionsTable || $elapsedNow >= 45.0)) {
                            break 2;
                        }

                        continue;
                    }

                    // Regular SQL character
                    $statementBuffer .= $char;
                }
            }

            // Check if EOF reached and no pending statement
            $isDone = feof($fp) && trim($statementBuffer) === '';
            if (feof($fp) && trim($statementBuffer) !== '') {
                // Execute trailing statement without semicolon if any
                $trailingSql = trim($statementBuffer);
                $statementBuffer = '';
                $result = $wpdb->query($trailingSql);
                if ($result !== false) {
                    $statementsCount++;
                }
                $lastCompletedOffset = $fileSize;
                $isDone = true;
            }

            $progressPct = $fileSize > 0 ? min(100.0, round(($lastCompletedOffset / $fileSize) * 100, 1)) : 100.0;
            if ($isDone) {
                $progressPct = 100.0;
                $lastCompletedOffset = $fileSize;
            }

            return [
                'success' => true,
                'done'    => $isDone,
                'cursor'  => [
                    'offset'          => $lastCompletedOffset,
                    'file_size'       => $fileSize,
                    'statements'      => $statementsCount,
                    'tables_imported' => $tablesImported,
                    'current_table'   => $currentTable,
                    'progress_pct'    => $progressPct,
                ],
            ];
        } finally {
            // Always restore session foreign key checks on slice yield, completion, or error
            $wpdb->query('SET FOREIGN_KEY_CHECKS=1;');

            if (is_resource($fp)) {
                fclose($fp);
            }
        }
    }

    /**
     * Check if a raw SQL statement targets a protected plugin table.
     *
     * Protects against DROP TABLE, CREATE TABLE, INSERT, REPLACE, UPDATE,
     * DELETE, TRUNCATE, ALTER TABLE, RENAME TABLE, and multi-table operations
     * across all quote styles, schema qualifications, comments, and whitespace variations.
     *
     * @param string $rawSql          Raw SQL statement text.
     * @param array  $protectedTables Lowercase list of table names to protect.
     * @return bool True if statement targets a protected table and must be blocked.
     */
    public static function isProtectedTableStatement($rawSql, array $protectedTables)
    {
        // 1. Unwrap MySQL conditional comments /*!12345 ... */ so their executable content is inspected
        $clean = preg_replace('/\/\*!\d*\s*(.*?)\s*\*+\//s', ' $1 ', $rawSql);
        // 2. Strip ordinary block comments /* ... */
        $clean = preg_replace('/\/\*.*?\*\//s', ' ', $clean);
        // 3. Strip line comments -- ... and # ...
        $clean = preg_replace('/(?:--[ \t][^\r\n]*|#[^\r\n]*)/m', ' ', $clean);
        $clean = trim($clean);

        if ($clean === '') {
            return false;
        }

        // 4. Fast verb check: does the statement begin with a DDL/DML mutation keyword?
        if (!preg_match('/^(?:DROP|CREATE|INSERT|REPLACE|UPDATE|DELETE|TRUNCATE|ALTER|RENAME)\b/i', $clean)) {
            return false;
        }

        // 5. Check each protected table identifier
        foreach ($protectedTables as $table) {
            $tableEscaped = preg_quote(strtolower($table), '/');

            // Matches:
            // - bare: wp_wbm_jobs
            // - quoted: `wp_wbm_jobs`, 'wp_wbm_jobs', "wp_wbm_jobs"
            // - schema qualified: `db`.`wp_wbm_jobs` or db.wp_wbm_jobs
            // - bounded by non-identifier characters on both sides
            $pattern = '/(?<![a-zA-Z0-9_$])(?:[`\'"]?[a-zA-Z0-9_$]+[`\'"]?\s*\.\s*)?[`\'"]?' . $tableEscaped . '[`\'"]?(?![a-zA-Z0-9_$])/i';

            if (preg_match($pattern, $clean)) {
                return true;
            }
        }

        return false;
    }
}
