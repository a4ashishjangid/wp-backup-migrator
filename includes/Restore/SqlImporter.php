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
        $sliceWarnings = isset($cursor['warnings']) && is_array($cursor['warnings']) ? $cursor['warnings'] : [];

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

        $capabilities = self::inspectServerCapabilities($wpdb);

        $startTime = microtime(true);
        $lastCompletedOffset = $offset;
        $currentBytePos = $offset;

        $inSingleQuote = false;
        $inDoubleQuote = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;
        $escapeNext = false;

        $statementBuffer = '';
        $carry = '';
        $delimiter = ';';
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
            while (!feof($fp) || $carry !== '') {
                // Check time budget before reading next chunk (never yield mid-wp_options so WP-Cron can boot)
                $elapsedNow = microtime(true) - $startTime;
                $inOptionsTable = ($currentTable !== '' && strtolower($currentTable) === $optionsTable);
                if ($elapsedNow >= $budgetSeconds && $lastCompletedOffset > $offset && (!$inOptionsTable || $elapsedNow >= 45.0)) {
                    break;
                }

                $chunk = !feof($fp) ? fread($fp, self::CHUNK_SIZE) : '';
                if ($chunk === false) {
                    break;
                }

                $data = $carry . $chunk;
                $carry = '';
                $atEof = feof($fp);

                // Hold back last 2 bytes when not at EOF so multi-char tokens (-- , /*, /*!, */, '', "")
                // never split across chunk boundaries during lookahead.
                if (!$atEof && strlen($data) > 2) {
                    $carry = substr($data, -2);
                    $data = substr($data, 0, -2);
                } elseif (!$atEof && strlen($data) <= 2) {
                    $carry = $data;
                    continue;
                }

                $chunkLen = strlen($data);
                if ($chunkLen === 0) {
                    break;
                }

                for ($i = 0; $i < $chunkLen; $i++) {
                    $char = $data[$i];
                    $currentBytePos++;

                    // 1. Line Comment Handling (-- or #)
                    if ($inLineComment) {
                        if ($char === "\n" || $char === "\r") {
                            $inLineComment = false;
                            if (trim($statementBuffer) === '') {
                                $statementBuffer = '';
                                $lastCompletedOffset = $currentBytePos;
                            }
                        }
                        continue;
                    }

                    // 2. Block Comment Handling (/* ... */)
                    if ($inBlockComment) {
                        if ($char === '*' && ($i + 1 < $chunkLen) && $data[$i + 1] === '/') {
                            $inBlockComment = false;
                            $i++;
                            $currentBytePos++;
                            if (trim($statementBuffer) === '') {
                                $statementBuffer = '';
                                $lastCompletedOffset = $currentBytePos;
                            }
                        }
                        continue;
                    }

                    // 3. String & Identifier Literal Handling
                    if ($inSingleQuote) {
                        $statementBuffer .= $char;
                        if ($escapeNext) {
                            $escapeNext = false;
                            continue;
                        }
                        if ($char === '\\') {
                            if ($i + 1 < $chunkLen) {
                                $i++;
                                $currentBytePos++;
                                $statementBuffer .= $data[$i];
                            } else {
                                $escapeNext = true;
                            }
                        } elseif ($char === "'") {
                            if ($i + 1 < $chunkLen && $data[$i + 1] === "'") {
                                $i++;
                                $currentBytePos++;
                                $statementBuffer .= "'";
                            } else {
                                $inSingleQuote = false;
                            }
                        }
                        continue;
                    }

                    if ($inDoubleQuote) {
                        $statementBuffer .= $char;
                        if ($escapeNext) {
                            $escapeNext = false;
                            continue;
                        }
                        if ($char === '\\') {
                            if ($i + 1 < $chunkLen) {
                                $i++;
                                $currentBytePos++;
                                $statementBuffer .= $data[$i];
                            } else {
                                $escapeNext = true;
                            }
                        } elseif ($char === '"') {
                            if ($i + 1 < $chunkLen && $data[$i + 1] === '"') {
                                $i++;
                                $currentBytePos++;
                                $statementBuffer .= '"';
                            } else {
                                $inDoubleQuote = false;
                            }
                        }
                        continue;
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

                    if ($char === '-' && ($i + 1 < $chunkLen) && $data[$i + 1] === '-') {
                        $afterDash = ($i + 2 < $chunkLen) ? $data[$i + 2] : "\n";
                        if ($afterDash === ' ' || $afterDash === "\t" || $afterDash === "\n" || $afterDash === "\r") {
                            $inLineComment = true;
                            $i++;
                            $currentBytePos++;
                            continue;
                        }
                    }

                    if ($char === '/' && ($i + 1 < $chunkLen) && $data[$i + 1] === '*') {
                        if ($i + 2 < $chunkLen && $data[$i + 2] === '!') {
                            // Conditional executable comment /*!40101 ... */: preserve inside statement
                            $statementBuffer .= '/*';
                            $i++;
                            $currentBytePos++;
                            continue;
                        }
                        $inBlockComment = true;
                        $i++;
                        $currentBytePos++;
                        continue;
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

                    // 6. Statement Delimiter Detection (supports custom DELIMITER directives)
                    $delimLen = strlen($delimiter);
                    $matchedDelim = false;
                    if ($delimLen === 1) {
                        $matchedDelim = ($char === $delimiter);
                    } elseif ($char === $delimiter[0] && ($i + $delimLen <= $chunkLen)) {
                        $matchedDelim = (substr($data, $i, $delimLen) === $delimiter);
                    }

                    if ($matchedDelim) {
                        if ($delimLen > 1) {
                            $i += ($delimLen - 1);
                            $currentBytePos += ($delimLen - 1);
                        }

                        $rawSql = trim($statementBuffer);
                        $statementBuffer = '';

                        if ($rawSql !== '') {
                            // Handle DELIMITER directive
                            if (preg_match('/^DELIMITER\s+(\S+)$/i', $rawSql, $dMatch)) {
                                $delimiter = $dMatch[1];
                                $lastCompletedOffset = $currentBytePos;
                                continue;
                            }

                            $execErr = null;
                            $stmtWarnings = [];
                            $executed = self::executeStatement(
                                $wpdb,
                                $rawSql,
                                $protectedTables,
                                $capabilities,
                                $tablesImported,
                                $currentTable,
                                $jobId,
                                $execErr,
                                $stmtWarnings
                            );
                            foreach ($stmtWarnings as $sw) {
                                if (!in_array($sw, $sliceWarnings, true)) {
                                    $sliceWarnings[] = $sw;
                                }
                            }

                            if (!$executed) {
                                Logger::error("Database import error: {$execErr}", $jobId, 'database_import', [
                                    'sql_snippet' => substr($rawSql, 0, 120),
                                    'byte_offset' => $lastCompletedOffset,
                                ]);
                                fclose($fp);
                                return [
                                    'success'  => false,
                                    'done'     => false,
                                    'error'    => $execErr,
                                    'warnings' => $sliceWarnings,
                                    'cursor'   => [
                                        'offset'          => $lastCompletedOffset,
                                        'file_size'       => $fileSize,
                                        'statements'      => $statementsCount,
                                        'tables_imported' => $tablesImported,
                                        'current_table'   => $currentTable,
                                        'warnings'        => $sliceWarnings,
                                        'progress_pct'    => round(($lastCompletedOffset / max(1, $fileSize)) * 100, 1),
                                    ],
                                ];
                            }

                            $statementsCount++;
                        }

                        $lastCompletedOffset = $currentBytePos;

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

                    // Handle DELIMITER directive terminated by newline when delimiter is non-standard
                    if (($char === "\n" || $char === "\r") && preg_match('/^DELIMITER\s+(\S+)$/i', trim($statementBuffer), $dMatch)) {
                        $delimiter = $dMatch[1];
                        $statementBuffer = '';
                        $lastCompletedOffset = $currentBytePos;
                    }
                }
            }

            // Check if EOF reached and handle any trailing statement without delimiter
            $isDone = feof($fp) && $carry === '' && trim($statementBuffer) === '';
            if (feof($fp) && $carry === '' && trim($statementBuffer) !== '') {
                $trailingSql = trim($statementBuffer);
                $statementBuffer = '';
                $execErr = null;
                $stmtWarnings = [];
                $executed = self::executeStatement(
                    $wpdb,
                    $trailingSql,
                    $protectedTables,
                    $capabilities,
                    $tablesImported,
                    $currentTable,
                    $jobId,
                    $execErr,
                    $stmtWarnings
                );
                foreach ($stmtWarnings as $sw) {
                    if (!in_array($sw, $sliceWarnings, true)) {
                        $sliceWarnings[] = $sw;
                    }
                }
                if (!$executed) {
                    Logger::error("Database import error (EOF statement): {$execErr}", $jobId, 'database_import', [
                        'sql_snippet' => substr($trailingSql, 0, 120),
                        'byte_offset' => $lastCompletedOffset,
                    ]);
                    fclose($fp);
                    return [
                        'success'  => false,
                        'done'     => false,
                        'error'    => $execErr,
                        'warnings' => $sliceWarnings,
                        'cursor'   => [
                            'offset'          => $lastCompletedOffset,
                            'file_size'       => $fileSize,
                            'statements'      => $statementsCount,
                            'tables_imported' => $tablesImported,
                            'current_table'   => $currentTable,
                            'warnings'        => $sliceWarnings,
                            'progress_pct'    => round(($lastCompletedOffset / max(1, $fileSize)) * 100, 1),
                        ],
                    ];
                }
                $statementsCount++;
                $lastCompletedOffset = $fileSize;
                $isDone = true;
            }

            $progressPct = $fileSize > 0 ? min(100.0, round(($lastCompletedOffset / $fileSize) * 100, 1)) : 100.0;
            if ($isDone) {
                $progressPct = 100.0;
                $lastCompletedOffset = $fileSize;
            }

            return [
                'success'  => true,
                'done'     => $isDone,
                'warnings' => $sliceWarnings,
                'cursor'   => [
                    'offset'          => $lastCompletedOffset,
                    'file_size'       => $fileSize,
                    'statements'      => $statementsCount,
                    'tables_imported' => $tablesImported,
                    'current_table'   => $currentTable,
                    'warnings'        => $sliceWarnings,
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

    /**
     * Inspect destination database server family, version, collations, and storage engines.
     *
     * @param object|null $db Database handle (defaults to global $wpdb).
     * @return array{family: string, version: string, collations: array<string, bool>, engines: array<string, bool>}
     */
    public static function inspectServerCapabilities($db = null)
    {
        if ($db === null) {
            global $wpdb;
            $db = $wpdb;
        }

        $version = is_object($db) && method_exists($db, 'get_var')
            ? (string) $db->get_var('SELECT VERSION()')
            : '';
        $family = (stripos($version, 'mariadb') !== false) ? 'mariadb' : 'mysql';

        $collations = [];
        if (is_object($db) && method_exists($db, 'get_results')) {
            $colRows = $db->get_results('SHOW COLLATION', ARRAY_A);
            if (is_array($colRows)) {
                foreach ($colRows as $r) {
                    if (!empty($r['Collation'])) {
                        $collations[strtolower((string) $r['Collation'])] = true;
                    }
                }
            }
        }

        $engines = [];
        if (is_object($db) && method_exists($db, 'get_results')) {
            $engRows = $db->get_results('SHOW ENGINES', ARRAY_A);
            if (is_array($engRows)) {
                foreach ($engRows as $r) {
                    $support = strtoupper((string) ($r['Support'] ?? ''));
                    if (!empty($r['Engine']) && ($support === 'YES' || $support === 'DEFAULT')) {
                        $engines[strtolower((string) $r['Engine'])] = true;
                    }
                }
            }
        }

        return [
            'family'     => $family,
            'version'    => $version,
            'collations' => $collations,
            'engines'    => $engines,
        ];
    }

    /**
     * Validate and adapt DDL statements for cross-engine compatibility.
     *
     * Maps only semantically safe collations supported by the destination server,
     * records explicit warnings for approximate UCA-version mappings, and fails
     * closed on unsupported collations or storage engines.
     *
     * @param string      $rawSql
     * @param array       $capabilities Output from inspectServerCapabilities().
     * @param string|null $error
     * @param array|null  $warnings     Optional array populated with compatibility warnings.
     * @return string|false Adapted SQL string, or false on incompatible schema requirement.
     */
    public static function adaptDdlForDestination($rawSql, array $capabilities, &$error = null, &$warnings = null)
    {
        $error = null;
        if (!is_array($warnings)) {
            $warnings = [];
        }
        $trimmed = ltrim((string) $rawSql);
        if (!preg_match('/^(?:CREATE\s+(?:TABLE|DATABASE)|ALTER\s+(?:TABLE|DATABASE)|SET\s+NAMES|\/\*!\d+\s+SET\s+NAMES)\b/i', $trimmed)) {
            return $rawSql;
        }

        $collations = isset($capabilities['collations']) && is_array($capabilities['collations']) ? $capabilities['collations'] : [];
        $engines = isset($capabilities['engines']) && is_array($capabilities['engines']) ? $capabilities['engines'] : [];
        $family = (string) ($capabilities['family'] ?? 'mysql');
        $version = (string) ($capabilities['version'] ?? 'unknown');

        // 1. Validate storage engine in CREATE/ALTER TABLE
        if (!empty($engines) && preg_match('/\bENGINE\s*=\s*[\'"]?([a-zA-Z0-9_]+)[\'"]?/i', $rawSql, $eMatch)) {
            $eng = strtolower($eMatch[1]);
            if (empty($engines[$eng])) {
                $error = "Unsupported storage engine '{$eMatch[1]}' on destination {$family} {$version}.";
                return false;
            }
        }

        // 2. Validate and classify collation mappings (exact vs approximate)
        $exactMap = [
            'utf8mb3_general_ci' => 'utf8_general_ci',
            'utf8mb3_unicode_ci' => 'utf8_unicode_ci',
            'utf8mb3_bin'        => 'utf8_bin',
        ];
        $approximateMap = [
            'utf8mb4_0900_ai_ci'    => ['utf8mb4_unicode_ci'],
            'utf8mb4_uca1400_ai_ci' => ['utf8mb4_unicode_ci'],
            'utf8mb3_uca1400_ai_ci' => ['utf8mb3_unicode_ci', 'utf8_unicode_ci'],
            'utf8_uca1400_ai_ci'    => ['utf8_unicode_ci', 'utf8mb3_unicode_ci'],
        ];

        $adapted = self::transformDdlOutsideLiteralsAndComments((string) $rawSql, static function (string $segment) use (
            $collations,
            $exactMap,
            $approximateMap,
            $family,
            $version,
            &$warnings,
            &$error
        ): string {
            if ($error !== null) {
                return $segment;
            }

            if (!empty($collations) && preg_match_all('/\bCOLLATE(?:\s*=|\s+)\s*[\'"]?([a-zA-Z0-9_]+)[\'"]?/i', $segment, $cMatches, PREG_SET_ORDER)) {
                foreach ($cMatches as $m) {
                    $origCol = $m[1];
                    $origLower = strtolower($origCol);
                    if (!empty($collations[$origLower])) {
                        continue;
                    }

                    $replacement = null;
                    if (isset($exactMap[$origLower]) && !empty($collations[$exactMap[$origLower]])) {
                        $replacement = $exactMap[$origLower];
                    } elseif (isset($approximateMap[$origLower])) {
                        foreach ((array) $approximateMap[$origLower] as $cand) {
                            if (!empty($collations[$cand])) {
                                $replacement = $cand;
                                $warnings[] = "Approximate collation mapping applied on {$family} {$version}: '{$origCol}' mapped to '{$replacement}' (Unicode UCA version/sorting semantics differ for supplementary or expansion characters).";
                                break;
                            }
                        }
                    }

                    if ($replacement === null) {
                        $error = "Unsupported collation '{$origCol}' on destination {$family} {$version}; no semantically safe mapping exists.";
                        return $segment;
                    }

                    $segment = preg_replace(
                        '/(\bCOLLATE(?:\s*=|\s+)\s*[\'"]?)' . preg_quote($origCol, '/') . '([\'"]?)/i',
                        '${1}' . $replacement . '${2}',
                        $segment
                    );
                }
            }

            // 3. Map utf8mb3 charset token only when destination lacks utf8mb3_* collations
            if (!empty($collations) && empty($collations['utf8mb3_general_ci']) && !empty($collations['utf8_general_ci'])) {
                $segment = preg_replace('/\b((?:CHARACTER\s+SET|CHARSET)(?:\s*=|\s+)|SET\s+NAMES\s+)utf8mb3\b/i', '${1}utf8', $segment);
            }

            return $segment;
        });

        if ($error !== null) {
            return false;
        }

        return $adapted;
    }

    /**
     * Apply a callback only to unquoted SQL segments, preserving string literals,
     * backticked identifiers, and SQL comments verbatim.
     *
     * @param string   $sql
     * @param callable $callback
     * @return string
     */
    private static function transformDdlOutsideLiteralsAndComments(string $sql, callable $callback): string
    {
        $len = strlen($sql);
        $out = '';
        $buf = '';
        $i = 0;

        while ($i < $len) {
            $ch = $sql[$i];
            $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

            // Single-quoted, double-quoted, or backticked token
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                if ($buf !== '') {
                    $out .= $callback($buf);
                    $buf = '';
                }
                $quote = $ch;
                $start = $i;
                $i++;
                while ($i < $len) {
                    $c = $sql[$i];
                    if ($quote !== '`' && $c === '\\') {
                        $i += 2;
                        continue;
                    }
                    if ($c === $quote) {
                        if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                            $i += 2;
                            continue;
                        }
                        $i++;
                        break;
                    }
                    $i++;
                }
                $out .= substr($sql, $start, $i - $start);
                continue;
            }

            // Line comment (-- or #)
            if (($ch === '-' && $next === '-') || $ch === '#') {
                if ($buf !== '') {
                    $out .= $callback($buf);
                    $buf = '';
                }
                $start = $i;
                $nl = strpos($sql, "\n", $i);
                $i = ($nl === false) ? $len : ($nl + 1);
                $out .= substr($sql, $start, $i - $start);
                continue;
            }

            // Block comment /* ... */ (skip inert comments; allow MySQL /*! executable comments to be transformed)
            if ($ch === '/' && $next === '*' && ($i + 2 >= $len || $sql[$i + 2] !== '!')) {
                if ($buf !== '') {
                    $out .= $callback($buf);
                    $buf = '';
                }
                $start = $i;
                $end = strpos($sql, '*/', $i + 2);
                $i = ($end === false) ? $len : ($end + 2);
                $out .= substr($sql, $start, $i - $start);
                continue;
            }

            $buf .= $ch;
            $i++;
        }

        if ($buf !== '') {
            $out .= $callback($buf);
        }

        return $out;
    }

    /**
     * Execute a single parsed SQL statement with protection, compatibility, and connection recovery.
     *
     * @param object      $db
     * @param string      $rawSql
     * @param array       $protectedTables
     * @param array       $capabilities
     * @param array       $tablesImported
     * @param string      $currentTable
     * @param string|null $jobId
     * @param string|null $error
     * @return bool
     */
    private static function executeStatement($db, $rawSql, array $protectedTables, array $capabilities, array &$tablesImported, &$currentTable, $jobId = null, &$error = null, array &$warnings = [])
    {
        $error = null;
        if (self::isProtectedTableStatement($rawSql, $protectedTables)) {
            return true;
        }

        $compatError = null;
        $compatWarnings = [];
        $sqlToRun = self::adaptDdlForDestination($rawSql, $capabilities, $compatError, $compatWarnings);
        if ($sqlToRun === false) {
            $error = $compatError ?: 'Incompatible SQL statement for destination server.';
            return false;
        }
        foreach ($compatWarnings as $cw) {
            if (!in_array($cw, $warnings, true)) {
                $warnings[] = $cw;
            }
            Logger::warning($cw, $jobId, 'database_import');
        }

        if (preg_match('/(?:CREATE\s+TABLE|INSERT\s+INTO|DROP\s+TABLE\s+IF\s+EXISTS)\s+[`\'"]?([a-zA-Z0-9_]+)[`\'"]?/i', $sqlToRun, $tMatch)) {
            $tableName = $tMatch[1];
            $currentTable = $tableName;
            if (!in_array($tableName, $tablesImported, true)) {
                $tablesImported[] = $tableName;
            }
        }

        $maxReconnects = 2;
        $attempt = 0;

        while (true) {
            $result = $db->query($sqlToRun);
            if ($result !== false) {
                return true;
            }

            $errInfo = self::getLastDbErrorInfo($db);
            $errno = $errInfo['errno'];
            $dbError = $errInfo['error'];

            if (stripos($dbError, 'Duplicate entry') !== false && preg_match('/^INSERT\s+INTO\s+/i', $sqlToRun)) {
                Logger::warning("Duplicate key encountered during SQL import ({$dbError}); retrying with REPLACE INTO.", $jobId, 'database_import');
                $replaceSql = preg_replace('/^INSERT\s+INTO\s+/i', 'REPLACE INTO ', $sqlToRun, 1);
                $repRes = $db->query($replaceSql);
                if ($repRes !== false) {
                    return true;
                }
                $errInfo = self::getLastDbErrorInfo($db);
                $errno = $errInfo['errno'];
                $dbError = $errInfo['error'];
            }

            if ($errno === 2006 || $errno === 2013) {
                if (!self::isSafeToRetryOnConnectionLoss($sqlToRun, $errno)) {
                    // Reconnect so session cleanup (FOREIGN_KEY_CHECKS=1) can still run, but fail closed.
                    self::reconnectDbSession($db);
                    $error = "Ambiguous execution outcome: MySQL connection lost (error {$errno}) during or after non-idempotent statement; automatic retry blocked to prevent duplicate rows, trigger re-execution, or auto-increment corruption: {$dbError}";
                    return false;
                }

                if ($attempt < $maxReconnects && self::reconnectDbSession($db)) {
                    $attempt++;
                    Logger::warning("Recoverable MySQL connection loss ({$errno}); reconnected and retrying safe statement (attempt {$attempt}).", $jobId, 'database_import');
                    continue;
                }

                $error = "MySQL connection lost (error {$errno}) and recovery failed after {$attempt} attempt(s): {$dbError}";
                return false;
            }

            $error = 'SQL import query failed: ' . $dbError;
            return false;
        }
    }

    /**
     * Extract MySQL error number and message from a wpdb-compatible database handle.
     *
     * @param object $db
     * @return array{errno: int, error: string}
     */
    private static function getLastDbErrorInfo($db)
    {
        $error = isset($db->last_error) ? (string) $db->last_error : '';
        $errno = 0;

        if (isset($db->dbh) && $db->dbh instanceof \mysqli) {
            $errno = (int) @mysqli_errno($db->dbh);
        }

        if ($errno === 0 && $error !== '') {
            if (stripos($error, 'server has gone away') !== false || preg_match('/\b2006\b/', $error)) {
                $errno = 2006;
            } elseif (stripos($error, 'Lost connection') !== false || preg_match('/\b2013\b/', $error)) {
                $errno = 2013;
            }
        }

        return ['errno' => $errno, 'error' => $error];
    }

    /**
     * Determine whether a statement is genuinely safe to retry after MySQL error 2006 or 2013.
     *
     * Because neither 2006 nor 2013 guarantees the server did not execute an already-dispatched
     * statement, only idempotent, trigger-free, auto-increment-free statements (SET, DROP TABLE IF EXISTS,
     * CREATE TABLE IF NOT EXISTS) may be replayed. DML (INSERT, REPLACE INTO, INSERT IGNORE, UPDATE,
     * DELETE) and non-idempotent DDL are never retried.
     *
     * @param string $sql
     * @param int    $errno
     * @return bool
     */
    public static function isSafeToRetryOnConnectionLoss($sql, $errno)
    {
        if ((int) $errno !== 2006 && (int) $errno !== 2013) {
            return false;
        }

        $trimmed = ltrim((string) $sql);
        return (bool) preg_match('/^(?:SET|DROP\s+TABLE\s+IF\s+EXISTS|CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS)\b/i', $trimmed);
    }

    /**
     * Re-establish database connection and restore import session settings.
     *
     * @param object $db
     * @return bool
     */
    private static function reconnectDbSession($db)
    {
        $connected = false;
        if (method_exists($db, 'check_connection')) {
            $connected = (bool) $db->check_connection(false);
        } elseif (method_exists($db, 'db_connect')) {
            $connected = (bool) $db->db_connect(false);
        }

        if ($connected && method_exists($db, 'query')) {
            $db->query('SET FOREIGN_KEY_CHECKS=0;');
            $db->query('SET SQL_MODE="NO_AUTO_VALUE_ON_ZERO";');
        }

        return $connected;
    }
}
