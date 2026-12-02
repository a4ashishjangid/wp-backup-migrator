<?php

namespace WBM\Core;

use WBM\Storage\Schema;

defined('ABSPATH') || exit;

/**
 * Structured logger for WP Backup & Migrator.
 *
 * Persists log events to {prefix}wbm_logs with secret redaction and level filtering.
 */
class Logger
{
    const LEVEL_DEBUG   = 'debug';
    const LEVEL_INFO    = 'info';
    const LEVEL_WARNING = 'warning';
    const LEVEL_ERROR   = 'error';

    /**
     * Maximum single log file size before rotation (10 MB).
     */
    const MAX_LOG_FILE_BYTES = 10485760;

    /**
     * Allowed log operation types.
     */
    const ALLOWED_TYPES = ['backup', 'restore', 'installer'];

    /**
     * In-memory cache of job_id => operation type ('backup'|'restore').
     *
     * @var array<string, string>
     */
    private static $jobTypeCache = [];

    /**
     * Recursion guard for file logging.
     *
     * @var bool
     */
    private static $isWritingFile = false;

    /**
     * Numeric severity mapping for filtering.
     */
    private static $levelWeights = [
        self::LEVEL_DEBUG   => 100,
        self::LEVEL_INFO    => 200,
        self::LEVEL_WARNING => 300,
        self::LEVEL_ERROR   => 400,
    ];

    /**
     * Log a message with specified level and optional context.
     *
     * @param string      $level   Log severity level.
     * @param string      $message Human-readable message.
     * @param string|null $jobId   Associated job ID if applicable.
     * @param string|null $stage   Job stage if applicable.
     * @param array       $context Additional diagnostic context.
     * @return bool Whether the message was logged.
     */
    public static function log($level, $message, $jobId = null, $stage = null, array $context = [])
    {
        $minLevel = Settings::get('log_level', self::LEVEL_INFO);
        $minWeight = isset(self::$levelWeights[$minLevel]) ? self::$levelWeights[$minLevel] : 200;
        $currentWeight = isset(self::$levelWeights[$level]) ? self::$levelWeights[$level] : 200;

        if ($currentWeight < $minWeight) {
            return false;
        }

        $sanitizedMessage = self::redactSensitiveData((string) $message);
        $sanitizedContext = !empty($context) ? self::redactArray($context) : null;
        $normalizedLevel  = in_array($level, [self::LEVEL_DEBUG, self::LEVEL_INFO, self::LEVEL_WARNING, self::LEVEL_ERROR], true) ? $level : self::LEVEL_INFO;
        $normalizedJobId  = $jobId ? substr((string) $jobId, 0, 64) : null;
        $normalizedStage  = $stage ? substr((string) $stage, 0, 32) : null;
        $timestamp        = gmdate('Y-m-d H:i:s');

        $dbSuccess = false;
        try {
            global $wpdb;
            if ($wpdb && method_exists($wpdb, 'insert')) {
                $tableLogs = Schema::getTableName(Schema::TABLE_LOGS);

                // Ensure table exists before writing
                if (!Schema::verifyTablesExist()) {
                    Schema::install();
                }

                $result = $wpdb->insert(
                    $tableLogs,
                    [
                        'job_id'     => $normalizedJobId,
                        'level'      => $normalizedLevel,
                        'stage'      => $normalizedStage,
                        'message'    => $sanitizedMessage,
                        'context'    => $sanitizedContext !== null ? wp_json_encode($sanitizedContext) : null,
                        'created_at' => $timestamp,
                    ],
                    ['%s', '%s', '%s', '%s', '%s', '%s']
                );
                $dbSuccess = ($result !== false);
            }
        } catch (\Throwable $e) {
            $dbSuccess = false;
        }

        $fileSuccess = false;
        if ($normalizedJobId !== null && !self::$isWritingFile) {
            $opType = self::resolveJobOperationType($normalizedJobId, $normalizedStage);
            $fileSuccess = self::writeToFile($opType, $normalizedJobId, $normalizedLevel, $sanitizedMessage, $normalizedStage, $sanitizedContext, $timestamp);
        }

        return $dbSuccess || $fileSuccess;
    }

    public static function debug($message, $jobId = null, $stage = null, array $context = [])
    {
        return self::log(self::LEVEL_DEBUG, $message, $jobId, $stage, $context);
    }

    public static function info($message, $jobId = null, $stage = null, array $context = [])
    {
        return self::log(self::LEVEL_INFO, $message, $jobId, $stage, $context);
    }

    public static function warning($message, $jobId = null, $stage = null, array $context = [])
    {
        return self::log(self::LEVEL_WARNING, $message, $jobId, $stage, $context);
    }

    public static function error($message, $jobId = null, $stage = null, array $context = [])
    {
        return self::log(self::LEVEL_ERROR, $message, $jobId, $stage, $context);
    }

    /**
     * Get logs query with optional job ID filter.
     *
     * @param string|null $jobId
     * @param int         $limit
     * @param int         $offset
     * @return array
     */
    public static function getLogs($jobId = null, $limit = 50, $offset = 0)
    {
        global $wpdb;
        $tableLogs = Schema::getTableName(Schema::TABLE_LOGS);

        $limit = max(1, min(200, (int) $limit));
        $offset = max(0, (int) $offset);

        if ($jobId) {
            $sql = $wpdb->prepare(
                "SELECT * FROM {$tableLogs} WHERE job_id = %s ORDER BY id DESC LIMIT %d OFFSET %d",
                $jobId,
                $limit,
                $offset
            );
        } else {
            $sql = $wpdb->prepare(
                "SELECT * FROM {$tableLogs} ORDER BY id DESC LIMIT %d OFFSET %d",
                $limit,
                $offset
            );
        }

        $rows = $wpdb->get_results($sql, ARRAY_A);
        if (!$rows) {
            return [];
        }

        foreach ($rows as &$row) {
            if (!empty($row['context'])) {
                $row['context'] = json_decode($row['context'], true);
            }
        }

        return $rows;
    }

    /**
     * Count total DB log entries (optionally filtered by job ID).
     *
     * @param string|null $jobId
     * @return int
     */
    public static function countLogs($jobId = null)
    {
        global $wpdb;
        $tableLogs = Schema::getTableName(Schema::TABLE_LOGS);
        if ($jobId) {
            return (int) $wpdb->get_var(
                $wpdb->prepare("SELECT COUNT(*) FROM {$tableLogs} WHERE job_id = %s", $jobId)
            );
        }
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tableLogs}");
    }

    /**
     * Prune logs older than a given number of days.
     *
     * @param int $days Default 14 days.
     * @return int Number of rows deleted.
     */
    public static function prune($days = 14)
    {
        global $wpdb;
        $tableLogs = Schema::getTableName(Schema::TABLE_LOGS);

        $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * 86400));
        return (int) $wpdb->query(
            $wpdb->prepare("DELETE FROM {$tableLogs} WHERE created_at < %s", $cutoff)
        );
    }

    /**
     * Redact sensitive credentials, salts, and tokens from log string.
     *
     * @param string $str
     * @return string
     */
    public static function redactSensitiveData($str)
    {
        if (!is_string($str) || $str === '') {
            return $str;
        }

        $sensitiveConstants = [
            'DB_PASSWORD',
            'AUTH_KEY',
            'SECURE_AUTH_KEY',
            'LOGGED_IN_KEY',
            'NONCE_KEY',
            'AUTH_SALT',
            'SECURE_AUTH_SALT',
            'LOGGED_IN_SALT',
            'NONCE_SALT',
        ];

        foreach ($sensitiveConstants as $constant) {
            if (defined($constant) && constant($constant) !== '') {
                $val = constant($constant);
                if (strlen($val) >= 4) {
                    $str = str_replace($val, '[REDACTED]', $str);
                }
            }
        }

        // Redact Authorization headers or password patterns
        $patterns = [
            '/(Authorization:\s*Bearer\s+)[A-Za-z0-9\-._~+\/]+=*/i' => '$1[REDACTED]',
            '/(Authorization:\s*Basic\s+)[A-Za-z0-9+\/=]+/i'        => '$1[REDACTED]',
            '/(password[\'"]?\s*[:=]\s*[\'"]?)[^\'",\s]+([\'"]?)/i'  => '$1[REDACTED]$2',
            '/(http_auth_password[\'"]?\s*[:=]\s*[\'"]?)[^\'",\s]+([\'"]?)/i' => '$1[REDACTED]$2',
            '/(db_password[\'"]?\s*[:=]\s*[\'"]?)[^\'",\s]+([\'"]?)/i' => '$1[REDACTED]$2',
        ];

        return preg_replace(array_keys($patterns), array_values($patterns), $str);
    }

    /**
     * Recursively redact an array before logging.
     *
     * @param array $arr
     * @return array
     */
    private static function redactArray(array $arr)
    {
        $clean = [];
        $sensitiveKeys = ['password', 'pass', 'pwd', 'token', 'secret', 'auth_key', 'nonce'];

        foreach ($arr as $k => $v) {
            $keyLower = strtolower((string) $k);
            if (in_array($keyLower, $sensitiveKeys, true)) {
                $clean[$k] = '[REDACTED]';
            } elseif (is_array($v)) {
                $clean[$k] = self::redactArray($v);
            } elseif (is_string($v)) {
                $clean[$k] = self::redactSensitiveData($v);
            } else {
                $clean[$k] = $v;
            }
        }

        return $clean;
    }

    /**
     * Register an in-memory operation type ('backup'|'restore') for a job ID.
     *
     * @param string $jobId
     * @param string $type
     * @return void
     */
    public static function setJobContext($jobId, $type)
    {
        $cleanId = self::sanitizeLogId($jobId);
        if ($cleanId !== null && in_array($type, ['backup', 'restore'], true)) {
            self::$jobTypeCache[$cleanId] = $type;
        }
    }

    /**
     * Resolve whether a job ID belongs to 'backup' or 'restore'.
     *
     * @param string      $jobId
     * @param string|null $stage
     * @return string 'backup'|'restore'
     */
    private static function resolveJobOperationType($jobId, $stage = null)
    {
        if (isset(self::$jobTypeCache[$jobId])) {
            return self::$jobTypeCache[$jobId];
        }

        try {
            global $wpdb;
            if ($wpdb && method_exists($wpdb, 'get_var')) {
                $tableJobs = Schema::getTableName(Schema::TABLE_JOBS);
                $suppress = $wpdb->suppress_errors(true);
                $jobType = $wpdb->get_var(
                    $wpdb->prepare("SELECT type FROM {$tableJobs} WHERE job_id = %s LIMIT 1", $jobId)
                );
                $wpdb->suppress_errors($suppress);
                if ($jobType === 'restore') {
                    self::$jobTypeCache[$jobId] = 'restore';
                    return 'restore';
                } elseif (!empty($jobType)) {
                    self::$jobTypeCache[$jobId] = 'backup';
                    return 'backup';
                }
            }
        } catch (\Throwable $e) {
            // Fall through to stage heuristic
        }

        if ($stage && in_array($stage, ['database_import', 'file_extraction', 'file_sync', 'post_checks'], true)) {
            return 'restore';
        }

        return 'backup';
    }

    /**
     * Validate and sanitize a log identifier (job ID or installer ID).
     *
     * @param mixed $id
     * @return string|null
     */
    public static function sanitizeLogId($id)
    {
        if (!is_string($id) && !is_int($id)) {
            return null;
        }
        $id = trim((string) $id);
        if (!preg_match('/^[a-zA-Z0-9_-]{4,64}$/', $id)) {
            return null;
        }
        return $id;
    }

    /**
     * Get the base protected logs directory.
     *
     * @return string
     */
    public static function getLogsBaseDirectory()
    {
        return Schema::ensureStorageDirectory() . '/logs';
    }

    /**
     * Resolve and strictly validate the canonical path for a log file.
     *
     * Prevents directory traversal, invalid types, and symlink escapes.
     *
     * @param string $type      'backup'|'restore'|'installer'
     * @param string $id        Sanitized job or installer ID
     * @param bool   $mustExist Whether the file must already exist on disk
     * @return string|null Canonical file path or null if invalid/unsafe/missing
     */
    public static function resolveLogFilePath($type, $id, $mustExist = false)
    {
        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            return null;
        }

        $cleanId = self::sanitizeLogId($id);
        if ($cleanId === null) {
            return null;
        }

        $baseLogsDir = self::getLogsBaseDirectory();
        if (!is_dir($baseLogsDir) || is_link($baseLogsDir)) {
            return null;
        }

        $realBase = realpath($baseLogsDir);
        if ($realBase === false) {
            return null;
        }

        $subdir = $realBase . DIRECTORY_SEPARATOR . $type;
        if (!is_dir($subdir)) {
            if ($mustExist) {
                return null;
            }
            @wp_mkdir_p($subdir);
        }

        if (is_link($subdir) || !is_dir($subdir)) {
            return null;
        }

        $realSubdir = realpath($subdir);
        if ($realSubdir === false || strpos($realSubdir, $realBase . DIRECTORY_SEPARATOR) !== 0) {
            return null;
        }

        if ($type === 'installer') {
            if (strpos($cleanId, 'boot_') === 0 || strpos($cleanId, 'installer_') === 0) {
                $filename = $cleanId . '.log';
            } else {
                $filename = 'installer_' . $cleanId . '.log';
            }
        } else {
            $filename = 'job_' . $cleanId . '.log';
        }

        $candidate = $realSubdir . DIRECTORY_SEPARATOR . $filename;

        if (file_exists($candidate) || is_link($candidate)) {
            if (is_link($candidate) || !is_file($candidate)) {
                return null;
            }
            $realFile = realpath($candidate);
            if ($realFile === false || strpos($realFile, $realSubdir . DIRECTORY_SEPARATOR) !== 0) {
                return null;
            }
            return $realFile;
        }

        return $mustExist ? null : $candidate;
    }

    /**
     * Check whether a log file exists for the given type and ID.
     *
     * @param string $type
     * @param string $id
     * @return bool
     */
    public static function logFileExists($type, $id)
    {
        return self::resolveLogFilePath($type, $id, true) !== null;
    }

    /**
     * Append a structured entry to the appropriate operation log file.
     *
     * Never throws or triggers recursive logging.
     *
     * @param string      $type
     * @param string      $id
     * @param string      $level
     * @param string      $message
     * @param string|null $stage
     * @param array|null  $context
     * @param string|null $timestamp
     * @return bool
     */
    public static function writeToFile($type, $id, $level, $message, $stage = null, $context = null, $timestamp = null)
    {
        if (self::$isWritingFile) {
            return false;
        }

        self::$isWritingFile = true;
        try {
            $filePath = self::resolveLogFilePath($type, $id, false);
            if ($filePath === null) {
                return false;
            }

            $parentDir = dirname($filePath);
            if (!is_dir($parentDir) || !is_writable($parentDir)) {
                return false;
            }

            // Rotate log file if it exceeds MAX_LOG_FILE_BYTES
            if (file_exists($filePath) && !is_link($filePath)) {
                $currentSize = @filesize($filePath);
                if ($currentSize !== false && $currentSize >= self::MAX_LOG_FILE_BYTES) {
                    $rotatedPath = substr($filePath, 0, -4) . '.1.log';
                    if (!is_link($rotatedPath)) {
                        @rename($filePath, $rotatedPath);
                    }
                }
            }

            $ts = $timestamp ?: gmdate('Y-m-d H:i:s');
            $lvl = strtoupper((string) $level);
            $stg = $stage ? '[' . $stage . '] ' : '';
            $ctx = ($context !== null && $context !== []) ? ' ' . wp_json_encode($context) : '';
            $line = "[{$ts} UTC] [{$lvl}] {$stg}{$message}{$ctx}\n";

            $fp = @fopen($filePath, 'ab');
            if (!$fp) {
                return false;
            }

            $written = false;
            if (@flock($fp, LOCK_EX)) {
                $bytes = @fwrite($fp, $line);
                @fflush($fp);
                @flock($fp, LOCK_UN);
                $written = ($bytes !== false && $bytes > 0);
            }
            @fclose($fp);

            return $written;
        } catch (\Throwable $e) {
            return false;
        } finally {
            self::$isWritingFile = false;
        }
    }

    /**
     * List available operation log files without exposing server paths.
     *
     * @param string|null $filterType Optional filter: 'backup'|'restore'|'installer'
     * @return array
     */
    public static function listFileLogs($filterType = null)
    {
        $types = ($filterType && in_array($filterType, self::ALLOWED_TYPES, true))
            ? [$filterType]
            : self::ALLOWED_TYPES;

        $baseLogsDir = self::getLogsBaseDirectory();
        if (!is_dir($baseLogsDir) || is_link($baseLogsDir)) {
            return [];
        }
        $realBase = realpath($baseLogsDir);
        if ($realBase === false) {
            return [];
        }

        $items = [];
        foreach ($types as $type) {
            $subdir = $realBase . DIRECTORY_SEPARATOR . $type;
            if (!is_dir($subdir) || is_link($subdir)) {
                continue;
            }
            $realSubdir = realpath($subdir);
            if ($realSubdir === false || strpos($realSubdir, $realBase . DIRECTORY_SEPARATOR) !== 0) {
                continue;
            }

            $files = @scandir($realSubdir);
            if (!is_array($files)) {
                continue;
            }

            foreach ($files as $file) {
                if ($file === '.' || $file === '..' || substr($file, -4) !== '.log') {
                    continue;
                }
                // Skip rotated archive segments in primary listing
                if (substr($file, -6) === '.1.log') {
                    continue;
                }
                $fullPath = $realSubdir . DIRECTORY_SEPARATOR . $file;
                if (is_link($fullPath) || !is_file($fullPath)) {
                    continue;
                }

                $id = substr($file, 0, -4);
                if ($type !== 'installer' && strpos($id, 'job_') === 0) {
                    $id = substr($id, 4);
                }

                if (self::sanitizeLogId($id) === null) {
                    continue;
                }

                $mtime = (int) @filemtime($fullPath);
                $items[] = [
                    'id'          => $id,
                    'type'        => $type,
                    'filename'    => $file,
                    'size_bytes'  => (int) @filesize($fullPath),
                    'modified_at' => $mtime ? gmdate('Y-m-d H:i:s', $mtime) : '',
                    'mtime'       => $mtime,
                ];
            }
        }

        usort($items, function ($a, $b) {
            return $b['mtime'] <=> $a['mtime'];
        });

        foreach ($items as &$item) {
            unset($item['mtime']);
        }

        return $items;
    }

    /**
     * Read a bounded tail of a log file without loading arbitrarily large files into memory.
     *
     * @param string $type
     * @param string $id
     * @param int    $maxBytes Default 256 KB
     * @param int    $maxLines Default 1000 lines
     * @return array|null
     */
    public static function readLogFile($type, $id, $maxBytes = 262144, $maxLines = 1000)
    {
        $filePath = self::resolveLogFilePath($type, $id, true);
        if ($filePath === null || !is_readable($filePath)) {
            return null;
        }

        $fileSize = (int) @filesize($filePath);
        $maxBytes = max(1024, min(1048576, (int) $maxBytes));
        $maxLines = max(10, min(5000, (int) $maxLines));

        $fp = @fopen($filePath, 'rb');
        if (!$fp) {
            return null;
        }

        $truncated = false;
        if ($fileSize > $maxBytes) {
            $truncated = true;
            @fseek($fp, -$maxBytes, SEEK_END);
            // Discard partial first line
            @fgets($fp);
        }

        $content = '';
        while (!feof($fp)) {
            $chunk = @fread($fp, 8192);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $content .= $chunk;
        }
        @fclose($fp);

        $lines = explode("\n", rtrim($content, "\r\n"));
        if (count($lines) > $maxLines) {
            $truncated = true;
            $lines = array_slice($lines, -$maxLines);
        }

        return [
            'id'         => self::sanitizeLogId($id),
            'type'       => $type,
            'filename'   => basename($filePath),
            'size_bytes' => $fileSize,
            'truncated'  => $truncated,
            'content'    => implode("\n", $lines),
        ];
    }

    /**
     * Delete a specific job log file safely.
     *
     * @param string      $id
     * @param string|null $type
     * @return bool
     */
    public static function deleteLogFile($id, $type = null)
    {
        $types = $type ? [$type] : ['backup', 'restore', 'installer'];
        $deleted = false;
        foreach ($types as $t) {
            $filePath = self::resolveLogFilePath($t, $id, true);
            if ($filePath && @unlink($filePath)) {
                $deleted = true;
            }
            // Also remove rotated segment if present
            if ($filePath) {
                $rotated = substr($filePath, 0, -4) . '.1.log';
                if (file_exists($rotated) && !is_link($rotated)) {
                    @unlink($rotated);
                }
            }
        }
        return $deleted;
    }

    /**
     * Prune expired file logs older than $days, protecting active jobs and bounding deletions.
     *
     * @param int   $days         Retention age in days (default 14).
     * @param int   $limit        Maximum files to delete in one run.
     * @param array $activeJobIds Job IDs that must never be deleted.
     * @return array Summary ['deleted_count' => int, 'errors' => int]
     */
    public static function pruneFileLogs($days = 14, $limit = 50, array $activeJobIds = [])
    {
        $days = max(1, (int) $days);
        $limit = max(1, (int) $limit);
        $cutoff = time() - ($days * 86400);

        $activeLookup = array_flip(array_map('strval', $activeJobIds));
        $logs = self::listFileLogs();

        $deleted = 0;
        $errors = 0;

        foreach ($logs as $item) {
            if ($deleted >= $limit) {
                break;
            }
            $id = $item['id'];
            if (isset($activeLookup[$id])) {
                continue;
            }

            $filePath = self::resolveLogFilePath($item['type'], $id, true);
            if (!$filePath) {
                continue;
            }

            $mtime = @filemtime($filePath);
            if ($mtime !== false && $mtime < $cutoff) {
                if (@unlink($filePath)) {
                    $deleted++;
                    $rotated = substr($filePath, 0, -4) . '.1.log';
                    if (file_exists($rotated) && !is_link($rotated)) {
                        @unlink($rotated);
                    }
                } else {
                    $errors++;
                }
            }
        }

        return [
            'deleted_count' => $deleted,
            'errors'        => $errors,
        ];
    }
}
