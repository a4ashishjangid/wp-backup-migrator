<?php

namespace WBM\Jobs;

use WBM\Storage\Schema;

defined('ABSPATH') || exit;

/**
 * Two-tier concurrency lock for background backup jobs.
 *
 * Implements ADR-009:
 * 1. Primary: MySQL named lock (GET_LOCK)
 * 2. Fallback: Filesystem flock on dedicated lock file in .locks/
 */
class JobLock
{
    /**
     * @var string
     */
    private $jobId;

    /**
     * @var string
     */
    private $lockKey;

    /**
     * @var resource|null
     */
    private $fileHandle = null;

    /**
     * @var string|null
     */
    private $lockFilePath = null;

    /**
     * @var string|null 'mysql' or 'file'
     */
    private $lockMode = null;

    /**
     * Intra-process lock registry to prevent self-collision within the same PHP worker thread.
     *
     * @var array<string, bool>
     */
    private static $processLocks = [];

    /**
     * Constructor.
     *
     * @param string $jobId Unique job identifier.
     */
    public function __construct($jobId)
    {
        $this->jobId = (string) $jobId;
        $this->lockKey = 'wbm_job_' . md5($this->jobId);
    }

    /**
     * Attempt to acquire lock.
     *
     * @param int $timeoutSeconds Timeout in seconds (default 0 non-blocking).
     * @return bool True if acquired, false if already locked.
     */
    public function acquire($timeoutSeconds = 0)
    {
        // 1. Check intra-process registry first
        if (!empty(self::$processLocks[$this->lockKey])) {
            return false;
        }

        // 2. Try primary MySQL named lock
        global $wpdb;
        $mysqlResult = null;
        if ($wpdb && method_exists($wpdb, 'get_var')) {
            $suppress = $wpdb->suppress_errors(true);
            $query = $wpdb->prepare('SELECT GET_LOCK(%s, %d)', $this->lockKey, (int) $timeoutSeconds);
            $mysqlResult = $wpdb->get_var($query);
            $wpdb->suppress_errors($suppress);
        }

        if ($mysqlResult === '1' || $mysqlResult === 1) {
            $this->lockMode = 'mysql';
            self::$processLocks[$this->lockKey] = true;
            return true;
        }

        // MySQL explicitly reported the lock is held by another connection
        if ($mysqlResult === '0' || $mysqlResult === 0) {
            return false;
        }

        // 3. Fallback to filesystem flock only if MySQL named lock is unavailable/unsupported ($mysqlResult === null)
        $storageDir = Schema::ensureStorageDirectory();
        $locksDir = $storageDir . '/.locks';
        if (!is_dir($locksDir)) {
            @wp_mkdir_p($locksDir);
        }

        $this->lockFilePath = $locksDir . '/' . md5($this->jobId) . '.lock';
        $fp = @fopen($this->lockFilePath, 'c+');

        if (!$fp) {
            return false;
        }

        $flags = LOCK_EX | LOCK_NB;
        $acquired = @flock($fp, $flags);

        if (!$acquired) {
            @fclose($fp);
            return false;
        }

        // Check lock file timestamp for stale timeout (120 seconds)
        $content = @stream_get_contents($fp);
        $time = time();
        if (!empty($content)) {
            $lockData = json_decode($content, true);
            if (isset($lockData['time']) && ($time - (int)$lockData['time']) > 120) {
                // Stale lock detected, override timestamp
            }
        }

        @ftruncate($fp, 0);
        @rewind($fp);
        @fwrite($fp, wp_json_encode(['job_id' => $this->jobId, 'time' => $time, 'pid' => getmypid()]));
        @fflush($fp);

        $this->fileHandle = $fp;
        $this->lockMode = 'file';
        self::$processLocks[$this->lockKey] = true;

        return true;
    }

    /**
     * Release the lock safely.
     *
     * @return bool
     */
    public function release()
    {
        // Only the lock instance that actually acquired the lock may release it.
        if ($this->lockMode === null) {
            return false;
        }

        $released = true;

        try {
            if ($this->lockMode === 'mysql') {
                global $wpdb;
                if ($wpdb && method_exists($wpdb, 'get_var')) {
                    $suppress = $wpdb->suppress_errors(true);
                    $query = $wpdb->prepare('SELECT RELEASE_LOCK(%s)', $this->lockKey);
                    $res = $wpdb->get_var($query);
                    $wpdb->suppress_errors($suppress);
                    $released = ($res === '1' || $res === 1);
                }
            } elseif ($this->lockMode === 'file' && is_resource($this->fileHandle)) {
                @flock($this->fileHandle, LOCK_UN);
                @fclose($this->fileHandle);
                $this->fileHandle = null;

                if ($this->lockFilePath && file_exists($this->lockFilePath)) {
                    @unlink($this->lockFilePath);
                }
            }
        } finally {
            unset(self::$processLocks[$this->lockKey]);
            $this->lockMode = null;
        }

        return $released;
    }

    /**
     * Destructor ensures lock is released if process terminates unexpectedly.
     */
    public function __destruct()
    {
        if ($this->lockMode !== null) {
            $this->release();
        }
    }
}
