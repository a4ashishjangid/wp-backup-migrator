<?php

namespace WBM\Core;

use WP_Error;
use ZipArchive;

defined('ABSPATH') || exit;

/**
 * WordPress-native GitHub Releases automatic updater for WP Backup & Migrator.
 *
 * Integrates with WordPress's native plugin update transient and plugin
 * information modal without adding custom update dashboards or credentials.
 */
class GitHubUpdater
{
    /**
     * GitHub repository owner/name slug.
     */
    const GITHUB_REPO = 'a4ashishjangid/wp-backup-migrator';

    /**
     * Plugin slug.
     */
    const PLUGIN_SLUG = 'wp-backup-migrator';

    /**
     * Site transient key for cached GitHub release metadata.
     */
    const CACHE_TRANSIENT_KEY = 'wbm_github_release_cache';

    /**
     * Cache TTL for successful GitHub API lookups (6 hours).
     */
    const CACHE_TTL_SUCCESS = 21600;

    /**
     * Cache TTL for failed/rate-limited/empty GitHub API lookups (15 minutes).
     */
    const CACHE_TTL_FAILURE = 900;

    /**
     * Maximum HTTP redirect hops followed during package download.
     */
    const MAX_REDIRECTS = 5;

    /**
     * Maximum allowed downloaded ZIP file size (50 MiB; current plugin is ~1 MiB compressed).
     */
    const MAX_ARCHIVE_BYTES = 52428800;

    /**
     * Maximum allowed entries in update ZIP (current plugin has ~110 entries).
     */
    const MAX_ZIP_ENTRIES = 5000;

    /**
     * Maximum uncompressed size for a single ZIP entry (25 MiB; largest current file is < 1 MiB).
     */
    const MAX_ENTRY_BYTES = 26214400;

    /**
     * Maximum aggregate uncompressed size across all ZIP entries (150 MiB; current plugin is ~2.78 MiB).
     */
    const MAX_UNCOMPRESSED_BYTES = 157286400;

    /**
     * Maximum allowed compression ratio (uncompressed / compressed) for entries >= RATIO_CHECK_MIN_BYTES.
     */
    const MAX_COMPRESSION_RATIO = 100;

    /**
     * Minimum uncompressed entry size (64 KiB) before compression ratio threshold is enforced.
     */
    const RATIO_CHECK_MIN_BYTES = 65536;

    /**
     * Allowed hosts for GitHub API and release asset downloads.
     *
     * @var string[]
     */
    const ALLOWED_HOSTS = [
        'api.github.com',
        'github.com',
        'release-assets.githubusercontent.com',
        'objects.githubusercontent.com',
    ];

    /**
     * Plugin basename (e.g. wp-backup-migrator/wp-backup-migrator.php).
     *
     * @var string
     */
    private $pluginBasename;

    /**
     * Current installed plugin version.
     *
     * @var string
     */
    private $currentVersion;

    /**
     * Optional injectable HTTP requester for deterministic testing.
     *
     * Signature: function(string $url, array $args): array|WP_Error
     *
     * @var callable|null
     */
    private $httpRequester;

    /**
     * Constructor.
     *
     * @param string|null   $pluginBasename Plugin basename.
     * @param string|null   $currentVersion Current installed version.
     * @param callable|null $httpRequester  Optional HTTP requester callback.
     */
    public function __construct(?string $pluginBasename = null, ?string $currentVersion = null, ?callable $httpRequester = null)
    {
        $this->pluginBasename = $pluginBasename !== null
            ? $pluginBasename
            : (defined('WBM_PLUGIN_BASENAME') ? WBM_PLUGIN_BASENAME : 'wp-backup-migrator/wp-backup-migrator.php');
        $this->currentVersion = $currentVersion !== null
            ? $currentVersion
            : (defined('WBM_VERSION') ? WBM_VERSION : '0.0.2');
        $this->httpRequester = $httpRequester;
    }

    /**
     * Register WordPress-native update hooks.
     *
     * @return void
     */
    public function init(): void
    {
        add_filter('pre_set_site_transient_update_plugins', [$this, 'filterUpdateTransient']);
        add_filter('plugins_api', [$this, 'filterPluginsApi'], 10, 3);
        add_filter('upgrader_pre_download', [$this, 'filterUpgraderPreDownload'], 10, 4);
        add_filter('upgrader_source_selection', [$this, 'filterUpgraderSourceSelection'], 10, 4);
    }

    /**
     * Inject update metadata into WordPress's plugin update transient.
     *
     * @param mixed $transient Update plugins transient object.
     * @return mixed
     */
    public function filterUpdateTransient($transient)
    {
        if (!is_object($transient) || empty($transient->checked) || !is_array($transient->checked)) {
            return $transient;
        }

        if (!isset($transient->response) || !is_array($transient->response)) {
            $transient->response = [];
        }
        if (!isset($transient->no_update) || !is_array($transient->no_update)) {
            $transient->no_update = [];
        }

        $release = $this->getLatestRelease();
        if ($release === null) {
            return $transient;
        }

        $remoteVersion = $release['version'];
        if (version_compare($remoteVersion, $this->currentVersion, '>')) {
            $transient->response[$this->pluginBasename] = $this->buildUpdateObject($release);
            unset($transient->no_update[$this->pluginBasename]);
        } else {
            unset($transient->response[$this->pluginBasename]);
            $transient->no_update[$this->pluginBasename] = $this->buildNoUpdateObject($release);
        }

        return $transient;
    }

    /**
     * Provide plugin information for the native WordPress plugin details modal.
     *
     * @param mixed  $result Existing plugins_api result.
     * @param string $action Requested action.
     * @param object $args   Request arguments.
     * @return mixed
     */
    public function filterPluginsApi($result, $action, $args)
    {
        if ($action !== 'plugin_information' || !is_object($args) || empty($args->slug)) {
            return $result;
        }

        if ($args->slug !== self::PLUGIN_SLUG) {
            return $result;
        }

        $release = $this->getLatestRelease();

        $info = new \stdClass();
        $info->name = 'WP Backup & Migrator';
        $info->slug = self::PLUGIN_SLUG;
        $info->version = $release !== null ? $release['version'] : $this->currentVersion;
        $info->author = '<a href="https://github.com/a4ashishjangid">Aashish Kumar Jangid</a>';
        $info->homepage = 'https://github.com/' . self::GITHUB_REPO . '/';
        $info->requires = '5.9';
        $info->requires_php = '7.4';
        $info->tested = '6.6';
        $info->last_updated = $release !== null ? $release['published_at'] : '';
        $info->download_link = ($release !== null && version_compare($release['version'], $this->currentVersion, '>'))
            ? $release['package']
            : '';

        $changelogHtml = $release !== null && $release['changelog'] !== ''
            ? nl2br(esc_html($release['changelog']))
            : esc_html('See the GitHub Releases page for release notes.');

        $info->sections = [
            'description' => esc_html('An independent, reliable WordPress backup, restore, and site migration plugin.'),
            'changelog'   => $changelogHtml,
        ];

        return $info;
    }

    /**
     * Download and validate the update ZIP package via strict host allowlist and ZIP structure checks.
     *
     * @param bool|string|WP_Error $reply      Existing pre-download reply.
     * @param string               $package    Package URL.
     * @param object               $upgrader   WP_Upgrader instance.
     * @param array                $hookExtra  Extra upgrader context.
     * @return bool|string|WP_Error
     */
    public function filterUpgraderPreDownload($reply, $package, $upgrader = null, $hookExtra = [])
    {
        if ($reply !== false) {
            return $reply;
        }

        if (!$this->isOurUpgradeContext($package, $hookExtra)) {
            return false;
        }

        return $this->downloadAndValidatePackage((string) $package);
    }

    /**
     * Ensure extracted update directory matches wp-backup-migrator without renaming foreign archives.
     *
     * @param string|WP_Error $source        Extracted source directory path.
     * @param string          $remoteSource  Remote source parent directory.
     * @param object          $upgrader      WP_Upgrader instance.
     * @param array           $hookExtra     Extra upgrader context.
     * @return string|WP_Error
     */
    public function filterUpgraderSourceSelection($source, $remoteSource = '', $upgrader = null, $hookExtra = [])
    {
        if (is_wp_error($source)) {
            return $source;
        }

        $targetPlugin = isset($hookExtra['plugin']) ? (string) $hookExtra['plugin'] : '';
        if ($targetPlugin !== $this->pluginBasename) {
            return $source;
        }

        $folderName = basename(untrailingslashit((string) $source));
        if ($folderName !== self::PLUGIN_SLUG) {
            return new WP_Error(
                'wbm_invalid_package_root',
                __('The update archive does not contain the expected wp-backup-migrator/ root directory.', 'wp-backup-migrator')
            );
        }

        $entryFile = trailingslashit((string) $source) . 'wp-backup-migrator.php';
        if (!file_exists($entryFile)) {
            return new WP_Error(
                'wbm_missing_plugin_entry',
                __('The update archive is missing wp-backup-migrator/wp-backup-migrator.php.', 'wp-backup-migrator')
            );
        }

        return $source;
    }

    /**
     * Retrieve the latest valid stable GitHub release, using site transient caching.
     *
     * @param bool $forceRefresh Bypass cache when true.
     * @return array|null Normalized release array or null when unavailable/invalid.
     */
    public function getLatestRelease(bool $forceRefresh = false): ?array
    {
        if (!$forceRefresh) {
            $cached = get_site_transient(self::CACHE_TRANSIENT_KEY);
            if (is_array($cached) && array_key_exists('status', $cached)) {
                if ($cached['status'] === 'ok' && isset($cached['release']) && is_array($cached['release'])) {
                    return $this->validateCachedRelease($cached['release']);
                }
                if ($cached['status'] === 'none') {
                    return null;
                }
            }
        }

        $apiUrl = 'https://api.github.com/repos/' . self::GITHUB_REPO . '/releases?per_page=20';
        $response = $this->performHttpRequest($apiUrl, [
            'timeout'     => 10,
            'sslverify'   => true,
            'redirection' => 3,
            'headers'     => [
                'Accept'     => 'application/vnd.github+json',
                'User-Agent' => 'WP-Backup-Migrator/' . $this->currentVersion,
            ],
        ]);

        if (is_wp_error($response)) {
            set_site_transient(self::CACHE_TRANSIENT_KEY, ['status' => 'none'], self::CACHE_TTL_FAILURE);
            return null;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code !== 200) {
            set_site_transient(self::CACHE_TRANSIENT_KEY, ['status' => 'none'], self::CACHE_TTL_FAILURE);
            return null;
        }

        $body = wp_remote_retrieve_body($response);
        $decoded = json_decode((string) $body, true);
        if (!is_array($decoded)) {
            set_site_transient(self::CACHE_TRANSIENT_KEY, ['status' => 'none'], self::CACHE_TTL_FAILURE);
            return null;
        }

        $release = $this->selectBestStableRelease($decoded);
        if ($release === null) {
            set_site_transient(self::CACHE_TRANSIENT_KEY, ['status' => 'none'], self::CACHE_TTL_FAILURE);
            return null;
        }

        set_site_transient(
            self::CACHE_TRANSIENT_KEY,
            ['status' => 'ok', 'release' => $release],
            self::CACHE_TTL_SUCCESS
        );

        return $release;
    }

    /**
     * Select the highest-versioned valid stable release from GitHub API releases list.
     *
     * @param array $releases Decoded GitHub releases array.
     * @return array|null
     */
    public function selectBestStableRelease(array $releases): ?array
    {
        $best = null;

        foreach ($releases as $item) {
            if (!is_array($item)) {
                continue;
            }

            if (!empty($item['draft']) || !empty($item['prerelease'])) {
                continue;
            }

            $tagName = isset($item['tag_name']) ? trim((string) $item['tag_name']) : '';
            $version = $this->extractSemanticVersion($tagName);
            if ($version === null) {
                continue;
            }

            $asset = $this->findMatchingReleaseAsset($item, $version);
            if ($asset === null) {
                continue;
            }

            $htmlUrl = isset($item['html_url']) ? (string) $item['html_url'] : '';
            if (!$this->isAllowedDownloadUrl($htmlUrl)) {
                $htmlUrl = 'https://github.com/' . self::GITHUB_REPO . '/releases/tag/' . rawurlencode($tagName);
            }

            $candidate = [
                'version'      => $version,
                'tag_name'     => $tagName,
                'package'      => $asset['download_url'],
                'asset_name'   => $asset['name'],
                'url'          => $htmlUrl,
                'published_at' => isset($item['published_at']) ? sanitize_text_field((string) $item['published_at']) : '',
                'changelog'    => isset($item['body']) ? sanitize_textarea_field((string) $item['body']) : '',
            ];

            if ($best === null || version_compare($candidate['version'], $best['version'], '>')) {
                $best = $candidate;
            }
        }

        return $best;
    }

    /**
     * Extract and validate a semantic version (X.Y.Z) from a release tag.
     *
     * @param string $tagName GitHub tag name (e.g. v0.0.2 or 0.0.2).
     * @return string|null Normalized version without leading v, or null if invalid/prerelease.
     */
    public function extractSemanticVersion(string $tagName): ?string
    {
        $normalized = preg_replace('/^[vV]/', '', trim($tagName));
        if (!is_string($normalized) || !preg_match('/^\d+\.\d+\.\d+$/', $normalized)) {
            return null;
        }
        return $normalized;
    }

    /**
     * Locate the single mandatory production ZIP asset: wp-backup-migrator-{version}.zip.
     *
     * @param array  $release GitHub release item.
     * @param string $version Normalized semantic version.
     * @return array|null ['name' => string, 'download_url' => string] or null.
     */
    private function findMatchingReleaseAsset(array $release, string $version): ?array
    {
        if (empty($release['assets']) || !is_array($release['assets'])) {
            return null;
        }

        $expectedFilename = self::PLUGIN_SLUG . '-' . $version . '.zip';
        $matches = [];

        foreach ($release['assets'] as $asset) {
            if (!is_array($asset)) {
                continue;
            }

            $name = isset($asset['name']) ? (string) $asset['name'] : '';
            if ($name !== $expectedFilename) {
                continue;
            }

            $downloadUrl = isset($asset['browser_download_url']) ? trim((string) $asset['browser_download_url']) : '';
            if (!$this->isAllowedDownloadUrl($downloadUrl)) {
                continue;
            }

            $matches[] = [
                'name'         => $name,
                'download_url' => $downloadUrl,
            ];
        }

        if (count($matches) !== 1) {
            return null;
        }

        return $matches[0];
    }

    /**
     * Strictly validate that a URL uses HTTPS and an allowed GitHub host.
     *
     * @param string $url URL to validate.
     * @return bool
     */
    public function isAllowedDownloadUrl(string $url): bool
    {
        if ($url === '') {
            return false;
        }

        $parts = wp_parse_url($url);
        if (!is_array($parts)) {
            return false;
        }

        if (!empty($parts['user']) || !empty($parts['pass'])) {
            return false;
        }

        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
        if ($scheme !== 'https') {
            return false;
        }

        $host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';
        return in_array($host, self::ALLOWED_HOSTS, true);
    }

    /**
     * Download a release ZIP following only allowlisted HTTPS redirects and validate its structure.
     *
     * @param string $packageUrl Initial release asset URL.
     * @return string|WP_Error Local temporary ZIP path on success, or WP_Error on failure.
     */
    public function downloadAndValidatePackage(string $packageUrl)
    {
        if (!$this->isAllowedDownloadUrl($packageUrl)) {
            return new WP_Error(
                'wbm_invalid_download_host',
                __('Update download rejected: untrusted host or insecure URL.', 'wp-backup-migrator')
            );
        }

        $currentUrl = $packageUrl;
        $tmpFile = '';

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            // Name the temp file after the original asset URL, never a redirect target: signed CDN URLs are
            // hundreds of characters long, and WordPress unpacks into a folder named after this file, which
            // pushes extracted paths past the Windows MAX_PATH limit (260 characters).
            $tmpFile = function_exists('wp_tempnam')
                ? wp_tempnam($packageUrl)
                : (string) tempnam(sys_get_temp_dir(), 'wbm_upd_');

            if ($tmpFile === '') {
                return new WP_Error('wbm_temp_file_failed', __('Could not allocate temporary file for update.', 'wp-backup-migrator'));
            }

            $response = $this->performHttpRequest($currentUrl, [
                'timeout'     => 30,
                'sslverify'   => true,
                'redirection' => 0,
                'stream'      => true,
                'filename'    => $tmpFile,
                'headers'     => [
                    'Accept'     => 'application/octet-stream',
                    'User-Agent' => 'WP-Backup-Migrator/' . $this->currentVersion,
                ],
            ]);

            if (is_wp_error($response)) {
                @unlink($tmpFile);
                $detail = $this->describeTransportError($response);
                if (class_exists('WBM\\Core\\Logger')) {
                    Logger::error('GitHub update download failed (hop ' . $hop . '): ' . $detail);
                }
                return new WP_Error(
                    'wbm_download_failed',
                    __('Failed to download the plugin update package from GitHub.', 'wp-backup-migrator')
                        . ' (' . $detail . ')'
                );
            }

            $code = (int) wp_remote_retrieve_response_code($response);
            if (in_array($code, [301, 302, 303, 307, 308], true)) {
                @unlink($tmpFile);
                $rawLocation = wp_remote_retrieve_header($response, 'location');
                if (is_array($rawLocation)) {
                    $rawLocation = end($rawLocation);
                }
                $location = $this->resolveRedirectUrl((string) $rawLocation, $currentUrl);
                if (!$this->isAllowedDownloadUrl($location)) {
                    return new WP_Error(
                        'wbm_invalid_redirect_host',
                        __('Update download redirect rejected: untrusted host or insecure URL.', 'wp-backup-migrator')
                    );
                }
                $currentUrl = $location;
                continue;
            }

            if ($code !== 200) {
                @unlink($tmpFile);
                return new WP_Error(
                    'wbm_download_http_error',
                    __('GitHub returned an unexpected status while downloading the update package.', 'wp-backup-migrator')
                );
            }

            $validation = $this->validatePackageZip($tmpFile);
            if (is_wp_error($validation)) {
                @unlink($tmpFile);
                return $validation;
            }

            return $tmpFile;
        }

        if ($tmpFile !== '' && file_exists($tmpFile)) {
            @unlink($tmpFile);
        }

        return new WP_Error(
            'wbm_too_many_redirects',
            __('Update download exceeded the maximum number of redirects.', 'wp-backup-migrator')
        );
    }

    /**
     * Validate that a downloaded ZIP contains only wp-backup-migrator/, wp-backup-migrator/wp-backup-migrator.php,
     * and safe resource bounds (via Central Directory metadata without decompressing entries).
     *
     * @param string $zipPath Path to local ZIP file.
     * @param array  $limits  Optional threshold overrides for testing.
     * @return true|WP_Error
     */
    public function validatePackageZip(string $zipPath, array $limits = [])
    {
        if (!class_exists('ZipArchive')) {
            return new WP_Error(
                'wbm_zip_unavailable',
                __('PHP ZipArchive extension is required to validate update packages.', 'wp-backup-migrator')
            );
        }

        if (!file_exists($zipPath)) {
            return new WP_Error(
                'wbm_empty_package',
                __('Downloaded update package is empty or missing.', 'wp-backup-migrator')
            );
        }

        $archiveSize = filesize($zipPath);
        if ($archiveSize === false || $archiveSize <= 0) {
            return new WP_Error(
                'wbm_empty_package',
                __('Downloaded update package is empty or missing.', 'wp-backup-migrator')
            );
        }

        $maxArchiveBytes = isset($limits['max_archive_bytes']) ? (int) $limits['max_archive_bytes'] : self::MAX_ARCHIVE_BYTES;
        if ($archiveSize > $maxArchiveBytes) {
            return new WP_Error(
                'wbm_archive_too_large',
                __('Downloaded update archive exceeds the maximum allowed package size.', 'wp-backup-migrator')
            );
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return new WP_Error(
                'wbm_invalid_zip',
                __('Downloaded update package is not a valid ZIP archive.', 'wp-backup-migrator')
            );
        }

        $numFiles = $zip->numFiles;
        if ($numFiles <= 0) {
            $zip->close();
            return new WP_Error(
                'wbm_empty_zip',
                __('Downloaded update ZIP archive contains no entries.', 'wp-backup-migrator')
            );
        }

        $maxEntries = isset($limits['max_entries']) ? (int) $limits['max_entries'] : self::MAX_ZIP_ENTRIES;
        if ($numFiles > $maxEntries) {
            $zip->close();
            return new WP_Error(
                'wbm_too_many_zip_entries',
                __('Update ZIP contains too many archive entries.', 'wp-backup-migrator')
            );
        }

        $maxEntryBytes = isset($limits['max_entry_bytes']) ? (int) $limits['max_entry_bytes'] : self::MAX_ENTRY_BYTES;
        $maxTotalBytes = isset($limits['max_total_bytes']) ? (int) $limits['max_total_bytes'] : self::MAX_UNCOMPRESSED_BYTES;
        $maxRatio = isset($limits['max_ratio']) ? (float) $limits['max_ratio'] : (float) self::MAX_COMPRESSION_RATIO;
        $ratioMinBytes = isset($limits['ratio_min_bytes']) ? (int) $limits['ratio_min_bytes'] : self::RATIO_CHECK_MIN_BYTES;

        $requiredPrefix = self::PLUGIN_SLUG . '/';
        $requiredEntry = self::PLUGIN_SLUG . '/wp-backup-migrator.php';
        $hasEntryFile = false;
        $seenEntries = [];
        $totalUncompressed = 0;

        for ($i = 0; $i < $numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (!is_string($name) || $name === '') {
                $zip->close();
                return new WP_Error('wbm_invalid_zip_entry', __('Update ZIP contains an invalid entry name.', 'wp-backup-migrator'));
            }

            if (strpos($name, "\0") !== false || strpos($name, '..') !== false || strpos($name, '\\') !== false || $name[0] === '/' || preg_match('/^[a-zA-Z]:/', $name)) {
                $zip->close();
                return new WP_Error('wbm_unsafe_zip_entry', __('Update ZIP contains an unsafe path entry.', 'wp-backup-migrator'));
            }

            $lowerName = strtolower($name);
            if (isset($seenEntries[$lowerName])) {
                $zip->close();
                return new WP_Error('wbm_duplicate_zip_entry', __('Update ZIP contains duplicate entries.', 'wp-backup-migrator'));
            }
            $seenEntries[$lowerName] = true;

            $opsys = 0;
            $attr = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === ZipArchive::OPSYS_UNIX) {
                $mode = ($attr >> 16) & 0170000;
                if ($mode === 0120000) {
                    $zip->close();
                    return new WP_Error('wbm_symlink_zip_entry', __('Update ZIP contains a symbolic link entry.', 'wp-backup-migrator'));
                }
            }

            $stat = $zip->statIndex($i);
            if (!is_array($stat) || !isset($stat['size'], $stat['comp_size'])) {
                $zip->close();
                return new WP_Error('wbm_invalid_zip_metadata', __('Update ZIP entry metadata is unreadable.', 'wp-backup-migrator'));
            }

            $entrySize = (int) $stat['size'];
            $compSize = (int) $stat['comp_size'];
            if ($entrySize < 0 || $compSize < 0 || ($entrySize > 0 && $compSize === 0)) {
                $zip->close();
                return new WP_Error('wbm_invalid_zip_metadata', __('Update ZIP entry contains inconsistent size metadata.', 'wp-backup-migrator'));
            }

            if ($entrySize > $maxEntryBytes) {
                $zip->close();
                return new WP_Error('wbm_zip_entry_too_large', __('Update ZIP contains an entry exceeding the maximum allowed uncompressed size.', 'wp-backup-migrator'));
            }

            if ($entrySize >= $ratioMinBytes && $compSize > 0 && ($entrySize / $compSize) > $maxRatio) {
                $zip->close();
                return new WP_Error('wbm_suspicious_compression_ratio', __('Update ZIP entry has a suspicious compression ratio.', 'wp-backup-migrator'));
            }

            $totalUncompressed += $entrySize;
            if ($totalUncompressed > $maxTotalBytes) {
                $zip->close();
                return new WP_Error('wbm_zip_uncompressed_too_large', __('Update ZIP total uncompressed size exceeds the maximum allowed limit.', 'wp-backup-migrator'));
            }

            if (strncmp($name, $requiredPrefix, strlen($requiredPrefix)) !== 0) {
                $zip->close();
                return new WP_Error(
                    'wbm_invalid_package_root',
                    __('Update ZIP must contain only the wp-backup-migrator/ root directory.', 'wp-backup-migrator')
                );
            }

            if ($name === $requiredEntry) {
                $hasEntryFile = true;
            }
        }

        $zip->close();

        if (!$hasEntryFile) {
            return new WP_Error(
                'wbm_missing_plugin_entry',
                __('Update ZIP is missing wp-backup-migrator/wp-backup-migrator.php.', 'wp-backup-migrator')
            );
        }

        return true;
    }

    /**
     * Build the update object expected by WordPress's update_plugins transient response map.
     *
     * @param array $release Normalized release array.
     * @return \stdClass
     */
    private function buildUpdateObject(array $release): \stdClass
    {
        $obj = new \stdClass();
        $obj->id = 'github.com/' . self::GITHUB_REPO;
        $obj->slug = self::PLUGIN_SLUG;
        $obj->plugin = $this->pluginBasename;
        $obj->new_version = $release['version'];
        $obj->url = $release['url'];
        $obj->package = $release['package'];
        $obj->tested = '6.6';
        $obj->requires_php = '7.4';
        $obj->requires = '5.9';

        return $obj;
    }

    /**
     * Build the no_update object expected by WordPress's update_plugins transient.
     *
     * @param array $release Normalized release array.
     * @return \stdClass
     */
    private function buildNoUpdateObject(array $release): \stdClass
    {
        $obj = new \stdClass();
        $obj->id = 'github.com/' . self::GITHUB_REPO;
        $obj->slug = self::PLUGIN_SLUG;
        $obj->plugin = $this->pluginBasename;
        $obj->new_version = $release['version'];
        $obj->url = $release['url'];
        $obj->package = '';

        return $obj;
    }

    /**
     * Re-validate cached release data before returning it.
     *
     * @param array $release Cached release array.
     * @return array|null
     */
    private function validateCachedRelease(array $release): ?array
    {
        $version = isset($release['version']) ? $this->extractSemanticVersion((string) $release['version']) : null;
        $package = isset($release['package']) ? (string) $release['package'] : '';
        $assetName = isset($release['asset_name']) ? (string) $release['asset_name'] : '';

        if ($version === null || $assetName !== self::PLUGIN_SLUG . '-' . $version . '.zip' || !$this->isAllowedDownloadUrl($package)) {
            return null;
        }

        return $release;
    }

    /**
     * Resolve relative or protocol-relative Location headers against the current request URL.
     *
     * @param string $location   Raw Location header value.
     * @param string $currentUrl Current request URL.
     * @return string Resolved absolute URL, or empty string if invalid.
     */
    public function resolveRedirectUrl(string $location, string $currentUrl): string
    {
        $location = trim($location);
        if ($location === '') {
            return '';
        }

        if (class_exists('WP_Http') && method_exists('WP_Http', 'make_absolute_url')) {
            return (string) \WP_Http::make_absolute_url($location, $currentUrl);
        }

        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }

        $base = wp_parse_url($currentUrl);
        if (!is_array($base) || empty($base['scheme']) || empty($base['host'])) {
            return '';
        }

        if (strncmp($location, '//', 2) === 0) {
            return $base['scheme'] . ':' . $location;
        }

        if ($location[0] === '/') {
            return $base['scheme'] . '://' . $base['host'] . $location;
        }

        $basePath = isset($base['path']) ? (string) $base['path'] : '/';
        $dir = rtrim(dirname($basePath), '/');
        return $base['scheme'] . '://' . $base['host'] . $dir . '/' . $location;
    }

    /**
     * Determine whether an upgrader download hook invocation targets this plugin.
     *
     * @param string $package   Package URL.
     * @param array  $hookExtra Hook context.
     * @return bool
     */
    private function isOurUpgradeContext($package, $hookExtra): bool
    {
        if (is_array($hookExtra) && isset($hookExtra['plugin'])) {
            return (string) $hookExtra['plugin'] === $this->pluginBasename;
        }

        $packageStr = (string) $package;
        $expectedPrefix = 'https://github.com/' . self::GITHUB_REPO . '/releases/download/';
        return strncmp($packageStr, $expectedPrefix, strlen($expectedPrefix)) === 0;
    }

    /**
     * Describe an HTTP transport error for logs and the update failure message.
     *
     * Query strings are removed (release asset URLs carry signed tokens) and the text is length-limited.
     *
     * @param WP_Error $error Transport error.
     * @return string
     */
    private function describeTransportError(WP_Error $error): string
    {
        $text = $error->get_error_code() . ': ' . $error->get_error_message();
        $text = (string) preg_replace('/\?[^\s)"\']*/', '', $text);
        $text = trim((string) preg_replace('/\s+/', ' ', $text));

        return substr($text, 0, 200);
    }

    /**
     * Execute an HTTP GET request via WordPress HTTP API or injected requester.
     *
     * @param string $url  Target URL.
     * @param array  $args Request arguments.
     * @return array|WP_Error
     */
    private function performHttpRequest(string $url, array $args)
    {
        if ($this->httpRequester !== null) {
            return call_user_func($this->httpRequester, $url, $args);
        }

        return wp_remote_get($url, $args);
    }
}
