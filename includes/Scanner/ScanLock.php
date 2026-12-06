<?php

namespace WBM\Scanner;

defined('ABSPATH') || exit;

/**
 * Concurrency and advisory lock coordinator using MySQL GET_LOCK / RELEASE_LOCK.
 *
 * Implements ADR-009 using the active WordPress database connection ($wpdb->dbh).
 */
class ScanLock
{
    /**
     * Lock prefix.
     *
     * @var string
     */
    const LOCK_PREFIX = 'wbm_scan_';

    /**
     * Registry of locks held within the current PHP request.
     *
     * @var array<string, bool>
     */
    private static $heldLocks = [];

    /**
     * Lock name (maximum 64 characters in MySQL).
     *
     * @var string
     */
    private $lockName;

    /**
     * Whether lock was successfully acquired by this instance.
     *
     * @var bool
     */
    private $isLocked = false;

    /**
     * Constructor.
     *
     * @param string $scanToken 128-bit hex token or scan identifier.
     */
    public function __construct($scanToken)
    {
        // 9 chars prefix + 32 chars MD5 = 41 chars, safely below MySQL 64-char ceiling.
        $this->lockName = self::LOCK_PREFIX . md5($scanToken);
    }

    /**
     * Destructor ensures lock is released if object goes out of scope.
     */
    public function __destruct()
    {
        $this->release();
    }

    /**
     * Attempt non-blocking lock acquisition.
     *
     * @param int $timeoutSeconds Timeout in seconds (default 0 for non-blocking).
     * @return bool True if acquired, false if held by another request or instance.
     */
    public function acquire($timeoutSeconds = 0)
    {
        if ($this->isLocked) {
            return true;
        }

        // Intra-process collision guard: if another instance in this thread holds it, fail.
        if (isset(self::$heldLocks[$this->lockName])) {
            return false;
        }

        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb)) {
            return false;
        }

        $timeout = max(0, (int) $timeoutSeconds);
        $result = $wpdb->get_var(
            $wpdb->prepare('SELECT GET_LOCK(%s, %d)', $this->lockName, $timeout)
        );

        if ($result === '1' || $result === 1) {
            $this->isLocked = true;
            self::$heldLocks[$this->lockName] = true;
            return true;
        }

        return false;
    }

    /**
     * Release the advisory lock.
     *
     * @return bool True if released or not locked.
     */
    public function release()
    {
        if (!$this->isLocked) {
            return true;
        }

        global $wpdb;
        if (isset($wpdb) && is_object($wpdb)) {
            $wpdb->get_var(
                $wpdb->prepare('SELECT RELEASE_LOCK(%s)', $this->lockName)
            );
        }

        $this->isLocked = false;
        unset(self::$heldLocks[$this->lockName]);

        return true;
    }

    /**
     * Check if currently locked by this instance.
     *
     * @return bool
     */
    public function isLocked()
    {
        return $this->isLocked;
    }

    /**
     * Get lock name.
     *
     * @return string
     */
    public function getLockName()
    {
        return $this->lockName;
    }
}
