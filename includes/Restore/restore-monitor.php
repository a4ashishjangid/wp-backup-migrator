<?php
/**
 * Standalone Live Restore Monitor for WP Backup & Migrator.
 *
 * Runs outside wp-admin and wp-json so database_import (which overwrites
 * wp_options/wp_users/sessions) never triggers "Cookie check failed" or
 * WordPress's interim login popup.
 */

@ini_set('display_errors', '0');

$jobId = isset($_REQUEST['job_id']) ? preg_replace('/[^a-f0-9]/i', '', (string) $_REQUEST['job_id']) : '';
$token = isset($_REQUEST['token']) ? preg_replace('/[^a-f0-9]/i', '', (string) $_REQUEST['token']) : '';
$action = isset($_REQUEST['action']) ? preg_replace('/[^a-z_]/i', '', (string) $_REQUEST['action']) : '';

if (strlen($jobId) !== 32 || strlen($token) !== 32) {
    if ($action !== '') {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Invalid or missing restore monitor credentials.']);
        exit;
    }
    http_response_code(403);
    echo '<!DOCTYPE html><html><body style="font-family:sans-serif;padding:40px;"><h2>Invalid Restore Monitor Link</h2><p>Missing or invalid job identifier or monitor token.</p></body></html>';
    exit;
}

/**
 * Locate ABSPATH (WordPress root) from includes/Restore/restore-monitor.php.
 */
function wbm_find_wp_root()
{
    if (file_exists(__DIR__ . DIRECTORY_SEPARATOR . 'wp-config.php') || file_exists(__DIR__ . DIRECTORY_SEPARATOR . 'wp-load.php')) {
        return __DIR__;
    }
    $candidate = dirname(__DIR__, 4);
    if (file_exists($candidate . DIRECTORY_SEPARATOR . 'wp-config.php') || file_exists($candidate . DIRECTORY_SEPARATOR . 'wp-load.php')) {
        return $candidate;
    }
    if (!empty($_SERVER['DOCUMENT_ROOT']) && file_exists(rtrim($_SERVER['DOCUMENT_ROOT'], '/\\') . DIRECTORY_SEPARATOR . 'wp-config.php')) {
        return rtrim($_SERVER['DOCUMENT_ROOT'], '/\\');
    }
    return $candidate;
}

/**
 * Parse DB credentials and WBM_STORAGE_DIR from wp-config.php without booting WordPress.
 */
function wbm_parse_wp_config($wpRoot)
{
    $configPath = $wpRoot . DIRECTORY_SEPARATOR . 'wp-config.php';
    if (!file_exists($configPath) && file_exists(dirname($wpRoot) . DIRECTORY_SEPARATOR . 'wp-config.php')) {
        $configPath = dirname($wpRoot) . DIRECTORY_SEPARATOR . 'wp-config.php';
    }
    if (!is_file($configPath) || !is_readable($configPath)) {
        return null;
    }
    $src = @file_get_contents($configPath);
    if ($src === false) {
        return null;
    }

    $extractConst = function ($name) use ($src) {
        if (preg_match("/define\s*\(\s*['\"]" . preg_quote($name, '/') . "['\"]\s*,\s*(['\"])(.*?)\\1\s*\)/s", $src, $m)) {
            return stripcslashes($m[2]);
        }
        return null;
    };

    return [
        'db_host'     => $extractConst('DB_HOST') ?: 'localhost',
        'db_name'     => $extractConst('DB_NAME') ?: '',
        'db_user'     => $extractConst('DB_USER') ?: '',
        'db_pass'     => $extractConst('DB_PASSWORD') ?: '',
        'storage_dir' => $extractConst('WBM_STORAGE_DIR'),
    ];
}

/**
 * Locate and validate the monitor metadata JSON inside protected .locks storage.
 */
function wbm_load_monitor_meta($wpRoot, $cfg, $jobId, $token)
{
    $candidates = [];
    if (!empty($cfg['storage_dir']) && is_dir($cfg['storage_dir'])) {
        $candidates[] = rtrim($cfg['storage_dir'], '/\\');
    }
    $candidates[] = $wpRoot . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'wbm-backups';

    foreach ($candidates as $base) {
        $metaPath = $base . DIRECTORY_SEPARATOR . '.locks' . DIRECTORY_SEPARATOR . 'restore_monitor_' . $jobId . '.json';
        if (is_file($metaPath) && !is_link($metaPath) && is_readable($metaPath)) {
            $raw = @file_get_contents($metaPath);
            $meta = $raw ? json_decode($raw, true) : null;
            if (!is_array($meta) || empty($meta['token_hash'])) {
                return null;
            }
            if (!empty($meta['created_at']) && (time() - (int) $meta['created_at']) > 86400) {
                return null;
            }
            if (!hash_equals((string) $meta['token_hash'], hash('sha256', $token))) {
                return null;
            }
            $meta['_meta_path'] = $metaPath;
            return $meta;
        }
    }
    return null;
}

/**
 * Open a direct mysqli connection using wp-config credentials.
 */
function wbm_connect_db(array $cfg)
{
    $host = $cfg['db_host'];
    $port = 3306;
    $socket = null;
    if (strpos($host, ':') !== false) {
        list($h, $p) = explode(':', $host, 2);
        $host = $h;
        if (is_numeric($p)) {
            $port = (int) $p;
        } else {
            $socket = $p;
        }
    }
    $mysqli = @mysqli_init();
    if (!$mysqli) {
        return null;
    }
    $ok = @$mysqli->real_connect($host, $cfg['db_user'], $cfg['db_pass'], $cfg['db_name'], $port, $socket);
    if (!$ok) {
        return null;
    }
    @$mysqli->set_charset('utf8mb4');
    return $mysqli;
}

/**
 * Read tail of restore log file safely (bounded to 64 KB).
 */
function wbm_read_log_tail($logFile, $maxBytes = 65536)
{
    if (empty($logFile) || !is_file($logFile) || !is_readable($logFile) || is_link($logFile)) {
        return '';
    }
    clearstatcache(true, $logFile);
    $size = @filesize($logFile);
    if ($size === false || $size === 0) {
        return '';
    }
    $fp = @fopen($logFile, 'rb');
    if (!$fp) {
        return '';
    }
    $offset = max(0, $size - $maxBytes);
    if ($offset > 0) {
        @fseek($fp, $offset);
    }
    $content = @fread($fp, $maxBytes);
    @fclose($fp);
    if ($content === false) {
        return '';
    }
    if ($offset > 0) {
        $nl = strpos($content, "\n");
        if ($nl !== false) {
            $content = substr($content, $nl + 1);
        }
    }
    return $content;
}

$wpRoot = wbm_find_wp_root();
$cfg = wbm_parse_wp_config($wpRoot);
$meta = ($cfg !== null) ? wbm_load_monitor_meta($wpRoot, $cfg, $jobId, $token) : null;

if (!$meta) {
    if ($action !== '') {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Restore monitor session expired or unauthorized.']);
        exit;
    }
    http_response_code(403);
    echo '<!DOCTYPE html><html><body style="font-family:sans-serif;padding:40px;"><h2>Restore Monitor Unavailable</h2><p>This restore monitor link has expired or is invalid. Please log in to WordPress Admin to check your backup status.</p></body></html>';
    exit;
}

if ($action === 'status') {
    header('Content-Type: application/json; charset=utf-8');
    $mysqli = wbm_connect_db($cfg);
    if (!$mysqli) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to connect to database to read restore progress.']);
        exit;
    }

    $table = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $meta['jobs_table']);
    $stmt = $mysqli->prepare("SELECT job_id, name, status, stage, progress_percent, progress_counters, error_message, error_code, created_at, updated_at, completed_at FROM `{$table}` WHERE job_id = ? LIMIT 1");
    if (!$stmt) {
        $mysqli->close();
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Failed to query restore job status.']);
        exit;
    }
    $stmt->bind_param('s', $jobId);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    $mysqli->close();

    if (!$row) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Restore job not found in database.']);
        exit;
    }

    $counters = json_decode((string) ($row['progress_counters'] ?? '{}'), true);
    if (!is_array($counters)) {
        $counters = [];
    }

    $logContent = wbm_read_log_tail($meta['log_file'] ?? '');
    $updatedTs = !empty($row['updated_at']) ? strtotime($row['updated_at'] . ' UTC') : 0;
    $secondsSinceUpdate = ($updatedTs > 0) ? max(0, time() - $updatedTs) : 0;

    echo json_encode([
        'success'              => true,
        'job_id'               => $row['job_id'],
        'name'                 => $row['name'],
        'status'               => $row['status'],
        'stage'                => $row['stage'],
        'progress_percent'     => (float) $row['progress_percent'],
        'progress_counters'    => $counters,
        'error_message'        => $row['error_message'],
        'error_code'           => $row['error_code'],
        'created_at'           => $row['created_at'],
        'updated_at'           => $row['updated_at'],
        'seconds_since_update' => $secondsSinceUpdate,
        'completed_at'         => $row['completed_at'],
        'log_content'          => $logContent,
        'site_url'             => $meta['site_url'] ?? '',
        'login_url'            => $meta['login_url'] ?? '',
        'admin_url'            => $meta['admin_url'] ?? '',
    ]);
    exit;
}

if ($action === 'cancel') {
    header('Content-Type: application/json; charset=utf-8');
    $mysqli = wbm_connect_db($cfg);
    if (!$mysqli) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Unable to connect to database.']);
        exit;
    }
    $table = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $meta['jobs_table']);
    $stmt = $mysqli->prepare("UPDATE `{$table}` SET status = 'cancel_requested' WHERE job_id = ? AND status IN ('queued', 'preflight', 'in_progress')");
    if ($stmt) {
        $stmt->bind_param('s', $jobId);
        $stmt->execute();
        $stmt->close();
    }
    $mysqli->close();
    echo json_encode(['success' => true]);
    exit;
}

$loginUrl = htmlspecialchars((string) ($meta['login_url'] ?? '/wp-login.php'), ENT_QUOTES, 'UTF-8');
$adminUrl = htmlspecialchars((string) ($meta['admin_url'] ?? '/wp-admin/'), ENT_QUOTES, 'UTF-8');
$iconPath = $wpRoot . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'plugins' . DIRECTORY_SEPARATOR . 'wp-backup-migrator' . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . 'wbm-icon.png';
$logoDataUri = (is_file($iconPath) && is_readable($iconPath))
    ? 'data:image/png;base64,' . base64_encode((string) file_get_contents($iconPath))
    : '';
$jsJobId = json_encode($jobId);
$jsToken = json_encode($token);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>WP Backup &amp; Migrator — Live Restore Monitor</title>
<style>
    :root {
        --bg: #f0f2f5;
        --card: #ffffff;
        --border: #dcdcde;
        --text: #1d2327;
        --muted: #646970;
        --primary: #2271b1;
        --success: #00a32a;
        --danger: #d63638;
        --warning: #dba617;
    }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: var(--bg); color: var(--text); }
    .topbar { background: #1d2327; color: #fff; padding: 14px 24px; display: flex; align-items: center; justify-content: space-between; }
    .topbar-title { font-size: 16px; font-weight: 600; display: flex; align-items: center; gap: 10px; }
    .badge { font-size: 11px; background: rgba(255,255,255,0.14); padding: 3px 8px; border-radius: 10px; font-weight: 500; }
    .container { max-width: 820px; margin: 32px auto; padding: 0 16px; }
    .card { background: var(--card); border: 1px solid var(--border); border-radius: 8px; padding: 24px; box-shadow: 0 2px 6px rgba(0,0,0,0.04); }
    .stage-row { display: flex; justify-content: space-between; align-items: flex-end; margin-bottom: 14px; }
    .stage-label { font-size: 11px; text-transform: uppercase; color: var(--muted); font-weight: 600; letter-spacing: .04em; }
    .stage-name { font-size: 20px; font-weight: 700; color: var(--primary); text-transform: uppercase; margin-top: 2px; display: flex; align-items: center; gap: 10px; }
    .loader-spinner { width: 18px; height: 18px; border: 2.5px solid rgba(34, 113, 177, 0.22); border-top-color: var(--primary); border-radius: 50%; display: inline-block; animation: wbm-spin 0.75s linear infinite; flex-shrink: 0; }
    .loader-spinner.sm { width: 13px; height: 13px; border-width: 2px; vertical-align: middle; margin-right: 6px; }
    @keyframes wbm-spin { to { transform: rotate(360deg); } }
    .pct { font-size: 28px; font-weight: 700; color: var(--primary); }
    .progress-track { background: #e5e7eb; height: 14px; border-radius: 7px; overflow: hidden; margin-bottom: 18px; }
    .progress-fill { height: 100%; width: 0%; background: var(--primary); background-image: linear-gradient(45deg, rgba(255,255,255,.18) 25%, transparent 25%, transparent 50%, rgba(255,255,255,.18) 50%, rgba(255,255,255,.18) 75%, transparent 75%, transparent); background-size: 24px 24px; animation: wbm-stripes 1s linear infinite; transition: width .3s ease; }
    @keyframes wbm-stripes { from { background-position: 24px 0; } to { background-position: 0 0; } }
    .progress-fill.done { background: var(--success); background-image: none; animation: none; }
    .progress-fill.fail { background: var(--danger); background-image: none; animation: none; }
    .metrics { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; margin-bottom: 18px; }
    .metric { background: #f6f7f7; border: 1px solid #e5e7eb; border-radius: 6px; padding: 12px; }
    .metric-label { font-size: 12px; color: var(--muted); }
    .metric-val { font-size: 18px; font-weight: 600; margin-top: 4px; }
    .banner { padding: 12px 14px; border-radius: 6px; margin-bottom: 16px; font-size: 13px; border-left: 4px solid; display: none; }
    .banner.info { background: #eff6ff; border-color: var(--primary); color: #1e3a8a; display: block; }
    .banner.success { background: #edfaef; border-color: var(--success); color: #065f46; display: block; }
    .banner.error { background: #fcf0f1; border-color: var(--danger); color: #7f1d1d; display: block; }
    .log-box { background: #111827; color: #e5e7eb; font-family: Consolas, Monaco, monospace; font-size: 12px; line-height: 1.5; padding: 14px; border-radius: 6px; height: 260px; overflow-y: auto; white-space: pre-wrap; word-break: break-word; }
    .actions { display: flex; justify-content: space-between; align-items: center; margin-top: 18px; gap: 12px; flex-wrap: wrap; }
    .btn { display: inline-block; padding: 9px 16px; border-radius: 5px; font-size: 13px; font-weight: 600; text-decoration: none; cursor: pointer; border: 1px solid transparent; }
    .btn-primary { background: var(--primary); color: #fff; }
    .btn-danger { background: #fff; color: var(--danger); border-color: var(--danger); }
    .btn-secondary { background: #f6f7f7; color: var(--text); border-color: var(--border); }
    .btn:disabled { opacity: .6; cursor: not-allowed; }
    .status-hint { font-size: 13px; color: var(--muted); }
    @media (max-width: 640px) { .metrics { grid-template-columns: 1fr; } }
</style>
</head>
<body>
<div class="topbar">
    <div class="topbar-title">
        <?php if ($logoDataUri !== ''): ?>
            <img src="<?php echo htmlspecialchars($logoDataUri, ENT_QUOTES, 'UTF-8'); ?>" alt="" style="width:26px;height:26px;border-radius:6px;object-fit:contain;">
        <?php endif; ?>
        <span>WP Backup &amp; Migrator</span>
        <span class="badge">Live Restore Monitor</span>
    </div>
    <div style="font-size:12px;opacity:.8;">Job: <?php echo htmlspecialchars($jobId, ENT_QUOTES, 'UTF-8'); ?></div>
</div>

<div class="container">
    <div class="card">
        <div class="stage-row">
            <div>
                <div class="stage-label">Restore Stage</div>
                <div class="stage-name"><span class="loader-spinner" id="stage-spinner"></span><span id="stage-name">INITIALIZING</span></div>
            </div>
            <div class="pct" id="pct-text">0%</div>
        </div>

        <div class="progress-track">
            <div class="progress-fill" id="progress-fill"></div>
        </div>

        <div class="banner info" id="status-banner">
            Running restore safely outside wp-admin so database &amp; session updates do not interrupt progress.
        </div>

        <div class="metrics">
            <div class="metric">
                <div class="metric-label">Database Statements</div>
                <div class="metric-val" id="m-statements">0</div>
            </div>
            <div class="metric">
                <div class="metric-label">Files Processed</div>
                <div class="metric-val" id="m-files">0 / 0</div>
            </div>
            <div class="metric">
                <div class="metric-label">Data Processed</div>
                <div class="metric-val" id="m-bytes">0 B</div>
            </div>
        </div>

        <div style="font-size:12px;font-weight:600;margin-bottom:6px;color:var(--muted);">Execution Log</div>
        <div class="log-box" id="log-box">Waiting for worker output...</div>

        <div class="actions">
            <div class="status-hint" id="status-hint"><span class="loader-spinner sm" id="hint-spinner"></span>Polling server every 3 seconds...</div>
            <div style="display:flex;gap:8px;">
                <button class="btn btn-danger" id="btn-cancel" onclick="cancelRestore()">Cancel Restore</button>
                <a class="btn btn-primary" id="btn-login" href="<?php echo $loginUrl; ?>" style="display:none;">Log In to WP Admin &rarr;</a>
                <a class="btn btn-secondary" id="btn-admin" href="<?php echo $adminUrl; ?>" style="display:none;">Back to Plugin</a>
            </div>
        </div>
    </div>
</div>

<script>
(function() {
    var jobId = <?php echo $jsJobId; ?>;
    var token = <?php echo $jsToken; ?>;
    var timer = null;
    var lastCronNudge = 0;

    var stageLabels = {
        queued: 'Queued — Starting Worker...',
        preflight: 'Preflight — Validating Archive Integrity...',
        database_import: 'Importing Database Tables...',
        file_extraction: 'Extracting Files to Staging...',
        file_sync: 'Synchronizing Files to Destination...',
        post_checks: 'Cleaning Up Temporary Staging Files...',
        completed: 'Completed Successfully',
        failed: 'Restore Failed',
        cancelled: 'Restore Cancelled'
    };

    function formatBytes(bytes) {
        var b = Number(bytes) || 0;
        if (b <= 0) return '0 B';
        var k = 1024;
        var sizes = ['B', 'KB', 'MB', 'GB', 'TB'];
        var i = Math.floor(Math.log(b) / Math.log(k));
        return parseFloat((b / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
    }

    function poll() {
        var url = window.location.pathname + '?action=status&job_id=' + encodeURIComponent(jobId) + '&token=' + encodeURIComponent(token);
        fetch(url, { cache: 'no-store' })
            .then(function(r) { return r.json(); })
            .then(function(d) {
                if (!d || !d.success) {
                    return;
                }
                var stage = d.stage || d.status || 'queued';
                var pct = Math.max(0, Math.min(100, Number(d.progress_percent) || 0));
                document.getElementById('stage-name').textContent = stageLabels[stage] || stage;
                document.getElementById('pct-text').textContent = pct + '%';

                var fill = document.getElementById('progress-fill');
                fill.style.width = pct + '%';
                fill.className = 'progress-fill' + (d.status === 'completed' ? ' done' : (d.status === 'failed' || d.status === 'cancelled' ? ' fail' : ''));

                var c = d.progress_counters || {};
                document.getElementById('m-statements').textContent = c.statements_executed || 0;
                var fDone = c.files_processed != null ? c.files_processed : (c.files_extracted || 0);
                var fTot = c.files_total || 0;
                document.getElementById('m-files').textContent = fDone + ' / ' + fTot;
                var bDone = c.bytes_processed != null ? c.bytes_processed : (c.bytes_extracted || 0);
                document.getElementById('m-bytes').textContent = formatBytes(bDone);

                if (d.log_content) {
                    var box = document.getElementById('log-box');
                    var atBottom = (box.scrollHeight - box.scrollTop - box.clientHeight) < 40;
                    box.textContent = d.log_content;
                    if (atBottom) box.scrollTop = box.scrollHeight;
                }

                var banner = document.getElementById('status-banner');
                if (d.status === 'completed') {
                    clearInterval(timer);
                    document.getElementById('stage-spinner').style.display = 'none';
                    banner.className = 'banner success';
                    banner.textContent = 'Restore completed successfully! Because the database was restored, please log in to WordPress Admin to continue.';
                    document.getElementById('status-hint').textContent = 'Restore finished.';
                    document.getElementById('btn-cancel').style.display = 'none';
                    document.getElementById('btn-login').style.display = 'inline-block';
                } else if (d.status === 'failed' || d.status === 'cancelled') {
                    clearInterval(timer);
                    document.getElementById('stage-spinner').style.display = 'none';
                    banner.className = 'banner error';
                    banner.textContent = d.error_message || ('Restore ' + d.status + '.');
                    document.getElementById('status-hint').textContent = 'Restore stopped.';
                    document.getElementById('btn-cancel').style.display = 'none';
                    document.getElementById('btn-admin').style.display = 'inline-block';
                } else if (d.site_url && Number(d.seconds_since_update) >= 6 && (Date.now() - lastCronNudge) >= 10000) {
                    lastCronNudge = Date.now();
                    fetch(d.site_url.replace(/\/+$/, '') + '/wp-cron.php?doing_wp_cron&_t=' + Date.now(), { mode: 'no-cors', cache: 'no-store' }).catch(function() {});
                }
            })
            .catch(function() {});
    }

    window.cancelRestore = function() {
        var btn = document.getElementById('btn-cancel');
        btn.disabled = true;
        btn.textContent = 'Cancelling...';
        var url = window.location.pathname + '?action=cancel&job_id=' + encodeURIComponent(jobId) + '&token=' + encodeURIComponent(token);
        fetch(url, { method: 'POST' }).catch(function() {});
    };

    poll();
    timer = setInterval(poll, 3000);
})();
</script>
</body>
</html>
