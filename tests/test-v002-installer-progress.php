<?php
/**
 * WP Backup & Migrator - Standalone installer progress reporting regression tests.
 *
 * Covers the silent gap after file extraction: staged files are now copied into place in
 * resumable, time-budgeted slices that report real progress, persist it, and can be resumed.
 *
 * Needs no WordPress runtime. Run: php tests/test-v002-installer-progress.php
 * (also works through `wp eval-file`).
 */

$passed = 0;
$failed = 0;
$assert = static function (string $name, bool $cond, string $detail = '') use (&$passed, &$failed): void {
    if ($cond) { $passed++; echo "[PASS] {$name}" . ($detail !== '' ? " - {$detail}" : '') . PHP_EOL; }
    else { $failed++; echo "[FAIL] {$name}" . ($detail !== '' ? " - {$detail}" : '') . PHP_EOL; }
};

$tmpDir = sys_get_temp_dir() . '/wbm_progress_test_' . bin2hex(random_bytes(4));
mkdir($tmpDir, 0755, true);

try {
    $tplSrc = file_get_contents(dirname(__DIR__) . '/includes/Installer/templates/standalone-installer.template.php');
    $tplLib = preg_replace('/\$installer\s*=\s*new\s+WbmStandaloneInstaller\(\$embeddedConfig\);\s*\$installer->run\(\);\s*$/', '', $tplSrc);
    $tplLib = str_replace('__WBM_CONFIG_PLACEHOLDER__', base64_encode(json_encode(['package_name' => 'progress_test', 'token_hash' => '', 'password_hash' => '', 'state_secret' => bin2hex(random_bytes(16))])), $tplLib);

    $harness = $tmpDir . '/harness.php';
    // NB: no magic dir constants below - `wp eval-file` rewrites them textually.
    file_put_contents($harness, $tplLib . "\n" . <<<'PHP'
        $HD = dirname(realpath($_SERVER['argv'][0]));
        $inst = new WbmStandaloneInstaller($embeddedConfig);
        $call = function (string $m, array $args) use ($inst) {
            $rm = new ReflectionMethod($inst, $m); $rm->setAccessible(true);
            return $rm->invokeArgs($inst, $args);
        };
        $setBudget = function (float $s) use ($inst) {
            $rp = new ReflectionProperty($inst, 'promoteBudgetSeconds'); $rp->setAccessible(true); $rp->setValue($inst, $s);
        };
        $mkStage = function (string $name, int $n) use ($HD) {
            $stg = $HD . '/' . $name; $list = [];
            for ($i = 0; $i < $n; $i++) {
                $rel = 'wp-content/plugins/p' . ($i % 3) . '/f' . $i . '.php';
                @mkdir(dirname($stg . '/' . $rel), 0755, true);
                file_put_contents($stg . '/' . $rel, 'content-' . $i);
                $list[] = $rel;
            }
            return [$stg, $list];
        };
        $R = [];

        // A. promoteStagedFiles stays backward compatible (no budget): everything promoted in one call
        list($stgA, $listA) = $mkStage('stgA', 9);
        $stA = []; $nextA = -1;
        $cntA = $call('promoteStagedFiles', [$stgA, $listA, &$stA]);
        $R['a_all_promoted'] = ($cntA === 9);
        $okA = true; foreach ($listA as $i => $rel) { $okA = $okA && is_file($HD . '/' . $rel) && file_get_contents($HD . '/' . $rel) === 'content-' . $i; }
        $R['a_content_identical_and_staging_kept'] = $okA && is_file($stgA . '/' . $listA[0]);

        // B. A passed deadline processes at least one file, reports where it stopped, and resume loses/duplicates nothing
        list($stgB, $listB) = $mkStage('stgB', 7);
        $stB = []; $idx = 0; $slices = 0; $sum = 0; $monotonic = true; $prev = -1;
        while ($idx < 7 && $slices < 20) {
            $next = -1;
            $sum += $call('promoteStagedFiles', [$stgB, $listB, &$stB, $idx, microtime(true) - 1.0, &$next]);
            $monotonic = $monotonic && ($next > $idx) && ($next > $prev);
            $prev = $next; $idx = $next; $slices++;
        }
        $R['b_one_file_per_expired_slice'] = ($slices === 7 && $sum === 7 && $monotonic);

        // C. deployPromoteFiles: real, monotonic, truthful progress across slices; final response advances the phase
        $setBudget(0.0);
        list($stgC, $listC) = $mkStage('stgC', 6);
        $_SESSION = [];
        $state = ['db_creds' => ['host' => 'h', 'user' => 'u', 'pass' => 'SuperSecretPw_123', 'name' => 'd', 'prefix' => 'wp_'], 'files_extracted' => 6, 'staged_files_list' => $listC,
                  'promote' => ['index' => 0, 'promoted' => 0, 'started' => time() - 3]];
        $responses = []; $guard = 0;
        $first = true;
        do {
            ob_start();
            if ($first) { $call('deployPromoteFiles', [&$state, $stgC, $listC]); $first = false; }
            else { $call('deployPromoteFiles', [&$state, $stgC, null]); }
            $j = json_decode(ob_get_clean(), true);
            $responses[] = $j; $guard++;
        } while (!empty($j) && empty($j['done']) && $guard < 20);
        $inter = array_slice($responses, 0, -1); $final = end($responses);
        $procOk = true; $progOk = true; $msgOk = true; $p = 0; $pp = 74;
        foreach ($inter as $r) {
            $procOk = $procOk && ($r['processed'] ?? 0) > $p && ($r['total'] ?? 0) === 6 && ($r['next_phase'] ?? '') === 'extract_files' && empty($r['done']);
            $progOk = $progOk && ($r['progress'] ?? 0) >= $pp && $r['progress'] > 74 && $r['progress'] < 90;
            $msgOk = $msgOk && strpos($r['message'], 'Deploying files into the site directory') !== false
                && strpos($r['message'], $r['processed'] . ' of 6 files') !== false && stripos($r['message'], 'complete') !== 0;
            $p = $r['processed']; $pp = $r['progress'];
        }
        $R['c_intermediate_progress_real_and_monotonic'] = (count($inter) === 5 && $procOk && $progOk);
        $R['c_messages_name_actual_operation_and_counts'] = $msgOk;
        $R['c_final_advances_to_search_replace'] = !empty($final['done']) && ($final['next_phase'] ?? '') === 'search_replace' && ($final['progress'] ?? 0) === 90
            && ($state['files_promoted'] ?? -1) === 6 && !isset($state['promote']);
        $allC = true; foreach ($listC as $i => $rel) { $allC = $allC && is_file($HD . '/' . $rel); }
        $R['c_every_file_deployed_exactly_once'] = $allC;

        // D. Persisted activity survives a reload of the signed deploy state and is exposed (auth only) without credentials
        list($stgD, $listD) = $mkStage('.wbm_installer_staging/files', 4);
        $state2 = ['db_creds' => $state['db_creds'], 'staged_files_list' => $listD, 'promote' => ['index' => 0, 'promoted' => 0, 'started' => time()]];
        ob_start(); $call('deployPromoteFiles', [&$state2, $stgD, $listD]); ob_end_clean();
        $_SESSION = []; // force reading from the signed state file, as a refreshed/polling view would
        $act = $call('readDeployActivity', []);
        $R['d_activity_persisted'] = is_array($act) && ($act['processed'] ?? 0) === 1 && ($act['total'] ?? 0) === 4 && ($act['step'] ?? '') === 'promote_files' && empty($act['complete']);
        $R['d_activity_has_no_credentials'] = strpos(json_encode($act), 'SuperSecretPw_123') === false && !isset($act['db_creds']);
        $_SESSION = ['wbm_authenticated' => true, 'wbm_csrf_token' => 'x'];
        ob_start(); $call('actionStatus', []); $st = json_decode(ob_get_clean(), true);
        $R['d_status_endpoint_reports_activity_when_authenticated'] = is_array($st['deploy_activity'] ?? null) && ($st['deploy_activity']['processed'] ?? 0) === 1;
        // Installer protected by a token: an unauthenticated session must not see activity
        $instTok = new WbmStandaloneInstaller(array_merge($embeddedConfig, ['token_hash' => 'x']));
        $_SESSION = ['wbm_authenticated' => false];
        $rmSt = new ReflectionMethod($instTok, 'actionStatus'); $rmSt->setAccessible(true);
        ob_start(); $rmSt->invoke($instTok); $st2 = json_decode(ob_get_clean(), true);
        $R['d_status_endpoint_hides_activity_when_unauthenticated'] = array_key_exists('deploy_activity', $st2) && $st2['deploy_activity'] === null;

        // E. Resume: deployExtractFiles with promotion pending continues promoting and never touches/re-extracts the archive
        $_SESSION = [];
        ob_start(); $call('deployExtractFiles', [$HD . '/nonexistent-archive.wbma']); $je = json_decode(ob_get_clean(), true);
        $R['e_resume_continues_promotion_without_archive'] = !empty($je['success']) && ($je['step'] ?? '') === 'promote_files' && ($je['processed'] ?? 0) === 2;

        // F. Failure mid-promotion still throws (no silent success) and keeps staging
        list($stgF, $listF) = $mkStage('stgF', 3);
        unlink($stgF . '/' . $listF[1]);
        $stF = ['promote' => ['index' => 0, 'promoted' => 0, 'started' => time()]];
        $setBudget(60.0);
        $thrown = '';
        try { ob_start(); $call('deployPromoteFiles', [&$stF, $stgF, $listF]); } catch (\RuntimeException $e) { $thrown = $e->getMessage(); }
        while (ob_get_level() > 0) { ob_end_clean(); }
        $R['f_missing_staged_file_fails_closed'] = (strpos($thrown, 'Staged source missing') !== false) && !isset($stF['files_promoted']);

        // H. Resuming with a missing/changed persisted list must fail closed instead of reporting completion
        $stH = ['promote' => ['index' => 2, 'promoted' => 2, 'total' => 6, 'started' => time()], 'staged_files_list' => ['only/one.php']];
        $thrownH = '';
        try { ob_start(); $call('deployPromoteFiles', [&$stH, $HD . '/stgC', null]); } catch (\RuntimeException $e) { $thrownH = $e->getMessage(); }
        while (ob_get_level() > 0) { ob_end_clean(); }
        $R['h_changed_list_fails_closed'] = (strpos($thrownH, 'cannot safely resume') !== false) && !isset($stH['files_promoted']);

        // G. Slice budget default is bounded
        $inst2 = new WbmStandaloneInstaller($embeddedConfig);
        $rp = new ReflectionProperty($inst2, 'promoteBudgetSeconds'); $rp->setAccessible(true);
        $R['g_default_budget_bounded'] = ($rp->getValue($inst2) > 0 && $rp->getValue($inst2) <= 10);

        if (getenv('WBM_TEST_DEBUG')) { file_put_contents(getenv('WBM_TEST_DEBUG'), json_encode(['responses' => $responses, 'state_promo' => $state['promote'] ?? null, 'fp' => $state['files_promoted'] ?? null])); }
        echo json_encode($R);
PHP
    );

    $out = []; $rc = 0;
    exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 ' . escapeshellarg($harness) . ' 2>&1', $out, $rc);
    $raw = implode("\n", $out);
    $res = json_decode(substr($raw, (int) strrpos($raw, '{')), true) ?: [];
    if (empty($res)) { echo '[HARNESS OUTPUT] ' . $raw . PHP_EOL; }

    $names = [
        'a_all_promoted'                                          => 'P09_01_promote_without_budget_is_backward_compatible',
        'a_content_identical_and_staging_kept'                    => 'P09_02_promoted_files_identical_and_staging_preserved',
        'b_one_file_per_expired_slice'                            => 'P09_03_expired_budget_yields_after_one_file_and_resumes_losslessly',
        'c_intermediate_progress_real_and_monotonic'              => 'P09_04_intermediate_progress_is_real_monotonic_and_below_90',
        'c_messages_name_actual_operation_and_counts'             => 'P09_05_status_messages_name_the_running_operation_with_real_counts',
        'c_final_advances_to_search_replace'                      => 'P09_06_final_slice_advances_to_search_replace_at_90',
        'c_every_file_deployed_exactly_once'                      => 'P09_07_every_staged_file_deployed',
        'd_activity_persisted'                                    => 'P09_08_activity_persisted_in_signed_state_and_readable_after_reload',
        'd_activity_has_no_credentials'                           => 'P09_09_persisted_activity_contains_no_credentials',
        'd_status_endpoint_reports_activity_when_authenticated'   => 'P09_10_status_endpoint_exposes_activity_to_authenticated_view',
        'd_status_endpoint_hides_activity_when_unauthenticated'   => 'P09_11_status_endpoint_hides_activity_when_unauthenticated',
        'e_resume_continues_promotion_without_archive'            => 'P09_12_pending_promotion_resumes_without_reextracting',
        'f_missing_staged_file_fails_closed'                      => 'P09_13_missing_staged_file_still_fails_closed',
        'g_default_budget_bounded'                                => 'P09_14_default_slice_budget_is_bounded',
        'h_changed_list_fails_closed'                             => 'P09_16_missing_or_changed_file_list_blocks_false_completion',
    ];
    foreach ($names as $k => $label) {
        $assert($label, $rc === 0 && !empty($res[$k]));
    }

    // UI contract (static): activity line, per-phase labels, elapsed ticker, and last-update stamp exist in the page script
    $assert('P09_15_ui_has_activity_line_phase_labels_and_elapsed_ticker',
        strpos($tplSrc, 'id="deploy-activity"') !== false
        && strpos($tplSrc, 'phaseLabels') !== false
        && strpos($tplSrc, 'startActivity') !== false
        && strpos($tplSrc, 's elapsed)') !== false
        && strpos($tplSrc, 'cannot be measured') !== false
        && strpos($tplSrc, 'Last update') !== false);
} catch (\Throwable $e) {
    echo '[ERROR] ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . PHP_EOL;
    $failed++;
} finally {
    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmpDir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) { if ($f->isDir()) { @rmdir($f->getPathname()); } else { @unlink($f->getPathname()); } }
    @rmdir($tmpDir);
}

echo "SUMMARY: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
