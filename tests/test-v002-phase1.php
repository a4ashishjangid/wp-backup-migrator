<?php
/**
 * WP Backup & Migrator - v0.0.2 Phase 1 Tests (P0-1 Installer Security + P0-2 Restore Safety)
 *
 * Run via: wp eval-file wp-content/plugins/wp-backup-migrator/tests/test-v002-phase1.php
 */

namespace WBM\Tests;

use WBM\Installer\InstallerBuilder;
use WBM\Restore\RestorePreflight;
use WBM\Restore\FileRestorer;
use WBM\Restore\RestoreEngine;
use WBM\Jobs\JobManager;
use WBM\Storage\PackageManager;
use WBM\Storage\Schema;

if (!defined('ABSPATH')) {
    exit(1);
}

$passed = 0;
$failed = 0;
$assert = static function (string $name, bool $cond, string $detail = '') use (&$passed, &$failed): void {
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}" . ($detail !== '' ? " - {$detail}" : '') . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " - {$detail}" : '') . PHP_EOL;
    }
};

$tmpRoot = sys_get_temp_dir() . '/wbm_p1_test_' . bin2hex(random_bytes(4));
@mkdir($tmpRoot, 0755, true);

$cleanupDir = static function (string $dir) use (&$cleanupDir): void {
    if (!file_exists($dir) && !is_link($dir)) {
        return;
    }
    if (is_link($dir)) {
        @unlink($dir);
        return;
    }
    $items = @scandir($dir);
    if (is_array($items)) {
        foreach (array_diff($items, ['.', '..']) as $item) {
            $p = $dir . DIRECTORY_SEPARATOR . $item;
            (is_dir($p) && !is_link($p)) ? $cleanupDir($p) : @unlink($p);
        }
    }
    @rmdir($dir);
};

$createdPkgIds = [];
$createdJobIds = [];

try {
    // =========================================================================
    // PART 1: P0-1 STANDALONE INSTALLER SECURITY & CONFIG SAFETY
    // =========================================================================
    $instDir = $tmpRoot . '/installer_env';
    @mkdir($instDir, 0755, true);

    $tokenPlain = 'WbmSecretToken!99';
    $buildRes = InstallerBuilder::buildAndSave($instDir, [
        'package_id'   => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
        'package_name' => 'p1-test-pkg',
        'access_token' => $tokenPlain,
    ]);
    $instFile = $buildRes['file_path'] ?? '';
    $assert('P01.01_installer_generated', $instFile !== '' && file_exists($instFile));

    // Helper to execute unlock_installer via PHP CLI subprocess cleanly
    $runUnlockSubprocess = static function (string $phpFile, array $postData, string $cookieFile) use ($instDir): array {
        $script = <<<'PHP'
<?php
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_POST = json_decode(base64_decode($argv[1]), true);
$cookieFile = $argv[2];
if (file_exists($cookieFile)) {
    $c = json_decode(file_get_contents($cookieFile), true);
    if (is_array($c) && !empty($c['sid'])) {
        session_id($c['sid']);
    }
}
register_shutdown_function(static function () use ($cookieFile, $argv) {
    $out = ob_get_level() > 0 ? ob_get_clean() : '';
    file_put_contents($cookieFile, json_encode(['sid' => session_id(), 'csrf' => $_SESSION['wbm_unlock_csrf'] ?? '']));
    echo json_encode([
        'code' => http_response_code(),
        'locked' => file_exists(dirname($argv[3]) . '/.wbm_installer_done.lock'),
        'has_unlock_form' => strpos($out, 'unlock_installer') !== false,
        'has_err' => strpos($out, 'Authorization required') !== false || strpos($out, 'CSRF') !== false,
    ]);
});
ob_start();
include $argv[3];
PHP;
        $runner = $instDir . '/_run_unlock.php';
        file_put_contents($runner, $script);
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' ' . escapeshellarg(base64_encode(json_encode($postData))) . ' ' . escapeshellarg($cookieFile) . ' ' . escapeshellarg($phpFile);
        $raw = shell_exec($cmd);
        @unlink($runner);
        return json_decode((string) $raw, true) ?: [];
    };

    $doneLock = $instDir . '/.wbm_installer_done.lock';
    $cookieFile = $instDir . '/_cookie.json';
    file_put_contents($doneLock, "LOCKED\n");

    // Step A: Initial GET/POST to obtain session + CSRF token
    $r0 = $runUnlockSubprocess($instFile, [], $cookieFile);
    $csrf = json_decode((string) file_get_contents($cookieFile), true)['csrf'] ?? '';
    $assert('P01.02_locked_page_issues_csrf', $r0['locked'] === true && $csrf !== '');

    // Step B: Missing/invalid CSRF token must be rejected and keep lock
    $rBadCsrf = $runUnlockSubprocess($instFile, ['action' => 'unlock_installer', 'csrf_token' => 'bad_csrf', 'unlock_token' => $tokenPlain], $cookieFile);
    $assert('P01.03_invalid_csrf_rejected_lock_preserved', ($rBadCsrf['locked'] ?? false) === true && ($rBadCsrf['code'] ?? 0) === 403);

    // Step C: Unauthorized unlock (valid CSRF, wrong/empty token) must be rejected and keep lock
    $rBadAuth = $runUnlockSubprocess($instFile, ['action' => 'unlock_installer', 'csrf_token' => $csrf, 'unlock_token' => 'wrong_token'], $cookieFile);
    $assert('P01.04_unauthorized_unlock_rejected_lock_preserved', ($rBadAuth['locked'] ?? false) === true && ($rBadAuth['code'] ?? 0) === 403);

    // Step D: Authorized unlock (valid CSRF + valid token) removes lock
    $rOk = $runUnlockSubprocess($instFile, ['action' => 'unlock_installer', 'csrf_token' => $csrf, 'unlock_token' => $tokenPlain], $cookieFile);
    $assert('P01.05_authorized_unlock_removes_lock', ($rOk['locked'] ?? true) === false, json_encode($rOk));

    // Test file-backed deployment state & wp-config.php inside isolated subprocess
    $wpCfg = $instDir . '/wp-config.php';
    file_put_contents($wpCfg, "<?php\ndefine( 'DB_NAME', 'old_db' );\ndefine( 'DB_USER', 'old_u' );\ndefine( 'DB_PASSWORD', 'old_p' );\ndefine( 'DB_HOST', 'localhost' );\ndefine( 'WP_CACHE', true );\n\$table_prefix = 'old_';\n/* That's all, stop editing! Happy publishing. */\nrequire_once ABSPATH . 'wp-settings.php';\n");

    $instCode = file_get_contents($instFile);
    // Load class WbmStandaloneInstaller in a subprocess without running dispatch()
    $stateRunner = $instDir . '/_run_state_cfg.php';
    $stateScript = <<<'PHP'
<?php
$instSrc = file_get_contents($argv[1]);
$pos = strpos($instSrc, '// 4. Execute');
if ($pos === false) {
    $pos = strpos($instSrc, '$installer = new WbmStandaloneInstaller');
}
// Extract up to class end before instantiation
$instSrc = preg_replace('/\$installer\s*=\s*new\s+WbmStandaloneInstaller.*$/s', '', $instSrc);
$instSrc = str_replace('__FILE__', var_export($argv[1], true), $instSrc);
$instSrc = str_replace('__DIR__', var_export(dirname($argv[1]), true), $instSrc);
$tmpClass = dirname($argv[1]) . '/_class_only.php';
file_put_contents($tmpClass, $instSrc);
require_once $tmpClass;

$inst = new WbmStandaloneInstaller($embeddedConfig);
$rmSave = new ReflectionMethod($inst, 'saveDeployState');
$rmSave->setAccessible(true);
$rmLoad = new ReflectionMethod($inst, 'loadDeployState');
$rmLoad->setAccessible(true);
$rmCfg  = new ReflectionMethod($inst, 'deployConfigureWp');
$rmCfg->setAccessible(true);

$specialPass = 'p@ss$10\1\'quote"end';
$specialPrefix = 'wbm$1_';
$state = [
    'package_file' => 'pkg.wbma',
    'dest_url'     => 'https://example.org',
    'db_creds'     => [
        'host'   => 'localhost',
        'user'   => 'user$1',
        'pass'   => $specialPass,
        'name'   => 'db$2',
        'prefix' => $specialPrefix,
    ],
];

// 1. Save state, clear $_SESSION, reload from signed file
$rmSave->invoke($inst, $state);
unset($_SESSION['wbm_deploy_state']);
$reloaded = $rmLoad->invoke($inst, true);
$statePersisted = is_array($reloaded) && ($reloaded['db_creds']['pass'] ?? '') === $specialPass;

// 2. Tamper detection
unset($_SESSION['wbm_deploy_state']);
$raw = json_decode(file_get_contents(WBM_DEPLOY_STATE_FILE), true);
$raw['payload'] = str_replace('pkg.wbma', 'evil.wbma', $raw['payload']);
file_put_contents(WBM_DEPLOY_STATE_FILE, json_encode($raw));
$tamperBlocked = false;
try {
    $rmLoad->invoke($inst, true);
} catch (\Throwable $e) {
    $tamperBlocked = strpos($e->getMessage(), 'signature') !== false;
}

// 3. Expired state detection
$rmSave->invoke($inst, $state);
unset($_SESSION['wbm_deploy_state']);
$raw2 = json_decode(file_get_contents(WBM_DEPLOY_STATE_FILE), true);
$inner2 = json_decode($raw2['payload'], true);
$inner2['updated_at'] = time() - 8000;
$p2 = json_encode($inner2);
$rmKey = new ReflectionMethod($inst, 'getDeployStateSigningKey');
$rmKey->setAccessible(true);
$sig2 = hash_hmac('sha256', $p2, $rmKey->invoke($inst));
file_put_contents(WBM_DEPLOY_STATE_FILE, json_encode(['payload' => $p2, 'sig' => $sig2]));
$expiredBlocked = false;
try {
    $rmLoad->invoke($inst, true);
} catch (\Throwable $e) {
    $expiredBlocked = strpos($e->getMessage(), 'expired') !== false;
}

// 4. wp-config.php literal update + unrelated constant preservation
$rmSave->invoke($inst, $state);
ob_start();
$rmCfg->invoke($inst);
ob_end_clean();
$cfgText = file_get_contents(WBM_TARGET_DIR . '/wp-config.php');
$literalPassOk = strpos($cfgText, var_export($specialPass, true)) !== false;
$literalPrefixOk = strpos($cfgText, var_export($specialPrefix, true)) !== false;
$unrelatedPreserved = strpos($cfgText, "define( 'WP_CACHE', true );") !== false;
$authKeyCount = preg_match_all("/define\s*\(\s*'AUTH_KEY'/", $cfgText);

// Verify parsed constants by evaluating wp-config without wp-settings.php
$cfgEval = preg_replace('/require_once\s+ABSPATH.*$/m', '', $cfgText);
$cfgEvalFile = WBM_TARGET_DIR . '/_cfg_eval.php';
file_put_contents($cfgEvalFile, $cfgEval);
$table_prefix = '';
include $cfgEvalFile;
$parsedOk = (DB_PASSWORD === $specialPass) && ($table_prefix === $specialPrefix) && (DB_USER === 'user$1') && (DB_NAME === 'db$2');

// 5. Failed wp-config.php write handling (directory in place of wp-config.php)
$wpCfgWriteFail = false;
@rename(WBM_TARGET_DIR . '/wp-config.php', WBM_TARGET_DIR . '/wp-config.php.bak');
@mkdir(WBM_TARGET_DIR . '/wp-config.php', 0755, true);
try {
    $rmCfg->invoke($inst);
} catch (\Throwable $e) {
    $wpCfgWriteFail = strpos($e->getMessage(), 'wp-config.php') !== false;
}
@rmdir(WBM_TARGET_DIR . '/wp-config.php');
@rename(WBM_TARGET_DIR . '/wp-config.php.bak', WBM_TARGET_DIR . '/wp-config.php');

echo json_encode([
    'state_persisted'     => $statePersisted,
    'tamper_blocked'      => $tamperBlocked,
    'expired_blocked'     => $expiredBlocked,
    'literal_pass_ok'     => $literalPassOk,
    'literal_prefix_ok'   => $literalPrefixOk,
    'unrelated_preserved' => $unrelatedPreserved,
    'auth_key_count'      => $authKeyCount,
    'parsed_ok'           => $parsedOk,
    'wp_cfg_write_fail'   => $wpCfgWriteFail,
]);
PHP;
    file_put_contents($stateRunner, $stateScript);
    $rawSt = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($stateRunner) . ' ' . escapeshellarg($instFile) . ' 2>&1');
    $stOut = json_decode($rawSt, true) ?: [];
    if (empty($stOut)) {
        echo 'STATE_RAW=' . $rawSt . PHP_EOL;
    }
    $assert('P01.06_deploy_state_persists_across_session_loss', !empty($stOut['state_persisted']));
    $assert('P01.07_tampered_deploy_state_rejected', !empty($stOut['tamper_blocked']));
    $assert('P01.08_expired_deploy_state_rejected', !empty($stOut['expired_blocked']));
    $assert('P01.09_wpconfig_literal_special_chars_and_salts', !empty($stOut['literal_pass_ok']) && !empty($stOut['literal_prefix_ok']) && !empty($stOut['parsed_ok']) && ($stOut['auth_key_count'] ?? 0) === 1);
    $assert('P01.10_wpconfig_preserves_unrelated_constants', !empty($stOut['unrelated_preserved']));
    $assert('P01.11_wpconfig_write_failure_throws_cleanly', !empty($stOut['wp_cfg_write_fail']));

    // =========================================================================
    // PART 2: P0-2 RESTORE STAGING, PREFLIGHT & FILERESTORER SAFETY
    // =========================================================================
    Schema::install();

    // Test 2A: Partial FileRestorer sync failure never reports success => true
    $partialJobId = 'p1_partial_' . bin2hex(random_bytes(4));
    $stagingDir = FileRestorer::getStagingDirectory($partialJobId);
    @mkdir($stagingDir, 0755, true);
    $destDir = $tmpRoot . '/dest_partial';
    @mkdir($destDir, 0755, true);
    file_put_contents($stagingDir . '/good.txt', 'hello world');
    file_put_contents($stagingDir . '/blocked.txt', 'should fail');
    // Force failure on blocked.txt by making target path an existing directory
    @mkdir($destDir . '/blocked.txt', 0755, true);

    $syncCursor = [];
    $syncRes = FileRestorer::syncStagedFilesSlice($partialJobId, ['good.txt', 'blocked.txt'], $syncCursor, $destDir, 10.0);
    $assert('P02.01_partial_sync_fails_closed', $syncRes['success'] === false && !empty($syncRes['partial_files']) && ($syncRes['synced_count'] ?? 0) === 1);
    FileRestorer::cleanupStaging($partialJobId);

    // Test 2B: Create a valid test ZIP package and a corrupt-hash package in WBM storage
    $pkgDir = PackageManager::getPackageDirectory();
    @mkdir($pkgDir, 0755, true);

    global $wpdb;
    $markerTable = $wpdb->prefix . 'wbm_p1_marker_' . bin2hex(random_bytes(3));
    $wpdb->query("CREATE TABLE `{$markerTable}` (id INT PRIMARY KEY, val VARCHAR(64))");
    $wpdb->insert($markerTable, ['id' => 1, 'val' => 'ORIGINAL_LIVE_VALUE']);

    $badPkgId = bin2hex(random_bytes(16));
    $badZipPath = $pkgDir . '/p1_bad_' . $badPkgId . '.zip';
    $sqlContent = "UPDATE `{$markerTable}` SET val = 'OVERWRITTEN_BY_RESTORE' WHERE id = 1;\n";
    $zip = new \ZipArchive();
    $zip->open($badZipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    $zip->addFromString('database.sql', $sqlContent);
    $zip->addFromString('wp-content/p1-test.txt', 'corrupt payload');
    $zip->addFromString('manifest.json', json_encode([
        'manifest_version' => '1.0',
        'package' => ['has_database' => true, 'database' => ['sha256' => hash('sha256', $sqlContent)]],
        'entries' => [
            ['name' => 'database.sql', 'sha256' => hash('sha256', $sqlContent)],
            // Deliberately mismatched SHA-256 so file_extraction fails!
            ['name' => 'wp-content/p1-test.txt', 'sha256' => str_repeat('0', 64)],
        ],
    ]));
    $zip->close();

    PackageManager::registerPackage([
        'package_id' => $badPkgId,
        'job_id'     => 'job_' . $badPkgId,
        'name'       => 'P1 Bad Hash Pkg',
        'type'       => 'full',
        'file_name'  => basename($badZipPath),
        'file_path'  => $badZipPath,
        'file_size'  => filesize($badZipPath),
        'checksum'   => hash_file('sha256', $badZipPath),
        'is_valid'   => 1,
    ]);
    $createdPkgIds[] = $badPkgId;

    // Preflight detects corrupt archive
    $pfBad = RestorePreflight::validatePackage($badPkgId, 'full', $destDir);
    $assert('P02.02_preflight_rejects_corrupt_archive', $pfBad['valid'] === false);

    // Preflight rejects path traversal entry
    $travPkgId = bin2hex(random_bytes(16));
    $travZipPath = $pkgDir . '/p1_trav_' . $travPkgId . '.zip';
    $zipT = new \ZipArchive();
    $zipT->open($travZipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    $zipT->addFromString('database.sql', $sqlContent);
    $zipT->addFromString('../evil.php', '<?php echo 1;');
    $zipT->addFromString('manifest.json', json_encode(['format_version' => '1.0', 'entries' => []]));
    $zipT->close();
    PackageManager::registerPackage([
        'package_id' => $travPkgId,
        'job_id'     => 'job_' . $travPkgId,
        'name'       => 'P1 Trav Pkg',
        'type'       => 'full',
        'file_name'  => basename($travZipPath),
        'file_path'  => $travZipPath,
        'file_size'  => filesize($travZipPath),
        'checksum'   => hash_file('sha256', $travZipPath),
        'is_valid'   => 1,
    ]);
    $createdPkgIds[] = $travPkgId;
    $pfTrav = RestorePreflight::validatePackage($travPkgId, 'full', $destDir);
    $assert('P02.02b_preflight_blocks_path_traversal', $pfTrav['valid'] === false);

    // Preflight rejects non-writable/missing destination
    $pfBadDest = RestorePreflight::validatePackage($badPkgId, 'full', $tmpRoot . '/does_not_exist_dest');
    $assert('P02.03_preflight_rejects_invalid_destination', $pfBadDest['valid'] === false);

    // Build a second package with valid manifest in preflight, then corrupt staged/extracted check via FileRestorer
    // OR test insufficient disk space filter before destructive ops
    $goodPkgId = bin2hex(random_bytes(16));
    $goodZipPath = $pkgDir . '/p1_good_' . $goodPkgId . '.zip';
    $filePayload = 'clean file payload';
    $zip2 = new \ZipArchive();
    $zip2->open($goodZipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    $zip2->addFromString('database.sql', $sqlContent);
    $zip2->addFromString('p1-restored.txt', $filePayload);
    $zip2->addFromString('manifest.json', json_encode([
        'manifest_version' => '1.0',
        'package' => ['has_database' => true, 'database' => ['sha256' => hash('sha256', $sqlContent)]],
        'entries' => [
            ['name' => 'database.sql', 'sha256' => hash('sha256', $sqlContent)],
            ['name' => 'p1-restored.txt', 'sha256' => hash('sha256', $filePayload)],
        ],
    ]));
    $zip2->close();

    PackageManager::registerPackage([
        'package_id' => $goodPkgId,
        'job_id'     => 'job_' . $goodPkgId,
        'name'       => 'P1 Good Pkg',
        'type'       => 'full',
        'file_name'  => basename($goodZipPath),
        'file_path'  => $goodZipPath,
        'file_size'  => filesize($goodZipPath),
        'checksum'   => hash_file('sha256', $goodZipPath),
        'is_valid'   => 1,
    ]);
    $createdPkgIds[] = $goodPkgId;

    // Insufficient disk space blocks preflight
    $lowDiskFilter = static function () {
        return 1; // 1 byte free
    };
    add_filter('wbm_restore_preflight_free_space', $lowDiskFilter, 10, 2);
    $pfLowDisk = RestorePreflight::validatePackage($goodPkgId, 'full', $destDir);
    remove_filter('wbm_restore_preflight_free_space', $lowDiskFilter, 10);
    $assert('P02.04_preflight_blocks_insufficient_disk_space', $pfLowDisk['valid'] === false);

    // Verify RestoreEngine full mode runs file_extraction BEFORE database_import!
    $destClean = $tmpRoot . '/dest_clean';
    @mkdir($destClean, 0755, true);
    $jobId = JobManager::createJob('restore', $goodPkgId, [
        'package_id' => $goodPkgId,
        'mode'       => 'full',
        'root_path'  => $destClean,
    ]);
    $createdJobIds[] = $jobId;

    $rawJob = JobManager::getRawJob($jobId);
    $res1 = RestoreEngine::executeSlice($rawJob, 15.0);
    $rawAfter1 = JobManager::getRawJob($jobId);
    // After file_extraction completes in full mode, next stage MUST be database_import, and DB marker must STILL be ORIGINAL_LIVE_VALUE!
    $liveValDuringStaging = $wpdb->get_var("SELECT val FROM `{$markerTable}` WHERE id = 1");
    $assert(
        'P02.05_full_restore_stages_files_before_db_import',
        $rawAfter1['stage'] === 'database_import' && $liveValDuringStaging === 'ORIGINAL_LIVE_VALUE',
        'stage=' . $rawAfter1['stage'] . ' err=' . ($rawAfter1['error_message'] ?? '') . ' db=' . $liveValDuringStaging
    );

    // Next slice runs database_import -> file_sync
    $res2 = RestoreEngine::executeSlice($rawAfter1, 15.0);
    $rawAfter2 = JobManager::getRawJob($jobId);
    $assert('P02.06_db_import_transitions_to_file_sync', $rawAfter2['stage'] === 'file_sync');

    // Next slices run file_sync -> post_checks -> completed + cleanup
    $rawAfter4 = $rawAfter2;
    for ($i = 0; $i < 6 && !in_array($rawAfter4['status'], ['completed', 'failed', 'cancelled'], true); $i++) {
        RestoreEngine::executeSlice($rawAfter4, 15.0);
        $rawAfter4 = JobManager::getRawJob($jobId);
    }
    $stDirGood = FileRestorer::getStagingDirectory($jobId);
    $assert(
        'P02.07_restore_completes_and_cleans_staging',
        $rawAfter4['status'] === 'completed'
        && file_exists($destClean . '/p1-restored.txt')
        && !file_exists($stDirGood . '/p1-restored.txt')
        && !file_exists($stDirGood . '/database.sql'),
        'status=' . $rawAfter4['status'] . ' stage=' . $rawAfter4['stage']
    );

    // Test 2C: Failed file_sync preserves staging data and marks partial_files
    $destFail = $tmpRoot . '/dest_fail';
    @mkdir($destFail, 0755, true);
    @mkdir($destFail . '/p1-restored.txt', 0755, true); // Cause copy failure on promotion
    $jobFailId = JobManager::createJob('restore', $goodPkgId, [
        'package_id' => $goodPkgId,
        'mode'       => 'files',
        'root_path'  => $destFail,
    ]);
    $createdJobIds[] = $jobFailId;
    $rj = JobManager::getRawJob($jobFailId);
    RestoreEngine::executeSlice($rj, 15.0); // file_extraction -> file_sync
    $rj2 = JobManager::getRawJob($jobFailId);
    RestoreEngine::executeSlice($rj2, 15.0); // file_sync fails
    $rj3 = JobManager::getRawJob($jobFailId);
    $stFail = json_decode((string) $rj3['stage_state'], true);
    $assert(
        'P02.08_failed_sync_preserves_staging_and_reports_error',
        $rj3['status'] === 'failed'
        && !empty($stFail['staging_preserved'])
        && file_exists(FileRestorer::getStagingDirectory($jobFailId) . '/p1-restored.txt')
    );
    FileRestorer::cleanupStaging($jobFailId);

    // Test 2D: Database import failure preserves staging & marks partial_database
    $badSqlPkgId = bin2hex(random_bytes(16));
    $badSqlZipPath = $pkgDir . '/p1_badsql_' . $badSqlPkgId . '.zip';
    $badSqlContent = "INVALID SQL SYNTAX FORCED FAILURE;\n";
    $zip3 = new \ZipArchive();
    $zip3->open($badSqlZipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    $zip3->addFromString('database.sql', $badSqlContent);
    $zip3->addFromString('p1-db-fail.txt', 'staged file preserved');
    $zip3->addFromString('manifest.json', json_encode([
        'manifest_version' => '1.0',
        'package' => ['has_database' => true, 'database' => ['sha256' => hash('sha256', $badSqlContent)]],
        'entries' => [
            ['name' => 'database.sql', 'sha256' => hash('sha256', $badSqlContent)],
            ['name' => 'p1-db-fail.txt', 'sha256' => hash('sha256', 'staged file preserved')],
        ],
    ]));
    $zip3->close();
    PackageManager::registerPackage([
        'package_id' => $badSqlPkgId,
        'job_id'     => 'job_' . $badSqlPkgId,
        'name'       => 'P1 Bad SQL Pkg',
        'type'       => 'full',
        'file_name'  => basename($badSqlZipPath),
        'file_path'  => $badSqlZipPath,
        'file_size'  => filesize($badSqlZipPath),
        'checksum'   => hash_file('sha256', $badSqlZipPath),
        'is_valid'   => 1,
    ]);
    $createdPkgIds[] = $badSqlPkgId;
    $jobDbFailId = JobManager::createJob('restore', $badSqlPkgId, [
        'package_id' => $badSqlPkgId, 'mode' => 'full', 'root_path' => $destClean,
    ]);
    $createdJobIds[] = $jobDbFailId;
    $dbRj1 = JobManager::getRawJob($jobDbFailId);
    RestoreEngine::executeSlice($dbRj1, 15.0); // preflight + file_extraction -> database_import
    $dbRj2 = JobManager::getRawJob($jobDbFailId);
    RestoreEngine::executeSlice($dbRj2, 15.0); // database_import fails
    $dbRj3 = JobManager::getRawJob($jobDbFailId);
    $stDbFail = json_decode((string) $dbRj3['stage_state'], true);
    $assert(
        'P02.09_db_failure_preserves_staging_and_reports_partial_db',
        $dbRj3['status'] === 'failed'
        && ($dbRj3['error_code'] ?? '') === 'DATABASE_RESTORE_PARTIAL_FAILURE'
        && !empty($stDbFail['partial_database'])
        && !empty($stDbFail['staging_preserved'])
        && file_exists(FileRestorer::getStagingDirectory($jobDbFailId) . '/database.sql')
    );
    FileRestorer::cleanupStaging($jobDbFailId);

    // =========================================================================
    // PART 3: PHASE 1 CLOSURE — STANDALONE EXTRACTION, PROMOTION, CLEANUP & RETRY
    // =========================================================================
    $stClosureDir = $tmpRoot . '/standalone_closure';
    @mkdir($stClosureDir, 0755, true);
    $stClosureInstRes = InstallerBuilder::buildAndSave($stClosureDir, [
        'package_id'   => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
        'package_name' => 'p1-closure-pkg',
        'access_token' => 'ClosureToken!99',
    ]);
    $stClosureFile = $stClosureInstRes['file_path'] ?? '';
    $assert('P02.10_closure_installer_built', $stClosureFile !== '' && file_exists($stClosureFile));

    // Helper subprocess runner for standalone installer internal methods
    $runStandaloneClosureSubprocess = static function (string $phpFile, string $workDir, array $payload) {
        $script = <<<'PHP'
<?php
$workDir = $argv[1];
$payload = json_decode(base64_decode($argv[2]), true);
$phpFile = $argv[3];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
if (!defined('WBM_TARGET_DIR')) {
    define('WBM_TARGET_DIR', $workDir . '/target');
}
if (!defined('WBM_STAGING_DIR')) {
    define('WBM_STAGING_DIR', $workDir . '/staging');
}
@mkdir(WBM_TARGET_DIR, 0755, true);
@mkdir(WBM_STAGING_DIR, 0755, true);

$instSrc = file_get_contents($phpFile);
$instSrc = preg_replace('/\$installer\s*=\s*new\s+WbmStandaloneInstaller.*$/s', '', $instSrc);
$instSrc = str_replace('__FILE__', var_export($workDir . '/installer.php', true), $instSrc);
$instSrc = str_replace('__DIR__', var_export($workDir, true), $instSrc);
$tmpClass = $workDir . '/_class_only.php';
file_put_contents($tmpClass, $instSrc);
require_once $tmpClass;

$inst = new WbmStandaloneInstaller($embeddedConfig);
if (session_status() === PHP_SESSION_NONE) {
    @session_start();
}

$rmSave = new ReflectionMethod($inst, 'saveDeployState');
$rmSave->setAccessible(true);
$rmLoad = new ReflectionMethod($inst, 'loadDeployState');
$rmLoad->setAccessible(true);
$rmExtract = new ReflectionMethod($inst, 'deployExtractFiles');
$rmExtract->setAccessible(true);
$rmPromote = new ReflectionMethod($inst, 'promoteStagedFiles');
$rmPromote->setAccessible(true);
$rmCleanup = new ReflectionMethod($inst, 'actionCleanup');
$rmCleanup->setAccessible(true);
$rmKey = new ReflectionMethod($inst, 'getDeployStateSigningKey');
$rmKey->setAccessible(true);

$case = $payload['case'] ?? '';
$out = ['case' => $case];

if ($case === 'cross_deployment_state') {
    // Save state with current deployment, then tamper deployment_id / package_id with valid HMAC
    $rmSave->invoke($inst, ['package_file' => 'p.zip']);
    unset($_SESSION['wbm_deploy_state']);
    $raw = json_decode(file_get_contents(WBM_DEPLOY_STATE_FILE), true);
    $inner = json_decode($raw['payload'], true);
    $inner['deployment_id'] = 'other_deployment_id_999';
    $p = json_encode($inner);
    $sig = hash_hmac('sha256', $p, $rmKey->invoke($inst));
    file_put_contents(WBM_DEPLOY_STATE_FILE, json_encode(['payload' => $p, 'sig' => $sig]));
    $rejectedDeployment = false;
    try {
        $rmLoad->invoke($inst, true);
    } catch (\Throwable $e) {
        $rejectedDeployment = strpos($e->getMessage(), 'deployment') !== false;
    }

    $rmSave->invoke($inst, ['package_file' => 'p.zip']);
    unset($_SESSION['wbm_deploy_state']);
    $raw2 = json_decode(file_get_contents(WBM_DEPLOY_STATE_FILE), true);
    $inner2 = json_decode($raw2['payload'], true);
    $inner2['package_id'] = 'other_package_id_999';
    $p2 = json_encode($inner2);
    $sig2 = hash_hmac('sha256', $p2, $rmKey->invoke($inst));
    file_put_contents(WBM_DEPLOY_STATE_FILE, json_encode(['payload' => $p2, 'sig' => $sig2]));
    $rejectedPackage = false;
    try {
        $rmLoad->invoke($inst, true);
    } catch (\Throwable $e) {
        $rejectedPackage = strpos($e->getMessage(), 'package') !== false;
    }
    $out['rejected_deployment'] = $rejectedDeployment;
    $out['rejected_package'] = $rejectedPackage;
} elseif ($case === 'zip_hash_mismatch_preserves_live') {
    file_put_contents(WBM_TARGET_DIR . '/live.txt', 'ORIGINAL_LIVE_CONTENT');
    $zipPath = $workDir . '/bad_hash.zip';
    $z = new \ZipArchive();
    $z->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    $z->addFromString('live.txt', 'CORRUPTED_NEW_CONTENT');
    $z->close();
    $rmSave->invoke($inst, [
        'package_file' => $zipPath,
        'manifest' => [
            'entries' => [
                ['name' => 'live.txt', 'sha256' => str_repeat('0', 64)],
            ],
        ],
    ]);
    $threw = false;
    try {
        ob_start();
        $rmExtract->invoke($inst, $zipPath);
        ob_end_clean();
    } catch (\Throwable $e) {
        if (ob_get_level() > 0) { ob_end_clean(); }
        $threw = true;
    }
    $out['threw'] = $threw;
    $out['live_intact'] = file_get_contents(WBM_TARGET_DIR . '/live.txt') === 'ORIGINAL_LIVE_CONTENT';
    $out['staging_exists'] = is_dir(WBM_STAGING_DIR . '/files');
} elseif ($case === 'zip_traversal_rejected') {
    file_put_contents(WBM_TARGET_DIR . '/safe.txt', 'SAFE_LIVE');
    $zipPath = $workDir . '/traversal.zip';
    $z = new \ZipArchive();
    $z->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    $z->addFromString('../evil.txt', 'pwned');
    $z->close();
    $rmSave->invoke($inst, [
        'package_file' => $zipPath,
        'manifest' => [
            'entries' => [
                ['name' => '../evil.txt', 'sha256' => hash('sha256', 'pwned')],
            ],
        ],
    ]);
    $threw = false;
    $errMsg = '';
    try {
        ob_start();
        $rmExtract->invoke($inst, $zipPath);
        ob_end_clean();
    } catch (\Throwable $e) {
        if (ob_get_level() > 0) { ob_end_clean(); }
        $threw = true;
        $errMsg = $e->getMessage();
    }
    $out['threw'] = $threw;
    $out['err'] = $errMsg;
    $out['evil_absent'] = !file_exists($workDir . '/evil.txt') && !file_exists(WBM_TARGET_DIR . '/evil.txt');
    $out['live_intact'] = file_get_contents(WBM_TARGET_DIR . '/safe.txt') === 'SAFE_LIVE';
} elseif ($case === 'wbma_invalid_entry_preserves_live') {
    file_put_contents(WBM_TARGET_DIR . '/wbma_live.txt', 'WBMA_ORIGINAL');
    $wbmaPath = $workDir . '/bad_entry.wbma';
    // Craft a minimal invalid/truncated .wbma file to trigger WbmArchiveReader failure
    file_put_contents($wbmaPath, "WBMA\x01\x00\x00\x00CORRUPT_HEADER_AND_NO_VALID_TOC");
    $rmSave->invoke($inst, ['package_file' => $wbmaPath, 'manifest' => ['entries' => []]]);
    $threw = false;
    try {
        ob_start();
        $rmExtract->invoke($inst, $wbmaPath);
        ob_end_clean();
    } catch (\Throwable $e) {
        if (ob_get_level() > 0) { ob_end_clean(); }
        $threw = true;
    }
    $out['threw'] = $threw;
    $out['live_intact'] = file_get_contents(WBM_TARGET_DIR . '/wbma_live.txt') === 'WBMA_ORIGINAL';
} elseif ($case === 'partial_promotion_failure_preserves_staging') {
    $stagingFiles = WBM_STAGING_DIR . '/files';
    @mkdir($stagingFiles, 0755, true);
    file_put_contents($stagingFiles . '/first.txt', 'FIRST_OK');
    file_put_contents($stagingFiles . '/second.txt', 'SECOND_BLOCKED');
    // Make target/second.txt a directory so copy() fails deterministically
    @mkdir(WBM_TARGET_DIR . '/second.txt', 0755, true);
    $state = ['package_file' => 'p.zip'];
    $rmSave->invoke($inst, $state);
    $threw = false;
    try {
        $rmPromote->invokeArgs($inst, [$stagingFiles, ['first.txt', 'second.txt'], &$state]);
    } catch (\Throwable $e) {
        $threw = true;
    }
    $reloaded = $rmLoad->invoke($inst, false);
    $out['threw'] = $threw;
    $out['partial_files'] = !empty($reloaded['partial_files']);
    $out['staging_preserved'] = file_exists($stagingFiles . '/second.txt');
} elseif ($case === 'cleanup_success_and_failure') {
    // 1) Success path
    @mkdir(WBM_STAGING_DIR . '/files', 0755, true);
    file_put_contents(WBM_STAGING_DIR . '/files/a.txt', 'hello');
    file_put_contents(WBM_TARGET_DIR . '/.wbm_installer_done.lock', 'LOCK');
    ob_start();
    $rmCleanup->invoke($inst);
    $jsonOk = json_decode((string) ob_get_clean(), true);
    $out['ok_success'] = !empty($jsonOk['success']) && !empty($jsonOk['staging_cleaned']) && ($jsonOk['cleanup_error'] ?? null) === null;
    $out['staging_gone'] = !is_dir(WBM_STAGING_DIR);

    // 2) Failure path: hold an open file handle inside WBM_STAGING_DIR so Windows rmdir/unlink fails
    @mkdir(WBM_STAGING_DIR . '/locked_sub', 0755, true);
    $lockedFile = WBM_STAGING_DIR . '/locked_sub/hold.lock';
    $fh = fopen($lockedFile, 'wb');
    fwrite($fh, 'LOCKED');
    ob_start();
    $rmCleanup->invoke($inst);
    $jsonFail = json_decode((string) ob_get_clean(), true);
    fclose($fh);
    $out['fail_reported'] = ($jsonFail['success'] ?? true) === false
        && ($jsonFail['staging_cleaned'] ?? true) === false
        && !empty($jsonFail['cleanup_error']);
}
echo json_encode($out);
PHP;
        $runner = $workDir . '/_run_closure_' . $payload['case'] . '.php';
        @mkdir($workDir, 0755, true);
        file_put_contents($runner, $script);
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' ' . escapeshellarg($workDir) . ' ' . escapeshellarg(base64_encode(json_encode($payload))) . ' ' . escapeshellarg($phpFile);
        $raw = shell_exec($cmd);
        @unlink($runner);
        return json_decode((string) $raw, true) ?: [];
    };

    $rCross = $runStandaloneClosureSubprocess($stClosureFile, $stClosureDir . '/c_cross', ['case' => 'cross_deployment_state']);
    $assert(
        'P02.11_cross_deployment_and_package_state_rejected',
        !empty($rCross['rejected_deployment']) && !empty($rCross['rejected_package'])
    );

    $rZipFail = $runStandaloneClosureSubprocess($stClosureFile, $stClosureDir . '/c_zipfail', ['case' => 'zip_hash_mismatch_preserves_live']);
    $assert(
        'P02.12_standalone_zip_hash_failure_preserves_live_and_staging',
        !empty($rZipFail['threw']) && !empty($rZipFail['live_intact']) && !empty($rZipFail['staging_exists'])
    );

    $rTrav = $runStandaloneClosureSubprocess($stClosureFile, $stClosureDir . '/c_trav', ['case' => 'zip_traversal_rejected']);
    $assert(
        'P02.13_standalone_traversal_entry_rejected_live_intact',
        !empty($rTrav['threw']) && !empty($rTrav['evil_absent']) && !empty($rTrav['live_intact'])
    );

    $rWbma = $runStandaloneClosureSubprocess($stClosureFile, $stClosureDir . '/c_wbma', ['case' => 'wbma_invalid_entry_preserves_live']);
    $assert(
        'P02.14_standalone_wbma_failure_preserves_live',
        !empty($rWbma['threw']) && !empty($rWbma['live_intact'])
    );

    $rProm = $runStandaloneClosureSubprocess($stClosureFile, $stClosureDir . '/c_prom', ['case' => 'partial_promotion_failure_preserves_staging']);
    $assert(
        'P02.15_standalone_partial_promotion_sets_flag_and_preserves_staging',
        !empty($rProm['threw']) && !empty($rProm['partial_files']) && !empty($rProm['staging_preserved'])
    );

    $rClean = $runStandaloneClosureSubprocess($stClosureFile, $stClosureDir . '/c_clean', ['case' => 'cleanup_success_and_failure']);
    $assert(
        'P02.16_standalone_cleanup_success_reported_and_staging_removed',
        !empty($rClean['ok_success']) && !empty($rClean['staging_gone'])
    );
    $assert(
        'P02.17_standalone_cleanup_failure_explicitly_reported',
        !empty($rClean['fail_reported'])
    );

    // P02.18: Restore retry when previous staging data already exists in RestoreEngine/FileRestorer
    $destRetry = $tmpRoot . '/dest_retry';
    @mkdir($destRetry, 0755, true);
    $jobRetryId = JobManager::createJob('restore', $goodPkgId, [
        'package_id' => $goodPkgId,
        'mode'       => 'files',
        'root_path'  => $destRetry,
    ]);
    $createdJobIds[] = $jobRetryId;
    $preStagingDir = FileRestorer::getStagingDirectory($jobRetryId);
    @mkdir($preStagingDir, 0755, true);
    file_put_contents($preStagingDir . '/stale_previous_attempt.txt', 'STALE_DATA');
    $retryJ = JobManager::getRawJob($jobRetryId);
    for ($i = 0; $i < 6 && !in_array($retryJ['status'], ['completed', 'failed', 'cancelled'], true); $i++) {
        RestoreEngine::executeSlice($retryJ, 15.0);
        $retryJ = JobManager::getRawJob($jobRetryId);
    }
    $assert(
        'P02.18_restore_retry_with_existing_staging_succeeds_cleanly',
        $retryJ['status'] === 'completed'
        && file_exists($destRetry . '/p1-restored.txt')
        && !file_exists($preStagingDir . '/p1-restored.txt')
        && !file_exists($preStagingDir . '/stale_previous_attempt.txt')
    );
    FileRestorer::cleanupStaging($jobRetryId);

    // =========================================================================
    // PART 4: FINAL AUDIT — WBMA E2E, PROMOTION RECOVERY & CRON CACHE TESTS
    // =========================================================================
    // Helper to build a valid .wbma archive using WbmArchiveWriter
    $buildValidWbma = static function (string $destWbmaPath, array $filesMap, array $overrideHashes = []): void {
        $init = \WBM\Archive\WbmArchiveWriter::initializeArchive($destWbmaPath);
        if (empty($init['ok'])) {
            throw new \RuntimeException('Failed to init WBMA: ' . ($init['error'] ?? 'unknown'));
        }
        $fp = fopen($destWbmaPath, 'r+b');
        fseek($fp, 0, SEEK_END);
        $checkpoint = ['bytes_written' => 16, 'dir_count' => 0, 'file_count' => 0];
        $entries = [];
        $seenDirs = [];
        foreach ($filesMap as $relPath => $content) {
            $dir = dirname($relPath);
            if ($dir !== '.' && $dir !== '' && empty($seenDirs[$dir])) {
                \WBM\Archive\WbmArchiveWriter::writeDirRecord($fp, $dir, 0755, time(), $checkpoint);
                $seenDirs[$dir] = true;
            }
            $len = strlen($content);
            \WBM\Archive\WbmArchiveWriter::writeStreamStart(
                $fp,
                \WBM\Archive\WbmArchiveWriter::RECORD_FILE_START,
                0644,
                time(),
                $len,
                1,
                $relPath,
                $checkpoint
            );
            \WBM\Archive\WbmArchiveWriter::writeChunk($fp, 0, $content, true, $checkpoint);
            \WBM\Archive\WbmArchiveWriter::writeStreamEnd(
                $fp,
                \WBM\Archive\WbmArchiveWriter::RECORD_FILE_END,
                1,
                $len,
                $checkpoint
            );
            $entries[] = [
                'name'   => $relPath,
                'size'   => $len,
                'sha256' => $overrideHashes[$relPath] ?? hash('sha256', $content),
            ];
        }
        $manifestJson = json_encode([
            'manifest_version' => '1.0',
            'package'          => ['has_database' => false, 'has_files' => true],
            'entries'          => $entries,
        ]);
        \WBM\Archive\WbmArchiveWriter::writeManifestAndFooter($fp, $manifestJson, count($seenDirs), count($filesMap), $checkpoint);
        fclose($fp);
    };

    // P02.19: End-to-end valid WBMA restore through actual standalone deploy_slice + cleanup flow
    $wbmaWork = $stClosureDir . '/wbma_e2e';
    $wbmaTarget = $wbmaWork . '/target';
    $wbmaStaging = $wbmaWork . '/staging';
    @mkdir($wbmaTarget, 0755, true);
    @mkdir($wbmaStaging, 0755, true);
    $wbmaFiles = [
        'wbma_one.txt'        => "WBMA E2E FILE ONE\n" . str_repeat('A', 256),
        'subdir/wbma_two.txt' => "WBMA E2E FILE TWO\n" . str_repeat('B', 512),
    ];
    $wbmaArchivePath = $wbmaTarget . '/e2e_test.wbma';
    $buildValidWbma($wbmaArchivePath, $wbmaFiles);

    $wbmaScript = <<<'PHP'
<?php
$workDir = $argv[1];
$phpFile = $argv[2];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
if (!defined('WBM_TARGET_DIR')) { define('WBM_TARGET_DIR', $workDir . '/target'); }
if (!defined('WBM_STAGING_DIR')) { define('WBM_STAGING_DIR', $workDir . '/staging'); }
$instSrc = file_get_contents($phpFile);
$instSrc = preg_replace('/\$installer\s*=\s*new\s+WbmStandaloneInstaller.*$/s', '', $instSrc);
$instSrc = str_replace('__FILE__', var_export($workDir . '/target/installer.php', true), $instSrc);
$instSrc = str_replace('__DIR__', var_export($workDir . '/target', true), $instSrc);
$tmpClass = $workDir . '/_wbma_class.php';
file_put_contents($tmpClass, $instSrc);
require_once $tmpClass;
if (session_status() === PHP_SESSION_NONE) { @session_start(); }

$inst = new WbmStandaloneInstaller($embeddedConfig);
$rmSlice = new ReflectionMethod($inst, 'actionDeploySlice');
$rmSlice->setAccessible(true);
$rmCleanup = new ReflectionMethod($inst, 'actionCleanup');
$rmCleanup->setAccessible(true);

$_POST = ['phase' => 'init', 'package_file' => 'e2e_test.wbma'];
ob_start();
$rmSlice->invoke($inst);
$initRes = json_decode((string) ob_get_clean(), true);

$_POST = ['phase' => 'extract_files', 'package_file' => 'e2e_test.wbma'];
ob_start();
$rmSlice->invoke($inst);
$extRes = json_decode((string) ob_get_clean(), true);

$stagedBeforeCleanup = file_exists(WBM_STAGING_DIR . '/files/wbma_one.txt')
    && file_exists(WBM_STAGING_DIR . '/files/subdir/wbma_two.txt');

ob_start();
$rmCleanup->invoke($inst);
$cleanRes = json_decode((string) ob_get_clean(), true);

echo json_encode([
    'init_ok'               => !empty($initRes['success']),
    'extract_ok'            => !empty($extRes['success']) && !empty($extRes['done']),
    'staged_before_cleanup' => $stagedBeforeCleanup,
    'cleanup_ok'            => !empty($cleanRes['success']) && !empty($cleanRes['staging_cleaned']),
    'staging_removed'       => !is_dir(WBM_STAGING_DIR),
    'dest_one_sha'          => is_file(WBM_TARGET_DIR . '/wbma_one.txt') ? hash_file('sha256', WBM_TARGET_DIR . '/wbma_one.txt') : '',
    'dest_two_sha'          => is_file(WBM_TARGET_DIR . '/subdir/wbma_two.txt') ? hash_file('sha256', WBM_TARGET_DIR . '/subdir/wbma_two.txt') : '',
]);
PHP;
    $wbmaRunner = $wbmaWork . '/_run_wbma_e2e.php';
    file_put_contents($wbmaRunner, $wbmaScript);
    $wbmaOut = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($wbmaRunner) . ' ' . escapeshellarg($wbmaWork) . ' ' . escapeshellarg($stClosureFile)), true) ?: [];
    @unlink($wbmaRunner);
    $assert(
        'P02.19_wbma_e2e_standalone_restore_and_cleanup',
        !empty($wbmaOut['init_ok'])
        && !empty($wbmaOut['extract_ok'])
        && !empty($wbmaOut['staged_before_cleanup'])
        && !empty($wbmaOut['cleanup_ok'])
        && !empty($wbmaOut['staging_removed'])
        && ($wbmaOut['dest_one_sha'] ?? '') === hash('sha256', $wbmaFiles['wbma_one.txt'])
        && ($wbmaOut['dest_two_sha'] ?? '') === hash('sha256', $wbmaFiles['subdir/wbma_two.txt'])
    );

    // P02.20: WBMA extraction interruption (2nd file checksum mismatch) preserves live destination & staging
    $wbmaIntWork = $stClosureDir . '/wbma_int';
    $wbmaIntTarget = $wbmaIntWork . '/target';
    @mkdir($wbmaIntTarget, 0755, true);
    @mkdir($wbmaIntWork . '/staging', 0755, true);
    file_put_contents($wbmaIntTarget . '/wbma_one.txt', 'ORIGINAL_WBMA_LIVE');
    $buildValidWbma($wbmaIntTarget . '/int_test.wbma', $wbmaFiles, [
        'subdir/wbma_two.txt' => str_repeat('f', 64), // force checksum failure after wbma_one.txt
    ]);
    $wbmaIntScript = <<<'PHP'
<?php
$workDir = $argv[1];
$phpFile = $argv[2];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
if (!defined('WBM_TARGET_DIR')) { define('WBM_TARGET_DIR', $workDir . '/target'); }
if (!defined('WBM_STAGING_DIR')) { define('WBM_STAGING_DIR', $workDir . '/staging'); }
$instSrc = file_get_contents($phpFile);
$instSrc = preg_replace('/\$installer\s*=\s*new\s+WbmStandaloneInstaller.*$/s', '', $instSrc);
$instSrc = str_replace('__FILE__', var_export($workDir . '/target/installer.php', true), $instSrc);
$instSrc = str_replace('__DIR__', var_export($workDir . '/target', true), $instSrc);
$tmpClass = $workDir . '/_wbma_int_class.php';
file_put_contents($tmpClass, $instSrc);
require_once $tmpClass;
if (session_status() === PHP_SESSION_NONE) { @session_start(); }

$inst = new WbmStandaloneInstaller($embeddedConfig);
$rmSlice = new ReflectionMethod($inst, 'actionDeploySlice');
$rmSlice->setAccessible(true);

$_POST = ['phase' => 'init', 'package_file' => 'int_test.wbma'];
ob_start();
$rmSlice->invoke($inst);
ob_end_clean();

$_POST = ['phase' => 'extract_files', 'package_file' => 'int_test.wbma'];
ob_start();
$rmSlice->invoke($inst);
$extRes = json_decode((string) ob_get_clean(), true);

echo json_encode([
    'extract_failed' => ($extRes['success'] ?? true) === false,
    'live_intact'    => file_get_contents(WBM_TARGET_DIR . '/wbma_one.txt') === 'ORIGINAL_WBMA_LIVE',
    'staging_kept'   => is_dir(WBM_STAGING_DIR . '/files'),
]);
PHP;
    $wbmaIntRunner = $wbmaIntWork . '/_run_wbma_int.php';
    file_put_contents($wbmaIntRunner, $wbmaIntScript);
    $wbmaIntOut = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($wbmaIntRunner) . ' ' . escapeshellarg($wbmaIntWork) . ' ' . escapeshellarg($stClosureFile)), true) ?: [];
    @unlink($wbmaIntRunner);
    $assert(
        'P02.20_wbma_extraction_interruption_preserves_live_and_staging',
        !empty($wbmaIntOut['extract_failed']) && !empty($wbmaIntOut['live_intact']) && !empty($wbmaIntOut['staging_kept'])
    );

    // P02.21: Fault-injection when overwriting existing live destination files during promotion + safe retry
    $promRecWork = $stClosureDir . '/prom_rec';
    @mkdir($promRecWork . '/target', 0755, true);
    @mkdir($promRecWork . '/staging/files', 0755, true);
    $promRecScript = <<<'PHP'
<?php
$workDir = $argv[1];
$phpFile = $argv[2];
if (!defined('WBM_TARGET_DIR')) { define('WBM_TARGET_DIR', $workDir . '/target'); }
if (!defined('WBM_STAGING_DIR')) { define('WBM_STAGING_DIR', $workDir . '/staging'); }
$instSrc = file_get_contents($phpFile);
$instSrc = preg_replace('/\$installer\s*=\s*new\s+WbmStandaloneInstaller.*$/s', '', $instSrc);
$instSrc = str_replace('__FILE__', var_export($workDir . '/target/installer.php', true), $instSrc);
$instSrc = str_replace('__DIR__', var_export($workDir . '/target', true), $instSrc);
$tmpClass = $workDir . '/_prom_rec_class.php';
file_put_contents($tmpClass, $instSrc);
require_once $tmpClass;
if (session_status() === PHP_SESSION_NONE) { @session_start(); }

$inst = new WbmStandaloneInstaller($embeddedConfig);
$rmSave = new ReflectionMethod($inst, 'saveDeployState');
$rmSave->setAccessible(true);
$rmLoad = new ReflectionMethod($inst, 'loadDeployState');
$rmLoad->setAccessible(true);
$rmPromote = new ReflectionMethod($inst, 'promoteStagedFiles');
$rmPromote->setAccessible(true);

file_put_contents(WBM_TARGET_DIR . '/existing_a.txt', 'OLD_LIVE_A');
file_put_contents(WBM_TARGET_DIR . '/existing_b.txt', 'OLD_LIVE_B');
file_put_contents(WBM_STAGING_DIR . '/files/existing_a.txt', 'NEW_STAGED_A');
file_put_contents(WBM_STAGING_DIR . '/files/existing_b.txt', 'NEW_STAGED_B');

$state = ['package_file' => 'p.wbma'];
$rmSave->invoke($inst, $state);

// Make existing_b.txt read-only so unlink/rename/copy replacement fails deterministically on Windows
@chmod(WBM_TARGET_DIR . '/existing_b.txt', 0444);
$failedOnB = false;
try {
    $rmPromote->invokeArgs($inst, [WBM_STAGING_DIR . '/files', ['existing_a.txt', 'existing_b.txt'], &$state]);
} catch (\Throwable $e) {
    $failedOnB = true;
}
@chmod(WBM_TARGET_DIR . '/existing_b.txt', 0644);

$reloaded = $rmLoad->invoke($inst, false);
$bIntact = file_get_contents(WBM_TARGET_DIR . '/existing_b.txt') === 'OLD_LIVE_B';
$stagingKept = file_get_contents(WBM_STAGING_DIR . '/files/existing_b.txt') === 'NEW_STAGED_B';
$partialFlag = !empty($reloaded['partial_files']);

// Retry promotion now that lock is released
$retryCount = $rmPromote->invokeArgs($inst, [WBM_STAGING_DIR . '/files', ['existing_a.txt', 'existing_b.txt'], &$state]);

echo json_encode([
    'failed_on_b'   => $failedOnB,
    'b_intact'      => $bIntact,
    'staging_kept'  => $stagingKept,
    'partial_flag'  => $partialFlag,
    'retry_ok'      => $retryCount === 2 && file_get_contents(WBM_TARGET_DIR . '/existing_b.txt') === 'NEW_STAGED_B',
]);
PHP;
    $promRecRunner = $promRecWork . '/_run_prom_rec.php';
    file_put_contents($promRecRunner, $promRecScript);
    $promRecOut = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($promRecRunner) . ' ' . escapeshellarg($promRecWork) . ' ' . escapeshellarg($stClosureFile)), true) ?: [];
    @unlink($promRecRunner);
    $assert(
        'P02.21_promotion_interruption_existing_live_file_recovery',
        !empty($promRecOut['failed_on_b'])
        && !empty($promRecOut['b_intact'])
        && !empty($promRecOut['staging_kept'])
        && !empty($promRecOut['partial_flag'])
        && !empty($promRecOut['retry_ok'])
    );

    // P02.22: Cron cache invalidation, no duplicate ticks, and unrelated cron event preservation
    $unrelatedHook = 'wbm_test_unrelated_cron_hook_' . bin2hex(random_bytes(3));
    $unrelatedTime = time() + 7200;
    wp_schedule_single_event($unrelatedTime, $unrelatedHook, ['keep_me']);

    $destCron = $tmpRoot . '/dest_cron';
    @mkdir($destCron, 0755, true);
    $jobCronId = JobManager::createJob('restore', $goodPkgId, [
        'package_id' => $goodPkgId,
        'mode'       => 'files',
        'root_path'  => $destCron,
    ]);
    $createdJobIds[] = $jobCronId;

    \WBM\Jobs\BackgroundRunner::ensureWorkerScheduled($jobCronId);
    \WBM\Jobs\BackgroundRunner::ensureWorkerScheduled($jobCronId); // call twice: must not duplicate
    $cronArr = _get_cron_array();
    $tickCount = 0;
    if (is_array($cronArr)) {
        foreach ($cronArr as $ts => $hooks) {
            if (!empty($hooks[\WBM\Jobs\BackgroundRunner::CRON_WORKER_HOOK])) {
                foreach ($hooks[\WBM\Jobs\BackgroundRunner::CRON_WORKER_HOOK] as $sig => $ev) {
                    if (($ev['args'][0] ?? null) === $jobCronId) {
                        $tickCount++;
                    }
                }
            }
        }
    }
    $runningTickOk = ($tickCount === 1);

    // Simulate persistent object-cache divergence: add a 2nd unrelated event directly in DB
    // while in-memory cache is stale, then complete the restore job.
    $dbCronHook = 'wbm_test_db_only_cron_' . bin2hex(random_bytes(3));
    $dbCronArr = $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'cron'");
    $dbCronUnserialized = is_string($dbCronArr) ? maybe_unserialize($dbCronArr) : [];
    if (is_array($dbCronUnserialized)) {
        $dbCronUnserialized[$unrelatedTime + 60][$dbCronHook][md5(serialize([]))] = ['schedule' => false, 'args' => []];
        $wpdb->update($wpdb->options, ['option_value' => serialize($dbCronUnserialized)], ['option_name' => 'cron']);
    }

    $cronJ = JobManager::getRawJob($jobCronId);
    for ($i = 0; $i < 6 && !in_array($cronJ['status'], ['completed', 'failed', 'cancelled'], true); $i++) {
        RestoreEngine::executeSlice($cronJ, 15.0);
        $cronJ = JobManager::getRawJob($jobCronId);
    }

    $noLingeringTick = wp_next_scheduled(\WBM\Jobs\BackgroundRunner::CRON_WORKER_HOOK, [$jobCronId]) === false;
    $unrelatedPreserved = wp_next_scheduled($unrelatedHook, ['keep_me']) !== false;
    $dbUnrelatedPreserved = wp_next_scheduled($dbCronHook, []) !== false;

    wp_clear_scheduled_hook($unrelatedHook, ['keep_me']);
    wp_clear_scheduled_hook($dbCronHook, []);
    FileRestorer::cleanupStaging($jobCronId);

    $assert(
        'P02.22_cron_cache_invalidation_and_unrelated_events',
        $cronJ['status'] === 'completed'
        && $runningTickOk
        && $noLingeringTick
        && $unrelatedPreserved
        && $dbUnrelatedPreserved
    );

    // =========================================================================
    // PART 5: REGULAR RESTORE SAFE PER-FILE PROMOTION (FileRestorer)
    // =========================================================================
    $frPromoJobId = 'p1_fr_promo_' . bin2hex(random_bytes(4));
    $frStage = FileRestorer::getStagingDirectory($frPromoJobId);
    $frDest = $tmpRoot . '/fr_safe_promo_dest';
    @mkdir($frStage, 0755, true);
    @mkdir($frDest, 0755, true);

    $noTmpFiles = static function (string $dir): bool {
        $matches = glob($dir . '/*.wbm_tmp_*');
        $baks = glob($dir . '/*.wbm_bak_*');
        return empty($matches) && empty($baks);
    };

    // P02.23: Successful promotion when destination file does not exist
    file_put_contents($frStage . '/new_file.txt', 'BRAND_NEW_STAGED');
    $frCursor = [];
    $resNew = FileRestorer::syncStagedFilesSlice($frPromoJobId, ['new_file.txt'], $frCursor, $frDest, 10.0);
    $assert(
        'P02.23_fr_promote_new_file_and_clean_temp',
        !empty($resNew['success'])
        && file_get_contents($frDest . '/new_file.txt') === 'BRAND_NEW_STAGED'
        && $noTmpFiles($frDest)
    );

    // P02.24: Successful replacement of existing destination file
    file_put_contents($frDest . '/replace_me.txt', 'OLD_LIVE_CONTENT');
    file_put_contents($frStage . '/replace_me.txt', 'NEW_LIVE_CONTENT');
    $frCursor = [];
    $resRep = FileRestorer::syncStagedFilesSlice($frPromoJobId, ['replace_me.txt'], $frCursor, $frDest, 10.0);
    $assert(
        'P02.24_fr_replace_existing_file_and_clean_temp',
        !empty($resRep['success'])
        && file_get_contents($frDest . '/replace_me.txt') === 'NEW_LIVE_CONTENT'
        && $noTmpFiles($frDest)
    );

    $rmPromoteFr = new \ReflectionMethod(FileRestorer::class, 'promoteStagedFile');
    $rmPromoteFr->setAccessible(true);

    $faultSrc = $frStage . '/fault_target.txt';
    $faultDst = $frDest . '/fault_target.txt';
    file_put_contents($faultSrc, 'STAGED_SOURCE_PAYLOAD_123456');
    file_put_contents($faultDst, 'ORIGINAL_LIVE_PRESERVED');

    // P02.25: Temporary copy failure leaves original live file untouched and cleans temp
    $errTmpFail = null;
    $okTmpFail = $rmPromoteFr->invokeArgs(null, [$faultSrc, $faultDst, &$errTmpFail, static function ($s, $t) {
        return false;
    }]);
    $assert(
        'P02.25_fr_temp_copy_failure_preserves_live_and_staging',
        $okTmpFail === false
        && !empty($errTmpFail)
        && file_get_contents($faultDst) === 'ORIGINAL_LIVE_PRESERVED'
        && file_get_contents($faultSrc) === 'STAGED_SOURCE_PAYLOAD_123456'
        && $noTmpFiles($frDest)
    );

    // P02.26: Short write / partial write leaves original live file untouched and cleans temp
    $errShort = null;
    $okShort = $rmPromoteFr->invokeArgs(null, [$faultSrc, $faultDst, &$errShort, static function ($s, $t) {
        file_put_contents($t, 'SHORT');
        return true;
    }]);
    $assert(
        'P02.26_fr_short_write_rejected_preserves_live_and_cleans_temp',
        $okShort === false
        && !empty($errShort)
        && file_get_contents($faultDst) === 'ORIGINAL_LIVE_PRESERVED'
        && file_get_contents($faultSrc) === 'STAGED_SOURCE_PAYLOAD_123456'
        && $noTmpFiles($frDest)
    );

    // P02.27: Size-matching SHA-256 checksum mismatch leaves original live file untouched
    $errHash = null;
    $okHash = $rmPromoteFr->invokeArgs(null, [$faultSrc, $faultDst, &$errHash, static function ($s, $t) {
        // Exact same 28-byte length as STAGED_SOURCE_PAYLOAD_123456, different content
        file_put_contents($t, 'STAGED_SOURCE_PAYLOAD_999999');
        return true;
    }]);
    $assert(
        'P02.27_fr_checksum_mismatch_rejected_preserves_live_and_cleans_temp',
        $okHash === false
        && !empty($errHash)
        && file_get_contents($faultDst) === 'ORIGINAL_LIVE_PRESERVED'
        && file_get_contents($faultSrc) === 'STAGED_SOURCE_PAYLOAD_123456'
        && $noTmpFiles($frDest)
    );

    // P02.28: Destination replacement failure (non-replaceable directory at target) + partial_files + safe retry
    @unlink($faultDst);
    @mkdir($faultDst, 0755, true);
    file_put_contents($faultDst . '/keep.txt', 'EXISTING_DIR_CONTENT');
    $frCursor = [];
    $resBlocked = FileRestorer::syncStagedFilesSlice($frPromoJobId, ['new_file.txt', 'fault_target.txt'], $frCursor, $frDest, 10.0);
    $assert(
        'P02.28_fr_replacement_failure_preserves_live_and_reports_partial',
        $resBlocked['success'] === false
        && !empty($resBlocked['partial_files'])
        && !empty($resBlocked['error'])
        && is_dir($faultDst)
        && file_get_contents($faultDst . '/keep.txt') === 'EXISTING_DIR_CONTENT'
        && file_get_contents($faultSrc) === 'STAGED_SOURCE_PAYLOAD_123456'
        && $noTmpFiles($frDest)
    );

    // P02.29: Retry after resolving failure succeeds cleanly
    @unlink($faultDst . '/keep.txt');
    @rmdir($faultDst);
    $frCursor = [];
    $resRetry = FileRestorer::syncStagedFilesSlice($frPromoJobId, ['fault_target.txt'], $frCursor, $frDest, 10.0);
    $assert(
        'P02.29_fr_retry_after_failure_succeeds_and_cleans_temp',
        !empty($resRetry['success'])
        && file_get_contents($faultDst) === 'STAGED_SOURCE_PAYLOAD_123456'
        && $noTmpFiles($frDest)
    );

    FileRestorer::cleanupStaging($frPromoJobId);
} catch (\Throwable $e) {
    echo '[ERROR] Uncaught exception: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . PHP_EOL;
    $failed++;
} finally {
    if (!empty($markerTable)) {
        $wpdb->query("DROP TABLE IF EXISTS `{$markerTable}`");
    }
    foreach ($createdJobIds as $jid) {
        $wpdb->delete($wpdb->prefix . 'wbm_jobs', ['job_id' => $jid]);
    }
    foreach ($createdPkgIds as $pid) {
        PackageManager::deletePackage($pid);
    }
    $cleanupDir($tmpRoot);
}

echo "SUMMARY: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
