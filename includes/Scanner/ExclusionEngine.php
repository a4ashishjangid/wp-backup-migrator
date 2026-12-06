<?php

namespace WBM\Scanner;

defined('ABSPATH') || exit;

/**
 * Exclusion Engine for WP Backup & Migrator.
 *
 * Evaluates core default and user-defined directory subtrees, exact file paths,
 * and filename wildcard patterns without complex regex engines.
 */
class ExclusionEngine
{
    /**
     * Core default directory exclusions relative to ABSPATH or directory basename.
     *
     * @var string[]
     */
    const DEFAULT_DIR_EXCLUSIONS = [
        'wp-content/cache',
        'wp-content/uploads/wbm-backups',
        'node_modules',
        '.git',
    ];

    /**
     * Core default file wildcard patterns excluded from backup packages.
     * Prevents previous backup archives and installer scripts from being recursively re-packaged.
     *
     * @var string[]
     */
    const DEFAULT_WILDCARD_PATTERNS = [
        'wbm_backup_*.zip',
        'wbm_backup_*.wbma',
        'wbm_installer_*.php',
        'installer.php',
        '*.zip.part',
        '*.wbma.part',
        '*.sql.part',
    ];

    /**
     * Active directory subtree exclusions.
     *
     * @var string[]
     */
    private $dirExclusions = [];

    /**
     * Active exact file exclusions.
     *
     * @var string[]
     */
    private $fileExclusions = [];

    /**
     * Active filename wildcard/extension patterns (e.g. '*.log', '*.tmp').
     *
     * @var string[]
     */
    private $wildcardPatterns = [];

    /**
     * Constructor.
     *
     * @param array $customDirs     User custom directory exclusions.
     * @param array $customFiles    User custom exact file exclusions.
     * @param array $customPatterns User custom wildcard/extension patterns.
     * @param bool  $useDefaults    Whether to include core default exclusions.
     */
    public function __construct(
        array $customDirs = [],
        array $customFiles = [],
        array $customPatterns = [],
        $useDefaults = true
    ) {
        $dirs = $useDefaults ? self::DEFAULT_DIR_EXCLUSIONS : [];
        if (!empty($customDirs)) {
            $dirs = array_merge($dirs, $customDirs);
        }

        foreach ($dirs as $dir) {
            $normalized = $this->normalizePath($dir);
            if ($normalized !== '' && $this->isValidPathPattern($normalized)) {
                $this->dirExclusions[] = trim($normalized, '/');
            }
        }
        $this->dirExclusions = array_values(array_unique($this->dirExclusions));

        foreach ($customFiles as $file) {
            $normalized = $this->normalizePath($file);
            if ($normalized !== '' && $this->isValidPathPattern($normalized)) {
                $this->fileExclusions[] = trim($normalized, '/');
            }
        }
        $this->fileExclusions = array_values(array_unique($this->fileExclusions));

        $patterns = $useDefaults ? self::DEFAULT_WILDCARD_PATTERNS : [];
        if (!empty($customPatterns)) {
            $patterns = array_merge($patterns, $customPatterns);
        }

        foreach ($patterns as $pattern) {
            $pattern = trim($pattern);
            if ($pattern !== '' && $this->isValidWildcard($pattern)) {
                $this->wildcardPatterns[] = strtolower($pattern);
            }
        }
        $this->wildcardPatterns = array_values(array_unique($this->wildcardPatterns));
    }

    /**
     * Normalize directory or file path with forward slashes.
     *
     * @param string $path
     * @return string
     */
    public static function normalizePath($path)
    {
        $path = str_replace('\\', '/', trim((string) $path));
        // Remove duplicate slashes.
        $path = preg_replace('#/{2,}#', '/', $path);
        return ltrim($path, '/');
    }

    /**
     * Validate that path pattern contains no traversal sequences.
     *
     * @param string $path
     * @return bool
     */
    public static function isValidPathPattern($path)
    {
        if (strpos($path, '..') !== false) {
            return false;
        }
        return true;
    }

    /**
     * Validate wildcard pattern.
     *
     * @param string $pattern
     * @return bool
     */
    public static function isValidWildcard($pattern)
    {
        if (strpos($pattern, '..') !== false || strpos($pattern, '/') !== false || strpos($pattern, '\\') !== false) {
            return false;
        }
        return true;
    }

    /**
     * Determine whether a directory subtree should be pruned.
     *
     * Checks if the relative path matches or is a descendant of any excluded directory.
     *
     * @param string $relativePath Relative to ABSPATH, with forward slashes.
     * @return bool
     */
    public function isExcludedDirectory($relativePath)
    {
        $rel = trim($this->normalizePath($relativePath), '/');
        if ($rel === '') {
            return false;
        }

        $baseName = basename($rel);

        foreach ($this->dirExclusions as $exclusion) {
            // Check direct equality or descendant.
            if ($rel === $exclusion || strpos($rel, $exclusion . '/') === 0) {
                return true;
            }

            // Also check directory basename for global folder rules like 'node_modules' or '.git'.
            if (strpos($exclusion, '/') === false && ($baseName === $exclusion || in_array($exclusion, explode('/', $rel), true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether a file should be excluded.
     *
     * @param string $relativePath Relative to ABSPATH, with forward slashes.
     * @param string $filename     Basename of the file.
     * @return bool
     */
    public function isExcludedFile($relativePath, $filename)
    {
        $rel = trim($this->normalizePath($relativePath), '/');
        $fnLower = strtolower($filename);

        // 1. Check exact file exclusions.
        foreach ($this->fileExclusions as $fileExclusion) {
            if ($rel === $fileExclusion) {
                return true;
            }
        }

        // 2. Check wildcard patterns (e.g. *.log, *.tmp, .DS_Store).
        foreach ($this->wildcardPatterns as $pattern) {
            if (fnmatch($pattern, $fnLower)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get active exclusion rules summary.
     *
     * @return array
     */
    public function getActiveExclusions()
    {
        return [
            'directories' => $this->dirExclusions,
            'files'       => $this->fileExclusions,
            'patterns'    => $this->wildcardPatterns,
        ];
    }
}
