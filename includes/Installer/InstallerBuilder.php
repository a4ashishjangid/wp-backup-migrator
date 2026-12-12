<?php
/**
 * Standalone Migration Installer Builder
 *
 * Generates self-contained single-file migration installer scripts
 * for deploying WP Backup & Migrator packages on destination servers
 * without requiring WordPress to be pre-installed.
 *
 * @package WP_Backup_Migrator
 * @subpackage Installer
 */

namespace WBM\Installer;

use WBM\Storage\PackageManager;

defined('ABSPATH') || exit;

class InstallerBuilder
{
    const PREFIX = 'wbm_installer_';

    /**
     * Generate a cryptographically secure access token.
     *
     * @param int $length Byte length (default 16 for 32 hex chars).
     * @return string
     */
    public static function generateAccessToken(int $length = 16): string
    {
        return bin2hex(random_bytes($length));
    }

    /**
     * Generate a randomized hashed filename for the installer script.
     * Pattern: wbm_installer_{packageId}_{hash}_{date}.php
     *
     * @param string $packageId Package identifier.
     * @param string $token Access token.
     * @return string
     */
    public static function getInstallerFileName(string $packageId = '', ?string $token = ''): string
    {
        $pkgPart = !empty($packageId) ? substr(preg_replace('/[^a-f0-9]/i', '', $packageId), 0, 8) : 'generic';
        $tokenPart = !empty($token) ? substr(hash('sha256', $token), 0, 8) : bin2hex(random_bytes(4));
        $datePart = gmdate('Ymd_His');

        return self::PREFIX . "{$pkgPart}_{$tokenPart}_{$datePart}.php";
    }

    /**
     * Get path to the installer template.
     *
     * @return string
     */
    public static function getTemplatePath(): string
    {
        return __DIR__ . '/templates/standalone-installer.template.php';
    }

    /**
     * Generate the complete standalone single-file installer PHP source.
     *
     * @param array $options Configuration options:
     *                       - 'package_id': Target package ID (optional).
     *                       - 'package_name': Target package archive file name (optional).
     *                       - 'access_token': Raw access token (generated if omitted).
     *                       - 'password': Optional extra password.
     * @return array [
     *     'content'      => string,
     *     'file_name'    => string,
     *     'access_token' => string,
     *     'token_hash'   => string,
     *     'package_id'   => string|null,
     * ]
     */
    public static function generateInstaller(array $options = []): array
    {
        $packageId = $options['package_id'] ?? null;
        $packageName = $options['package_name'] ?? null;
        $accessToken = $options['access_token'] ?? null;
        $tokenHash = !empty($accessToken) ? hash('sha256', $accessToken) : null;
        $password = $options['password'] ?? null;
        $passwordHash = $password ? password_hash($password, PASSWORD_DEFAULT) : null;

        // If package_id was supplied but package_name wasn't, look it up
        if ($packageId && !$packageName && class_exists(PackageManager::class)) {
            $pkg = PackageManager::getRawPackage($packageId);
            if ($pkg && !empty($pkg['file_name'])) {
                $packageName = $pkg['file_name'];
            }
        }

        $templatePath = self::getTemplatePath();
        if (!file_exists($templatePath)) {
            throw new \RuntimeException("Installer template file not found at: {$templatePath}");
        }

        $templateContent = file_get_contents($templatePath);

        $logoFile = dirname(__DIR__, 2) . '/assets/images/wbm-icon.png';
        $logoDataUri = (file_exists($logoFile) && is_readable($logoFile))
            ? 'data:image/png;base64,' . base64_encode((string) file_get_contents($logoFile))
            : '';

        // Prepare injected configuration array
        $embeddedConfig = [
            'generator_version' => defined('WBM_VERSION') ? WBM_VERSION : '0.1.0',
            'generated_at'      => gmdate('c'),
            'package_id'        => $packageId,
            'package_name'      => $packageName,
            'token_hash'        => $tokenHash,
            'password_hash'     => $passwordHash,
            'state_secret'      => bin2hex(random_bytes(32)),
            'logo_data_uri'     => $logoDataUri,
        ];

        $configExport = var_export($embeddedConfig, true);

        // Replace config placeholder in template
        $installerSource = str_replace(
            '/* {{WBM_EMBEDDED_CONFIG}} */',
            '$embeddedConfig = ' . $configExport . ';',
            $templateContent
        );

        // Embed shared WbmArchiveReader without duplicating logic
        $readerPath = dirname(__DIR__) . '/Archive/WbmArchiveReader.php';
        if (file_exists($readerPath)) {
            $readerCode = (string) file_get_contents($readerPath);
            $readerCode = preg_replace('/^<\?php\s*/', '', $readerCode);
            $readerCode = preg_replace('/^\s*namespace\s+[^;]+;\s*/m', '', $readerCode);
            $readerCode = preg_replace('/^\s*defined\([^\n]+\)\s*\|\|\s*exit;\s*/m', '', $readerCode);
            $installerSource = str_replace('/* {{WBM_ARCHIVE_READER}} */', $readerCode, $installerSource);
        }

        $fileName = self::getInstallerFileName($packageId ?: '', (string) ($accessToken ?? ''));

        return [
            'content'      => $installerSource,
            'file_name'    => $fileName,
            'access_token' => $accessToken,
            'token_hash'   => $tokenHash,
            'package_id'   => $packageId,
        ];
    }

    /**
     * Build and save the installer script file to a specified directory.
     *
     * @param string $destDir Destination directory.
     * @param array $options Configuration options.
     * @return array Result metadata including saved file path.
     */
    public static function buildAndSave(string $destDir, array $options = []): array
    {
        if (!is_dir($destDir) || !is_writable($destDir)) {
            throw new \InvalidArgumentException("Destination directory is not writable: {$destDir}");
        }

        $result = self::generateInstaller($options);
        $filePath = rtrim($destDir, '/\\') . DIRECTORY_SEPARATOR . $result['file_name'];

        $written = file_put_contents($filePath, $result['content'], LOCK_EX);
        if ($written === false) {
            throw new \RuntimeException("Failed to write installer file: {$filePath}");
        }

        // Restrict file permissions if possible (read/write by owner)
        @chmod($filePath, 0644);

        $result['file_path'] = $filePath;
        $result['file_size'] = $written;

        return $result;
    }
}
