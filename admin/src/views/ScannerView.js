import { useState } from '@wordpress/element';
import {
    Card,
    CardHeader,
    CardBody,
    Notice,
    Button,
    CheckboxControl,
    TextareaControl,
    Spinner,
    Panel,
    PanelBody,
    PanelRow,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

function formatBytes(bytes) {
    if (bytes === null || bytes === undefined) {
        return __('Unavailable (null)', 'wp-backup-migrator');
    }
    if (bytes === 0) {
        return '0 B';
    }
    const k = 1024;
    const sizes = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.floor(Math.log(bytes) / Math.log(k));
    return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
}

function formatPartialReason(reason) {
    switch (reason) {
        case 'oversized_directory_timeout':
            return __('Oversized directory exceeded execution slice budget. Truncated safely to avoid server timeout.', 'wp-backup-migrator');
        case 'directory_queue_overflow':
            return __('Directory fan-out exceeded transient queue capacity (1,000 directories). Stopped immediately.', 'wp-backup-migrator');
        case 'state_size_limit_exceeded':
            return __('Scan state exceeded 64 KB memory limit. Traversal compacted safely.', 'wp-backup-migrator');
        default:
            return reason || __('Execution budget or resource constraint encountered.', 'wp-backup-migrator');
    }
}

export default function ScannerView() {
    const [useDefaults, setUseDefaults] = useState(true);
    const [customDirsInput, setCustomDirsInput] = useState('');
    const [customPatternsInput, setCustomPatternsInput] = useState('*.log\n*.tmp\n*.bak\n.DS_Store');
    const [selectedTreeDirs, setSelectedTreeDirs] = useState([]);
    const [scanning, setScanning] = useState(false);
    const [scanResult, setScanResult] = useState(null);
    const [error, setError] = useState(null);

    const commonDirs = [
        { path: 'wp-admin', label: 'wp-admin' },
        { path: 'wp-includes', label: 'wp-includes' },
        { path: 'wp-content/plugins', label: 'wp-content/plugins' },
        { path: 'wp-content/themes', label: 'wp-content/themes' },
        { path: 'wp-content/uploads', label: 'wp-content/uploads' },
    ];

    const toggleTreeDir = (path) => {
        setSelectedTreeDirs((prev) =>
            prev.includes(path) ? prev.filter((p) => p !== path) : [...prev, path]
        );
    };

    const handleStartScan = async () => {
        setScanning(true);
        setError(null);
        setScanResult(null);

        const restUrl = window.wbmData?.restUrl;
        const nonce = window.wbmData?.nonce;

        if (!restUrl) {
            setError(__('REST API configuration is missing.', 'wp-backup-migrator'));
            setScanning(false);
            return;
        }

        // Parse custom directory lines and merge with selected tree dirs.
        const manualDirs = customDirsInput
            .split('\n')
            .map((s) => s.trim())
            .filter((s) => s !== '');
        const combinedDirs = Array.from(new Set([...selectedTreeDirs, ...manualDirs]));

        // Parse wildcard patterns.
        const patterns = customPatternsInput
            .split('\n')
            .map((s) => s.trim())
            .filter((s) => s !== '');

        try {
            // 1. Initial Slice / Start Scan
            const startRes = await fetch(restUrl + 'scan/start', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce || '',
                },
                body: JSON.stringify({
                    use_default_exclusions: useDefaults,
                    custom_dir_exclusions: combinedDirs,
                    custom_patterns: patterns,
                    budget_seconds: 10.0,
                }),
            });

            if (!startRes.ok) {
                const errJson = await startRes.json().catch(() => ({}));
                throw new Error(errJson.message || __('Failed to start scan (HTTP ' + startRes.status + ')', 'wp-backup-migrator'));
            }

            let currentData = await startRes.json();
            setScanResult(currentData);

            // 2. Client-driven Slicing Loop
            let currentStatus = currentData.status;
            const token = currentData.token;

            while (currentStatus === 'scanning') {
                const sliceRes = await fetch(restUrl + 'scan/slice', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-WP-Nonce': nonce || '',
                    },
                    body: JSON.stringify({
                        token: token,
                        budget_seconds: 10.0,
                    }),
                });

                if (!sliceRes.ok) {
                    const sliceErr = await sliceRes.json().catch(() => ({}));
                    throw new Error(sliceErr.message || __('Scan slice failed (HTTP ' + sliceRes.status + ')', 'wp-backup-migrator'));
                }

                currentData = await sliceRes.json();
                setScanResult(currentData);
                currentStatus = currentData.status;

                if (currentStatus === 'completed' || currentStatus === 'partial') {
                    break;
                }
            }
        } catch (err) {
            setError(err.message || __('An unexpected error occurred during scanning.', 'wp-backup-migrator'));
        } finally {
            setScanning(false);
        }
    };

    const accounting = scanResult?.accounting || {};
    const warnings = scanResult?.warnings || {};

    return (
        <div className="wbm-scanner-view">
            {/* Header & Description */}
            <div className="wbm-view-header">
                <h2>{__('Filesystem Scanner & Exclusion Engine', 'wp-backup-migrator')}</h2>
                <p className="wbm-view-description">
                    {__(
                        'Scan your WordPress filesystem within ABSPATH to calculate payload size, inspect eligible files, and verify exclusion rules with bounded execution budgets.',
                        'wp-backup-migrator'
                    )}
                </p>
            </div>

            {/* Error Notice */}
            {error && (
                <Notice status="error" isDismissible={false} className="wbm-notice">
                    <p>
                        <strong>{__('Scan Error:', 'wp-backup-migrator')}</strong> {error}
                    </p>
                    <Button isSecondary onClick={handleStartScan} disabled={scanning} style={{ marginTop: '8px' }}>
                        {__('Retry Scan', 'wp-backup-migrator')}
                    </Button>
                </Notice>
            )}

            {/* Scan Progress & Outcome Notices */}
            {scanning && (
                <Notice status="info" isDismissible={false} className="wbm-notice">
                    <div style={{ display: 'flex', alignItems: 'center', gap: '10px' }}>
                        <Spinner />
                        <span>
                            <strong>{__('Scanning in progress...', 'wp-backup-migrator')}</strong>{' '}
                            {__('Executing bounded slices (10s budget). Please keep this window open.', 'wp-backup-migrator')}
                        </span>
                    </div>
                </Notice>
            )}

            {!scanning && scanResult?.status === 'completed' && (
                <Notice status="success" isDismissible={false} className="wbm-notice">
                    <p>
                        <strong>{__('Scan Completed Successfully!', 'wp-backup-migrator')}</strong>{' '}
                        {sprintf(
                            __('Traversed filesystem in %s seconds. All eligible files and sizes accounted for.', 'wp-backup-migrator'),
                            scanResult.elapsed_seconds
                        )}
                    </p>
                </Notice>
            )}

            {!scanning && scanResult?.is_partial && (
                <Notice status="warning" isDismissible={false} className="wbm-notice">
                    <p>
                        <strong>{__('Scan Partial / Incomplete:', 'wp-backup-migrator')}</strong>{' '}
                        {formatPartialReason(scanResult.partial_reason)}
                    </p>
                    <p style={{ margin: '4px 0 0', fontSize: '12px' }}>
                        {__('Reported numbers represent a partial estimate of the scanned subset.', 'wp-backup-migrator')}
                    </p>
                </Notice>
            )}

            {/* Two-Column Grid: Configuration & Results */}
            <div className="wbm-scanner-grid">
                {/* Column 1: Exclusion Rules & Tree */}
                <Card className="wbm-card">
                    <CardHeader>
                        <h3>{__('Exclusion Rules & Directory Filter', 'wp-backup-migrator')}</h3>
                    </CardHeader>
                    <CardBody>
                        {/* Default Exclusions Toggle */}
                        <div className="wbm-form-section">
                            <CheckboxControl
                                label={__('Apply Core Default Exclusions', 'wp-backup-migrator')}
                                help={__(
                                    'Prunes: wp-content/cache/, wp-content/uploads/wbm-backups/, node_modules/, and .git/',
                                    'wp-backup-migrator'
                                )}
                                checked={useDefaults}
                                onChange={setUseDefaults}
                                disabled={scanning}
                            />
                        </div>

                        {/* Directory Quick-Selector */}
                        <div className="wbm-form-section">
                            <label className="wbm-form-label">
                                <strong>{__('Directory Tree Quick-Exclusions', 'wp-backup-migrator')}</strong>
                            </label>
                            <p className="wbm-form-help">
                                {__('Check folders to prune entire subtrees from the backup scan:', 'wp-backup-migrator')}
                            </p>
                            <div className="wbm-tree-box">
                                {commonDirs.map((dir) => (
                                    <CheckboxControl
                                        key={dir.path}
                                        label={dir.label}
                                        checked={selectedTreeDirs.includes(dir.path)}
                                        onChange={() => toggleTreeDir(dir.path)}
                                        disabled={scanning}
                                    />
                                ))}
                            </div>
                        </div>

                        {/* Custom Directory Input */}
                        <div className="wbm-form-section">
                            <TextareaControl
                                label={__('Custom Directory Exclusions (one per line)', 'wp-backup-migrator')}
                                help={__('Relative to ABSPATH without leading slash. Traversal sequences (..) are rejected.', 'wp-backup-migrator')}
                                value={customDirsInput}
                                onChange={setCustomDirsInput}
                                rows={3}
                                disabled={scanning}
                                placeholder="wp-content/uploads/temp&#10;wp-content/upgrade"
                            />
                        </div>

                        {/* Custom Wildcard Patterns */}
                        <div className="wbm-form-section">
                            <TextareaControl
                                label={__('Filename & Extension Wildcards (one per line)', 'wp-backup-migrator')}
                                help={__('Matches filenames during scan (e.g. *.log, *.tmp, *.bak, .DS_Store).', 'wp-backup-migrator')}
                                value={customPatternsInput}
                                onChange={setCustomPatternsInput}
                                rows={4}
                                disabled={scanning}
                            />
                        </div>

                        <Button
                            isPrimary
                            isBusy={scanning}
                            disabled={scanning}
                            onClick={handleStartScan}
                            style={{ width: '100%', justifyContent: 'center' }}
                        >
                            {scanning ? __('Scanning Filesystem...', 'wp-backup-migrator') : __('Start Filesystem Scan', 'wp-backup-migrator')}
                        </Button>
                    </CardBody>
                </Card>

                {/* Column 2: Live Metrics & Accounting */}
                <Card className="wbm-card">
                    <CardHeader>
                        <h3>{__('Live Inventory & Accounting', 'wp-backup-migrator')}</h3>
                    </CardHeader>
                    <CardBody>
                        {!scanResult && !scanning && (
                            <div className="wbm-empty-state">
                                <p>{__('No scan active. Configure exclusions and click "Start Filesystem Scan".', 'wp-backup-migrator')}</p>
                            </div>
                        )}

                        {(scanning || scanResult) && (
                            <div className="wbm-metrics-container">
                                <div className="wbm-metric-row highlight">
                                    <span className="wbm-metric-label">{__('Eligible Files for Backup:', 'wp-backup-migrator')}</span>
                                    <span className="wbm-metric-value">{accounting.eligible_files?.toLocaleString() || 0}</span>
                                </div>
                                <div className="wbm-metric-row highlight">
                                    <span className="wbm-metric-label">{__('Total Eligible Payload Size:', 'wp-backup-migrator')}</span>
                                    <span className="wbm-metric-value">{formatBytes(accounting.eligible_bytes)}</span>
                                </div>
                                <div className="wbm-metric-divider" />
                                <div className="wbm-metric-row">
                                    <span className="wbm-metric-label">{__('Total Entries Encountered:', 'wp-backup-migrator')}</span>
                                    <span className="wbm-metric-value">{accounting.total_file_entries_encountered?.toLocaleString() || 0}</span>
                                </div>
                                <div className="wbm-metric-row">
                                    <span className="wbm-metric-label">{__('Inspected Excluded Files:', 'wp-backup-migrator')}</span>
                                    <span className="wbm-metric-value">
                                        {accounting.excluded_files_inspected?.toLocaleString() || 0} ({formatBytes(accounting.excluded_bytes_inspected)})
                                    </span>
                                </div>
                                <div className="wbm-metric-row">
                                    <span className="wbm-metric-label">{__('Pruned Directory Subtrees:', 'wp-backup-migrator')}</span>
                                    <span className="wbm-metric-value">{accounting.pruned_directory_subtrees?.toLocaleString() || 0}</span>
                                </div>
                                <div className="wbm-metric-row">
                                    <span className="wbm-metric-label">{__('Unreadable Files:', 'wp-backup-migrator')}</span>
                                    <span className="wbm-metric-value">{accounting.unreadable_files || 0}</span>
                                </div>
                                <div className="wbm-metric-row">
                                    <span className="wbm-metric-label">{__('Skipped Symlinks (Never Followed):', 'wp-backup-migrator')}</span>
                                    <span className="wbm-metric-value">{accounting.skipped_symlinks || 0}</span>
                                </div>
                                <div className="wbm-metric-row">
                                    <span className="wbm-metric-label">{__('Elapsed Slice Time:', 'wp-backup-migrator')}</span>
                                    <span className="wbm-metric-value">{scanResult?.elapsed_seconds || 0}s</span>
                                </div>
                            </div>
                        )}

                        {/* Warnings & Excluded Samples Panel */}
                        {scanResult && (
                            <Panel className="wbm-warnings-panel" style={{ marginTop: '20px' }}>
                                <PanelBody title={__('Warnings & Skipped Samples (Max 50)', 'wp-backup-migrator')} initialOpen={false}>
                                    {/* Skipped Symlinks */}
                                    {warnings.skipped_symlinks?.count > 0 && (
                                        <div className="wbm-warning-category">
                                            <h4>{sprintf(__('Skipped Symlinks (%d):', 'wp-backup-migrator'), warnings.skipped_symlinks.count)}</h4>
                                            <ul className="wbm-sample-list">
                                                {warnings.skipped_symlinks.samples.map((path, idx) => (
                                                    <li key={idx}><code>{path}</code></li>
                                                ))}
                                            </ul>
                                            {warnings.skipped_symlinks.has_more && <p className="wbm-has-more">{__('(Additional symlinks omitted)', 'wp-backup-migrator')}</p>}
                                        </div>
                                    )}

                                    {/* Unreadable Files */}
                                    {warnings.unreadable_files?.count > 0 && (
                                        <div className="wbm-warning-category">
                                            <h4>{sprintf(__('Unreadable Files (%d):', 'wp-backup-migrator'), warnings.unreadable_files.count)}</h4>
                                            <ul className="wbm-sample-list">
                                                {warnings.unreadable_files.samples.map((path, idx) => (
                                                    <li key={idx}><code>{path}</code></li>
                                                ))}
                                            </ul>
                                            {warnings.unreadable_files.has_more && <p className="wbm-has-more">{__('(Additional unreadable files omitted)', 'wp-backup-migrator')}</p>}
                                        </div>
                                    )}

                                    {/* Incomplete Directories */}
                                    {warnings.incomplete_directories?.count > 0 && (
                                        <div className="wbm-warning-category">
                                            <h4>{sprintf(__('Incomplete / Oversized Directories (%d):', 'wp-backup-migrator'), warnings.incomplete_directories.count)}</h4>
                                            <ul className="wbm-sample-list">
                                                {warnings.incomplete_directories.samples.map((path, idx) => (
                                                    <li key={idx}><code>{path}</code></li>
                                                ))}
                                            </ul>
                                        </div>
                                    )}

                                    {warnings.skipped_symlinks?.count === 0 &&
                                        warnings.unreadable_files?.count === 0 &&
                                        warnings.incomplete_directories?.count === 0 && (
                                            <p>{__('No warnings or inaccessible items encountered during this scan.', 'wp-backup-migrator')}</p>
                                        )}
                                </PanelBody>
                            </Panel>
                        )}
                    </CardBody>
                </Card>
            </div>
        </div>
    );
}
