<?php

namespace WBM\Admin;

defined('ABSPATH') || exit;

/**
 * Administrative menu and asset coordinator for WP Backup & Migrator.
 */
class AdminMenu
{
    /**
     * Menu page slug.
     */
    const MENU_SLUG = 'wp-backup-migrator';

    /**
     * Required capability for accessing the plugin administration.
     */
    const REQUIRED_CAPABILITY = 'manage_options';

    /**
     * Hook suffix for the registered admin page.
     *
     * @var string|null
     */
    private static $hookSuffix = null;

    /**
     * Register admin menu page and asset hooks.
     *
     * @return void
     */
    public static function register()
    {
        $iconUrl = defined('WBM_PLUGIN_URL') ? WBM_PLUGIN_URL . 'assets/images/wbm-icon.png' : 'dashicons-database-export';

        self::$hookSuffix = add_menu_page(
            __('WP Backup & Migrator', 'wp-backup-migrator'),
            __('Backup & Migrator', 'wp-backup-migrator'),
            self::REQUIRED_CAPABILITY,
            self::MENU_SLUG,
            [self::class, 'renderPage'],
            $iconUrl,
            80
        );

        add_action('admin_head', [self::class, 'renderMenuIconStyles']);

        if (self::$hookSuffix) {
            add_action('admin_enqueue_scripts', [self::class, 'enqueueAssets']);
            add_action('load-' . self::$hookSuffix, [self::class, 'registerNoticeSuppression']);
        }
    }

    /**
     * Keep custom PNG menu icon crisp and aligned in the WordPress admin sidebar.
     *
     * @return void
     */
    public static function renderMenuIconStyles()
    {
        echo '<style>#adminmenu .toplevel_page_' . esc_attr(self::MENU_SLUG) . ' .wp-menu-image img{width:20px;height:20px;padding:7px 0;opacity:1;object-fit:contain;}</style>';
    }

    /**
     * Suppress third-party and core WordPress admin notices on the plugin's own screen.
     *
     * @return void
     */
    public static function registerNoticeSuppression()
    {
        add_action('in_admin_header', [self::class, 'suppressForeignNotices'], 9999);
    }

    /**
     * Remove all queued admin notice hooks on the plugin screen.
     *
     * @return void
     */
    public static function suppressForeignNotices()
    {
        remove_all_actions('admin_notices');
        remove_all_actions('all_admin_notices');
        remove_all_actions('user_admin_notices');
        remove_all_actions('network_admin_notices');
    }

    /**
     * Enqueue compiled React assets only on the plugin's own admin page.
     *
     * @param string $currentHook Current admin page hook suffix.
     * @return void
     */
    public static function enqueueAssets($currentHook)
    {
        // Strict screen isolation: only load assets on this plugin's screen.
        if ($currentHook !== self::$hookSuffix) {
            return;
        }

        // Check if compiled asset metadata exists.
        $assetFile = WBM_PLUGIN_DIR . 'admin/build/index.asset.php';
        if (!file_exists($assetFile)) {
            return;
        }

        /** @var array{dependencies: string[], version: string} $asset */
        $asset = require $assetFile;
        $jsFile = WBM_PLUGIN_DIR . 'admin/build/index.js';
        $scriptVersion = $asset['version'] . (file_exists($jsFile) ? '.' . filemtime($jsFile) : '');

        // Enqueue precompiled React application script with cache-busting version.
        wp_enqueue_script(
            'wbm-admin-app',
            WBM_PLUGIN_URL . 'admin/build/index.js',
            $asset['dependencies'],
            $scriptVersion,
            true
        );

        // Ensure window.sprintf references the official WordPress i18n sprintf if not already bound
        wp_add_inline_script(
            'wbm-admin-app',
            'if (typeof window !== "undefined" && typeof window.wp !== "undefined" && window.wp.i18n && !window.sprintf) { window.sprintf = window.wp.i18n.sprintf; }',
            'before'
        );

        // Enqueue styles if present.
        $cssFile = WBM_PLUGIN_DIR . 'admin/build/index.css';
        if (file_exists($cssFile)) {
            $cssVersion = $asset['version'] . '.' . filemtime($cssFile);
            wp_enqueue_style(
                'wbm-admin-app',
                WBM_PLUGIN_URL . 'admin/build/index.css',
                ['wp-components'],
                $cssVersion
            );
        }

        // Read and consume any post-migration cleanup notice for the current admin user.
        $noticeKey = 'wbm_cleanup_notice_' . get_current_user_id();
        $cleanupNotice = get_transient($noticeKey);
        if ($cleanupNotice !== false) {
            delete_transient($noticeKey);
        } else {
            $cleanupNotice = null;
        }

        // Pass standard REST configuration and translations.
        $siteTz = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');
        $siteTzLabel = function_exists('wp_timezone_string') ? wp_timezone_string() : 'UTC';
        $siteOffsetSeconds = $siteTz->getOffset(new \DateTime('now', new \DateTimeZone('UTC')));

        wp_localize_script('wbm-admin-app', 'wbmData', [
            'restUrl'           => esc_url_raw(rest_url('wp-backup-migrator/v1/')),
            'nonce'             => wp_create_nonce('wp_rest'),
            'version'           => WBM_VERSION,
            'logoUrl'           => defined('WBM_PLUGIN_URL') ? WBM_PLUGIN_URL . 'assets/images/wbm-logo.png' : '',
            'watermarkUrl'      => defined('WBM_PLUGIN_URL') ? WBM_PLUGIN_URL . 'assets/images/wbm-watermark.png' : '',
            'cleanupNotice'     => $cleanupNotice,
            'serverTimestamp'   => time(),
            'siteTimezone'      => $siteTzLabel ?: 'UTC',
            'siteOffsetSeconds' => $siteOffsetSeconds,
        ]);

        wp_set_script_translations('wbm-admin-app', 'wp-backup-migrator');
    }

    /**
     * Render administrative page callback.
     *
     * @return void
     */
    public static function renderPage()
    {
        // Enforce capability check even on direct invocation.
        if (!current_user_can(self::REQUIRED_CAPABILITY)) {
            wp_die(
                esc_html__('You do not have sufficient permissions to access this page.', 'wp-backup-migrator'),
                esc_html__('Access Denied', 'wp-backup-migrator'),
                ['response' => 403]
            );
        }

        // Check if precompiled build exists.
        $jsFile = WBM_PLUGIN_DIR . 'admin/build/index.js';
        if (!file_exists($jsFile)) {
            ?>
            <div class="wrap">
                <h1><?php esc_html_e('WP Backup & Migrator', 'wp-backup-migrator'); ?></h1>
                <div class="notice notice-warning">
                    <p>
                        <?php esc_html_e('The administration interface assets have not been compiled yet. Please run the build script.', 'wp-backup-migrator'); ?>
                    </p>
                </div>
            </div>
            <?php
            return;
        }

        // Render React mounting target.
        echo '<div class="wrap"><div id="wbm-admin-root"></div></div>';
    }

    /**
     * Automatically clean up leftover standalone installer / backup files in ABSPATH
     * after a completed migration once an administrator logs in, and redirect to the plugin page.
     *
     * @return void
     */
    public static function handlePostMigrationCleanup()
    {
        if (!is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return;
        }
        if (!current_user_can(self::REQUIRED_CAPABILITY)) {
            return;
        }

        $pendingMarker = ABSPATH . '.wbm_cleanup_pending';
        $hasOption = (bool) get_option('wbm_post_migration_cleanup', false);
        $hasMarker = file_exists($pendingMarker);

        if (!$hasOption && !$hasMarker) {
            return;
        }

        delete_option('wbm_post_migration_cleanup');
        if ($hasMarker && !is_link($pendingMarker)) {
            @unlink($pendingMarker);
        }

        $result = self::cleanupMigrationRootFiles();

        $noticeKey = 'wbm_cleanup_notice_' . get_current_user_id();
        set_transient($noticeKey, $result, 600);

        if (class_exists('WBM\\Core\\Logger')) {
            \WBM\Core\Logger::info(
                sprintf('Post-migration cleanup executed (%d item(s) removed).', count($result['deleted'])),
                null,
                'cleanup'
            );
        }

        $currentPage = isset($_GET['page']) ? sanitize_key($_GET['page']) : '';
        if ($currentPage !== self::MENU_SLUG) {
            wp_safe_redirect(admin_url('admin.php?page=' . self::MENU_SLUG));
            exit;
        }
    }

    /**
     * Remove leftover migration/installer files from ABSPATH safely.
     *
     * @param string|null $rootDir Optional root directory override for testing (defaults to ABSPATH).
     * @return array ['deleted' => array, 'failed' => array, 'timestamp' => string]
     */
    public static function cleanupMigrationRootFiles($rootDir = null)
    {
        $root = $rootDir ? rtrim((string) $rootDir, '/\\') : rtrim(ABSPATH, '/\\');
        $realRoot = realpath($root);
        $deleted = [];
        $failed = [];

        if ($realRoot === false || is_link($realRoot) || !is_dir($realRoot)) {
            return ['deleted' => [], 'failed' => [], 'timestamp' => gmdate('c')];
        }

        // Persist any remaining logs inside .wbm_installer_logs before removing the temp folder
        $tempLogDir = $realRoot . DIRECTORY_SEPARATOR . '.wbm_installer_logs';
        if (is_dir($tempLogDir) && !is_link($tempLogDir) && class_exists('WBM\\Storage\\Schema')) {
            $storageLogs = \WBM\Storage\Schema::ensureStorageDirectory() . '/logs/installer';
            $realDest = realpath($storageLogs);
            if ($realDest !== false && !is_link($realDest) && is_writable($realDest)) {
                $logFiles = @scandir($tempLogDir);
                if (is_array($logFiles)) {
                    foreach ($logFiles as $lf) {
                        if (substr($lf, -4) !== '.log') {
                            continue;
                        }
                        $src = $tempLogDir . DIRECTORY_SEPARATOR . $lf;
                        $dst = $realDest . DIRECTORY_SEPARATOR . $lf;
                        if (is_file($src) && !is_link($src) && !is_link($dst)) {
                            @copy($src, $dst);
                        }
                    }
                }
            }
        }

        $entries = @scandir($realRoot);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $isMigrationArtifact = (
                    preg_match('/^wbm_installer_.*\.php$/', $entry) ||
                    preg_match('/^wbm_restore_monitor_.*\.php$/', $entry) ||
                    preg_match('/^wbm_backup_.*\.(?:zip|wbma)(?:\.part)?$/', $entry) ||
                    in_array($entry, ['.wbm_installer_done.lock', '.wbm_installer.lock', '.wbm_cleanup_pending'], true)
                );
                $isMigrationDir = in_array($entry, ['.wbm_installer_staging', '.wbm_installer_logs'], true);

                if (!$isMigrationArtifact && !$isMigrationDir) {
                    continue;
                }

                $fullPath = $realRoot . DIRECTORY_SEPARATOR . $entry;
                if (is_link($fullPath)) {
                    continue;
                }

                $realTarget = realpath($fullPath);
                if ($realTarget === false || strpos($realTarget, $realRoot . DIRECTORY_SEPARATOR) !== 0) {
                    continue;
                }

                $displayPath = str_replace('\\', '/', $realTarget);

                if ($isMigrationDir && is_dir($realTarget)) {
                    $ok = self::deleteDirectoryRecursive($realTarget);
                } elseif (is_file($realTarget)) {
                    $ok = @unlink($realTarget) || !file_exists($realTarget);
                } else {
                    $ok = false;
                }

                if ($ok) {
                    $deleted[] = ['name' => $entry, 'path' => $displayPath];
                } else {
                    $failed[] = ['name' => $entry, 'path' => $displayPath];
                }
            }
        }

        return [
            'deleted'   => $deleted,
            'failed'    => $failed,
            'timestamp' => gmdate('c'),
        ];
    }

    /**
     * Detect leftover migration, installer, or orphan temporary files on the server.
     *
     * @param string|null $rootDir Optional root directory override (defaults to ABSPATH).
     * @return array ['items' => array, 'count' => int, 'total_bytes' => int]
     */
    public static function detectOrphanMigrationFiles($rootDir = null)
    {
        $root = $rootDir ? rtrim((string) $rootDir, '/\\') : rtrim(ABSPATH, '/\\');
        $realRoot = realpath($root);
        $items = [];
        $totalBytes = 0;

        $activeIds = [];
        if (class_exists('WBM\\Jobs\\JobManager')) {
            foreach (\WBM\Jobs\JobManager::getActiveJobs() as $aj) {
                if (!empty($aj['job_id'])) {
                    $activeIds[$aj['job_id']] = true;
                }
            }
        }

        if ($realRoot !== false && !is_link($realRoot) && is_dir($realRoot)) {
            $entries = @scandir($realRoot);
            if (is_array($entries)) {
                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }
                    $isArtifact = (
                        preg_match('/^wbm_installer_.*\.php$/', $entry) ||
                        preg_match('/^wbm_restore_monitor_.*\.php$/', $entry) ||
                        preg_match('/^wbm_backup_.*\.(?:zip|wbma)(?:\.part)?$/', $entry) ||
                        in_array($entry, ['.wbm_installer_done.lock', '.wbm_installer.lock', '.wbm_cleanup_pending'], true)
                    );
                    $isDir = in_array($entry, ['.wbm_installer_staging', '.wbm_installer_logs'], true);
                    if (!$isArtifact && !$isDir) {
                        continue;
                    }

                    $fullPath = $realRoot . DIRECTORY_SEPARATOR . $entry;
                    if (is_link($fullPath)) {
                        continue;
                    }
                    $realTarget = realpath($fullPath);
                    if ($realTarget === false || strpos($realTarget, $realRoot . DIRECTORY_SEPARATOR) !== 0) {
                        continue;
                    }

                    $type = ($isDir && is_dir($realTarget)) ? 'dir' : 'file';
                    $size = ($type === 'dir') ? self::getDirectorySize($realTarget) : (int) @filesize($realTarget);
                    $totalBytes += $size;
                    $items[] = [
                        'rel_key'  => 'root:' . $entry,
                        'name'     => $entry,
                        'scope'    => 'root',
                        'location' => __('Site Root (/)', 'wp-backup-migrator'),
                        'type'     => $type,
                        'size'     => $size,
                    ];
                }
            }
        }

        if ($rootDir === null && class_exists('WBM\\Storage\\Schema')) {
            $storageDir = \WBM\Storage\Schema::ensureStorageDirectory();
            $realStorage = realpath($storageDir);
            if ($realStorage !== false && !is_link($realStorage) && is_dir($realStorage)) {
                // Check temp/restore_* directories
                $tempDir = $realStorage . DIRECTORY_SEPARATOR . 'temp';
                if (is_dir($tempDir) && !is_link($tempDir)) {
                    $tempEntries = @scandir($tempDir);
                    if (is_array($tempEntries)) {
                        foreach ($tempEntries as $entry) {
                            if ($entry === '.' || $entry === '..' || strpos($entry, 'restore_') !== 0) {
                                continue;
                            }
                            $jobIdPart = substr($entry, 8);
                            if (isset($activeIds[$jobIdPart])) {
                                continue;
                            }
                            $fullPath = $tempDir . DIRECTORY_SEPARATOR . $entry;
                            if (is_link($fullPath) || !is_dir($fullPath)) {
                                continue;
                            }
                            $size = self::getDirectorySize($fullPath);
                            $totalBytes += $size;
                            $items[] = [
                                'rel_key'  => 'temp:' . $entry,
                                'name'     => $entry,
                                'scope'    => 'temp',
                                'location' => __('Plugin Temp', 'wp-backup-migrator'),
                                'type'     => 'dir',
                                'size'     => $size,
                            ];
                        }
                    }
                }

                // Check packages/ for orphan .part or intermediate build files
                $pkgDir = $realStorage . DIRECTORY_SEPARATOR . 'packages';
                if (is_dir($pkgDir) && !is_link($pkgDir)) {
                    $pkgEntries = @scandir($pkgDir);
                    if (is_array($pkgEntries)) {
                        foreach ($pkgEntries as $entry) {
                            if ($entry === '.' || $entry === '..') {
                                continue;
                            }
                            if (!preg_match('/^(?:wbm_backup_([a-f0-9]+)\.(?:zip|wbma)\.part|(?:scan|entries|manifest)_([a-f0-9]+)\.(?:idx|jsonl|tmp))$/', $entry, $m)) {
                                continue;
                            }
                            $tokenId = !empty($m[1]) ? $m[1] : ($m[2] ?? '');
                            if ($tokenId !== '' && isset($activeIds[$tokenId])) {
                                continue;
                            }
                            $fullPath = $pkgDir . DIRECTORY_SEPARATOR . $entry;
                            if (is_link($fullPath) || !is_file($fullPath)) {
                                continue;
                            }
                            $size = (int) @filesize($fullPath);
                            $totalBytes += $size;
                            $items[] = [
                                'rel_key'  => 'packages:' . $entry,
                                'name'     => $entry,
                                'scope'    => 'packages',
                                'location' => __('Packages Staging', 'wp-backup-migrator'),
                                'type'     => 'file',
                                'size'     => $size,
                            ];
                        }
                    }
                }
            }
        }

        return [
            'items'       => $items,
            'count'       => count($items),
            'total_bytes' => $totalBytes,
        ];
    }

    /**
     * Delete detected leftover migration or orphan files safely.
     *
     * @param array       $keys    Optional list of rel_key values to delete (empty deletes all detected).
     * @param string|null $rootDir Optional root directory override for testing.
     * @return array
     */
    public static function cleanupOrphanMigrationFiles(array $keys = [], $rootDir = null)
    {
        $detected = self::detectOrphanMigrationFiles($rootDir);
        $root = $rootDir ? rtrim((string) $rootDir, '/\\') : rtrim(ABSPATH, '/\\');
        $realRoot = realpath($root);
        $realStorage = ($rootDir === null && class_exists('WBM\\Storage\\Schema'))
            ? realpath(\WBM\Storage\Schema::ensureStorageDirectory())
            : false;

        $deleted = [];
        $failed = [];
        $freedBytes = 0;

        foreach ($detected['items'] as $item) {
            if (!empty($keys) && !in_array($item['rel_key'], $keys, true)) {
                continue;
            }

            $target = null;
            $baseBoundary = null;
            if ($item['scope'] === 'root' && $realRoot !== false) {
                $target = $realRoot . DIRECTORY_SEPARATOR . $item['name'];
                $baseBoundary = $realRoot . DIRECTORY_SEPARATOR;
            } elseif ($item['scope'] === 'temp' && $realStorage !== false) {
                $target = $realStorage . DIRECTORY_SEPARATOR . 'temp' . DIRECTORY_SEPARATOR . $item['name'];
                $baseBoundary = $realStorage . DIRECTORY_SEPARATOR . 'temp' . DIRECTORY_SEPARATOR;
            } elseif ($item['scope'] === 'packages' && $realStorage !== false) {
                $target = $realStorage . DIRECTORY_SEPARATOR . 'packages' . DIRECTORY_SEPARATOR . $item['name'];
                $baseBoundary = $realStorage . DIRECTORY_SEPARATOR . 'packages' . DIRECTORY_SEPARATOR;
            }

            if ($target === null || $baseBoundary === null || is_link($target)) {
                continue;
            }

            $realTarget = realpath($target);
            if ($realTarget === false || strpos($realTarget, $baseBoundary) !== 0) {
                continue;
            }

            // Persist installer logs before deleting .wbm_installer_logs
            if ($item['scope'] === 'root' && $item['name'] === '.wbm_installer_logs' && $realStorage !== false) {
                $destLogDir = $realStorage . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'installer';
                if (is_dir($destLogDir) && !is_link($destLogDir) && is_writable($destLogDir)) {
                    $logFiles = @scandir($realTarget);
                    if (is_array($logFiles)) {
                        foreach ($logFiles as $lf) {
                            if (substr($lf, -4) === '.log') {
                                $src = $realTarget . DIRECTORY_SEPARATOR . $lf;
                                $dst = $destLogDir . DIRECTORY_SEPARATOR . $lf;
                                if (is_file($src) && !is_link($src) && !is_link($dst)) {
                                    @copy($src, $dst);
                                }
                            }
                        }
                    }
                }
            }

            $ok = ($item['type'] === 'dir' && is_dir($realTarget))
                ? self::deleteDirectoryRecursive($realTarget)
                : (is_file($realTarget) && (@unlink($realTarget) || !file_exists($realTarget)));

            if ($ok) {
                $deleted[] = $item;
                $freedBytes += (int) $item['size'];
            } else {
                $failed[] = $item;
            }
        }

        return [
            'deleted'     => $deleted,
            'failed'      => $failed,
            'freed_bytes' => $freedBytes,
            'remaining'   => self::detectOrphanMigrationFiles($rootDir),
        ];
    }

    /**
     * Display a WordPress admin notice when leftover backup/installer/orphan files remain on disk.
     *
     * @return void
     */
    public static function renderOrphanFilesAdminNotice()
    {
        if (!is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return;
        }
        if (!current_user_can(self::REQUIRED_CAPABILITY)) {
            return;
        }

        $currentPage = isset($_GET['page']) ? sanitize_key($_GET['page']) : '';
        if ($currentPage === self::MENU_SLUG) {
            return;
        }

        $orphans = self::detectOrphanMigrationFiles();
        if (empty($orphans['count'])) {
            return;
        }

        $cleanupUrl = admin_url('admin.php?page=' . self::MENU_SLUG . '&view=backups#wbm-orphan-cleanup');
        $sizeLabel = size_format((int) $orphans['total_bytes']);
        echo '<div class="notice notice-warning is-dismissible"><p>';
        echo '<strong>' . esc_html__('WP Backup & Migrator:', 'wp-backup-migrator') . '</strong> ';
        echo esc_html(sprintf(
            __('Leftover backup, installer, or orphan files (%1$d item(s), %2$s) were detected on your server and are occupying disk space. Please delete them to keep your site clean and secure.', 'wp-backup-migrator'),
            (int) $orphans['count'],
            $sizeLabel ?: '0 B'
        ));
        echo ' <a href="' . esc_url($cleanupUrl) . '" class="button button-secondary" style="margin-left:8px;">' . esc_html__('Review & Delete Files →', 'wp-backup-migrator') . '</a>';
        echo '</p></div>';
    }

    /**
     * Calculate total byte size of a directory without following symlinks.
     *
     * @param string $dir
     * @return int
     */
    private static function getDirectorySize($dir)
    {
        if (!is_dir($dir) || is_link($dir)) {
            return 0;
        }
        $size = 0;
        $items = @scandir($dir);
        if (!is_array($items)) {
            return 0;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_link($path)) {
                continue;
            }
            if (is_dir($path)) {
                $size += self::getDirectorySize($path);
            } elseif (is_file($path)) {
                $size += (int) @filesize($path);
            }
        }
        return $size;
    }

    /**
     * Recursively delete a directory safely.
     *
     * @param string $dir
     * @return bool
     */
    private static function deleteDirectoryRecursive($dir)
    {
        if (!is_dir($dir) || is_link($dir)) {
            return false;
        }
        $items = @scandir($dir);
        if (!is_array($items)) {
            return false;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_link($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                self::deleteDirectoryRecursive($path);
            } else {
                @unlink($path);
            }
        }
        return @rmdir($dir);
    }
}
