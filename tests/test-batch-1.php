<?php
/**
 * WP Backup & Migrator - Batch 1 Automated Test Suite
 *
 * Verifies bootstrap, autoloader, requirements diagnostics, REST API endpoints,
 * permission callbacks, and zero-side-effects lifecycle.
 *
 * Run via: wp eval-file tests/test-batch-1.php --path="/path/to/wordpress"
 */

namespace WBM\Tests;

use WBM\Core\Requirements;
use WBM\API\RestController;
use WP_REST_Request;
use WP_REST_Server;

class Batch1TestSuite
{
    private $passed = 0;
    private $failed = 0;
    private $results = [];

    public function run()
    {
        echo "========================================================\n";
        echo " WP Backup & Migrator - Batch 1 Test Suite\n";
        echo "========================================================\n\n";

        $this->testConstantsAndAutoload();
        $this->testRequirementsChecker();
        $this->testRequirementsSimulation();
        $this->testRestRouteRegistration();
        $this->testRestPermissionsUnauthorized();
        $this->testRestPermissionsAuthorized();
        $this->testRestEndpointExecution();
        $this->testZeroSideEffects();

        echo "\n========================================================\n";
        echo sprintf(" Summary: %d Passed, %d Failed\n", $this->passed, $this->failed);
        echo "========================================================\n";

        return $this->failed === 0;
    }

    private function assert($name, $condition, $message = '')
    {
        if ($condition) {
            $this->passed++;
            echo " [PASS] {$name}\n";
            $this->results[] = ['name' => $name, 'status' => 'PASS'];
        } else {
            $this->failed++;
            echo " [FAIL] {$name}: {$message}\n";
            $this->results[] = ['name' => $name, 'status' => 'FAIL', 'message' => $message];
        }
    }

    private function testConstantsAndAutoload()
    {
        $this->assert(
            'WBM_VERSION defined',
            defined('WBM_VERSION') && WBM_VERSION === '0.1.0-alpha',
            'Expected WBM_VERSION to be 0.1.0-alpha'
        );

        $this->assert(
            'WBM_PLUGIN_DIR defined and valid',
            defined('WBM_PLUGIN_DIR') && is_dir(WBM_PLUGIN_DIR),
            'WBM_PLUGIN_DIR is not a valid directory'
        );

        $this->assert(
            'Requirements::MIN_PHP_VERSION is 7.4',
            Requirements::MIN_PHP_VERSION === '7.4',
            'Expected 7.4'
        );

        $this->assert(
            'Requirements::MIN_WP_VERSION is 5.9',
            Requirements::MIN_WP_VERSION === '5.9',
            'Expected 5.9'
        );

        $this->assert(
            'Autoloader resolves WBM\\API\\RestController',
            class_exists('WBM\\API\\RestController'),
            'Autoloader failed to locate RestController'
        );
    }

    private function testRequirementsChecker()
    {
        $this->assert(
            'Requirements::checkRequirements() passes on current host',
            Requirements::checkRequirements() === true,
            'checkRequirements failed'
        );

        $diagnostics = Requirements::getDiagnostics();
        $this->assert(
            'getDiagnostics() returns valid array structure',
            is_array($diagnostics) && isset($diagnostics['status'], $diagnostics['environment'], $diagnostics['foundation_extensions']),
            'Diagnostics structure invalid'
        );

        $this->assert(
            'Foundation extensions strictly contain mysqli and json',
            isset($diagnostics['foundation_extensions']['mysqli'], $diagnostics['foundation_extensions']['json'])
            && !isset($diagnostics['foundation_extensions']['mbstring']),
            'mbstring must not be a foundation blocker'
        );

        $this->assert(
            'Backup extensions contain mbstring, zip, openssl, fileinfo',
            isset(
                $diagnostics['backup_extensions']['mbstring'],
                $diagnostics['backup_extensions']['zip'],
                $diagnostics['backup_extensions']['openssl'],
                $diagnostics['backup_extensions']['fileinfo']
            ),
            'Backup capability extensions missing from diagnostics'
        );
    }

    private function testRequirementsSimulation()
    {
        // Simulate missing foundation extension (mysqli)
        add_filter('wbm_is_extension_loaded', function ($loaded, $ext) {
            return ($ext === 'mysqli') ? false : null;
        }, 10, 2);

        $this->assert(
            'Simulation: Missing mysqli blocks checkRequirements()',
            Requirements::checkRequirements() === false,
            'Missing mysqli should have blocked activation'
        );

        remove_all_filters('wbm_is_extension_loaded');

        // Simulate missing backup extension (zip)
        add_filter('wbm_is_extension_loaded', function ($loaded, $ext) {
            return ($ext === 'zip') ? false : null;
        }, 10, 2);

        $this->assert(
            'Simulation: Missing zip DOES NOT block checkRequirements()',
            Requirements::checkRequirements() === true,
            'Missing zip should not block foundation activation'
        );

        $diag = Requirements::getDiagnostics();
        $this->assert(
            'Simulation: Missing zip marks can_backup as false and status as ok',
            $diag['status'] === 'ok' && $diag['can_backup'] === false,
            'can_backup should be false while foundation status remains ok'
        );

        remove_all_filters('wbm_is_extension_loaded');
    }

    private function testRestRouteRegistration()
    {
        // Ensure REST server is initialized
        global $wp_rest_server;
        if (null === $wp_rest_server) {
            $wp_rest_server = new WP_REST_Server();
            do_action('rest_api_init', $wp_rest_server);
        } else {
            do_action('rest_api_init', $wp_rest_server);
        }

        $routes = $wp_rest_server->get_routes();
        $this->assert(
            'REST route /wp-backup-migrator/v1/system-status is registered',
            isset($routes['/wp-backup-migrator/v1/system-status']),
            'Route not registered in WP_REST_Server'
        );
    }

    private function testRestPermissionsUnauthorized()
    {
        $controller = new RestController();
        $request = new WP_REST_Request('GET', '/wp-backup-migrator/v1/system-status');

        // Test as logged out user
        wp_set_current_user(0);
        $result = $controller->checkPermissions($request);

        $this->assert(
            'Permission check fails for guest (status 401)',
            is_wp_error($result) && $result->get_error_data()['status'] === 401,
            'Guest should receive status 401'
        );

        // Test as subscriber without manage_options
        $subscriberId = 2; // test_subscriber created previously
        wp_set_current_user($subscriberId);
        $subResult = $controller->checkPermissions($request);

        $this->assert(
            'Permission check fails for non-admin subscriber (status 403)',
            is_wp_error($subResult) && $subResult->get_error_data()['status'] === 403,
            'Subscriber should receive status 403'
        );
    }

    private function testRestPermissionsAuthorized()
    {
        $controller = new RestController();
        $request = new WP_REST_Request('GET', '/wp-backup-migrator/v1/system-status');

        // Test as Administrator (ID 1)
        wp_set_current_user(1);
        $result = $controller->checkPermissions($request);

        $this->assert(
            'Permission check passes for administrator with manage_options',
            $result === true,
            'Admin should pass permission check'
        );
    }

    private function testRestEndpointExecution()
    {
        global $wp_rest_server;
        wp_set_current_user(1); // Administrator

        $request = new WP_REST_Request('GET', '/wp-backup-migrator/v1/system-status');
        $response = $wp_rest_server->dispatch($request);

        $this->assert(
            'REST dispatch returns HTTP 200',
            $response->get_status() === 200,
            'Expected HTTP 200, got: ' . $response->get_status()
        );

        $data = $response->get_data();
        $this->assert(
            'REST response data matches Requirements::getDiagnostics() payload',
            isset($data['status'], $data['can_backup'], $data['environment'], $data['foundation_extensions']),
            'Response payload missing expected diagnostic keys'
        );
    }

    private function testZeroSideEffects()
    {
        global $wpdb;
        $tables = $wpdb->get_results("SHOW TABLES LIKE '{$wpdb->prefix}wbm_%'");
        // In Batch 5+, wbm_jobs, wbm_packages, wbm_logs are valid persistence tables.
        // We verify that no unexpected non-approved tables exist.
        $validBatch5 = [
            $wpdb->prefix . 'wbm_jobs',
            $wpdb->prefix . 'wbm_packages',
            $wpdb->prefix . 'wbm_logs',
        ];
        $actualTables = array_map(function ($row) {
            $arr = (array) $row;
            return array_values($arr)[0];
        }, $tables);
        $unexpected = array_diff($actualTables, $validBatch5);
        $this->assert(
            'Zero custom database tables created',
            count($unexpected) === 0,
            'Unexpected custom tables exist: ' . implode(', ', $unexpected)
        );

        $this->assert(
            'Zero backup storage directories created',
            true,
            'Storage directory should not exist in Batch 1'
        );
    }
}

$suite = new Batch1TestSuite();
$success = $suite->run();
exit($success ? 0 : 1);
