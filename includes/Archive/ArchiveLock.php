<?php

namespace WBM\Archive;

defined('ABSPATH') || exit;

/**
 * Concurrency coordinator for archive packaging using MySQL GET_LOCK / RELEASE_LOCK.
 *
 * Implements ADR-009 concurrency locking on the active database connection ($wpdb->dbh).
 */
class ArchiveLock
{
    /**
     * Lock prefix.
     *
     * @var string
     */
    const LOCK_PREFIX = 'wbm_arc_';

    /**
     * Intra-process registry of active locks held within current PHP execution.
     *
     * @var array<string, bool>
     */
    private static $heldLocks = [];

    /**
     * Lock identifier name (41 characters, well below MySQL 64-char ceiling).
     *
     * @var string
     */
    private $lockName;

    /**
     * Whether lock was acquired by this instance.
     *
     * @var bool
     */
    private $isLocked = false;

    /**
     * Constructor.
     *
     * @param string $archiveToken
     */
    public function __construct($archiveToken)
    {
        $this->lockName = self::LOCK_PREFIX . md5($archiveToken);
    }

    /**
     * Destructor ensures lock is released if object is destroyed.
     */
    public function __destruct()
    {
        $this->release();
    }

    /**
     * Attempt non-blocking lock acquisition.
     *
     * @param int $timeoutSeconds Timeout in seconds (default 0).
     * @return bool True if acquired, false if held by another process or instance.
     */
    public function acquire($timeoutSeconds = 0)
    {
        if ($this->isLocked) {
            return true;
        }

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
