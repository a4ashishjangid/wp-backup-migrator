<?php
/**
 * WP Backup & Migrator - v0.0.2 Phase 5 Tests (Search-Replace Integrity + P1 Fixes)
 *
 * Run via: wp eval-file wp-content/plugins/wp-backup-migrator/tests/test-v002-phase5.php
 */

namespace WBM\Tests;

use WBM\CLI\WbmCliCommand;
use WBM\Diagnostics\DiagnosticEngine;
use WBM\Migration\MigrationVerifier;
use WBM\Migration\SearchReplaceEngine;
use WBM\Migration\SerializationReplacer;

if (!defined('ABSPATH')) {
    exit(1);
}

global $wpdb;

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

$suffix = bin2hex(random_bytes(3));
$tblComp = $wpdb->prefix . 'wbm_p5_comp_' . $suffix;
$tblStrPk = $wpdb->prefix . 'wbm_p5_strpk_' . $suffix;
$tblNoPk = $wpdb->prefix . 'wbm_p5_nopk_' . $suffix;
$mvPrefix = $wpdb->prefix . 'p5mv_' . $suffix . '_';
$createdTables = [$tblComp, $tblStrPk, $tblNoPk, $mvPrefix . 'users', $mvPrefix . 'usermeta', $mvPrefix . 'options', $mvPrefix . 'posts', $mvPrefix . 'postmeta', $mvPrefix . 'comments', $mvPrefix . 'commentmeta', $mvPrefix . 'terms', $mvPrefix . 'term_taxonomy', $mvPrefix . 'term_relationships'];
$createdJobIds = [];

try {
    $pairs = SerializationReplacer::normalizePairs(['https://old-p5.example' => 'https://new-longer-p5.example']);

    // =========================================================================
    // 1. NESTED SERIALIZED ARRAYS, CHANGED LENGTHS & MULTIBYTE CONTENT
    // =========================================================================
    $nestedData = [
        'site'  => 'https://old-p5.example/über-日本語-🚀',
        'inner' => serialize(['cb' => 'https://old-p5.example/pfad', 'n' => 42, 'flag' => false]),
    ];
    $ser = serialize($nestedData);
    $repSer = SerializationReplacer::replace($ser, $pairs);
    $unser = @unserialize($repSer);
    $innerUnser = is_array($unser) ? @unserialize($unser['inner']) : false;
    $assert(
        'P05_01_nested_serialized_multibyte_and_length_recalc',
        is_array($unser)
        && $unser['site'] === 'https://new-longer-p5.example/über-日本語-🚀'
        && is_array($innerUnser)
        && $innerUnser['cb'] === 'https://new-longer-p5.example/pfad'
        && $innerUnser['n'] === 42
        && $innerUnser['flag'] === false
    );

    // =========================================================================
    // 2. MALFORMED SERIALIZED INPUT FAILS SAFELY (UNCHANGED)
    // =========================================================================
    $malformed = 'a:2:{s:3:"url";s:22:"https://old-p5.example";CORRUPT_TAIL}';
    $repMal = SerializationReplacer::replace($malformed, $pairs);
    $assert('P05_02_malformed_serialized_input_returned_unchanged', $repMal === $malformed);

    // =========================================================================
    // 3. COMPOSITE PRIMARY KEY SEARCH-REPLACE
    // =========================================================================
    $wpdb->query("CREATE TABLE `{$tblComp}` (
        `k1` INT NOT NULL,
        `k2` VARCHAR(16) NOT NULL,
        `val` TEXT NOT NULL,
        PRIMARY KEY (`k1`, `k2`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $wpdb->insert($tblComp, ['k1' => 1, 'k2' => 'a', 'val' => 'https://old-p5.example/1a']);
    $wpdb->insert($tblComp, ['k1' => 1, 'k2' => 'b', 'val' => 'https://old-p5.example/1b']);
    $wpdb->insert($tblComp, ['k1' => 2, 'k2' => 'a', 'val' => 'https://old-p5.example/2a']);

    $srEngine = new SearchReplaceEngine();
    $resComp = $srEngine->runSlice(
        ['https://old-p5.example' => 'https://new-longer-p5.example'],
        [
            'tables'           => [$tblComp],
            'table_index'      => 0,
            'last_pk'          => null,
            'offset'           => 0,
            'tables_processed' => 0,
            'rows_examined'    => 0,
            'rows_updated'     => 0,
            'cells_replaced'   => 0,
            'warnings'         => [],
        ],
        10.0
    );
    $compVals = $wpdb->get_col("SELECT `val` FROM `{$tblComp}` ORDER BY `k1` ASC, `k2` ASC");
    $assert(
        'P05_03_composite_pk_updates_all_rows_accurately',
        !empty($resComp['done'])
        && ($resComp['rows_updated'] ?? 0) === 3
        && $compVals === [
            'https://new-longer-p5.example/1a',
            'https://new-longer-p5.example/1b',
            'https://new-longer-p5.example/2a',
        ]
    );

    // =========================================================================
    // 4. STRING PRIMARY KEY SEARCH-REPLACE (INCLUDING NUMERIC-LOOKING '00123')
    // =========================================================================
    $wpdb->query("CREATE TABLE `{$tblStrPk}` (
        `sk` VARCHAR(32) NOT NULL PRIMARY KEY,
        `val` TEXT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $wpdb->insert($tblStrPk, ['sk' => '00123', 'val' => 'https://old-p5.example/s1']);
    $wpdb->insert($tblStrPk, ['sk' => '00456', 'val' => 'https://old-p5.example/s2']);
    $wpdb->insert($tblStrPk, ['sk' => 'alpha', 'val' => 'https://old-p5.example/s3']);

    $resStr = $srEngine->runSlice(
        ['https://old-p5.example' => 'https://new-longer-p5.example'],
        [
            'tables'           => [$tblStrPk],
            'table_index'      => 0,
            'last_pk'          => null,
            'offset'           => 0,
            'tables_processed' => 0,
            'rows_examined'    => 0,
            'rows_updated'     => 0,
            'cells_replaced'   => 0,
            'warnings'         => [],
        ],
        10.0
    );
    $strVals = $wpdb->get_col("SELECT `val` FROM `{$tblStrPk}` ORDER BY `sk` ASC");
    $assert(
        'P05_04_string_pk_updates_all_rows_without_int_cast_corruption',
        !empty($resStr['done'])
        && ($resStr['rows_updated'] ?? 0) === 3
        && $strVals === [
            'https://new-longer-p5.example/s1',
            'https://new-longer-p5.example/s2',
            'https://new-longer-p5.example/s3',
        ]
    );

    // =========================================================================
    // 5 & 6. PK-LESS TABLE SAFE UPDATE + DRY-RUN PREVIEW CONSISTENCY
    // =========================================================================
    $wpdb->query("CREATE TABLE `{$tblNoPk}` (
        `grp` VARCHAR(16) NOT NULL,
        `seq` INT NOT NULL,
        `val` TEXT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $wpdb->insert($tblNoPk, ['grp' => 'same', 'seq' => 1, 'val' => 'https://old-p5.example/n1']);
    $wpdb->insert($tblNoPk, ['grp' => 'same', 'seq' => 2, 'val' => 'https://old-p5.example/n2']);
    $wpdb->insert($tblNoPk, ['grp' => 'same', 'seq' => 3, 'val' => 'https://unrelated.example/n3']);

    $previewRes = $srEngine->preview(['https://old-p5.example' => 'https://new-longer-p5.example'], ['tables' => [$tblNoPk]]);
    $resNoPk = $srEngine->runSlice(
        ['https://old-p5.example' => 'https://new-longer-p5.example'],
        [
            'tables'           => [$tblNoPk],
            'table_index'      => 0,
            'last_pk'          => null,
            'offset'           => 0,
            'tables_processed' => 0,
            'rows_examined'    => 0,
            'rows_updated'     => 0,
            'cells_replaced'   => 0,
            'warnings'         => [],
        ],
        10.0
    );
    $noPkVals = $wpdb->get_col("SELECT `val` FROM `{$tblNoPk}` ORDER BY `seq` ASC");
    $assert(
        'P05_05_06_pkless_full_row_update_and_preview_consistency',
        ($previewRes['total_matches'] ?? -1) === 2
        && ($resNoPk['rows_updated'] ?? -1) === 2
        && !empty($resNoPk['warnings'])
        && $noPkVals === [
            'https://new-longer-p5.example/n1',
            'https://new-longer-p5.example/n2',
            'https://unrelated.example/n3',
        ]
    );

    // =========================================================================
    // 7. DIAGNOSTIC ENGINE REAL BACKUP FAILURE DETECTION (type='full')
    // =========================================================================
    $diagFailJob = \WBM\Jobs\JobManager::createJob('P5 Diag Fail', 'full', [], 1);
    $createdJobIds[] = $diagFailJob;
    \WBM\Jobs\JobManager::updateJob($diagFailJob, [
        'status'        => 'failed',
        'stage'         => 'archive_build',
        'error_code'    => 'p5_diag_test',
        'error_message' => 'Simulated full backup failure',
    ]);
    $bHealth = DiagnosticEngine::checkBackupHealth();
    $assert(
        'P05_07_diagnostic_engine_detects_real_type_full_failed_backup',
        ($bHealth['backup_failures']['status'] ?? '') === 'warning'
        && strpos((string) ($bHealth['backup_failures']['remediation'] ?? ''), $diagFailJob) !== false
    );

    // =========================================================================
    // 8. WBM CLI COMMAND PHP 8 STRING JOB_ID FIX
    // =========================================================================
    if (class_exists('WP_CLI')) {
        $cliJobName = 'P5 CLI Test ' . $suffix;
        WbmCliCommand::backupCreate([], ['type' => 'db', 'name' => $cliJobName, 'wait' => false]);
        $cliRaw = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$wpdb->prefix}wbm_jobs WHERE name = %s ORDER BY created_at DESC LIMIT 1", $cliJobName),
            ARRAY_A
        );
        if (!empty($cliRaw['job_id'])) {
            $createdJobIds[] = $cliRaw['job_id'];
        }
        $assert(
            'P05_08_cli_backup_create_php8_jobid_and_db_type',
            is_array($cliRaw) && !empty($cliRaw['job_id']) && ($cliRaw['type'] ?? '') === 'database'
        );
    }

    // =========================================================================
    // 9. MIGRATION VERIFIER USERMETA ADMIN CAPABILITY CHECK
    // =========================================================================
    $mvVerifierReal = new MigrationVerifier(null, ABSPATH);
    $mvReportReal = $mvVerifierReal->verify([
        'dest_url'     => site_url(),
        'dest_path'    => ABSPATH,
        'table_prefix' => $wpdb->prefix,
    ]);
    $realAdminChk = null;
    foreach ($mvReportReal['checks'] as $chk) {
        if (($chk['id'] ?? '') === 'admin_user') {
            $realAdminChk = $chk;
            break;
        }
    }

    // Create isolated prefix tables where users=1 (subscriber only, NO administrator in usermeta)
    foreach (['options', 'posts', 'postmeta', 'comments', 'commentmeta', 'terms', 'term_taxonomy', 'term_relationships'] as $baseT) {
        $wpdb->query("CREATE TABLE `{$mvPrefix}{$baseT}` (`id` INT PRIMARY KEY)");
    }
    $wpdb->query("CREATE TABLE `{$mvPrefix}users` (`ID` BIGINT UNSIGNED PRIMARY KEY, `user_login` VARCHAR(60))");
    $wpdb->query("CREATE TABLE `{$mvPrefix}usermeta` (`umeta_id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, `user_id` BIGINT UNSIGNED, `meta_key` VARCHAR(255), `meta_value` LONGTEXT)");
    $wpdb->insert($mvPrefix . 'users', ['ID' => 1, 'user_login' => 'sub_only']);
    $wpdb->insert($mvPrefix . 'usermeta', ['user_id' => 1, 'meta_key' => $mvPrefix . 'capabilities', 'meta_value' => serialize(['subscriber' => true])]);

    $mvNoAdmin = new MigrationVerifier(null, ABSPATH);
    $mvReportNoAdmin = $mvNoAdmin->verify([
        'dest_url'     => site_url(),
        'dest_path'    => ABSPATH,
        'table_prefix' => $mvPrefix,
    ]);
    $noAdminChk = null;
    foreach ($mvReportNoAdmin['checks'] as $chk) {
        if (($chk['id'] ?? '') === 'admin_user') {
            $noAdminChk = $chk;
            break;
        }
    }

    $assert(
        'P05_09_migration_verifier_checks_usermeta_admin_capabilities',
        ($realAdminChk['status'] ?? '') === 'pass'
        && ($noAdminChk['status'] ?? '') === 'warning'
        && stripos((string) ($noAdminChk['message'] ?? ''), 'zero administrator capabilities') !== false
    );

    // =========================================================================
    // 10. PK-LESS IDENTICAL DUPLICATES, NULLS & EXACT-ONCE WARNING
    // =========================================================================
    $tblNoPkDup = $wpdb->prefix . 'wbm_p5_nopk_dup_' . $suffix;
    $createdTables[] = $tblNoPkDup;
    $wpdb->query("CREATE TABLE `{$tblNoPkDup}` (
        `val` TEXT NULL,
        `note` INT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $wpdb->query("INSERT INTO `{$tblNoPkDup}` (`val`, `note`) VALUES
        ('https://old-p5.example/dup', NULL),
        ('https://old-p5.example/dup', NULL),
        ('https://old-p5.example/dup', 2),
        (NULL, 3)");

    $resDup = $srEngine->runSlice(
        ['https://old-p5.example' => 'https://new-longer-p5.example'],
        [
            'tables'           => [$tblNoPkDup],
            'table_index'      => 0,
            'last_pk'          => null,
            'offset'           => 0,
            'tables_processed' => 0,
            'rows_examined'    => 0,
            'rows_updated'     => 0,
            'cells_replaced'   => 0,
            'warnings'         => [],
        ],
        10.0
    );
    $dupNullCount = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$tblNoPkDup}` WHERE `val` = 'https://new-longer-p5.example/dup' AND `note` IS NULL");
    $dupTwoCount  = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$tblNoPkDup}` WHERE `val` = 'https://new-longer-p5.example/dup' AND `note` = 2");
    $nullRowCount = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$tblNoPkDup}` WHERE `val` IS NULL AND `note` = 3");
    $dupWarnText  = implode(' ', $resDup['warnings'] ?? []);
    $assert(
        'P05_10_pkless_identical_duplicates_nulls_and_warning',
        !empty($resDup['done'])
        && ($resDup['rows_updated'] ?? 0) === 3
        && $dupNullCount === 2
        && $dupTwoCount === 1
        && $nullRowCount === 1
        && stripos($dupWarnText, 'exact-once processing cannot be guaranteed') !== false
    );

    // =========================================================================
    // 11. PK-LESS SLICE BOUNDARY WITH NON-TEXT SORT STABILITY
    // =========================================================================
    $tblNoPkSlice = $wpdb->prefix . 'wbm_p5_nopk_slice_' . $suffix;
    $createdTables[] = $tblNoPkSlice;
    $wpdb->query("CREATE TABLE `{$tblNoPkSlice}` (
        `val` TEXT NOT NULL,
        `seq` INT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $sliceValues = [];
    for ($i = 1; $i <= 260; $i++) {
        $sliceValues[] = $wpdb->prepare('(%s, %d)', 'https://old-p5.example/item-' . $i, $i);
    }
    $wpdb->query("INSERT INTO `{$tblNoPkSlice}` (`val`, `seq`) VALUES " . implode(', ', $sliceValues));

    $sliceState = [
        'tables'           => [$tblNoPkSlice],
        'table_index'      => 0,
        'last_pk'          => null,
        'offset'           => 0,
        'tables_processed' => 0,
        'rows_examined'    => 0,
        'rows_updated'     => 0,
        'cells_replaced'   => 0,
        'warnings'         => [],
    ];
    $guard = 0;
    do {
        $sliceState = $srEngine->runSlice(
            ['https://old-p5.example' => 'https://zzz-longer-p5.example'],
            $sliceState,
            10.0
        );
        $guard++;
    } while (empty($sliceState['done']) && $guard < 10);

    $remainingOld = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$tblNoPkSlice}` WHERE `val` LIKE 'https://old-p5.example/%'");
    $updatedNew   = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$tblNoPkSlice}` WHERE `val` LIKE 'https://zzz-longer-p5.example/%'");
    $assert(
        'P05_11_pkless_slice_boundary_with_non_text_sort_stability',
        !empty($sliceState['done'])
        && ($sliceState['rows_updated'] ?? 0) === 260
        && $remainingOld === 0
        && $updatedNew === 260
    );

    // =========================================================================
    // 12. SERIALIZED CUSTOM OBJECT, NESTED PROPS, MULTIBYTE, MALFORMED & NO-MATCH
    // =========================================================================
    $innerObjSer = serialize(['link' => 'https://old-p5.example/nested']);
    $mbUrl       = 'https://old-p5.example/über-日本語';
    $customObjSer = 'O:11:"P5CustomObj":3:{'
        . 's:3:"url";s:' . strlen($mbUrl) . ':"' . $mbUrl . '";'
        . 's:6:"nested";s:' . strlen($innerObjSer) . ':"' . $innerObjSer . '";'
        . 's:2:"ok";b:1;'
        . '}';
    $repCustomObj = SerializationReplacer::replace($customObjSer, $pairs);
    $unserCustom  = @unserialize($repCustomObj, ['allowed_classes' => true]);
    $customProps  = is_object($unserCustom) ? (array) $unserCustom : [];
    $nestedDecoded = isset($customProps['nested']) ? @unserialize((string) $customProps['nested']) : false;

    $malformedSer = 'O:11:"P5CustomObj":3:{s:3:"url";s:99:"https://old-p5.example/broken";CORRUPT_TAIL}';
    $noMatchSer   = serialize(['url' => 'https://other.example/keep', 'n' => 7]);

    $assert(
        'P05_12_serialized_custom_object_nested_props_multibyte_and_nomatch',
        $unserCustom instanceof \__PHP_Incomplete_Class
        && ($customProps['url'] ?? '') === 'https://new-longer-p5.example/über-日本語'
        && is_array($nestedDecoded)
        && ($nestedDecoded['link'] ?? '') === 'https://new-longer-p5.example/nested'
        && ($customProps['ok'] ?? null) === true
        && SerializationReplacer::replace($malformedSer, $pairs) === $malformedSer
        && SerializationReplacer::replace($noMatchSer, $pairs) === $noMatchSer
    );

    // =========================================================================
    // 13. MIGRATION VERIFIER MULTIPLE USERMETA ROWS & MISSING USERMETA TABLE
    // =========================================================================
    $wpdb->insert($mvPrefix . 'usermeta', ['user_id' => 1, 'meta_key' => 'nickname', 'meta_value' => 'admin_nick']);
    $wpdb->update(
        $mvPrefix . 'usermeta',
        ['meta_value' => serialize(['administrator' => true])],
        ['user_id' => 1, 'meta_key' => $mvPrefix . 'capabilities']
    );
    $mvMultiMeta = new MigrationVerifier(null, ABSPATH);
    $mvReportMulti = $mvMultiMeta->verify([
        'dest_url'     => site_url(),
        'dest_path'    => ABSPATH,
        'table_prefix' => $mvPrefix,
    ]);
    $multiAdminChk = null;
    foreach ($mvReportMulti['checks'] as $chk) {
        if (($chk['id'] ?? '') === 'admin_user') {
            $multiAdminChk = $chk;
            break;
        }
    }

    $wpdb->query("DROP TABLE IF EXISTS `{$mvPrefix}usermeta`");
    $mvMissingMeta = new MigrationVerifier(null, ABSPATH);
    $mvReportMissing = $mvMissingMeta->verify([
        'dest_url'     => site_url(),
        'dest_path'    => ABSPATH,
        'table_prefix' => $mvPrefix,
    ]);
    $missingAdminChk = null;
    foreach ($mvReportMissing['checks'] as $chk) {
        if (($chk['id'] ?? '') === 'admin_user') {
            $missingAdminChk = $chk;
            break;
        }
    }

    $assert(
        'P05_13_migration_verifier_multiple_usermeta_and_missing_usermeta',
        ($multiAdminChk['status'] ?? '') === 'pass'
        && stripos((string) ($multiAdminChk['message'] ?? ''), 'Found 1 administrator account(s)') !== false
        && ($missingAdminChk['status'] ?? '') === 'fail'
        && stripos((string) ($missingAdminChk['message'] ?? ''), 'missing') !== false
    );

    // =========================================================================
    // 14. PK-LESS WARNING PROPAGATION ACROSS MULTIPLE SLICES & REST ENDPOINT
    // =========================================================================
    $prevUserId = get_current_user_id();
    $adminUsers = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
    $adminId    = !empty($adminUsers) ? (int) $adminUsers[0] : 1;
    wp_set_current_user($adminId);

    // Slice 1: hits 250-row chunk boundary on $tblNoPkSlice (260 rows), followed by $tblStrPk (has PK)
    $propReq1 = new \WP_REST_Request('POST', '/wp-backup-migrator/v1/migration/replace');
    $propReq1->set_header('Content-Type', 'application/json');
    $propReq1->set_body(wp_json_encode([
        'source_url'      => 'https://zzz-longer-p5.example',
        'destination_url' => 'https://final-p5.example',
        'state'      => [
            'tables'           => [$tblNoPkSlice, $tblStrPk],
            'table_index'      => 0,
            'last_pk'          => null,
            'offset'           => 0,
            'tables_processed' => 0,
            'rows_examined'    => 0,
            'rows_updated'     => 0,
            'cells_replaced'   => 0,
            'warnings'         => [],
        ],
        'budget_seconds'  => 0.005,
    ]));
    $propResp1 = rest_do_request($propReq1);
    $propData1 = $propResp1->get_data();

    // Slice 2+: continue passing returned state until done=true (including PK table $tblStrPk)
    $currentState = $propData1['state'] ?? [];
    $propDataLast = $propData1;
    $sliceCalls   = 1;
    while (empty($propDataLast['done']) && $sliceCalls < 10) {
        $propReqNext = new \WP_REST_Request('POST', '/wp-backup-migrator/v1/migration/replace');
        $propReqNext->set_header('Content-Type', 'application/json');
        $propReqNext->set_body(wp_json_encode([
            'source_url'      => 'https://zzz-longer-p5.example',
            'destination_url' => 'https://final-p5.example',
            'state'          => $currentState,
            'budget_seconds' => 10.0,
        ]));
        $propRespNext = rest_do_request($propReqNext);
        $propDataLast = $propRespNext->get_data();
        $currentState = $propDataLast['state'] ?? [];
        $sliceCalls++;
    }
    wp_set_current_user($prevUserId);

    $expectedWarn = "Table `{$tblNoPkSlice}` has no primary or non-null unique key; exact-once processing cannot be guaranteed across slice boundaries if duplicate rows exist or sorted text columns are modified.";
    $warnings1    = (array) ($propData1['warnings'] ?? []);
    $warningsLast = (array) ($propDataLast['warnings'] ?? []);
    $stateWarns   = (array) ($propDataLast['state']['warnings'] ?? []);
    $assert(
        'P05_14_pkless_warning_propagated_across_slices_and_rest',
        $propResp1->get_status() === 200
        && $sliceCalls >= 2
        && !empty($propDataLast['done'])
        && in_array($expectedWarn, $warnings1, true)
        && in_array($expectedWarn, $warningsLast, true)
        && in_array($expectedWarn, $stateWarns, true)
        && count(array_keys($warningsLast, $expectedWarn, true)) === 1,
        'status=' . $propResp1->get_status() . ' calls=' . $sliceCalls . ' done=' . (!empty($propDataLast['done']) ? '1' : '0') . ' w1=' . count($warnings1) . ' wLast=' . count($warningsLast)
    );

    // =========================================================================
    // 15. EXACT USERMETA TABLE DETECTION (UNDERSCORE WILDCARD SAFETY)
    // =========================================================================
    // $mvPrefix contains underscores (e.g. wp_p5mv_<hex>_) and {$mvPrefix}usermeta was dropped in P05_13.
    // Create a decoy table replacing '_' with 'x' that would match unescaped SHOW TABLES LIKE.
    $decoyUsermeta = str_replace('_', 'x', $mvPrefix) . 'usermeta';
    $createdTables[] = $decoyUsermeta;
    $wpdb->query("CREATE TABLE `{$decoyUsermeta}` (`umeta_id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, `user_id` BIGINT UNSIGNED, `meta_key` VARCHAR(255), `meta_value` LONGTEXT)");

    $mvDecoy = new MigrationVerifier(null, ABSPATH);
    $mvReportDecoy = $mvDecoy->verify([
        'dest_url'     => site_url(),
        'dest_path'    => ABSPATH,
        'table_prefix' => $mvPrefix,
    ]);
    $decoyAdminChk = null;
    foreach ($mvReportDecoy['checks'] as $chk) {
        if (($chk['id'] ?? '') === 'admin_user') {
            $decoyAdminChk = $chk;
            break;
        }
    }
    $assert(
        'P05_15_migration_verifier_exact_usermeta_table_wildcard_safety',
        ($decoyAdminChk['status'] ?? '') === 'fail'
        && stripos((string) ($decoyAdminChk['message'] ?? ''), "Required usermeta table `{$mvPrefix}usermeta` is missing.") !== false
    );
} catch (\Throwable $e) {
    echo '[ERROR] Uncaught exception: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . PHP_EOL;
    $failed++;
} finally {
    foreach ($createdTables as $t) {
        $wpdb->query("DROP TABLE IF EXISTS `{$t}`");
    }
    foreach ($createdJobIds as $jid) {
        $wpdb->delete($wpdb->prefix . 'wbm_jobs', ['job_id' => $jid]);
    }
}

echo "SUMMARY: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
