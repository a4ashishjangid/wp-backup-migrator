import { useState, useEffect } from '@wordpress/element';
import { Card, CardHeader, CardBody, Button, Spinner, Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import LoadingState from '../components/LoadingState';
import { StatusBadge, StatCard, AccordionRow } from '../components/UiPrimitives';

export default function DiagnosticsView() {
    const [report, setReport] = useState(null);
    const [loading, setLoading] = useState(true);
    const [refreshing, setRefreshing] = useState(false);
    const [error, setError] = useState(null);
    const [exporting, setExporting] = useState(false);
    const [expandedCategories, setExpandedCategories] = useState({
        system: true,
        storage_security: true,
    });

    const appData = window.wbmData || {};
    const restUrl = appData.restUrl || '/wp-json/wp-backup-migrator/v1/';
    const nonce = appData.nonce || '';

    const fetchReport = (isRefresh = false) => {
        if (isRefresh) {
            setRefreshing(true);
        } else {
            setLoading(true);
        }
        setError(null);

        fetch(`${restUrl}diagnostics`, {
            headers: {
                'X-WP-Nonce': nonce,
            },
        })
            .then((res) => {
                if (!res.ok) {
                    throw new Error(sprintf(__('Server returned HTTP %d: %s', 'wp-backup-migrator'), res.status, res.statusText));
                }
                return res.json();
            })
            .then((data) => {
                setReport(data);
                setLoading(false);
                setRefreshing(false);
            })
            .catch((err) => {
                setError(err.message || __('Failed to run system diagnostics.', 'wp-backup-migrator'));
                setLoading(false);
                setRefreshing(false);
            });
    };

    useEffect(() => {
        fetchReport();
    }, []);

    const handleDownloadJson = () => {
        setExporting(true);
        fetch(`${restUrl}diagnostics/export`, {
            headers: {
                'X-WP-Nonce': nonce,
            },
        })
            .then((res) => {
                if (!res.ok) {
                    throw new Error(__('Failed to export diagnostic report.', 'wp-backup-migrator'));
                }
                return res.json();
            })
            .then((data) => {
                const blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
                const url = window.URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = `wbm-diagnostics-${new Date().toISOString().slice(0, 10)}.json`;
                document.body.appendChild(a);
                a.click();
                window.URL.revokeObjectURL(url);
                document.body.removeChild(a);
                setExporting(false);
            })
            .catch((err) => {
                setError(err.message);
                setExporting(false);
            });
    };

    if (loading) {
        return <LoadingState message={__('Running comprehensive system diagnostics & health checks...', 'wp-backup-migrator')} />;
    }

    if (error && !report) {
        return (
            <div className="wbm-diagnostics-container">
                <Notice status="error" isDismissible={false} className="wbm-status-notice">
                    <p><strong>{__('Diagnostics Check Failed', 'wp-backup-migrator')}</strong></p>
                    <p>{error}</p>
                    <div style={{ marginTop: '12px' }}>
                        <Button variant="secondary" onClick={() => fetchReport(false)}>
                            {__('Retry Diagnostics', 'wp-backup-migrator')}
                        </Button>
                    </div>
                </Notice>
            </div>
        );
    }

    if (!report) {
        return null;
    }

    const { status, summary, checks, remediations, metadata, timestamp } = report;

    const getStatusBadge = (st) => {
        const upper = (st || 'pass').toUpperCase();
        if (upper === 'PASS') {
            return <StatusBadge status="pass" label={__('PASS', 'wp-backup-migrator')} />;
        }
        if (upper === 'WARNING') {
            return <StatusBadge status="warning" label={__('WARNING', 'wp-backup-migrator')} />;
        }
        return <StatusBadge status="fail" label={__('FAIL', 'wp-backup-migrator')} />;
    };

    const toggleCategory = (catKey) => {
        setExpandedCategories((prev) => ({ ...prev, [catKey]: !prev[catKey] }));
    };

    const getCategoryMeta = (categoryChecks) => {
        const items = Object.values(categoryChecks || {});
        const failCount = items.filter((i) => i.status === 'fail').length;
        const warnCount = items.filter((i) => i.status === 'warning').length;
        const passCount = items.length - failCount - warnCount;
        const overall = failCount > 0 ? 'fail' : (warnCount > 0 ? 'warning' : 'pass');
        const label = failCount > 0
            ? sprintf(__('%d Failed', 'wp-backup-migrator'), failCount)
            : (warnCount > 0 ? sprintf(__('%d Warning', 'wp-backup-migrator'), warnCount) : __('All Passed', 'wp-backup-migrator'));
        const summaryText = sprintf(__('%d passed · %d warnings · %d failed', 'wp-backup-migrator'), passCount, warnCount, failCount);
        return { overall, label, summaryText };
    };

    const renderChecksTable = (categoryChecks) => {
        if (!categoryChecks) return null;
        return (
            <div className="wbm-table-scroll">
                <table className="wbm-table wbm-diagnostics-table">
                    <thead>
                        <tr>
                            <th style={{ width: '28%' }}>{__('Check', 'wp-backup-migrator')}</th>
                            <th style={{ width: '24%' }}>{__('Value', 'wp-backup-migrator')}</th>
                            <th style={{ width: '36%' }}>{__('Details', 'wp-backup-migrator')}</th>
                            <th style={{ width: '12%', textAlign: 'right' }}>{__('Status', 'wp-backup-migrator')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {Object.entries(categoryChecks).map(([key, item]) => (
                            <tr key={key}>
                                <td><strong>{item.label || key}</strong></td>
                                <td><code className="wbm-mono">{item.value || '—'}</code></td>
                                <td><span style={{ fontSize: '13px', color: 'var(--wbm-text-secondary)' }}>{item.message || '—'}</span></td>
                                <td style={{ textAlign: 'right' }}>{getStatusBadge(item.status)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        );
    };

    const categories = [
        { key: 'system', title: __('System & Environment Requirements', 'wp-backup-migrator'), data: checks?.system },
        { key: 'storage_security', title: __('Storage Directory & Path Boundaries', 'wp-backup-migrator'), data: checks?.storage_security },
        { key: 'database_schema', title: __('Database Connectivity & Persistence Schema', 'wp-backup-migrator'), data: checks?.database_schema },
        { key: 'cron_workers', title: __('WP-Cron & Background Worker Execution', 'wp-backup-migrator'), data: checks?.cron_workers },
        { key: 'backup_health', title: __('Backup Operations & Log Health', 'wp-backup-migrator'), data: checks?.backup_health },
        { key: 'restore_migration', title: __('Restore & Migration Readiness', 'wp-backup-migrator'), data: checks?.restore_migration },
    ];

    return (
        <div className="wbm-diagnostics-container">
            {/* Overall Health Summary KPI Strip */}
            <div className="wbm-kpi-grid" style={{ marginBottom: '20px' }}>
                <StatCard
                    label={__('Overall Status', 'wp-backup-migrator')}
                    value={(status || 'pass').toUpperCase()}
                    meta={sprintf(__('Checked %s UTC', 'wp-backup-migrator'), timestamp)}
                    accent={status === 'fail' ? 'danger' : (status === 'warning' ? 'warning' : 'success')}
                />
                <StatCard
                    label={__('Checks Passed', 'wp-backup-migrator')}
                    value={summary?.passed || 0}
                    meta={sprintf(__('of %d total checks', 'wp-backup-migrator'), summary?.total_checks || 0)}
                    accent="success"
                />
                <StatCard
                    label={__('Warnings', 'wp-backup-migrator')}
                    value={summary?.warnings || 0}
                    meta={__('Recommended improvements', 'wp-backup-migrator')}
                    accent={summary?.warnings > 0 ? 'warning' : 'neutral'}
                />
                <StatCard
                    label={__('Failed Checks', 'wp-backup-migrator')}
                    value={summary?.failed || 0}
                    meta={__('Requires immediate action', 'wp-backup-migrator')}
                    accent={summary?.failed > 0 ? 'danger' : 'neutral'}
                />
            </div>

            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '20px', flexWrap: 'wrap', gap: '12px' }}>
                <div style={{ display: 'flex', alignItems: 'center', gap: '10px' }}>
                    {getStatusBadge(status)}
                    <span style={{ fontSize: '13px', color: 'var(--wbm-text-muted)' }}>
                        {sprintf(__('Snapshot generated at %s UTC', 'wp-backup-migrator'), timestamp)}
                    </span>
                </div>
                <div style={{ display: 'flex', gap: '10px' }}>
                    <Button
                        variant="secondary"
                        onClick={() => fetchReport(true)}
                        disabled={refreshing}
                    >
                        {refreshing ? (
                            <>
                                <Spinner /> {__('Running...', 'wp-backup-migrator')}
                            </>
                        ) : (
                            __('Run Diagnostics Again', 'wp-backup-migrator')
                        )}
                    </Button>
                    <Button
                        variant="primary"
                        onClick={handleDownloadJson}
                        disabled={exporting}
                    >
                        {exporting ? __('Exporting...', 'wp-backup-migrator') : __('Download JSON Report', 'wp-backup-migrator')}
                    </Button>
                </div>
            </div>

            {error && (
                <Notice status="error" isDismissible={true} onRemove={() => setError(null)} style={{ marginBottom: '20px' }}>
                    <p>{error}</p>
                </Notice>
            )}

            {/* Actionable Remediation Guidance (if any warnings/failures exist) */}
            {remediations && remediations.length > 0 && (
                <Card className="wbm-remediation-card" style={{ marginBottom: '20px', borderLeft: '3px solid var(--wbm-warning)' }}>
                    <CardHeader>
                        <strong style={{ color: 'var(--wbm-danger)', fontSize: '15px' }}>
                            {sprintf(__('Actionable Remediation Guidance (%d item%s)', 'wp-backup-migrator'), remediations.length, remediations.length === 1 ? '' : 's')}
                        </strong>
                    </CardHeader>
                    <CardBody>
                        <p style={{ marginTop: 0, color: 'var(--wbm-text-secondary)' }}>
                            {__('The following items require administrative attention or server adjustment to ensure uninterrupted backups and restorations:', 'wp-backup-migrator')}
                        </p>
                        <div style={{ display: 'flex', flexDirection: 'column', gap: '12px' }}>
                            {remediations.map((rem, idx) => (
                                <div
                                    key={idx}
                                    style={{
                                        padding: '12px',
                                        backgroundColor: rem.severity === 'fail' ? 'var(--wbm-danger-bg)' : 'var(--wbm-warning-bg)',
                                        borderRadius: 'var(--wbm-radius-sm)',
                                        border: `1px solid ${rem.severity === 'fail' ? 'var(--wbm-danger)' : 'var(--wbm-warning)'}`
                                    }}
                                >
                                    <div style={{ display: 'flex', alignItems: 'center', gap: '8px', marginBottom: '4px' }}>
                                        {getStatusBadge(rem.severity)}
                                        <strong style={{ fontSize: '14px' }}>{rem.title}</strong>
                                    </div>
                                    <p style={{ margin: '4px 0 0 0', fontSize: '13px', color: 'var(--wbm-text)' }}>
                                        {rem.remediation}
                                    </p>
                                </div>
                            ))}
                        </div>
                    </CardBody>
                </Card>
            )}

            {/* Diagnostic Categories */}
            <div style={{ display: 'flex', flexDirection: 'column', gap: '12px' }}>
                {categories.map((cat) => {
                    const meta = getCategoryMeta(cat.data);
                    return (
                        <AccordionRow
                            key={cat.key}
                            title={cat.title}
                            summary={meta.summaryText}
                            status={meta.overall}
                            statusLabel={meta.label}
                            expanded={!!expandedCategories[cat.key]}
                            onToggle={() => toggleCategory(cat.key)}
                        >
                            {renderChecksTable(cat.data)}
                        </AccordionRow>
                    );
                })}
            </div>
        </div>
    );
}
