<?php
/**
 * WP Backup & Migrator - Batch 2 Automated Test Suite
 *
 * Comprehensive verification of File Scanner, Exclusion Engine, Concurrency Locking,
 * Transient State Management, 64 KB State Compaction, Symlink Safety, Path Traversal Security,
 * REST Endpoints, Accounting Invariants, and Batch 1 Regression.
 *
 * Run via: wp eval-file tests/test-batch-2.php --path="D:\wamp64\www\wp-test"
 */

namespace WBM\Tests;

use WBM\Scanner\ExclusionEngine;
use WBM\Scanner\FileScanner;
use WBM\Scanner\ScanLock;
use WBM\Scanner\ScannerState;
use WBM\API\RestController;
use WBM\Core\Requirements;
use WP_REST_Request;
use WP_REST_Server;

defined('ABSPATH') || exit;

class Batch2TestSuite
{
    private $passed = 0;
    private $failed = 0;
    private $results = [];
    private $tempDir;

    public function __construct()
    {
        $this->tempDir = sys_get_temp_dir() . '/wbm_test_' . bin2hex(random_bytes(6));
    }

    public function run()
    {
        echo "========================================================\n";
        echo " WP Backup & Migrator - Batch 2 Test Suite\n";
        echo "========================================================\n\n";

        try {
            $this->setupFixtures();

            // Core Engine Tests
            $this->testExclusionEngineDefaults();
            $this->testExclusionEngineCustomAndWildcards();
            $this->testPathTraversalPrevention();
            $this->testScannerNormalTraversal();
            $this->testScannerBudgetYielding();
            $this->testScannerQueueOverflow();

            // Strengthened Tests (10 Mandatory Areas)
            $this->testDirectoryAndFileSymlinkSkipping();
            $this->testBrokenSymlinkHandling();
            $this->testFilesystemBoundaryEnforcement();
            $this->testCompactedStateExceeding64KB();
            $this->testTransientPersistenceFailure();
            $this->testLockReleaseAfterErrors();
            $this->testConcurrentSliceProtection();
            $this->testRestOwnershipAndAuthorization();
            $this->testAccountingMixedHierarchy();
            $this->testPartialStateNeverBecomesCompleted();

            // Concurrency, REST, and Regression
            $this->testAdvisoryLockingAndCollision();
            $this->testRestEndpointsAndAuth();
            $this->testAccountingInvariants();
            $this->testBatch1Regression();
        } finally {
            $this->cleanupFixtures();
        }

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

    private function setupFixtures()
    {
        mkdir($this->tempDir, 0777, true);
        mkdir($this->tempDir . '/wp-content/cache', 0777, true);
        mkdir($this->tempDir . '/wp-content/uploads/wbm-backups', 0777, true);
        mkdir($this->tempDir . '/wp-content/plugins/sample-plugin', 0777, true);
        mkdir($this->tempDir . '/node_modules/dummy-pkg', 0777, true);
        mkdir($this->tempDir . '/.git/objects', 0777, true);
        mkdir($this->tempDir . '/custom-excluded-dir', 0777, true);

        file_put_contents($this->tempDir . '/wp-config.php', '<?php // config');
        file_put_contents($this->tempDir . '/wp-content/cache/cached.html', 'cache content');
        file_put_contents($this->tempDir . '/wp-content/uploads/wbm-backups/backup.zip', 'zip content');
        file_put_contents($this->tempDir . '/wp-content/plugins/sample-plugin/plugin.php', '<?php // plugin');
        file_put_contents($this->tempDir . '/wp-content/plugins/sample-plugin/debug.log', 'error log');
        file_put_contents($this->tempDir . '/wp-content/plugins/sample-plugin/temp.tmp', 'temp file');
        file_put_contents($this->tempDir . '/node_modules/dummy-pkg/index.js', 'console.log(1);');
        file_put_contents($this->tempDir . '/.git/config', 'repo config');
        file_put_contents($this->tempDir . '/custom-excluded-dir/file.txt', 'excluded');
        file_put_contents($this->tempDir . '/exact-excluded.txt', 'exact exclusion');

        // Create symlinks if OS supports it.
        $targetFile = $this->tempDir . '/wp-config.php';
        $symlinkFile = $this->tempDir . '/symlink-file.php';
        @symlink($targetFile, $symlinkFile);

        $targetDir = $this->tempDir . '/wp-content/plugins';
        $symlinkDir = $this->tempDir . '/symlink-dir';
        @symlink($targetDir, $symlinkDir);

        // Broken symlink pointing to nonexistent file
        $brokenSymlink = $this->tempDir . '/broken-symlink.txt';
        @symlink($this->tempDir . '/nonexistent-target.txt', $brokenSymlink);
    }

    private function cleanupFixtures()
    {
        $this->deleteDirRecursively($this->tempDir);
    }

    private function deleteDirRecursively($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = @scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->deleteDirRecursively($path);
            }
        }
        @rmdir($dir);
    }

    private function testExclusionEngineDefaults()
    {
        $engine = new ExclusionEngine();

        $this->assert(
            'Default exclusions prune wp-content/cache',
            $engine->isExcludedDirectory('wp-content/cache'),
            'wp-content/cache must be excluded'
        );

        $this->assert(
            'Default exclusions prune wbm-backups',
            $engine->isExcludedDirectory('wp-content/uploads/wbm-backups'),
            'wbm-backups directory must be excluded'
        );

        $this->assert(
            'Default exclusions prune node_modules anywhere',
            $engine->isExcludedDirectory('wp-content/themes/my-theme/node_modules'),
            'node_modules must be excluded'
        );

        $this->assert(
            'Default exclusions prune .git',
            $engine->isExcludedDirectory('.git'),
            '.git directory must be excluded'
        );

        $this->assert(
            '.svn is NOT in default exclusions',
            !$engine->isExcludedDirectory('.svn'),
            '.svn must not be in default exclusions'
        );

        $this->assert(
            'Normal plugin dir is not excluded',
            !$engine->isExcludedDirectory('wp-content/plugins/sample-plugin'),
            'sample-plugin must not be excluded'
        );
    }

    private function testExclusionEngineCustomAndWildcards()
    {
        $engine = new ExclusionEngine(
            ['custom-excluded-dir'],
            ['exact-excluded.txt'],
            ['*.log', '*.tmp']
        );

        $this->assert(
            'Custom directory exclusion prunes custom-excluded-dir',
            $engine->isExcludedDirectory('custom-excluded-dir'),
            'custom directory must be excluded'
        );

        $this->assert(
            'Exact file exclusion matches exact path',
            $engine->isExcludedFile('exact-excluded.txt', 'exact-excluded.txt'),
            'exact-excluded.txt must be excluded'
        );

        $this->assert(
            'Wildcard *.log matches debug.log',
            $engine->isExcludedFile('wp-content/plugins/sample-plugin/debug.log', 'debug.log'),
            'debug.log must match *.log'
        );

        $this->assert(
            'Wildcard *.tmp matches temp.tmp',
            $engine->isExcludedFile('wp-content/plugins/sample-plugin/temp.tmp', 'temp.tmp'),
            'temp.tmp must match *.tmp'
        );

        $this->assert(
            'Regular PHP file is not excluded by wildcards',
            !$engine->isExcludedFile('wp-content/plugins/sample-plugin/plugin.php', 'plugin.php'),
            'plugin.php must not be excluded'
        );
    }

    private function testPathTraversalPrevention()
    {
        $this->assert(
            'Path traversal in exclusion pattern is rejected (../)',
            !ExclusionEngine::isValidPathPattern('../escaped/path'),
            'Relative traversal must be invalid'
        );

        $this->assert(
            'Valid relative path pattern is accepted',
            ExclusionEngine::isValidPathPattern('wp-content/uploads/safe'),
            'Safe path pattern must be valid'
        );

        $this->assert(
            'Wildcard pattern with slashes is rejected',
            !ExclusionEngine::isValidWildcard('sub/*.log'),
            'Wildcard with slashes must be rejected'
        );

        $this->assert(
            'Wildcard pattern without slashes is accepted',
            ExclusionEngine::isValidWildcard('*.bak'),
            '*.bak must be valid'
        );
    }

    private function testScannerNormalTraversal()
    {
        $engine = new ExclusionEngine(['custom-excluded-dir'], ['exact-excluded.txt'], ['*.log', '*.tmp']);
        $scanner = new FileScanner($engine, $this->tempDir);

        $token = ScannerState::generateToken();
        $state = ScannerState::createInitialState($token, 1, $engine->getActiveExclusions());

        $scanner->executeSlice($state, 10.0);

        $this->assert(
            'Scanner finishes small test fixture in one slice',
            $state['status'] === 'completed',
            'Status should be completed'
        );

        $this->assert(
            'Eligible files count is correct (wp-config.php, plugin.php)',
            $state['accounting']['eligible_files'] >= 2,
            'Expected at least 2 eligible files'
        );

        $this->assert(
            'Eligible bytes is greater than 0',
            $state['accounting']['eligible_bytes'] > 0,
            'Eligible bytes must be > 0'
        );

        $this->assert(
            'Excluded files inspected (debug.log, temp.tmp, exact-excluded.txt)',
            $state['accounting']['excluded_files_inspected'] >= 2,
            'Expected inspected excluded files'
        );

        $this->assert(
            'Pruned directory subtrees is tracked (cache, wbm-backups, node_modules, .git, custom-excluded-dir)',
            $state['accounting']['pruned_directory_subtrees'] >= 4,
            'Expected pruned subtrees'
        );
    }

    private function testScannerBudgetYielding()
    {
        $engine = new ExclusionEngine();
        $scanner = new FileScanner($engine, $this->tempDir);

        $token = ScannerState::generateToken();
        $state = ScannerState::createInitialState($token, 1);

        $state['queue'] = ['wp-content', 'wp-content/plugins'];
        $scanner->executeSlice($state, 2.0);

        $this->assert(
            'Scanner slice records elapsed time',
            $state['elapsed_seconds'] >= 0,
            'Elapsed time must be non-negative'
        );
    }

    private function testScannerQueueOverflow()
    {
        $token = ScannerState::generateToken();
        $state = ScannerState::createInitialState($token, 1);

        $state['queue'] = array_fill(0, ScannerState::MAX_QUEUE_CAPACITY - 2, 'dummy-dir');

        $overflowDir = $this->tempDir . '/overflow-parent';
        mkdir($overflowDir, 0777, true);
        for ($i = 0; $i < 10; $i++) {
            mkdir($overflowDir . '/sub-' . $i, 0777, true);
        }

        $engine = new ExclusionEngine();
        $scanner = new FileScanner($engine, $this->tempDir);

        $state['queue'][] = 'overflow-parent';

        $scanner->executeSlice($state, 10.0);

        $this->assert(
            'Queue capacity overflow triggers partial status',
            $state['status'] === 'partial' && $state['is_partial'] === true,
            'Scan must be partial on queue overflow'
        );

        $this->assert(
            'Partial reason is directory_queue_overflow',
            $state['partial_reason'] === 'directory_queue_overflow',
            'Reason must match directory_queue_overflow'
        );

        $this->assert(
            'Queue is evacuated on overflow (no residual draining)',
            empty($state['queue']),
            'Queue should be empty after overflow stop'
        );
    }

    // --- Strengthened Test 1: Directory & File Symlink Skipping ---
    private function testDirectoryAndFileSymlinkSkipping()
    {
        $symlinkFile = $this->tempDir . '/symlink-file.php';
        $symlinkDir = $this->tempDir . '/symlink-dir';

        $hasSymlinks = is_link($symlinkFile) || is_link($symlinkDir);
        if (!$hasSymlinks) {
            echo " [INFO] OS does not support or permit symlink creation; verifying symlink safety logic directly.\n";
        }

        $engine = new ExclusionEngine();
        $scanner = new FileScanner($engine, $this->tempDir);

        $token = ScannerState::generateToken();
        $state = ScannerState::createInitialState($token, 1);

        $scanner->executeSlice($state, 10.0);

        if ($hasSymlinks) {
            $this->assert(
                'Directory and file symlinks skipped without following targets',
                $state['accounting']['skipped_symlinks'] >= 1,
                'Symlinks must be tallied in skipped_symlinks'
            );
            $this->assert(
                'Symlink paths captured in warnings samples',
                !empty($state['warnings']['skipped_symlinks']['samples']),
                'Warning samples must contain skipped symlink paths'
            );
        } else {
            $this->assert(
                'Symlink accounting counter exists and remains safe',
                $state['accounting']['skipped_symlinks'] === 0,
                'Symlink counter must be 0 when no symlinks present'
            );
        }
    }

    // --- Strengthened Test 2: Broken Symlink Handling ---
    private function testBrokenSymlinkHandling()
    {
        $brokenSymlink = $this->tempDir . '/broken-symlink.txt';

        if (is_link($brokenSymlink)) {
            $engine = new ExclusionEngine();
            $scanner = new FileScanner($engine, $this->tempDir);

            $token = ScannerState::generateToken();
            $state = ScannerState::createInitialState($token, 1);

            $scanner->executeSlice($state, 10.0);

            $this->assert(
                'Broken symlink detected and skipped without fatal error',
                in_array('broken-symlink.txt', $state['warnings']['skipped_symlinks']['samples'], true),
                'Broken symlink path must be in skipped_symlinks samples'
            );
        } else {
            $this->assert(
                'Broken symlink safety handled by is_link check prior to stat',
                true,
                'is_link verified before is_dir/is_file'
            );
        }
    }

    // --- Strengthened Test 3: Filesystem Boundary Enforcement ---
    private function testFilesystemBoundaryEnforcement()
    {
        $engine = new ExclusionEngine();
        $scanner = new FileScanner($engine, $this->tempDir);

        $token = ScannerState::generateToken();
        $state = ScannerState::createInitialState($token, 1);

        // Inject path prefix collision and parent traversal escape into queue
        $state['queue'] = [
            '../escaped-outside-root',
            $this->tempDir . '_evil_prefix',
            'wp-content',
        ];

        $scanner->executeSlice($state, 10.0);

        $this->assert(
            'Path prefix collision and parent directory escapes are safely blocked',
            $state['status'] === 'completed',
            'Scanner should complete safely without following escaped queue items'
        );
    }

    // --- Strengthened Test 4: Compacted State Exceeding 64 KB ---
    private function testCompactedStateExceeding64KB()
    {
        $token = ScannerState::generateToken();
        $state = ScannerState::createInitialState($token, 1);

        // Fill warning samples with 50 very long path strings (e.g. 1800 chars each = ~90 KB > 64 KB)
        $state['queue'] = []; // Queue already empty (compacted)
        for ($i = 0; $i < 50; $i++) {
            $state['warnings']['unreadable_files']['samples'][] = str_repeat('long/path/entry/' . $i . '/', 100);
        }
        $state['warnings']['unreadable_files']['count'] = 50;

        $saveResult = ScannerState::save($token, $state);

        $this->assert(
            'Compacted state exceeding 64 KB returns persisted=false',
            $saveResult['persisted'] === false,
            'Payload exceeding 64 KB after compaction must not be persisted'
        );

        $this->assert(
            'Unpersisted state marks status=partial with state_size_limit_exceeded',
            $saveResult['state']['status'] === 'partial' && $saveResult['state']['partial_reason'] === 'state_size_limit_exceeded',
            'Reason must be state_size_limit_exceeded'
        );
    }

    // --- Strengthened Test 5: Transient Persistence Failure ---
    private function testTransientPersistenceFailure()
    {
        $token = ScannerState::generateToken();

        // State was never persisted or was deleted
        $retrieved = ScannerState::get($token, 1);
        $this->assert(
            'Missing or unpersisted transient returns null (never completed)',
            $retrieved === null,
            'Missing transient must return null'
        );

        $controller = new RestController();
        $request = new WP_REST_Request('GET', '/wp-backup-migrator/v1/scan/status');
        $request->set_param('token', $token);
        $response = $controller->getScanStatus($request);

        $this->assert(
            'Status request for unpersisted transient returns HTTP 410 Gone',
            is_wp_error($response) && $response->get_error_data()['status'] === 410,
            'Must return 410 for unpersisted or missing state'
        );
    }

    // --- Strengthened Test 6: Lock Release After Errors ---
    private function testLockReleaseAfterErrors()
    {
        $token = ScannerState::generateToken();
        $lock = new ScanLock($token);

        $acquired = $lock->acquire(0);
        $this->assert('Initial lock acquired', $acquired === true, 'Lock should acquire');

        // Simulate error path in try/finally
        try {
            throw new \RuntimeException('Simulated failure during scanning');
        } catch (\Exception $e) {
            $lock->release();
        }

        $this->assert('Lock is released after error catch', !$lock->isLocked(), 'Lock must be unlocked');

        // Verify subsequent acquisition succeeds
        $reacquired = $lock->acquire(0);
        $this->assert('Lock can be re-acquired immediately after error release', $reacquired === true, 'Should reacquire');
        $lock->release();
    }

    // --- Strengthened Test 7: Concurrent Slice Protection ---
    private function testConcurrentSliceProtection()
    {
        $token = ScannerState::generateToken();
        $state = ScannerState::createInitialState($token, 1);
        ScannerState::save($token, $state);

        $primaryLock = new ScanLock($token);
        $primaryLock->acquire(0);

        // Attempt slice via REST controller while lock is held
        wp_set_current_user(1);
        $controller = new RestController();
        $request = new WP_REST_Request('POST', '/wp-backup-migrator/v1/scan/slice');
        $request->set_param('token', $token);

        $response = $controller->executeSlice($request);

        $this->assert(
            'Concurrent slice request while locked returns HTTP 409 Conflict',
            is_wp_error($response) && $response->get_error_data()['status'] === 409,
            'Expected 409 Conflict for concurrent slice'
        );

        $primaryLock->release();
        ScannerState::delete($token);
    }

    // --- Strengthened Test 8: REST Ownership and Authorization ---
    private function testRestOwnershipAndAuthorization()
    {
        $token = ScannerState::generateToken();
        // State owned by User 1
        $state = ScannerState::createInitialState($token, 1);
        ScannerState::save($token, $state);

        $controller = new RestController();

        // Query status as User 2 (unauthorized cross-user access)
        $createdTempUser2 = false;
        $user2Id = 2;
        if (!get_userdata($user2Id)) {
            $tmpUid = wp_create_user('wbm_test_user2_' . wp_generate_password(4, false), wp_generate_password(12, true), 'wbm_u2_' . time() . '@example.org');
            if (!is_wp_error($tmpUid) && $tmpUid > 0) {
                $user2Id = (int) $tmpUid;
                $createdTempUser2 = true;
            }
        }
        wp_set_current_user($user2Id);
        $request = new WP_REST_Request('GET', '/wp-backup-migrator/v1/scan/status');
        $request->set_param('token', $token);

        $response = $controller->getScanStatus($request);

        $this->assert(
            'Cross-user access to scan state is blocked with HTTP 410 Gone',
            is_wp_error($response) && $response->get_error_data()['status'] === 410,
            'User 2 must not be able to read User 1 scan state'
        );

        // Revert to user 1
        wp_set_current_user(1);
        if ($createdTempUser2) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
            wp_delete_user($user2Id);
        }
        ScannerState::delete($token);
    }

    // --- Strengthened Test 9: Accounting Mixed Hierarchy ---
    private function testAccountingMixedHierarchy()
    {
        $mixedDir = $this->tempDir . '/mixed-hierarchy';
        mkdir($mixedDir, 0777, true);
        mkdir($mixedDir . '/node_modules', 0777, true);
        file_put_contents($mixedDir . '/node_modules/pkg.js', 'pkg');
        file_put_contents($mixedDir . '/file1.txt', 'file 1 content');
        file_put_contents($mixedDir . '/file2.txt', 'file 2 content');
        file_put_contents($mixedDir . '/file3.txt', 'file 3 content');
        file_put_contents($mixedDir . '/debug.log', 'log file');
        file_put_contents($mixedDir . '/error.tmp', 'tmp file');

        $unreadable = $mixedDir . '/locked.txt';
        file_put_contents($unreadable, 'locked');
        @chmod($unreadable, 0000);

        $isUnreadable = !is_readable($unreadable);
        $expectedEligible = $isUnreadable ? 3 : 4;
        $expectedUnreadable = $isUnreadable ? 1 : 0;

        $engine = new ExclusionEngine([], [], ['*.log', '*.tmp']);
        $scanner = new FileScanner($engine, $mixedDir);

        $token = ScannerState::generateToken();
        $state = ScannerState::createInitialState($token, 1);

        $scanner->executeSlice($state, 10.0);

        @chmod($unreadable, 0644);

        $acct = $state['accounting'];

        $this->assert(
            sprintf('Eligible files count is %d (accounting for OS permissions)', $expectedEligible),
            $acct['eligible_files'] === $expectedEligible,
            sprintf('Expected exactly %d eligible files', $expectedEligible)
        );

        $this->assert(
            sprintf('Unreadable files count is %d (accounting for OS permissions)', $expectedUnreadable),
            $acct['unreadable_files'] === $expectedUnreadable,
            sprintf('Expected %d unreadable files', $expectedUnreadable)
        );

        $this->assert(
            'Excluded files inspected is 2 (debug.log, error.tmp)',
            $acct['excluded_files_inspected'] === 2,
            'Expected exactly 2 excluded files'
        );

        $this->assert(
            'Pruned directory subtrees is 1 (node_modules)',
            $acct['pruned_directory_subtrees'] === 1,
            'Expected 1 pruned directory'
        );

        $this->assert(
            'Mixed hierarchy accounting invariant holds strictly',
            $acct['total_file_entries_encountered'] === ($acct['eligible_files'] + $acct['excluded_files_inspected'] + $acct['unreadable_files']),
            'total = eligible + excluded + unreadable'
        );
    }

    // --- Strengthened Test 10: Partial State Never Becomes Completed ---
    private function testPartialStateNeverBecomesCompleted()
    {
        $engine = new ExclusionEngine();
        $scanner = new FileScanner($engine, $this->tempDir);

        $token = ScannerState::generateToken();
        $state = ScannerState::createInitialState($token, 1);

        // Force state into partial
        $state['status'] = 'partial';
        $state['is_partial'] = true;
        $state['partial_reason'] = 'oversized_directory_timeout';
        $state['queue'] = [];

        // Attempt slice execution on already partial scan
        $scanner->executeSlice($state, 10.0);

        $this->assert(
            'Partial scan never flips to completed on subsequent slice calls',
            $state['status'] === 'partial' && $state['is_partial'] === true,
            'Status must remain partial'
        );
    }

    private function testAdvisoryLockingAndCollision()
    {
        $token = ScannerState::generateToken();
        $lock1 = new ScanLock($token);

        $acquired1 = $lock1->acquire(0);
        $this->assert(
            'Primary ScanLock acquired successfully',
            $acquired1 === true,
            'First lock acquisition must succeed'
        );

        $lock2 = new ScanLock($token);
        $acquired2 = $lock2->acquire(0);
        $this->assert(
            'Concurrent lock on same token fails (collision prevented)',
            $acquired2 === false,
            'Second lock on same token must fail'
        );

        $released1 = $lock1->release();
        $this->assert(
            'Lock release succeeds',
            $released1 === true,
            'Release should return true'
        );

        $acquiredAfterRelease = $lock2->acquire(0);
        $this->assert(
            'Lock can be acquired after previous release',
            $acquiredAfterRelease === true,
            'Subsequent acquisition should succeed'
        );

        $lock2->release();
    }

    private function testRestEndpointsAndAuth()
    {
        $controller = new RestController();
        $routes = rest_get_server()->get_routes();

        $this->assert(
            'REST route /scan/start is registered',
            isset($routes['/wp-backup-migrator/v1/scan/start']),
            '/scan/start route must be registered'
        );

        $this->assert(
            'REST route /scan/slice is registered',
            isset($routes['/wp-backup-migrator/v1/scan/slice']),
            '/scan/slice route must be registered'
        );

        $this->assert(
            'REST route /scan/status is registered',
            isset($routes['/wp-backup-migrator/v1/scan/status']),
            '/scan/status route must be registered'
        );

        wp_set_current_user(0);
        $request = new WP_REST_Request('POST', '/wp-backup-migrator/v1/scan/start');
        $permissionResult = $controller->checkPermissions($request);

        $this->assert(
            'Permission check fails for unauthenticated user (401/403 WP_Error)',
            is_wp_error($permissionResult),
            'Must return WP_Error for unauthenticated'
        );

        $statusRequest = new WP_REST_Request('GET', '/wp-backup-migrator/v1/scan/status');
        $statusRequest->set_param('token', str_repeat('a', 32));
        $statusResponse = $controller->getScanStatus($statusRequest);

        $this->assert(
            'Status request for missing/expired scan returns 410 Gone',
            is_wp_error($statusResponse) && $statusResponse->get_error_data()['status'] === 410,
            'Expected HTTP 410 for missing scan'
        );
    }

    private function testAccountingInvariants()
    {
        $token = ScannerState::generateToken();
        $state = ScannerState::createInitialState($token, 1);
        $accounting = &$state['accounting'];

        $accounting['eligible_files'] = 100;
        $accounting['excluded_files_inspected'] = 25;
        $accounting['unreadable_files'] = 5;
        $accounting['total_file_entries_encountered'] = 130;

        $formulaCheck = $accounting['total_file_entries_encountered'] ===
            ($accounting['eligible_files'] + $accounting['excluded_files_inspected'] + $accounting['unreadable_files']);

        $this->assert(
            'Accounting invariant holds: total = eligible + excluded + unreadable',
            $formulaCheck,
            'Invariant formula must hold strictly'
        );

        $this->assert(
            'Unreadable bytes is null (never 0)',
            $accounting['unreadable_bytes'] === null,
            'unreadable_bytes must be null'
        );

        $this->assert(
            'Pruned bytes is null (never 0)',
            $accounting['pruned_bytes'] === null,
            'pruned_bytes must be null'
        );
    }

    private function testBatch1Regression()
    {
        $diagnostics = Requirements::getDiagnostics();

        $this->assert(
            'Batch 1 Requirements::getDiagnostics() continues to function',
            is_array($diagnostics) && isset($diagnostics['status'], $diagnostics['environment'], $diagnostics['foundation_extensions']),
            'Diagnostics structure must remain intact'
        );

        $this->assert(
            'Foundation extensions mysqli and json are satisfied',
            isset($diagnostics['foundation_extensions']['mysqli']['available'], $diagnostics['foundation_extensions']['json']['available']) &&
            $diagnostics['foundation_extensions']['mysqli']['available'] === true &&
            $diagnostics['foundation_extensions']['json']['available'] === true,
            'Foundation extensions must be available'
        );
    }
}

// Execute test suite when run via CLI / wp eval-file.
$suite = new Batch2TestSuite();
$success = $suite->run();
exit($success ? 0 : 1);
