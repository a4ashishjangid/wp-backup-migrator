<?php
/**
 * WP Backup & Migrator - Dynamic wp-config.php Migration Regression Tests
 *
 * Run via: wp eval-file wp-content/plugins/wp-backup-migrator/tests/test-v002-wpconfig.php
 */

namespace WBM\Tests;

use WBM\Migration\MigrationVerifier;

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

$tmpDir = sys_get_temp_dir() . '/wbm_wpconfig_test_' . bin2hex(random_bytes(4));
mkdir($tmpDir, 0755, true);

try {
    $tplPath = dirname(__DIR__) . '/includes/Installer/templates/standalone-installer.template.php';
    $tplSrc  = file_get_contents($tplPath);
    $tplLib  = preg_replace('/\$installer\s*=\s*new\s+WbmStandaloneInstaller\(\$embeddedConfig\);\s*\$installer->run\(\);\s*$/', '', $tplSrc);
    $tplLib  = str_replace('__WBM_CONFIG_PLACEHOLDER__', base64_encode(json_encode(['package_name' => 'wpconfig_test', 'token_hash' => '', 'password_hash' => ''])), $tplLib);

    $harnessFile = $tmpDir . '/wpconfig_harness.php';
    file_put_contents($harnessFile, $tplLib . "\n" . <<<'PHP'
        $inst = new WbmStandaloneInstaller($embeddedConfig);
        $rmTransform = new ReflectionMethod($inst, 'transformWpConfigContents');
        $rmTransform->setAccessible(true);
        $rmVerify = new ReflectionMethod($inst, 'verifyWpConfigValues');
        $rmVerify->setAccessible(true);

        $results = [];

        // 1. Standard literal DB definitions
        $litCfg = "<?php\ndefine( 'DB_NAME', 'old_db' );\ndefine( 'DB_USER', 'old_user' );\ndefine( 'DB_PASSWORD', 'old_pass' );\ndefine( 'DB_HOST', 'old_host' );\ndefine( 'DB_CHARSET', 'utf8' );\ndefine( 'DB_COLLATE', '' );\n\$table_prefix = 'old_';\n";
        $req1 = ['DB_NAME' => 'new_db', 'DB_USER' => 'new_user', 'DB_PASSWORD' => 'new_pass', 'DB_HOST' => 'localhost'];
        $out1 = $rmTransform->invokeArgs($inst, [$litCfg, $req1, 'wp_', ['DB_CHARSET' => 'utf8mb4', 'DB_COLLATE' => ''], false]);
        $rmVerify->invokeArgs($inst, [$out1, $req1, 'wp_']);
        $results['t01'] = (strpos($out1, "'old_db'") === false && strpos($out1, "'new_db'") !== false);
        // 1b. DB_CHARSET / DB_COLLATE are actually rewritten in place (behavioural coverage backing phase2 P03_27)
        $out1b = $rmTransform->invokeArgs($inst, [$litCfg, $req1, 'wp_', ['DB_CHARSET' => 'utf8mb4', 'DB_COLLATE' => 'utf8mb4_unicode_ci'], true]);
        $results['t01b'] = (strpos($out1b, "define( 'DB_CHARSET', 'utf8mb4' );") !== false
            && strpos($out1b, "define( 'DB_COLLATE', 'utf8mb4_unicode_ci' );") !== false
            && strpos($out1b, "'utf8'") === false && substr_count($out1b, "'DB_CHARSET'") === 1 && substr_count($out1b, "'DB_COLLATE'") === 1);
        // 1c. Missing DB_COLLATE is inserted when a charset/collation override is requested
        $noColl = str_replace("define( 'DB_COLLATE', '' );\n", '', $litCfg);
        $out1c = $rmTransform->invokeArgs($inst, [$noColl, $req1, 'wp_', ['DB_CHARSET' => 'utf8mb4', 'DB_COLLATE' => 'utf8mb4_unicode_ci'], true]);
        $results['t01c'] = (substr_count($out1c, "'DB_COLLATE'") === 1 && strpos($out1c, "'utf8mb4_unicode_ci'") !== false);

        // 2. Docker getenv_docker() with source env vars set to different values
        putenv('WORDPRESS_DB_NAME=docker_src_db');
        putenv('WORDPRESS_DB_USER=docker_src_user');
        putenv('WORDPRESS_DB_PASSWORD=docker_src_secret');
        putenv('WORDPRESS_DB_HOST=db');
        putenv('WORDPRESS_TABLE_PREFIX=dk_');
        $dockerCfg = <<<'CFG'
<?php
if (!function_exists('getenv_docker')) {
    function getenv_docker($env, $default) {
        if (($val = getenv($env)) !== false) { return $val; }
        return $default;
    }
}
define( 'WP_CACHE', true );
define( 'DB_NAME', getenv_docker('WORDPRESS_DB_NAME', 'wordpress') );
define( 'DB_USER', getenv_docker('WORDPRESS_DB_USER', 'example username') );
define( 'DB_PASSWORD', getenv_docker('WORDPRESS_DB_PASSWORD', 'example password') );
define( 'DB_HOST', getenv_docker('WORDPRESS_DB_HOST', 'mysql') );
define( 'DB_CHARSET', getenv_docker('WORDPRESS_DB_CHARSET', 'utf8mb4') );
define( 'DB_COLLATE', getenv_docker('WORDPRESS_DB_COLLATE', '') );
define( 'AUTH_KEY', 'keep-salt-auth-123' );
define( 'CUSTOM_SITE_FLAG', 'preserve-me' );
$table_prefix = getenv_docker('WORDPRESS_TABLE_PREFIX', 'wp_');
if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strpos($_SERVER['HTTP_X_FORWARDED_PROTO'], 'https') !== false) {
    $_SERVER['HTTPS'] = 'on';
}
/* That's all, stop editing! Happy publishing. */
CFG;
        $req2 = ['DB_NAME' => 'dest_live_db', 'DB_USER' => 'dest_live_usr', 'DB_PASSWORD' => 'dest_live_pwd', 'DB_HOST' => '127.0.0.1'];
        $out2 = $rmTransform->invokeArgs($inst, [$dockerCfg, $req2, 'wp_', ['DB_CHARSET' => 'utf8mb4', 'DB_COLLATE' => ''], false]);
        $rmVerify->invokeArgs($inst, [$out2, $req2, 'wp_']);
        $tmpEval2 = sys_get_temp_dir() . '/wbm_eval2_' . bin2hex(random_bytes(3)) . '.php';
        $tmpRunner2 = sys_get_temp_dir() . '/wbm_run2_' . bin2hex(random_bytes(3)) . '.php';
        file_put_contents($tmpEval2, $out2);
        file_put_contents($tmpRunner2, '<?php include ' . var_export($tmpEval2, true) . '; echo json_encode([DB_NAME,DB_USER,DB_PASSWORD,DB_HOST,DB_CHARSET,DB_COLLATE,AUTH_KEY,CUSTOM_SITE_FLAG,$table_prefix,$_SERVER["HTTPS"]??""]);');
        $resolved2 = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmpRunner2));
        @unlink($tmpEval2);
        @unlink($tmpRunner2);
        $results['t02'] = (strpos($out2, "getenv_docker('WORDPRESS_DB_NAME'") === false && strpos($resolved2, '"dest_live_db"') !== false && strpos($resolved2, '"docker_src_db"') === false);
        $results['t08'] = (strpos($out2, "'keep-salt-auth-123'") !== false && strpos($out2, "'preserve-me'") !== false);
        $results['t09'] = (strpos($out2, "HTTP_X_FORWARDED_PROTO") !== false && strpos($out2, "\$_SERVER['HTTPS'] = 'on'") !== false);

        // 3. getenv() expressions
        $getenvCfg = "<?php\ndefine('DB_NAME', getenv('APP_DB'));\ndefine('DB_USER', getenv('APP_USER'));\ndefine('DB_PASSWORD', getenv('APP_PASS'));\ndefine('DB_HOST', getenv('APP_HOST'));\n\$table_prefix = 'wp_';\n";
        $out3 = $rmTransform->invokeArgs($inst, [$getenvCfg, $req1, 'wp_', [], false]);
        $rmVerify->invokeArgs($inst, [$out3, $req1, 'wp_']);
        $results['t03'] = (strpos($out3, "getenv('APP_DB')") === false && strpos($out3, "'new_db'") !== false);

        // 4. $_ENV and $_SERVER expressions
        $superCfg = "<?php\ndefine('DB_NAME', \$_ENV['DB_N'] ?? 'x');\ndefine('DB_USER', \$_SERVER['DB_U']);\ndefine('DB_PASSWORD', \$_ENV['DB_P']);\ndefine('DB_HOST', \$_SERVER['DB_H']);\n\$table_prefix = 'wp_';\n";
        $out4 = $rmTransform->invokeArgs($inst, [$superCfg, $req1, 'wp_', [], false]);
        $rmVerify->invokeArgs($inst, [$out4, $req1, 'wp_']);
        $results['t04'] = (strpos($out4, '$_ENV') === false && strpos($out4, '$_SERVER') === false);

        // 5. Multiline and whitespace variations
        $multiCfg = "<?php\ndefine(\n  'DB_NAME' ,\n  getenv_docker(\n    'WORDPRESS_DB_NAME',\n    'wordpress'\n  )\n);\ndefine( 'DB_USER' , 'u' );\ndefine( 'DB_PASSWORD' , 'p' );\ndefine( 'DB_HOST' , 'h' );\n\$table_prefix\n  =\n  'wp_';\n";
        $out5 = $rmTransform->invokeArgs($inst, [$multiCfg, $req1, 'custom_', [], false]);
        $rmVerify->invokeArgs($inst, [$out5, $req1, 'custom_']);
        $results['t05'] = (strpos($out5, "'new_db'") !== false && strpos($out5, "'custom_'") !== false);

        // 6. $table_prefix dynamic assignment
        $out6 = $rmTransform->invokeArgs($inst, [$dockerCfg, $req2, 'prod_', [], false]);
        $rmVerify->invokeArgs($inst, [$out6, $req2, 'prod_']);
        $results['t06'] = (strpos($out6, '$table_prefix = \'prod_\';') !== false && strpos($out6, 'WORDPRESS_TABLE_PREFIX') === false);

        // 7. Special chars in password: $, \, ', "
        $specialPass = 'P@ss$1\\2\'3"4$foo';
        $req7 = ['DB_NAME' => 'd7', 'DB_USER' => 'u7', 'DB_PASSWORD' => $specialPass, 'DB_HOST' => 'h7'];
        $out7 = $rmTransform->invokeArgs($inst, [$dockerCfg, $req7, 'wp_', [], false]);
        $rmVerify->invokeArgs($inst, [$out7, $req7, 'wp_']);
        $results['t07'] = (strpos($out7, var_export($specialPass, true)) !== false && strpos($out7, 'getenv_docker(\'WORDPRESS_DB_PASSWORD\'') === false);
        // Round-trip: the written literal must decode back to the exact destination password
        $rt = $rmVerify->invokeArgs($inst, [$out7, $req7, 'wp_']);
        $results['t07'] = $results['t07'] && ($rt === null);

        // 10. Recovery of already-corrupted WBM wp-config (getenv_docker + appended literal defines)
        $corruptedCfg = $dockerCfg
            . "\ndefine( 'DB_NAME', 'broken_wbm_dup' );\n"
            . "define( 'DB_USER', 'broken_usr' );\n"
            . "define( 'DB_PASSWORD', 'broken_pwd' );\n"
            . "define( 'DB_HOST', 'broken_host' );\n"
            . "\$table_prefix = 'broken_';\n";
        $out10 = $rmTransform->invokeArgs($inst, [$corruptedCfg, $req2, 'wp_', [], false]);
        $rmVerify->invokeArgs($inst, [$out10, $req2, 'wp_']);
        // First (effective) definition replaced; later literal duplicates are NOT deleted (provenance unknowable) but reported by key only
        $warn10 = (new ReflectionProperty($inst, 'wpConfigWarnings'));
        $warn10->setAccessible(true);
        $w10 = implode(' | ', $warn10->getValue($inst));
        $results['t10'] = (strpos($out10, "getenv_docker('WORDPRESS_DB_NAME'") === false
            && strpos($out10, 'broken_wbm_dup') !== false
            && strpos($w10, 'DB_NAME') !== false && strpos($w10, 'broken_wbm_dup') === false && strpos($w10, 'broken_pwd') === false);
        // 10b. A later NON-literal competing definition cannot be reasoned about -> fail closed
        $nonLitDup = $dockerCfg . "\ndefine( 'DB_NAME', getenv('OTHER') );\n";
        $nlErr = '';
        try { $rmTransform->invokeArgs($inst, [$nonLitDup, $req2, 'wp_', [], false]); } catch (\RuntimeException $e) { $nlErr = $e->getMessage(); }
        $results['t10b'] = (strpos($nlErr, 'DB_NAME') !== false);

        // 11. Conditional or ambiguous definitions fail closed
        $condCfg1 = "<?php\nif (true) { define('DB_NAME', 'a'); }\ndefine('DB_USER', 'u');\ndefine('DB_PASSWORD', 'p');\ndefine('DB_HOST', 'h');\n\$table_prefix = 'wp_';\n";
        $condCfg2 = "<?php\nif (true) define('DB_NAME', 'a');\ndefine('DB_USER', 'u');\ndefine('DB_PASSWORD', 'p');\ndefine('DB_HOST', 'h');\n\$table_prefix = 'wp_';\n";
        $ambigCfg = "<?php\ndefine('DB_NAME', getenv('A'));\ndefine('DB_NAME', getenv('B'));\ndefine('DB_USER', 'u');\ndefine('DB_PASSWORD', 'p');\ndefine('DB_HOST', 'h');\n\$table_prefix = 'wp_';\n";
        $failCond1 = false; try { $rmTransform->invokeArgs($inst, [$condCfg1, $req1, 'wp_', [], false]); } catch (\RuntimeException $e) { $failCond1 = true; }
        $failCond2 = false; try { $rmTransform->invokeArgs($inst, [$condCfg2, $req1, 'wp_', [], false]); } catch (\RuntimeException $e) { $failCond2 = true; }
        $failAmbig = false; try { $rmTransform->invokeArgs($inst, [$ambigCfg, $req1, 'wp_', [], false]); } catch (\RuntimeException $e) { $failAmbig = true; }
        $results['t11'] = ($failCond1 && $failCond2 && $failAmbig);

        // 12. Missing required definition fails closed
        $missCfg = "<?php\ndefine('DB_NAME', 'a');\ndefine('DB_USER', 'u');\ndefine('DB_HOST', 'h');\n\$table_prefix = 'wp_';\n";
        $failMiss = false; try { $rmTransform->invokeArgs($inst, [$missCfg, $req1, 'wp_', [], false]); } catch (\RuntimeException $e) { $failMiss = true; }
        $results['t12'] = $failMiss;

        // 13 & 15. Verification rejects mismatch/duplicate and NEVER leaks secrets in error message
        $secretPwd = 'UltraSecret_$Pass!999';
        $badVerifyErr = '';
        try {
            $rmVerify->invokeArgs($inst, [$corruptedCfg, ['DB_NAME' => 'dest_live_db', 'DB_USER' => 'u', 'DB_PASSWORD' => $secretPwd, 'DB_HOST' => 'h'], 'wp_']);
        } catch (\RuntimeException $e) {
            $badVerifyErr = $e->getMessage();
        }
        $pwdVerifyErr = '';
        try {
            $rmVerify->invokeArgs($inst, [$out7, ['DB_NAME' => 'd7', 'DB_USER' => 'u7', 'DB_PASSWORD' => $secretPwd, 'DB_HOST' => 'h7'], 'wp_']);
        } catch (\RuntimeException $e) {
            $pwdVerifyErr = $e->getMessage();
        }
        $results['t13'] = ($badVerifyErr !== '' && $pwdVerifyErr !== '');
        $results['t15'] = (strpos($badVerifyErr, $secretPwd) === false && strpos($pwdVerifyErr, $secretPwd) === false && strpos($pwdVerifyErr, 'DB_PASSWORD') !== false);

        echo json_encode($results);
PHP
    );

    $out = [];
    $rc = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($harnessFile), $out, $rc);
    $res = json_decode(implode("\n", $out), true) ?: [];

    $assert('P07_01_standard_literal_db_definitions', $rc === 0 && !empty($res['t01']));
    $assert('P07_01b_charset_and_collation_rewritten_in_place', $rc === 0 && !empty($res['t01b']));
    $assert('P07_01c_missing_collation_inserted_on_override', $rc === 0 && !empty($res['t01c']));
    $assert('P07_02_docker_getenv_docker_ignores_source_env_vars', $rc === 0 && !empty($res['t02']));
    $assert('P07_03_getenv_expressions', $rc === 0 && !empty($res['t03']));
    $assert('P07_04_env_and_server_superglobal_expressions', $rc === 0 && !empty($res['t04']));
    $assert('P07_05_multiline_and_whitespace_variations', $rc === 0 && !empty($res['t05']));
    $assert('P07_06_table_prefix_dynamic_assignment', $rc === 0 && !empty($res['t06']));
    $assert('P07_07_password_special_chars_literal_preservation', $rc === 0 && !empty($res['t07']));
    $assert('P07_08_existing_salts_and_custom_constants_preserved', $rc === 0 && !empty($res['t08']));
    $assert('P07_09_reverse_proxy_https_config_preserved', $rc === 0 && !empty($res['t09']));
    $assert('P07_10_existing_wbm_duplicate_definitions_recovered', $rc === 0 && !empty($res['t10']));
    $assert('P07_10b_later_non_literal_competing_definition_fails_closed', $rc === 0 && !empty($res['t10b']));
    $assert('P07_11_conditional_and_ambiguous_definitions_fail_closed', $rc === 0 && !empty($res['t11']));
    $assert('P07_12_missing_required_definitions_fail_closed', $rc === 0 && !empty($res['t12']));
    $assert('P07_13_failed_verification_blocks_success', $rc === 0 && !empty($res['t13']));
    $assert('P07_15_no_secrets_in_error_messages', $rc === 0 && !empty($res['t15']));

    // 14. MigrationVerifier::checkWpConfigFile() detects duplicates & dynamic expressions without leaking secrets
    $mvDupDir = $tmpDir . '/mv_dup';
    $mvDynDir = $tmpDir . '/mv_dyn';
    $mvOkDir  = $tmpDir . '/mv_ok';
    $mvLitDupDir = $tmpDir . '/mv_litdup';
    mkdir($mvLitDupDir, 0755, true);
    file_put_contents($mvLitDupDir . '/wp-config.php', "<?php\ndefine('DB_NAME', 'a');\ndefine('DB_USER', 'u');\ndefine('DB_PASSWORD', 'p');\ndefine('DB_HOST', 'h');\ndefine('DB_NAME', 'b');\n");
    mkdir($mvDupDir, 0755, true);
    mkdir($mvDynDir, 0755, true);
    mkdir($mvOkDir, 0755, true);

    file_put_contents($mvDupDir . '/wp-config.php', "<?php\ndefine('DB_NAME', getenv_docker('WORDPRESS_DB_NAME', 'wp'));\ndefine('DB_USER', 'u');\ndefine('DB_PASSWORD', 'p');\ndefine('DB_HOST', 'h');\ndefine('DB_NAME', 'dup');\n");
    file_put_contents($mvDynDir . '/wp-config.php', "<?php\ndefine('DB_NAME', getenv_docker('WORDPRESS_DB_NAME', 'wp'));\ndefine('DB_USER', 'u');\ndefine('DB_PASSWORD', 'p');\ndefine('DB_HOST', 'h');\n");
    file_put_contents($mvOkDir . '/wp-config.php', "<?php\ndefine('DB_NAME', 'ok');\ndefine('DB_USER', 'u');\ndefine('DB_PASSWORD', 'p');\ndefine('DB_HOST', 'h');\n");

    $rmCheckWp = new \ReflectionMethod(MigrationVerifier::class, 'checkWpConfigFile');
    $rmCheckWp->setAccessible(true);

    $mvDupRes = $rmCheckWp->invoke(new MigrationVerifier(null, $mvDupDir));
    $mvDynRes = $rmCheckWp->invoke(new MigrationVerifier(null, $mvDynDir));
    $mvOkRes  = $rmCheckWp->invoke(new MigrationVerifier(null, $mvOkDir));
    $mvLitDupRes = $rmCheckWp->invoke(new MigrationVerifier(null, $mvLitDupDir));
    $assert(
        'P07_14b_verifier_reports_shadowed_literal_duplicate_as_warning_by_key',
        ($mvLitDupRes['status'] ?? '') === 'warning' && strpos((string) ($mvLitDupRes['message'] ?? ''), 'DB_NAME') !== false
        && strpos((string) ($mvLitDupRes['message'] ?? ''), "'a'") === false
    );

    $assert(
        'P07_14_migration_verifier_detects_duplicates_and_dynamic_wpconfig',
        ($mvDupRes['status'] ?? '') === 'fail' && strpos((string) ($mvDupRes['message'] ?? ''), 'DB_NAME') !== false
        && ($mvDynRes['status'] ?? '') === 'warning' && strpos((string) ($mvDynRes['message'] ?? ''), 'DB_NAME') !== false
        && ($mvOkRes['status'] ?? '') === 'pass'
    );
} catch (\Throwable $e) {
    echo '[ERROR] Uncaught exception: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . PHP_EOL;
    $failed++;
} finally {
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($tmpDir, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        if ($f->isDir()) { @rmdir($f->getPathname()); } else { @unlink($f->getPathname()); }
    }
    @rmdir($tmpDir);
}

echo "SUMMARY: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
