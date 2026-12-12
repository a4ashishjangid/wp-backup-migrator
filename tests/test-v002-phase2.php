<?php
/**
 * WP Backup & Migrator - v0.0.2 Phase 2 Tests (Database Export, Import & Cross-Engine Compatibility)
 *
 * Run via: wp eval-file wp-content/plugins/wp-backup-migrator/tests/test-v002-phase2.php
 */

namespace WBM\Tests;

use WBM\Database\DataExporter;
use WBM\Database\SchemaExporter;
use WBM\Restore\SqlImporter;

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

$tmpRoot = sys_get_temp_dir() . '/wbm_p2_test_' . bin2hex(random_bytes(4));
@mkdir($tmpRoot, 0755, true);

$suffix = bin2hex(random_bytes(3));
$tblBin = $wpdb->prefix . 'wbm_p2_bin_' . $suffix;
$tblBatch = $wpdb->prefix . 'wbm_p2_batch_' . $suffix;
$tblCompPk = $wpdb->prefix . 'wbm_p2_comppk_' . $suffix;
$tblNoPk = $wpdb->prefix . 'wbm_p2_nopk_' . $suffix;
$tblChunk = $wpdb->prefix . 'wbm_p2_chunk_' . $suffix;
$tblCompat = $wpdb->prefix . 'wbm_p2_compat_' . $suffix;

$createdTables = [$tblBin, $tblBatch, $tblCompPk, $tblNoPk, $tblChunk, $tblCompat];

try {
    // =========================================================================
    // P0-3.1: EMPTY BINARY, NON-EMPTY BINARY, AND SQL NULL ROUND-TRIP (REAL MYSQL)
    // =========================================================================
    $wpdb->query("CREATE TABLE `{$tblBin}` (
        `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `label` VARCHAR(64) NOT NULL,
        `payload` BLOB NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $wpdb->query($wpdb->prepare("INSERT INTO `{$tblBin}` (`label`, `payload`) VALUES (%s, %s)", 'empty_bin', ''));
    $wpdb->query("INSERT INTO `{$tblBin}` (`label`, `payload`) VALUES ('null_bin', NULL)");
    $rawBinData = "\x00\x01\x02\xFE\xFFbinary\x00end";
    $wpdb->query("INSERT INTO `{$tblBin}` (`label`, `payload`) VALUES ('nonempty_bin', 0x" . bin2hex($rawBinData) . ")");

    $exporter = new DataExporter();
    $binSqlFile = $tmpRoot . '/bin_roundtrip.sql';
    $fh = fopen($binSqlFile, 'wb');
    $schemaExp = new SchemaExporter();
    $schemaExp->exportHeader($fh, DB_NAME);
    $schemaExp->exportTableSchema($fh, $tblBin);
    $exporter->exportTableChunk($fh, $tblBin, 0, 500, null);
    $exporter->exportFooter($fh);
    fclose($fh);

    $binSqlContent = file_get_contents($binSqlFile);
    $assert(
        'P03_01_empty_binary_no_invalid_0x_literal',
        preg_match('/\(\s*1\s*,\s*\'empty_bin\'\s*,\s*\'\'\s*\)/', $binSqlContent) === 1
        && preg_match('/,\s*0x(?=[,\s\)])/', $binSqlContent) === 0
    );

    // Drop and re-import via SqlImporter against real MySQL
    $wpdb->query("DROP TABLE IF EXISTS `{$tblBin}`");
    $impBin = SqlImporter::executeSlice($binSqlFile, [], 15.0, 'p2_bin');
    $assert('P03_01b_binary_roundtrip_import_succeeds', !empty($impBin['success']) && !empty($impBin['done']));

    $rowEmpty = $wpdb->get_row("SELECT `payload`, (`payload` IS NULL) AS is_null, LENGTH(`payload`) AS len FROM `{$tblBin}` WHERE `label` = 'empty_bin'", ARRAY_A);
    $rowNull = $wpdb->get_row("SELECT `payload`, (`payload` IS NULL) AS is_null FROM `{$tblBin}` WHERE `label` = 'null_bin'", ARRAY_A);
    $rowNonEmpty = $wpdb->get_row("SELECT `payload` FROM `{$tblBin}` WHERE `label` = 'nonempty_bin'", ARRAY_A);

    $assert(
        'P03_02_null_vs_empty_binary_and_nonempty_preserved',
        $rowEmpty && (int) $rowEmpty['is_null'] === 0 && (int) $rowEmpty['len'] === 0 && $rowEmpty['payload'] === ''
        && $rowNull && (int) $rowNull['is_null'] === 1 && $rowNull['payload'] === null
        && $rowNonEmpty && $rowNonEmpty['payload'] === $rawBinData
    );

    // =========================================================================
    // P0-3.2: INSERT BYTE LIMITS & OVERSIZED SINGLE ROW (REAL MYSQL)
    // =========================================================================
    $wpdb->query("CREATE TABLE `{$tblBatch}` (
        `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `seq` INT NOT NULL,
        `body` MEDIUMTEXT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    for ($r = 1; $r <= 6; $r++) {
        $wpdb->insert($tblBatch, ['seq' => $r, 'body' => str_repeat((string) $r, 2000)]);
    }
    // Single row larger than 8192-byte batch limit
    $oversizedBody = str_repeat('Z', 12000);
    $wpdb->insert($tblBatch, ['seq' => 7, 'body' => $oversizedBody]);

    $batchSqlFile = $tmpRoot . '/batch_limit.sql';
    $fhB = fopen($batchSqlFile, 'wb');
    $schemaExp->exportHeader($fhB, DB_NAME);
    $schemaExp->exportTableSchema($fhB, $tblBatch);
    $exporter->exportTableChunk($fhB, $tblBatch, 0, 500, null, 8192);
    $exporter->exportFooter($fhB);
    fclose($fhB);

    $batchSql = file_get_contents($batchSqlFile);
    preg_match_all('/INSERT INTO `' . preg_quote($tblBatch, '/') . '`[^;]+;/s', $batchSql, $insMatches);
    $insertStmts = $insMatches[0] ?? [];
    $smallWithinCap = true;
    $hasOversizedStmt = false;
    foreach ($insertStmts as $stmt) {
        if (strpos($stmt, $oversizedBody) !== false) {
            $hasOversizedStmt = true;
        } elseif (strlen($stmt) > 8192) {
            $smallWithinCap = false;
        }
    }
    $assert(
        'P03_03_insert_byte_limit_splits_batches_without_truncating_oversized_row',
        count($insertStmts) >= 3 && $smallWithinCap && $hasOversizedStmt
    );

    $wpdb->query("DROP TABLE IF EXISTS `{$tblBatch}`");
    $impBatch = SqlImporter::executeSlice($batchSqlFile, [], 15.0, 'p2_batch');
    $restoredOversized = $wpdb->get_var("SELECT `body` FROM `{$tblBatch}` WHERE `seq` = 7");
    $restoredCount = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$tblBatch}`");
    $assert(
        'P03_04_oversized_row_and_ordered_batches_roundtrip',
        !empty($impBatch['success']) && $restoredCount === 7 && $restoredOversized === $oversizedBody
    );

    // Row exceeding effective server max_allowed_packet must fail explicitly (no truncation, no silent skip)
    $pktFailFile = $tmpRoot . '/pkt_fail.sql';
    $fhPkt = fopen($pktFailFile, 'wb');
    $resPktFail = $exporter->exportTableChunk($fhPkt, $tblBatch, 0, 500, null, 8192, 10000); // 10000 * 0.8 = 8000 safe cap < 12000-byte row
    fclose($fhPkt);
    $pktSql = file_get_contents($pktFailFile);
    $assert(
        'P03_04b_row_exceeding_server_packet_limit_fails_explicitly',
        ($resPktFail['success'] ?? true) === false
        && !empty($resPktFail['error'])
        && strpos($pktSql, $oversizedBody) === false
    );

    // =========================================================================
    // P0-3.3: DETERMINISTIC PAGINATION (COMPOSITE PK & PK-LESS TABLES)
    // =========================================================================
    $wpdb->query("CREATE TABLE `{$tblCompPk}` (
        `k1` INT NOT NULL,
        `k2` VARCHAR(16) NOT NULL,
        `val` VARCHAR(32) NOT NULL,
        PRIMARY KEY (`k1`, `k2`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    for ($i = 1; $i <= 120; $i++) {
        $wpdb->insert($tblCompPk, ['k1' => ($i % 5) + 1, 'k2' => sprintf('k_%03d', $i), 'val' => "v_{$i}"]);
    }

    $compFile = $tmpRoot . '/comp_pk.sql';
    $fhC = fopen($compFile, 'wb');
    $schemaExp->exportTableSchema($fhC, $tblCompPk);
    $off = 0;
    $lpk = null;
    do {
        $res = $exporter->exportTableChunk($fhC, $tblCompPk, $off, 50, $lpk);
        $off += $res['rows_exported'];
        $lpk = $res['last_pk'];
    } while (!empty($res['has_more']));
    fclose($fhC);

    $wpdb->query("DROP TABLE IF EXISTS `{$tblCompPk}`");
    SqlImporter::executeSlice($compFile, [], 15.0, 'p2_comp');
    $compCount = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$tblCompPk}`");
    $assert('P03_05_composite_pk_deterministic_pagination_complete', $compCount === 120);

    // PK-less table with NOT NULL UNIQUE key (genuinely unique, no warning)
    $tblUniqueNoPk = $wpdb->prefix . 'wbm_p2_uniq_' . $suffix;
    $createdTables[] = $tblUniqueNoPk;
    $wpdb->query("CREATE TABLE `{$tblUniqueNoPk}` (
        `ukey` VARCHAR(32) NOT NULL,
        `val` INT NOT NULL,
        UNIQUE KEY `uk_key` (`ukey`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    for ($i = 1; $i <= 115; $i++) {
        $wpdb->insert($tblUniqueNoPk, ['ukey' => sprintf('u_%04d', $i), 'val' => $i]);
    }
    $uniqFile = $tmpRoot . '/uniq_no_pk.sql';
    $fhU = fopen($uniqFile, 'wb');
    $schemaExp->exportTableSchema($fhU, $tblUniqueNoPk);
    $off = 0;
    $lpk = null;
    $uniqWarn = null;
    do {
        $res = $exporter->exportTableChunk($fhU, $tblUniqueNoPk, $off, 50, $lpk);
        if (!empty($res['pagination_warning'])) {
            $uniqWarn = $res['pagination_warning'];
        }
        $off += $res['rows_exported'];
        $lpk = $res['last_pk'];
    } while (!empty($res['has_more']));
    fclose($fhU);
    $wpdb->query("DROP TABLE IF EXISTS `{$tblUniqueNoPk}`");
    SqlImporter::executeSlice($uniqFile, [], 15.0, 'p2_uniq');
    $uniqCount = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$tblUniqueNoPk}`");
    $assert(
        'P03_06a_unique_key_pkless_table_complete_without_warning',
        $uniqCount === 115 && $uniqWarn === null
    );

    // PK-less table without any unique key + identical duplicate rows spanning page boundaries -> warns explicitly
    $wpdb->query("CREATE TABLE `{$tblNoPk}` (
        `grp` VARCHAR(16) NOT NULL,
        `num` INT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    for ($i = 1; $i <= 115; $i++) {
        $wpdb->insert($tblNoPk, ['grp' => ($i >= 45 && $i <= 55) ? 'dup' : 'g' . ($i % 7), 'num' => ($i >= 45 && $i <= 55) ? 999 : $i]);
    }
    $noPkFile = $tmpRoot . '/no_pk.sql';
    $fhN = fopen($noPkFile, 'wb');
    $schemaExp->exportTableSchema($fhN, $tblNoPk);
    $off = 0;
    $lpk = null;
    $noPkWarn = null;
    do {
        $res = $exporter->exportTableChunk($fhN, $tblNoPk, $off, 50, $lpk);
        if (!empty($res['pagination_warning'])) {
            $noPkWarn = $res['pagination_warning'];
        }
        $off += $res['rows_exported'];
        $lpk = $res['last_pk'];
    } while (!empty($res['has_more']));
    fclose($fhN);

    $wpdb->query("DROP TABLE IF EXISTS `{$tblNoPk}`");
    SqlImporter::executeSlice($noPkFile, [], 15.0, 'p2_nopk');
    $noPkCount = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$tblNoPk}`");
    $assert(
        'P03_06_pkless_nonunique_table_emits_explicit_pagination_warning',
        $noPkCount === 115 && is_string($noPkWarn) && stripos($noPkWarn, 'no primary or non-null unique key') !== false
    );

    // =========================================================================
    // P0-3.4: SQL PARSER 64 KiB CHUNK BOUNDARY CASES (REAL MYSQL)
    // =========================================================================
    $wpdb->query("CREATE TABLE `{$tblChunk}` (
        `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `tag` VARCHAR(64) NOT NULL,
        `txt` TEXT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Helper to pad SQL so next token lands at exact byte 65535 (crossing 65536 boundary)
    $padToBoundary = static function (string $prefix, int $boundaryByte): string {
        $need = $boundaryByte - strlen($prefix);
        return $need > 0 ? $prefix . str_repeat(' ', $need) : $prefix;
    };

    $chunkSql = "INSERT INTO `{$tblChunk}` (`tag`, `txt`) VALUES ('b0', 'init');\n";
    // 1. '-- ' line comment split at 65535 ('-' at 65535, '-' at 65536)
    $chunkSql = $padToBoundary($chunkSql, 65535);
    $chunkSql .= "-- line comment across 64KiB boundary\n";
    $chunkSql .= "INSERT INTO `{$tblChunk}` (`tag`, `txt`) VALUES ('after_dash', 'ok1');\n";

    // 2. '/* ... */' block comment start split at 131071 ('/' at 131071, '*' at 131072)
    $chunkSql = $padToBoundary($chunkSql, 131071);
    $chunkSql .= "/* block comment start split */ INSERT INTO `{$tblChunk}` (`tag`, `txt`) VALUES ('after_blk_start', 'ok2');\n";

    // 3. Closing '*/' split at 196607 ('*' at 196607, '/' at 196608)
    $chunkSql = $padToBoundary($chunkSql, 196607 - strlen("/* block close split "));
    $chunkSql .= "/* block close split */ INSERT INTO `{$tblChunk}` (`tag`, `txt`) VALUES ('after_blk_close', 'ok3');\n";

    // 4. '/*!40101 ... */' executable conditional comment split ('/' at 262143, '*' at 262144, '!' at 262145)
    $chunkSql = $padToBoundary($chunkSql, 262143);
    $chunkSql .= "/*!40101 INSERT INTO `{$tblChunk}` (`tag`, `txt`) VALUES ('cond_comment', 'ok4') */;\n";

    // 5. Strings containing comment-like sequences, escaped quotes, and semicolons across boundary
    $chunkSql = $padToBoundary($chunkSql, 327676);
    $chunkSql .= "INSERT INTO `{$tblChunk}` (`tag`, `txt`) VALUES ('str_traps', 'a\\'b;c''d\"e/*not comment*/-- not comment;#nope');\n";

    // 6. Custom DELIMITER $$ crossing chunk boundary
    $chunkSql = $padToBoundary($chunkSql, 393210);
    $chunkSql .= "DELIMITER $$\nINSERT INTO `{$tblChunk}` (`tag`, `txt`) VALUES ('custom_delim', 'ok6')$$\nDELIMITER ;\n";

    $chunkSqlFile = $tmpRoot . '/chunk_boundaries.sql';
    file_put_contents($chunkSqlFile, $chunkSql);

    $impChunk = SqlImporter::executeSlice($chunkSqlFile, [], 15.0, 'p2_chunk');
    $chunkRows = $wpdb->get_results("SELECT `tag`, `txt` FROM `{$tblChunk}` ORDER BY `id` ASC", ARRAY_A);
    $tags = array_column($chunkRows ?: [], 'txt', 'tag');
    $assert(
        'P03_07_sql_parser_64k_boundary_comments_strings_and_delimiters',
        !empty($impChunk['success'])
        && ($tags['after_dash'] ?? '') === 'ok1'
        && ($tags['after_blk_start'] ?? '') === 'ok2'
        && ($tags['after_blk_close'] ?? '') === 'ok3'
        && ($tags['cond_comment'] ?? '') === 'ok4'
        && ($tags['str_traps'] ?? '') === "a'b;c'd\"e/*not comment*/-- not comment;#nope"
        && ($tags['custom_delim'] ?? '') === 'ok6'
    );

    // =========================================================================
    // P0-3.5: CROSS-ENGINE COMPATIBILITY (REAL MYSQL 8 + SIMULATED MARIADB/MYSQL)
    // =========================================================================
    $realCaps = SqlImporter::inspectServerCapabilities($wpdb);
    $assert(
        'P03_08_real_server_family_and_version_detected',
        in_array($realCaps['family'], ['mysql', 'mariadb'], true)
        && $realCaps['version'] !== ''
        && !empty($realCaps['collations'])
        && !empty($realCaps['engines']['innodb'])
    );

    // Real MySQL 8.0.37 test: MariaDB -> MySQL (utf8mb4_uca1400_ai_ci mapped safely to utf8mb4_unicode_ci)
    $mariaToMysqlFile = $tmpRoot . '/maria_to_mysql.sql';
    file_put_contents(
        $mariaToMysqlFile,
        "CREATE TABLE `{$tblCompat}` (`id` INT PRIMARY KEY, `name` VARCHAR(50)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;\n"
        . "INSERT INTO `{$tblCompat}` VALUES (1, 'maria_migrated');\n"
    );
    $impMaria = SqlImporter::executeSlice($mariaToMysqlFile, [], 15.0, 'p2_maria');
    $compatVal = $wpdb->get_var("SELECT `name` FROM `{$tblCompat}` WHERE `id` = 1");
    $assert(
        'P03_09_real_server_mariadb_uca1400_mapped_to_unicode_ci',
        !empty($impMaria['success']) && $compatVal === 'maria_migrated'
    );

    // Simulated MariaDB 10.6.5 destination capabilities (lacks utf8mb4_0900_ai_ci & utf8mb3)
    $simMariaCaps = [
        'family'     => 'mariadb',
        'version'    => '10.6.5-MariaDB',
        'collations' => ['utf8mb4_unicode_ci' => true, 'utf8mb4_general_ci' => true, 'utf8_general_ci' => true, 'utf8_unicode_ci' => true],
        'engines'    => ['innodb' => true, 'myisam' => true],
    ];
    $err0900 = null;
    $warn0900 = [];
    $adapted0900 = SqlImporter::adaptDdlForDestination(
        "CREATE TABLE `t1` (`id` INT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",
        $simMariaCaps,
        $err0900,
        $warn0900
    );
    $errExact = null;
    $warnExact = [];
    $adaptedExact = SqlImporter::adaptDdlForDestination(
        "CREATE TABLE `t_ex` (`id` INT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci",
        $simMariaCaps,
        $errExact,
        $warnExact
    );
    $assert(
        'P03_10_simulated_mysql_to_mariadb_collation_classification',
        is_string($adapted0900) && stripos($adapted0900, 'utf8mb4_unicode_ci') !== false && $err0900 === null && !empty($warn0900)
        && is_string($adaptedExact) && stripos($adaptedExact, 'utf8_general_ci') !== false && $errExact === null && empty($warnExact)
    );

    // Unsupported collation (no semantically safe mapping) must fail closed
    $errBadCol = null;
    $resBadCol = SqlImporter::adaptDdlForDestination(
        "CREATE TABLE `t2` (`id` INT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_as_cs",
        $simMariaCaps,
        $errBadCol
    );
    $assert(
        'P03_11_unsupported_collation_fails_closed',
        $resBadCol === false && is_string($errBadCol) && stripos($errBadCol, 'Unsupported collation') !== false
    );

    // Unsupported storage engine must fail closed
    $errBadEng = null;
    $resBadEng = SqlImporter::adaptDdlForDestination(
        "CREATE TABLE `t3` (`id` INT) ENGINE=TokuDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        $simMariaCaps,
        $errBadEng
    );
    $assert(
        'P03_12_unsupported_storage_engine_fails_closed',
        $resBadEng === false && is_string($errBadEng) && stripos($errBadEng, 'Unsupported storage engine') !== false
    );

    // =========================================================================
    // P0-3.6: CONNECTION RECOVERY (2006 / 2013), RETRY SAFETY & ACCURATE OFFSET
    // =========================================================================
    // Test 2006 vs 2013 retry classification: only idempotent trigger-free DDL/SET is safe to retry
    $assert(
        'P03_13_connection_loss_retry_safety_classification',
        SqlImporter::isSafeToRetryOnConnectionLoss("SET FOREIGN_KEY_CHECKS=0", 2006) === true
        && SqlImporter::isSafeToRetryOnConnectionLoss("DROP TABLE IF EXISTS `t`", 2013) === true
        && SqlImporter::isSafeToRetryOnConnectionLoss("CREATE TABLE IF NOT EXISTS `t` (`id` INT)", 2006) === true
        && SqlImporter::isSafeToRetryOnConnectionLoss("INSERT INTO `t` VALUES (1)", 2006) === false
        && SqlImporter::isSafeToRetryOnConnectionLoss("INSERT INTO `t` VALUES (1)", 2013) === false
        && SqlImporter::isSafeToRetryOnConnectionLoss("REPLACE INTO `t` VALUES (1)", 2006) === false
        && SqlImporter::isSafeToRetryOnConnectionLoss("INSERT IGNORE INTO `t` VALUES (1)", 2013) === false
    );

    // Mock wpdb to simulate 2006 recovery on idempotent DROP TABLE IF EXISTS, and fail-closed on ambiguous 2006/2013 DML
    $rmExec = new \ReflectionMethod(SqlImporter::class, 'executeStatement');
    $rmExec->setAccessible(true);

    $mockDb2006Safe = new class {
        public $last_error = '';
        public $queries = [];
        public $reconnects = 0;
        private $failedOnce = false;
        public function query($sql) {
            $this->queries[] = $sql;
            if (!$this->failedOnce && stripos($sql, 'DROP TABLE IF EXISTS') === 0) {
                $this->failedOnce = true;
                $this->last_error = 'MySQL server has gone away (2006)';
                return false;
            }
            $this->last_error = '';
            return 1;
        }
        public function check_connection($allow_bail = false) {
            $this->reconnects++;
            return true;
        }
    };
    $impTables = [];
    $curTbl = '';
    $err2006 = null;
    $ok2006 = $rmExec->invokeArgs(null, [$mockDb2006Safe, "DROP TABLE IF EXISTS `t_ok`", [], $simMariaCaps, &$impTables, &$curTbl, 'p2_2006', &$err2006]);
    $assert(
        'P03_14_simulated_2006_reconnect_and_idempotent_retry_succeeds',
        $ok2006 === true && $mockDb2006Safe->reconnects === 1 && $err2006 === null
    );

    $mockDbAmbiguous = new class {
        public $last_error = '';
        public $dmlCalls = 0;
        public $reconnects = 0;
        public $nextErrno = 2013;
        public function query($sql) {
            if (preg_match('/^(?:INSERT|REPLACE)\b/i', ltrim($sql))) {
                $this->dmlCalls++;
                $this->last_error = $this->nextErrno === 2006
                    ? 'MySQL server has gone away (2006)'
                    : 'Lost connection to MySQL server during query (2013)';
                return false;
            }
            $this->last_error = '';
            return 1;
        }
        public function check_connection($allow_bail = false) {
            $this->reconnects++;
            return true;
        }
    };
    $err2013 = null;
    $ok2013 = $rmExec->invokeArgs(null, [$mockDbAmbiguous, "INSERT INTO `t_dup` VALUES (1)", [], $simMariaCaps, &$impTables, &$curTbl, 'p2_2013', &$err2013]);
    $mockDbAmbiguous->nextErrno = 2006;
    $err2006Dml = null;
    $ok2006Dml = $rmExec->invokeArgs(null, [$mockDbAmbiguous, "REPLACE INTO `t_dup` VALUES (1)", [], $simMariaCaps, &$impTables, &$curTbl, 'p2_2006_dml', &$err2006Dml]);
    $assert(
        'P03_15_ambiguous_2006_and_2013_dml_blocks_replay_and_fails_closed',
        $ok2013 === false && $ok2006Dml === false && $mockDbAmbiguous->dmlCalls === 2 && $mockDbAmbiguous->reconnects === 2
        && stripos((string) $err2013, 'Ambiguous execution outcome') !== false
        && stripos((string) $err2006Dml, 'Ambiguous execution outcome') !== false
    );

    // P03.16: Import failure reports exact offset of LAST COMPLETED statement (not past failed stmt)
    $failOffsetFile = $tmpRoot . '/fail_offset.sql';
    $stmt1 = "CREATE TABLE `{$tblCompat}` (`id` INT PRIMARY KEY);\n";
    $stmt2 = "INSERT INTO `{$tblCompat}` VALUES (10);\n";
    $stmt3 = "THIS IS INVALID SQL SYNTAX;\n";
    $wpdb->query("DROP TABLE IF EXISTS `{$tblCompat}`");
    file_put_contents($failOffsetFile, $stmt1 . $stmt2 . $stmt3);
    $expectedOffset = strlen($stmt1 . $stmt2) - 1; // byte immediately after ';' of stmt2
    $impFail = SqlImporter::executeSlice($failOffsetFile, [], 15.0, 'p2_offset');
    $assert(
        'P03_16_import_failure_reports_last_completed_offset',
        $impFail['success'] === false
        && ($impFail['cursor']['statements'] ?? -1) === 2
        && ($impFail['cursor']['offset'] ?? -1) === $expectedOffset
    );

    // =========================================================================
    // P03.17-P03.20: UNIQUE INDEX SAFETY (FULL NOT-NULL, PREFIX, NULLABLE, EXPR)
    // =========================================================================
    $tblIdxFull = $wpdb->prefix . 'wbm_p2_idx_full_' . $suffix;
    $tblIdxPref = $wpdb->prefix . 'wbm_p2_idx_pref_' . $suffix;
    $tblIdxNull = $wpdb->prefix . 'wbm_p2_idx_null_' . $suffix;
    $tblIdxExpr = $wpdb->prefix . 'wbm_p2_idx_expr_' . $suffix;
    $createdTables[] = $tblIdxFull;
    $createdTables[] = $tblIdxPref;
    $createdTables[] = $tblIdxNull;
    $createdTables[] = $tblIdxExpr;

    // 1. Full-column NOT NULL unique index -> accepted (either promoted to PRI by InnoDB or in unique_columns)
    $wpdb->query("CREATE TABLE `{$tblIdxFull}` (`ucol` VARCHAR(32) NOT NULL, `v` INT NOT NULL, UNIQUE KEY `uk_full` (`ucol`)) ENGINE=InnoDB");
    $metaFull = \WBM\Database\TableManager::getTableColumns($tblIdxFull);
    $fhFull = fopen($tmpRoot . '/idx_full.sql', 'wb');
    $resFull = $exporter->exportTableChunk($fhFull, $tblIdxFull, 0, 50, null);
    fclose($fhFull);
    $assert(
        'P03_17_full_notnull_unique_index_accepted',
        (($metaFull['single_pk'] ?? null) === 'ucol' || ($metaFull['unique_columns'] ?? []) === ['ucol'])
        && empty($resFull['pagination_warning'])
    );

    // 2. Prefix-based unique index (Sub_part > 0) -> rejected, falls back to warning
    $wpdb->query("CREATE TABLE `{$tblIdxPref}` (`pcol` VARCHAR(64) NOT NULL, `v` INT NOT NULL, UNIQUE KEY `uk_pref` (`pcol`(10))) ENGINE=InnoDB");
    $wpdb->insert($tblIdxPref, ['pcol' => 'alpha_00001', 'v' => 1]);
    $metaPref = \WBM\Database\TableManager::getTableColumns($tblIdxPref);
    $fhPref = fopen($tmpRoot . '/idx_pref.sql', 'wb');
    $resPref = $exporter->exportTableChunk($fhPref, $tblIdxPref, 0, 50, null);
    fclose($fhPref);
    $assert(
        'P03_18_prefix_unique_index_rejected_with_warning',
        empty($metaPref['unique_columns']) && !empty($resPref['pagination_warning'])
    );

    // 3. Nullable unique index -> rejected, falls back to warning
    $wpdb->query("CREATE TABLE `{$tblIdxNull}` (`ncol` VARCHAR(32) NULL, `v` INT NOT NULL, UNIQUE KEY `uk_null` (`ncol`)) ENGINE=InnoDB");
    $wpdb->query("INSERT INTO `{$tblIdxNull}` (`ncol`, `v`) VALUES (NULL, 1), (NULL, 2)");
    $metaNull = \WBM\Database\TableManager::getTableColumns($tblIdxNull);
    $fhNull = fopen($tmpRoot . '/idx_null.sql', 'wb');
    $resNull = $exporter->exportTableChunk($fhNull, $tblIdxNull, 0, 50, null);
    fclose($fhNull);
    $assert(
        'P03_19_nullable_unique_index_rejected_with_warning',
        empty($metaNull['unique_columns']) && !empty($resNull['pagination_warning'])
    );

    // 4. Functional/expression unique index (MySQL 8.0+) -> rejected, falls back to warning
    $exprCreated = $wpdb->query("CREATE TABLE `{$tblIdxExpr}` (`ecol` VARCHAR(32) NOT NULL, `v` INT NOT NULL, UNIQUE INDEX `uk_expr` ((LOWER(`ecol`)))) ENGINE=InnoDB");
    if ($exprCreated !== false) {
        $wpdb->insert($tblIdxExpr, ['ecol' => 'One', 'v' => 1]);
        $metaExpr = \WBM\Database\TableManager::getTableColumns($tblIdxExpr);
        $fhExpr = fopen($tmpRoot . '/idx_expr.sql', 'wb');
        $resExpr = $exporter->exportTableChunk($fhExpr, $tblIdxExpr, 0, 50, null);
        fclose($fhExpr);
        $assert(
            'P03_20_functional_expression_unique_index_rejected_with_warning',
            empty($metaExpr['unique_columns']) && !empty($resExpr['pagination_warning'])
        );
    }

    // =========================================================================
    // P03.21: END-TO-END WARNING PROPAGATION (MULTI-SLICE EXPORT & IMPORT)
    // =========================================================================
    $dbExp = new \WBM\Database\DatabaseExporter();
    $expFile = $tmpRoot . '/multislice_warn.sql';
    $expState = [
        'job_id'              => 'p2_warn_job',
        'phase'               => 'data',
        'status'              => 'initialized',
        'output_file'         => $expFile,
        'selected_tables'     => [$tblIdxPref],
        'total_tables'        => 2,
        'completed_tables'    => 0,
        'current_table_index' => 0,
        'current_row_offset'  => 0,
        'last_pk'             => null,
        'total_rows_exported' => 0,
        'elapsed_seconds'     => 0.0,
        'warnings'            => [],
    ];
    // Slice 1: exports $tblIdxPref (emits pagination_warning)
    $expState = $dbExp->executeSlice($expState, 15.0);
    // Slice 2: resume with second table $tblIdxFull (must preserve prior warnings)
    $expState['status'] = 'exporting';
    $expState['phase'] = 'data';
    $expState['selected_tables'][] = $tblIdxFull;
    $expState = $dbExp->executeSlice($expState, 15.0);
    $warningsAfterSlice = $expState['warnings'] ?? [];
    $assert(
        'P03_21a_pagination_warning_preserved_in_database_exporter_state',
        $expState['status'] === 'completed'
        && count($warningsAfterSlice) === 1
        && stripos($warningsAfterSlice[0], $tblIdxPref) !== false
        && strpos($warningsAfterSlice[0], 'alpha_00001') === false
    );

    // Collation warning propagation from SqlImporter::executeSlice -> cursor & result
    $colWarnFile = $tmpRoot . '/col_warn.sql';
    $wpdb->query("DROP TABLE IF EXISTS `{$tblCompat}`");
    file_put_contents(
        $colWarnFile,
        "CREATE TABLE `{$tblCompat}` (`id` INT PRIMARY KEY, `name` VARCHAR(50)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;\n"
        . "INSERT INTO `{$tblCompat}` VALUES (1, 'warn_check');\n"
    );
    $impWarn = SqlImporter::executeSlice($colWarnFile, [], 15.0, 'p2_col_warn');
    $assert(
        'P03_21b_collation_warning_propagated_in_sql_importer_result_and_cursor',
        !empty($impWarn['success'])
        && !empty($impWarn['warnings'])
        && !empty($impWarn['cursor']['warnings'])
        && stripos($impWarn['warnings'][0], 'Approximate collation mapping') !== false
    );

    // =========================================================================
    // P03.22: PACKET-LIMIT BOUNDARY TEST (COMPLETE GENERATED SQL STATEMENT)
    // =========================================================================
    $tblPkt = $wpdb->prefix . 'wbm_p2_pkt_' . $suffix;
    $createdTables[] = $tblPkt;
    $wpdb->query("CREATE TABLE `{$tblPkt}` (`id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY, `val` TEXT NOT NULL) ENGINE=InnoDB");
    // Escaped quotes double in SQL (' -> \'), plus INSERT INTO `tbl` (`id`, `val`) VALUES\n(1, '...');\n\n
    // Use serverPacketOverride = 2000 -> serverSafeCap = floor(2000 * 0.8) = 1600 bytes.
    $wpdb->insert($tblPkt, ['val' => str_repeat('a', 1480)]); // Complete SQL ~ 1560 bytes (< 1600)
    $fhJustBelow = fopen($tmpRoot . '/pkt_below.sql', 'wb');
    $resBelow = $exporter->exportTableChunk($fhJustBelow, $tblPkt, 0, 50, null, 1600, 2000);
    fclose($fhJustBelow);
    $belowSql = file_get_contents($tmpRoot . '/pkt_below.sql');

    // Now replace with a value whose raw length is 1480 but contains 150 quotes -> escaped SQL adds 150 bytes -> > 1600!
    $wpdb->query("TRUNCATE TABLE `{$tblPkt}`");
    $wpdb->insert($tblPkt, ['val' => str_repeat('a', 1360) . str_repeat("'", 180)]); // raw=1540 (<1600), escaped SQL > 1750 (>1600)
    $fhJustAbove = fopen($tmpRoot . '/pkt_above.sql', 'wb');
    $resAbove = $exporter->exportTableChunk($fhJustAbove, $tblPkt, 0, 50, null, 1600, 2000);
    fclose($fhJustAbove);
    $aboveSql = file_get_contents($tmpRoot . '/pkt_above.sql');

    $assert(
        'P03_22_packet_limit_accounts_for_complete_escaped_sql_statement',
        !empty($resBelow['success']) && strpos($belowSql, 'INSERT INTO') !== false
        && ($resAbove['success'] ?? true) === false && !empty($resAbove['error'])
        && strpos($aboveSql, 'INSERT INTO') === false
    );

    // P03.23: utf8mb3_uca1400_ai_ci mapped safely in SqlImporter & standalone installer UI/adapter
    $realCaps = SqlImporter::inspectServerCapabilities($wpdb);
    $uca3Err = null;
    $uca3Warns = [];
    $uca3Sql = "CREATE TABLE `{$tblCompat}` (`id` INT PRIMARY KEY, `s` VARCHAR(50) COLLATE utf8mb3_uca1400_ai_ci) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_uca1400_ai_ci;";
    $adaptedUca3 = SqlImporter::adaptDdlForDestination($uca3Sql, $realCaps, $uca3Err, $uca3Warns);
    $tplPath = dirname(__DIR__) . '/includes/Installer/templates/standalone-installer.template.php';
    $tplSrc  = file_get_contents($tplPath);
    $assert(
        'P03_23_utf8mb3_uca1400_ai_ci_mapped_and_installer_ui_present',
        is_string($adaptedUca3)
        && stripos($adaptedUca3, 'utf8mb3_uca1400_ai_ci') === false
        && (stripos($adaptedUca3, 'utf8mb3_unicode_ci') !== false || stripos($adaptedUca3, 'utf8_unicode_ci') !== false)
        && !empty($uca3Warns)
        && strpos($tplSrc, 'id="db-charset"') !== false
        && strpos($tplSrc, 'id="db-collation"') !== false
        && strpos($tplSrc, 'adaptSqlStatementForInstaller') !== false
        && strpos($tplSrc, 'utf8mb3_uca1400_ai_ci') !== false
    );

    // P03.24: SqlImporter handles CREATE/ALTER DATABASE, multiple clauses, Auto preservation, and leaves literals/comments/identifiers untouched
    $dbDdlSql = "CREATE DATABASE `db_test` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_uca1400_ai_ci;";
    $dbDdlErr = null;
    $dbDdlWarns = [];
    $adaptedDbDdl = SqlImporter::adaptDdlForDestination($dbDdlSql, $realCaps, $dbDdlErr, $dbDdlWarns);

    $literalSql = "CREATE TABLE `{$tblCompat}` (\n"
        . "  `id` INT PRIMARY KEY,\n"
        . "  `COLLATE utf8mb4_0900_ai_ci` VARCHAR(40) CHARACTER SET utf8mb3 COLLATE utf8mb3_uca1400_ai_ci DEFAULT 'COLLATE utf8mb4_0900_ai_ci' COMMENT 'DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_uca1400_ai_ci',\n"
        . "  `b` VARCHAR(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_uca1400_ai_ci /* COLLATE utf8mb4_0900_ai_ci */\n"
        . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;";
    $litErr = null;
    $litWarns = [];
    $adaptedLitSql = SqlImporter::adaptDdlForDestination($literalSql, $realCaps, $litErr, $litWarns);

    $autoPreservedSql = "CREATE TABLE `{$tblCompat}` (`id` INT PRIMARY KEY, `s` VARCHAR(20) COLLATE utf8mb4_unicode_ci) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";
    $autoErr = null;
    $autoWarns = [];
    $adaptedAuto = SqlImporter::adaptDdlForDestination($autoPreservedSql, $realCaps, $autoErr, $autoWarns);

    $assert(
        'P03_24_sqlimporter_preserves_literals_comments_identifiers_and_create_db',
        is_string($adaptedDbDdl) && stripos($adaptedDbDdl, 'utf8mb4_unicode_ci') !== false
        && is_string($adaptedLitSql)
        && strpos($adaptedLitSql, '`COLLATE utf8mb4_0900_ai_ci`') !== false
        && strpos($adaptedLitSql, "DEFAULT 'COLLATE utf8mb4_0900_ai_ci'") !== false
        && strpos($adaptedLitSql, "COMMENT 'DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_uca1400_ai_ci'") !== false
        && strpos($adaptedLitSql, '/* COLLATE utf8mb4_0900_ai_ci */') !== false
        && stripos($adaptedLitSql, 'COLLATE utf8mb3_uca1400_ai_ci') === false
        && stripos($adaptedLitSql, 'COLLATE utf8mb4_uca1400_ai_ci') === false
        && $adaptedAuto === $autoPreservedSql
        && empty($autoWarns)
    );

    // P03.25: Standalone installer live MySQL capability inspection, selector validation, DDL adaptation & execution
    $instHarness = $tmpRoot . '/inst_harness.php';
    $tplLib = preg_replace('/\$installer\s*=\s*new\s+WbmStandaloneInstaller\(\$embeddedConfig\);\s*\$installer->run\(\);\s*$/', '', $tplSrc);
    $tplLib = str_replace('__WBM_CONFIG_PLACEHOLDER__', base64_encode(json_encode(['package_name' => 'p2test', 'token_hash' => '', 'password_hash' => ''])), $tplLib);
    file_put_contents($instHarness, $tplLib . "\n" . '
        $inst = new WbmStandaloneInstaller($embeddedConfig);
        $conn = new mysqli(' . var_export(DB_HOST, true) . ', ' . var_export(DB_USER, true) . ', ' . var_export(DB_PASSWORD, true) . ', ' . var_export(DB_NAME, true) . ');
        $rmCaps = new ReflectionMethod($inst, "inspectDestinationCapabilities");
        $rmCaps->setAccessible(true);
        $caps = $rmCaps->invoke($inst, $conn);

        $rmVal = new ReflectionMethod($inst, "validateTargetCharsetAndCollation");
        $rmVal->setAccessible(true);

        $rmAdapt = new ReflectionMethod($inst, "adaptSqlStatementForInstaller");
        $rmAdapt->setAccessible(true);

        $wAuto = [];
        $sqlIn = "CREATE TABLE `' . $tblCompat . '` (`id` INT PRIMARY KEY, `a` VARCHAR(40) CHARACTER SET utf8mb3 COLLATE utf8mb3_uca1400_ai_ci COMMENT \'COLLATE=utf8mb3_uca1400_ai_ci\') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci";
        $sqlAuto = $rmAdapt->invokeArgs($inst, [$sqlIn, $caps, "", "", &$wAuto]);
        $execAuto = $conn->query("DROP TABLE IF EXISTS `' . $tblCompat . '`") && $conn->query($sqlAuto);

        $wOv = [];
        $sqlOv = $rmAdapt->invokeArgs($inst, [$sqlIn, $caps, "utf8mb4", "utf8mb4_unicode_ci", &$wOv]);
        $execOv = $conn->query("DROP TABLE IF EXISTS `' . $tblCompat . '`") && $conn->query($sqlOv);
        $conn->query("DROP TABLE IF EXISTS `' . $tblCompat . '`");

        $badCsRejected = false;
        try { $rmVal->invoke($inst, "bogus_cs", "", $caps); } catch (\RuntimeException $e) { $badCsRejected = true; }
        $badColRejected = false;
        try { $rmVal->invoke($inst, "", "bogus_col", $caps); } catch (\RuntimeException $e) { $badColRejected = true; }
        $mismatchRejected = false;
        try { $rmVal->invoke($inst, "latin1", "utf8mb4_unicode_ci", $caps); } catch (\RuntimeException $e) { $mismatchRejected = true; }

        $conn->close();
        echo json_encode([
            "exec_auto" => $execAuto,
            "exec_ov"   => $execOv,
            "lit_ok"    => strpos($sqlAuto, "COMMENT \'COLLATE=utf8mb3_uca1400_ai_ci\'") !== false,
            "ov_ok"     => stripos($sqlOv, "CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci") !== false && stripos($sqlOv, "CHARACTER SET=") === false,
            "bad_cs"    => $badCsRejected,
            "bad_col"   => $badColRejected,
            "mismatch"  => $mismatchRejected,
        ]);
    ');
    $hOut = [];
    $hCode = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($instHarness), $hOut, $hCode);
    $hJson = json_decode(implode("\n", $hOut), true);
    $assert(
        'P03_25_standalone_installer_live_adaptation_validation_and_execution',
        $hCode === 0
        && is_array($hJson)
        && !empty($hJson['exec_auto'])
        && !empty($hJson['exec_ov'])
        && !empty($hJson['lit_ok'])
        && !empty($hJson['ov_ok'])
        && !empty($hJson['bad_cs'])
        && !empty($hJson['bad_col'])
        && !empty($hJson['mismatch'])
    );

    // P03.26: Live MySQL emoji utf8mb4 -> utf8mb4 succeeds, emoji utf8mb4 -> latin1 fails explicitly (no silent corruption), compatible downgrade succeeds, INSERT literal untouched
    $convHarness = $tmpRoot . '/conv_harness.php';
    file_put_contents($convHarness, $tplLib . "\n" . '
        mysqli_report(MYSQLI_REPORT_OFF);
        $inst = new WbmStandaloneInstaller($embeddedConfig);
        $conn = new mysqli(' . var_export(DB_HOST, true) . ', ' . var_export(DB_USER, true) . ', ' . var_export(DB_PASSWORD, true) . ', ' . var_export(DB_NAME, true) . ');
        $rmCaps = new ReflectionMethod($inst, "inspectDestinationCapabilities");
        $rmCaps->setAccessible(true);
        $caps = $rmCaps->invoke($inst, $conn);
        $rmAdapt = new ReflectionMethod($inst, "adaptSqlStatementForInstaller");
        $rmAdapt->setAccessible(true);

        $createSrc = "CREATE TABLE `' . $tblCompat . '` (`id` INT PRIMARY KEY, `txt` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $insertEmoji = "INSERT INTO `' . $tblCompat . '` (`id`, `txt`) VALUES (1, \'Hello 🚀 COLLATE=utf8mb4_0900_ai_ci\')";
        $insertLatin = "INSERT INTO `' . $tblCompat . '` (`id`, `txt`) VALUES (2, \'Hello Café\')";

        // Verify INSERT literal is untouched by adaptSqlStatementForInstaller
        $wIns = [];
        $adaptedIns = $rmAdapt->invokeArgs($inst, [$insertEmoji, $caps, "latin1", "latin1_swedish_ci", &$wIns]);
        $insertUntouched = ($adaptedIns === $insertEmoji);

        // Case A: utf8mb4 -> utf8mb4 with emoji
        $w4 = [];
        $ddl4 = $rmAdapt->invokeArgs($inst, [$createSrc, $caps, "utf8mb4", "utf8mb4_unicode_ci", &$w4]);
        $conn->set_charset("utf8mb4");
        $conn->query("DROP TABLE IF EXISTS `' . $tblCompat . '`");
        $ok4 = $conn->query($ddl4) && $conn->query($insertEmoji);
        $res4 = $ok4 ? $conn->query("SELECT `txt` FROM `' . $tblCompat . '` WHERE `id` = 1") : false;
        $row4 = $res4 ? $res4->fetch_assoc() : null;
        $emojiRoundtrip = ($row4 && $row4["txt"] === "Hello 🚀 COLLATE=utf8mb4_0900_ai_ci");

        // Case B: utf8mb4 emoji -> latin1 under utf8mb4 connection + STRICT_TRANS_TABLES fails explicitly (Error 1366)
        $wL = [];
        $ddlL = $rmAdapt->invokeArgs($inst, [$createSrc, $caps, "latin1", "latin1_swedish_ci", &$wL]);
        $conn->set_charset("utf8mb4");
        $conn->query("SET SESSION sql_mode = \'STRICT_TRANS_TABLES\'");
        $conn->query("DROP TABLE IF EXISTS `' . $tblCompat . '`");
        $conn->query($ddlL);
        $emojiLatinOk = @$conn->query($insertEmoji);
        $emojiLatinErrno = $conn->errno;

        // Case C: compatible downgrade (ASCII/Latin1 text -> latin1) succeeds
        $compatLatinOk = (bool) $conn->query($insertLatin);
        $conn->query("DROP TABLE IF EXISTS `' . $tblCompat . '`");
        $conn->close();

        echo json_encode([
            "insert_untouched"  => $insertUntouched,
            "emoji_roundtrip"   => $emojiRoundtrip,
            "emoji_latin_fail"  => ($emojiLatinOk === false && $emojiLatinErrno === 1366),
            "compat_latin_ok"   => $compatLatinOk,
        ]);
    ');
    $cOut = [];
    $cCode = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($convHarness), $cOut, $cCode);
    $cJson = json_decode(implode("\n", $cOut), true);
    $assert(
        'P03_26_emoji_utf8mb4_succeeds_and_emoji_into_latin1_fails_explicitly',
        $cCode === 0
        && is_array($cJson)
        && !empty($cJson['insert_untouched'])
        && !empty($cJson['emoji_roundtrip'])
        && !empty($cJson['emoji_latin_fail'])
        && !empty($cJson['compat_latin_ok'])
    );

    // P03.27: Pre-deployment conservative charset classification & confirmation gate + wp-config DB_CHARSET/DB_COLLATE
    $assert(
        'P03_27_lossy_warning_confirmation_gate_and_wpconfig_charset',
        strpos($tplSrc, 'Confirm Lossy Charset Conversion & Deployment') !== false
        && strpos($tplSrc, 'Confirm Charset Override & Deployment') !== false
        && strpos($tplSrc, 'classifyCharsetConversion') !== false
        && strpos($tplSrc, "convClass === 'lossy'") !== false
        && strpos($tplSrc, "convClass === 'unknown'") !== false
        && strpos($tplSrc, 'showConfirmModal') !== false
        && strpos($tplSrc, 'STRICT_TRANS_TABLES') !== false
        && strpos($tplSrc, "'DB_CHARSET' => !empty(\$creds['charset'])") !== false
        && strpos($tplSrc, "'DB_COLLATE' => !empty(\$creds['collation'])") !== false
        && strpos($tplSrc, 'transformWpConfigContents(') !== false
    );

    // P03.28: Multi-row INSERT & partial restore safety across InnoDB and MyISAM
    $multiHarness = $tmpRoot . '/multi_harness.php';
    file_put_contents($multiHarness, '<?php
        mysqli_report(MYSQLI_REPORT_OFF);
        $conn = new mysqli(' . var_export(DB_HOST, true) . ', ' . var_export(DB_USER, true) . ', ' . var_export(DB_PASSWORD, true) . ', ' . var_export(DB_NAME, true) . ');
        $conn->set_charset("utf8mb4");
        $conn->query("SET SESSION sql_mode = \'STRICT_TRANS_TABLES\'");

        $tInno = "' . $tblCompat . '_inno";
        $tMyIsam = "' . $tblCompat . '_myisam";
        $conn->query("DROP TABLE IF EXISTS `{$tInno}`, `{$tMyIsam}`");

        // InnoDB: prior committed INSERT persists; failed multi-row INSERT rolls back atomically (0 new rows)
        $conn->query("CREATE TABLE `{$tInno}` (`id` INT PRIMARY KEY, `txt` VARCHAR(50)) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci");
        $innoOkAll = $conn->query("INSERT INTO `{$tInno}` VALUES (10, \'alpha\'), (11, \'beta\')");
        $innoFailEmoji = @$conn->query("INSERT INTO `{$tInno}` VALUES (1, \'ok1\'), (2, \'🚀\')");
        $innoErrno = $conn->errno;
        $innoCount = (int) $conn->query("SELECT COUNT(*) FROM `{$tInno}`")->fetch_row()[0];

        // MyISAM: under STRICT_ALL_TABLES, failed multi-row INSERT fails with 1366 and leaves partial row id=1 before failing on id=2
        $conn->query("SET SESSION sql_mode = \'STRICT_TRANS_TABLES,STRICT_ALL_TABLES\'");
        $conn->query("CREATE TABLE `{$tMyIsam}` (`id` INT PRIMARY KEY, `txt` VARCHAR(50)) ENGINE=MyISAM DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci");
        $myisamOkAll = $conn->query("INSERT INTO `{$tMyIsam}` VALUES (10, \'alpha\'), (11, \'beta\')");
        $myisamFailEmoji = @$conn->query("INSERT INTO `{$tMyIsam}` VALUES (1, \'ok1\'), (2, \'🚀\')");
        $myisamErrno = $conn->errno;
        $myisamCount = (int) $conn->query("SELECT COUNT(*) FROM `{$tMyIsam}`")->fetch_row()[0];

        $conn->query("DROP TABLE IF EXISTS `{$tInno}`, `{$tMyIsam}`");
        $conn->close();

        echo json_encode([
            "inno_ok_all"       => (bool) $innoOkAll,
            "inno_fail_emoji"   => ($innoFailEmoji === false && $innoErrno === 1366 && $innoCount === 2),
            "myisam_ok_all"     => (bool) $myisamOkAll,
            "myisam_partial"    => ($myisamFailEmoji === false && $myisamErrno === 1366 && ($myisamCount === 2 || $myisamCount === 3)),
        ]);
    ');
    $mOut = [];
    $mCode = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($multiHarness), $mOut, $mCode);
    $mJson = json_decode(implode("\n", $mOut), true);

    // Also verify SqlImporter::executeSlice() fails cleanly without retrying a failing multi-row INSERT
    $multiFailSql = $tmpRoot . '/multi_fail.sql';
    $wpdb->query("DROP TABLE IF EXISTS `{$tblCompat}`");
    file_put_contents(
        $multiFailSql,
        "CREATE TABLE `{$tblCompat}` (`id` INT PRIMARY KEY, `txt` VARCHAR(50) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=latin1;\n"
        . "INSERT INTO `{$tblCompat}` VALUES (1, 'prior');\n"
        . "INSERT INTO `{$tblCompat}` (`id`, `nonexistent_col`) VALUES (2, 'ok2'), (3, 'fail3');\n"
    );
    $multiImpRes = SqlImporter::executeSlice($multiFailSql, [], 15.0, 'p2_multi');
    $priorRowCount = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$tblCompat}`");

    $assert(
        'P03_28_multirow_insert_innodb_myisam_and_partial_restore_behavior',
        $mCode === 0
        && is_array($mJson)
        && !empty($mJson['inno_ok_all'])
        && !empty($mJson['inno_fail_emoji'])
        && !empty($mJson['myisam_ok_all'])
        && !empty($mJson['myisam_partial'])
        && ($multiImpRes['success'] ?? true) === false
        && !empty($multiImpRes['error'])
        && $priorRowCount === 1,
        'mCode=' . $mCode . ' mJson=' . json_encode($mJson) . ' impSuccess=' . var_export($multiImpRes['success'] ?? null, true) . ' prior=' . $priorRowCount
    );
} catch (\Throwable $e) {
    echo '[ERROR] Uncaught exception: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . PHP_EOL;
    $failed++;
} finally {
    foreach ($createdTables as $t) {
        $wpdb->query("DROP TABLE IF EXISTS `{$t}`");
    }
    $items = @scandir($tmpRoot);
    if (is_array($items)) {
        foreach (array_diff($items, ['.', '..']) as $it) {
            @unlink($tmpRoot . '/' . $it);
        }
    }
    @rmdir($tmpRoot);
}

echo "SUMMARY: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
