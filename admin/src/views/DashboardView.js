import { useState, useEffect } from '@wordpress/element';
import { Card, CardHeader, CardBody, Button, Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import LoadingState from '../components/LoadingState';
import { StatCard, StatusBadge, EmptyState } from '../components/UiPrimitives';

export default function DashboardView({ onNavigate, activeJob = null }) {
    const [data, setData] = useState(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);

    const appData = window.wbmData || {};
    const restUrl = appData.restUrl || '/wp-json/wp-backup-migrator/v1/';
    const nonce = appData.nonce || '';

    const fetchDashboard = async () => {
        setLoading(true);
        setError(null);
        try {
            const res = await fetch(`${restUrl}dashboard`, {
                headers: { 'X-WP-Nonce': nonce },
            });
            if (!res.ok) {
                throw new Error(`HTTP ${res.status}: ${res.statusText}`);
            }
            const json = await res.json();
            setData(json);
        } catch (err) {
            setError(err.message);
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        fetchDashboard();
    }, []);

    const formatBytes = (bytes) => {
        if (!bytes || bytes === 0) return '0 B';
        const k = 1024;
        const sizes = ['B', 'KB', 'MB', 'GB', 'TB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
    };

    if (loading && !data) {
        return <LoadingState message={__('Loading operational dashboard...', 'wp-backup-migrator')} />;
    }

    if (error && !data) {
        return (
            <Notice status="error" isDismissible={false}>
                <p>{error}</p>
                <Button isSecondary onClick={fetchDashboard}>{__('Retry', 'wp-backup-migrator')}</Button>
            </Notice>
        );
    }

    const readiness = data?.system_readiness || {};
    const storage = data?.storage_usage || {};
    const lastBackup = data?.last_backup;
    const activeJobs = data?.active_jobs || [];
    const recentBackups = data?.recent_backups || [];

    return (
        <div className="wbm-dashboard">
            {/* Active Job Operational Banner */}
            {activeJobs.length > 0 && (
                <Card className="wbm-card" style={{ marginBottom: '16px', borderLeft: '3px solid var(--wbm-primary)' }}>
                    <CardBody>
                        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '16px', flexWrap: 'wrap' }}>
                            <div style={{ minWidth: 0, flex: 1 }}>
                                <div style={{ display: 'flex', alignItems: 'center', gap: '8px', marginBottom: '6px' }}>
                                    <span className="wbm-loader-spinner sm" />
                                    <StatusBadge status={activeJobs[0].status} label={activeJobs[0].stage} />
                                    <strong style={{ fontSize: '14px' }}>{activeJobs[0].name}</strong>
                                    <span className="wbm-tabular" style={{ fontSize: '13px', fontWeight: 700, color: 'var(--wbm-primary)' }}>
                                        {activeJobs[0].progress_percent}%
                                    </span>
                                </div>
                                <div className="wbm-progress-track" style={{ height: '8px' }}>
                                    <div
                                        className="wbm-progress-fill"
                                        style={{
                                            width: `${Math.min(100, Math.max(3, activeJobs[0].progress_percent || 0))}%`,
                                        }}
                                    />
                                </div>
                            </div>
                            <Button isPrimary onClick={() => onNavigate('backups')}>
                                {__('Monitor Active Job', 'wp-backup-migrator')}
                            </Button>
                        </div>
                    </CardBody>
                </Card>
            )}

            {/* Compact KPI Strip */}
            <div className="wbm-kpi-grid">
                <StatCard
                    label={__('Last Backup', 'wp-backup-migrator')}
                    value={lastBackup ? formatBytes(lastBackup.file_size) : __('None', 'wp-backup-migrator')}
                    meta={lastBackup ? `${lastBackup.created_at} (${lastBackup.type})` : __('No backups created yet', 'wp-backup-migrator')}
                    accent={lastBackup ? 'success' : undefined}
                />
                <StatCard
                    label={__('Total Storage', 'wp-backup-migrator')}
                    value={formatBytes(storage.total_bytes)}
                    meta={sprintf(__('%d local package(s)', 'wp-backup-migrator'), storage.package_count || 0)}
                    accent="primary"
                />
                <StatCard
                    label={__('Active Jobs', 'wp-backup-migrator')}
                    value={String(activeJobs.length)}
                    meta={activeJobs.length > 0 ? sprintf(__('Stage: %s', 'wp-backup-migrator'), activeJobs[0].stage) : __('Idle — no running jobs', 'wp-backup-migrator')}
                    accent={activeJobs.length > 0 ? 'warning' : undefined}
                />
                <StatCard
                    label={__('System Health', 'wp-backup-migrator')}
                    value={readiness.can_backup ? __('Ready', 'wp-backup-migrator') : __('Attention', 'wp-backup-migrator')}
                    meta={readiness.can_backup ? __('All prerequisites operational', 'wp-backup-migrator') : __('Check System Status', 'wp-backup-migrator')}
                    accent={readiness.can_backup ? 'success' : 'warning'}
                />
            </div>

            {/* Operational Split: Recent Backups + System Readiness */}
            <div className="wbm-dashboard-split">
                <Card className="wbm-card">
                    <CardHeader style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
                        <strong>{__('Recent Backups', 'wp-backup-migrator')}</strong>
                        <Button isLink onClick={() => onNavigate('backups')}>
                            {__('View All Backups →', 'wp-backup-migrator')}
                        </Button>
                    </CardHeader>
                    <CardBody>
                        {recentBackups.length > 0 ? (
                            <div className="wbm-table-scroll">
                                <table className="wbm-table">
                                    <thead>
                                        <tr>
                                            <th>{__('Package', 'wp-backup-migrator')}</th>
                                            <th>{__('Type', 'wp-backup-migrator')}</th>
                                            <th>{__('Created', 'wp-backup-migrator')}</th>
                                            <th>{__('Size', 'wp-backup-migrator')}</th>
                                            <th>{__('Status', 'wp-backup-migrator')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {recentBackups.map((pkg) => (
                                            <tr key={pkg.package_id}>
                                                <td><strong>{pkg.name}</strong></td>
                                                <td><span className="wbm-tag">{pkg.type}</span></td>
                                                <td className="wbm-tabular" style={{ color: 'var(--wbm-text-muted)' }}>{pkg.created_at}</td>
                                                <td className="wbm-tabular">{formatBytes(pkg.file_size)}</td>
                                                <td>
                                                    <StatusBadge
                                                        status={pkg.is_valid ? 'good' : 'error'}
                                                        label={pkg.is_valid ? __('Verified', 'wp-backup-migrator') : __('Failed', 'wp-backup-migrator')}
                                                    />
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        ) : (
                            <EmptyState
                                title={__('No backups created yet', 'wp-backup-migrator')}
                                description={__('Run a pre-backup scan and create your first backup package.', 'wp-backup-migrator')}
                                actionLabel={__('Create First Backup', 'wp-backup-migrator')}
                                onAction={() => onNavigate('create-backup')}
                                actionDisabled={activeJobs.length > 0 || !!activeJob}
                                actionTitle={(activeJobs.length > 0 || activeJob) ? __('A backup is already in progress. Please wait until it completes.', 'wp-backup-migrator') : undefined}
                                actionNote={(activeJobs.length > 0 || activeJob) ? __('A backup is currently running. Creating a new backup is disabled until the active job finishes.', 'wp-backup-migrator') : undefined}
                            />
                        )}
                    </CardBody>
                </Card>

                <Card className="wbm-card">
                    <CardHeader style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
                        <strong>{__('System Readiness', 'wp-backup-migrator')}</strong>
                        <Button isSmall isSecondary onClick={fetchDashboard} disabled={loading}>
                            {__('Refresh', 'wp-backup-migrator')}
                        </Button>
                    </CardHeader>
                    <CardBody>
                        <div style={{ display: 'flex', flexDirection: 'column', gap: '12px' }}>
                            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
                                <span style={{ fontSize: '13px', color: 'var(--wbm-text-secondary)' }}>
                                    {__('Backup Prerequisites', 'wp-backup-migrator')}
                                </span>
                                <StatusBadge
                                    status={readiness.can_backup ? 'good' : 'warning'}
                                    label={readiness.can_backup ? __('Operational', 'wp-backup-migrator') : __('Warning', 'wp-backup-migrator')}
                                />
                            </div>
                            <p style={{ margin: 0, fontSize: '12px', color: 'var(--wbm-text-muted)', lineHeight: 1.5 }}>
                                {readiness.can_backup
                                    ? __('All foundation requirements and backup capabilities are operational.', 'wp-backup-migrator')
                                    : __('Some backup extensions or storage checks need attention.', 'wp-backup-migrator')}
                            </p>
                            <div style={{ display: 'flex', gap: '8px', flexWrap: 'wrap', paddingTop: '8px', borderTop: '1px solid var(--wbm-border)' }}>
                                <Button isSecondary isSmall onClick={() => onNavigate('diagnostics')}>
                                    {__('Run Diagnostics', 'wp-backup-migrator')}
                                </Button>
                                <Button isTertiary isSmall onClick={() => onNavigate('system-status')}>
                                    {__('System Status', 'wp-backup-migrator')}
                                </Button>
                            </div>
                        </div>
                    </CardBody>
                </Card>
            </div>
        </div>
    );
}
