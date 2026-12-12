<?php
/**
 * WP Backup & Migrator - wp-config verification against a REAL (throwaway) destination database.
 *
 * Run ONLY inside an isolated test site via:
 *   wp eval-file wp-content/plugins/wp-backup-migrator/tests/test-v002-wpconfig-db.php
 *
 * Safety: refuses to run unless DB_NAME starts with "wbm_iso_" (dedicated throwaway database).
 * Never prints passwords. Uses only the isolated site's own database credentials.
 */

namespace WBM\Tests;

if (!defined('ABSPATH')) {
    exit(1);
}
if (strpos((string) DB_NAME, 'wbm_iso_') !== 0) {
    echo "[ABORT] Refusing to run: DB_NAME is not a dedicated wbm_iso_* throwaway database." . PHP_EOL;
    exit(2);
}

$passed = 0;
$failed = 0;
$assert = static function (string $name, bool $cond, string $detail = '') use (&$passed, &$failed): void {
    if ($cond) { $passed++; echo "[PASS] {$name}" . ($detail !== '' ? " - {$detail}" : '') . PHP_EOL; }
    else { $failed++; echo "[FAIL] {$name}" . ($detail !== '' ? " - {$detail}" : '') . PHP_EOL; }
};

$tmpDir = sys_get_temp_dir() . '/wbm_wpconfig_db_' . bin2hex(random_bytes(4));
mkdir($tmpDir, 0755, true);

try {
    $tplSrc = file_get_contents(dirname(__DIR__) . '/includes/Installer/templates/standalone-installer.template.php');
    $tplLib = preg_replace('/\$installer\s*=\s*new\s+WbmStandaloneInstaller\(\$embeddedConfig\);\s*\$installer->run\(\);\s*$/', '', $tplSrc);
    $tplLib = str_replace('__WBM_CONFIG_PLACEHOLDER__', base64_encode(json_encode(['package_name' => 'wpconfig_db_test', 'token_hash' => '', 'password_hash' => ''])), $tplLib);

    // Real destination creds come from the isolated site's own (throwaway) database
    $creds = ['host' => DB_HOST, 'user' => DB_USER, 'pass' => DB_PASSWORD, 'name' => DB_NAME, 'prefix' => $GLOBALS['table_prefix'], 'charset' => 'utf8mb4', 'collation' => ''];
    file_put_contents($tmpDir . '/creds.json', json_encode($creds));

    // Harness lives in its own temp dir, so WBM_TARGET_DIR (= __DIR__) is that dir: wp-config.php there is the "destination"
    $harness = $tmpDir . '/harness.php';
    file_put_contents($harness, $tplLib . "\n" . <<<'PHP'
        register_shutdown_function(function () { while (ob_get_level() > 0) { echo ob_get_clean(); } });
        $HD = dirname(realpath($_SERVER['argv'][0])); // NB: wp eval-file rewrites the magic dir constant textually
        $inst = new WbmStandaloneInstaller($embeddedConfig);
        $rm = new ReflectionMethod($inst, 'actionDeploySlice');
        $rm->setAccessible(true);
        $creds = json_decode(file_get_contents($HD . '/creds.json'), true);
        file_put_contents($HD . '/pkg.zip', 'x');

        $run = function (string $phase, array $c, ?string $config) use ($inst, $rm, $HD) {
            if ($config !== null) { file_put_contents($HD . '/wp-config.php', $config); }
            $_POST = ['phase' => $phase, 'package_file' => 'pkg.zip'];
            $_SESSION = ['wbm_deploy_state' => ['db_creds' => $c, 'dest_url' => 'http://iso.invalid', 'source_url' => '', 'source_path' => '']];
            ob_start();
            $rm->invoke($inst);
            $raw = ob_get_clean();
            $j = json_decode($raw, true);
            return is_array($j) ? $j : ['success' => false, 'error' => 'UNPARSEABLE'];
        };
        $q = function (string $s) { return var_export($s, true); };
        $lit = function (array $c) use ($q) {
            return "<?php\ndefine( 'DB_NAME', " . $q($c['name']) . " );\ndefine( 'DB_USER', " . $q($c['user']) . " );\ndefine( 'DB_PASSWORD', " . $q($c['pass']) . " );\ndefine( 'DB_HOST', " . $q($c['host']) . " );\n\$table_prefix = " . $q($c['prefix']) . ";\n";
        };

        // Source-site (Docker) env vars deliberately differ from destination creds
        putenv('WORDPRESS_DB_NAME=src_docker_db'); putenv('WORDPRESS_DB_USER=src_docker_user');
        putenv('WORDPRESS_DB_PASSWORD=src_docker_pass'); putenv('WORDPRESS_DB_HOST=src-db-host');
        $docker = "<?php\nfunction getenv_docker(\$e, \$d) { \$v = getenv(\$e); return \$v !== false ? \$v : \$d; }\n"
            . "define( 'DB_NAME', getenv_docker('WORDPRESS_DB_NAME', 'wordpress') );\n"
            . "define( 'DB_USER', getenv_docker('WORDPRESS_DB_USER', 'example username') );\n"
            . "define( 'DB_PASSWORD', getenv_docker('WORDPRESS_DB_PASSWORD', 'example password') );\n"
            . "define( 'DB_HOST', getenv_docker('WORDPRESS_DB_HOST', 'mysql') );\n"
            . "\$table_prefix = getenv_docker('WORDPRESS_TABLE_PREFIX', 'wp_');\n";

        $R = [];
        $secrets = [$creds['pass']];

        // A. Dynamic Docker config -> configure_wp rewrites it -> verify_migration really connects with destination creds
        $a1 = $run('configure_wp', $creds, $docker);
        $cfgAfter = file_get_contents($HD . '/wp-config.php');
        $R['a_configure_ok'] = !empty($a1['success']) && strpos($cfgAfter, 'getenv_docker(\'WORDPRESS_DB_NAME\'') === false && strpos($cfgAfter, 'src_docker') === false;
        $a2 = $run('verify_migration', $creds, null);
        $R['a_verify_ok'] = !empty($a2['success']) && ($a2['next_phase'] ?? '') === 'cleanup';
        $R['a_verify_detail'] = empty($a2['success']) ? substr((string) ($a2['error'] ?? ''), 0, 200) : '';

        // B. Wrong destination password -> verification fails (real connection attempt), no secret leak
        $bad = $creds; $bad['pass'] = 'definitely_wrong_pw_' . bin2hex(random_bytes(3));
        $b = $run('verify_migration', $bad, $lit($bad));
        $R['b_wrong_pw_fails'] = empty($b['success']) && stripos((string) ($b['error'] ?? ''), 'connection failed') !== false;
        $R['b_no_secret'] = strpos(json_encode($b), $bad['pass']) === false && strpos(json_encode($b), $creds['pass']) === false;

        // C. Config on disk does not match destination creds (DB connects fine) -> fails naming key only
        $mismatch = $creds; $mismatch['name'] = 'some_other_db';
        $c = $run('verify_migration', $creds, $lit($mismatch));
        $R['c_config_mismatch_fails'] = empty($c['success']) && strpos((string) ($c['error'] ?? ''), 'DB_NAME') !== false;
        $R['c_no_secret'] = strpos(json_encode($c), $creds['pass']) === false;

        // D. Remaining dynamic expression in config -> verification fails even though DB connection works
        $d = $run('verify_migration', $creds, $docker);
        $R['d_dynamic_config_fails'] = empty($d['success']);

        // E. Failed transformation (conditional definition) -> configure_wp reports failure, file untouched, no next_phase
        $cond = "<?php\nif ( getenv('X') ) { define( 'DB_NAME', 'a' ); } else { define( 'DB_NAME', 'b' ); }\n" . substr($lit($creds), 6);
        $e = $run('configure_wp', $creds, $cond);
        $R['e_transform_failure_not_success'] = empty($e['success']) && empty($e['next_phase']) && file_get_contents($HD . '/wp-config.php') === $cond;
        $R['e_no_secret'] = strpos(json_encode($e), $creds['pass']) === false;

        // F. DB host with explicit port: connects, config check compares the verbatim host string
        $hp = $creds; if (strpos($hp['host'], ':') === false) { $hp['host'] .= ':3306'; }
        $f = $run('verify_migration', $hp, $lit($hp));
        $R['f_host_port_config_compare_ok'] = !empty($f['success']) && strpos($hp['host'], ':') !== false;

        // G. Socket suffix: unreachable socket -> clean connection failure (not a config-mismatch error), no crash
        $sk = $creds; $sk['host'] = 'localhost:/nonexistent/wbm_iso.sock';
        $g = $run('verify_migration', $sk, $lit($sk));
        $R['g_socket_suffix_clean_failure'] = empty($g['success']) && stripos((string) ($g['error'] ?? ''), 'connection failed') !== false;

        // H. Later literal duplicate is preserved (not deleted), first definition replaced, verification passes with warning only
        $dup = $docker . "define( 'DB_NAME', 'user_authored_later_define' );\n";
        $h1 = $run('configure_wp', $creds, $dup);
        $cfgH = file_get_contents($HD . '/wp-config.php');
        $R['h_dup_preserved_first_replaced'] = !empty($h1['success']) && strpos($cfgH, 'user_authored_later_define') !== false && strpos($cfgH, 'getenv_docker(\'WORDPRESS_DB_NAME\'') === false;

        echo json_encode($R);
PHP
    );

    $out = []; $rc = 0;
    exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -d error_reporting=-1 ' . escapeshellarg($harness) . ' 2>&1', $out, $rc);
    $raw = implode("\n", $out);
    $res = json_decode(substr($raw, (int) strrpos($raw, '{')), true) ?: [];
    if (empty($res)) { echo "[HARNESS OUTPUT]" . PHP_EOL . str_replace(DB_PASSWORD, '***', $raw) . PHP_EOL; }

    $assert('P08_01_dynamic_docker_config_rewritten_by_configure_wp', !empty($res['a_configure_ok']));
    $assert('P08_02_verify_migration_connects_with_real_destination_credentials', !empty($res['a_verify_ok']), (string) ($res['a_verify_detail'] ?? ''));
    $assert('P08_03_wrong_destination_password_fails_verification', !empty($res['b_wrong_pw_fails']));
    $assert('P08_04_wrong_password_failure_leaks_no_secrets', !empty($res['b_no_secret']));
    $assert('P08_05_config_not_matching_destination_creds_fails_by_key_only', !empty($res['c_config_mismatch_fails']) && !empty($res['c_no_secret']));
    $assert('P08_06_remaining_dynamic_config_blocks_verification_success', !empty($res['d_dynamic_config_fails']));
    $assert('P08_07_failed_transformation_yields_failure_status_and_leaves_file_untouched', !empty($res['e_transform_failure_not_success']) && !empty($res['e_no_secret']));
    $assert('P08_08_db_host_with_port_compared_verbatim_against_config', !empty($res['f_host_port_config_compare_ok']));
    $assert('P08_09_socket_suffix_host_fails_cleanly_as_connection_error', !empty($res['g_socket_suffix_clean_failure']));
    $assert('P08_10_later_literal_duplicate_preserved_first_definition_replaced', !empty($res['h_dup_preserved_first_replaced']));
} catch (\Throwable $e) {
    echo '[ERROR] Uncaught exception: ' . str_replace(DB_PASSWORD, '***', $e->getMessage()) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . PHP_EOL;
    $failed++;
} finally {
    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmpDir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) { if ($f->isDir()) { @rmdir($f->getPathname()); } else { @unlink($f->getPathname()); } }
    @rmdir($tmpDir);
}

echo "SUMMARY: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
