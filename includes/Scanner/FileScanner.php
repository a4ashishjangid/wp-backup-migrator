<?php

namespace WBM\Scanner;

defined('ABSPATH') || exit;

/**
 * File Scanner engine for WP Backup & Migrator.
 *
 * Implements bounded, depth-first traversal of the WordPress installation within ABSPATH,
 * respecting exclusion rules, symlink safeguards, time budgets, and state limits.
 */
class FileScanner
{
    /**
     * Canonical WordPress root path with trailing slash removed.
     *
     * @var string
     */
    private $rootPath;

    /**
     * Active exclusion engine.
     *
     * @var ExclusionEngine
     */
    private $exclusionEngine;

    /**
     * Whether to collect directory/file tree statistics during traversal.
     *
     * @var bool
     */
    private $collectTree = false;

    /**
     * Constructor.
     *
     * @param ExclusionEngine|null $exclusionEngine
     * @param string|null          $rootPath Override root directory (defaults to ABSPATH).
     */
    public function __construct(ExclusionEngine $exclusionEngine = null, $rootPath = null)
    {
        $this->exclusionEngine = $exclusionEngine ?: new ExclusionEngine();

        $base = $rootPath !== null ? $rootPath : (defined('ABSPATH') ? ABSPATH : dirname(dirname(__DIR__)));
        $this->rootPath = rtrim(str_replace('\\', '/', (string) $base), '/');
    }

    /**
     * Execute a bounded execution slice of the scan.
     *
     * @param array $state         Scan state reference (from ScannerState).
     * @param float $budgetSeconds Time budget in seconds (default 10.0).
     * @return array Updated scan state.
     */
    public function executeSlice(array &$state, $budgetSeconds = 10.0)
    {
        $startTime = microtime(true);
        $budget = max(2.0, (float) $budgetSeconds);

        if ($state['status'] === 'initialized') {
            $state['status'] = 'scanning';
        }

        // If already terminal (completed or partial), return immediately.
        if ($state['status'] === 'completed' || $state['status'] === 'partial') {
            return $state;
        }

        while (!empty($state['queue'])) {
            // Check best-effort time budget before starting next directory.
            $elapsed = microtime(true) - $startTime;
            if ($elapsed >= $budget) {
                // Yield slice cleanly at directory boundary for resumption.
                $state['elapsed_seconds'] += $elapsed;
                return $state;
            }

            // Depth-First Search: pop next directory from queue.
            $relDir = array_pop($state['queue']);
            $fullDir = $relDir === '' ? $this->rootPath : $this->rootPath . '/' . $relDir;

            // Verify directory accessibility.
            if (!is_dir($fullDir) || !is_readable($fullDir)) {
                $state['accounting']['unreadable_directories'] = isset($state['accounting']['unreadable_directories'])
                    ? $state['accounting']['unreadable_directories'] + 1
                    : 1;
                ScannerState::addWarning($state['warnings'], 'unreadable_directories', $relDir ?: '/');
                continue;
            }

            // Open directory entries.
            $entries = @scandir($fullDir);
            if ($entries === false) {
                $state['accounting']['unreadable_directories'] = isset($state['accounting']['unreadable_directories'])
                    ? $state['accounting']['unreadable_directories'] + 1
                    : 1;
                ScannerState::addWarning($state['warnings'], 'unreadable_directories', $relDir ?: '/');
                continue;
            }

            $discoveredSubdirs = [];
            $entryCount = 0;
            $dirDirectFiles = 0;
            $dirDirectBytes = 0.0;
            $dirTopFiles = [];

            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $entryCount++;
                // Periodic budget check within large directories (every 250 entries).
                if ($entryCount % 250 === 0) {
                    $entryElapsed = microtime(true) - $startTime;
                    if ($entryElapsed >= $budget) {
                        // Oversized directory budget overrun: halt and mark partial truthfully.
                        $state['elapsed_seconds'] += $entryElapsed;
                        $state['status'] = 'partial';
                        $state['is_partial'] = true;
                        $state['partial_reason'] = 'oversized_directory_timeout';
                        ScannerState::addWarning($state['warnings'], 'incomplete_directories', $relDir ?: '/');
                        return $state;
                    }
                }

                $relPath = $relDir === '' ? $entry : $relDir . '/' . $entry;
                $fullPath = $fullDir . '/' . $entry;

                // Path Traversal Security: Verify canonical path resides strictly within root.
                $normalizedPath = str_replace('\\', '/', $fullPath);
                if ($normalizedPath !== $this->rootPath && strpos($normalizedPath, $this->rootPath . '/') !== 0) {
                    // Escape attempt or prefix collision detected: skip entry.
                    continue;
                }
                if (strpos($normalizedPath, '/../') !== false || substr($normalizedPath, -3) === '/..') {
                    // Relative traversal escape attempt: skip entry.
                    continue;
                }

                // Symlink Safety: Never follow directory or file symlinks.
                if (is_link($fullPath)) {
                    $state['accounting']['skipped_symlinks']++;
                    ScannerState::addWarning($state['warnings'], 'skipped_symlinks', $relPath);
                    continue;
                }

                // Directory Handling.
                if (is_dir($fullPath)) {
                    // Check exclusion engine for subtree pruning.
                    if ($this->exclusionEngine->isExcludedDirectory($relPath)) {
                        $state['accounting']['pruned_directory_subtrees']++;
                        continue;
                    }

                    $discoveredSubdirs[] = $relPath;
                    continue;
                }

                // Regular File Handling.
                if (is_file($fullPath)) {
                    // 1. Check readability and stat.
                    if (!is_readable($fullPath)) {
                        $state['accounting']['total_file_entries_encountered']++;
                        $state['accounting']['unreadable_files']++;
                        ScannerState::addWarning($state['warnings'], 'unreadable_files', $relPath);
                        continue;
                    }

                    $fileSize = @filesize($fullPath);
                    if ($fileSize === false) {
                        $state['accounting']['total_file_entries_encountered']++;
                        $state['accounting']['unreadable_files']++;
                        ScannerState::addWarning($state['warnings'], 'unreadable_files', $relPath);
                        continue;
                    }

                    $state['accounting']['total_file_entries_encountered']++;

                    // 2. Check exclusion engine for file patterns/exact paths.
                    if ($this->exclusionEngine->isExcludedFile($relPath, $entry)) {
                        $state['accounting']['excluded_files_inspected']++;
                        $state['accounting']['excluded_bytes_inspected'] += (float) $fileSize;
                        continue;
                    }

                    // 3. Eligible for backup packaging.
                    $state['accounting']['eligible_files']++;
                    $state['accounting']['eligible_bytes'] += (float) $fileSize;

                    if ($this->collectTree) {
                        $dirDirectFiles++;
                        $dirDirectBytes += (float) $fileSize;
                        $dirTopFiles[] = [
                            'name' => $entry,
                            'path' => $relPath,
                            'size' => (int) $fileSize,
                        ];
                        if (count($dirTopFiles) > 30) {
                            usort($dirTopFiles, function ($a, $b) {
                                return $b['size'] <=> $a['size'];
                            });
                            $dirTopFiles = array_slice($dirTopFiles, 0, 15);
                        }
                    }
                    continue;
                }

                // Inaccessible/unstatable file entry.
                $state['accounting']['total_file_entries_encountered']++;
                $state['accounting']['unreadable_files']++;
                ScannerState::addWarning($state['warnings'], 'unreadable_files', $relPath);
            }

            if ($this->collectTree) {
                if (!isset($state['tree_dirs']) || !is_array($state['tree_dirs'])) {
                    $state['tree_dirs'] = [];
                }
                if (count($dirTopFiles) > 15) {
                    usort($dirTopFiles, function ($a, $b) {
                        return $b['size'] <=> $a['size'];
                    });
                    $dirTopFiles = array_slice($dirTopFiles, 0, 15);
                }
                $state['tree_dirs'][$relDir] = [
                    'direct_files' => $dirDirectFiles,
                    'direct_bytes' => $dirDirectBytes,
                    'subdirs'      => $discoveredSubdirs,
                    'files'        => $dirTopFiles,
                ];
            }

            // Check if queue capacity would be exceeded by new subdirectories.
            if (!empty($discoveredSubdirs)) {
                $currentQueueCount = count($state['queue']);
                $newSubdirsCount = count($discoveredSubdirs);

                if ($currentQueueCount + $newSubdirsCount > ScannerState::MAX_QUEUE_CAPACITY) {
                    // Queue capacity exceeded: halt traversal immediately and mark partial.
                    $state['elapsed_seconds'] += (microtime(true) - $startTime);
                    $state['queue'] = []; // Zero residual queue draining
                    $state['queue_overflow'] = true;
                    $state['status'] = 'partial';
                    $state['is_partial'] = true;
                    $state['partial_reason'] = 'directory_queue_overflow';
                    ScannerState::addWarning($state['warnings'], 'incomplete_directories', $relDir ?: '/');
                    return $state;
                }

                // Push new subdirectories to LIFO queue.
                foreach ($discoveredSubdirs as $subdir) {
                    $state['queue'][] = $subdir;
                }
            }
        }

        // Traversal loop ended because queue is empty.
        $state['elapsed_seconds'] += (microtime(true) - $startTime);

        if (!$state['is_partial']) {
            $state['status'] = 'completed';
        }

        return $state;
    }

    /**
     * Get root path.
     *
     * @return string
     */
    public function getRootPath()
    {
        return $this->rootPath;
    }

    /**
     * Enable or disable directory tree statistics collection.
     *
     * @param bool $collectTree
     * @return void
     */
    public function setCollectTree($collectTree = true)
    {
        $this->collectTree = (bool) $collectTree;
    }

    /**
     * Get exclusion engine.
     *
     * @return ExclusionEngine
     */
    public function getExclusionEngine()
    {
        return $this->exclusionEngine;
    }
}
