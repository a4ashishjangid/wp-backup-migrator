<?php
/**
 * Migration Verification Engine
 *
 * Runs post-migration integrity checks on destination WordPress installations:
 * - Database connectivity & MySQL status
 * - Required WordPress core database tables
 * - Destination URL consistency (siteurl and home options)
 * - Detection of remaining source URL / path references
 * - Core configuration (wp-config.php)
 * - Core directories & Uploads write accessibility
 * - Admin user availability
 *
 * @package WP_Backup_Migrator
 * @subpackage Migration
 */

namespace WBM\Migration;

defined('ABSPATH') || exit;

class MigrationVerifier
{
    /**
     * Optional mysqli instance for standalone environments.
     * @var \mysqli|null
     */
    private $mysqli;

    /**
     * Base filesystem directory.
     * @var string
     */
    private $baseDir;

    /**
     * Constructor.
     *
     * @param \mysqli|null $mysqli
     * @param string|null $baseDir
     */
    public function __construct($mysqli = null, ?string $baseDir = null)
    {
        $this->mysqli = $mysqli;
        $this->baseDir = $baseDir ? rtrim($baseDir, '/\\') : (defined('ABSPATH') ? rtrim(ABSPATH, '/\\') : getcwd());
    }

    /**
     * Helper to run queries.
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
     * Helper to get a single var.
     *
     * @param string $query
     * @return mixed
     */
    private function queryVar(string $query)
    {
        $rows = $this->queryRows($query);
        if (!empty($rows)) {
            return reset($rows[0]);
        }
        return null;
    }

    /**
     * Run all verification checks.
     *
     * @param array $options Configuration:
     *                       - 'destination_url' => string
     *                       - 'source_url'      => string
     *                       - 'source_path'     => string
     *                       - 'table_prefix'    => string
     * @return array
     */
    public function verify(array $options = []): array
    {
        global $wpdb;
        $prefix = $options['table_prefix'] ?? ($wpdb ? $wpdb->prefix : 'wp_');
        $cleanPrefix = preg_replace('/[^a-zA-Z0-9_$]/', '', $prefix);

        $destUrl = !empty($options['destination_url']) ? rtrim($options['destination_url'], '/') : null;
        $sourceUrl = !empty($options['source_url']) ? rtrim($options['source_url'], '/') : null;
        $sourcePath = !empty($options['source_path']) ? rtrim($options['source_path'], '/\\') : null;

        $checks = [];

        // 1. Database Connectivity Check
        $dbCheck = $this->checkDatabaseConnectivity();
        $checks[] = $dbCheck;
        $dbConnected = ($dbCheck['status'] === 'pass');

        // 2. Required Core Database Tables
        if ($dbConnected) {
            $checks[] = $this->checkRequiredTables($cleanPrefix);
            $checks[] = $this->checkDestinationUrls($cleanPrefix, $destUrl);
            $checks[] = $this->checkRemainingSourceReferences($cleanPrefix, $sourceUrl, $sourcePath);
            $checks[] = $this->checkAdminUser($cleanPrefix);
        } else {
            $checks[] = [
                'id'      => 'required_tables',
                'name'    => 'WordPress Core Database Tables',
                'status'  => 'skipped',
                'message' => 'Skipped because database is not connected.',
            ];
            $checks[] = [
                'id'      => 'url_consistency',
                'name'    => 'Site URL & Home Consistency',
                'status'  => 'skipped',
                'message' => 'Skipped because database is not connected.',
            ];
            $checks[] = [
                'id'      => 'remaining_references',
                'name'    => 'Remaining Source References',
                'status'  => 'skipped',
                'message' => 'Skipped because database is not connected.',
            ];
            $checks[] = [
                'id'      => 'admin_user',
                'name'    => 'Administrator User Accessibility',
                'status'  => 'skipped',
                'message' => 'Skipped because database is not connected.',
            ];
        }

        // 3. Filesystem Checks
        $checks[] = $this->checkWpConfigFile();
        $checks[] = $this->checkUploadsDirectory();

        // Categorize results
        $passed = 0;
        $warnings = 0;
        $failed = 0;
        $skipped = 0;

        foreach ($checks as $c) {
            switch ($c['status']) {
                case 'pass':
                    $passed++;
                    break;
                case 'warning':
                    $warnings++;
                    break;
                case 'fail':
                    $failed++;
                    break;
                case 'skipped':
                default:
                    $skipped++;
                    break;
            }
        }

        $overallStatus = 'pass';
        if ($failed > 0) {
            $overallStatus = 'fail';
        } elseif ($warnings > 0) {
            $overallStatus = 'warning';
        }

        return [
            'success'        => true,
            'overall_status' => $overallStatus,
            'summary'        => [
                'total'    => count($checks),
                'passed'   => $passed,
                'warnings' => $warnings,
                'failed'   => $failed,
                'skipped'  => $skipped,
            ],
            'checks'         => $checks,
        ];
    }

    /**
     * Check 1: Database Connectivity.
     */
    private function checkDatabaseConnectivity(): array
    {
        try {
            $ver = $this->queryVar("SELECT VERSION()");
            if ($ver) {
                return [
                    'id'      => 'db_connectivity',
                    'name'    => 'Database Connectivity',
                    'status'  => 'pass',
                    'message' => "Database connected successfully (MySQL {$ver}).",
                ];
            }
        } catch (\Throwable $e) {
            // Failed
        }

        return [
            'id'      => 'db_connectivity',
            'name'    => 'Database Connectivity',
            'status'  => 'fail',
            'message' => 'Could not connect to destination MySQL database or query version.',
        ];
    }

    /**
     * Check 2: Core WordPress tables exist.
     */
    private function checkRequiredTables(string $prefix): array
    {
        $requiredBase = ['options', 'posts', 'postmeta', 'users', 'usermeta', 'comments', 'commentmeta', 'terms', 'term_taxonomy', 'term_relationships'];
        $existingTables = [];
        $rows = $this->queryRows("SHOW TABLES");
        foreach ($rows as $r) {
            $existingTables[] = reset($r);
        }

        $missing = [];
        foreach ($requiredBase as $tbl) {
            $expected = $prefix . $tbl;
            if (!in_array($expected, $existingTables, true)) {
                $missing[] = $expected;
            }
        }

        if (empty($missing)) {
            return [
                'id'      => 'required_tables',
                'name'    => 'WordPress Core Database Tables',
                'status'  => 'pass',
                'message' => "All " . count($requiredBase) . " core WordPress database tables verified.",
            ];
        }

        return [
            'id'      => 'required_tables',
            'name'    => 'WordPress Core Database Tables',
            'status'  => 'fail',
            'message' => "Missing required core WordPress tables: " . implode(', ', $missing),
        ];
    }

    /**
     * Check 3: Destination URL Consistency.
     */
    private function checkDestinationUrls(string $prefix, ?string $destUrl): array
    {
        $optionsTable = $prefix . 'options';
        $siteUrl = $this->queryVar("SELECT `option_value` FROM `{$optionsTable}` WHERE `option_name` = 'siteurl' LIMIT 1");
        $homeUrl = $this->queryVar("SELECT `option_value` FROM `{$optionsTable}` WHERE `option_name` = 'home' LIMIT 1");

        // In standard WordPress, home defaults to siteurl if not explicitly set
        if (empty($homeUrl) && !empty($siteUrl)) {
            $homeUrl = $siteUrl;
        }

        if (!$siteUrl && !$homeUrl) {
            return [
                'id'      => 'url_consistency',
                'name'    => 'Site URL & Home Consistency',
                'status'  => 'fail',
                'message' => "Neither 'siteurl' nor 'home' options were found in `{$optionsTable}`.",
            ];
        }

        if ($destUrl) {
            $siteUrlClean = rtrim((string)$siteUrl, '/');
            $homeUrlClean = rtrim((string)$homeUrl, '/');
            $expectedClean = rtrim($destUrl, '/');

            if ($siteUrlClean === $expectedClean && $homeUrlClean === $expectedClean) {
                return [
                    'id'      => 'url_consistency',
                    'name'    => 'Site URL & Home Consistency',
                    'status'  => 'pass',
                    'message' => "Destination URLs match expected target URL ({$expectedClean}).",
                    'details' => ['siteurl' => $siteUrl, 'home' => $homeUrl],
                ];
            }

            return [
                'id'      => 'url_consistency',
                'name'    => 'Site URL & Home Consistency',
                'status'  => 'warning',
                'message' => "Database siteurl ({$siteUrlClean}) or home ({$homeUrlClean}) does not match configured target ({$expectedClean}).",
                'details' => ['siteurl' => $siteUrl, 'home' => $homeUrl, 'expected' => $destUrl],
            ];
        }

        return [
            'id'      => 'url_consistency',
            'name'    => 'Site URL & Home Consistency',
            'status'  => 'pass',
            'message' => "Current database URLs: siteurl={$siteUrl}, home={$homeUrl}.",
            'details' => ['siteurl' => $siteUrl, 'home' => $homeUrl],
        ];
    }

    /**
     * Check 4: Remaining Source References.
     */
    private function checkRemainingSourceReferences(string $prefix, ?string $sourceUrl, ?string $sourcePath): array
    {
        $warnings = [];

        if ($sourceUrl) {
            $cleanUrl = addcslashes($sourceUrl, '%_\\');
            $optCount = (int) $this->queryVar("SELECT COUNT(*) FROM `{$prefix}options` WHERE `option_value` LIKE '%{$cleanUrl}%'");
            $postCount = (int) $this->queryVar("SELECT COUNT(*) FROM `{$prefix}posts` WHERE `post_content` LIKE '%{$cleanUrl}%' OR `guid` LIKE '%{$cleanUrl}%'");

            if ($optCount > 0 || $postCount > 0) {
                $warnings[] = "Found {$optCount} in options and {$postCount} in posts still referencing old URL ({$sourceUrl}).";
            }
        }

        if ($sourcePath) {
            $unixPath = str_replace('\\', '/', $sourcePath);
            $cleanPath = addcslashes($unixPath, '%_\\');
            $pathCount = (int) $this->queryVar("SELECT COUNT(*) FROM `{$prefix}options` WHERE `option_value` LIKE '%{$cleanPath}%'");
            if ($pathCount > 0) {
                $warnings[] = "Found {$pathCount} options still referencing old filesystem path ({$unixPath}).";
            }
        }

        if (!empty($warnings)) {
            return [
                'id'      => 'remaining_references',
                'name'    => 'Remaining Source References',
                'status'  => 'warning',
                'message' => implode(' ', $warnings),
            ];
        }

        return [
            'id'      => 'remaining_references',
            'name'    => 'Remaining Source References',
            'status'  => 'pass',
            'message' => "Zero remaining references to old source URL or path detected in core tables.",
        ];
    }

    /**
     * Check 5: wp-config.php existence and configuration constants.
     */
    private function checkWpConfigFile(): array
    {
        $wpConfigPath = $this->baseDir . DIRECTORY_SEPARATOR . 'wp-config.php';
        if (!file_exists($wpConfigPath)) {
            // Also check parent dir (WordPress standard fallback)
            $parentConfig = dirname($this->baseDir) . DIRECTORY_SEPARATOR . 'wp-config.php';
            if (file_exists($parentConfig)) {
                $wpConfigPath = $parentConfig;
            } else {
                return [
                    'id'      => 'wp_config',
                    'name'    => 'WordPress Configuration File (wp-config.php)',
                    'status'  => 'fail',
                    'message' => "wp-config.php not found at {$this->baseDir}.",
                ];
            }
        }

        $content = @file_get_contents($wpConfigPath);
        if ($content === false) {
            return [
                'id'      => 'wp_config',
                'name'    => 'WordPress Configuration File (wp-config.php)',
                'status'  => 'fail',
                'message' => "wp-config.php exists but is unreadable (permission denied).",
            ];
        }

        $requiredConstants = ['DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST'];

        if (function_exists('token_get_all')) {
            $tokens = token_get_all($content);
            $tCount = count($tokens);
            $nextSig = static function (int $idx) use ($tokens, $tCount): int {
                for ($j = $idx + 1; $j < $tCount; $j++) {
                    if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                        continue;
                    }
                    return $j;
                }
                return -1;
            };

            $foundCounts = array_fill_keys($requiredConstants, 0);
            $dynamicKeys = [];
            $unsafeDuplicateKeys = []; // first definition dynamic, or a non-literal later definition

            for ($i = 0; $i < $tCount; $i++) {
                $tok = $tokens[$i];
                if (!is_array($tok) || $tok[0] !== T_STRING || strtolower($tok[1]) !== 'define') {
                    continue;
                }
                $openIdx = $nextSig($i);
                if ($openIdx === -1 || is_array($tokens[$openIdx]) || $tokens[$openIdx] !== '(') {
                    continue;
                }
                $args = [[]];
                $argIdx = 0;
                $pDepth = 0;
                for ($k = $openIdx; $k < $tCount; $k++) {
                    $t = $tokens[$k];
                    $tid = is_array($t) ? $t[0] : null;
                    $tstr = is_array($t) ? $t[1] : $t;
                    if ($tid === T_WHITESPACE || $tid === T_COMMENT || $tid === T_DOC_COMMENT) {
                        continue;
                    }
                    if ($tstr === '(') {
                        $pDepth++;
                        if ($pDepth === 1) {
                            continue;
                        }
                    } elseif ($tstr === ')') {
                        $pDepth--;
                        if ($pDepth === 0) {
                            break;
                        }
                    } elseif ($tstr === ',' && $pDepth === 1) {
                        $argIdx++;
                        $args[$argIdx] = [];
                        continue;
                    }
                    if ($pDepth >= 1) {
                        $args[$argIdx][] = $t;
                    }
                }

                $arg0 = $args[0] ?? [];
                $arg1 = $args[1] ?? [];
                if (count($arg0) === 1 && is_array($arg0[0]) && $arg0[0][0] === T_CONSTANT_ENCAPSED_STRING) {
                    $cName = substr($arg0[0][1], 1, -1);
                    if (isset($foundCounts[$cName])) {
                        $foundCounts[$cName]++;
                        $isLiteralVal = (count($arg1) === 1 && is_array($arg1[0]) && $arg1[0][0] === T_CONSTANT_ENCAPSED_STRING);
                        if (!$isLiteralVal) {
                            $dynamicKeys[] = $cName;
                            // Only the first definition takes effect; a dynamic one anywhere in a duplicate set is unsafe
                            $unsafeDuplicateKeys[$cName] = true;
                        }
                    }
                }
            }

            $missing = [];
            $duplicates = [];
            foreach ($foundCounts as $cName => $cnt) {
                if ($cnt === 0) {
                    $missing[] = $cName;
                } elseif ($cnt > 1) {
                    $duplicates[] = $cName;
                }
            }

            if (!empty($duplicates)) {
                $unsafe = array_values(array_filter($duplicates, static function ($k) use ($unsafeDuplicateKeys) {
                    return isset($unsafeDuplicateKeys[$k]);
                }));
                if (!empty($unsafe)) {
                    return [
                        'id'      => 'wp_config',
                        'name'    => 'WordPress Configuration File (wp-config.php)',
                        'status'  => 'fail',
                        'message' => 'wp-config.php contains duplicate definitions involving dynamic expressions for: ' . implode(', ', $unsafe),
                    ];
                }
                // Literal-only duplicates: the first definition wins, later ones are inert; report but do not fail
                return [
                    'id'      => 'wp_config',
                    'name'    => 'WordPress Configuration File (wp-config.php)',
                    'status'  => 'warning',
                    'message' => 'wp-config.php contains shadowed duplicate literal definitions for: ' . implode(', ', $duplicates),
                ];
            }

            if (!empty($missing)) {
                return [
                    'id'      => 'wp_config',
                    'name'    => 'WordPress Configuration File (wp-config.php)',
                    'status'  => 'warning',
                    'message' => 'wp-config.php is present but missing definitions for: ' . implode(', ', $missing),
                ];
            }

            if (!empty($dynamicKeys)) {
                return [
                    'id'      => 'wp_config',
                    'name'    => 'WordPress Configuration File (wp-config.php)',
                    'status'  => 'warning',
                    'message' => 'wp-config.php uses non-literal/dynamic expressions for: ' . implode(', ', array_unique($dynamicKeys)),
                ];
            }

            return [
                'id'      => 'wp_config',
                'name'    => 'WordPress Configuration File (wp-config.php)',
                'status'  => 'pass',
                'message' => 'wp-config.php exists and contains valid literal database constants.',
            ];
        }

        $missing = [];
        foreach ($requiredConstants as $c) {
            if (strpos($content, "'{$c}'") === false && strpos($content, "\"{$c}\"") === false) {
                $missing[] = $c;
            }
        }

        if (!empty($missing)) {
            return [
                'id'      => 'wp_config',
                'name'    => 'WordPress Configuration File (wp-config.php)',
                'status'  => 'warning',
                'message' => "wp-config.php is present but missing definitions for: " . implode(', ', $missing),
            ];
        }

        return [
            'id'      => 'wp_config',
            'name'    => 'WordPress Configuration File (wp-config.php)',
            'status'  => 'pass',
            'message' => "wp-config.php exists and contains all required database constants.",
        ];
    }

    /**
     * Check 6: Core Directories & Uploads Accessibility.
     */
    private function checkUploadsDirectory(): array
    {
        $contentDir = $this->baseDir . DIRECTORY_SEPARATOR . 'wp-content';
        if (!file_exists($contentDir)) {
            return [
                'id'      => 'uploads_dir',
                'name'    => 'WordPress Content & Uploads Accessibility',
                'status'  => 'fail',
                'message' => "wp-content directory is missing at {$contentDir}.",
            ];
        }

        $uploadsDir = $contentDir . DIRECTORY_SEPARATOR . 'uploads';
        if (!file_exists($uploadsDir)) {
            @mkdir($uploadsDir, 0755, true);
        }

        if (file_exists($uploadsDir)) {
            if (is_writable($uploadsDir)) {
                return [
                    'id'      => 'uploads_dir',
                    'name'    => 'WordPress Content & Uploads Accessibility',
                    'status'  => 'pass',
                    'message' => "wp-content/uploads directory exists and is writable.",
                ];
            }

            return [
                'id'      => 'uploads_dir',
                'name'    => 'WordPress Content & Uploads Accessibility',
                'status'  => 'warning',
                'message' => "wp-content/uploads exists but is NOT writable by PHP.",
            ];
        }

        return [
            'id'      => 'uploads_dir',
            'name'    => 'WordPress Content & Uploads Accessibility',
            'status'  => 'warning',
            'message' => "wp-content/uploads does not exist and could not be created automatically.",
        ];
    }

    /**
     * Check 7: Administrator User Accessibility.
     */
    private function checkAdminUser(string $prefix): array
    {
        $usersTable = $prefix . 'users';
        $usermetaTable = $prefix . 'usermeta';
        $capKey = $prefix . 'capabilities';
        $userCount = (int) $this->queryVar("SELECT COUNT(*) FROM `{$usersTable}`");

        if ($userCount === 0) {
            return [
                'id'      => 'admin_user',
                'name'    => 'Administrator User Accessibility',
                'status'  => 'warning',
                'message' => "Zero user accounts found in `{$usersTable}`. You may need to create an administrator user.",
            ];
        }

        $escapedLike = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $usermetaTable);
        $usermetaExists = !empty($this->queryRows("SHOW TABLES LIKE " . $this->escapeString($escapedLike)));
        if (!$usermetaExists) {
            return [
                'id'      => 'admin_user',
                'name'    => 'Administrator User Accessibility',
                'status'  => 'fail',
                'message' => "Required usermeta table `{$usermetaTable}` is missing.",
            ];
        }

        $escapedCapKey = $this->escapeString($capKey);
        $rawAdminCount = $this->queryVar(
            "SELECT COUNT(DISTINCT u.ID) FROM `{$usersTable}` u "
            . "INNER JOIN `{$usermetaTable}` um ON u.ID = um.user_id "
            . "WHERE um.meta_key = {$escapedCapKey} AND um.meta_value LIKE '%\"administrator\"%'"
        );

        if ($rawAdminCount === null) {
            return [
                'id'      => 'admin_user',
                'name'    => 'Administrator User Accessibility',
                'status'  => 'warning',
                'message' => "Failed to query administrator capabilities in `{$usermetaTable}`.",
            ];
        }

        $adminCount = (int) $rawAdminCount;

        if ($adminCount > 0) {
            return [
                'id'      => 'admin_user',
                'name'    => 'Administrator User Accessibility',
                'status'  => 'pass',
                'message' => "Found {$adminCount} administrator account(s) ({$userCount} total users) for prefix `{$prefix}`.",
            ];
        }

        return [
            'id'      => 'admin_user',
            'name'    => 'Administrator User Accessibility',
            'status'  => 'warning',
            'message' => "Found {$userCount} user(s) in `{$usersTable}`, but zero administrator capabilities under `{$capKey}` in `{$usermetaTable}`.",
        ];
    }

    /**
     * Escape a string literal for MigrationVerifier queries.
     */
    private function escapeString(string $value): string
    {
        if ($this->mysqli instanceof \mysqli) {
            return "'" . $this->mysqli->real_escape_string($value) . "'";
        }
        global $wpdb;
        return $wpdb->prepare('%s', $value);
    }
}
