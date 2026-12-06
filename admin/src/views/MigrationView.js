import { useState, useEffect } from '@wordpress/element';
import { Card, CardHeader, CardBody, Button, Spinner, Notice, TextControl, ProgressBar } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { StatusBadge, ConfirmationDialog } from '../components/UiPrimitives';

export default function MigrationView() {
    const [config, setConfig] = useState({
        source_url: '',
        destination_url: '',
        source_path: '',
        destination_path: '',
    });
    const [loadingConfig, setLoadingConfig] = useState(true);
    const [previewing, setPreviewing] = useState(false);
    const [previewData, setPreviewData] = useState(null);

    const [replacing, setReplacing] = useState(false);
    const [replaceProgress, setReplaceProgress] = useState(0);
    const [replaceStatus, setReplaceStatus] = useState('');
    const [replaceSummary, setReplaceSummary] = useState(null);

    const [verifying, setVerifying] = useState(false);
    const [verifyReport, setVerifyReport] = useState(null);
    const [confirmReplaceOpen, setConfirmReplaceOpen] = useState(false);

    const [notice, setNotice] = useState(null);

    const appData = window.wbmData || {};
    const restUrl = appData.restUrl || '/wp-json/wp-backup-migrator/v1/';
    const nonce = appData.nonce || '';

    // Load defaults on mount
    useEffect(() => {
        const fetchConfig = async () => {
            try {
                const res = await fetch(`${restUrl}migration/config`, {
                    headers: { 'X-WP-Nonce': nonce },
                });
                if (res.ok) {
                    const data = await res.json();
                    setConfig({
                        source_url: data.source_site_url || '',
                        destination_url: data.current_site_url || '',
                        source_path: data.source_root_path || '',
                        destination_path: data.current_root_path || '',
                    });
                }
            } catch (err) {
                setNotice({ status: 'error', message: err.message });
            } finally {
                setLoadingConfig(false);
            }
        };

        fetchConfig();
    }, [restUrl, nonce]);

    const urlsDiffer = (() => {
        const s = config.source_url.trim().replace(/\/+$/, '');
        const d = config.destination_url.trim().replace(/\/+$/, '');
        return s !== '' && d !== '' && s !== d;
    })();

    const hasSourcePath = config.source_path.trim() !== '';
    const hasEffectiveWork = urlsDiffer || hasSourcePath;

    const buildPayloadConfig = () => {
        return {
            source_url: urlsDiffer ? config.source_url.trim() : '',
            destination_url: urlsDiffer ? config.destination_url.trim() : '',
            source_path: hasSourcePath ? config.source_path.trim() : '',
            destination_path: hasSourcePath ? config.destination_path.trim() : '',
        };
    };

    // Handle Dry-Run Preview
    const handlePreview = async () => {
        setPreviewing(true);
        setNotice(null);
        setPreviewData(null);

        try {
            const res = await fetch(`${restUrl}migration/preview`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce,
                },
                body: JSON.stringify(buildPayloadConfig()),
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                const errMsg = data.errors ? data.errors.join(' ') : (data.error || __('Preview failed.', 'wp-backup-migrator'));
                throw new Error(errMsg);
            }
            setPreviewData(data);
        } catch (err) {
            setNotice({ status: 'error', message: err.message });
        } finally {
            setPreviewing(false);
        }
    };

    // Execute Sliced Search & Replace
    const handleRunReplace = async () => {
        setConfirmReplaceOpen(false);
        setReplacing(true);
        setNotice(null);
        setReplaceSummary(null);
        setReplaceProgress(0);
        setReplaceStatus(__('Initializing search and replace...', 'wp-backup-migrator'));

        let currentState = {};
        let done = false;

        try {
            while (!done) {
                const res = await fetch(`${restUrl}migration/replace`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-WP-Nonce': nonce,
                    },
                    body: JSON.stringify({
                        ...buildPayloadConfig(),
                        state: currentState,
                        budget_seconds: 4.5,
                    }),
                });

                const data = await res.json();
                if (!res.ok || !data.success) {
                    const errMsg = data.errors ? data.errors.join(' ') : (data.error || __('Search & replace slice failed.', 'wp-backup-migrator'));
                    throw new Error(errMsg);
                }

                setReplaceProgress(data.progress || 0);
                setReplaceStatus(sprintf(__('Processing table: %s (%d of %d tables)', 'wp-backup-migrator'), data.current_table, data.tables_processed, data.total_tables));

                if (data.done) {
                    done = true;
                    setReplaceSummary(data);
                    setReplaceProgress(100);
                    setReplaceStatus(__('Search and replace complete!', 'wp-backup-migrator'));
                    setNotice({
                        status: 'success',
                        message: sprintf(__('Completed search and replace! Updated %d rows across %d tables (%d cells replaced).', 'wp-backup-migrator'), data.rows_updated, data.tables_processed, data.cells_replaced),
                    });
                    // Automatically trigger verification check
                    handleRunVerify();
                } else {
                    currentState = data.state;
                }
            }
        } catch (err) {
            setNotice({ status: 'error', message: err.message });
        } finally {
            setReplacing(false);
        }
    };

    // Handle Migration Verification Checks
    const handleRunVerify = async () => {
        setVerifying(true);
        setNotice(null);

        try {
            const queryParams = new URLSearchParams({
                destination_url: config.destination_url || '',
                source_url: config.source_url || '',
                source_path: config.source_path || '',
            });

            const res = await fetch(`${restUrl}migration/verify?${queryParams.toString()}`, {
                headers: { 'X-WP-Nonce': nonce },
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.error || __('Verification check failed.', 'wp-backup-migrator'));
            }
            setVerifyReport(data);
        } catch (err) {
            setNotice({ status: 'error', message: err.message });
        } finally {
            setVerifying(false);
        }
    };

    if (loadingConfig) {
        return (
            <div className="wbm-view-container" style={{ padding: '40px', textAlign: 'center' }}>
                <Spinner />
                <p>{__('Loading migration configuration...', 'wp-backup-migrator')}</p>
            </div>
        );
    }

    return (
        <div className="wbm-view-container">
            {notice && (
                <Notice
                    status={notice.status}
                    isDismissible
                    onRemove={() => setNotice(null)}
                    style={{ marginBottom: '20px' }}
                >
                    {notice.message}
                </Notice>
            )}

            {/* 1. Configuration Card */}
            <Card style={{ marginBottom: '20px' }}>
                <CardHeader>
                    <strong>{__('Source & Destination Configuration', 'wp-backup-migrator')}</strong>
                </CardHeader>
                <CardBody>
                    <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '20px', marginBottom: '16px' }}>
                        <div>
                            <TextControl
                                label={__('Source Site URL (Old)', 'wp-backup-migrator')}
                                help={__('Original WordPress site URL to replace (e.g., https://oldsite.com)', 'wp-backup-migrator')}
                                value={config.source_url}
                                onChange={(val) => setConfig({ ...config, source_url: val })}
                                placeholder="https://oldsite.com"
                            />
                        </div>
                        <div>
                            <TextControl
                                label={__('Destination Site URL (New)', 'wp-backup-migrator')}
                                help={__('Target WordPress site URL (e.g., https://newsite.com)', 'wp-backup-migrator')}
                                value={config.destination_url}
                                onChange={(val) => setConfig({ ...config, destination_url: val })}
                                placeholder="https://newsite.com"
                            />
                        </div>
                    </div>

                    <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '20px', marginBottom: '20px' }}>
                        <div>
                            <TextControl
                                label={__('Source Filesystem Root Path (Optional)', 'wp-backup-migrator')}
                                help={__('Old server root path (e.g., /var/www/oldsite)', 'wp-backup-migrator')}
                                value={config.source_path}
                                onChange={(val) => setConfig({ ...config, source_path: val })}
                                placeholder="/var/www/oldsite"
                            />
                        </div>
                        <div>
                            <TextControl
                                label={__('Destination Filesystem Root Path', 'wp-backup-migrator')}
                                help={__('Current WordPress root path (pre-filled with ABSPATH)', 'wp-backup-migrator')}
                                value={config.destination_path}
                                onChange={(val) => setConfig({ ...config, destination_path: val })}
                                placeholder="/var/www/newsite"
                            />
                        </div>
                    </div>

                    {!hasEffectiveWork && (
                        <p style={{ margin: '0 0 12px', fontSize: '12.5px', color: 'var(--wbm-text-muted)' }}>
                            {__('Source and destination URLs are currently identical. Change one of the URLs or enter a Source Filesystem Root Path to preview or run replacements.', 'wp-backup-migrator')}
                        </p>
                    )}

                    <div style={{ display: 'flex', gap: '12px', alignItems: 'center', flexWrap: 'wrap' }}>
                        <Button
                            variant="secondary"
                            onClick={handlePreview}
                            isBusy={previewing}
                            disabled={previewing || replacing || !hasEffectiveWork}
                        >
                            {__('Preview Replacements (Dry-Run)', 'wp-backup-migrator')}
                        </Button>
                        <Button
                            variant="primary"
                            onClick={() => setConfirmReplaceOpen(true)}
                            isBusy={replacing}
                            disabled={replacing || previewing || !hasEffectiveWork}
                        >
                            {__('Execute Search & Replace', 'wp-backup-migrator')}
                        </Button>
                        <Button
                            variant="tertiary"
                            onClick={handleRunVerify}
                            isBusy={verifying}
                            disabled={verifying || replacing}
                        >
                            {__('Run Migration Checks', 'wp-backup-migrator')}
                        </Button>
                    </div>
                </CardBody>
            </Card>

            {/* 2. Replacement Progress */}
            {replacing && (
                <Card style={{ marginBottom: '20px' }}>
                    <CardHeader>
                        <strong>{__('Search & Replace In Progress', 'wp-backup-migrator')}</strong>
                    </CardHeader>
                    <CardBody>
                        <div style={{ marginBottom: '12px' }}>
                            <ProgressBar value={replaceProgress} />
                        </div>
                        <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: '13px', color: 'var(--wbm-text-secondary)' }}>
                            <span>{replaceStatus}</span>
                            <strong>{replaceProgress}%</strong>
                        </div>
                    </CardBody>
                </Card>
            )}

            {/* 3. Preview Summary */}
            {previewData && (
                <Card style={{ marginBottom: '20px' }}>
                    <CardHeader>
                        <strong>{__('Dry-Run Replacement Preview', 'wp-backup-migrator')}</strong>
                    </CardHeader>
                    <CardBody>
                        <div style={{ marginBottom: '16px' }}>
                            <p style={{ margin: '0 0 8px', fontSize: '14px' }}>
                                <strong>{__('Total Matching Rows Detected:', 'wp-backup-migrator')}</strong>{' '}
                                <span style={{ color: 'var(--wbm-primary)', fontWeight: 'bold' }}>{previewData.total_matches}</span>{' '}
                                {sprintf(__('across %d eligible database tables.', 'wp-backup-migrator'), previewData.tables_count)}
                            </p>
                        </div>

                        {Object.keys(previewData.matching_tables || {}).length > 0 ? (
                            <table className="widefat striped" style={{ marginTop: '12px' }}>
                                <thead>
                                    <tr>
                                        <th>{__('Table Name', 'wp-backup-migrator')}</th>
                                        <th>{__('Matching Rows', 'wp-backup-migrator')}</th>
                                        <th>{__('Target Columns', 'wp-backup-migrator')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {Object.entries(previewData.matching_tables).map(([table, details]) => (
                                        <tr key={table}>
                                            <td><code>{table}</code></td>
                                            <td><strong>{details.matches}</strong></td>
                                            <td><small>{details.columns.join(', ')}</small></td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        ) : (
                            <p style={{ color: 'var(--wbm-success)', margin: 0 }}>
                                {__('No matching rows found in database for the specified parameters.', 'wp-backup-migrator')}
                            </p>
                        )}
                    </CardBody>
                </Card>
            )}

            {/* 4. Migration Verification Report */}
            {verifyReport && (
                <Card style={{ marginBottom: '20px' }}>
                    <CardHeader>
                        <div style={{ display: 'flex', justifyContent: 'space-between', width: '100%', alignItems: 'center' }}>
                            <strong>{__('Migration Verification Report', 'wp-backup-migrator')}</strong>
                            <StatusBadge status={verifyReport.overall_status} label={verifyReport.overall_status.toUpperCase()} />
                        </div>
                    </CardHeader>
                    <CardBody>
                        <div style={{ display: 'flex', gap: '20px', marginBottom: '16px', fontSize: '13px' }}>
                            <span><strong>{__('Passed:', 'wp-backup-migrator')}</strong> {verifyReport.summary.passed}</span>
                            {verifyReport.summary.warnings > 0 && (
                                <span style={{ color: 'var(--wbm-warning)' }}><strong>{__('Warnings:', 'wp-backup-migrator')}</strong> {verifyReport.summary.warnings}</span>
                            )}
                            {verifyReport.summary.failed > 0 && (
                                <span style={{ color: 'var(--wbm-danger)' }}><strong>{__('Failed:', 'wp-backup-migrator')}</strong> {verifyReport.summary.failed}</span>
                            )}
                        </div>

                        <div className="wbm-checks-list">
                            {(verifyReport.checks || []).map((check) => {
                                const borderColor =
                                    check.status === 'pass'
                                        ? 'var(--wbm-success)'
                                        : check.status === 'warning'
                                        ? 'var(--wbm-warning)'
                                        : 'var(--wbm-danger)';

                                return (
                                    <div
                                        key={check.id}
                                        style={{
                                            padding: '12px 14px',
                                            marginBottom: '8px',
                                            background: 'var(--wbm-surface-subtle)',
                                            borderLeft: `3px solid ${borderColor}`,
                                            borderRadius: 'var(--wbm-radius-sm)',
                                            display: 'flex',
                                            justifyContent: 'space-between',
                                            alignItems: 'center',
                                            gap: '12px',
                                        }}
                                    >
                                        <div>
                                            <strong>{check.name}</strong>
                                            <div style={{ fontSize: '13px', color: 'var(--wbm-text-secondary)', marginTop: '2px' }}>
                                                {check.message}
                                            </div>
                                        </div>
                                        <StatusBadge status={check.status} label={check.status} />
                                    </div>
                                );
                            })}
                        </div>
                    </CardBody>
                </Card>
            )}

            <ConfirmationDialog
                isOpen={confirmReplaceOpen}
                title={__('Execute Database Search & Replace', 'wp-backup-migrator')}
                message={__('Are you sure you want to execute database search and replace across your WordPress tables?', 'wp-backup-migrator')}
                warning={__('This modifies database records in place. Please ensure you have a recent verified backup before proceeding.', 'wp-backup-migrator')}
                confirmLabel={__('Run Search & Replace', 'wp-backup-migrator')}
                isDestructive
                isBusy={replacing}
                onConfirm={handleRunReplace}
                onCancel={() => setConfirmReplaceOpen(false)}
            />
        </div>
    );
}
