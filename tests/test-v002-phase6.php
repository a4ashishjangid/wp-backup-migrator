<?php
/**
 * WP Backup & Migrator - v0.0.2 Phase 6 Tests (GitHub Releases Automatic Updates)
 *
 * Run via: wp eval-file wp-content/plugins/wp-backup-migrator/tests/test-v002-phase6.php
 */

namespace WBM\Tests;

use WBM\Core\GitHubUpdater;
use WP_Error;
use ZipArchive;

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

$tempFiles = [];
$tempDirs  = [];

$makeZip = static function (array $entries) use (&$tempFiles): string {
    $path = wp_tempnam('wbm_p6_zip_');
    @unlink($path);
    $path .= '.zip';
    $tempFiles[] = $path;
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($entries as $entryName => $content) {
        if (substr($entryName, -1) === '/') {
            $zip->addEmptyDir($entryName);
        } else {
            $zip->addFromString($entryName, $content);
        }
    }
    $zip->close();
    return $path;
};

try {
    delete_site_transient(GitHubUpdater::CACHE_TRANSIENT_KEY);

    // =========================================================================
    // 1. STABLE RELEASE DETECTION & DRAFT / PRERELEASE EXCLUSION
    // =========================================================================
    $releasesPayload = [
        [
            'tag_name'     => 'v0.0.5',
            'draft'        => true,
            'prerelease'   => false,
            'html_url'     => 'https://github.com/a4ashishjangid/wp-backup-migrator/releases/tag/v0.0.5',
            'published_at' => '2026-12-10T10:00:00Z',
            'body'         => 'Draft release',
            'assets'       => [
                ['name' => 'wp-backup-migrator-0.0.5.zip', 'browser_download_url' => 'https://github.com/a4ashishjangid/wp-backup-migrator/releases/download/v0.0.5/wp-backup-migrator-0.0.5.zip'],
            ],
        ],
        [
            'tag_name'     => 'v0.0.4-rc1',
            'draft'        => false,
            'prerelease'   => true,
            'html_url'     => 'https://github.com/a4ashishjangid/wp-backup-migrator/releases/tag/v0.0.4-rc1',
            'published_at' => '2026-12-09T10:00:00Z',
            'body'         => 'Prerelease',
            'assets'       => [
                ['name' => 'wp-backup-migrator-0.0.4-rc1.zip', 'browser_download_url' => 'https://github.com/a4ashishjangid/wp-backup-migrator/releases/download/v0.0.4-rc1/wp-backup-migrator-0.0.4-rc1.zip'],
            ],
        ],
        [
            'tag_name'     => 'v0.0.3',
            'draft'        => false,
            'prerelease'   => false,
            'html_url'     => 'https://github.com/a4ashishjangid/wp-backup-migrator/releases/tag/v0.0.3',
            'published_at' => '2026-12-08T10:00:00Z',
            'body'         => "Fixed bugs\nImproved reliability",
            'assets'       => [
                ['name' => 'wp-backup-migrator-0.0.3.zip', 'browser_download_url' => 'https://github.com/a4ashishjangid/wp-backup-migrator/releases/download/v0.0.3/wp-backup-migrator-0.0.3.zip'],
            ],
        ],
    ];

    $apiCalls = 0;
    $updater = new GitHubUpdater(
        'wp-backup-migrator/wp-backup-migrator.php',
        '0.0.2',
        static function (string $url, array $args) use (&$apiCalls, $releasesPayload) {
            $apiCalls++;
            return [
                'response' => ['code' => 200, 'message' => 'OK'],
                'body'     => wp_json_encode($releasesPayload),
            ];
        }
    );

    $best = $updater->getLatestRelease(true);
    $assert(
        'P06_01_stable_release_detected',
        is_array($best)
        && $best['version'] === '0.0.3'
        && $best['asset_name'] === 'wp-backup-migrator-0.0.3.zip'
        && $best['package'] === 'https://github.com/a4ashishjangid/wp-backup-migrator/releases/download/v0.0.3/wp-backup-migrator-0.0.3.zip'
    );
    $assert(
        'P06_02_draft_and_prerelease_excluded',
        is_array($best) && $best['version'] === '0.0.3'
    );

    // =========================================================================
    // 2. CACHE HIT & CACHE EXPIRATION
    // =========================================================================
    $callsBeforeCacheHit = $apiCalls;
    $cachedBest = $updater->getLatestRelease(false);
    $cacheHitOk = ($apiCalls === $callsBeforeCacheHit) && is_array($cachedBest) && $cachedBest['version'] === '0.0.3';

    delete_site_transient(GitHubUpdater::CACHE_TRANSIENT_KEY);
    $refreshedBest = $updater->getLatestRelease(false);
    $cacheExpireOk = ($apiCalls === $callsBeforeCacheHit + 1) && is_array($refreshedBest) && $refreshedBest['version'] === '0.0.3';

    $assert('P06_03_cache_hit_and_cache_expiration', $cacheHitOk && $cacheExpireOk);

    // =========================================================================
    // 3. MISSING ASSET & NO ZIPBALL FALLBACK (v0.0.1 CONVENTION)
    // =========================================================================
    $noAssetUpdater = new GitHubUpdater(
        'wp-backup-migrator/wp-backup-migrator.php',
        '0.0.1',
        static function () {
            return [
                'response' => ['code' => 200, 'message' => 'OK'],
                'body'     => wp_json_encode([
                    [
                        'tag_name'    => 'v0.0.2',
                        'draft'       => false,
                        'prerelease'  => false,
                        'zipball_url' => 'https://api.github.com/repos/a4ashishjangid/wp-backup-migrator/zipball/v0.0.2',
                        'assets'      => [
                            ['name' => 'wp-backup-migrator.zip', 'browser_download_url' => 'https://github.com/a4ashishjangid/wp-backup-migrator/releases/download/v0.0.2/wp-backup-migrator.zip'],
                        ],
                    ],
                ]),
            ];
        }
    );
    delete_site_transient(GitHubUpdater::CACHE_TRANSIENT_KEY);
    $assert('P06_04_missing_or_mismatched_asset_never_falls_back_to_zipball', $noAssetUpdater->getLatestRelease(true) === null);

    // =========================================================================
    // 4. VERSION COMPARISON & NEWER INSTALLED VERSION PROTECTION
    // =========================================================================
    delete_site_transient(GitHubUpdater::CACHE_TRANSIENT_KEY);
    $newerInstalledUpdater = new GitHubUpdater(
        'wp-backup-migrator/wp-backup-migrator.php',
        '0.0.4',
        static function () use ($releasesPayload) {
            return [
                'response' => ['code' => 200, 'message' => 'OK'],
                'body'     => wp_json_encode($releasesPayload),
            ];
        }
    );
    $tNewer = (object) [
        'checked'   => ['wp-backup-migrator/wp-backup-migrator.php' => '0.0.4', 'other-plugin/other.php' => '1.0.0'],
        'response'  => ['other-plugin/other.php' => (object) ['new_version' => '1.1.0']],
        'no_update' => [],
    ];
    $tNewerOut = $newerInstalledUpdater->filterUpdateTransient($tNewer);
    $assert(
        'P06_05_newer_installed_version_not_downgraded',
        !isset($tNewerOut->response['wp-backup-migrator/wp-backup-migrator.php'])
        && isset($tNewerOut->no_update['wp-backup-migrator/wp-backup-migrator.php'])
        && isset($tNewerOut->response['other-plugin/other.php'])
    );

    // =========================================================================
    // 5. WORDPRESS UPDATE TRANSIENT & PLUGIN INFORMATION MODAL + PRESERVATION
    // =========================================================================
    $tUpdate = (object) [
        'checked'   => ['wp-backup-migrator/wp-backup-migrator.php' => '0.0.2', 'other-plugin/other.php' => '1.0.0'],
        'response'  => ['other-plugin/other.php' => (object) ['new_version' => '1.2.0', 'slug' => 'other-plugin']],
        'no_update' => ['third-plugin/third.php' => (object) ['new_version' => '2.0.0']],
    ];
    $tUpdateOut = $updater->filterUpdateTransient($tUpdate);
    $wbmResp = $tUpdateOut->response['wp-backup-migrator/wp-backup-migrator.php'] ?? null;
    $modalInfo = $updater->filterPluginsApi(false, 'plugin_information', (object) ['slug' => 'wp-backup-migrator']);
    $otherModal = $updater->filterPluginsApi('keep_me', 'plugin_information', (object) ['slug' => 'other-plugin']);

    $assert(
        'P06_06_update_transient_modal_and_unrelated_plugins_preserved',
        is_object($wbmResp)
        && $wbmResp->new_version === '0.0.3'
        && $wbmResp->slug === 'wp-backup-migrator'
        && $wbmResp->plugin === 'wp-backup-migrator/wp-backup-migrator.php'
        && strpos($wbmResp->package, 'wp-backup-migrator-0.0.3.zip') !== false
        && ($tUpdateOut->response['other-plugin/other.php']->new_version ?? '') === '1.2.0'
        && ($tUpdateOut->no_update['third-plugin/third.php']->new_version ?? '') === '2.0.0'
        && is_object($modalInfo)
        && $modalInfo->version === '0.0.3'
        && !empty($modalInfo->sections['changelog'])
        && $otherModal === 'keep_me'
    );

    // =========================================================================
    // 6. INVALID API RESPONSE, TIMEOUT & RATE-LIMIT HANDLING
    // =========================================================================
    $errorModes = [
        'timeout'    => new WP_Error('http_request_failed', 'cURL error 28: Operation timed out'),
        'rate_limit' => ['response' => ['code' => 429, 'message' => 'Too Many Requests'], 'body' => '{"message":"API rate limit exceeded"}'],
        'malformed'  => ['response' => ['code' => 200, 'message' => 'OK'], 'body' => '{not-valid-json'],
    ];
    $allErrorsSafe = true;
    foreach ($errorModes as $mode => $mockResp) {
        delete_site_transient(GitHubUpdater::CACHE_TRANSIENT_KEY);
        $errUpdater = new GitHubUpdater(
            'wp-backup-migrator/wp-backup-migrator.php',
            '0.0.2',
            static function () use ($mockResp) {
                return $mockResp;
            }
        );
        if ($errUpdater->getLatestRelease(true) !== null) {
            $allErrorsSafe = false;
        }
    }
    $assert('P06_07_timeout_rate_limit_and_malformed_api_handled_gracefully', $allErrorsSafe);

    // =========================================================================
    // 7. STRICT HOST VALIDATION & REDIRECT HOST VALIDATION
    // =========================================================================
    $hostChecksOk = $updater->isAllowedDownloadUrl('https://github.com/a4ashishjangid/wp-backup-migrator/releases/download/v0.0.3/wp-backup-migrator-0.0.3.zip')
        && $updater->isAllowedDownloadUrl('https://objects.githubusercontent.com/github-production-release-asset/foo.zip')
        && $updater->isAllowedDownloadUrl('https://release-assets.githubusercontent.com/foo.zip')
        && $updater->isAllowedDownloadUrl('https://api.github.com/repos/a4ashishjangid/wp-backup-migrator/releases')
        && !$updater->isAllowedDownloadUrl('http://github.com/a4ashishjangid/wp-backup-migrator/releases/download/v0.0.3/wp-backup-migrator-0.0.3.zip')
        && !$updater->isAllowedDownloadUrl('https://evil.example.com/wp-backup-migrator-0.0.3.zip')
        && !$updater->isAllowedDownloadUrl('https://user:pass@github.com/foo.zip');

    // Test redirect to untrusted host is blocked
    $badRedirectUpdater = new GitHubUpdater(
        'wp-backup-migrator/wp-backup-migrator.php',
        '0.0.2',
        static function () {
            return [
                'response' => ['code' => 302, 'message' => 'Found'],
                'headers'  => ['location' => 'https://evil.example.com/payload.zip'],
                'body'     => '',
            ];
        }
    );
    $badRedirRes = $badRedirectUpdater->downloadAndValidatePackage('https://github.com/a4ashishjangid/wp-backup-migrator/releases/download/v0.0.3/wp-backup-migrator-0.0.3.zip');

    // Test valid redirect to objects.githubusercontent.com + valid ZIP download
    $validZipPath = $makeZip([
        'wp-backup-migrator/' => '',
        'wp-backup-migrator/wp-backup-migrator.php' => "<?php\n/* Plugin Name: WP Backup & Migrator */\n",
    ]);
    $goodRedirectUpdater = new GitHubUpdater(
        'wp-backup-migrator/wp-backup-migrator.php',
        '0.0.2',
        static function (string $url, array $args) use ($validZipPath) {
            if (strpos($url, 'https://github.com/') === 0) {
                return [
                    'response' => ['code' => 302, 'message' => 'Found'],
                    'headers'  => ['location' => 'https://objects.githubusercontent.com/asset-123/wp-backup-migrator-0.0.3.zip'],
                    'body'     => '',
                ];
            }
            if (!empty($args['filename'])) {
                copy($validZipPath, $args['filename']);
            }
            return [
                'response' => ['code' => 200, 'message' => 'OK'],
                'body'     => '',
            ];
        }
    );
    $goodRedirRes = $goodRedirectUpdater->downloadAndValidatePackage('https://github.com/a4ashishjangid/wp-backup-migrator/releases/download/v0.0.3/wp-backup-migrator-0.0.3.zip');
    if (is_string($goodRedirRes) && file_exists($goodRedirRes)) {
        @unlink($goodRedirRes);
    }

    $assert(
        'P06_08_strict_host_and_redirect_validation',
        $hostChecksOk
        && is_wp_error($badRedirRes)
        && $badRedirRes->get_error_code() === 'wbm_invalid_redirect_host'
        && is_string($goodRedirRes)
    );

    // =========================================================================
    // 8. PACKAGING VALIDATION (VALID ROOT, WRONG ROOT, MISSING ENTRY, TRAVERSAL)
    // =========================================================================
    $wrongRootZip = $makeZip([
        'a4ashishjangid-wp-backup-migrator-deadbeef/wp-backup-migrator.php' => "<?php\n",
    ]);
    $missingEntryZip = $makeZip([
        'wp-backup-migrator/readme.txt' => "=== WP Backup & Migrator ===\n",
    ]);
    $traversalZip = $makeZip([
        'wp-backup-migrator/wp-backup-migrator.php' => "<?php\n",
        'wp-backup-migrator/../evil.php' => "<?php\n",
    ]);

    $assert(
        'P06_09_package_zip_root_and_entry_validation',
        $updater->validatePackageZip($validZipPath) === true
        && is_wp_error($updater->validatePackageZip($wrongRootZip))
        && is_wp_error($updater->validatePackageZip($missingEntryZip))
        && is_wp_error($updater->validatePackageZip($traversalZip))
    );

    // Source selection check (no rename workaround for foreign folders)
    $wrongSourceDir = sys_get_temp_dir() . '/wbm_p6_wrong_' . bin2hex(random_bytes(3));
    mkdir($wrongSourceDir, 0755, true);
    $tempDirs[] = $wrongSourceDir;
    $srcSelErr = $updater->filterUpgraderSourceSelection($wrongSourceDir, dirname($wrongSourceDir), null, ['plugin' => 'wp-backup-migrator/wp-backup-migrator.php']);
    $assert(
        'P06_10_upgrader_source_selection_rejects_foreign_root_without_renaming',
        is_wp_error($srcSelErr) && $srcSelErr->get_error_code() === 'wbm_invalid_package_root'
    );

    // =========================================================================
    // 9. RELATIVE REDIRECT RESOLUTION, EXCESSIVE REDIRECTS, SYMLINKS & DUPLICATES
    // =========================================================================
    $relRedirectUpdater = new GitHubUpdater(
        'wp-backup-migrator/wp-backup-migrator.php',
        '0.0.2',
        static function (string $url, array $args) use ($validZipPath) {
            if ($url === 'https://github.com/a4ashishjangid/wp-backup-migrator/releases/download/v0.0.3/start.zip') {
                return [
                    'response' => ['code' => 302, 'message' => 'Found'],
                    'headers'  => ['location' => '/a4ashishjangid/wp-backup-migrator/releases/download/v0.0.3/wp-backup-migrator-0.0.3.zip'],
                    'body'     => '',
                ];
            }
            if (!empty($args['filename'])) {
                copy($validZipPath, $args['filename']);
            }
            return ['response' => ['code' => 200, 'message' => 'OK'], 'body' => ''];
        }
    );
    $relRedirRes = $relRedirectUpdater->downloadAndValidatePackage('https://github.com/a4ashishjangid/wp-backup-migrator/releases/download/v0.0.3/start.zip');
    if (is_string($relRedirRes) && file_exists($relRedirRes)) {
        @unlink($relRedirRes);
    }

    $loopUpdater = new GitHubUpdater(
        'wp-backup-migrator/wp-backup-migrator.php',
        '0.0.2',
        static function (string $url) {
            return [
                'response' => ['code' => 302, 'message' => 'Found'],
                'headers'  => ['location' => $url],
                'body'     => '',
            ];
        }
    );
    $loopRes = $loopUpdater->downloadAndValidatePackage('https://github.com/a4ashishjangid/wp-backup-migrator/releases/download/v0.0.3/wp-backup-migrator-0.0.3.zip');

    $assert(
        'P06_12_relative_redirect_resolved_and_redirect_loop_rejected',
        is_string($relRedirRes)
        && is_wp_error($loopRes)
        && $loopRes->get_error_code() === 'wbm_too_many_redirects'
    );

    // Duplicate entry, backslash entry, and Unix symlink entry rejection
    $dupZip = wp_tempnam('wbm_p6_dup_');
    @unlink($dupZip);
    $dupZip .= '.zip';
    $tempFiles[] = $dupZip;
    $zDup = new ZipArchive();
    $zDup->open($dupZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zDup->addFromString('wp-backup-migrator/wp-backup-migrator.php', "<?php\n");
    $zDup->addFromString('wp-backup-migrator/WP-BACKUP-MIGRATOR.PHP', "<?php\n");
    $zDup->close();

    $symlinkZip = wp_tempnam('wbm_p6_sym_');
    @unlink($symlinkZip);
    $symlinkZip .= '.zip';
    $tempFiles[] = $symlinkZip;
    $zSym = new ZipArchive();
    $zSym->open($symlinkZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zSym->addFromString('wp-backup-migrator/wp-backup-migrator.php', "<?php\n");
    $zSym->addFromString('wp-backup-migrator/link', '/etc/passwd');
    $zSym->setExternalAttributesName('wp-backup-migrator/link', ZipArchive::OPSYS_UNIX, (0120777 << 16));
    $zSym->close();

    $backslashZip = $makeZip([
        'wp-backup-migrator/wp-backup-migrator.php' => "<?php\n",
        'wp-backup-migrator\\sub\\evil.php'        => "<?php\n",
    ]);

    $dupRes = $updater->validatePackageZip($dupZip);
    $symRes = $updater->validatePackageZip($symlinkZip);
    $bsRes  = $updater->validatePackageZip($backslashZip);
    $assert(
        'P06_13_zip_rejects_duplicates_symlinks_and_backslashes',
        is_wp_error($dupRes) && $dupRes->get_error_code() === 'wbm_duplicate_zip_entry'
        && is_wp_error($symRes) && $symRes->get_error_code() === 'wbm_symlink_zip_entry'
        && is_wp_error($bsRes) && $bsRes->get_error_code() === 'wbm_unsafe_zip_entry'
    );

    // =========================================================================
    // 10. REAL WORDPRESS PLUGIN_UPGRADER DOWNLOAD & UNPACK INTEGRATION
    // =========================================================================
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
    WP_Filesystem();

    // Build a temporary production ZIP from real plugin entry + readme
    $realProdZip = $makeZip([
        'wp-backup-migrator/' => '',
        'wp-backup-migrator/wp-backup-migrator.php' => file_get_contents(WBM_PLUGIN_DIR . 'wp-backup-migrator.php'),
        'wp-backup-migrator/readme.txt' => file_get_contents(WBM_PLUGIN_DIR . 'readme.txt'),
    ]);

    $upgraderMock = new GitHubUpdater(
        'wp-backup-migrator/wp-backup-migrator.php',
        '0.0.2',
        static function (string $url, array $args) use ($realProdZip) {
            if (!empty($args['filename'])) {
                copy($realProdZip, $args['filename']);
            }
            return ['response' => ['code' => 200, 'message' => 'OK'], 'body' => ''];
        }
    );
    add_filter('upgrader_pre_download', [$upgraderMock, 'filterUpgraderPreDownload'], 5, 4);
    add_filter('upgrader_source_selection', [$upgraderMock, 'filterUpgraderSourceSelection'], 5, 4);

    $skin = new \Automatic_Upgrader_Skin();
    $wpUpgrader = new \Plugin_Upgrader($skin);
    $hookExtra = ['plugin' => 'wp-backup-migrator/wp-backup-migrator.php', 'type' => 'plugin', 'action' => 'update'];
    $pkgUrl = 'https://github.com/a4ashishjangid/wp-backup-migrator/releases/download/v0.0.3/wp-backup-migrator-0.0.3.zip';

    $downloaded = $wpUpgrader->download_package($pkgUrl, false, $hookExtra);
    $unpacked   = is_string($downloaded) ? $wpUpgrader->unpack_package($downloaded, true) : $downloaded;
    $selected   = is_string($unpacked) ? apply_filters('upgrader_source_selection', trailingslashit($unpacked) . 'wp-backup-migrator/', $unpacked, $wpUpgrader, $hookExtra) : $unpacked;

    remove_filter('upgrader_pre_download', [$upgraderMock, 'filterUpgraderPreDownload'], 5);
    remove_filter('upgrader_source_selection', [$upgraderMock, 'filterUpgraderSourceSelection'], 5);

    $upgraderOk = is_string($downloaded)
        && is_string($unpacked)
        && is_string($selected)
        && basename(untrailingslashit($selected)) === 'wp-backup-migrator'
        && file_exists(trailingslashit($selected) . 'wp-backup-migrator.php');

    if (is_string($unpacked) && is_dir($unpacked)) {
        global $wp_filesystem;
        if ($wp_filesystem) {
            $wp_filesystem->delete($unpacked, true);
        }
    }

    $assert('P06_14_real_plugin_upgrader_download_unpack_and_source_selection', $upgraderOk);

    // =========================================================================
    // 11. LIVE GITHUB REPOSITORY CHECK (v0.0.1 HAS NO ASSET -> NO UPDATE OFFERED)
    // =========================================================================
    delete_site_transient(GitHubUpdater::CACHE_TRANSIENT_KEY);
    $liveUpdater = new GitHubUpdater();
    $liveRelease = $liveUpdater->getLatestRelease(true);
    $assert(
        'P06_11_live_github_v001_offers_no_update_without_error',
        $liveRelease === null
    );

    // =========================================================================
    // 12. ZIP RESOURCE EXHAUSTION & METADATA CHECKS
    // =========================================================================
    // P06_15: Excessive entry count
    $manyEntries = ['wp-backup-migrator/wp-backup-migrator.php' => "<?php\n"];
    for ($e = 1; $e <= 12; $e++) {
        $manyEntries["wp-backup-migrator/f{$e}.txt"] = 'x';
    }
    $manyZip = $makeZip($manyEntries);
    $manyRes = $updater->validatePackageZip($manyZip, ['max_entries' => 10]);
    $assert(
        'P06_15_zip_rejects_excessive_entry_count',
        is_wp_error($manyRes) && $manyRes->get_error_code() === 'wbm_too_many_zip_entries'
    );

    // P06_16: Excessive total uncompressed size
    $totalZip = $makeZip([
        'wp-backup-migrator/wp-backup-migrator.php' => str_repeat('a', 600),
        'wp-backup-migrator/data.txt'              => str_repeat('b', 600),
    ]);
    $totalRes = $updater->validatePackageZip($totalZip, ['max_total_bytes' => 1000, 'max_entry_bytes' => 1000]);
    $assert(
        'P06_16_zip_rejects_excessive_total_uncompressed_size',
        is_wp_error($totalRes) && $totalRes->get_error_code() === 'wbm_zip_uncompressed_too_large'
    );

    // P06_17: Oversized individual entry
    $bigEntryZip = $makeZip([
        'wp-backup-migrator/wp-backup-migrator.php' => "<?php\n",
        'wp-backup-migrator/huge.bin'              => str_repeat('z', 2000),
    ]);
    $bigEntryRes = $updater->validatePackageZip($bigEntryZip, ['max_entry_bytes' => 1500]);
    $assert(
        'P06_17_zip_rejects_oversized_individual_entry',
        is_wp_error($bigEntryRes) && $bigEntryRes->get_error_code() === 'wbm_zip_entry_too_large'
    );

    // P06_18: Suspicious compression ratio (real 2 MiB zeros -> ~2 KB, > 100:1 against default limits)
    $bombZip = $makeZip([
        'wp-backup-migrator/wp-backup-migrator.php' => "<?php\n",
        'wp-backup-migrator/zeros.bin'             => str_repeat("\0", 2097152),
    ]);
    $bombRes = $updater->validatePackageZip($bombZip);
    $assert(
        'P06_18_zip_rejects_suspicious_compression_ratio',
        is_wp_error($bombRes) && $bombRes->get_error_code() === 'wbm_suspicious_compression_ratio'
    );

    // P06_19: Normal production-like package (actual PHP + readme + includes) accepted under default limits
    $prodLikeZip = wp_tempnam('wbm_p6_prod_');
    @unlink($prodLikeZip);
    $prodLikeZip .= '.zip';
    $tempFiles[] = $prodLikeZip;
    $zProd = new ZipArchive();
    $zProd->open($prodLikeZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zProd->addEmptyDir('wp-backup-migrator/');
    $zProd->addFile(WBM_PLUGIN_DIR . 'wp-backup-migrator.php', 'wp-backup-migrator/wp-backup-migrator.php');
    $zProd->addFile(WBM_PLUGIN_DIR . 'readme.txt', 'wp-backup-migrator/readme.txt');
    $zProd->addFile(WBM_PLUGIN_DIR . 'uninstall.php', 'wp-backup-migrator/uninstall.php');
    $incIter = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator(WBM_PLUGIN_DIR . 'includes', \FilesystemIterator::SKIP_DOTS)
    );
    foreach ($incIter as $fInfo) {
        if ($fInfo->isFile()) {
            $rel = str_replace('\\', '/', substr($fInfo->getPathname(), strlen(WBM_PLUGIN_DIR)));
            $zProd->addFile($fInfo->getPathname(), 'wp-backup-migrator/' . $rel);
        }
    }
    $zProd->close();
    $assert(
        'P06_19_zip_accepts_normal_production_package',
        $updater->validatePackageZip($prodLikeZip) === true
    );
} catch (\Throwable $e) {
    echo '[ERROR] Uncaught exception: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . PHP_EOL;
    $failed++;
} finally {
    delete_site_transient(GitHubUpdater::CACHE_TRANSIENT_KEY);
    foreach ($tempFiles as $f) {
        if (file_exists($f)) {
            @unlink($f);
        }
    }
    foreach ($tempDirs as $d) {
        if (is_dir($d)) {
            @rmdir($d);
        }
    }
}

echo "SUMMARY: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
