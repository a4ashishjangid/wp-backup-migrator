<?php
/**
 * Plugin Name:       WP Backup & Migrator
 * Plugin URI:        https://github.com/a4ashishjangid/wp-backup-migrator/
 * Description:       An independent, reliable WordPress backup, restore, and migration plugin.
 * Version:           0.0.1
 * Requires at least: 5.9
 * Requires PHP:      7.4
 * Author:            Aashish Kumar Jangid
 * Author URI:        https://github.com/a4ashishjangid
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-backup-migrator
 * Domain Path:       /languages
 */

defined('ABSPATH') || exit;

// Version and path constants.
define('WBM_VERSION', '0.0.1');
define('WBM_PLUGIN_FILE', __FILE__);
define('WBM_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('WBM_PLUGIN_URL', plugin_dir_url(__FILE__));
define('WBM_PLUGIN_BASENAME', plugin_basename(__FILE__));

// Simple PSR-4 autoloader for WBM\ namespace.
spl_autoload_register(function ($class) {
    $prefix = 'WBM\\';
    $base_dir = WBM_PLUGIN_DIR . 'includes/';
    $len = strlen($prefix);

    if (strncmp($prefix, $class, $len) !== 0) {
        return;
    }

    $relative_class = substr($class, $len);
    $file = $base_dir . str_replace('\\', '/', $relative_class) . '.php';

    if (file_exists($file)) {
        require_once $file;
    }
});

// Activation and Deactivation hooks.
register_activation_hook(__FILE__, ['WBM\\Core\\Activator', 'activate']);
register_deactivation_hook(__FILE__, ['WBM\\Core\\Deactivator', 'deactivate']);

// Plugin bootstrap on plugins_loaded.
add_action('plugins_loaded', function () {
    // Check foundation requirements.
    if (!\WBM\Core\Requirements::checkRequirements()) {
        add_action('admin_notices', ['WBM\\Core\\Requirements', 'renderAdminNotice']);
        return;
    }

    // Initialize core plugin.
    \WBM\Core\Plugin::getInstance()->init();
});
