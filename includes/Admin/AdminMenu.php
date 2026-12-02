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
        self::$hookSuffix = add_menu_page(
            __('WP Backup & Migrator', 'wp-backup-migrator'),
            __('Backup & Migrator', 'wp-backup-migrator'),
            self::REQUIRED_CAPABILITY,
            self::MENU_SLUG,
            [self::class, 'renderPage'],
            'dashicons-database-export',
            80
        );

        if (self::$hookSuffix) {
            add_action('admin_enqueue_scripts', [self::class, 'enqueueAssets']);
            add_action('load-' . self::$hookSuffix, [self::class, 'registerNoticeSuppression']);
        }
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
                    preg_match('/^wbm_backup_.*\.zip$/', $entry) ||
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
