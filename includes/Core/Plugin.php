<?php

namespace WBM\Core;

defined('ABSPATH') || exit;

/**
 * Main plugin container and coordinator.
 */
class Plugin
{
    /**
     * Singleton instance.
     *
     * @var Plugin|null
     */
    private static $instance = null;

    /**
     * Get singleton instance.
     *
     * @return Plugin
     */
    public static function getInstance()
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Private constructor for singleton pattern.
     */
    private function __construct()
    {
    }

    /**
     * Initialize plugin hooks and subsystems.
     *
     * @return void
     */
    public function init()
    {
        // Load translations.
        add_action('init', [$this, 'loadTextdomain']);

        // Admin menu hook (Checkpoint 2).
        add_action('admin_menu', [$this, 'initAdmin']);

        // REST API route hook (Checkpoint 3).
        add_action('rest_api_init', [$this, 'initRestApi']);

        // Background worker runner (Batch 5).
        if (class_exists('WBM\\Jobs\\BackgroundRunner')) {
            \WBM\Jobs\BackgroundRunner::init();
        }

        // Backup schedule manager and cron reconciliation (Batch 9).
        if (class_exists('WBM\\Scheduling\\ScheduleManager')) {
            \WBM\Scheduling\ScheduleManager::init();
        }

        // WP-CLI command registration (Batch 11).
        if (defined('WP_CLI') && WP_CLI && class_exists('WBM\\CLI\\WbmCliCommand')) {
            \WBM\CLI\WbmCliCommand::register();
        }

        // Schema upgrade check (Batch 5).
        add_action('admin_init', [$this, 'maybeUpgradeSchema']);

        // Post-migration root cleanup & redirect (Batch 12).
        if (class_exists('WBM\\Admin\\AdminMenu')) {
            add_action('admin_init', ['WBM\\Admin\\AdminMenu', 'handlePostMigrationCleanup']);
            add_action('admin_notices', ['WBM\\Admin\\AdminMenu', 'renderOrphanFilesAdminNotice']);
        }

        // GitHub Releases native automatic updater (v0.0.2 Phase 6).
        if (class_exists('WBM\\Core\\GitHubUpdater')) {
            (new GitHubUpdater())->init();
        }
    }

    /**
     * Check if database schema needs to be installed or upgraded.
     *
     * @return void
     */
    public function maybeUpgradeSchema()
    {
        if (class_exists('WBM\\Storage\\Schema')) {
            $installed = get_option(\WBM\Storage\Schema::SCHEMA_VERSION_OPTION, '');
            if (version_compare($installed, \WBM\Storage\Schema::SCHEMA_VERSION, '<') || !\WBM\Storage\Schema::verifyTablesExist()) {
                \WBM\Storage\Schema::install();
            }
        }
    }

    /**
     * Load plugin text domain for internationalization.
     *
     * @return void
     */
    public function loadTextdomain()
    {
        load_plugin_textdomain(
            'wp-backup-migrator',
            false,
            dirname(WBM_PLUGIN_BASENAME) . '/languages'
        );
    }

    /**
     * Initialize administrative interface if available.
     *
     * @return void
     */
    public function initAdmin()
    {
        if (class_exists('WBM\\Admin\\AdminMenu')) {
            \WBM\Admin\AdminMenu::register();
        }
    }

    /**
     * Initialize REST API routes if available.
     *
     * @return void
     */
    public function initRestApi()
    {
        if (class_exists('WBM\\API\\RestController')) {
            $controller = new \WBM\API\RestController();
            $controller->registerRoutes();
        }
    }
}
