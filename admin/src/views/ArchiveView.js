import { useState } from '@wordpress/element';
import {
    Card,
    CardHeader,
    CardBody,
    Notice,
    Button,
    CheckboxControl,
    RadioControl,
    Spinner,
    ProgressBar,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

function formatBytes(bytes) {
    if (bytes === null || bytes === undefined) {
        return __('Unavailable', 'wp-backup-migrator');
    }
    if (bytes === 0) {
        return '0 B';
    }
    const k = 1024;
    const sizes = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.floor(Math.log(bytes) / Math.log(k));
    return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
}

export default function ArchiveView() {
    const [includeFiles, setIncludeFiles] = useState(true);
    const [includeDatabase, setIncludeDatabase] = useState(true);
    const [compression, setCompression] = useState('deflate');
    const [useDefaultExclusions, setUseDefaultExclusions] = useState(true);

    const [building, setBuilding] = useState(false);
    const [buildResult, setBuildResult] = useState(null);
    const [error, setError] = useState(null);

    const restUrl = window.wbmData?.restUrl;
    const nonce = window.wbmData?.nonce;

    const handleStartBuild = async () => {
        if (!includeFiles && !includeDatabase) {
            setError(__('Please select at least one of filesystem content or database content.', 'wp-backup-migrator'));
            return;
        }

        setBuilding(true);
        setError(null);
        setBuildResult(null);

        if (!restUrl) {
            setError(__('REST API configuration is missing.', 'wp-backup-migrator'));
            setBuilding(false);
            return;
        }

        try {
            // Step 1: Start Archive Build
            const startRes = await fetch(`${restUrl}archive/start`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce || '',
                },
                body: JSON.stringify({
                    include_files: includeFiles,
                    include_database: includeDatabase,
                    compression: compression,
                    use_default_exclusions: useDefaultExclusions,
                    budget_seconds: 15.0,
                }),
            });

            if (!startRes.ok) {
                const errData = await startRes.json().catch(() => ({}));
                throw new Error(errData.message || __('Failed to initialize backup archive process.', 'wp-backup-migrator'));
            }

            let currentData = await startRes.json();
            setBuildResult(currentData);
            let currentStatus = currentData.status;

            // Step 2: Slicing continuation loop
            while (currentStatus === 'in_progress' || currentStatus === 'initialized') {
                const sliceRes = await fetch(`${restUrl}archive/slice`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-WP-Nonce': nonce || '',
                    },
                    body: JSON.stringify({
                        token: currentData.token,
                        budget_seconds: 15.0,
                    }),
                });

                if (!sliceRes.ok) {
                    const sliceErr = await sliceRes.json().catch(() => ({}));
                    throw new Error(sliceErr.message || __('Archive slice processing failed.', 'wp-backup-migrator'));
                }

                currentData = await sliceRes.json();
                setBuildResult(currentData);
                currentStatus = currentData.status;

                if (currentStatus === 'completed' || currentStatus === 'partial' || currentStatus === 'failed') {
                    break;
                }
            }
        } catch (err) {
            setError(err.message || __('An error occurred while creating the backup archive.', 'wp-backup-migrator'));
        } finally {
            setBuilding(false);
        }
    };

    return (
        <div className="wbm-archive-view">
            <div className="wbm-view-header">
                <h2>{__('Archive Engine & Package Manifest', 'wp-backup-migrator')}</h2>
                <p className="wbm-view-description">
                    {__(
                        'Build secure, time-sliced ZipArchive backup packages combining your database SQL dump, selected site files, and cryptographic manifest.json with post-build integrity validation.',
                        'wp-backup-migrator'
                    )}
                </p>
            </div>

            {/* Error Notice */}
            {error && (
                <Notice status="error" isDismissible={false} className="wbm-notice">
                    <p>
                        <strong>{__('Archive Error:', 'wp-backup-migrator')}</strong> {error}
                    </p>
                </Notice>
            )}

            {/* Progress Notice */}
            {building && (
                <Notice status="info" isDismissible={false} className="wbm-notice">
                    <div style={{ display: 'flex', alignItems: 'center', gap: '10px' }}>
                        <Spinner />
                        <span>
                            <strong>{__('Building Backup Package...', 'wp-backup-migrator')}</strong>{' '}
                            {buildResult?.phase === 'database' && __('Preparing & streaming database SQL export...', 'wp-backup-migrator')}
                            {buildResult?.phase === 'files' &&
                                sprintf(__('Packaging site files (%d files, %s processed)...', 'wp-backup-migrator'),
                                    buildResult.processed_files || 0,
                                    formatBytes(buildResult.processed_bytes || 0)
                                )}
                            {buildResult?.phase === 'manifest' && __('Compiling manifest.json & checksum inventory...', 'wp-backup-migrator')}
                            {buildResult?.phase === 'validating' && __('Executing post-build archive integrity validation...', 'wp-backup-migrator')}
                        </span>
                    </div>
                </Notice>
            )}

            {/* Success Notice */}
            {!building && buildResult?.status === 'completed' && (
                <Notice status="success" isDismissible={false} className="wbm-notice">
                    <p>
                        <strong>{__('Backup Archive Created and Verified Successfully!', 'wp-backup-migrator')}</strong>{' '}
                        {sprintf(
                            __('Built in %s seconds. Archive size: %s. Manifest items: %d. Integrity Check: VERIFIED.', 'wp-backup-migrator'),
                            buildResult.elapsed_seconds,
                            formatBytes(buildResult.package_size),
                            buildResult.manifest?.entries_count || 0
                        )}
                    </p>
                    <div style={{ marginTop: '12px' }}>
                        <Button
                            isPrimary
                            href={`${restUrl}archive/download?token=${buildResult.token}&_wpnonce=${encodeURIComponent(nonce || '')}`}
                            target="_blank"
                            rel="noopener noreferrer"
                        >
                            {__('Download Backup Archive (.zip)', 'wp-backup-migrator')}
                        </Button>
                    </div>
                </Notice>
            )}

            {/* Main Grid: Selection / Configuration & Live Progress */}
            <div className="wbm-database-grid">
                {/* Column 1: Backup Configuration Card */}
                <Card className="wbm-card">
                    <CardHeader>
                        <h3>{__('Backup Content & Options', 'wp-backup-migrator')}</h3>
                    </CardHeader>
                    <CardBody>
                        <div style={{ marginBottom: '16px' }}>
                            <CheckboxControl
                                label={<strong>{__('Include Database Content (Streaming SQL)', 'wp-backup-migrator')}</strong>}
                                help={__('Exports all WordPress tables into a self-contained, foreign-key safe SQL dump inside the archive.', 'wp-backup-migrator')}
                                checked={includeDatabase}
                                onChange={setIncludeDatabase}
                                disabled={building}
                            />
                        </div>

                        <div style={{ marginBottom: '16px' }}>
                            <CheckboxControl
                                label={<strong>{__('Include Filesystem Content', 'wp-backup-migrator')}</strong>}
                                help={__('Archives WordPress root files, plugins, themes, and uploads while respecting exclusion rules.', 'wp-backup-migrator')}
                                checked={includeFiles}
                                onChange={setIncludeFiles}
                                disabled={building}
                            />
                        </div>

                        <div style={{ marginBottom: '16px' }}>
                            <CheckboxControl
                                label={__('Apply Default Safety Exclusions', 'wp-backup-migrator')}
                                help={__('Automatically excludes wp-content/cache, wbm-backups, and node_modules subtrees.', 'wp-backup-migrator')}
                                checked={useDefaultExclusions}
                                onChange={setUseDefaultExclusions}
                                disabled={building}
                            />
                        </div>

                        <div style={{ marginBottom: '20px' }}>
                            <RadioControl
                                label={<strong>{__('Compression Mode (ADR-007)', 'wp-backup-migrator')}</strong>}
                                selected={compression}
                                options={[
                                    { label: __('Deflate (Standard ZIP compression, smaller file size)', 'wp-backup-migrator'), value: 'deflate' },
                                    { label: __('Store (No compression, fastest packaging speed)', 'wp-backup-migrator'), value: 'store' },
                                ]}
                                onChange={setCompression}
                                disabled={building}
                            />
                        </div>

                        <Button
                            isPrimary
                            isBusy={building}
                            disabled={building || (!includeFiles && !includeDatabase)}
                            onClick={handleStartBuild}
                            style={{ width: '100%', justifyContent: 'center' }}
                        >
                            {building ? __('Packaging Backup Archive...', 'wp-backup-migrator') : __('Build Backup Package (.zip)', 'wp-backup-migrator')}
                        </Button>
                    </CardBody>
                </Card>

                {/* Column 2: Live Progress & Manifest Overview Card */}
                <Card className="wbm-card">
                    <CardHeader>
                        <h3>{__('Live Packaging Status & Package Manifest', 'wp-backup-migrator')}</h3>
                    </CardHeader>
                    <CardBody>
                        {buildResult ? (
                            <div className="wbm-export-progress-section">
                                <div className="wbm-metrics-container">
                                    <div className="wbm-metric-row highlight">
                                        <span className="wbm-metric-label">{__('Packaging Phase:', 'wp-backup-migrator')}</span>
                                        <span className="wbm-metric-value" style={{ textTransform: 'uppercase' }}>
                                            {buildResult.phase}
                                        </span>
                                    </div>
                                    <div className="wbm-metric-row">
                                        <span className="wbm-metric-label">{__('Files Processed:', 'wp-backup-migrator')}</span>
                                        <span className="wbm-metric-value">{buildResult.processed_files?.toLocaleString() || 0}</span>
                                    </div>
                                    <div className="wbm-metric-row">
                                        <span className="wbm-metric-label">{__('Filesystem Data Packaged:', 'wp-backup-migrator')}</span>
                                        <span className="wbm-metric-value">{formatBytes(buildResult.processed_bytes)}</span>
                                    </div>
                                    {buildResult.package_size > 0 && (
                                        <div className="wbm-metric-row">
                                            <span className="wbm-metric-label">{__('Final Archive Size:', 'wp-backup-migrator')}</span>
                                            <span className="wbm-metric-value">{formatBytes(buildResult.package_size)}</span>
                                        </div>
                                    )}
                                    <div className="wbm-metric-row">
                                        <span className="wbm-metric-label">{__('Elapsed Execution Time:', 'wp-backup-migrator')}</span>
                                        <span className="wbm-metric-value">{buildResult.elapsed_seconds}s</span>
                                    </div>
                                    {(buildResult.package_fingerprint || buildResult.package_hash) && (
                                        <div className="wbm-metric-row">
                                            <span className="wbm-metric-label">{__('Package Fingerprint:', 'wp-backup-migrator')}</span>
                                            <span className="wbm-metric-value" style={{ fontFamily: 'monospace', fontSize: '11px', wordBreak: 'break-all' }}>
                                                {buildResult.package_fingerprint || buildResult.package_hash}
                                            </span>
                                        </div>
                                    )}
                                </div>

                                {/* Manifest Details Card */}
                                {buildResult.manifest && (
                                    <div className="wbm-db-summary-box" style={{ marginTop: '16px' }}>
                                        <h4 style={{ margin: '0 0 10px 0' }}>{__('Package Manifest Preview', 'wp-backup-migrator')}</h4>
                                        <div className="wbm-summary-stat">
                                            <span className="wbm-stat-label">{__('Manifest Format:', 'wp-backup-migrator')}</span>
                                            <span className="wbm-stat-value">{buildResult.manifest.manifest_version || '1.0.0'}</span>
                                        </div>
                                        <div className="wbm-summary-stat">
                                            <span className="wbm-stat-label">{__('Plugin Version:', 'wp-backup-migrator')}</span>
                                            <span className="wbm-stat-value">{buildResult.manifest.plugin_version}</span>
                                        </div>
                                        <div className="wbm-summary-stat">
                                            <span className="wbm-stat-label">{__('Total Archive Entries:', 'wp-backup-migrator')}</span>
                                            <span className="wbm-stat-value">{buildResult.manifest.entries_count}</span>
                                        </div>
                                        <div className="wbm-summary-stat">
                                            <span className="wbm-stat-label">{__('Integrity Validation:', 'wp-backup-migrator')}</span>
                                            <span className="wbm-stat-value" style={{ color: 'var(--wbm-success)', fontWeight: 'bold' }}>
                                                {buildResult.validation_result?.valid ? __('VALID (PASSED)', 'wp-backup-migrator') : __('PENDING', 'wp-backup-migrator')}
                                            </span>
                                        </div>
                                    </div>
                                )}
                            </div>
                        ) : (
                            <div className="wbm-empty-state">
                                <p>
                                    {__(
                                        'Configure backup options and click "Build Backup Package (.zip)" to generate a validated backup archive.',
                                        'wp-backup-migrator'
                                    )}
                                </p>
                            </div>
                        )}
                    </CardBody>
                </Card>
            </div>
        </div>
    );
}
