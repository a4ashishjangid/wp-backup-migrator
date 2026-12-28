<?php
/**
 * WP Backup & Migrator — Standalone Migration Installer / Bootstrap
 *
 * This standalone script deploys a WP Backup & Migrator package to a destination server
 * independently of WordPress core. It requires only standard PHP 7.4+ with mysqli and zip.
 *
 * @package WP_Backup_Migrator
 * @subpackage Standalone_Installer
 */

// 1. Strict Environment & Error Handling Setup
ini_set('display_errors', '0');
error_reporting(E_ALL);

// Ensure minimum PHP version
if (PHP_VERSION_ID < 70400) {
    http_response_code(500);
    echo '<!DOCTYPE html><html><head><title>Unsupported PHP Version</title></head><body style="font-family:sans-serif;padding:40px;background:#f0f0f1;">' .
         '<div style="max-width:600px;margin:auto;background:#fff;padding:30px;border-radius:8px;box-shadow:0 1px 3px rgba(0,0,0,0.1);">' .
         '<h2 style="color:#d63638;">Unsupported PHP Version</h2>' .
         '<p>The WP Backup & Migrator Standalone Installer requires <strong>PHP 7.4.0</strong> or newer. Your current server is running PHP ' . htmlspecialchars(PHP_VERSION) . '.</p>' .
         '</div></body></html>';
    exit;
}

// Configuration placeholder injected by InstallerBuilder
/* {{WBM_EMBEDDED_CONFIG}} */

// Archive reader injected by InstallerBuilder
/* {{WBM_ARCHIVE_READER}} */

if (!isset($embeddedConfig) || !is_array($embeddedConfig)) {
    $embeddedConfig = [
        'generator_version' => '0.1.0',
        'generated_at'      => gmdate('c'),
        'package_id'        => null,
        'package_name'      => null,
        'token_hash'        => null,
        'password_hash'     => null,
    ];
}

define('WBM_INSTALLER_VERSION', $embeddedConfig['generator_version'] ?? '0.1.0');
define('WBM_INSTALLER_FILE', __FILE__);
define('WBM_TARGET_DIR', __DIR__);
define('WBM_STAGING_DIR', __DIR__ . '/.wbm_installer_staging');
define('WBM_DONE_LOCK', __DIR__ . '/.wbm_installer_done.lock');
define('WBM_RUN_LOCK', __DIR__ . '/.wbm_installer.lock');
define('WBM_INSTALLER_LOG_DIR', __DIR__ . '/.wbm_installer_logs');
define('WBM_INSTALLER_LOG_ID', substr(hash('sha256', basename(__FILE__)), 0, 16));
define('WBM_DEPLOY_STATE_FILE', __DIR__ . '/.wbm_deploy_state_' . WBM_INSTALLER_LOG_ID . '.json');

// 2. Check for Permanent Post-Migration Lockout
if (file_exists(WBM_DONE_LOCK)) {
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'lifetime' => 7200,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
    if (empty($_SESSION['wbm_unlock_csrf'])) {
        $_SESSION['wbm_unlock_csrf'] = bin2hex(random_bytes(32));
    }

    $hasLockAuth = !empty($embeddedConfig['token_hash']) || !empty($embeddedConfig['password_hash']);
    $unlockError = '';

    if (isset($_POST['action']) && $_POST['action'] === 'unlock_installer') {
        $postedCsrf = (string) ($_POST['csrf_token'] ?? '');
        $sessionCsrf = (string) ($_SESSION['wbm_unlock_csrf'] ?? '');
        if ($postedCsrf === '' || $sessionCsrf === '' || !hash_equals($sessionCsrf, $postedCsrf)) {
            $unlockError = 'Invalid or missing CSRF token.';
        } elseif ($hasLockAuth) {
            $postedToken = trim((string) ($_POST['unlock_token'] ?? ''));
            $tokenHash = $embeddedConfig['token_hash'] ?? null;
            $passHash  = $embeddedConfig['password_hash'] ?? null;
            $tokenOk = false;
            if ($postedToken !== '') {
                if ($tokenHash && hash_equals($tokenHash, hash('sha256', $postedToken))) {
                    $tokenOk = true;
                } elseif ($passHash && password_verify($postedToken, $passHash)) {
                    $tokenOk = true;
                }
            }
            if (!$tokenOk) {
                $unlockError = 'Authorization required: valid installer password or access token is required to unlock.';
            }
        } elseif (empty($_SESSION['wbm_authenticated'])) {
            $unlockError = 'Authorization required: only an authenticated installer session may unlock.';
        }

        if ($unlockError === '') {
            @unlink(WBM_DONE_LOCK);
            @unlink(WBM_DEPLOY_STATE_FILE);
            unset($_SESSION['wbm_installer'], $_SESSION['wbm_deploy_state'], $_SESSION['wbm_authenticated'], $_SESSION['wbm_unlock_csrf']);
            header('Location: ' . basename(WBM_INSTALLER_FILE));
            exit;
        }
    }

    http_response_code(403);
    echo '<!DOCTYPE html><html><head><title>Installer Locked</title><style>' .
         'body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#f0f2f5;padding:40px;display:flex;justify-content:center;margin:0;}' .
         '.box{max-width:580px;background:#fff;padding:36px;border-radius:8px;box-shadow:0 2px 10px rgba(0,0,0,0.08);border-left:4px solid #00a32a;}' .
         'h2{margin:0 0 12px;color:#1d2327;font-size:22px;}p{color:#50575e;line-height:1.6;font-size:14px;margin:8px 0;}' .
         '.err{background:#fcf0f1;border:1px solid #d63638;color:#8a1c1e;padding:10px 12px;border-radius:4px;margin:12px 0;font-size:13px;}' .
         '.btn{display:inline-block;padding:9px 18px;border-radius:4px;font-weight:600;font-size:14px;text-decoration:none;cursor:pointer;border:1px solid transparent;}' .
         '.btn-primary{background:#2271b1;color:#fff;}' .
         '.btn-primary:hover{background:#135e96;}' .
         '.btn-outline{background:#f6f7f7;color:#2271b1;border-color:#2271b1;}' .
         '.btn-outline:hover{background:#edf3f8;}' .
         '</style></head><body>' .
         '<div class="box">' .
         '<h2>Migration Completed &amp; Installer Locked</h2>' .
         ($unlockError !== '' ? '<div class="err">' . htmlspecialchars($unlockError) . '</div>' : '') .
         '<p>This standalone migration installer has already executed successfully and has been locked to protect your site.</p>' .
         '<p>For security, please delete this installer file (<code>' . htmlspecialchars(basename(WBM_INSTALLER_FILE)) . '</code>) from your server once you are satisfied with your migration.</p>' .
         '<div style="display:flex;gap:12px;align-items:center;margin-top:24px;flex-wrap:wrap;">' .
         '<a href="./wp-admin/admin.php?page=wp-backup-migrator" class="btn btn-primary">Admin Login &amp; Auto-Cleanup &rarr;</a>' .
         '<a href="./" class="btn btn-outline">Visit Website</a>' .
         '<button type="button" class="btn btn-outline" onclick="document.getElementById(\'wbm-unlock-confirm\').style.display=\'block\';this.style.display=\'none\';">&#8634; Restore Backup Again / Re-run Installer</button>' .
         '</div>' .
         '<div id="wbm-unlock-confirm" style="display:' . ($unlockError !== '' ? 'block' : 'none') . ';margin-top:16px;padding:14px 16px;background:#fff8e5;border:1px solid #f0d78c;border-radius:8px;">' .
         '<p style="margin:0 0 10px;font-size:13px;color:#7a5d00;"><strong>Confirm Re-run:</strong> Unlocking will allow overwriting or re-deploying the database and site files.</p>' .
         '<form method="POST" style="display:flex;gap:10px;align-items:center;margin:0;flex-wrap:wrap;">' .
         '<input type="hidden" name="action" value="unlock_installer">' .
         '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($_SESSION['wbm_unlock_csrf']) . '">' .
         ($hasLockAuth ? '<input type="password" name="unlock_token" required placeholder="Installer password or token" style="padding:7px 10px;border:1px solid #c3c4c7;border-radius:4px;font-size:13px;">' : '') .
         '<button type="submit" class="btn btn-primary">Yes, Unlock &amp; Re-run</button>' .
         '<button type="button" class="btn btn-outline" onclick="document.getElementById(\'wbm-unlock-confirm\').style.display=\'none\';">Cancel</button>' .
         '</form>' .
         '</div>' .
         '</body></html>';
    exit;
}

// 3. Initialize Secure Session
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 7200,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Standalone Installer Engine Class
class WbmStandaloneInstaller
{
    private $config;

    public function __construct(array $config)
    {
        $this->config = $config;
    }

    /**
     * Dispatch incoming request (AJAX API or Render HTML).
     */
    public function run()
    {
        $action = $_POST['action'] ?? ($_GET['action'] ?? null);

        if ($action) {
            $this->handleApiRequest((string) $action);
            exit;
        }

        $this->logBootstrap('INFO', 'Standalone installer UI initialized (PHP ' . PHP_VERSION . ', id: ' . WBM_INSTALLER_LOG_ID . ').');
        $this->renderHtml();
    }

    /**
     * Handle AJAX API actions.
     */
    private function handleApiRequest(string $action)
    {
        header('Content-Type: application/json; charset=utf-8');

        // Actions exempt from CSRF / Auth check
        if ($action === 'auth') {
            $this->actionAuth();
            return;
        }

        if ($action === 'status') {
            $this->actionStatus();
            return;
        }

        // All other actions require authentication & CSRF validation
        $this->validateAuthAndCsrf();

        switch ($action) {
            case 'check_environment':
                $this->actionCheckEnvironment();
                break;
            case 'discover_packages':
                $this->actionDiscoverPackages();
                break;
            case 'validate_package':
                $this->actionValidatePackage();
                break;
            case 'test_database':
                $this->actionTestDatabase();
                break;
            case 'get_wp_config_db':
                $this->actionGetWpConfigDb();
                break;
            case 'migration_preview':
                $this->actionMigrationPreview();
                break;
            case 'migration_verify':
                $this->actionMigrationVerify();
                break;
            case 'deploy_slice':
                $this->actionDeploySlice();
                break;
            case 'cleanup':
                $this->actionCleanup();
                break;
            default:
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid action.']);
                break;
        }
    }

    /**
     * Validate session authentication and CSRF token.
     */
    private function validateAuthAndCsrf()
    {
        $hasToken = !empty($this->config['token_hash']) || !empty($this->config['password_hash']);

        if (empty($_SESSION['wbm_authenticated'])) {
            // When no password or token was configured, automatically authenticate session
            if (!$hasToken) {
                $_SESSION['wbm_authenticated'] = true;
                if (empty($_SESSION['wbm_csrf_token'])) {
                    $_SESSION['wbm_csrf_token'] = bin2hex(random_bytes(32));
                }
            } else {
                http_response_code(401);
                echo json_encode(['success' => false, 'error' => 'Authentication required. Please enter your installer password.']);
                exit;
            }
        }

        $token = $_SERVER['HTTP_X_WBM_CSRF'] ?? ($_POST['csrf_token'] ?? null);
        $sessionToken = $_SESSION['wbm_csrf_token'] ?? null;

        if (!$token || !$sessionToken || !hash_equals($sessionToken, $token)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'CSRF verification failed. Please reload the installer page.']);
            exit;
        }
    }

    /**
     * Derive signing key for file-backed deployment state.
     */
    private function getDeployStateSigningKey(): string
    {
        if (!empty($this->config['state_secret']) && is_string($this->config['state_secret'])) {
            return hash('sha256', $this->config['state_secret'] . '|' . WBM_INSTALLER_LOG_ID);
        }
        return hash(
            'sha256',
            (string) ($this->config['token_hash'] ?? '') . '|' . (string) ($this->config['password_hash'] ?? '') . '|' . WBM_INSTALLER_FILE . '|' . WBM_INSTALLER_LOG_ID
        );
    }

    /**
     * Persist deployment state to session and an HMAC-signed local file.
     */
    private function saveDeployState(array $state): void
    {
        $_SESSION['wbm_deploy_state'] = $state;

        $envelopePayload = [
            'updated_at'    => time(),
            'ttl'           => 7200,
            'deployment_id' => WBM_INSTALLER_LOG_ID,
            'package_id'    => (string) ($this->config['package_id'] ?? ''),
            'state'         => $state,
        ];
        $payloadJson = json_encode($envelopePayload);
        if ($payloadJson === false) {
            throw new \RuntimeException('Failed to encode deployment state.');
        }

        $envelope = json_encode([
            'payload' => $payloadJson,
            'sig'     => hash_hmac('sha256', $payloadJson, $this->getDeployStateSigningKey()),
        ]);
        if ($envelope === false || @file_put_contents(WBM_DEPLOY_STATE_FILE, $envelope, LOCK_EX) === false) {
            throw new \RuntimeException('Failed to persist deployment state to disk.');
        }
    }

    /**
     * Load and verify deployment state from session or signed local file.
     */
    private function loadDeployState(bool $required = true): ?array
    {
        if (!empty($_SESSION['wbm_deploy_state']) && is_array($_SESSION['wbm_deploy_state'])) {
            return $_SESSION['wbm_deploy_state'];
        }

        if (!file_exists(WBM_DEPLOY_STATE_FILE)) {
            if ($required) {
                throw new \RuntimeException('Deployment state missing. Please re-initialize deployment.');
            }
            return null;
        }

        $raw = @file_get_contents(WBM_DEPLOY_STATE_FILE);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded) || !isset($decoded['payload'], $decoded['sig']) || !is_string($decoded['payload']) || !is_string($decoded['sig'])) {
            $this->clearDeployState();
            if ($required) {
                throw new \RuntimeException('Deployment state is corrupted or tampered. Please re-initialize deployment.');
            }
            return null;
        }

        $expectedSig = hash_hmac('sha256', $decoded['payload'], $this->getDeployStateSigningKey());
        if (!hash_equals($expectedSig, $decoded['sig'])) {
            $this->clearDeployState();
            if ($required) {
                throw new \RuntimeException('Deployment state signature verification failed. Please re-initialize deployment.');
            }
            return null;
        }

        $inner = json_decode($decoded['payload'], true);
        if (!is_array($inner) || !isset($inner['updated_at'], $inner['ttl'], $inner['deployment_id'], $inner['package_id'], $inner['state']) || !is_array($inner['state'])) {
            $this->clearDeployState();
            if ($required) {
                throw new \RuntimeException('Deployment state payload is invalid. Please re-initialize deployment.');
            }
            return null;
        }

        if (!hash_equals((string) WBM_INSTALLER_LOG_ID, (string) $inner['deployment_id'])
            || !hash_equals((string) ($this->config['package_id'] ?? ''), (string) $inner['package_id'])) {
            $this->clearDeployState();
            if ($required) {
                throw new \RuntimeException('Deployment state belongs to a different deployment or package.');
            }
            return null;
        }

        if ((time() - (int) $inner['updated_at']) > (int) $inner['ttl']) {
            $this->clearDeployState();
            if ($required) {
                throw new \RuntimeException('Deployment state has expired. Please re-initialize deployment.');
            }
            return null;
        }

        $_SESSION['wbm_deploy_state'] = $inner['state'];
        return $inner['state'];
    }

    /**
     * Remove deployment state from session and disk.
     */
    private function clearDeployState(): void
    {
        unset($_SESSION['wbm_deploy_state']);
        if (file_exists(WBM_DEPLOY_STATE_FILE)) {
            @unlink(WBM_DEPLOY_STATE_FILE);
        }
    }

    /**
     * Action: Authentication & CSRF issuance.
     */
    private function actionAuth()
    {
        // Rate limiting check
        $attempts = $_SESSION['wbm_auth_attempts'] ?? 0;
        $lockoutUntil = $_SESSION['wbm_auth_lockout'] ?? 0;

        if (time() < $lockoutUntil) {
            $rem = $lockoutUntil - time();
            http_response_code(429);
            echo json_encode(['success' => false, 'error' => "Too many failed attempts. Locked out for {$rem} seconds."]);
            return;
        }

        $token = trim((string) ($_POST['token'] ?? ''));
        $expectedHash = $this->config['token_hash'] ?? null;
        $expectedPassHash = $this->config['password_hash'] ?? null;

        $valid = false;

        // If no token or password was configured, allow empty token on first setup
        if (empty($expectedHash) && empty($expectedPassHash)) {
            $valid = true;
        } else {
            if ($expectedHash && hash_equals($expectedHash, hash('sha256', $token))) {
                $valid = true;
            } elseif ($expectedPassHash && password_verify($token, $expectedPassHash)) {
                $valid = true;
            }
        }

        if (!$valid) {
            $attempts++;
            $_SESSION['wbm_auth_attempts'] = $attempts;
            if ($attempts >= 5) {
                $_SESSION['wbm_auth_lockout'] = time() + 300; // 5 min lockout
            }
            $this->logBootstrap('WARNING', 'Authentication failed (attempt ' . ($_SESSION['wbm_auth_attempts'] ?? 1) . ').');
            $this->logInstaller('WARNING', 'Installer authentication failed.');
            http_response_code(401);
            echo json_encode(['success' => false, 'error' => 'Invalid access token or password.']);
            return;
        }

        // Reset rate limit on success
        $_SESSION['wbm_auth_attempts'] = 0;
        $_SESSION['wbm_auth_lockout'] = 0;
        $_SESSION['wbm_authenticated'] = true;
        $this->logBootstrap('INFO', 'Authentication succeeded.');
        $this->logInstaller('INFO', 'Installer authentication succeeded.');

        if (empty($_SESSION['wbm_csrf_token'])) {
            $_SESSION['wbm_csrf_token'] = bin2hex(random_bytes(32));
        }

        echo json_encode([
            'success'      => true,
            'csrf_token'   => $_SESSION['wbm_csrf_token'],
            'package_id'   => $this->config['package_id'] ?? null,
            'package_name' => $this->config['package_name'] ?? null,
        ]);
    }

    /**
     * Action: Status query.
     */
    private function actionStatus()
    {
        $hasToken = !empty($this->config['token_hash']) || !empty($this->config['password_hash']);
        if (!$hasToken && empty($_SESSION['wbm_authenticated'])) {
            $_SESSION['wbm_authenticated'] = true;
            if (empty($_SESSION['wbm_csrf_token'])) {
                $_SESSION['wbm_csrf_token'] = bin2hex(random_bytes(32));
            }
        }

        $authenticated = !empty($_SESSION['wbm_authenticated']);
        echo json_encode([
            'success'       => true,
            'authenticated' => $authenticated,
            'csrf_token'    => $authenticated ? ($_SESSION['wbm_csrf_token'] ?? null) : null,
            'package_id'    => $this->config['package_id'] ?? null,
            'package_name'  => $this->config['package_name'] ?? null,
            'has_token'     => $hasToken,
            'deploy_activity' => $authenticated ? $this->readDeployActivity() : null,
        ]);
    }

    /**
     * Last persisted deployment activity (phase/step/counters only; never credentials), for refreshed or polling views.
     */
    private function readDeployActivity(): ?array
    {
        try {
            $st = $this->loadDeployState(false);
        } catch (\Throwable $e) {
            return null;
        }
        return (is_array($st) && is_array($st['activity'] ?? null)) ? $st['activity'] : null;
    }

    /**
     * Action: System environment & requirement checks.
     */
    private function actionCheckEnvironment()
    {
        $checks = [
            'php_version' => [
                'name'     => 'PHP Version',
                'required' => '>= 7.4.0',
                'current'  => PHP_VERSION,
                'pass'     => PHP_VERSION_ID >= 70400,
            ],
            'ext_mysqli' => [
                'name'     => 'MySQLi Extension',
                'required' => 'Loaded',
                'current'  => extension_loaded('mysqli') ? 'Loaded' : 'Missing',
                'pass'     => extension_loaded('mysqli'),
            ],
            'ext_zip' => [
                'name'     => 'Zip Extension (ZipArchive)',
                'required' => 'Loaded',
                'current'  => class_exists('ZipArchive') ? 'Loaded' : 'Missing',
                'pass'     => class_exists('ZipArchive'),
            ],
            'ext_json' => [
                'name'     => 'JSON Extension',
                'required' => 'Loaded',
                'current'  => extension_loaded('json') ? 'Loaded' : 'Missing',
                'pass'     => extension_loaded('json'),
            ],
            'ext_mbstring' => [
                'name'     => 'MBString Extension',
                'required' => 'Recommended',
                'current'  => extension_loaded('mbstring') ? 'Loaded' : 'Missing',
                'pass'     => extension_loaded('mbstring'),
            ],
            'writable_dir' => [
                'name'     => 'Target Directory Permissions',
                'required' => 'Writable',
                'current'  => is_writable(WBM_TARGET_DIR) ? 'Writable' : 'Read-only',
                'pass'     => is_writable(WBM_TARGET_DIR),
            ],
        ];

        $allPassed = true;
        foreach ($checks as $k => $c) {
            if ($k !== 'ext_mbstring' && !$c['pass']) {
                $allPassed = false;
            }
        }

        $freeBytes = @disk_free_space(WBM_TARGET_DIR);
        $checks['disk_space'] = [
            'name'     => 'Available Disk Space',
            'required' => 'At least package size',
            'current'  => $freeBytes !== false ? $this->formatBytes($freeBytes) : 'Unknown',
            'pass'     => $freeBytes === false || $freeBytes > (20 * 1024 * 1024),
        ];

        $this->logBootstrap('INFO', 'Environment checks executed (can_deploy=' . ($allPassed ? 'true' : 'false') . ', PHP=' . PHP_VERSION . ').');
        $this->logInstaller('INFO', 'Environment checks completed (can_deploy=' . ($allPassed ? 'true' : 'false') . ').');

        echo json_encode([
            'success'    => true,
            'can_deploy' => $allPassed,
            'checks'     => $checks,
        ]);
    }

    /**
     * Action: Discover backup packages in current directory.
     */
    private function actionDiscoverPackages()
    {
        $packages = [];
        $dir = WBM_TARGET_DIR;
        $files = @scandir($dir);

        if (is_array($files)) {
            foreach ($files as $file) {
                if ($file === '.' || $file === '..' || !preg_match('/\.(zip|wbma)$/i', $file)) {
                    continue;
                }
                $zipPath = $dir . DIRECTORY_SEPARATOR . $file;
                if (!is_file($zipPath) || !is_readable($zipPath)) {
                    continue;
                }
                $info = $this->inspectZipPackage($zipPath);
                if ($info) {
                    $mtime = (int) (@filemtime($zipPath) ?: 0);
                    $packages[] = [
                        'file_name'  => $file,
                        'file_size'  => (int) filesize($zipPath),
                        'size_fmt'   => $this->formatBytes((int) filesize($zipPath)),
                        'manifest'   => $info['manifest'],
                        'is_default' => false,
                        'mtime'      => $mtime,
                    ];
                }
            }
        }

        if (!empty($packages)) {
            // Sort by mtime descending (newest package first)
            usort($packages, function ($a, $b) {
                return $b['mtime'] <=> $a['mtime'];
            });

            // Mark default package (configured name match or fallback to first/newest)
            $matched = false;
            $configuredName = $this->config['package_name'] ?? null;
            if ($configuredName) {
                foreach ($packages as &$pkg) {
                    if ($pkg['file_name'] === $configuredName) {
                        $pkg['is_default'] = true;
                        $matched = true;
                        break;
                    }
                }
                unset($pkg);
            }

            if (!$matched && !empty($packages)) {
                $packages[0]['is_default'] = true;
            }
        }

        $this->logBootstrap('INFO', 'Package discovery completed (' . count($packages) . ' package(s) found).');

        echo json_encode([
            'success'  => true,
            'packages' => $packages,
            'count'    => count($packages),
        ]);
    }

    /**
     * Action: Validate chosen package.
     */
    private function actionValidatePackage()
    {
        $pkgFile = trim((string) ($_POST['package_file'] ?? ''));
        $pkgFile = basename($pkgFile); // Path traversal defense

        $zipPath = WBM_TARGET_DIR . DIRECTORY_SEPARATOR . $pkgFile;
        if (!file_exists($zipPath) || !is_file($zipPath)) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => "Package archive file '{$pkgFile}' not found in target directory."]);
            return;
        }

        $info = $this->inspectZipPackage($zipPath);
        if (!$info) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => "The selected ZIP file is not a valid WP Backup & Migrator package (manifest.json missing or malformed)."]);
            return;
        }

        // Validate archive entries for traversal and malicious entries
        $validation = $this->validateArchiveEntries($zipPath, $info['manifest']);
        if (!$validation['valid']) {
            $this->logBootstrap('ERROR', "Package validation failed for {$pkgFile}: " . implode('; ', $validation['errors']));
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'error'   => 'Package validation failed: ' . implode('; ', $validation['errors']),
                'errors'  => $validation['errors'],
            ]);
            return;
        }

        $this->logBootstrap('INFO', "Package validated successfully: {$pkgFile}.");

        echo json_encode([
            'success'   => true,
            'package'   => [
                'file_name' => $pkgFile,
                'file_size' => filesize($zipPath),
                'size_fmt'  => $this->formatBytes(filesize($zipPath)),
            ],
            'manifest'  => $info['manifest'],
            'summary'   => $validation['summary'],
        ]);
    }

    /**
     * Action: Test destination database connection & privileges.
     */
    private function actionTestDatabase()
    {
        $host = trim((string) ($_POST['db_host'] ?? 'localhost'));
        $user = trim((string) ($_POST['db_user'] ?? ''));
        $pass = (string) ($_POST['db_pass'] ?? '');
        $name = trim((string) ($_POST['db_name'] ?? ''));
        $prefix = trim((string) ($_POST['db_prefix'] ?? 'wp_'));

        if ($user === '' || $name === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Database username and database name are required.']);
            return;
        }

        // Parse host:port or socket
        $port = 3306;
        $socket = null;
        if (strpos($host, ':') !== false) {
            list($host, $portOrSocket) = explode(':', $host, 2);
            if (is_numeric($portOrSocket)) {
                $port = (int) $portOrSocket;
            } else {
                $socket = $portOrSocket;
            }
        }

        // Suppress warnings on connection failure
        mysqli_report(MYSQLI_REPORT_OFF);
        $conn = @new mysqli($host, $user, $pass, $name, $port, $socket);

        if ($conn->connect_errno) {
            $cleanMsg = $this->sanitizeDbError($conn->connect_error);
            $this->logInstaller('ERROR', "Database connection test failed: {$cleanMsg}");
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => "Database connection failed: {$cleanMsg}"]);
            return;
        }

        // Test database privileges with a temporary probe table
        $probeTable = $prefix . 'wbm_probe_' . bin2hex(random_bytes(4));
        $canCreate = $conn->query("CREATE TABLE `{$probeTable}` (`id` INT PRIMARY KEY) ENGINE=InnoDB");
        if (!$canCreate) {
            $err = $this->sanitizeDbError($conn->error);
            $conn->close();
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => "Database privilege check failed (Cannot CREATE TABLE): {$err}"]);
            return;
        }

        $canInsert = $conn->query("INSERT INTO `{$probeTable}` (`id`) VALUES (1)");
        $canDrop = $conn->query("DROP TABLE `{$probeTable}`");

        // Count existing tables in target database
        $tablesRes = $conn->query("SHOW TABLES");
        $existingCount = $tablesRes ? $tablesRes->num_rows : 0;

        $serverVer = $conn->server_info;
        $verCommentRes = $conn->query("SELECT @@version_comment");
        $verComment = ($verCommentRes && ($vcRow = $verCommentRes->fetch_row())) ? (string) $vcRow[0] : '';
        $dbEngine = (stripos($serverVer, 'mariadb') !== false || stripos($verComment, 'mariadb') !== false) ? 'MariaDB' : 'MySQL';

        $availCollations = [];
        $colRes = $conn->query("SHOW COLLATION");
        if ($colRes) {
            while ($cRow = $colRes->fetch_assoc()) {
                $colName = (string) ($cRow['Collation'] ?? '');
                if ($colName !== '' && preg_match('/^(utf8mb4|utf8mb3|utf8|latin1)_/i', $colName)) {
                    $availCollations[] = $colName;
                }
            }
            sort($availCollations);
        }
        $conn->close();

        $this->logInstaller('INFO', "Database connection and privilege probe succeeded ({$dbEngine} {$serverVer}, existing_tables={$existingCount}).");

        echo json_encode([
            'success'              => true,
            'server_version'       => $serverVer,
            'db_engine'            => $dbEngine,
            'available_collations' => $availCollations,
            'existing_tables'      => $existingCount,
            'warnings'             => $existingCount > 0 ? ["Target database contains {$existingCount} existing tables. Existing tables with matching prefixes may be overwritten."] : [],
        ]);
    }

    /**
     * Action: Retrieve database credentials from existing wp-config.php.
     */
    private function actionGetWpConfigDb()
    {
        $targetDir = trim((string) ($_POST['target_dir'] ?? WBM_TARGET_DIR));
        $filePath = null;
        if (file_exists($targetDir . '/wp-config.php')) {
            $filePath = $targetDir . '/wp-config.php';
        } elseif (file_exists(dirname($targetDir) . '/wp-config.php') && !file_exists(dirname($targetDir) . '/wp-settings.php')) {
            $filePath = dirname($targetDir) . '/wp-config.php';
        }

        $details = self::parseWpConfigDbDetails($filePath);
        if ($details) {
            echo json_encode(['success' => true, 'found' => true, 'details' => $details]);
        } else {
            echo json_encode(['success' => true, 'found' => false]);
        }
    }

    /**
     * Parse database credentials from an existing wp-config.php file.
     *
     * @param string|null $filePath Path to wp-config.php (optional).
     * @return array|null Parsed database connection parameters or null if not found.
     */
    public static function parseWpConfigDbDetails(?string $filePath = null): ?array
    {
        if ($filePath === null) {
            if (file_exists(WBM_TARGET_DIR . '/wp-config.php')) {
                $filePath = WBM_TARGET_DIR . '/wp-config.php';
            } elseif (file_exists(dirname(WBM_TARGET_DIR) . '/wp-config.php') && !file_exists(dirname(WBM_TARGET_DIR) . '/wp-settings.php')) {
                $filePath = dirname(WBM_TARGET_DIR) . '/wp-config.php';
            }
        }

        if (!$filePath || !is_file($filePath) || !is_readable($filePath)) {
            return null;
        }

        $content = @file_get_contents($filePath);
        if ($content === false || empty($content)) {
            return null;
        }

        $details = [
            'found'     => true,
            'file_path' => $filePath,
            'db_name'   => '',
            'db_user'   => '',
            'db_pass'   => '',
            'db_host'   => 'localhost',
            'db_prefix' => 'wp_',
        ];

        if (preg_match("/define\s*\(\s*['\"]DB_NAME['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)/i", $content, $m)) {
            $details['db_name'] = $m[1];
        }
        if (preg_match("/define\s*\(\s*['\"]DB_USER['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)/i", $content, $m)) {
            $details['db_user'] = $m[1];
        }
        if (preg_match("/define\s*\(\s*['\"]DB_PASSWORD['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)/i", $content, $m)) {
            $details['db_pass'] = $m[1];
        }
        if (preg_match("/define\s*\(\s*['\"]DB_HOST['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)/i", $content, $m)) {
            $details['db_host'] = $m[1];
        }
        if (preg_match('/\$table_prefix\s*=\s*[\'"]([^\'"]*)[\'"]\s*;/i', $content, $m)) {
            $details['db_prefix'] = $m[1];
        }

        if (empty($details['db_name'])) {
            return null;
        }

        return $details;
    }

    /**
     * Action: Multi-step deployment slice.
     */
    private function actionDeploySlice()
    {
        // Concurrency lock
        $lockFp = @fopen(WBM_RUN_LOCK, 'c+');
        if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
            http_response_code(409);
            echo json_encode(['success' => false, 'error' => 'Another migration operation is currently running in this directory.']);
            return;
        }

        try {
            $phase = trim((string) ($_POST['phase'] ?? 'init'));
            $pkgFile = basename(trim((string) ($_POST['package_file'] ?? '')));
            $zipPath = WBM_TARGET_DIR . DIRECTORY_SEPARATOR . $pkgFile;

            if (!file_exists($zipPath)) {
                throw new \RuntimeException("Package archive file '{$pkgFile}' not found.");
            }

            switch ($phase) {
                case 'init':
                    $this->deployInit($zipPath);
                    break;
                case 'import_db':
                    $this->deployImportDb();
                    break;
                case 'extract_files':
                    $this->deployExtractFiles($zipPath);
                    break;
                case 'search_replace':
                    $this->deploySearchReplace();
                    break;
                case 'configure_wp':
                    $this->deployConfigureWp();
                    break;
                case 'verify_migration':
                    $this->deployVerifyMigration();
                    break;
                default:
                    throw new \InvalidArgumentException("Unknown deployment phase: {$phase}");
            }
        } catch (\Throwable $e) {
            $safeErr = $this->sanitizeDbError($e->getMessage());
            $this->logInstaller('ERROR', "Deployment phase '{$phase}' failed: {$safeErr}");
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'error'   => $safeErr,
            ]);
        } finally {
            if ($lockFp) {
                flock($lockFp, LOCK_UN);
                fclose($lockFp);
                @unlink(WBM_RUN_LOCK);
            }
        }
    }

    /**
     * Phase: Initialization & staging setup.
     */
    private function deployInit(string $zipPath)
    {
        if (!file_exists(WBM_STAGING_DIR)) {
            @mkdir(WBM_STAGING_DIR, 0755, true);
        }

        $hasDatabase = false;
        $manifest = null;

        if (class_exists('WbmArchiveReader') && WbmArchiveReader::isWbmaFile($zipPath)) {
            $manifest = WbmArchiveReader::readManifest($zipPath);
            $inspect = WbmArchiveReader::inspectEntries($zipPath);
            if (empty($inspect['valid'])) {
                throw new \RuntimeException("Failed to inspect .wbma backup archive.");
            }
            if (!empty($inspect['has_database'])) {
                $dbRes = WbmArchiveReader::extractDatabaseSql($zipPath, WBM_STAGING_DIR . '/database.sql');
                if (empty($dbRes['success'])) {
                    throw new \RuntimeException("Failed to extract database stream from .wbma archive: " . ($dbRes['error'] ?? 'unknown'));
                }
                $hasDatabase = true;
            }
        } else {
            $zip = new ZipArchive();
            if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
                throw new \RuntimeException("Failed to open backup ZIP archive.");
            }

            $sqlEntry = $zip->locateName('database.sql');
            if ($sqlEntry !== false) {
                $hasDatabase = true;
                // Extract database.sql to staging directory
                $zip->extractTo(WBM_STAGING_DIR, ['database.sql']);
            }

            $manifestStr = $zip->getFromName('manifest.json');
            $manifest = $manifestStr ? json_decode($manifestStr, true) : null;
            $zip->close();
        }

        $sourcePrefix = '';
        if (is_array($manifest)) {
            $sourcePrefix = trim((string) ($manifest['source_site']['table_prefix'] ?? ($manifest['database']['table_prefix'] ?? '')));
        }
        $postedPrefix = trim((string) ($_POST['db_prefix'] ?? 'wp_'));
        $effectivePrefix = ($hasDatabase && $sourcePrefix !== '') ? $sourcePrefix : ($postedPrefix !== '' ? $postedPrefix : 'wp_');

        $postedCharset = preg_replace('/[^a-zA-Z0-9_]/', '', trim((string) ($_POST['db_charset'] ?? '')));
        $postedCollation = preg_replace('/[^a-zA-Z0-9_]/', '', trim((string) ($_POST['db_collation'] ?? '')));

        $dbCreds = [
            'host'      => trim((string) ($_POST['db_host'] ?? 'localhost')),
            'user'      => trim((string) ($_POST['db_user'] ?? '')),
            'pass'      => (string) ($_POST['db_pass'] ?? ''),
            'name'      => trim((string) ($_POST['db_name'] ?? '')),
            'prefix'    => $effectivePrefix,
            'charset'   => $postedCharset,
            'collation' => $postedCollation,
        ];

        // Save migration state to signed local file + session
        $deployState = [
            'package_file'    => basename($zipPath),
            'has_database'    => $hasDatabase,
            'db_sql_path'     => $hasDatabase ? WBM_STAGING_DIR . '/database.sql' : null,
            'db_sql_offset'   => 0,
            'db_statements'   => 0,
            'file_cursor'     => 0,
            'files_extracted' => 0,
            'manifest'        => $manifest,
            'source_url'      => trim((string) ($_POST['source_url'] ?? ($manifest['source_site']['url'] ?? ($manifest['source_site']['home_url'] ?? '')))),
            'dest_url'        => trim((string) ($_POST['dest_url'] ?? '')),
            'source_path'     => trim((string) ($_POST['source_path'] ?? ($manifest['source_site']['root_path'] ?? ''))),
            'dest_path'       => trim((string) ($_POST['dest_path'] ?? WBM_TARGET_DIR)),
            'db_creds'        => $dbCreds,
        ];
        $this->saveDeployState($deployState);

        $this->logBootstrap('INFO', 'Bootstrap staging initialized for ' . basename($zipPath) . ' (has_database=' . ($hasDatabase ? 'true' : 'false') . ', prefix=' . $effectivePrefix . ').');
        $this->logInstaller('INFO', 'Deployment initialized for package ' . basename($zipPath) . ' (has_database=' . ($hasDatabase ? 'true' : 'false') . ', prefix=' . $effectivePrefix . ').');

        echo json_encode([
            'success'      => true,
            'phase'        => 'init',
            'next_phase'   => $hasDatabase ? 'import_db' : 'extract_files',
            'has_database' => $hasDatabase,
            'progress'     => 10,
            'message'      => "Initialization complete (using prefix '{$effectivePrefix}'). Starting database import...",
        ]);
    }

    /**
     * Inspect destination MySQL/MariaDB collations and charsets for safe DDL adaptation.
     */
    private function inspectDestinationCapabilities(\mysqli $conn): array
    {
        $collations = [];
        $res = $conn->query("SHOW COLLATION");
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                if (!empty($row['Collation'])) {
                    $colLower = strtolower((string) $row['Collation']);
                    $csLower  = strtolower((string) ($row['Charset'] ?? ''));
                    $collations[$colLower] = $csLower;
                }
            }
        }

        $charsets = [];
        $defaultCollation = [];
        $csRes = $conn->query("SHOW CHARACTER SET");
        if ($csRes) {
            while ($row = $csRes->fetch_assoc()) {
                if (!empty($row['Charset'])) {
                    $csLower = strtolower((string) $row['Charset']);
                    $charsets[$csLower] = true;
                    if (!empty($row['Default collation'])) {
                        $defaultCollation[$csLower] = strtolower((string) $row['Default collation']);
                    }
                }
            }
        }

        return [
            'collations'        => $collations,
            'charsets'          => $charsets,
            'default_collation' => $defaultCollation,
        ];
    }

    /**
     * Validate user-selected target charset and collation against destination capabilities.
     */
    private function validateTargetCharsetAndCollation(string $overrideCharset, string $overrideCollation, array $capabilities): void
    {
        $charsets = isset($capabilities['charsets']) && is_array($capabilities['charsets']) ? $capabilities['charsets'] : [];
        $collations = isset($capabilities['collations']) && is_array($capabilities['collations']) ? $capabilities['collations'] : [];

        $csLower = strtolower($overrideCharset);
        $colLower = strtolower($overrideCollation);

        if ($csLower !== '' && !empty($charsets) && empty($charsets[$csLower])) {
            throw new \RuntimeException("Selected target charset '{$overrideCharset}' is not supported by the destination database server.");
        }

        if ($colLower !== '' && !empty($collations) && !isset($collations[$colLower])) {
            throw new \RuntimeException("Selected target collation '{$overrideCollation}' is not supported by the destination database server.");
        }

        if ($csLower !== '' && $colLower !== '' && !empty($collations[$colLower]) && $collations[$colLower] !== $csLower) {
            throw new \RuntimeException("Selected target collation '{$overrideCollation}' is not compatible with charset '{$overrideCharset}'.");
        }
    }

    /**
     * Adapt CREATE/ALTER TABLE/DATABASE and SET NAMES statements for destination charset and collation compatibility.
     */
    private function adaptSqlStatementForInstaller(
        string $rawSql,
        array $capabilities,
        string $overrideCharset,
        string $overrideCollation,
        array &$warnings
    ): string {
        $trimmed = ltrim($rawSql);
        if (!preg_match('/^(?:CREATE\s+(?:TABLE|DATABASE)|ALTER\s+(?:TABLE|DATABASE)|SET\s+NAMES|\/\*!\d+\s+SET\s+NAMES)\b/i', $trimmed)) {
            return $rawSql;
        }

        $this->validateTargetCharsetAndCollation($overrideCharset, $overrideCollation, $capabilities);

        $collations = isset($capabilities['collations']) && is_array($capabilities['collations']) ? $capabilities['collations'] : [];
        $charsets = isset($capabilities['charsets']) && is_array($capabilities['charsets']) ? $capabilities['charsets'] : [];
        $defaultCols = isset($capabilities['default_collation']) && is_array($capabilities['default_collation']) ? $capabilities['default_collation'] : [];

        return $this->transformDdlOutsideLiteralsAndComments($rawSql, function (string $segment) use (
            $collations,
            $charsets,
            $defaultCols,
            $overrideCharset,
            $overrideCollation,
            &$warnings
        ): string {
            // 1. Explicit user override from Step 3 (keep SET NAMES utf8mb4 because database.sql stream is UTF-8 encoded)
            if ($overrideCharset !== '') {
                $segment = preg_replace('/(\b(?:DEFAULT\s+CHARSET|DEFAULT\s+CHARACTER\s+SET|CHARACTER\s+SET|CHARSET))(\s*=|\s+)[\'"]?[a-zA-Z0-9_]+[\'"]?/i', '${1}${2}' . $overrideCharset, $segment);
            }

            if ($overrideCollation !== '') {
                $segment = preg_replace('/(\bCOLLATE)(\s*=|\s+)[\'"]?[a-zA-Z0-9_]+[\'"]?/i', '${1}${2}' . $overrideCollation, $segment);
                return $segment;
            }

            // If user overrode charset without specifying collation, ensure existing COLLATE clauses are compatible with overrideCharset
            if ($overrideCharset !== '' && !empty($collations) && preg_match_all('/\bCOLLATE(?:\s*=|\s+)\s*[\'"]?([a-zA-Z0-9_]+)[\'"]?/i', $segment, $ovMatches)) {
                $csLower = strtolower($overrideCharset);
                $targetCol = $defaultCols[$csLower] ?? '';
                if ($targetCol === '') {
                    foreach ($collations as $cName => $cCharset) {
                        if ($cCharset === $csLower) {
                            $targetCol = $cName;
                            break;
                        }
                    }
                }
                if ($targetCol !== '') {
                    foreach (array_unique($ovMatches[1]) as $origCol) {
                        $origLower = strtolower($origCol);
                        if (($collations[$origLower] ?? '') !== $csLower) {
                            $segment = preg_replace('/(\bCOLLATE(?:\s*=|\s+)\s*[\'"]?)' . preg_quote($origCol, '/') . '([\'"]?)/i', '${1}' . $targetCol . '${2}', $segment);
                            $warnings[] = "Adjusted collation '{$origCol}' to '{$targetCol}' to match selected charset '{$overrideCharset}'.";
                        }
                    }
                }
                return $segment;
            }

            // 2. Automatic smart compatibility mapping when destination does not support source collation/charset
            if (!empty($charsets) && preg_match_all('/\b(?:DEFAULT\s+CHARSET|DEFAULT\s+CHARACTER\s+SET|CHARACTER\s+SET|CHARSET)(?:\s*=|\s+)\s*[\'"]?([a-zA-Z0-9_]+)[\'"]?/i', $segment, $csMatches)) {
                foreach (array_unique($csMatches[1]) as $origCs) {
                    $csLower = strtolower($origCs);
                    if (empty($charsets[$csLower]) && $csLower === 'utf8mb3' && !empty($charsets['utf8'])) {
                        $segment = preg_replace('/(\b(?:DEFAULT\s+CHARSET|DEFAULT\s+CHARACTER\s+SET|CHARACTER\s+SET|CHARSET)(?:\s*=|\s+)\s*[\'"]?)' . preg_quote($origCs, '/') . '([\'"]?)/i', '${1}utf8${2}', $segment);
                    }
                }
            }

            $exactMap = [
                'utf8mb3_general_ci' => 'utf8_general_ci',
                'utf8mb3_unicode_ci' => 'utf8_unicode_ci',
                'utf8mb3_bin'        => 'utf8_bin',
            ];
            $approximateMap = [
                'utf8mb4_0900_ai_ci'    => ['utf8mb4_unicode_ci'],
                'utf8mb4_uca1400_ai_ci' => ['utf8mb4_unicode_ci'],
                'utf8mb3_uca1400_ai_ci' => ['utf8mb3_unicode_ci', 'utf8_unicode_ci'],
                'utf8_uca1400_ai_ci'    => ['utf8_unicode_ci', 'utf8mb3_unicode_ci'],
            ];

            if (!empty($collations) && preg_match_all('/\bCOLLATE(?:\s*=|\s+)\s*[\'"]?([a-zA-Z0-9_]+)[\'"]?/i', $segment, $cMatches)) {
                foreach (array_unique($cMatches[1]) as $origCol) {
                    $origLower = strtolower($origCol);
                    if (isset($collations[$origLower])) {
                        continue;
                    }

                    $replacement = null;
                    if (isset($exactMap[$origLower]) && isset($collations[$exactMap[$origLower]])) {
                        $replacement = $exactMap[$origLower];
                    } elseif (isset($approximateMap[$origLower])) {
                        foreach ((array) $approximateMap[$origLower] as $cand) {
                            if (isset($collations[$cand])) {
                                $replacement = $cand;
                                break;
                            }
                        }
                    }

                    if ($replacement === null) {
                        throw new \RuntimeException("Unsupported collation '{$origCol}' on destination server; select a compatible Target Collation in Step 3 before starting deployment.");
                    }

                    $segment = preg_replace('/(\bCOLLATE(?:\s*=|\s+)\s*[\'"]?)' . preg_quote($origCol, '/') . '([\'"]?)/i', '${1}' . $replacement . '${2}', $segment);
                    $warnings[] = "Mapped unsupported collation '{$origCol}' to '{$replacement}' for destination compatibility.";
                }
            }

            return $segment;
        });
    }

    /**
     * Apply a callback only to unquoted SQL segments, preserving string literals,
     * backticked identifiers, and SQL comments verbatim.
     */
    private function transformDdlOutsideLiteralsAndComments(string $sql, callable $callback): string
    {
        $len = strlen($sql);
        $out = '';
        $buf = '';
        $i = 0;

        while ($i < $len) {
            $ch = $sql[$i];
            $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

            if ($ch === "'" || $ch === '"' || $ch === '`') {
                if ($buf !== '') {
                    $out .= $callback($buf);
                    $buf = '';
                }
                $quote = $ch;
                $start = $i;
                $i++;
                while ($i < $len) {
                    $c = $sql[$i];
                    if ($quote !== '`' && $c === '\\') {
                        $i += 2;
                        continue;
                    }
                    if ($c === $quote) {
                        if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                            $i += 2;
                            continue;
                        }
                        $i++;
                        break;
                    }
                    $i++;
                }
                $out .= substr($sql, $start, $i - $start);
                continue;
            }

            if (($ch === '-' && $next === '-') || $ch === '#') {
                if ($buf !== '') {
                    $out .= $callback($buf);
                    $buf = '';
                }
                $start = $i;
                $nl = strpos($sql, "\n", $i);
                $i = ($nl === false) ? $len : ($nl + 1);
                $out .= substr($sql, $start, $i - $start);
                continue;
            }

            if ($ch === '/' && $next === '*' && ($i + 2 >= $len || $sql[$i + 2] !== '!')) {
                if ($buf !== '') {
                    $out .= $callback($buf);
                    $buf = '';
                }
                $start = $i;
                $end = strpos($sql, '*/', $i + 2);
                $i = ($end === false) ? $len : ($end + 2);
                $out .= substr($sql, $start, $i - $start);
                continue;
            }

            $buf .= $ch;
            $i++;
        }

        if ($buf !== '') {
            $out .= $callback($buf);
        }

        return $out;
    }

    /**
     * Drop all existing tables and views on an active mysqli connection before importing.
     */
    private function dropExistingDatabaseTables(\mysqli $conn): int
    {
        $dropped = 0;
        $conn->query("SET FOREIGN_KEY_CHECKS=0");
        $res = $conn->query("SHOW FULL TABLES");
        if ($res) {
            $tables = [];
            $views = [];
            while ($row = $res->fetch_row()) {
                $tblName = (string) ($row[0] ?? '');
                $tblType = strtoupper((string) ($row[1] ?? 'BASE TABLE'));
                if ($tblName === '') {
                    continue;
                }
                if ($tblType === 'VIEW') {
                    $views[] = $tblName;
                } else {
                    $tables[] = $tblName;
                }
            }
            $res->free();

            foreach ($views as $v) {
                $safe = str_replace('`', '``', $v);
                if ($conn->query("DROP VIEW IF EXISTS `{$safe}`")) {
                    $dropped++;
                }
            }
            foreach ($tables as $t) {
                $safe = str_replace('`', '``', $t);
                if ($conn->query("DROP TABLE IF EXISTS `{$safe}`")) {
                    $dropped++;
                }
            }
        }
        return $dropped;
    }

    /**
     * Phase: Standalone database import.
     */
    private function deployImportDb()
    {
        $state = $this->loadDeployState(true);
        if (!$state || empty($state['db_sql_path']) || !file_exists($state['db_sql_path'])) {
            throw new \RuntimeException("Database SQL dump missing from staging directory.");
        }

        $creds = $state['db_creds'];
        $host = $creds['host'];
        $user = $creds['user'];
        $pass = $creds['pass'];
        $name = $creds['name'];

        $port = 3306;
        $socket = null;
        if (strpos($host, ':') !== false) {
            list($host, $portOrSocket) = explode(':', $host, 2);
            if (is_numeric($portOrSocket)) {
                $port = (int) $portOrSocket;
            } else {
                $socket = $portOrSocket;
            }
        }

        mysqli_report(MYSQLI_REPORT_OFF);
        $conn = @new mysqli($host, $user, $pass, $name, $port, $socket);
        if ($conn->connect_errno) {
            throw new \RuntimeException("Database connection failed: " . $this->sanitizeDbError($conn->connect_error));
        }

        $overrideCharset = preg_replace('/[^a-zA-Z0-9_]/', '', (string) ($dbCreds['charset'] ?? ''));
        $overrideCollation = preg_replace('/[^a-zA-Z0-9_]/', '', (string) ($dbCreds['collation'] ?? ''));
        $destCapabilities = $this->inspectDestinationCapabilities($conn);
        $this->validateTargetCharsetAndCollation($overrideCharset, $overrideCollation, $destCapabilities);

        // Keep connection charset utf8mb4 because exported database.sql is UTF-8 encoded;
        // MySQL will then convert/validate incoming UTF-8 strings against the target column charset.
        if (!@$conn->set_charset('utf8mb4')) {
            @$conn->set_charset('utf8');
        }

        // Ensure strict SQL mode (both transactional and non-transactional engines) so unrepresentable characters fail explicitly instead of silently corrupting
        $modeRes = $conn->query("SELECT @@SESSION.sql_mode");
        $curMode = ($modeRes && ($mRow = $modeRes->fetch_row())) ? (string) $mRow[0] : '';
        $modeAdditions = [];
        if (stripos($curMode, 'STRICT_TRANS_TABLES') === false) {
            $modeAdditions[] = 'STRICT_TRANS_TABLES';
        }
        if (stripos($curMode, 'STRICT_ALL_TABLES') === false) {
            $modeAdditions[] = 'STRICT_ALL_TABLES';
        }
        if (!empty($modeAdditions)) {
            $newMode = $curMode !== '' ? ($curMode . ',' . implode(',', $modeAdditions)) : implode(',', $modeAdditions);
            @$conn->query("SET SESSION sql_mode = '" . $conn->real_escape_string($newMode) . "'");
        } else {
            $newMode = $curMode;
        }
        $strictSqlMode = $newMode;

        $conn->query("SET FOREIGN_KEY_CHECKS=0");
        $ddlWarnings = [];

        $sqlPath = $state['db_sql_path'];
        $offset = (int) ($state['db_sql_offset'] ?? 0);
        $fileSize = filesize($sqlPath);

        if ($offset === 0) {
            $droppedCount = $this->dropExistingDatabaseTables($conn);
            if ($droppedCount > 0) {
                $this->logInstaller('INFO', "Dropped {$droppedCount} existing table(s)/view(s) in target database prior to import.");
            }
        }

        $fp = fopen($sqlPath, 'rb');
        if (!$fp) {
            throw new \RuntimeException("Cannot open database.sql for reading.");
        }

        if ($offset > 0) {
            fseek($fp, $offset);
        }

        $startTime = microtime(true);
        $budgetSeconds = 6.0; // Bounded slice budget
        $statementsRun = (int) ($state['db_statements'] ?? 0);

        $currentStmt = '';
        $inString = false;
        $stringChar = '';
        $escaped = false;
        $done = false;
        $yielded = false;
        $lastCompletedOffset = $offset;
        $currentOffset = $offset;

        try {
            while (!feof($fp)) {
                if ((microtime(true) - $startTime) >= $budgetSeconds && $lastCompletedOffset > $offset) {
                    $yielded = true;
                    break;
                }

                $lineStartOffset = ftell($fp);
                $line = fgets($fp, 65536);
                if ($line === false) break;

                // Skip full-line SQL comments when not inside a string or active statement
                if (!$inString && trim($currentStmt) === '') {
                    $trimmedLine = ltrim($line);
                    if ($trimmedLine === '' || strpos($trimmedLine, '--') === 0 || strpos($trimmedLine, '#') === 0) {
                        $lastCompletedOffset = ftell($fp);
                        continue;
                    }
                }

                $len = strlen($line);
                for ($i = 0; $i < $len; $i++) {
                    $ch = $line[$i];

                    if ($inString) {
                        if ($escaped) {
                            $escaped = false;
                        } elseif ($ch === '\\') {
                            $escaped = true;
                        } elseif ($ch === $stringChar) {
                            $inString = false;
                        }
                        $currentStmt .= $ch;
                    } else {
                        if ($ch === "'" || $ch === '"') {
                            $inString = true;
                            $stringChar = $ch;
                            $currentStmt .= $ch;
                        } elseif ($ch === ';') {
                            $stmtToExecute = trim($currentStmt);
                            $currentStmt = '';
                            if ($stmtToExecute !== '' && !preg_match('/^-- WBM_TABLE_CREATION_END/i', $stmtToExecute)) {
                                $stmtToExecute = $this->adaptSqlStatementForInstaller($stmtToExecute, $destCapabilities, $overrideCharset, $overrideCollation, $ddlWarnings);
                                $this->executeInstallerSqlStatement($conn, $stmtToExecute, $strictSqlMode, $ddlWarnings);
                                $statementsRun++;
                            }
                            $lastCompletedOffset = $lineStartOffset + $i + 1;
                            if ((microtime(true) - $startTime) >= $budgetSeconds) {
                                $yielded = true;
                                break 2;
                            }
                        } else {
                            $currentStmt .= $ch;
                        }
                    }
                }
            }

            if (!$yielded && feof($fp)) {
                // Execute trailing statement if present
                $stmtToExecute = trim($currentStmt);
                if ($stmtToExecute !== '' && !preg_match('/^-- WBM_TABLE_CREATION_END/i', $stmtToExecute)) {
                    $stmtToExecute = $this->adaptSqlStatementForInstaller($stmtToExecute, $destCapabilities, $overrideCharset, $overrideCollation, $ddlWarnings);
                    $this->executeInstallerSqlStatement($conn, $stmtToExecute, $strictSqlMode, $ddlWarnings);
                    $statementsRun++;
                }
                $lastCompletedOffset = ftell($fp);
                $done = true;
            }

            $currentOffset = $lastCompletedOffset;
        } finally {
            $conn->query("SET FOREIGN_KEY_CHECKS=1");
            $conn->close();
            fclose($fp);
        }

        $state['db_sql_offset'] = $currentOffset;
        $state['db_statements'] = $statementsRun;
        if (!empty($ddlWarnings)) {
            foreach (array_unique($ddlWarnings) as $dw) {
                $this->logInstaller('WARNING', $dw);
            }
        }

        $pct = ($fileSize > 0) ? min(100, round(($currentOffset / $fileSize) * 100)) : 100;
        $overallProgress = 10 + round($pct * 0.4); // 10% to 50%
        $this->saveDeployState($state);

        if ($done) {
            $this->logInstaller('INFO', "Database import completed ({$statementsRun} statements executed).");
            echo json_encode([
                'success'    => true,
                'phase'      => 'import_db',
                'done'       => true,
                'next_phase' => 'extract_files',
                'progress'   => 50,
                'message'    => "Database import complete ({$statementsRun} statements executed). Starting file extraction...",
            ]);
        } else {
            $this->logInstaller('INFO', "Database import slice progress: {$pct}% ({$statementsRun} statements).");
            echo json_encode([
                'success'    => true,
                'phase'      => 'import_db',
                'done'       => false,
                'next_phase' => 'import_db',
                'progress'   => $overallProgress,
                'message'    => "Importing database ({$pct}% processed, {$statementsRun} statements)...",
            ]);
        }
    }

    /**
     * Execute a single SQL statement during standalone import, retrying Error 1406
     * (legacy oversized column values from non-strict source servers) without strict mode
     * while preserving strict charset validation (e.g. Error 1366).
     *
     * @param \mysqli $conn
     * @param string  $stmtToExecute
     * @param string  $strictSqlMode
     * @param array   $ddlWarnings
     * @return void
     */
    private function executeInstallerSqlStatement(\mysqli $conn, string $stmtToExecute, string $strictSqlMode, array &$ddlWarnings): void
    {
        $res = $conn->query($stmtToExecute);
        if (!$res && (int) $conn->errno === 1406) {
            $origErr = $this->sanitizeDbError($conn->error);
            $nonStrictParts = array_filter(
                array_map('trim', explode(',', $strictSqlMode)),
                static function ($m) {
                    return $m !== '' && strcasecmp($m, 'STRICT_TRANS_TABLES') !== 0 && strcasecmp($m, 'STRICT_ALL_TABLES') !== 0;
                }
            );
            $relaxedMode = !empty($nonStrictParts) ? implode(',', $nonStrictParts) : 'NO_AUTO_VALUE_ON_ZERO';

            try {
                @$conn->query("SET SESSION sql_mode = '" . $conn->real_escape_string($relaxedMode) . "'");
                $res = $conn->query($stmtToExecute);
                if ($res) {
                    $ddlWarnings[] = "Legacy oversized column value truncated during import ({$origErr}).";
                    return;
                }
            } finally {
                @$conn->query("SET SESSION sql_mode = '" . $conn->real_escape_string($strictSqlMode) . "'");
            }
        }

        if (!$res && $conn->errno) {
            throw new \RuntimeException("SQL execution error: " . $this->sanitizeDbError($conn->error));
        }
    }

    /**
     * Phase: Standalone file extraction with path traversal validation.
     */
    private function deployExtractFiles(string $zipPath)
    {
        $state = $this->loadDeployState(true);
        $stagingFilesDir = WBM_STAGING_DIR . DIRECTORY_SEPARATOR . 'files';
        if (!file_exists($stagingFilesDir) && !@mkdir($stagingFilesDir, 0755, true)) {
            throw new \RuntimeException('Failed to create standalone staging files directory.');
        }

        // Extraction already finished and staged files are being copied into place: continue that, never re-extract.
        if (!empty($state['promote']) && is_array($state['promote'])) {
            $this->deployPromoteFiles($state, realpath($stagingFilesDir) ?: $stagingFilesDir, null);
            return;
        }

        if (class_exists('WbmArchiveReader') && WbmArchiveReader::isWbmaFile($zipPath)) {
            $manifest = $state['manifest'] ?? null;
            $manifestHashes = [];
            $manifestRolling = [];
            if (is_array($manifest) && !empty($manifest['entries']) && is_array($manifest['entries'])) {
                foreach ($manifest['entries'] as $me) {
                    if (isset($me['name'], $me['sha256'])) {
                        $manifestHashes[$me['name']] = $me['sha256'];
                    }
                    if (isset($me['name'], $me['rolling_sha256'])) {
                        $manifestRolling[$me['name']] = $me['rolling_sha256'];
                    }
                }
            }
            $wbmaCursor = isset($state['wbma_cursor']) && is_array($state['wbma_cursor']) ? $state['wbma_cursor'] : [];
            $res = WbmArchiveReader::extractSlice($zipPath, $stagingFilesDir, $wbmaCursor, 5.0, [
                'skip_regex'       => '/(?:^|\/)(?:wbm_backup_[a-f0-9_]+\.(?:zip|wbma)|wbm_installer_.*\.php|\.wbm_installer_done\.lock|\.(?:zip|wbma)\.part)$/i',
                'manifest_hashes'  => $manifestHashes,
                'manifest_rolling' => $manifestRolling,
            ]);
            if (empty($res['success'])) {
                $this->logInstaller('ERROR', 'Staged .wbma extraction failed: ' . ($res['error'] ?? 'Unknown error') . '. Staging preserved.');
                throw new \RuntimeException($res['error'] ?? 'Failed to extract .wbma archive.');
            }
            $state['wbma_cursor'] = $res['cursor'];
            $state['files_extracted'] = (int) ($res['cursor']['files_extracted'] ?? 0);
            $totalFiles = (int) ($res['cursor']['total_entries'] ?? 0);
            $isDone = !empty($res['done']);
            if ($isDone) {
                // Extraction finished. Copying every staged file into the site is a long, separate operation:
                // run it as resumable time-budgeted slices so the UI sees real progress instead of one silent request.
                $extractedList = is_array($res['cursor']['extracted_list'] ?? null) ? $res['cursor']['extracted_list'] : [];
                $this->logInstaller('INFO', "File extraction completed ({$state['files_extracted']} files staged). Deploying staged files into place.");
                $state['promote'] = ['index' => 0, 'promoted' => 0, 'started' => time()];
                $this->deployPromoteFiles($state, $stagingFilesDir, $extractedList);
                return;
            }
            $this->saveDeployState($state);
            $pct = (int) round($res['cursor']['progress_pct'] ?? 0);
            $overallProgress = 50 + round($pct * 0.25); // extraction occupies 50-75%; deploying staged files 75-90%
            $this->logInstaller('INFO', "File extraction slice progress: {$pct}% ({$state['files_extracted']}/{$totalFiles} files).");
            echo json_encode([
                'success'    => true,
                'phase'      => 'extract_files',
                'done'       => false,
                'next_phase' => 'extract_files',
                'progress'   => $overallProgress,
                'message'    => "Extracting files ({$state['files_extracted']} of {$totalFiles} files, {$pct}%)...",
            ]);
            return;
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new \RuntimeException("Failed to open backup ZIP archive for file extraction.");
        }

        $manifest = $state['manifest'] ?? null;
        $entries = $manifest['entries'] ?? [];
        $totalEntries = count($entries);

        $cursor = (int) ($state['file_cursor'] ?? 0);
        $extractedCount = (int) ($state['files_extracted'] ?? 0);
        $stagedList = is_array($state['staged_files_list'] ?? null) ? $state['staged_files_list'] : [];

        $startTime = microtime(true);
        $batchLimit = 150; // Extract in bounded batches
        $processedThisSlice = 0;

        $targetBase = realpath($stagingFilesDir) ?: $stagingFilesDir;

        while ($cursor < $totalEntries && $processedThisSlice < $batchLimit && (microtime(true) - $startTime) < 5.0) {
            $entry = $entries[$cursor];
            $cursor++;
            $processedThisSlice++;

            $relPath = $entry['name'] ?? '';
            if ($relPath === '' || $relPath === 'manifest.json' || $relPath === 'database.sql') {
                continue;
            }

            // Path Traversal Defenses: reject ../, absolute, Windows drives, null bytes
            if (
                strpos($relPath, '..') !== false ||
                strpos($relPath, "\0") !== false ||
                preg_match('/^[a-zA-Z]:/', $relPath) ||
                strpos($relPath, '/') === 0 ||
                strpos($relPath, '\\') === 0
            ) {
                $zip->close();
                throw new \RuntimeException("Security violation: rejected unsafe archive entry path `{$relPath}`.");
            }

            $destFilePath = $targetBase . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relPath);

            $isDir = (substr($relPath, -1) === '/' || substr($relPath, -1) === '\\');
            if ($isDir) {
                if (!file_exists($destFilePath)) {
                    @mkdir($destFilePath, 0755, true);
                }
                continue;
            }

            // Symlink defenses: reject if destination is or parent is a symlink
            if (is_link($destFilePath)) {
                @unlink($destFilePath);
                throw new \RuntimeException("Security violation: destination file `{$relPath}` is a symbolic link.");
            }

            $destDir = dirname($destFilePath);
            $parentCheck = $destDir;
            while ($parentCheck && strlen($parentCheck) >= strlen($targetBase)) {
                if (is_link($parentCheck)) {
                    throw new \RuntimeException("Security violation: destination directory contains a symbolic link: `{$parentCheck}`.");
                }
                $parentCheck = dirname($parentCheck);
            }

            if (!file_exists($destDir)) {
                @mkdir($destDir, 0755, true);
            }

            // Check if archive entry exists in ZIP
            $entryIdx = $zip->locateName($relPath);
            if ($entryIdx === false) {
                throw new \RuntimeException("Missing archive entry expected from manifest: `{$relPath}`.");
            }

            // Reject if archive entry is a symbolic link
            $opsys = 0;
            $attr = 0;
            if (method_exists($zip, 'getExternalAttributesIndex')) {
                $zip->getExternalAttributesIndex($entryIdx, $opsys, $attr);
                if ((($attr >> 16) & 0170000) === 0120000) {
                    throw new \RuntimeException("Security violation: rejected symbolic link entry `{$relPath}`.");
                }
            }

            // Check manifest SHA-256 requirement
            $expectedHash = $entry['sha256'] ?? '';
            if (empty($expectedHash) || !preg_match('/^[a-f0-9]{64}$/i', $expectedHash)) {
                throw new \RuntimeException("Manifest entry `{$relPath}` is missing a valid SHA-256 checksum.");
            }

            // Stream extract from zip into staging directory with byte & SHA-256 verification
            $stream = $zip->getStream($relPath);
            if (!$stream) {
                $zip->close();
                throw new \RuntimeException("Cannot open stream for archive entry `{$relPath}`.");
            }

            $outFp = @fopen($destFilePath, 'wb');
            if (!$outFp) {
                fclose($stream);
                $zip->close();
                throw new \RuntimeException("Cannot open staging path for writing: `{$relPath}`.");
            }

            $hashCtx = hash_init('sha256');
            $copiedBytes = 0;
            $writeError = false;
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    $writeError = true;
                    break;
                }
                if ($chunk !== '') {
                    $len = strlen($chunk);
                    $written = @fwrite($outFp, $chunk);
                    if ($written === false || $written < $len) {
                        $writeError = true;
                        break;
                    }
                    $copiedBytes += $written;
                    hash_update($hashCtx, $chunk);
                }
            }
            fclose($outFp);
            fclose($stream);

            $actualDiskSize = @filesize($destFilePath);
            $actualHash = hash_final($hashCtx);
            if ($writeError || $actualDiskSize === false || (int) $actualDiskSize !== $copiedBytes || $actualHash !== strtolower($expectedHash)) {
                @unlink($destFilePath);
                $zip->close();
                throw new \RuntimeException("Integrity or write failure for staged file `{$relPath}`.");
            }

            $stagedList[] = str_replace('\\', '/', ltrim($relPath, '/\\'));
            $extractedCount++;
        }

        $zip->close();

        $state['file_cursor'] = $cursor;
        $state['files_extracted'] = $extractedCount;
        $state['staged_files_list'] = $stagedList;

        $isDone = ($cursor >= $totalEntries);
        if ($isDone) {
            $this->logInstaller('INFO', "File extraction completed ({$extractedCount} files staged). Deploying staged files into place.");
            $state['promote'] = ['index' => 0, 'promoted' => 0, 'started' => time()];
            $this->deployPromoteFiles($state, $targetBase, $stagedList);
            return;
        }
        $this->saveDeployState($state);
        $pct = ($totalEntries > 0) ? min(100, round(($cursor / $totalEntries) * 100)) : 100;
        $overallProgress = 50 + round($pct * 0.25); // extraction occupies 50-75%; deploying staged files 75-90%

        $this->logInstaller('INFO', "File extraction slice progress: {$pct}% ({$cursor}/{$totalEntries} entries staged).");
        echo json_encode([
            'success'    => true,
            'phase'      => 'extract_files',
            'done'       => false,
            'next_phase' => 'extract_files',
            'progress'   => $overallProgress,
            'message'    => "Staging files ({$cursor} of {$totalEntries} entries, {$pct}%)...",
        ]);
    }

    /**
     * Copy staged files into the destination in time-budgeted slices (resumable via $state['promote']),
     * persisting and returning real progress after every slice.
     *
     * @param array|null $list Staged relative paths; null resumes from the list stored in the deploy state.
     */
    /** @var float Seconds a single promotion slice may run before it reports progress and yields. */
    private $promoteBudgetSeconds = 5.0;

    private function deployPromoteFiles(array &$state, string $stagingBase, ?array $list): void
    {
        if ($list === null) {
            $list = is_array($state['wbma_cursor']['extracted_list'] ?? null)
                ? $state['wbma_cursor']['extracted_list']
                : (is_array($state['staged_files_list'] ?? null) ? $state['staged_files_list'] : []);
        }
        $promo = is_array($state['promote'] ?? null) ? $state['promote'] : ['index' => 0, 'promoted' => 0, 'started' => time()];
        $total = count($list);
        if (isset($promo['total']) && (int) $promo['total'] !== $total) {
            // Never report a half-finished deployment as complete because the persisted list is missing or changed
            throw new \RuntimeException('Staged file list is missing or changed; cannot safely resume file deployment. Staging preserved.');
        }
        $promo['total'] = $total;
        $index = (int) ($promo['index'] ?? 0);
        $next = $index;

        $promotedNow = $this->promoteStagedFiles($stagingBase, $list, $state, $index, microtime(true) + $this->promoteBudgetSeconds, $next);
        $promo['promoted'] = (int) ($promo['promoted'] ?? 0) + $promotedNow;
        $promo['index'] = $next;
        $elapsed = max(0, time() - (int) ($promo['started'] ?? time()));
        $isDone = ($next >= $total);

        if ($isDone) {
            $state['files_promoted'] = (int) $promo['promoted'];
            unset($state['promote']);
            $state['activity'] = ['phase' => 'extract_files', 'step' => 'promote_files', 'label' => 'Deploying files into place', 'processed' => $total, 'total' => $total, 'updated' => time(), 'complete' => true];
            $this->saveDeployState($state);
            $this->logInstaller('INFO', "Deployed staged files into place ({$state['files_promoted']} files copied in {$elapsed}s).");
            echo json_encode([
                'success'    => true,
                'phase'      => 'extract_files',
                'done'       => true,
                'next_phase' => 'search_replace',
                'progress'   => 90,
                'message'    => "File extraction complete ({$state['files_promoted']} files deployed). Proceeding to database search & replace...",
            ]);
            return;
        }

        $state['promote'] = $promo;
        $pct = ($total > 0) ? (int) floor(($next / $total) * 100) : 100;
        $state['activity'] = ['phase' => 'extract_files', 'step' => 'promote_files', 'label' => 'Deploying files into place', 'processed' => $next, 'total' => $total, 'started' => (int) $promo['started'], 'updated' => time(), 'complete' => false];
        $this->saveDeployState($state);
        $this->logInstaller('INFO', "Deploying staged files into place: {$next}/{$total} ({$pct}%, {$elapsed}s elapsed).");
        echo json_encode([
            'success'      => true,
            'phase'        => 'extract_files',
            'done'         => false,
            'next_phase'   => 'extract_files',
            'progress'     => 75 + (int) round(($total > 0 ? $next / $total : 1) * 15),
            'message'      => "Extraction complete. Deploying files into the site directory ({$next} of {$total} files, {$pct}%, {$elapsed}s elapsed)...",
            'step'         => 'promote_files',
            'step_label'   => 'Deploying files into place',
            'processed'    => $next,
            'total'        => $total,
            'elapsed_s'    => $elapsed,
        ]);
    }

    /**
     * Promote validated files from staging into WBM_TARGET_DIR with explicit failure detection.
     */
    private function promoteStagedFiles(string $stagingBase, array $relativePaths, array &$state, int $startIndex = 0, ?float $deadline = null, ?int &$nextIndex = null): int
    {
        $destBase = realpath(WBM_TARGET_DIR) ?: WBM_TARGET_DIR;
        $destNormRoot = rtrim(str_replace('\\', '/', $destBase), '/') . '/';
        $promotedCount = 0;
        $relativePaths = array_values($relativePaths);
        $totalPaths = count($relativePaths);
        $nextIndex = $totalPaths;

        for ($idx = max(0, $startIndex); $idx < $totalPaths; $idx++) {
            // Optional time budget: stop between files (always after at least one file) so the caller can report progress and resume
            if ($deadline !== null && $idx > $startIndex && microtime(true) >= $deadline) {
                $nextIndex = $idx;
                return $promotedCount;
            }
            $rel = $relativePaths[$idx];
            $cleanRel = ltrim(str_replace('\\', '/', (string) $rel), '/');
            if ($cleanRel === '' || $cleanRel === 'database.sql' || $cleanRel === 'manifest.json') {
                continue;
            }
            if (strpos($cleanRel, '..') !== false || strpos($cleanRel, "\0") !== false) {
                throw new \RuntimeException("Unsafe staged relative path `{$cleanRel}`. Staging preserved.");
            }

            $baseName = basename($cleanRel);
            if (preg_match('/^(?:wbm_backup_[a-f0-9_]+\.(?:zip|wbma)|wbm_installer_.*\.php|\.wbm_.*)$/i', $baseName)) {
                continue;
            }

            $srcPath = $stagingBase . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanRel);
            $dstPath = $destBase . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanRel);

            $dstNorm = str_replace('\\', '/', $dstPath);
            if (strpos($dstNorm, $destNormRoot) !== 0) {
                throw new \RuntimeException("Destination path escapes target root: `{$cleanRel}`. Staging preserved.");
            }

            if (!file_exists($srcPath) || is_link($srcPath)) {
                $state['partial_files'] = ($promotedCount > 0);
                $this->saveDeployState($state);
                throw new \RuntimeException("Staged source missing or symlinked for `{$cleanRel}` after {$promotedCount} promoted files. Staging preserved.");
            }

            if (is_link($dstPath)) {
                $state['partial_files'] = ($promotedCount > 0);
                $this->saveDeployState($state);
                throw new \RuntimeException("Refusing to overwrite symlink target `{$cleanRel}` after {$promotedCount} promoted files. Staging preserved.");
            }

            $parentDir = dirname($dstPath);
            if (!file_exists($parentDir) && !@mkdir($parentDir, 0755, true)) {
                $state['partial_files'] = ($promotedCount > 0);
                $this->saveDeployState($state);
                throw new \RuntimeException("Failed to create destination directory for `{$cleanRel}` after {$promotedCount} promoted files. Staging preserved.");
            }

            $srcSize = @filesize($srcPath);
            $tmpDest = $dstPath . '.wbm_tmp_' . bin2hex(random_bytes(4));
            $copiedTmp = @copy($srcPath, $tmpDest);
            $tmpSize = $copiedTmp ? @filesize($tmpDest) : false;
            if (!$copiedTmp || $srcSize === false || $tmpSize === false || (int) $tmpSize !== (int) $srcSize) {
                @unlink($tmpDest);
                $state['partial_files'] = ($promotedCount > 0);
                $this->saveDeployState($state);
                throw new \RuntimeException("Failed to stage-copy destination file `{$cleanRel}` after {$promotedCount} promoted files. Staging preserved.");
            }

            if (file_exists($dstPath) && !@unlink($dstPath)) {
                if (!@rename($tmpDest, $dstPath) && !@copy($tmpDest, $dstPath)) {
                    @unlink($tmpDest);
                    $state['partial_files'] = ($promotedCount > 0);
                    $this->saveDeployState($state);
                    throw new \RuntimeException("Failed to replace destination file `{$cleanRel}` after {$promotedCount} promoted files. Staging preserved.");
                }
                @unlink($tmpDest);
            } elseif (!@rename($tmpDest, $dstPath)) {
                $copiedDirect = @copy($tmpDest, $dstPath);
                $dstSize = $copiedDirect ? @filesize($dstPath) : false;
                @unlink($tmpDest);
                if (!$copiedDirect || $dstSize === false || (int) $dstSize !== (int) $srcSize) {
                    $state['partial_files'] = ($promotedCount > 0);
                    $this->saveDeployState($state);
                    throw new \RuntimeException("Failed to promote destination file `{$cleanRel}` after {$promotedCount} promoted files. Staging preserved.");
                }
            }

            $promotedCount++;
        }

        return $promotedCount;
    }

    /**
     * Phase: Generate or update wp-config.php with destination parameters and fresh salts.
     */
    private function deployConfigureWp()
    {
        $state = $this->loadDeployState(true);
        $creds = $state['db_creds'];
        $wpConfigPath = WBM_TARGET_DIR . DIRECTORY_SEPARATOR . 'wp-config.php';

        $host = $creds['host'];
        $user = $creds['user'];
        $pass = $creds['pass'];
        $name = $creds['name'];
        $prefix = $creds['prefix'];

        // Generate fresh cryptographically secure authentication keys & salts
        $salts = [
            'AUTH_KEY'         => bin2hex(random_bytes(32)),
            'SECURE_AUTH_KEY'  => bin2hex(random_bytes(32)),
            'LOGGED_IN_KEY'    => bin2hex(random_bytes(32)),
            'NONCE_KEY'        => bin2hex(random_bytes(32)),
            'AUTH_SALT'        => bin2hex(random_bytes(32)),
            'SECURE_AUTH_SALT' => bin2hex(random_bytes(32)),
            'LOGGED_IN_SALT'   => bin2hex(random_bytes(32)),
            'NONCE_SALT'       => bin2hex(random_bytes(32)),
        ];

        if (file_exists($wpConfigPath)) {
            $content = @file_get_contents($wpConfigPath);
            if ($content === false) {
                throw new \RuntimeException('Failed to read existing wp-config.php.');
            }

            $requiredDefines = [
                'DB_NAME'     => (string) $name,
                'DB_USER'     => (string) $user,
                'DB_PASSWORD' => (string) $pass,
                'DB_HOST'     => (string) $host,
            ];
            $optionalDefines = [
                'DB_CHARSET' => !empty($creds['charset']) ? (string) $creds['charset'] : 'utf8mb4',
                'DB_COLLATE' => !empty($creds['collation']) ? (string) $creds['collation'] : '',
            ];

            $content = $this->transformWpConfigContents(
                $content,
                $requiredDefines,
                (string) $prefix,
                $optionalDefines,
                !empty($creds['charset']) || !empty($creds['collation'])
            );

            // Preserve existing authentication keys/salts; insert only if missing from wp-config.php
            $parsedAfter = $this->inspectWpConfigTokens($content);
            $missingSalts = [];
            foreach ($salts as $saltKey => $saltVal) {
                if (empty($parsedAfter['constants'][$saltKey])) {
                    $missingSalts[] = 'define( ' . var_export($saltKey, true) . ', ' . var_export($saltVal, true) . ' );';
                }
            }
            if (!empty($missingSalts)) {
                $saltBlock = implode("\n", $missingSalts);
                if (strpos($content, "/* That's all, stop editing!") !== false) {
                    $content = str_replace("/* That's all, stop editing!", $saltBlock . "\n/* That's all, stop editing!", $content);
                } else {
                    $content = rtrim($content) . "\n" . $saltBlock . "\n";
                }
            }

            // Structurally verify written values before persisting (reports key names only, never secrets)
            $this->verifyWpConfigValues($content, $requiredDefines, (string) $prefix);
            foreach ($this->wpConfigWarnings as $cfgWarning) {
                $this->logInstaller('WARNING', 'wp-config.php: ' . $cfgWarning);
            }

            if (@file_put_contents($wpConfigPath, $content, LOCK_EX) === false) {
                throw new \RuntimeException('Failed to write updated wp-config.php.');
            }
        } else {
            // Generate clean standard wp-config.php
            $newConfig = "<?php\n/**\n * WordPress Base Configuration generated by WP Backup & Migrator Standalone Installer\n */\n\n";
            $newConfig .= "define( 'DB_NAME', " . var_export($name, true) . " );\n";
            $newConfig .= "define( 'DB_USER', " . var_export($user, true) . " );\n";
            $newConfig .= "define( 'DB_PASSWORD', " . var_export($pass, true) . " );\n";
            $newConfig .= "define( 'DB_HOST', " . var_export($host, true) . " );\n";
            $cfgCharset = !empty($creds['charset']) ? (string) $creds['charset'] : 'utf8mb4';
            $cfgCollate = !empty($creds['collation']) ? (string) $creds['collation'] : '';
            $newConfig .= "define( 'DB_CHARSET', " . var_export($cfgCharset, true) . " );\n";
            $newConfig .= "define( 'DB_COLLATE', " . var_export($cfgCollate, true) . " );\n\n";

            foreach ($salts as $key => $saltVal) {
                $newConfig .= "define( '{$key}', " . var_export($saltVal, true) . " );\n";
            }
            $newConfig .= "\n\$table_prefix = " . var_export($prefix, true) . ";\n\n";
            $newConfig .= "define( 'WP_DEBUG', false );\n\n";
            $newConfig .= "if ( ! defined( 'ABSPATH' ) ) {\n\tdefine( 'ABSPATH', __DIR__ . '/' );\n}\n\n";
            $newConfig .= "require_once ABSPATH . 'wp-settings.php';\n";

            if (@file_put_contents($wpConfigPath, $newConfig, LOCK_EX) === false) {
                throw new \RuntimeException('Failed to create wp-config.php.');
            }
        }

        // Update or generate .htaccess for destination subpath
        $destUrl = (string) ($state['dest_url'] ?? '');
        $destPath = parse_url($destUrl, PHP_URL_PATH);
        $baseDir = '/' . trim((string)$destPath, '/') . '/';
        if ($baseDir === '//') {
            $baseDir = '/';
        }

        $htaccessPath = WBM_TARGET_DIR . DIRECTORY_SEPARATOR . '.htaccess';
        $htaccessContent = "# BEGIN WordPress\n"
            . "<IfModule mod_rewrite.c>\n"
            . "RewriteEngine On\n"
            . "RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\n"
            . "RewriteBase {$baseDir}\n"
            . "RewriteRule ^index\\.php$ - [L]\n"
            . "RewriteCond %{REQUEST_FILENAME} !-f\n"
            . "RewriteCond %{REQUEST_FILENAME} !-d\n"
            . "RewriteRule . {$baseDir}index.php [L]\n"
            . "</IfModule>\n"
            . "# END WordPress\n";

        @file_put_contents($htaccessPath, $htaccessContent, LOCK_EX);

        // Ensure permalink_structure in database does not retain placeholder escapes
        try {
            $conn = @new \mysqli($host, $user, $pass, $name);
            if (!$conn->connect_errno) {
                $optRes = $conn->query("SELECT `option_value` FROM `{$prefix}options` WHERE `option_name` = 'permalink_structure'");
                if ($optRes && ($row = $optRes->fetch_assoc())) {
                    $currentPermalinks = $row['option_value'];
                    if (strpos($currentPermalinks, '{1b3bb90fce1384b6fab012b9de236c724d04a84f00cd8210159e9b49534b1bee}') !== false) {
                        $cleanedPermalinks = str_replace('{1b3bb90fce1384b6fab012b9de236c724d04a84f00cd8210159e9b49534b1bee}', '%', $currentPermalinks);
                        $escPerm = $conn->real_escape_string($cleanedPermalinks);
                        $conn->query("UPDATE `{$prefix}options` SET `option_value` = '{$escPerm}' WHERE `option_name` = 'permalink_structure'");
                    }
                }
                $conn->close();
            }
        } catch (\Throwable $ignored) {
            // Non-critical option update
        }

        $this->logInstaller('INFO', 'wp-config.php generated/updated successfully.');

        echo json_encode([
            'success'    => true,
            'phase'      => 'configure_wp',
            'done'       => true,
            'next_phase' => 'verify_migration',
            'progress'   => 96,
            'message'    => 'WordPress configuration updated. Running migration verification checks...',
        ]);
    }

    /**
     * Decode a PHP single- or double-quoted string literal token.
     */
    private function decodePhpStringLiteral(string $tokenText): string
    {
        if (strlen($tokenText) < 2) {
            return '';
        }
        $quote = $tokenText[0];
        $inner = substr($tokenText, 1, -1);
        if ($quote === "'") {
            return str_replace(["\\\\", "\\'"], ["\\", "'"], $inner);
        }
        return stripcslashes($inner);
    }

    /**
     * Tokenize wp-config.php to locate top-level unconditional vs conditional/scoped
     * define() statements and $table_prefix assignments with exact byte offsets.
     */
    private function inspectWpConfigTokens(string $src): array
    {
        if (!function_exists('token_get_all')) {
            throw new \RuntimeException('PHP tokenizer extension is required to safely transform wp-config.php.');
        }

        $tokens = token_get_all($src);
        $count = count($tokens);
        $offsets = [];
        $pos = 0;
        for ($i = 0; $i < $count; $i++) {
            $offsets[$i] = $pos;
            $pos += strlen(is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i]);
        }

        $nextSig = static function (int $idx) use ($tokens, $count): int {
            for ($j = $idx + 1; $j < $count; $j++) {
                if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                return $j;
            }
            return -1;
        };

        $prevSig = static function (int $idx) use ($tokens): int {
            for ($j = $idx - 1; $j >= 0; $j--) {
                if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                return $j;
            }
            return -1;
        };

        $constants = [];
        $tablePrefixes = [];
        $hasDynamicDefine = false;

        $braceDepth = 0;
        $colonDepth = 0;
        $bracelessStmt = false;

        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];
            $id = is_array($tok) ? $tok[0] : null;
            $text = is_array($tok) ? $tok[1] : $tok;

            if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT) {
                continue;
            }

            if ($text === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $braceDepth++;
                continue;
            }
            if ($text === '}') {
                $braceDepth = max(0, $braceDepth - 1);
                continue;
            }
            if (in_array($id, [T_ENDIF, T_ENDWHILE, T_ENDFOR, T_ENDFOREACH, T_ENDSWITCH], true)) {
                $colonDepth = max(0, $colonDepth - 1);
                continue;
            }
            if ($text === ';') {
                if ($bracelessStmt) {
                    $bracelessStmt = false;
                }
                continue;
            }

            // Detect control-flow headers to distinguish conditional/colon/braceless scopes
            if (in_array($id, [T_IF, T_ELSEIF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH], true)) {
                $openP = $nextSig($i);
                if ($openP !== -1 && (!is_array($tokens[$openP]) && $tokens[$openP] === '(')) {
                    $pDepth = 0;
                    $k = $openP;
                    for (; $k < $count; $k++) {
                        $tStr = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
                        if ($tStr === '(') {
                            $pDepth++;
                        } elseif ($tStr === ')') {
                            $pDepth--;
                            if ($pDepth === 0) {
                                break;
                            }
                        }
                    }
                    $afterCond = $nextSig($k);
                    if ($afterCond !== -1) {
                        $acText = is_array($tokens[$afterCond]) ? $tokens[$afterCond][1] : $tokens[$afterCond];
                        if ($acText === ':') {
                            $colonDepth++;
                        } elseif ($acText !== '{') {
                            $bracelessStmt = true;
                        }
                    }
                }
                continue;
            }
            if ($id === T_ELSE) {
                $afterElse = $nextSig($i);
                if ($afterElse !== -1) {
                    $aeTok = $tokens[$afterElse];
                    $aeId = is_array($aeTok) ? $aeTok[0] : null;
                    $aeText = is_array($aeTok) ? $aeTok[1] : $aeTok;
                    if ($aeText === ':') {
                        $colonDepth++;
                    } elseif ($aeText !== '{' && $aeId !== T_IF) {
                        $bracelessStmt = true;
                    }
                }
                continue;
            }

            $isUnconditional = ($braceDepth === 0 && $colonDepth === 0 && !$bracelessStmt);

            // Detect define( ... );
            if ($id === T_STRING && strtolower($text) === 'define') {
                $pIdx = $prevSig($i);
                $pId = ($pIdx !== -1 && is_array($tokens[$pIdx])) ? $tokens[$pIdx][0] : null;
                if (in_array($pId, [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW, T_FUNCTION, T_CONST], true)) {
                    continue;
                }
                $openIdx = $nextSig($i);
                if ($openIdx === -1 || is_array($tokens[$openIdx]) || $tokens[$openIdx] !== '(') {
                    continue;
                }

                $args = [[]];
                $argIndex = 0;
                $pDepth = 0;
                $closeIdx = -1;
                for ($k = $openIdx; $k < $count; $k++) {
                    $t = $tokens[$k];
                    $tid = is_array($t) ? $t[0] : null;
                    $tstr = is_array($t) ? $t[1] : $t;
                    if ($tid === T_WHITESPACE || $tid === T_COMMENT || $tid === T_DOC_COMMENT) {
                        continue;
                    }
                    if ($tstr === '(') {
                        $pDepth++;
                        if ($pDepth === 1) {
                            continue;
                        }
                    } elseif ($tstr === ')') {
                        $pDepth--;
                        if ($pDepth === 0) {
                            $closeIdx = $k;
                            break;
                        }
                    } elseif ($tstr === ',' && $pDepth === 1) {
                        $argIndex++;
                        $args[$argIndex] = [];
                        continue;
                    }
                    if ($pDepth >= 1) {
                        $args[$argIndex][] = $t;
                    }
                }

                if ($closeIdx === -1) {
                    continue;
                }
                $semiIdx = $nextSig($closeIdx);
                if ($semiIdx === -1 || is_array($tokens[$semiIdx]) || $tokens[$semiIdx] !== ';') {
                    continue;
                }

                $arg0 = $args[0] ?? [];
                $arg1 = $args[1] ?? [];
                if (count($arg0) === 1 && is_array($arg0[0]) && $arg0[0][0] === T_CONSTANT_ENCAPSED_STRING) {
                    $constName = $this->decodePhpStringLiteral($arg0[0][1]);
                    $isLiteral = (count($arg1) === 1 && is_array($arg1[0]) && $arg1[0][0] === T_CONSTANT_ENCAPSED_STRING);
                    $litVal = $isLiteral ? $this->decodePhpStringLiteral($arg1[0][1]) : null;
                    $constants[$constName][] = [
                        'start'         => $offsets[$i],
                        'end'           => $offsets[$semiIdx] + 1,
                        'unconditional' => $isUnconditional,
                        'is_literal'    => $isLiteral,
                        'literal_value' => $litVal,
                    ];
                } elseif ($isUnconditional) {
                    $hasDynamicDefine = true;
                }

                $i = $semiIdx;
                if ($bracelessStmt) {
                    $bracelessStmt = false;
                }
                continue;
            }

            // Detect $table_prefix = <expr>;
            if ($id === T_VARIABLE && $text === '$table_prefix') {
                $eqIdx = $nextSig($i);
                if ($eqIdx !== -1 && !is_array($tokens[$eqIdx]) && $tokens[$eqIdx] === '=') {
                    $rhsSig = [];
                    $pD = 0;
                    $bD = 0;
                    $semiIdx = -1;
                    for ($k = $eqIdx + 1; $k < $count; $k++) {
                        $t = $tokens[$k];
                        $tid = is_array($t) ? $t[0] : null;
                        $tstr = is_array($t) ? $t[1] : $t;
                        if ($tid === T_WHITESPACE || $tid === T_COMMENT || $tid === T_DOC_COMMENT) {
                            continue;
                        }
                        if ($tstr === '(') {
                            $pD++;
                        } elseif ($tstr === ')') {
                            $pD = max(0, $pD - 1);
                        } elseif ($tstr === '[') {
                            $bD++;
                        } elseif ($tstr === ']') {
                            $bD = max(0, $bD - 1);
                        } elseif ($tstr === ';' && $pD === 0 && $bD === 0) {
                            $semiIdx = $k;
                            break;
                        }
                        $rhsSig[] = $t;
                    }
                    if ($semiIdx !== -1) {
                        $isLiteral = (count($rhsSig) === 1 && is_array($rhsSig[0]) && $rhsSig[0][0] === T_CONSTANT_ENCAPSED_STRING);
                        $litVal = $isLiteral ? $this->decodePhpStringLiteral($rhsSig[0][1]) : null;
                        $tablePrefixes[] = [
                            'start'         => $offsets[$i],
                            'end'           => $offsets[$semiIdx] + 1,
                            'unconditional' => $isUnconditional,
                            'is_literal'    => $isLiteral,
                            'literal_value' => $litVal,
                        ];
                        $i = $semiIdx;
                        if ($bracelessStmt) {
                            $bracelessStmt = false;
                        }
                    }
                }
            }
        }

        return [
            'constants'          => $constants,
            'table_prefix'       => $tablePrefixes,
            'has_dynamic_define' => $hasDynamicDefine,
        ];
    }

    /**
     * Safely transform literal and dynamic DB configuration in an existing wp-config.php.
     */
    /** @var string[] Non-fatal wp-config findings from the last transform/verify (keys only, never values). */
    private $wpConfigWarnings = [];

    private function transformWpConfigContents(
        string $src,
        array $requiredDefines,
        string $tablePrefix,
        array $optionalDefines = [],
        bool $insertOptionalIfMissing = false
    ): string {
        $this->wpConfigWarnings = [];
        $parsed = $this->inspectWpConfigTokens($src);
        $constants = $parsed['constants'];
        $edits = [];
        $missingOptional = [];

        $processList = function (string $label, array $occurrences, string $replacementCode, bool $required) use (&$edits): bool {
            $unconditional = [];
            foreach ($occurrences as $occ) {
                if (empty($occ['unconditional'])) {
                    throw new \RuntimeException("Cannot safely transform wp-config.php: '{$label}' is defined inside a conditional branch or scoped block.");
                }
                $unconditional[] = $occ;
            }

            if (empty($unconditional)) {
                if ($required) {
                    throw new \RuntimeException("Cannot safely transform wp-config.php: required definition for '{$label}' was not found.");
                }
                return false;
            }

            if (count($unconditional) > 1) {
                // Duplicate definitions. PHP honours only the FIRST executed define()/assignment, so replacing the
                // first one fully fixes the effective value (this is the known failure where an earlier WBM run
                // appended literals after a dynamic original). Nothing marks later literals as WBM-generated, so
                // they are NEVER deleted (they may be user-authored); they are inert and only reported by key.
                // A later non-literal duplicate has unknowable semantics, so fail closed.
                for ($d = 1; $d < count($unconditional); $d++) {
                    if (empty($unconditional[$d]['is_literal'])) {
                        throw new \RuntimeException("Cannot safely transform wp-config.php: multiple competing definitions found for '{$label}'.");
                    }
                }
                $this->wpConfigWarnings[] = "{$label}: " . (count($unconditional) - 1) . ' shadowed duplicate definition(s) left in place (inert, not removed because their origin cannot be established)';
            }

            $edits[] = [
                'start'       => $unconditional[0]['start'],
                'end'         => $unconditional[0]['end'],
                'replacement' => $replacementCode,
                'trim_eol'    => false,
            ];
            return true;
        };

        foreach ($requiredDefines as $constName => $val) {
            $code = 'define( ' . var_export($constName, true) . ', ' . var_export($val, true) . ' );';
            $processList($constName, $constants[$constName] ?? [], $code, true);
        }

        foreach ($optionalDefines as $constName => $val) {
            $code = 'define( ' . var_export($constName, true) . ', ' . var_export($val, true) . ' );';
            $found = $processList($constName, $constants[$constName] ?? [], $code, false);
            if (!$found && $insertOptionalIfMissing) {
                $missingOptional[] = $code;
            }
        }

        $prefixCode = '$table_prefix = ' . var_export($tablePrefix, true) . ';';
        $processList('$table_prefix', $parsed['table_prefix'] ?? [], $prefixCode, true);

        // Apply edits in reverse byte-offset order so earlier offsets never shift
        usort($edits, static function (array $a, array $b): int {
            return $b['start'] <=> $a['start'];
        });

        $updated = $src;
        foreach ($edits as $edit) {
            $end = $edit['end'];
            if (!empty($edit['trim_eol'])) {
                if (substr($updated, $end, 2) === "\r\n") {
                    $end += 2;
                } elseif (substr($updated, $end, 1) === "\n") {
                    $end += 1;
                }
            }
            $updated = substr_replace($updated, $edit['replacement'], $edit['start'], $end - $edit['start']);
        }

        if (!empty($missingOptional)) {
            $block = implode("\n", $missingOptional);
            if (strpos($updated, "/* That's all, stop editing!") !== false) {
                $updated = str_replace("/* That's all, stop editing!", $block . "\n/* That's all, stop editing!", $updated);
            } else {
                $updated = rtrim($updated) . "\n" . $block . "\n";
            }
        }

        return $updated;
    }

    /**
     * Structurally verify that wp-config.php defines all required DB constants and $table_prefix
     * as single unconditional literals matching the expected destination values (never exposing secrets).
     */
    private function verifyWpConfigValues(string $src, array $expectedDefines, string $expectedPrefix): void
    {
        $parsed = $this->inspectWpConfigTokens($src);
        $constants = $parsed['constants'];

        foreach ($expectedDefines as $constName => $expectedVal) {
            $occs = $constants[$constName] ?? [];
            if (count($occs) < 1) {
                throw new \RuntimeException("wp-config.php verification failed: no definition found for '{$constName}'.");
            }
            for ($d = 1; $d < count($occs); $d++) {
                // Later definitions are shadowed by the first (inert) only if they are plain unconditional literals
                if (empty($occs[$d]['unconditional']) || empty($occs[$d]['is_literal'])) {
                    throw new \RuntimeException("wp-config.php verification failed: unresolved competing definition for '{$constName}'.");
                }
            }
            $occ = $occs[0];
            if (empty($occ['unconditional']) || empty($occ['is_literal']) || $occ['literal_value'] !== $expectedVal) {
                throw new \RuntimeException("wp-config.php verification failed: '{$constName}' does not resolve to the destination value.");
            }
        }

        $pOccs = $parsed['table_prefix'] ?? [];
        for ($d = 1; $d < count($pOccs); $d++) {
            if (empty($pOccs[$d]['unconditional']) || empty($pOccs[$d]['is_literal'])) {
                throw new \RuntimeException('wp-config.php verification failed: unresolved competing $table_prefix assignment.');
            }
        }
        if (count($pOccs) < 1 || empty($pOccs[0]['unconditional']) || empty($pOccs[0]['is_literal']) || $pOccs[0]['literal_value'] !== $expectedPrefix) {
            throw new \RuntimeException('wp-config.php verification failed: $table_prefix does not match destination prefix.');
        }
    }

    /**
     * Phase: Standalone Serialization-Safe Search & Replace in destination MySQL database.
     */
    private function deploySearchReplace()
    {
        $state = $this->loadDeployState(true);
        $creds = $state['db_creds'] ?? null;
        if (!$creds) {
            throw new \RuntimeException("Database credentials missing from deployment session.");
        }

        $sourceUrl  = trim((string) ($state['source_url'] ?? ($_POST['source_url'] ?? '')));
        $destUrl    = trim((string) ($state['dest_url'] ?? ($_POST['dest_url'] ?? '')));
        $sourcePath = trim((string) ($state['source_path'] ?? ($_POST['source_path'] ?? '')));
        $destPath   = trim((string) ($state['dest_path'] ?? ($_POST['dest_path'] ?? WBM_TARGET_DIR)));

        $rawPairs = [];
        if (!empty($sourceUrl) && !empty($destUrl) && rtrim($sourceUrl, '/') !== rtrim($destUrl, '/')) {
            $rawPairs[$sourceUrl] = $destUrl;
        }
        if (!empty($sourcePath) && !empty($destPath) && rtrim($sourcePath, '/\\') !== rtrim($destPath, '/\\')) {
            $rawPairs[$sourcePath] = $destPath;
        }

        // If no pairs require replacement, skip straight to configure_wp
        if (empty($rawPairs)) {
            echo json_encode([
                'success'    => true,
                'phase'      => 'search_replace',
                'done'       => true,
                'next_phase' => 'configure_wp',
                'progress'   => 94,
                'message'    => 'No URL or path replacements required. Proceeding to WordPress configuration...',
            ]);
            return;
        }

        $normalizedPairs = $this->normalizePairs($rawPairs);

        $host = $creds['host'];
        $user = $creds['user'];
        $pass = $creds['pass'];
        $name = $creds['name'];
        $prefix = $creds['prefix'] ?? 'wp_';

        $port = 3306;
        $socket = null;
        if (strpos($host, ':') !== false) {
            list($host, $portOrSocket) = explode(':', $host, 2);
            if (is_numeric($portOrSocket)) {
                $port = (int) $portOrSocket;
            } else {
                $socket = $portOrSocket;
            }
        }

        mysqli_report(MYSQLI_REPORT_OFF);
        $conn = @new \mysqli($host, $user, $pass, $name, $port, $socket);
        if ($conn->connect_errno) {
            throw new \RuntimeException("Database connection failed during search & replace: " . $this->sanitizeDbError($conn->connect_error));
        }

        $srState = $state['sr_state'] ?? [];
        $result = $this->runStandaloneSearchReplaceSlice($conn, $normalizedPairs, $srState, $prefix, 4.5);
        $conn->close();

        if (!$result['success']) {
            throw new \RuntimeException("Search and replace failed: " . ($result['error'] ?? 'Unknown error'));
        }

        $state['sr_state'] = $result['state'];
        $this->saveDeployState($state);

        if ($result['done']) {
            $updated = (int) $result['rows_updated'];
            $cells   = (int) $result['cells_replaced'];
            $this->logInstaller('INFO', "Search & replace completed ({$updated} rows updated, {$cells} cells replaced).");
            echo json_encode([
                'success'    => true,
                'phase'      => 'search_replace',
                'done'       => true,
                'next_phase' => 'configure_wp',
                'progress'   => 95,
                'message'    => "Search & replace complete ({$updated} rows updated, {$cells} cells replaced). Generating WordPress configuration...",
                'stats'      => $result,
            ]);
        } else {
            $progress = 90 + round(($result['progress'] ?? 0) * 0.05); // 90% to 95%
            echo json_encode([
                'success'    => true,
                'phase'      => 'search_replace',
                'done'       => false,
                'next_phase' => 'search_replace',
                'progress'   => $progress,
                'message'    => "Processing search & replace in table {$result['current_table']} ({$result['tables_processed']} of {$result['total_tables']} tables)...",
                'stats'      => $result,
            ]);
        }
    }

    /**
     * Phase: Run migration verification checks.
     */
    private function deployVerifyMigration()
    {
        $state = $this->loadDeployState(true);
        $creds = $state['db_creds'] ?? null;
        if (!$creds) {
            throw new \RuntimeException("Database credentials missing from deployment session.");
        }

        $host = $creds['host'];
        $user = $creds['user'];
        $pass = $creds['pass'];
        $name = $creds['name'];
        $prefix = $creds['prefix'] ?? 'wp_';
        $configHost = (string) $creds['host']; // wp-config.php stores host[:port|:socket] verbatim

        $port = 3306;
        $socket = null;
        if (strpos($host, ':') !== false) {
            list($host, $portOrSocket) = explode(':', $host, 2);
            if (is_numeric($portOrSocket)) {
                $port = (int) $portOrSocket;
            } else {
                $socket = $portOrSocket;
            }
        }

        mysqli_report(MYSQLI_REPORT_OFF);
        $conn = @new \mysqli($host, $user, $pass, $name, $port, $socket);
        if ($conn->connect_errno) {
            throw new \RuntimeException("Database connection failed during verification: " . $this->sanitizeDbError($conn->connect_error));
        }

        // Verify the final wp-config.php structurally resolves to the destination credentials
        $wpConfigPath = WBM_TARGET_DIR . DIRECTORY_SEPARATOR . 'wp-config.php';
        if (!file_exists($wpConfigPath) && file_exists(dirname(WBM_TARGET_DIR) . DIRECTORY_SEPARATOR . 'wp-config.php')) {
            $wpConfigPath = dirname(WBM_TARGET_DIR) . DIRECTORY_SEPARATOR . 'wp-config.php';
        }
        $wpConfigContent = @file_get_contents($wpConfigPath);
        if ($wpConfigContent === false) {
            $conn->close();
            throw new \RuntimeException('Verification failed: destination wp-config.php is missing or unreadable.');
        }
        try {
            $this->verifyWpConfigValues($wpConfigContent, [
                'DB_NAME'     => (string) $name,
                'DB_USER'     => (string) $user,
                'DB_PASSWORD' => (string) $pass,
                'DB_HOST'     => $configHost,
            ], (string) $prefix);
        } catch (\Throwable $cfgErr) {
            $conn->close();
            throw $cfgErr;
        }

        $destUrl = trim((string) ($state['dest_url'] ?? ''));
        $sourceUrl = trim((string) ($state['source_url'] ?? ''));
        $sourcePath = trim((string) ($state['source_path'] ?? ''));

        $report = $this->runVerificationChecks($conn, WBM_TARGET_DIR, [
            'destination_url' => $destUrl,
            'source_url'      => $sourceUrl,
            'source_path'     => $sourcePath,
            'table_prefix'    => $prefix,
        ]);

        $conn->close();

        if (!empty($report['summary']['failed'])) {
            $this->logInstaller('ERROR', "Migration verification failed ({$report['summary']['failed']} failed check(s)).");
            throw new \RuntimeException("Migration verification failed ({$report['summary']['failed']} failed check(s)).");
        }

        $state['verification'] = $report;
        $this->saveDeployState($state);
        $this->logInstaller('INFO', "Migration verification completed ({$report['summary']['passed']} passed, {$report['summary']['failed']} failed).");

        echo json_encode([
            'success'      => true,
            'phase'        => 'verify_migration',
            'done'         => true,
            'next_phase'   => 'cleanup',
            'progress'     => 100,
            'message'      => "Migration verification complete. {$report['summary']['passed']} checks passed.",
            'verification' => $report,
        ]);
    }

    /**
     * Action: Migration Preview (AJAX endpoint).
     */
    private function actionMigrationPreview()
    {
        $state = $this->loadDeployState(false) ?? [];
        $creds = $state['db_creds'] ?? [
            'host'   => trim((string) ($_POST['db_host'] ?? 'localhost')),
            'user'   => trim((string) ($_POST['db_user'] ?? '')),
            'pass'   => (string) ($_POST['db_pass'] ?? ''),
            'name'   => trim((string) ($_POST['db_name'] ?? '')),
            'prefix' => trim((string) ($_POST['db_prefix'] ?? 'wp_')),
        ];

        $sourceUrl  = trim((string) ($_POST['source_url'] ?? ''));
        $destUrl    = trim((string) ($_POST['dest_url'] ?? ''));
        $sourcePath = trim((string) ($_POST['source_path'] ?? ''));
        $destPath   = trim((string) ($_POST['dest_path'] ?? WBM_TARGET_DIR));

        $rawPairs = [];
        if (!empty($sourceUrl) && !empty($destUrl) && rtrim($sourceUrl, '/') !== rtrim($destUrl, '/')) {
            $rawPairs[$sourceUrl] = $destUrl;
        }
        if (!empty($sourcePath) && !empty($destPath) && rtrim($sourcePath, '/\\') !== rtrim($destPath, '/\\')) {
            $rawPairs[$sourcePath] = $destPath;
        }

        $normalizedPairs = $this->normalizePairs($rawPairs);

        // Connect to database
        $host = $creds['host'];
        $user = $creds['user'];
        $pass = $creds['pass'];
        $name = $creds['name'];

        $port = 3306;
        $socket = null;
        if (strpos($host, ':') !== false) {
            list($host, $portOrSocket) = explode(':', $host, 2);
            if (is_numeric($portOrSocket)) $port = (int) $portOrSocket;
            else $socket = $portOrSocket;
        }

        mysqli_report(MYSQLI_REPORT_OFF);
        $conn = @new \mysqli($host, $user, $pass, $name, $port, $socket);
        if ($conn->connect_errno) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => "Database connection failed: " . $this->sanitizeDbError($conn->connect_error)]);
            return;
        }

        $tRes = $conn->query("SHOW TABLES");
        $tables = [];
        if ($tRes) {
            while ($row = $tRes->fetch_row()) {
                if (strpos($row[0], 'wbm_') === false) {
                    $tables[] = $row[0];
                }
            }
            $tRes->free();
        }

        $matchingTables = [];
        $totalMatches = 0;
        $primaryKeys = array_slice(array_keys($normalizedPairs), 0, 4);

        foreach ($tables as $tbl) {
            $cRes = $conn->query("SHOW FULL COLUMNS FROM `{$tbl}`");
            $textCols = [];
            if ($cRes) {
                while ($c = $cRes->fetch_assoc()) {
                    $type = strtolower($c['Type']);
                    if (strpos($type, 'char') !== false || strpos($type, 'text') !== false) {
                        $textCols[] = $c['Field'];
                    }
                }
                $cRes->free();
            }

            if (empty($textCols) || empty($primaryKeys)) continue;

            $colWheres = [];
            foreach ($textCols as $col) {
                $kw = [];
                foreach ($primaryKeys as $key) {
                    $kw[] = "`{$col}` LIKE '%" . $conn->real_escape_string($key) . "%'";
                }
                $colWheres[] = '(' . implode(' OR ', $kw) . ')';
            }

            $wSql = implode(' OR ', $colWheres);
            $cntRes = $conn->query("SELECT COUNT(*) FROM `{$tbl}` WHERE {$wSql}");
            $cnt = ($cntRes && ($r = $cntRes->fetch_row())) ? (int)$r[0] : 0;
            if ($cntRes) $cntRes->free();

            if ($cnt > 0) {
                $matchingTables[$tbl] = ['matches' => $cnt, 'columns' => $textCols];
                $totalMatches += $cnt;
            }
        }

        $conn->close();

        echo json_encode([
            'success'         => true,
            'tables_count'    => count($tables),
            'matching_tables' => $matchingTables,
            'total_matches'   => $totalMatches,
            'pairs'           => $normalizedPairs,
        ]);
    }

    /**
     * Action: Migration Verification (AJAX endpoint).
     */
    private function actionMigrationVerify()
    {
        $state = $this->loadDeployState(false) ?? [];
        $creds = $state['db_creds'] ?? [
            'host'   => trim((string) ($_POST['db_host'] ?? 'localhost')),
            'user'   => trim((string) ($_POST['db_user'] ?? '')),
            'pass'   => (string) ($_POST['db_pass'] ?? ''),
            'name'   => trim((string) ($_POST['db_name'] ?? '')),
            'prefix' => trim((string) ($_POST['db_prefix'] ?? 'wp_')),
        ];

        $host = $creds['host'];
        $user = $creds['user'];
        $pass = $creds['pass'];
        $name = $creds['name'];
        $prefix = $creds['prefix'] ?? 'wp_';

        $port = 3306;
        $socket = null;
        if (strpos($host, ':') !== false) {
            list($host, $portOrSocket) = explode(':', $host, 2);
            if (is_numeric($portOrSocket)) $port = (int) $portOrSocket;
            else $socket = $portOrSocket;
        }

        mysqli_report(MYSQLI_REPORT_OFF);
        $conn = @new \mysqli($host, $user, $pass, $name, $port, $socket);
        if ($conn->connect_errno) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => "Database connection failed: " . $this->sanitizeDbError($conn->connect_error)]);
            return;
        }

        $destUrl    = trim((string) ($_POST['dest_url'] ?? ($state['dest_url'] ?? '')));
        $sourceUrl  = trim((string) ($_POST['source_url'] ?? ($state['source_url'] ?? '')));
        $sourcePath = trim((string) ($_POST['source_path'] ?? ($state['source_path'] ?? '')));

        $report = $this->runVerificationChecks($conn, WBM_TARGET_DIR, [
            'destination_url' => $destUrl,
            'source_url'      => $sourceUrl,
            'source_path'     => $sourcePath,
            'table_prefix'    => $prefix,
        ]);

        $conn->close();

        echo json_encode([
            'success'      => true,
            'verification' => $report,
        ]);
    }

    /**
     * Sliced standalone search and replace execution.
     */
    private function runStandaloneSearchReplaceSlice(\mysqli $conn, array $normalizedPairs, array $state, string $prefix, float $timeBudget = 4.5): array
    {
        $startTime = microtime(true);

        if (!isset($state['tables']) || !is_array($state['tables'])) {
            $tables = [];
            $res = $conn->query("SHOW TABLES");
            if ($res) {
                while ($row = $res->fetch_array()) {
                    $tbl = $row[0];
                    if (strpos($tbl, 'wbm_') === false && strpos($tbl, 'wbm_probe_') === false) {
                        $tables[] = $tbl;
                    }
                }
                $res->free();
            }
            $state['tables']           = $tables;
            $state['table_index']      = 0;
            $state['last_pk']          = 0;
            $state['offset']           = 0;
            $state['tables_processed'] = 0;
            $state['rows_examined']    = 0;
            $state['rows_updated']     = 0;
            $state['cells_replaced']   = 0;
        }

        $tables          = $state['tables'];
        $totalTables     = count($tables);
        $tableIndex      = (int) ($state['table_index'] ?? 0);
        $lastPk          = $state['last_pk'] ?? 0;
        $offset          = (int) ($state['offset'] ?? 0);
        $tablesProcessed = (int) ($state['tables_processed'] ?? 0);
        $rowsExamined    = (int) ($state['rows_examined'] ?? 0);
        $rowsUpdated     = (int) ($state['rows_updated'] ?? 0);
        $cellsReplaced   = (int) ($state['cells_replaced'] ?? 0);

        $chunkSize = 250;

        while ($tableIndex < $totalTables && (microtime(true) - $startTime) < $timeBudget) {
            $table = $tables[$tableIndex];
            $cleanTable = preg_replace('/[^a-zA-Z0-9_$]/', '', $table);

            $colRes = $conn->query("SHOW FULL COLUMNS FROM `{$cleanTable}`");
            $textCols = [];
            $pk = null;
            if ($colRes) {
                while ($col = $colRes->fetch_assoc()) {
                    $field = $col['Field'];
                    $type = strtolower($col['Type']);
                    if ($col['Key'] === 'PRI' && $pk === null) {
                        $pk = $field;
                    }
                    if (strpos($type, 'char') !== false || strpos($type, 'text') !== false) {
                        $textCols[] = $field;
                    }
                }
                $colRes->free();
            }

            if (empty($textCols)) {
                $tableIndex++;
                $tablesProcessed++;
                $lastPk = 0;
                $offset = 0;
                continue;
            }

            if (!empty($pk)) {
                $cleanPk = preg_replace('/[^a-zA-Z0-9_$]/', '', $pk);
                $escapedPk = is_numeric($lastPk) ? (int)$lastPk : "'" . $conn->real_escape_string((string)$lastPk) . "'";
                $query = "SELECT * FROM `{$cleanTable}` WHERE `{$cleanPk}` > {$escapedPk} ORDER BY `{$cleanPk}` ASC LIMIT {$chunkSize}";
            } else {
                $query = "SELECT * FROM `{$cleanTable}` LIMIT {$chunkSize} OFFSET {$offset}";
            }

            $rowsRes = $conn->query($query);
            $rows = [];
            if ($rowsRes) {
                while ($r = $rowsRes->fetch_assoc()) {
                    $rows[] = $r;
                }
                $rowsRes->free();
            }

            if (empty($rows)) {
                $tableIndex++;
                $tablesProcessed++;
                $lastPk = 0;
                $offset = 0;
                continue;
            }

            foreach ($rows as $row) {
                $rowsExamined++;
                $updates = [];

                foreach ($textCols as $col) {
                    if (!isset($row[$col]) || null === $row[$col]) continue;
                    $orig = $row[$col];
                    $newVal = $this->replaceSerializationSafe($orig, $normalizedPairs);
                    if ($newVal !== $orig) {
                        $updates[$col] = $newVal;
                        $cellsReplaced++;
                    }
                }

                if (!empty($updates)) {
                    $setParts = [];
                    foreach ($updates as $col => $val) {
                        $cleanCol = preg_replace('/[^a-zA-Z0-9_$]/', '', $col);
                        $escapedVal = "'" . $conn->real_escape_string($val) . "'";
                        $setParts[] = "`{$cleanCol}` = {$escapedVal}";
                    }
                    $setSql = implode(', ', $setParts);
                    if (!empty($pk) && isset($row[$pk])) {
                        $cleanPk = preg_replace('/[^a-zA-Z0-9_$]/', '', $pk);
                        $escapedPkVal = is_numeric($row[$pk]) ? (int)$row[$pk] : "'" . $conn->real_escape_string((string)$row[$pk]) . "'";
                        $conn->query("UPDATE `{$cleanTable}` SET {$setSql} WHERE `{$cleanPk}` = {$escapedPkVal} LIMIT 1");
                    } else {
                        $firstCol = array_key_first($row);
                        $cleanFirst = preg_replace('/[^a-zA-Z0-9_$]/', '', $firstCol);
                        $escapedFirst = "'" . $conn->real_escape_string((string)$row[$firstCol]) . "'";
                        $conn->query("UPDATE `{$cleanTable}` SET {$setSql} WHERE `{$cleanFirst}` = {$escapedFirst} LIMIT 1");
                    }
                    $rowsUpdated++;
                }

                if (!empty($pk) && isset($row[$pk])) {
                    $lastPk = $row[$pk];
                }
                $offset++;
            }
        }

        $isDone = ($tableIndex >= $totalTables);
        $progress = ($totalTables > 0) ? min(100, round(($tableIndex / $totalTables) * 100)) : 100;
        if ($isDone) $progress = 100;

        $state['table_index']      = $tableIndex;
        $state['last_pk']          = $lastPk;
        $state['offset']           = $offset;
        $state['tables_processed'] = $tablesProcessed;
        $state['rows_examined']    = $rowsExamined;
        $state['rows_updated']     = $rowsUpdated;
        $state['cells_replaced']   = $cellsReplaced;

        $currentTable = ($tableIndex < $totalTables) ? $tables[$tableIndex] : 'Completed';

        return [
            'success'          => true,
            'done'             => $isDone,
            'progress'         => $progress,
            'current_table'    => $currentTable,
            'tables_processed' => $tablesProcessed,
            'total_tables'     => $totalTables,
            'rows_examined'    => $rowsExamined,
            'rows_updated'     => $rowsUpdated,
            'cells_replaced'   => $cellsReplaced,
            'state'            => $state,
        ];
    }

    /**
     * Standalone post-migration verification checks.
     */
    private function runVerificationChecks(\mysqli $conn, string $baseDir, array $options): array
    {
        $prefix = preg_replace('/[^a-zA-Z0-9_$]/', '', $options['table_prefix'] ?? 'wp_');
        $destUrl = !empty($options['destination_url']) ? rtrim($options['destination_url'], '/') : null;
        $sourceUrl = !empty($options['source_url']) ? rtrim($options['source_url'], '/') : null;
        $sourcePath = !empty($options['source_path']) ? rtrim($options['source_path'], '/\\') : null;

        $checks = [];

        // 1. DB Connectivity
        $verRes = $conn->query("SELECT VERSION()");
        if ($verRes && ($r = $verRes->fetch_row())) {
            $checks[] = [
                'id' => 'db_connectivity',
                'name' => 'Database Connectivity',
                'status' => 'pass',
                'message' => "Database connected successfully (MySQL {$r[0]}).",
            ];
            $verRes->free();
        } else {
            $checks[] = [
                'id' => 'db_connectivity',
                'name' => 'Database Connectivity',
                'status' => 'fail',
                'message' => 'Could not query MySQL database version.',
            ];
        }

        // 2. Required Core Tables
        $requiredBase = ['options', 'posts', 'postmeta', 'users', 'usermeta', 'comments', 'commentmeta', 'terms', 'term_taxonomy', 'term_relationships'];
        $existingTables = [];
        $tRes = $conn->query("SHOW TABLES");
        if ($tRes) {
            while ($row = $tRes->fetch_row()) {
                $existingTables[] = $row[0];
            }
            $tRes->free();
        }

        $missing = [];
        foreach ($requiredBase as $b) {
            if (!in_array($prefix . $b, $existingTables, true)) {
                $missing[] = $prefix . $b;
            }
        }
        if (empty($missing)) {
            $checks[] = [
                'id' => 'required_tables',
                'name' => 'WordPress Core Database Tables',
                'status' => 'pass',
                'message' => "All " . count($requiredBase) . " core WordPress database tables verified.",
            ];
        } else {
            $checks[] = [
                'id' => 'required_tables',
                'name' => 'WordPress Core Database Tables',
                'status' => 'fail',
                'message' => "Missing required core WordPress tables: " . implode(', ', $missing),
            ];
        }

        // 3. URL Consistency
        $siteUrlRes = $conn->query("SELECT `option_value` FROM `{$prefix}options` WHERE `option_name` = 'siteurl' LIMIT 1");
        $siteUrl = ($siteUrlRes && ($r = $siteUrlRes->fetch_row())) ? $r[0] : null;
        if ($siteUrlRes) $siteUrlRes->free();

        $homeUrlRes = $conn->query("SELECT `option_value` FROM `{$prefix}options` WHERE `option_name` = 'home' LIMIT 1");
        $homeUrl = ($homeUrlRes && ($r = $homeUrlRes->fetch_row())) ? $r[0] : null;
        if ($homeUrlRes) $homeUrlRes->free();

        if ($destUrl && $siteUrl) {
            $siteUrlClean = rtrim($siteUrl, '/');
            $expectedClean = rtrim($destUrl, '/');
            if ($siteUrlClean === $expectedClean) {
                $checks[] = [
                    'id' => 'url_consistency',
                    'name' => 'Site URL & Home Consistency',
                    'status' => 'pass',
                    'message' => "Destination URL matches target URL ({$expectedClean}).",
                    'details' => ['siteurl' => $siteUrl, 'home' => $homeUrl],
                ];
            } else {
                $checks[] = [
                    'id' => 'url_consistency',
                    'name' => 'Site URL & Home Consistency',
                    'status' => 'warning',
                    'message' => "Database siteurl ({$siteUrlClean}) does not match expected target ({$expectedClean}).",
                    'details' => ['siteurl' => $siteUrl, 'home' => $homeUrl, 'expected' => $destUrl],
                ];
            }
        } else {
            $checks[] = [
                'id' => 'url_consistency',
                'name' => 'Site URL & Home Consistency',
                'status' => $siteUrl ? 'pass' : 'fail',
                'message' => $siteUrl ? "Database URLs: siteurl={$siteUrl}, home={$homeUrl}." : "siteurl option missing in `{$prefix}options`.",
            ];
        }

        // 4. Remaining references
        $warnings = [];
        if ($sourceUrl) {
            $escUrl = $conn->real_escape_string($sourceUrl);
            $optRes = $conn->query("SELECT COUNT(*) FROM `{$prefix}options` WHERE `option_value` LIKE '%{$escUrl}%'");
            $optCnt = ($optRes && ($r = $optRes->fetch_row())) ? (int)$r[0] : 0;
            if ($optRes) $optRes->free();

            $postRes = $conn->query("SELECT COUNT(*) FROM `{$prefix}posts` WHERE `post_content` LIKE '%{$escUrl}%' OR `guid` LIKE '%{$escUrl}%'");
            $postCnt = ($postRes && ($r = $postRes->fetch_row())) ? (int)$r[0] : 0;
            if ($postRes) $postRes->free();

            if ($optCnt > 0 || $postCnt > 0) {
                $warnings[] = "Found {$optCnt} in options and {$postCnt} in posts still referencing old URL ({$sourceUrl}).";
            }
        }
        if (!empty($warnings)) {
            $checks[] = [
                'id' => 'remaining_references',
                'name' => 'Remaining Source References',
                'status' => 'warning',
                'message' => implode(' ', $warnings),
            ];
        } else {
            $checks[] = [
                'id' => 'remaining_references',
                'name' => 'Remaining Source References',
                'status' => 'pass',
                'message' => "Zero remaining references to old source URL detected in core tables.",
            ];
        }

        // 5. wp-config.php
        $wpConfigPath = $baseDir . DIRECTORY_SEPARATOR . 'wp-config.php';
        if (file_exists($wpConfigPath)) {
            $checks[] = [
                'id' => 'wp_config',
                'name' => 'WordPress Configuration (wp-config.php)',
                'status' => 'pass',
                'message' => 'wp-config.php generated and verified.',
            ];
        } else {
            $checks[] = [
                'id' => 'wp_config',
                'name' => 'WordPress Configuration (wp-config.php)',
                'status' => 'fail',
                'message' => 'wp-config.php is missing.',
            ];
        }

        // 6. Uploads
        $contentDir = $baseDir . DIRECTORY_SEPARATOR . 'wp-content';
        $uploadsDir = $contentDir . DIRECTORY_SEPARATOR . 'uploads';
        if (!file_exists($uploadsDir)) {
            @mkdir($uploadsDir, 0755, true);
        }
        if (file_exists($uploadsDir) && is_writable($uploadsDir)) {
            $checks[] = [
                'id' => 'uploads_dir',
                'name' => 'Uploads Directory Accessibility',
                'status' => 'pass',
                'message' => 'wp-content/uploads exists and is writable.',
            ];
        } else {
            $checks[] = [
                'id' => 'uploads_dir',
                'name' => 'Uploads Directory Accessibility',
                'status' => 'warning',
                'message' => 'wp-content/uploads is not writable by PHP.',
            ];
        }

        // 7. Admin user
        $uRes = $conn->query("SELECT COUNT(*) FROM `{$prefix}users`");
        $uCnt = ($uRes && ($r = $uRes->fetch_row())) ? (int)$r[0] : 0;
        if ($uRes) $uRes->free();

        $checks[] = [
            'id' => 'admin_user',
            'name' => 'User Accounts',
            'status' => $uCnt > 0 ? 'pass' : 'warning',
            'message' => $uCnt > 0 ? "Found {$uCnt} registered user(s)." : "Zero user accounts found in `{$prefix}users`.",
        ];

        $passed = 0; $warningsCount = 0; $failed = 0;
        foreach ($checks as $c) {
            if ($c['status'] === 'pass') $passed++;
            elseif ($c['status'] === 'warning') $warningsCount++;
            elseif ($c['status'] === 'fail') $failed++;
        }

        $overall = ($failed > 0) ? 'fail' : (($warningsCount > 0) ? 'warning' : 'pass');

        return [
            'success'        => true,
            'overall_status' => $overall,
            'summary'        => [
                'total'    => count($checks),
                'passed'   => $passed,
                'warnings' => $warningsCount,
                'failed'   => $failed,
                'skipped'  => 0,
            ],
            'checks'         => $checks,
        ];
    }

    /**
     * Normalize pairs for search and replace.
     */
    private function normalizePairs(array $rawPairs): array
    {
        $normalized = [];
        foreach ($rawPairs as $from => $to) {
            $from = (string) $from;
            $to   = (string) $to;
            if ($from === '' || $from === $to) continue;

            $normalized[$from] = $to;

            if (preg_match('#^https?://#i', $from)) {
                $fNo = rtrim($from, '/');
                $tNo = rtrim($to, '/');
                $fSlash = $fNo . '/';
                $tSlash = $tNo . '/';
                $normalized[$fSlash] = $tSlash;
                $normalized[$fNo] = $tNo;

                $normalized[str_replace('/', '\/', $fSlash)] = str_replace('/', '\/', $tSlash);
                $normalized[str_replace('/', '\/', $fNo)] = str_replace('/', '\/', $tNo);
            } elseif (strpos($from, '/') !== false || strpos($from, '\\') !== false) {
                $uFrom = str_replace('\\', '/', $from);
                $wFrom = str_replace('/', '\\', $from);

                $normalized[$uFrom] = $to;
                $normalized[$wFrom] = $to;

                $fromUnixTrailing = rtrim($uFrom, '/') . '/';
                $fromWinTrailing = rtrim($wFrom, '\\') . '\\';
                $toTrailing = (strpos($to, '\\') !== false && strpos($to, '/') === false)
                    ? (rtrim($to, '\\') . '\\')
                    : (rtrim($to, '/') . '/');

                $normalized[$fromUnixTrailing] = $toTrailing;
                $normalized[$fromWinTrailing] = $toTrailing;

                $jsonWinFrom = str_replace('\\', '\\\\', $wFrom);
                $jsonWinTo = str_replace('\\', '\\\\', $to);
                $normalized[$jsonWinFrom] = $jsonWinTo;
            }
        }

        uksort($normalized, function ($a, $b) {
            return strlen($b) <=> strlen($a);
        });

        return $normalized;
    }

    /**
     * Recursively replace string values preserving serialized byte counts and JSON structures.
     */
    private function replaceSerializationSafe($data, array $pairs)
    {
        if (empty($pairs) || null === $data || is_bool($data) || is_int($data) || is_float($data)) {
            return $data;
        }

        if (is_array($data)) {
            $newArr = [];
            foreach ($data as $k => $v) {
                $newKey = is_string($k) ? str_replace(array_keys($pairs), array_values($pairs), $k) : $k;
                $newArr[$newKey] = $this->replaceSerializationSafe($v, $pairs);
            }
            return $newArr;
        }

        if (is_object($data)) {
            if (!($data instanceof \__PHP_Incomplete_Class)) {
                foreach (get_object_vars($data) as $pName => $pVal) {
                    $data->{$pName} = $this->replaceSerializationSafe($pVal, $pairs);
                }
            }
            return $data;
        }

        if (is_string($data)) {
            if ($data === '') return $data;

            $matched = false;
            foreach ($pairs as $from => $to) {
                if (strpos($data, $from) !== false) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) return $data;

            if ($this->isSerializedString($data)) {
                if (preg_match('/^O:\d+:"([^"]+)":/', $data, $m)) {
                    if (!class_exists($m[1])) {
                        return $this->replaceSerializedTokens($data, $pairs);
                    }
                }

                $un = @unserialize($data);
                if ($un !== false || $data === 'b:0;') {
                    $replacedUn = $this->replaceSerializationSafe($un, $pairs);
                    return serialize($replacedUn);
                }

                return $this->replaceSerializedTokens($data, $pairs);
            }

            if (isset($data[0]) && ($data[0] === '{' || $data[0] === '[')) {
                $decoded = json_decode($data, true);
                if (json_last_error() === JSON_ERROR_NONE && (is_array($decoded) || is_object($decoded))) {
                    $replacedJson = $this->replaceSerializationSafe($decoded, $pairs);
                    return json_encode($replacedJson, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }
            }

            return str_replace(array_keys($pairs), array_values($pairs), $data);
        }

        return $data;
    }

    /**
     * Check if string is serialized.
     */
    private function isSerializedString($data): bool
    {
        if (!is_string($data)) return false;
        $data = trim($data);
        if ('N;' === $data) return true;
        if (strlen($data) < 4 || ':' !== $data[1]) return false;
        $last = substr($data, -1);
        if (';' !== $last && '}' !== $last) return false;
        $token = $data[0];
        return ($token === 's' || $token === 'a' || $token === 'O' || $token === 'o' || $token === 'b' || $token === 'i' || $token === 'd');
    }

    /**
     * Byte-accurate serialized token replacer.
     */
    private function replaceSerializedTokens(string $data, array $pairs): string
    {
        $offset = 0;
        $result = '';
        $pattern = '/s:(\d+):"/';

        while (preg_match($pattern, $data, $matches, PREG_OFFSET_CAPTURE, $offset)) {
            $matchStart = $matches[0][1];
            $matchLen   = strlen($matches[0][0]);
            $strLen     = (int) $matches[1][0];

            $result .= substr($data, $offset, $matchStart - $offset);

            $strStart = $matchStart + $matchLen;
            $extracted = substr($data, $strStart, $strLen);
            $afterStr  = substr($data, $strStart + $strLen, 2);

            if ($afterStr === '";') {
                $replaced = str_replace(array_keys($pairs), array_values($pairs), $extracted);
                $newLen   = strlen($replaced);
                $result  .= 's:' . $newLen . ':"' . $replaced . '";';
                $offset   = $strStart + $strLen + 2;
            } else {
                $result .= substr($data, $matchStart, $matchLen);
                $offset  = $matchStart + $matchLen;
            }
        }

        $result .= substr($data, $offset);
        return $result;
    }


    /**
     * Action: Cleanup staging files, create permanent lock, and self-delete installer.
     */
    private function actionCleanup()
    {
        $this->logInstaller('INFO', 'Starting post-migration cleanup and log persistence.');

        // 1. Remove staging directory and report cleanup status explicitly
        $stagingCleaned = $this->deleteDirectory(WBM_STAGING_DIR);
        if (!$stagingCleaned) {
            $this->logInstaller('ERROR', 'Failed to completely remove staging directory during cleanup.');
        }

        // 2. Remove working lock if present
        $lockRemoved = !file_exists(WBM_RUN_LOCK) || @unlink(WBM_RUN_LOCK);

        // 3. Persist installer and bootstrap logs into protected WBM storage directory (if available)
        $logPersistence = $this->persistInstallerLogs();

        // 4. Create permanent lockout marker and pending admin auto-cleanup marker
        file_put_contents(WBM_DONE_LOCK, "MIGRATION_COMPLETED\nDATE: " . gmdate('c') . "\nIP: " . ($_SERVER['REMOTE_ADDR'] ?? 'CLI') . "\n", LOCK_EX);
        @file_put_contents(WBM_TARGET_DIR . '/.wbm_cleanup_pending', json_encode(['created_at' => gmdate('c')]), LOCK_EX);

        // 5. Clear sensitive session & file-backed deployment state
        $this->clearDeployState();
        unset($_SESSION['wbm_authenticated']);
        unset($_SESSION['wbm_csrf_token']);

        // 6. Defer installer & backup file deletion until administrator logs into WordPress Admin
        echo json_encode([
            'success'                => $stagingCleaned && $lockRemoved,
            'self_deleted'           => false,
            'deferred_to_login'      => true,
            'staging_cleaned'        => $stagingCleaned,
            'lock_removed'           => $lockRemoved,
            'cleanup_error'          => ($stagingCleaned && $lockRemoved) ? null : 'One or more temporary staging/lock files could not be removed.',
            'installer_file'         => basename(WBM_INSTALLER_FILE),
            'logs_persisted'         => $logPersistence['persisted'],
            'logs_preserved_locally' => $logPersistence['preserved_locally'],
            'message'                => ($stagingCleaned && $lockRemoved)
                ? 'Migration complete! Installer is locked. Log in to WordPress Admin to automatically delete the installer and backup archive files.'
                : 'Migration complete, but some temporary staging or lock files could not be removed automatically.',
        ]);
    }

    /**
     * Write an entry to the standalone bootstrap log.
     */
    private function logBootstrap(string $level, string $message): bool
    {
        return $this->writeStandaloneLog(WBM_INSTALLER_LOG_DIR . '/boot_' . WBM_INSTALLER_LOG_ID . '.log', $level, $message);
    }

    /**
     * Write an entry to the standalone main installer log.
     */
    private function logInstaller(string $level, string $message): bool
    {
        return $this->writeStandaloneLog(WBM_INSTALLER_LOG_DIR . '/installer_' . WBM_INSTALLER_LOG_ID . '.log', $level, $message);
    }

    /**
     * Append a redacted log line safely with file locking.
     */
    private function writeStandaloneLog(string $filePath, string $level, string $message): bool
    {
        try {
            $dir = dirname($filePath);
            if (!$this->ensureProtectedLogDir($dir)) {
                return false;
            }
            if (is_link($filePath)) {
                return false;
            }

            $ts = gmdate('Y-m-d H:i:s');
            $lvl = strtoupper($level);
            $cleanMsg = $this->redactLogMessage($message);
            $line = "[{$ts} UTC] [{$lvl}] {$cleanMsg}\n";

            $fp = @fopen($filePath, 'ab');
            if (!$fp) {
                return false;
            }
            $ok = false;
            if (@flock($fp, LOCK_EX)) {
                $bytes = @fwrite($fp, $line);
                @fflush($fp);
                @flock($fp, LOCK_UN);
                $ok = ($bytes !== false && $bytes > 0);
            }
            @fclose($fp);
            return $ok;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Redact sensitive tokens, passwords, and salts before writing to installer logs.
     */
    private function redactLogMessage(string $msg): string
    {
        $patterns = [
            '/(Authorization:\s*Bearer\s+)[A-Za-z0-9\-._~+\/]+=*/i' => '$1[REDACTED]',
            '/(password[\'"]?\s*[:=]\s*[\'"]?)[^\'",\s]+([\'"]?)/i'  => '$1[REDACTED]$2',
            '/(db_pass(?:word)?[\'"]?\s*[:=]\s*[\'"]?)[^\'",\s]+([\'"]?)/i' => '$1[REDACTED]$2',
            '/(token[\'"]?\s*[:=]\s*[\'"]?)[^\'",\s]+([\'"]?)/i' => '$1[REDACTED]$2',
        ];
        return (string) preg_replace(array_keys($patterns), array_values($patterns), $msg);
    }

    /**
     * Create a directory and drop index.php, .htaccess, and web.config protection files.
     */
    private function ensureProtectedLogDir(string $dir): bool
    {
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
                return false;
            }
        }
        if (is_link($dir) || !is_writable($dir)) {
            return false;
        }

        $indexFile = $dir . '/index.php';
        if (!file_exists($indexFile)) {
            @file_put_contents($indexFile, "<?php\n// Silence is golden.\n");
        }
        $htaccessFile = $dir . '/.htaccess';
        if (!file_exists($htaccessFile)) {
            @file_put_contents($htaccessFile, "<IfModule authz_core_module>\n    Require all denied\n</IfModule>\n<IfModule !authz_core_module>\n    Deny from all\n</IfModule>\n");
        }
        $webConfigFile = $dir . '/web.config';
        if (!file_exists($webConfigFile)) {
            @file_put_contents($webConfigFile, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n    <system.webServer>\n        <authorization>\n            <deny users=\"*\" />\n        </authorization>\n    </system.webServer>\n</configuration>\n");
        }
        return true;
    }

    /**
     * Persist bootstrap and main installer logs into protected WBM storage logs/installer/.
     * Never deletes the source log unless destination regular-file, symlink, size, and SHA-256 checks succeed.
     */
    private function persistInstallerLogs(?string $overrideStorageBase = null): array
    {
        $persisted = [];
        $preservedLocally = [];

        $logFiles = [
            WBM_INSTALLER_LOG_DIR . '/boot_' . WBM_INSTALLER_LOG_ID . '.log',
            WBM_INSTALLER_LOG_DIR . '/installer_' . WBM_INSTALLER_LOG_ID . '.log',
        ];

        $storageBase = null;
        if ($overrideStorageBase !== null && $overrideStorageBase !== '') {
            $candidate = rtrim($overrideStorageBase, '/\\');
            if (!is_link($candidate) && is_dir($candidate) && is_writable($candidate)) {
                $storageBase = realpath($candidate) ?: $candidate;
            }
        } elseif (defined('WBM_STORAGE_DIR') && WBM_STORAGE_DIR && is_string(WBM_STORAGE_DIR)) {
            $candidate = rtrim(WBM_STORAGE_DIR, '/\\');
            if (!is_link($candidate) && is_dir($candidate) && is_writable($candidate)) {
                $storageBase = realpath($candidate) ?: $candidate;
            }
        }

        // Check wp-config.php for WBM_STORAGE_DIR if not defined in installer runtime
        if ($storageBase === null && $overrideStorageBase === null) {
            $wpCfg = WBM_TARGET_DIR . '/wp-config.php';
            if (is_file($wpCfg) && is_readable($wpCfg)) {
                $cfgContent = @file_get_contents($wpCfg);
                if ($cfgContent && preg_match("/define\s*\(\s*['\"]WBM_STORAGE_DIR['\"]\s*,\s*['\"]([^'\"]+)['\"]\s*\)/", $cfgContent, $m)) {
                    $cfgDir = rtrim($m[1], '/\\');
                    if (!is_link($cfgDir) && is_dir($cfgDir) && is_writable($cfgDir)) {
                        $storageBase = realpath($cfgDir) ?: $cfgDir;
                    }
                }
            }
        }

        // Fallback to target site wp-content/uploads/wbm-backups
        if ($storageBase === null && $overrideStorageBase === null && is_dir(WBM_TARGET_DIR . '/wp-content')) {
            $storageBase = WBM_TARGET_DIR . '/wp-content/uploads/wbm-backups';
        }

        $destDir = null;
        if ($storageBase !== null) {
            $candidate = $storageBase . '/logs/installer';
            if ($this->ensureProtectedLogDir($storageBase) &&
                $this->ensureProtectedLogDir($storageBase . '/logs') &&
                $this->ensureProtectedLogDir($candidate)) {
                $realDest = realpath($candidate);
                if ($realDest !== false && !is_link($realDest)) {
                    $destDir = $realDest;
                }
            }
        }

        foreach ($logFiles as $srcFile) {
            if (!file_exists($srcFile) || is_link($srcFile) || !is_file($srcFile) || !is_readable($srcFile)) {
                continue;
            }
            $srcSize = @filesize($srcFile);
            $srcHash = @hash_file('sha256', $srcFile);
            $name = basename($srcFile);

            $verified = false;
            if ($destDir !== null && $destDir !== false && !is_link($destDir) && is_writable($destDir)) {
                $destFile = $destDir . DIRECTORY_SEPARATOR . $name;
                if (!is_link($destFile) && @copy($srcFile, $destFile)) {
                    clearstatcache(true, $destFile);
                    $destSize = @filesize($destFile);
                    $destHash = (!is_link($destFile) && is_file($destFile)) ? @hash_file('sha256', $destFile) : false;
                    $realDestFile = realpath($destFile);
                    if (
                        $realDestFile !== false &&
                        strpos($realDestFile, $destDir . DIRECTORY_SEPARATOR) === 0 &&
                        !is_link($destFile) &&
                        is_file($destFile) &&
                        $destSize !== false &&
                        $destSize === $srcSize &&
                        $destSize > 0 &&
                        $srcHash !== false &&
                        $destHash !== false &&
                        hash_equals($srcHash, $destHash)
                    ) {
                        $verified = true;
                    } else {
                        // Remove partial or mismatched destination copy
                        if (file_exists($destFile) && !is_link($destFile)) {
                            @unlink($destFile);
                        }
                    }
                }
            }

            if ($verified) {
                @unlink($srcFile);
                $persisted[] = $name;
            } else {
                // Preserve original source log if destination persistence or verification failed
                $preservedLocally[] = $name;
            }
        }

        // Remove temporary .wbm_installer_logs only if all logs were safely persisted
        if (empty($preservedLocally) && is_dir(WBM_INSTALLER_LOG_DIR)) {
            $this->deleteDirectory(WBM_INSTALLER_LOG_DIR);
        }

        $realTarget = realpath(WBM_TARGET_DIR);
        $outsideWebRoot = ($destDir !== null && $realTarget !== false)
            ? (strpos($destDir, $realTarget . DIRECTORY_SEPARATOR) !== 0 && $destDir !== $realTarget)
            : false;

        return [
            'persisted'         => $persisted,
            'preserved_locally' => $preservedLocally,
            'outside_web_root'  => $outsideWebRoot,
        ];
    }

    /**
     * Validate ZIP package structure and manifest.
     */
    private function inspectZipPackage(string $zipPath)
    {
        if (class_exists('WbmArchiveReader') && WbmArchiveReader::isWbmaFile($zipPath)) {
            $manifest = WbmArchiveReader::readManifest($zipPath);
            if (!is_array($manifest) || empty($manifest['manifest_version'])) {
                return null;
            }
            return ['manifest' => $manifest];
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            return null;
        }

        $manifestStr = $zip->getFromName('manifest.json');
        $zip->close();

        if (!$manifestStr) return null;
        $manifest = json_decode($manifestStr, true);
        if (!is_array($manifest) || empty($manifest['manifest_version'])) {
            return null;
        }

        return ['manifest' => $manifest];
    }

    /**
     * Validate archive entries for security risks (traversal, symlinks, absolute paths).
     */
    private function validateArchiveEntries(string $zipPath, array $manifest): array
    {
        if (class_exists('WbmArchiveReader') && WbmArchiveReader::isWbmaFile($zipPath)) {
            $inspect = WbmArchiveReader::inspectEntries($zipPath);
            $hasDb = !empty($inspect['has_database']);
            $filesCount = (int) ($inspect['files_count'] ?? 0);
            $totalBytes = (int) ($inspect['uncompressed_bytes'] ?? 0);
            return [
                'valid'   => !empty($inspect['valid']),
                'errors'  => $inspect['errors'] ?? [],
                'summary' => [
                    'entries_count' => $filesCount,
                    'total_bytes'   => $totalBytes,
                    'has_database'  => $hasDb,
                    'has_files'     => ($filesCount > 0),
                ],
            ];
        }

        $errors = [];
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            return ['valid' => false, 'errors' => ['Could not open ZIP package for entry inspection.']];
        }

        $numFiles = $zip->numFiles;
        $hasManifest = false;
        $hasDatabase = false;
        $filesCount = 0;
        $totalBytes = 0;

        $manifestEntries = $manifest['entries'] ?? [];
        $manifestMap = [];
        if (is_array($manifestEntries)) {
            foreach ($manifestEntries as $me) {
                if (isset($me['name'])) {
                    $manifestMap[$me['name']] = $me;
                }
            }
        }

        for ($i = 0; $i < $numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!$stat) continue;

            $name = $stat['name'];

            if ($name === 'manifest.json') $hasManifest = true;
            if ($name === 'database.sql') $hasDatabase = true;

            // Security Checks
            if (strpos($name, '..') !== false) {
                $errors[] = "Directory traversal detected in archive entry: {$name}";
                break;
            }
            if (strpos($name, "\0") !== false) {
                $errors[] = "Null byte detected in entry name: {$name}";
                break;
            }
            if (preg_match('/^[a-zA-Z]:/', $name)) {
                $errors[] = "Windows drive path detected in archive entry: {$name}";
                break;
            }
            if (strpos($name, '/') === 0 || strpos($name, '\\') === 0) {
                $errors[] = "Absolute path detected in archive entry: {$name}";
                break;
            }

            // Reject symbolic link entries (Unix mode S_IFLNK = 0120000 / 0xA000)
            $opsys = 0;
            $attr = 0;
            if (method_exists($zip, 'getExternalAttributesIndex')) {
                $zip->getExternalAttributesIndex($i, $opsys, $attr);
                if ((($attr >> 16) & 0170000) === 0120000) {
                    $errors[] = "Symbolic link entry rejected in archive: {$name}";
                    break;
                }
            }

            $isSpecial = ($name === 'manifest.json' || $name === 'database.sql');
            $isDir = (substr($name, -1) === '/' || substr($name, -1) === '\\');

            // Detect unexpected archive entries not listed in manifest
            if (!$isSpecial && !$isDir && !empty($manifestMap) && !isset($manifestMap[$name])) {
                $errors[] = "Unexpected archive entry not listed in package manifest: {$name}";
                break;
            }

            if (!$isDir) {
                $filesCount++;
                $totalBytes += $stat['size'];
            }
        }

        // Verify all manifest entries are present in the archive with valid SHA-256
        if (empty($errors) && !empty($manifestMap)) {
            foreach ($manifestMap as $mName => $mEntry) {
                if (empty($mEntry['sha256']) || !preg_match('/^[a-f0-9]{64}$/i', $mEntry['sha256'])) {
                    $errors[] = "Manifest entry is missing a valid SHA-256 checksum: {$mName}";
                    break;
                }
                if ($zip->locateName($mName) === false) {
                    $errors[] = "Expected manifest entry not found in archive: {$mName}";
                    break;
                }
            }
        }

        if ($zip->locateName('manifest.json') === false) {
            $errors[] = "Package does not contain a manifest.json file.";
        }

        $zip->close();

        return [
            'valid'   => empty($errors),
            'errors'  => $errors,
            'summary' => [
                'entries_count' => $filesCount,
                'total_bytes'   => $totalBytes,
                'has_database'  => $hasDatabase,
                'has_files'     => ($filesCount > 1 || (!$hasDatabase && $filesCount >= 1)),
            ],
        ];
    }

    /**
     * Recursively delete directory.
     */
    /**
     * Recursively delete directory and report whether removal succeeded.
     */
    private function deleteDirectory(string $dir): bool
    {
        if (!file_exists($dir) && !is_link($dir)) {
            return true;
        }
        if (is_link($dir)) {
            return @unlink($dir);
        }
        $entries = @scandir($dir);
        if (!is_array($entries)) {
            return false;
        }
        $ok = true;
        $files = array_diff($entries, ['.', '..']);
        foreach ($files as $file) {
            $p = $dir . DIRECTORY_SEPARATOR . $file;
            if (is_dir($p) && !is_link($p)) {
                if (!$this->deleteDirectory($p)) {
                    $ok = false;
                }
            } elseif (!@unlink($p)) {
                $ok = false;
            }
        }
        if (!@rmdir($dir)) {
            $ok = false;
        }
        return $ok;
    }

    /**
     * Format bytes into readable string.
     */
    private function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) return '0 B';
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = (int) floor(log($bytes, 1024));
        return round($bytes / pow(1024, $i), 2) . ' ' . $units[$i];
    }

    /**
     * Sanitize error message to prevent leaking passwords, paths, or tokens.
     */
    private function sanitizeDbError(string $msg): string
    {
        // Strip passwords
        $msg = preg_replace('/password\s*=\s*[\'"][^\'"]*[\'"]/i', 'password=***', $msg);
        // Strip absolute paths
        $msg = str_replace([__DIR__, dirname(__DIR__)], '[ROOT]', $msg);
        return $msg;
    }

    /**
     * Render the single-file responsive HTML/CSS/JS user interface.
     */
    private function renderHtml()
    {
        $pkgName = htmlspecialchars($this->config['package_name'] ?? '');
        $version = htmlspecialchars(WBM_INSTALLER_VERSION);
        $fileName = htmlspecialchars(basename(WBM_INSTALLER_FILE));
        $hasToken = !empty($this->config['token_hash']) || !empty($this->config['password_hash']);

        // When no password or token is required, auto-authenticate session on initial page load
        if (!$hasToken) {
            $_SESSION['wbm_authenticated'] = true;
            if (empty($_SESSION['wbm_csrf_token'])) {
                $_SESSION['wbm_csrf_token'] = bin2hex(random_bytes(32));
            }
        }

        $detectedWpConfig = self::parseWpConfigDbDetails();

        header('Content-Type: text/html; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>WP Backup &amp; Migrator — Standalone Installer</title>
    <style>
        :root {
            --primary: #2563eb;
            --primary-hover: #1d4ed8;
            --primary-soft: #eff6ff;
            --success: #16a34a;
            --danger: #dc2626;
            --warning: #d97706;
            --text-dark: #0f172a;
            --text-muted: #64748b;
            --border: #e2e8f0;
            --bg-light: #f1f5f9;
            --card-bg: #ffffff;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, "Helvetica Neue", sans-serif;
            background: var(--bg-light);
            color: var(--text-dark);
            line-height: 1.55;
            display: flex;
            flex-direction: column;
            min-height: 100vh;
            -webkit-font-smoothing: antialiased;
        }
        .header {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            color: #fff;
            padding: 16px 28px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            box-shadow: 0 2px 10px rgba(15, 23, 42, 0.14);
        }
        .header-title { font-size: 17px; font-weight: 700; display: flex; align-items: center; gap: 10px; letter-spacing: -0.01em; }
        .header-badge { font-size: 11px; font-weight: 600; background: rgba(255,255,255,0.14); border: 1px solid rgba(255,255,255,0.18); padding: 3px 10px; border-radius: 999px; }
        .main-container {
            max-width: 820px;
            width: 100%;
            margin: 32px auto;
            padding: 0 18px;
            flex: 1;
        }
        .stepper {
            display: flex;
            gap: 6px;
            background: var(--card-bg);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 6px;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.05);
            margin-bottom: 24px;
            overflow-x: auto;
        }
        .step {
            flex: 1;
            text-align: center;
            padding: 10px 10px;
            font-size: 13px;
            font-weight: 500;
            color: var(--text-muted);
            border-radius: 8px;
            min-width: 115px;
            transition: all 0.2s ease;
        }
        .step.active { color: var(--primary); background: var(--primary-soft); font-weight: 700; }
        .step.completed { color: var(--success); background: #f0fdf4; font-weight: 600; }
        .card {
            background: var(--card-bg);
            border: 1px solid var(--border);
            border-radius: 12px;
            box-shadow: 0 4px 16px rgba(15, 23, 42, 0.05);
            padding: 30px;
            margin-bottom: 24px;
        }
        .card-title { font-size: 20px; font-weight: 700; letter-spacing: -0.015em; margin-bottom: 6px; color: var(--text-dark); }
        .card-desc { font-size: 14px; color: var(--text-muted); margin-bottom: 22px; }
        .form-group { margin-bottom: 18px; }
        .form-group label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px; color: #334155; }
        .form-group input, .form-group select {
            width: 100%;
            padding: 10px 12px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font-size: 14px;
            color: var(--text-dark);
            background: #fff;
            transition: border-color 0.15s ease, box-shadow 0.15s ease;
        }
        .form-group input:focus, .form-group select:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.15);
        }
        .form-group input:disabled, .form-group select:disabled {
            background: #f8fafc;
            color: var(--text-muted);
            cursor: not-allowed;
        }
        .form-group .hint { font-size: 12px; color: var(--text-muted); margin-top: 5px; }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 10px 20px;
            font-size: 14px;
            font-weight: 600;
            border-radius: 8px;
            border: 1px solid transparent;
            cursor: pointer;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .btn-primary { background: var(--primary); color: #fff; box-shadow: 0 1px 2px rgba(37, 99, 235, 0.25); }
        .btn-primary:hover:not(:disabled) { background: var(--primary-hover); }
        .btn-secondary { background: #fff; color: #334155; border-color: #cbd5e1; }
        .btn-secondary:hover:not(:disabled) { background: #f8fafc; border-color: #94a3b8; }
        .btn-success { background: var(--success); color: #fff; }
        .btn-success:hover:not(:disabled) { background: #15803d; }
        .btn-danger { background: var(--danger); color: #fff; }
        .btn-danger:hover:not(:disabled) { background: #b91c1c; }
        .btn:disabled { opacity: 0.55; cursor: not-allowed; box-shadow: none; }
        .action-bar { display: flex; justify-content: space-between; align-items: center; margin-top: 26px; padding-top: 18px; border-top: 1px solid var(--border); gap: 12px; }
        .alert {
            padding: 13px 16px;
            border-radius: 8px;
            font-size: 13px;
            margin-bottom: 18px;
            border: 1px solid transparent;
            border-left-width: 4px;
        }
        .alert-danger { background: #fef2f2; color: #991b1b; border-color: #fecaca; border-left-color: var(--danger); }
        .alert-success { background: #f0fdf4; color: #166534; border-color: #bbf7d0; border-left-color: var(--success); }
        .alert-warning { background: #fffbeb; color: #92400e; border-color: #fde68a; border-left-color: var(--warning); }
        .table-checks { width: 100%; border-collapse: collapse; margin-top: 12px; }
        .table-checks th { font-size: 11px; text-transform: uppercase; letter-spacing: 0.04em; color: var(--text-muted); padding: 10px 12px; text-align: left; border-bottom: 1px solid var(--border); background: #f8fafc; }
        .table-checks td { padding: 11px 12px; text-align: left; border-bottom: 1px solid #f1f5f9; font-size: 13px; }
        .badge { padding: 3px 10px; border-radius: 999px; font-size: 11px; font-weight: 700; display: inline-block; }
        .badge-pass { background: #dcfce7; color: #15803d; }
        .badge-warn { background: #fef3c7; color: #b45309; }
        .badge-fail { background: #fee2e2; color: #b91c1c; }
        .progress-box { margin-top: 20px; }
        .progress-bar-bg { width: 100%; height: 14px; background: #e2e8f0; border-radius: 999px; overflow: hidden; margin-bottom: 8px; }
        .progress-bar-fill { height: 100%; width: 0%; background: var(--primary); background-image: linear-gradient(45deg, rgba(255,255,255,0.2) 25%, transparent 25%, transparent 50%, rgba(255,255,255,0.2) 50%, rgba(255,255,255,0.2) 75%, transparent 75%, transparent); background-size: 24px 24px; animation: wbm-stripes 1s linear infinite; transition: width 0.3s ease; border-radius: 999px; }
        @keyframes wbm-stripes { from { background-position: 24px 0; } to { background-position: 0 0; } }
        .progress-label { display: flex; justify-content: space-between; font-size: 13px; color: var(--text-muted); font-weight: 500; }
        .log-console {
            background: #0f172a;
            color: #e2e8f0;
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-size: 12px;
            padding: 16px;
            border-radius: 8px;
            height: 200px;
            overflow-y: auto;
            margin-top: 16px;
            line-height: 1.65;
            border: 1px solid #1e293b;
        }
        .log-line { margin-bottom: 4px; }
        .log-line.success { color: #4ade80; }
        .log-line.error { color: #f87171; }
        .spinner-inline {
            width: 14px; height: 14px;
            border: 2px solid rgba(255,255,255,0.35);
            border-top-color: currentColor;
            border-radius: 50%;
            display: inline-block;
            animation: wbm-spin 0.7s linear infinite;
        }
        @keyframes wbm-spin { to { transform: rotate(360deg); } }
        .wbm-modal-backdrop {
            position: fixed; inset: 0;
            background: rgba(15, 23, 42, 0.55);
            backdrop-filter: blur(2px);
            display: flex; align-items: center; justify-content: center;
            padding: 16px; z-index: 9999;
        }
        .wbm-modal {
            background: #fff; border-radius: 12px;
            max-width: 460px; width: 100%;
            padding: 24px;
            box-shadow: 0 20px 45px rgba(15, 23, 42, 0.25);
            border: 1px solid var(--border);
        }
        .wbm-modal-title { font-size: 17px; font-weight: 700; margin-bottom: 8px; color: var(--text-dark); }
        .wbm-modal-body { font-size: 14px; color: #475569; line-height: 1.55; margin-bottom: 20px; }
        .wbm-modal-actions { display: flex; justify-content: flex-end; gap: 10px; }
        .footer { text-align: center; font-size: 12px; color: var(--text-muted); padding: 18px; margin-top: auto; }
        .hidden { display: none !important; }
        @media (max-width: 640px) {
            .card { padding: 20px; }
            .header { flex-direction: column; align-items: flex-start; gap: 6px; }
        }
    </style>
</head>
<body>
    <header class="header">
        <div class="header-title">
            <?php if (!empty($this->config['logo_data_uri'])): ?>
                <img src="<?php echo htmlspecialchars((string) $this->config['logo_data_uri'], ENT_QUOTES, 'UTF-8'); ?>" alt="" style="width:28px;height:28px;border-radius:6px;object-fit:contain;">
            <?php else: ?>
                <span>&#128230;</span>
            <?php endif; ?>
            <span>WP Backup &amp; Migrator</span>
            <span class="header-badge">Standalone Installer v<?php echo $version; ?></span>
        </div>
        <div style="font-size:12px;color:#a7aaad;">File: <?php echo $fileName; ?></div>
    </header>

    <main class="main-container">
        <!-- Wizard Navigation Stepper -->
        <div class="stepper" id="stepper">
            <div class="step active" id="nav-step-1">1. Setup &amp; Package</div>
            <div class="step" id="nav-step-2">2. Environment</div>
            <div class="step" id="nav-step-3">3. Database</div>
            <div class="step" id="nav-step-4">4. Deployment</div>
            <div class="step" id="nav-step-5">5. Complete</div>
        </div>

        <div id="alert-container"></div>

        <!-- STEP 1: SETUP & PACKAGE SELECTION -->
        <section class="card" id="step-1">
            <h2 class="card-title">Setup &amp; Package Selection</h2>
            <p class="card-desc">Review your detected backup package (<code>.wbma</code> or <code>.zip</code>) to deploy into this WordPress environment.</p>

            <?php if ($hasToken): ?>
            <div class="form-group">
                <label for="auth-token">Installer Password</label>
                <input type="password" id="auth-token" placeholder="Enter installer password" autocomplete="current-password">
                <div class="hint">A security password is required to deploy this package.</div>
            </div>
            <?php endif; ?>

            <div class="form-group" id="package-select-group">
                <label for="package-select" style="display:flex;justify-content:space-between;align-items:center;">
                    <span>Backup Archive Package (.wbma / .zip)</span>
                    <button type="button" id="btn-scan-refresh" class="btn btn-secondary btn-sm" style="padding:4px 10px;font-size:12px;" onclick="WbmApp.loadPackages()">Scan / Refresh</button>
                </label>
                <select id="package-select">
                    <option value="">Scanning for packages in current directory...</option>
                </select>
                <div class="hint">Ensure the backup archive is uploaded to the same directory as this installer.</div>
            </div>

            <div id="no-package-notice" class="alert alert-warning hidden" style="margin-top:12px;">
                <strong>No backup archive found!</strong><br>
                No valid <code>.wbma</code> or <code>.zip</code> backup packages were found in <code><?php echo htmlspecialchars(WBM_TARGET_DIR); ?></code>.<br>
                Please upload your backup package to this directory, then click <strong>Scan / Refresh</strong> above.
            </div>

            <div id="package-summary-card" class="alert alert-success hidden" style="margin-top:12px;">
                <strong id="summary-pkg-name">Package Validated</strong><br>
                <span id="summary-pkg-details" style="font-size:12px;"></span>
            </div>

            <div class="action-bar">
                <div></div>
                <button class="btn btn-primary" id="btn-step-1-next">Continue to Environment Checks &rarr;</button>
            </div>
        </section>

        <!-- STEP 2: ENVIRONMENT CHECKS -->
        <section class="card hidden" id="step-2">
            <h2 class="card-title">Environment &amp; Capability Checks</h2>
            <p class="card-desc">Verifying server environment, PHP extensions, and write permissions for the destination site.</p>

            <table class="table-checks" id="env-checks-table">
                <thead>
                    <tr><th>Requirement</th><th>Required</th><th>Detected</th><th>Status</th></tr>
                </thead>
                <tbody id="env-checks-body">
                    <tr><td colspan="4">Testing system environment...</td></tr>
                </tbody>
            </table>

            <div class="action-bar">
                <button class="btn btn-secondary" id="btn-step-2-back" onclick="WbmApp.goToStep(1)">&larr; Back</button>
                <button class="btn btn-primary" id="btn-step-2-next">Configure Database &rarr;</button>
            </div>
        </section>

        <!-- STEP 3: DATABASE CONFIGURATION -->
        <section class="card hidden" id="step-3">
            <h2 class="card-title">Database Configuration</h2>
            <p class="card-desc">Enter the MySQL / MariaDB database credentials for the destination WordPress installation.</p>

            <!-- Existing wp-config.php Detection Banner -->
            <div id="wp-config-detected-banner" class="alert hidden" style="background:#e7f3fd;border-left:4px solid var(--primary);color:#0c5460;margin-bottom:20px;padding:14px 16px;">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
                    <div>
                        <strong style="display:block;font-size:14px;margin-bottom:4px;color:#0b4d75;">&#128196; Existing WordPress Configuration Detected (<code>wp-config.php</code>)</strong>
                        <div style="font-size:13px;line-height:1.6;color:#2c3338;">
                            Database: <strong id="cfg-summary-db" style="color:#000;"></strong> &bull;
                            Host: <strong id="cfg-summary-host" style="color:#000;"></strong> &bull;
                            User: <strong id="cfg-summary-user" style="color:#000;"></strong> &bull;
                            Prefix: <strong id="cfg-summary-prefix" style="color:#000;"></strong>
                        </div>
                    </div>
                    <button type="button" class="btn btn-primary" id="btn-autofill-db" style="padding:8px 16px;font-size:13px;white-space:nowrap;">
                        &#9889; Auto-Fill DB Credentials
                    </button>
                </div>
            </div>

            <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">
                <div class="form-group">
                    <label for="db-host">Database Host</label>
                    <input type="text" id="db-host" value="localhost">
                    <div class="hint">Usually "localhost" or "127.0.0.1".</div>
                </div>
                <div class="form-group">
                    <label for="db-name">Database Name</label>
                    <input type="text" id="db-name" placeholder="wordpress">
                </div>
            </div>

            <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">
                <div class="form-group">
                    <label for="db-user">Database User</label>
                    <input type="text" id="db-user" placeholder="root">
                </div>
                <div class="form-group">
                    <label for="db-pass">Database Password</label>
                    <input type="password" id="db-pass" autocomplete="new-password">
                </div>
            </div>

            <div class="form-group" style="max-width:200px;">
                <label for="db-prefix">Table Prefix</label>
                <input type="text" id="db-prefix" value="wp_">
            </div>

            <div style="margin-top:12px;">
                <button class="btn btn-secondary" id="btn-test-db">Test Database Connection</button>
                <span id="db-test-status" style="margin-left:12px;font-size:13px;"></span>
            </div>

            <div style="margin-top:20px;padding:14px 16px;background:#f9fafb;border:1px solid var(--border);border-radius:6px;">
                <div style="font-size:14px;font-weight:600;color:var(--text);margin-bottom:4px;">Database Charset &amp; Collation Compatibility</div>
                <div style="font-size:12px;color:var(--text-muted);margin-bottom:12px;">
                    Leave on <strong>Auto</strong> to automatically map unsupported MySQL/MariaDB collations (such as <code>utf8mb3_uca1400_ai_ci</code> or <code>utf8mb4_0900_ai_ci</code>), or select an explicit target charset and collation before starting deployment.
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">
                    <div class="form-group" style="margin-bottom:0;">
                        <label for="db-charset">Target Charset</label>
                        <select id="db-charset" style="width:100%;padding:8px 10px;border:1px solid var(--border);border-radius:6px;background:#fff;">
                            <option value="">Auto (Smart Compatibility Mapping)</option>
                            <option value="utf8mb4">utf8mb4 (Recommended)</option>
                            <option value="utf8">utf8 (Legacy 3-byte UTF-8)</option>
                            <option value="latin1">latin1</option>
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom:0;">
                        <label for="db-collation">Target Collation</label>
                        <select id="db-collation" style="width:100%;padding:8px 10px;border:1px solid var(--border);border-radius:6px;background:#fff;">
                            <option value="">Auto (Map Unsupported Collations)</option>
                            <option value="utf8mb4_unicode_ci">utf8mb4_unicode_ci</option>
                            <option value="utf8mb4_general_ci">utf8mb4_general_ci</option>
                            <option value="utf8_unicode_ci">utf8_unicode_ci</option>
                            <option value="utf8_general_ci">utf8_general_ci</option>
                        </select>
                    </div>
                </div>
            </div>

            <h3 style="margin-top:24px;margin-bottom:8px;font-size:15px;color:var(--text);border-top:1px solid var(--border);padding-top:16px;">
                Migration URL &amp; Path Mapping (Batch 8)
            </h3>
            <p style="font-size:13px;color:var(--text-muted);margin-bottom:12px;">
                Specify source and destination parameters. Serialized PHP data, JSON values, and database references will be updated safely.
            </p>

            <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">
                <div class="form-group">
                    <label for="mig-source-url">Source Site URL (Old)</label>
                    <input type="text" id="mig-source-url" placeholder="https://oldsite.com">
                </div>
                <div class="form-group">
                    <label for="mig-dest-url">Destination Site URL (New)</label>
                    <input type="text" id="mig-dest-url" placeholder="https://newsite.com">
                </div>
            </div>

            <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">
                <div class="form-group">
                    <label for="mig-source-path">Source Filesystem Path (Optional)</label>
                    <input type="text" id="mig-source-path" placeholder="/var/www/oldsite">
                </div>
                <div class="form-group">
                    <label for="mig-dest-path">Destination Filesystem Path</label>
                    <input type="text" id="mig-dest-path" value="<?php echo htmlspecialchars(WBM_TARGET_DIR); ?>">
                </div>
            </div>

            <div class="action-bar">
                <button class="btn btn-secondary" id="btn-step-3-back" onclick="WbmApp.goToStep(2)">&larr; Back</button>
                <button class="btn btn-primary" id="btn-step-3-next">Start Deployment &rarr;</button>
            </div>
        </section>

        <!-- STEP 4: DEPLOYMENT PROGRESS -->
        <section class="card hidden" id="step-4">
            <h2 class="card-title">Deploying Backup Package</h2>
            <p class="card-desc">Restoring database tables and extracting site files into destination directory. Please do not close this window.</p>

            <div class="progress-box">
                <div class="progress-bar-bg">
                    <div class="progress-bar-fill" id="deploy-progress-fill"></div>
                </div>
                <div class="progress-label">
                    <span style="display:inline-flex;align-items:center;gap:8px;"><span class="spinner-inline" id="deploy-spinner" style="border-color:rgba(37,99,235,0.22);border-top-color:var(--primary);"></span><span id="deploy-status-text">Preparing deployment...</span></span>
                    <strong id="deploy-progress-pct">0%</strong>
                </div>
                <div id="deploy-activity" style="font-size:12px;color:#64748b;margin-top:6px;" aria-live="polite"></div>
            </div>

            <div class="log-console" id="log-console">
                <div class="log-line">[info] Standalone migration installer initialized.</div>
            </div>
        </section>

        <!-- STEP 5: RESTORE COMPLETE -->
        <section class="card hidden" id="step-5">
            <h2 class="card-title" style="color:var(--success);">&#10004; Migration Successfully Completed!</h2>
            <p class="card-desc">Your WordPress backup package has been deployed to this server.</p>

            <div class="alert alert-success" id="cleanup-alert-box">
                <strong>Installer Cleanup:</strong>
                <span id="cleanup-message">Cleaning up temporary staging files and locking installer...</span>
            </div>

            <div id="verification-report-box" style="margin:20px 0;"></div>

            <div style="margin:24px 0;display:flex;gap:12px;flex-wrap:wrap;">
                <a href="./wp-admin/admin.php?page=wp-backup-migrator" class="btn btn-primary">Admin Login &amp; Auto-Cleanup &rarr;</a>
                <a href="./" class="btn btn-secondary" target="_blank">Visit Site Home</a>
            </div>
        </section>
    </main>

    <!-- Custom Confirmation Modal (replaces native JS confirm/alert) -->
    <div id="wbm-confirm-modal" class="wbm-modal-backdrop hidden" role="dialog" aria-modal="true" aria-labelledby="wbm-confirm-title">
        <div class="wbm-modal">
            <h3 class="wbm-modal-title" id="wbm-confirm-title">Confirm Action</h3>
            <p class="wbm-modal-body" id="wbm-confirm-message"></p>
            <div class="wbm-modal-actions">
                <button type="button" class="btn btn-secondary" id="wbm-confirm-cancel">Cancel</button>
                <button type="button" class="btn btn-danger" id="wbm-confirm-ok">Confirm &amp; Proceed</button>
            </div>
        </div>
    </div>

    <footer class="footer">
        WP Backup &amp; Migrator &bull; Standalone Deployment Foundation
    </footer>

    <script>
    (function() {
        var state = {
            step: 1,
            csrfToken: <?php echo json_encode($_SESSION['wbm_csrf_token'] ?? null); ?>,
            hasToken: <?php echo $hasToken ? 'true' : 'false'; ?>,
            authenticated: <?php echo (!$hasToken || !empty($_SESSION['wbm_authenticated'])) ? 'true' : 'false'; ?>,
            packageFile: null,
            packageValidated: false,
            envCanDeploy: false,
            dbCreds: {},
            isDeploying: false,
            stepBusy: { 1: false, 2: false, 3: false, 4: false },
            wpConfigDb: <?php echo json_encode($detectedWpConfig); ?>
        };

        function showAlert(msg, type) {
            var box = document.getElementById('alert-container');
            box.innerHTML = '<div class="alert alert-' + (type || 'danger') + '">' + msg + '</div>';
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        function clearAlert() {
            document.getElementById('alert-container').innerHTML = '';
        }

        function log(msg, type) {
            var c = document.getElementById('log-console');
            var d = document.createElement('div');
            d.className = 'log-line ' + (type || 'info');
            d.textContent = '[' + new Date().toLocaleTimeString() + '] ' + msg;
            c.appendChild(d);
            c.scrollTop = c.scrollHeight;
        }

        function post(action, data) {
            return new Promise(function(resolve, reject) {
                var fd = new FormData();
                fd.append('action', action);
                if (state.csrfToken) fd.append('csrf_token', state.csrfToken);
                if (data) {
                    for (var k in data) {
                        if (data.hasOwnProperty(k)) fd.append(k, data[k]);
                    }
                }
                var xhr = new XMLHttpRequest();
                xhr.open('POST', window.location.href, true);
                if (state.csrfToken) {
                    xhr.setRequestHeader('X-WBM-CSRF', state.csrfToken);
                }
                xhr.onload = function() {
                    try {
                        var res = JSON.parse(xhr.responseText);
                        if (xhr.status >= 200 && xhr.status < 300 && res.success) {
                            resolve(res);
                        } else {
                            reject(new Error(res.error || 'Server returned status ' + xhr.status));
                        }
                    } catch (e) {
                        reject(new Error('Invalid response from server: ' + xhr.responseText.substring(0, 100)));
                    }
                };
                xhr.onerror = function() { reject(new Error('Network transport error.')); };
                xhr.send(fd);
            });
        }

        function setStepBusy(stepNum, busy, labelText) {
            state.stepBusy[stepNum] = !!busy;
            if (stepNum === 1) {
                var btn1 = document.getElementById('btn-step-1-next');
                var sel = document.getElementById('package-select');
                var scanBtn = document.getElementById('btn-scan-refresh');
                if (sel) sel.disabled = !!busy;
                if (scanBtn) scanBtn.disabled = !!busy;
                if (btn1) {
                    if (busy) {
                        btn1.disabled = true;
                        btn1.innerHTML = '<span class="spinner-inline"></span> ' + (labelText || 'Processing...');
                    } else {
                        btn1.disabled = !state.packageValidated;
                        btn1.innerHTML = 'Continue to Environment Checks &rarr;';
                    }
                }
            } else if (stepNum === 2) {
                var btn2 = document.getElementById('btn-step-2-next');
                var back2 = document.getElementById('btn-step-2-back');
                if (back2) back2.disabled = !!busy;
                if (btn2) {
                    if (busy) {
                        btn2.disabled = true;
                        btn2.innerHTML = '<span class="spinner-inline"></span> ' + (labelText || 'Checking environment...');
                    } else {
                        btn2.disabled = !state.envCanDeploy;
                        btn2.innerHTML = 'Configure Database &rarr;';
                    }
                }
            } else if (stepNum === 3) {
                var btn3 = document.getElementById('btn-step-3-next');
                var back3 = document.getElementById('btn-step-3-back');
                var testBtn = document.getElementById('btn-test-db');
                var autoBtn = document.getElementById('btn-autofill-db');
                if (back3) back3.disabled = !!busy;
                if (testBtn) testBtn.disabled = !!busy;
                if (autoBtn) autoBtn.disabled = !!busy;
                if (btn3) {
                    btn3.disabled = !!busy;
                    btn3.innerHTML = busy
                        ? '<span class="spinner-inline"></span> ' + (labelText || 'Testing database...')
                        : 'Start Deployment &rarr;';
                }
            }
        }

        function showConfirmModal(title, message, onConfirm) {
            var modal = document.getElementById('wbm-confirm-modal');
            var titleEl = document.getElementById('wbm-confirm-title');
            var msgEl = document.getElementById('wbm-confirm-message');
            var btnCancel = document.getElementById('wbm-confirm-cancel');
            var btnOk = document.getElementById('wbm-confirm-ok');
            if (!modal || !btnCancel || !btnOk) {
                onConfirm();
                return;
            }
            titleEl.textContent = title;
            msgEl.textContent = message;
            modal.classList.remove('hidden');

            var close = function() {
                modal.classList.add('hidden');
                btnCancel.onclick = null;
                btnOk.onclick = null;
            };
            btnCancel.onclick = close;
            btnOk.onclick = function() {
                close();
                onConfirm();
            };
        }

        window.WbmApp = {
            goToStep: function(num) {
                if (state.stepBusy[state.step]) {
                    showAlert('Please wait until the current check finishes before switching steps.', 'warning');
                    return;
                }
                if (state.isDeploying && num !== 5 && num !== 4) {
                    return;
                }
                clearAlert();
                state.step = num;
                for (var i = 1; i <= 5; i++) {
                    var el = document.getElementById('step-' + i);
                    var nav = document.getElementById('nav-step-' + i);
                    if (el) el.classList.toggle('hidden', i !== num);
                    if (nav) {
                        nav.classList.toggle('active', i === num);
                        nav.classList.toggle('completed', i < num);
                    }
                }
                if (num === 2) {
                    WbmApp.runEnvChecks();
                }
                if (num === 3) {
                    WbmApp.checkExistingWpConfig();
                }
            },

            authenticate: function() {
                var tokenInput = document.getElementById('auth-token');
                var token = tokenInput ? tokenInput.value.trim() : '';
                return post('auth', { token: token }).then(function(res) {
                    state.csrfToken = res.csrf_token;
                    return res;
                });
            },

            loadPackages: function() {
                state.packageValidated = false;
                setStepBusy(1, true, 'Scanning packages...');
                return post('discover_packages').then(function(res) {
                    var sel = document.getElementById('package-select');
                    var noPkgCard = document.getElementById('no-package-notice');
                    var summaryCard = document.getElementById('package-summary-card');

                    sel.innerHTML = '';
                    if (!res.packages || res.packages.length === 0) {
                        sel.innerHTML = '<option value="">-- No backup packages found in this directory --</option>';
                        if (noPkgCard) noPkgCard.classList.remove('hidden');
                        if (summaryCard) summaryCard.classList.add('hidden');
                        state.packageFile = null;
                        state.packageValidated = false;
                        setStepBusy(1, false);
                        return;
                    }

                    if (noPkgCard) noPkgCard.classList.add('hidden');

                    var defaultIdx = 0;
                    res.packages.forEach(function(pkg, idx) {
                        var opt = document.createElement('option');
                        opt.value = pkg.file_name;
                        opt.textContent = pkg.file_name + ' (' + pkg.size_fmt + ')';
                        if (pkg.is_default) {
                            opt.selected = true;
                            defaultIdx = idx;
                        }
                        sel.appendChild(opt);
                    });
                    sel.selectedIndex = defaultIdx;
                    sel.onchange = WbmApp.onPackageSelected;
                    return WbmApp.onPackageSelected();
                }).catch(function(err) {
                    state.packageValidated = false;
                    setStepBusy(1, false);
                    showAlert('Failed to scan for packages: ' + err.message, 'danger');
                });
            },

            onPackageSelected: function() {
                var sel = document.getElementById('package-select');
                var val = sel.value;
                state.packageFile = val;
                state.packageValidated = false;
                var summaryCard = document.getElementById('package-summary-card');
                if (summaryCard) summaryCard.classList.add('hidden');
                if (!val) {
                    setStepBusy(1, false);
                    return Promise.resolve();
                }
                clearAlert();
                setStepBusy(1, true, 'Validating package...');
                return post('validate_package', { package_file: val }).then(function(res) {
                    var card = document.getElementById('package-summary-card');
                    card.classList.remove('hidden');
                    document.getElementById('summary-pkg-name').textContent = 'Package Validated: ' + res.package.file_name;
                    var dbText = res.summary.has_database ? 'Database included' : 'No database';
                    var filesText = res.summary.entries_count + ' files (' + res.package.size_fmt + ')';
                    document.getElementById('summary-pkg-details').textContent = dbText + ' • ' + filesText;
                    var pkgPrefix = (res.manifest && res.manifest.source_site && res.manifest.source_site.table_prefix)
                        || (res.manifest && res.manifest.database && res.manifest.database.table_prefix)
                        || '';
                    state.sourceTablePrefix = pkgPrefix;
                    state.sourceDbCharset = (res.manifest && ((res.manifest.database && res.manifest.database.charset) || (res.manifest.source_site && res.manifest.source_site.db_charset))) || '';
                    if (pkgPrefix && document.getElementById('db-prefix')) {
                        document.getElementById('db-prefix').value = pkgPrefix;
                    }
                    if (res.manifest && res.manifest.source_site) {
                        var srcUrl = res.manifest.source_site.url || res.manifest.source_site.home_url || '';
                        if (document.getElementById('mig-source-url') && srcUrl) {
                            document.getElementById('mig-source-url').value = srcUrl;
                        }
                    }
                    if (document.getElementById('mig-dest-url') && !document.getElementById('mig-dest-url').value) {
                        var guessedDest = window.location.origin + window.location.pathname.replace(/\/[^\/]+$/, '');
                        document.getElementById('mig-dest-url').value = guessedDest;
                    }
                    state.packageValidated = true;
                }).catch(function(err) {
                    state.packageValidated = false;
                    showAlert(err.message, 'danger');
                }).finally(function() {
                    setStepBusy(1, false);
                });
            },

            runEnvChecks: function() {
                var tbody = document.getElementById('env-checks-body');
                tbody.innerHTML = '<tr><td colspan="4">Testing system environment...</td></tr>';
                state.envCanDeploy = false;
                setStepBusy(2, true, 'Checking environment...');
                post('check_environment').then(function(res) {
                    tbody.innerHTML = '';
                    var canDeploy = !!res.can_deploy;
                    state.envCanDeploy = canDeploy;
                    for (var k in res.checks) {
                        var c = res.checks[k];
                        var tr = document.createElement('tr');
                        tr.innerHTML = '<td><strong>' + c.name + '</strong></td>' +
                                       '<td>' + c.required + '</td>' +
                                       '<td>' + c.current + '</td>' +
                                       '<td><span class="badge ' + (c.pass ? 'badge-pass">PASS' : 'badge-fail">FAIL') + '</span></td>';
                        tbody.appendChild(tr);
                    }
                    if (!canDeploy) {
                        showAlert('One or more critical environment requirements failed. Please resolve them before proceeding.', 'danger');
                    }
                }).catch(function(err) {
                    state.envCanDeploy = false;
                    showAlert('Environment check failed: ' + err.message, 'danger');
                }).finally(function() {
                    setStepBusy(2, false);
                });
            },

            checkExistingWpConfig: function() {
                var banner = document.getElementById('wp-config-detected-banner');
                if (!banner) return;
                if (state.wpConfigDb && state.wpConfigDb.found) {
                    var cfg = state.wpConfigDb;
                    var dbEl = document.getElementById('cfg-summary-db');
                    var hostEl = document.getElementById('cfg-summary-host');
                    var userEl = document.getElementById('cfg-summary-user');
                    var prefixEl = document.getElementById('cfg-summary-prefix');
                    if (dbEl) dbEl.textContent = cfg.db_name || '(unknown)';
                    if (hostEl) hostEl.textContent = cfg.db_host || 'localhost';
                    if (userEl) userEl.textContent = cfg.db_user || '(none)';
                    if (prefixEl) prefixEl.textContent = cfg.db_prefix || 'wp_';
                    banner.classList.remove('hidden');
                } else {
                    banner.classList.add('hidden');
                }
            },

            autoFillFromWpConfig: function() {
                if (!state.wpConfigDb || !state.wpConfigDb.found) return;
                var cfg = state.wpConfigDb;
                if (document.getElementById('db-host')) document.getElementById('db-host').value = cfg.db_host || 'localhost';
                if (document.getElementById('db-name')) document.getElementById('db-name').value = cfg.db_name || '';
                if (document.getElementById('db-user')) document.getElementById('db-user').value = cfg.db_user || '';
                if (document.getElementById('db-pass')) document.getElementById('db-pass').value = cfg.db_pass || '';
                if (document.getElementById('db-prefix')) {
                    if (state.sourceTablePrefix) {
                        document.getElementById('db-prefix').value = state.sourceTablePrefix;
                    } else if (cfg.db_prefix) {
                        document.getElementById('db-prefix').value = cfg.db_prefix;
                    }
                }

                var status = document.getElementById('db-test-status');
                if (status) {
                    status.textContent = 'Auto-filled from wp-config.php. Testing connection...';
                    status.style.color = 'var(--primary)';
                }
                WbmApp.testDatabase();
            },

            testDatabase: function() {
                var status = document.getElementById('db-test-status');
                status.textContent = 'Testing connection...';
                status.style.color = '#64748b';
                setStepBusy(3, true, 'Testing database...');
                var creds = {
                    db_host: document.getElementById('db-host').value.trim(),
                    db_name: document.getElementById('db-name').value.trim(),
                    db_user: document.getElementById('db-user').value.trim(),
                    db_pass: document.getElementById('db-pass').value,
                    db_prefix: document.getElementById('db-prefix').value.trim()
                };
                post('test_database', creds).then(function(res) {
                    var eng = res.db_engine || 'MySQL';
                    status.textContent = 'Connection Successful (' + eng + ' ' + res.server_version + ')';
                    status.style.color = 'var(--success)';
                    if (Array.isArray(res.available_collations) && res.available_collations.length > 0) {
                        var colSel = document.getElementById('db-collation');
                        if (colSel) {
                            var prevVal = colSel.value;
                            colSel.innerHTML = '<option value="">Auto (Map Unsupported Collations)</option>';
                            res.available_collations.forEach(function(col) {
                                var opt = document.createElement('option');
                                opt.value = col;
                                opt.textContent = col;
                                colSel.appendChild(opt);
                            });
                            if (prevVal && res.available_collations.indexOf(prevVal) !== -1) {
                                colSel.value = prevVal;
                            }
                        }
                    }
                    state.dbCreds = creds;
                }).catch(function(err) {
                    status.textContent = 'Failed: ' + err.message;
                    status.style.color = 'var(--danger)';
                }).finally(function() {
                    setStepBusy(3, false);
                });
            },

            startDeployment: function() {
                WbmApp.goToStep(4);
                state.isDeploying = true;
                log('Beginning standalone deployment workflow...', 'info');

                var payload = Object.assign({
                    package_file: state.packageFile,
                    phase: 'init',
                    source_url: document.getElementById('mig-source-url') ? document.getElementById('mig-source-url').value.trim() : '',
                    dest_url: document.getElementById('mig-dest-url') ? document.getElementById('mig-dest-url').value.trim() : '',
                    source_path: document.getElementById('mig-source-path') ? document.getElementById('mig-source-path').value.trim() : '',
                    dest_path: document.getElementById('mig-dest-path') ? document.getElementById('mig-dest-path').value.trim() : ''
                }, state.dbCreds);
                WbmApp.runDeploySlice(payload);
            },

            phaseLabels: {
                init: 'Initializing deployment',
                import_db: 'Importing database',
                extract_files: 'Extracting and deploying site files',
                search_replace: 'Running database search & replace',
                configure_wp: 'Writing wp-config.php',
                verify_migration: 'Verifying migration'
            },

            // Truthful "still working" indicator: shows the operation actually running and elapsed time since its request began.
            startActivity: function(label) {
                var el = document.getElementById('deploy-activity');
                var t0 = Date.now();
                if (WbmApp.activityTimer) clearInterval(WbmApp.activityTimer);
                if (!el) return;
                var tick = function() {
                    var s = Math.floor((Date.now() - t0) / 1000);
                    el.textContent = 'Working: ' + label + ' \u2014 waiting for server (' + s + 's elapsed). The exact percentage cannot be measured for this step.';
                };
                tick();
                WbmApp.activityTimer = setInterval(tick, 1000);
            },

            stopActivity: function(finalText) {
                if (WbmApp.activityTimer) { clearInterval(WbmApp.activityTimer); WbmApp.activityTimer = null; }
                var el = document.getElementById('deploy-activity');
                if (el) el.textContent = finalText || '';
            },

            runDeploySlice: function(payload) {
                WbmApp.startActivity(WbmApp.phaseLabels[payload.phase] || 'Processing');
                post('deploy_slice', payload).then(function(res) {
                    WbmApp.stopActivity(res.step_label ? ('Last update ' + new Date().toLocaleTimeString() + ' \u2014 ' + res.step_label + (res.total ? ' (' + res.processed + ' of ' + res.total + ')' : '')) : ('Last update ' + new Date().toLocaleTimeString()));
                    var pct = res.progress || 0;
                    document.getElementById('deploy-progress-fill').style.width = pct + '%';
                    document.getElementById('deploy-progress-pct').textContent = pct + '%';
                    document.getElementById('deploy-status-text').textContent = res.message || 'Processing...';
                    log(res.message, 'info');

                    if (res.phase === 'verify_migration' || res.next_phase === 'cleanup') {
                        if (res.verification) {
                            WbmApp.renderVerification(res.verification);
                        }
                        // All phases complete, run cleanup
                        WbmApp.runCleanup();
                    } else {
                        // Call next slice
                        var nextPayload = Object.assign({}, payload, { phase: res.next_phase });
                        setTimeout(function() {
                            WbmApp.runDeploySlice(nextPayload);
                        }, 250);
                    }
                }).catch(function(err) {
                    WbmApp.stopActivity('');
                    state.isDeploying = false;
                    log('Deployment failed: ' + err.message, 'error');
                    showAlert('Deployment encountered an error: ' + err.message, 'danger');
                });
            },

            renderVerification: function(report) {
                var container = document.getElementById('verification-report-box');
                if (!container || !report || !report.checks) return;
                var html = '<h3 style="font-size:15px;margin-bottom:12px;color:var(--text);">Migration Verification Checks</h3>';
                html += '<div style="display:flex;gap:16px;margin-bottom:14px;font-size:13px;">';
                html += '<span><strong>Passed:</strong> ' + report.summary.passed + '</span>';
                if (report.summary.warnings > 0) html += '<span style="color:#d97706;"><strong>Warnings:</strong> ' + report.summary.warnings + '</span>';
                if (report.summary.failed > 0) html += '<span style="color:var(--danger);"><strong>Failed:</strong> ' + report.summary.failed + '</span>';
                html += '</div>';

                report.checks.forEach(function(c) {
                    var color = c.status === 'pass' ? 'var(--success)' : (c.status === 'warning' ? '#d97706' : 'var(--danger)');
                    var badge = c.status === 'pass' ? 'badge-pass' : (c.status === 'warning' ? 'badge-warn' : 'badge-fail');
                    html += '<div style="display:flex;align-items:center;justify-content:space-between;padding:8px 12px;margin-bottom:6px;background:#f9fafb;border-radius:4px;border-left:4px solid ' + color + ';font-size:13px;">';
                    html += '<div><strong>' + c.name + ':</strong> <span style="color:#50575e;margin-left:6px;">' + c.message + '</span></div>';
                    html += '<span class="badge ' + badge + '">' + c.status.toUpperCase() + '</span>';
                    html += '</div>';
                });
                container.innerHTML = html;
            },

            runCleanup: function() {
                log('Executing post-deployment cleanup and self-deletion...', 'info');
                post('cleanup').then(function(res) {
                    log(res.message, 'success');
                    document.getElementById('cleanup-message').textContent = res.message;
                    WbmApp.goToStep(5);
                }).catch(function(err) {
                    log('Cleanup notice: ' + err.message, 'error');
                    WbmApp.goToStep(5);
                });
            }
        };

        // Wire up initial event handlers
        document.getElementById('btn-step-1-next').onclick = function() {
            clearAlert();
            if (state.stepBusy[1]) {
                showAlert('Please wait until package scanning/validation finishes.', 'warning');
                return;
            }
            if (state.hasToken && !state.authenticated) {
                var tokenInput = document.getElementById('auth-token');
                var token = tokenInput ? tokenInput.value.trim() : '';
                if (!token) {
                    showAlert('Please enter the installer password to continue.', 'danger');
                    return;
                }
                setStepBusy(1, true, 'Authenticating...');
                WbmApp.authenticate().then(function() {
                    state.authenticated = true;
                    setStepBusy(1, false);
                    if (!state.packageFile || !state.packageValidated) {
                        return WbmApp.loadPackages();
                    }
                    WbmApp.goToStep(2);
                }).catch(function(err) {
                    setStepBusy(1, false);
                    showAlert(err.message, 'danger');
                });
            } else {
                if (!state.packageFile || !state.packageValidated) {
                    showAlert('Please select and validate a backup package before continuing.', 'danger');
                    return;
                }
                WbmApp.goToStep(2);
            }
        };

        document.getElementById('btn-step-2-next').onclick = function() {
            if (state.stepBusy[2] || !state.envCanDeploy) {
                return;
            }
            WbmApp.goToStep(3);
        };

        var btnAutofill = document.getElementById('btn-autofill-db');
        if (btnAutofill) {
            btnAutofill.onclick = function(e) {
                e.preventDefault();
                WbmApp.autoFillFromWpConfig();
            };
        }

        document.getElementById('btn-test-db').onclick = function(e) {
            e.preventDefault();
            WbmApp.testDatabase();
        };

        document.getElementById('btn-step-3-next').onclick = function() {
            clearAlert();
            if (state.stepBusy[3]) {
                showAlert('Please wait until the database connection test completes.', 'warning');
                return;
            }
            var name = document.getElementById('db-name').value.trim();
            var user = document.getElementById('db-user').value.trim();
            if (!name || !user) {
                showAlert('Database name and username are required.', 'danger');
                return;
            }
            var selCharset = document.getElementById('db-charset') ? document.getElementById('db-charset').value : '';
            var selCollation = document.getElementById('db-collation') ? document.getElementById('db-collation').value : '';
            var srcCharset = (state.sourceDbCharset || '').trim().toLowerCase();
            var effTarget = selCharset ? selCharset.trim().toLowerCase() : (selCollation ? selCollation.split('_')[0].trim().toLowerCase() : '');
            var classifyCharsetConversion = function(src, tgt) {
                if (!tgt) return 'auto';
                var norm = function(c) { return (c === 'utf8') ? 'utf8mb3' : c; };
                var nSrc = norm(src);
                var nTgt = norm(tgt);
                var known = { ascii: 1, latin1: 1, utf8mb3: 1, utf8mb4: 1 };
                if (!nSrc || !known[nSrc] || !known[nTgt]) return 'unknown';
                if (nSrc === nTgt) return 'lossless';
                if (nSrc === 'ascii' && (nTgt === 'latin1' || nTgt === 'utf8mb3' || nTgt === 'utf8mb4')) return 'lossless';
                if (nSrc === 'latin1' && (nTgt === 'utf8mb3' || nTgt === 'utf8mb4')) return 'lossless';
                if (nSrc === 'utf8mb3' && nTgt === 'utf8mb4') return 'lossless';
                return 'lossy';
            };
            var convClass = classifyCharsetConversion(srcCharset, effTarget);
            var confirmTitle = 'Confirm Database & File Deployment';
            var confirmBody = 'This will import the backup database into "' + name + '" and deploy site files to the destination directory. Existing data will be overwritten. Continue?';
            if (convClass === 'lossy') {
                confirmTitle = 'Confirm Lossy Charset Conversion & Deployment';
                confirmBody = 'WARNING: Converting from source charset "' + srcCharset + '" to narrower target charset "' + effTarget + '" may cause character loss, truncation, or SQL import failure if the backup or mixed columns contain unsupported characters (such as 4-byte UTF-8 emojis or non-ASCII characters). Existing data in "' + name + '" will also be overwritten. Continue?';
            } else if (convClass === 'unknown') {
                confirmTitle = 'Confirm Charset Override & Deployment';
                confirmBody = 'WARNING: Source charset metadata is unavailable or incomplete ("' + (srcCharset || 'unknown') + '"), and mixed table/column charsets may exist. Forcing target charset "' + effTarget + '" may cause character loss or SQL import failure. Existing data in "' + name + '" will also be overwritten. Continue?';
            }

            showConfirmModal(
                confirmTitle,
                confirmBody,
                function() {
                    state.dbCreds = {
                        db_host: document.getElementById('db-host').value.trim(),
                        db_name: name,
                        db_user: user,
                        db_pass: document.getElementById('db-pass').value,
                        db_prefix: document.getElementById('db-prefix').value.trim(),
                        db_charset: selCharset,
                        db_collation: selCollation
                    };
                    WbmApp.startDeployment();
                }
            );
        };

        // Initial bootstrap: load packages immediately if unauthenticated or authenticated
        if (!state.hasToken || state.authenticated) {
            WbmApp.loadPackages();
        } else {
            // A password is required. Check if existing session was already authenticated
            post('status').then(function(res) {
                if (res.authenticated) {
                    state.authenticated = true;
                    state.csrfToken = res.csrf_token;
                    WbmApp.loadPackages();
                }
            }).catch(function() {
                // Wait for user to input password
            });
        }
    })();
    </script>
</body>
</html>
<?php
    }
}

// 4. Execute Standalone Installer Application
$installer = new WbmStandaloneInstaller($embeddedConfig);
$installer->run();
