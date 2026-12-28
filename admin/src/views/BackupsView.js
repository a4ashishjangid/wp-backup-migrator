import { useState, useEffect, useRef } from '@wordpress/element';
import { Card, CardHeader, CardBody, Button, Spinner, Notice, Modal, RadioControl, CheckboxControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { BulkActionBar, PaginationBar } from '../components/TableControls';
import { StatusBadge, ConfirmationDialog, ActionMenu, EmptyState } from '../components/UiPrimitives';

export default function BackupsView({ onNavigate, activeJob = null }) {
    const [packages, setPackages] = useState([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);
    const [selectedPackage, setSelectedPackage] = useState(null);
    const [downloadTarget, setDownloadTarget] = useState(null);
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [deleting, setDeleting] = useState(false);
    const [cancelJobConfirmOpen, setCancelJobConfirmOpen] = useState(false);

    // Restore state
    const [restorePackage, setRestorePackage] = useState(null);
    const [restorePreflight, setRestorePreflight] = useState(null);
    const [preflightLoading, setPreflightLoading] = useState(false);
    const [preflightError, setPreflightError] = useState(null);
    const [restoreMode, setRestoreMode] = useState('full');
    const [restoreConfirmed, setRestoreConfirmed] = useState(false);
    const [isStartingRestore, setIsStartingRestore] = useState(false);
    const [activeRestoreJob, setActiveRestoreJob] = useState(null);

    const appData = window.wbmData || {};
    const restUrl = appData.restUrl || '/wp-json/wp-backup-migrator/v1/';
    const nonce = appData.nonce || '';
    const pollIntervalRef = useRef(null);

    // Active Backup Job state
    const [activeBackupJob, setActiveBackupJob] = useState(null);
    const [recentJobs, setRecentJobs] = useState([]);
    const [cancellingJob, setCancellingJob] = useState(false);
    const [jobNotice, setJobNotice] = useState(null);
    const [showJobDetails, setShowJobDetails] = useState(false);
    const [showRecentJobs, setShowRecentJobs] = useState(false);
    const [logModal, setLogModal] = useState(null);
    const [selectedPackages, setSelectedPackages] = useState([]);
    const [bulkAction, setBulkAction] = useState('');
    const [bulkConfirmOpen, setBulkConfirmOpen] = useState(false);
    const [bulkDeleting, setBulkDeleting] = useState(false);
    const [currentPage, setCurrentPage] = useState(1);
    const perPage = 10;
    const [orphanData, setOrphanData] = useState({ items: [], count: 0, total_bytes: 0 });
    const [cleaningOrphans, setCleaningOrphans] = useState(false);
    const jobPollRef = useRef(null);

    const paginatedPackages = packages.slice((currentPage - 1) * perPage, currentPage * perPage);
    const allOnPageSelected = paginatedPackages.length > 0 && paginatedPackages.every((p) => selectedPackages.includes(p.package_id));

    const toggleSelectAllOnPage = (checked) => {
        const pageIds = paginatedPackages.map((p) => p.package_id);
        if (checked) {
            setSelectedPackages((prev) => Array.from(new Set([...prev, ...pageIds])));
        } else {
            setSelectedPackages((prev) => prev.filter((id) => !pageIds.includes(id)));
        }
    };

    const toggleSelectPackage = (id) => {
        setSelectedPackages((prev) =>
            prev.includes(id) ? prev.filter((item) => item !== id) : [...prev, id]
        );
    };

    const handleBulkDeletePackages = async () => {
        setBulkDeleting(true);
        try {
            const res = await fetch(`${restUrl}packages/bulk-delete`, {
                method: 'POST',
                headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
                body: JSON.stringify({ package_ids: selectedPackages }),
            });
            const data = await res.json();
            if (!res.ok) {
                throw new Error(data.message || `HTTP ${res.status}`);
            }
            setBulkConfirmOpen(false);
            setSelectedPackages([]);
            setBulkAction('');
            setJobNotice({
                type: data.failed_count > 0 ? 'warning' : 'success',
                message: sprintf(
                    __('Deleted %d backup package(s).%s', 'wp-backup-migrator'),
                    data.deleted_count || 0,
                    data.failed_count > 0 ? sprintf(__(' (%d could not be deleted)', 'wp-backup-migrator'), data.failed_count) : ''
                ),
            });
            setCurrentPage(1);
            await fetchPackages();
        } catch (err) {
            setJobNotice({ type: 'error', message: err.message });
        } finally {
            setBulkDeleting(false);
        }
    };

    const openLogModal = async (type, id, title) => {
        setLogModal({ type, id, title, loading: true, content: '', error: null });
        try {
            const res = await fetch(`${restUrl}logs/files/${encodeURIComponent(type)}/${encodeURIComponent(id)}`, {
                headers: { 'X-WP-Nonce': nonce },
            });
            const data = await res.json();
            if (!res.ok) {
                throw new Error(data.message || `HTTP ${res.status}`);
            }
            setLogModal({ type, id, title, loading: false, content: data.content || '', error: null });
        } catch (err) {
            setLogModal({ type, id, title, loading: false, content: '', error: err.message });
        }
    };

    const handleCleanupOrphans = async (keys = []) => {
        setCleaningOrphans(true);
        try {
            const res = await fetch(`${restUrl}system/orphans/cleanup`, {
                method: 'POST',
                headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
                body: JSON.stringify({ keys }),
            });
            const data = await res.json();
            if (!res.ok) {
                throw new Error(data.error || data.message || `HTTP ${res.status}`);
            }
            if (data.remaining) {
                setOrphanData(data.remaining);
            }
            setJobNotice({
                status: (data.failed && data.failed.length > 0) ? 'warning' : 'success',
                message: sprintf(
                    __('Deleted %d orphan/migration item(s) (%s freed).', 'wp-backup-migrator'),
                    (data.deleted || []).length,
                    formatBytes(data.freed_bytes || 0)
                ),
            });
        } catch (err) {
            setJobNotice({ status: 'error', message: err.message });
        } finally {
            setCleaningOrphans(false);
        }
    };

    const fetchPackages = async () => {
        setLoading(true);
        setError(null);
        try {
            const [pkgRes, jobsRes, activeJobsRes, orphanRes] = await Promise.all([
                fetch(`${restUrl}packages`, { headers: { 'X-WP-Nonce': nonce }, cache: 'no-store' }),
                fetch(`${restUrl}jobs?limit=15`, { headers: { 'X-WP-Nonce': nonce }, cache: 'no-store' }),
                fetch(`${restUrl}jobs?active=1`, { headers: { 'X-WP-Nonce': nonce }, cache: 'no-store' }).catch(() => null),
                fetch(`${restUrl}system/orphans`, { headers: { 'X-WP-Nonce': nonce }, cache: 'no-store' }).catch(() => null),
            ]);
            if (orphanRes && orphanRes.ok) {
                const oData = await orphanRes.json();
                setOrphanData(oData || { items: [], count: 0, total_bytes: 0 });
            }

            if (!pkgRes.ok) {
                throw new Error(`HTTP ${pkgRes.status}: ${pkgRes.statusText}`);
            }
            const data = await pkgRes.json();
            setPackages(data.packages || []);

            let active = null;
            if (activeJobsRes && activeJobsRes.ok) {
                const aData = await activeJobsRes.json();
                const activeList = aData.jobs || [];
                active = activeList[0] || null;
            }

            if (jobsRes.ok) {
                const jData = await jobsRes.json();
                const allJobs = jData.jobs || [];
                setRecentJobs(allJobs);
                if (!active) {
                    active = allJobs.find(j => ['queued', 'preflight', 'in_progress', 'cancel_requested'].includes(j.status)) || null;
                }
            }

            setActiveBackupJob(active);
        } catch (err) {
            setError(err.message);
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        fetchPackages();
    }, []);

    // Polling effect for active background backup job
    useEffect(() => {
        if (!activeBackupJob || ['completed', 'failed', 'cancelled'].includes(activeBackupJob.status)) {
            if (jobPollRef.current) {
                clearInterval(jobPollRef.current);
                jobPollRef.current = null;
            }

            const pollForNewActiveJob = async () => {
                try {
                    const res = await fetch(`${restUrl}jobs?active=1`, {
                        headers: { 'X-WP-Nonce': nonce },
                        cache: 'no-store',
                    });
                    if (res.ok) {
                        const data = await res.json();
                        const active = (data.jobs || [])[0] || null;
                        if (active) {
                            setActiveBackupJob(active);
                        }
                    }
                } catch (e) {
                    // Ignore transient network errors
                }
            };

            jobPollRef.current = setInterval(pollForNewActiveJob, 5000);
            return () => {
                if (jobPollRef.current) {
                    clearInterval(jobPollRef.current);
                    jobPollRef.current = null;
                }
            };
        }

        const pollJobStatus = async () => {
            try {
                const res = await fetch(`${restUrl}jobs/${activeBackupJob.job_id}`, {
                    headers: { 'X-WP-Nonce': nonce },
                    cache: 'no-store',
                });
                if (res.ok) {
                    const updated = await res.json();
                    setActiveBackupJob(updated);

                    if (updated.status === 'completed') {
                        setJobNotice({
                            status: 'success',
                            message: sprintf(__('Backup "%s" completed successfully!', 'wp-backup-migrator'), updated.name),
                        });
                        // Automatically reload packages to show the new package immediately
                        const pRes = await fetch(`${restUrl}packages`, { headers: { 'X-WP-Nonce': nonce }, cache: 'no-store' });
                        if (pRes.ok) {
                            const pData = await pRes.json();
                            setPackages(pData.packages || []);
                        }
                    } else if (updated.status === 'failed') {
                        setJobNotice({
                            status: 'error',
                            message: sprintf(__('Backup "%s" failed: %s', 'wp-backup-migrator'), updated.name, updated.error_message || __('Unknown error occurred.', 'wp-backup-migrator')),
                        });
                    } else if (updated.status === 'cancelled') {
                        setJobNotice({
                            status: 'warning',
                            message: sprintf(__('Backup "%s" was cancelled.', 'wp-backup-migrator'), updated.name),
                        });
                    }
                }
            } catch (e) {
                // Ignore transient network errors
            }
        };

        jobPollRef.current = setInterval(pollJobStatus, 2000);

        return () => {
            if (jobPollRef.current) {
                clearInterval(jobPollRef.current);
                jobPollRef.current = null;
            }
        };
    }, [activeBackupJob?.job_id, activeBackupJob?.status]);

    const handleCancelBackup = async () => {
        if (!activeBackupJob) return;
        setCancelJobConfirmOpen(false);
        setCancellingJob(true);
        try {
            const res = await fetch(`${restUrl}jobs/${activeBackupJob.job_id}/cancel`, {
                method: 'POST',
                headers: { 'X-WP-Nonce': nonce },
            });
            if (res.ok) {
                const updated = await res.json();
                setActiveBackupJob(updated);
                if (updated.status === 'cancelled') {
                    setJobNotice({
                        status: 'warning',
                        message: sprintf(__('Backup "%s" was cancelled.', 'wp-backup-migrator'), updated.name),
                    });
                }
            }
        } catch (err) {
            setJobNotice({ status: 'error', message: err.message });
        } finally {
            setCancellingJob(false);
        }
    };

    // Polling effect for active restore job
    useEffect(() => {
        if (!activeRestoreJob || activeRestoreJob.status === 'completed' || activeRestoreJob.status === 'failed' || activeRestoreJob.status === 'cancelled') {
            if (pollIntervalRef.current) {
                clearInterval(pollIntervalRef.current);
                pollIntervalRef.current = null;
            }
            return;
        }

        let isPolling = false;
        const pollRestoreTick = async () => {
            if (isPolling) return;
            isPolling = true;
            try {
                const res = await fetch(`${restUrl}jobs/${activeRestoreJob.job_id}/tick`, {
                    method: 'POST',
                    headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
                });
                if (res.ok) {
                    const updated = await res.json();
                    setActiveRestoreJob(updated);
                }
            } catch (e) {
                // Ignore transient network errors during poll
            } finally {
                isPolling = false;
            }
        };

        pollIntervalRef.current = setInterval(pollRestoreTick, 1500);

        return () => {
            if (pollIntervalRef.current) {
                clearInterval(pollIntervalRef.current);
                pollIntervalRef.current = null;
            }
        };
    }, [activeRestoreJob]);

    const openRestoreModal = async (pkg) => {
        setRestorePackage(pkg);
        setRestorePreflight(null);
        setPreflightError(null);
        setRestoreConfirmed(false);
        setActiveRestoreJob(null);
        setPreflightLoading(true);

        try {
            const res = await fetch(`${restUrl}restore/preflight`, {
                method: 'POST',
                headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
                body: JSON.stringify({ package_id: pkg.package_id, mode: pkg.type || 'full' }),
            });
            const data = await res.json();
            if (!res.ok || !data.valid) {
                const errMsg = (data.errors && data.errors.join('; ')) || data.message || `HTTP ${res.status}`;
                setPreflightError(errMsg);
            } else {
                setRestorePreflight(data);
                // Set default mode based on package capabilities
                if (data.summary?.has_files && data.summary?.has_database) {
                    setRestoreMode('full');
                } else if (data.summary?.has_database) {
                    setRestoreMode('database');
                } else {
                    setRestoreMode('files');
                }
            }
        } catch (err) {
            setPreflightError(err.message);
        } finally {
            setPreflightLoading(false);
        }
    };

    const handleStartRestore = async () => {
        if (!restorePackage || !restoreConfirmed) return;
        setIsStartingRestore(true);
        try {
            const res = await fetch(`${restUrl}restore/start`, {
                method: 'POST',
                headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    package_id: restorePackage.package_id,
                    mode: restoreMode,
                    confirmed: true,
                }),
            });
            const data = await res.json();
            if (!res.ok) {
                const errMsg = (data.errors && data.errors.join('; ')) || data.error || data.message || `HTTP ${res.status}`;
                throw new Error(errMsg);
            }
            if (data.monitor_url) {
                window.location.href = data.monitor_url;
                return;
            }
            setActiveRestoreJob(data);
        } catch (err) {
            setPreflightError(err.message);
        } finally {
            setIsStartingRestore(false);
        }
    };

    const closeRestoreModal = () => {
        if (pollIntervalRef.current) {
            clearInterval(pollIntervalRef.current);
            pollIntervalRef.current = null;
        }
        setRestorePackage(null);
        setRestorePreflight(null);
        setActiveRestoreJob(null);
    };

    const handleDelete = async () => {
        if (!deleteTarget) return;
        setDeleting(true);
        try {
            const res = await fetch(`${restUrl}packages/${deleteTarget.package_id}`, {
                method: 'DELETE',
                headers: { 'X-WP-Nonce': nonce },
            });
            if (!res.ok) {
                const errData = await res.json().catch(() => ({}));
                throw new Error(errData.message || `HTTP ${res.status}`);
            }
            setDeleteTarget(null);
            fetchPackages();
        } catch (err) {
            setError(err.message);
            setDeleteTarget(null);
        } finally {
            setDeleting(false);
        }
    };

    const formatBytes = (bytes) => {
        if (!bytes || bytes === 0) return '0 B';
        const k = 1024;
        const sizes = ['B', 'KB', 'MB', 'GB', 'TB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
    };

    const triggerFileDownload = (url) => {
        const link = document.createElement('a');
        link.href = url;
        link.setAttribute('download', '');
        link.style.display = 'none';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
    };

    const handleDownloadChoice = (pkg, mode) => {
        if (!pkg) return;
        const encodedNonce = encodeURIComponent(nonce || '');
        const zipUrl = `${restUrl}packages/${pkg.package_id}/download?_wpnonce=${encodedNonce}`;
        const installerUrl = `${restUrl}packages/${pkg.package_id}/installer?_wpnonce=${encodedNonce}`;

        if (mode === 'installer') {
            triggerFileDownload(installerUrl);
        } else if (mode === 'zip') {
            triggerFileDownload(zipUrl);
        } else if (mode === 'both') {
            triggerFileDownload(installerUrl);
            setTimeout(() => {
                triggerFileDownload(zipUrl);
            }, 400);
        }
        setDownloadTarget(null);
    };

    return (
        <div className="wbm-backups-view">
            {error && (
                <div style={{ marginBottom: '16px' }}>
                    <Notice status="error" onRemove={() => setError(null)}>
                        <p>{error}</p>
                    </Notice>
                </div>
            )}

            {jobNotice && (
                <div style={{ marginBottom: '16px' }}>
                    <Notice status={jobNotice.status || jobNotice.type || 'info'} onRemove={() => setJobNotice(null)}>
                        <p>{jobNotice.message}</p>
                    </Notice>
                </div>
            )}

            {/* Leftover / Orphan Migration Files Cleanup Card */}
            {orphanData && orphanData.count > 0 && (
                <Card id="wbm-orphan-cleanup" className="wbm-card" style={{ marginBottom: '16px', borderLeft: '3px solid var(--wbm-warning, #dba617)' }}>
                    <CardHeader style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '12px', flexWrap: 'wrap' }}>
                        <div>
                            <strong>{__('Leftover Backup & Orphan Files Detected', 'wp-backup-migrator')}</strong>
                            <span style={{ marginLeft: '10px', fontSize: '12px', color: 'var(--wbm-text-muted)' }}>
                                {sprintf(__('%d item(s) occupying %s', 'wp-backup-migrator'), orphanData.count, formatBytes(orphanData.total_bytes || 0))}
                            </span>
                        </div>
                        <Button
                            isDestructive
                            isSmall
                            disabled={cleaningOrphans}
                            isBusy={cleaningOrphans}
                            onClick={() => handleCleanupOrphans([])}
                        >
                            {cleaningOrphans
                                ? __('Deleting...', 'wp-backup-migrator')
                                : __('Delete All Orphan Files', 'wp-backup-migrator')}
                        </Button>
                    </CardHeader>
                    <CardBody>
                        <p style={{ marginTop: 0, fontSize: '13px', color: 'var(--wbm-text-muted)' }}>
                            {__('These installer, backup archive, or temporary staging files were left on the server (for example, if post-restore cleanup was skipped) and are occupying disk space.', 'wp-backup-migrator')}
                        </p>
                        <table className="wbm-table" style={{ width: '100%' }}>
                            <thead>
                                <tr>
                                    <th>{__('File / Directory', 'wp-backup-migrator')}</th>
                                    <th>{__('Location', 'wp-backup-migrator')}</th>
                                    <th>{__('Size', 'wp-backup-migrator')}</th>
                                    <th style={{ textAlign: 'right' }}>{__('Action', 'wp-backup-migrator')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {(orphanData.items || []).map((item) => (
                                    <tr key={item.rel_key}>
                                        <td style={{ fontFamily: 'monospace', fontSize: '12px' }}>{item.name}</td>
                                        <td>{item.location}</td>
                                        <td>{formatBytes(item.size || 0)}</td>
                                        <td style={{ textAlign: 'right' }}>
                                            <Button
                                                isLink
                                                isDestructive
                                                disabled={cleaningOrphans}
                                                onClick={() => handleCleanupOrphans([item.rel_key])}
                                            >
                                                {__('Delete', 'wp-backup-migrator')}
                                            </Button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </CardBody>
                </Card>
            )}

            {/* Active Background Backup Job Card */}
            {activeBackupJob && ['queued', 'preflight', 'in_progress', 'cancel_requested'].includes(activeBackupJob.status) && (
                <Card className="wbm-card" style={{ marginBottom: '16px', borderLeft: '3px solid var(--wbm-primary)' }}>
                    <CardHeader style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '12px', flexWrap: 'wrap' }}>
                        <div style={{ display: 'flex', alignItems: 'center', gap: '10px' }}>
                            <Spinner />
                            <strong>{__('Active Background Job:', 'wp-backup-migrator')} {activeBackupJob.name}</strong>
                            <StatusBadge status={activeBackupJob.status === 'cancel_requested' ? 'warning' : 'running'} label={activeBackupJob.status} />
                        </div>
                        <div style={{ display: 'flex', gap: '8px' }}>
                            <Button
                                isSmall
                                isSecondary
                                onClick={() => setShowJobDetails(!showJobDetails)}
                            >
                                {showJobDetails ? __('Hide Details', 'wp-backup-migrator') : __('View Details', 'wp-backup-migrator')}
                            </Button>
                            <Button
                                isSmall
                                isDestructive
                                onClick={() => setCancelJobConfirmOpen(true)}
                                disabled={cancellingJob || activeBackupJob.status === 'cancel_requested'}
                            >
                                {activeBackupJob.status === 'cancel_requested' ? __('Cancelling...', 'wp-backup-migrator') : __('Cancel Backup', 'wp-backup-migrator')}
                            </Button>
                        </div>
                    </CardHeader>
                    <CardBody>
                        <div style={{ marginBottom: '12px' }}>
                            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '6px', fontSize: '13px' }}>
                                <span style={{ display: 'inline-flex', alignItems: 'center', gap: '8px' }}>
                                    <span className="wbm-loader-spinner sm" />
                                    <strong>{__('Current Stage:', 'wp-backup-migrator')}</strong> {activeBackupJob.stage || 'initializing'}
                                </span>
                                <span><strong>{activeBackupJob.progress_percent || 0}%</strong></span>
                            </div>
                            <div className="wbm-progress-track">
                                <div
                                    className="wbm-progress-fill"
                                    style={{
                                        width: `${Math.min(100, Math.max(3, activeBackupJob.progress_percent || 0))}%`,
                                    }}
                                />
                            </div>
                        </div>

                        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: '12px', fontSize: '12px', color: 'var(--wbm-text-secondary)' }}>
                            <div><strong>{__('Job ID:', 'wp-backup-migrator')}</strong> <code style={{ fontSize: '11px' }}>{activeBackupJob.job_id}</code></div>
                            <div><strong>{__('Created:', 'wp-backup-migrator')}</strong> {activeBackupJob.created_at}</div>
                            <div><strong>{__('Files Processed:', 'wp-backup-migrator')}</strong> {activeBackupJob.progress_counters?.files_processed ?? activeBackupJob.files_processed ?? 0} / {activeBackupJob.progress_counters?.files_total ?? activeBackupJob.files_total ?? 0}</div>
                            <div><strong>{__('Bytes Processed:', 'wp-backup-migrator')}</strong> {formatBytes(activeBackupJob.progress_counters?.bytes_processed ?? activeBackupJob.bytes_processed ?? 0)}</div>
                        </div>

                        {showJobDetails && (
                            <div style={{ marginTop: '16px', padding: '12px', background: 'var(--wbm-surface-subtle)', borderRadius: '4px', border: '1px solid var(--wbm-border)' }}>
                                <h4 style={{ margin: '0 0 8px', fontSize: '13px' }}>{__('Job Details & Diagnostics', 'wp-backup-migrator')}</h4>
                                <pre style={{ margin: 0, fontSize: '11px', overflowX: 'auto', maxHeight: '160px', background: 'var(--wbm-surface)', padding: '8px' }}>
                                    {JSON.stringify(activeBackupJob, null, 2)}
                                </pre>
                            </div>
                        )}

                        <div style={{ marginTop: '12px', padding: '8px 12px', background: 'var(--wbm-info-bg)', borderLeft: '3px solid var(--wbm-info)', fontSize: '12px', color: 'var(--wbm-text)' }}>
                            {__('ℹ️ Server-Side Background Execution: This backup is running autonomously on the server via WP-Cron. You can safely close this browser tab, navigate away, or log out; execution will continue unaffected.', 'wp-backup-migrator')}
                        </div>
                    </CardBody>
                </Card>
            )}

            <Card className="wbm-card" style={{ marginTop: '16px' }}>
                <CardHeader style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '12px' }}>
                    <strong>{sprintf(__('All Backups (%d)', 'wp-backup-migrator'), packages.length)}</strong>
                    <div style={{ display: 'flex', gap: '8px' }}>
                        <Button isSecondary isSmall onClick={fetchPackages} disabled={loading}>
                            {__('Refresh', 'wp-backup-migrator')}
                        </Button>
                    </div>
                </CardHeader>
                <CardBody>
                    {loading ? (
                        <div style={{ textAlign: 'center', padding: '24px' }}>
                            <Spinner />
                            <p>{__('Loading backup history...', 'wp-backup-migrator')}</p>
                        </div>
                    ) : packages.length > 0 ? (
                        <>
                        <BulkActionBar
                            selectedCount={selectedPackages.length}
                            bulkAction={bulkAction}
                            onBulkActionChange={setBulkAction}
                            onApply={() => { if (bulkAction === 'delete' && selectedPackages.length > 0) setBulkConfirmOpen(true); }}
                            applying={bulkDeleting}
                        />
                        <div className="wbm-table-scroll">
                        <table className="wbm-table">
                            <thead>
                                <tr>
                                    <th style={{ width: '36px' }}>
                                        <input
                                            type="checkbox"
                                            checked={allOnPageSelected}
                                            onChange={(e) => toggleSelectAllOnPage(e.target.checked)}
                                            aria-label={__('Select all backups on this page', 'wp-backup-migrator')}
                                        />
                                    </th>
                                    <th>{__('Backup Name', 'wp-backup-migrator')}</th>
                                    <th>{__('Type', 'wp-backup-migrator')}</th>
                                    <th>{__('Date', 'wp-backup-migrator')}</th>
                                    <th>{__('Size', 'wp-backup-migrator')}</th>
                                    <th>{__('Validation', 'wp-backup-migrator')}</th>
                                    <th style={{ textAlign: 'right' }}>{__('Actions', 'wp-backup-migrator')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {paginatedPackages.map((pkg) => {
                                    const menuItems = [
                                        {
                                            label: __('Download Installer (.php)', 'wp-backup-migrator'),
                                            href: `${restUrl}packages/${pkg.package_id}/installer?_wpnonce=${encodeURIComponent(nonce || '')}`,
                                            target: '_blank',
                                            disabled: !pkg.file_exists,
                                        },
                                        {
                                            label: __('Package Details', 'wp-backup-migrator'),
                                            onClick: () => setSelectedPackage(pkg),
                                        },
                                    ];
                                    if (pkg.has_log && pkg.job_id) {
                                        menuItems.push({
                                            label: __('View Execution Log', 'wp-backup-migrator'),
                                            onClick: () => openLogModal('backup', pkg.job_id, pkg.name),
                                        });
                                    }
                                    menuItems.push({ divider: true });
                                    menuItems.push({
                                        label: __('Delete Package', 'wp-backup-migrator'),
                                        onClick: () => setDeleteTarget(pkg),
                                        destructive: true,
                                    });

                                    return (
                                    <tr key={pkg.package_id}>
                                        <td>
                                            <input
                                                type="checkbox"
                                                checked={selectedPackages.includes(pkg.package_id)}
                                                onChange={() => toggleSelectPackage(pkg.package_id)}
                                                aria-label={sprintf(__('Select %s', 'wp-backup-migrator'), pkg.name)}
                                            />
                                        </td>
                                        <td style={{ maxWidth: '280px' }}>
                                            <strong>{pkg.name}</strong>
                                            <div className="wbm-mono" style={{ fontSize: '11px', color: 'var(--wbm-text-muted)', overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }} title={pkg.file_name}>
                                                {pkg.file_name}
                                            </div>
                                        </td>
                                        <td style={{ whiteSpace: 'nowrap' }}>
                                            <span className="wbm-tag">{pkg.type}</span>
                                        </td>
                                        <td style={{ whiteSpace: 'nowrap' }}>{pkg.created_at}</td>
                                        <td style={{ whiteSpace: 'nowrap' }}>{formatBytes(pkg.file_size)}</td>
                                        <td style={{ whiteSpace: 'nowrap' }}>
                                            {pkg.is_valid ? (
                                                <StatusBadge status="verified" label={__('Verified', 'wp-backup-migrator')} />
                                            ) : (
                                                <StatusBadge status="error" label={__('Corrupted', 'wp-backup-migrator')} />
                                            )}
                                        </td>
                                        <td style={{ textAlign: 'right', whiteSpace: 'nowrap' }}>
                                            <div style={{ display: 'inline-flex', alignItems: 'center', gap: '6px' }}>
                                                <Button
                                                    isSmall
                                                    isPrimary
                                                    onClick={() => openRestoreModal(pkg)}
                                                    disabled={!pkg.file_exists || !pkg.is_valid}
                                                >
                                                    {__('Restore', 'wp-backup-migrator')}
                                                </Button>
                                                <Button
                                                    isSmall
                                                    isSecondary
                                                    onClick={() => setDownloadTarget(pkg)}
                                                    disabled={!pkg.file_exists}
                                                >
                                                    {__('Download', 'wp-backup-migrator')}
                                                </Button>
                                                <ActionMenu items={menuItems} />
                                            </div>
                                        </td>
                                    </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                        </div>
                        <PaginationBar
                            currentPage={currentPage}
                            totalItems={packages.length}
                            perPage={perPage}
                            onPageChange={setCurrentPage}
                        />
                        </>
                    ) : (
                        <EmptyState
                            title={__('No backup packages found', 'wp-backup-migrator')}
                            description={__('Create your first WordPress backup package to store files and database snapshots safely.', 'wp-backup-migrator')}
                            actionLabel={__('Create First Backup', 'wp-backup-migrator')}
                            onAction={() => onNavigate('create-backup')}
                            actionDisabled={!!(activeBackupJob && ['queued', 'preflight', 'in_progress', 'cancel_requested'].includes(activeBackupJob.status)) || !!activeJob}
                            actionTitle={(activeBackupJob && ['queued', 'preflight', 'in_progress', 'cancel_requested'].includes(activeBackupJob.status)) || activeJob ? __('A backup is already in progress. Please wait until it completes.', 'wp-backup-migrator') : undefined}
                            actionNote={(activeBackupJob && ['queued', 'preflight', 'in_progress', 'cancel_requested'].includes(activeBackupJob.status)) || activeJob ? __('A backup is currently running. Creating a new backup is disabled until the active job finishes.', 'wp-backup-migrator') : undefined}
                        />
                    )}
                </CardBody>
            </Card>

            {/* Recent Background Jobs Card */}
            {recentJobs.length > 0 && (
                <Card className="wbm-card" style={{ marginTop: '16px' }}>
                    <CardHeader style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
                        <strong>{sprintf(__('Recent Background Jobs (%d)', 'wp-backup-migrator'), recentJobs.length)}</strong>
                        <Button isLink onClick={() => setShowRecentJobs(!showRecentJobs)}>
                            {showRecentJobs ? __('Hide Jobs List', 'wp-backup-migrator') : __('Show Jobs List', 'wp-backup-migrator')}
                        </Button>
                    </CardHeader>
                    {showRecentJobs && (
                        <CardBody>
                            <table className="wbm-table" style={{ width: '100%', borderCollapse: 'collapse', textAlign: 'left', fontSize: '13px' }}>
                                <thead>
                                    <tr style={{ borderBottom: '1px solid var(--wbm-border)' }}>
                                        <th style={{ padding: '8px' }}>{__('Job Name', 'wp-backup-migrator')}</th>
                                        <th style={{ padding: '8px' }}>{__('Type', 'wp-backup-migrator')}</th>
                                        <th style={{ padding: '8px' }}>{__('Status', 'wp-backup-migrator')}</th>
                                        <th style={{ padding: '8px' }}>{__('Stage', 'wp-backup-migrator')}</th>
                                        <th style={{ padding: '8px' }}>{__('Created', 'wp-backup-migrator')}</th>
                                        <th style={{ padding: '8px' }}>{__('Progress', 'wp-backup-migrator')}</th>
                                        <th style={{ padding: '8px', textAlign: 'right' }}>{__('Log', 'wp-backup-migrator')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {recentJobs.map((j) => (
                                        <tr key={j.job_id} style={{ borderBottom: '1px solid var(--wbm-border)' }}>
                                            <td style={{ padding: '8px' }}>
                                                <strong>{j.name}</strong>
                                                <div style={{ fontSize: '10px', color: 'var(--wbm-text-muted)', fontFamily: 'monospace' }}>{j.job_id}</div>
                                                {j.error_message && (
                                                    <div style={{ color: 'var(--wbm-danger)', fontSize: '11px', marginTop: '2px' }}>
                                                        {j.error_message}
                                                    </div>
                                                )}
                                            </td>
                                            <td style={{ padding: '8px' }}><span className="wbm-tag">{j.type}</span></td>
                                            <td style={{ padding: '8px' }}>
                                                <span className={`wbm-tag wbm-tag-${j.status}`}>{j.status}</span>
                                            </td>
                                            <td style={{ padding: '8px' }}>{j.stage}</td>
                                            <td style={{ padding: '8px' }}>{j.created_at}</td>
                                            <td style={{ padding: '8px' }}>{j.progress_percent}%</td>
                                            <td style={{ padding: '8px', textAlign: 'right', whiteSpace: 'nowrap' }}>
                                                {j.has_log ? (
                                                    <div style={{ display: 'inline-flex', gap: '4px' }}>
                                                        <Button
                                                            isSmall
                                                            isSecondary
                                                            onClick={() => openLogModal(j.type === 'restore' ? 'restore' : 'backup', j.job_id, j.name)}
                                                        >
                                                            {__('View Log', 'wp-backup-migrator')}
                                                        </Button>
                                                        <Button
                                                            isSmall
                                                            isTertiary
                                                            href={`${restUrl}logs/files/${j.type === 'restore' ? 'restore' : 'backup'}/${encodeURIComponent(j.job_id)}/download?_wpnonce=${encodeURIComponent(nonce || '')}`}
                                                            target="_blank"
                                                        >
                                                            {__('.log', 'wp-backup-migrator')}
                                                        </Button>
                                                    </div>
                                                ) : '—'}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </CardBody>
                    )}
                </Card>
            )}

            {/* Restore Modal */}
            {restorePackage && (
                <Modal
                    title={sprintf(__('Restore Backup: %s', 'wp-backup-migrator'), restorePackage.name)}
                    onRequestClose={activeRestoreJob && activeRestoreJob.status === 'in_progress' ? undefined : closeRestoreModal}
                    className="wbm-restore-modal"
                    style={{ maxWidth: '640px' }}
                >
                    {activeRestoreJob ? (
                        /* Live Restore Progress View */
                        <div>
                            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '16px' }}>
                                <div>
                                    <span style={{ fontSize: '11px', textTransform: 'uppercase', color: 'var(--wbm-text-muted)', fontWeight: 600 }}>
                                        {__('Restore Stage', 'wp-backup-migrator')}
                                    </span>
                                    <h3 style={{ margin: '2px 0 0', textTransform: 'uppercase', color: 'var(--wbm-primary)', display: 'flex', alignItems: 'center', gap: '8px' }}>
                                        {!['completed', 'failed', 'cancelled'].includes(activeRestoreJob.status) && (
                                            <span className="wbm-loader-spinner" />
                                        )}
                                        <span>{activeRestoreJob.stage}</span>
                                    </h3>
                                </div>
                                <div style={{ textAlign: 'right' }}>
                                    <span style={{ fontSize: '24px', fontWeight: 700, color: 'var(--wbm-primary)' }}>
                                        {activeRestoreJob.progress_percent}%
                                    </span>
                                </div>
                            </div>

                            {/* Progress Bar */}
                            <div className="wbm-progress-track" style={{ height: '14px', marginBottom: '16px' }}>
                                <div
                                    className={`wbm-progress-fill ${activeRestoreJob.status === 'failed' ? 'is-fail' : (activeRestoreJob.status === 'completed' ? 'is-done' : '')}`}
                                    style={{
                                        width: `${activeRestoreJob.progress_percent}%`,
                                    }}
                                />
                            </div>

                            {/* Metrics Grid */}
                            <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '12px', marginBottom: '20px' }}>
                                <div style={{ padding: '10px', background: 'var(--wbm-surface-subtle)', borderRadius: '4px' }}>
                                    <span style={{ fontSize: '12px', color: 'var(--wbm-text-muted)' }}>{__('Database Restored', 'wp-backup-migrator')}</span>
                                    <h4 style={{ margin: '4px 0 0' }}>
                                        {activeRestoreJob.progress_counters?.statements_executed || 0} {__('statements', 'wp-backup-migrator')}
                                    </h4>
                                </div>
                                <div style={{ padding: '10px', background: 'var(--wbm-surface-subtle)', borderRadius: '4px' }}>
                                    <span style={{ fontSize: '12px', color: 'var(--wbm-text-muted)' }}>{__('Files Restored', 'wp-backup-migrator')}</span>
                                    <h4 style={{ margin: '4px 0 0' }}>
                                        {activeRestoreJob.progress_counters?.files_extracted || 0} {__('files', 'wp-backup-migrator')}
                                    </h4>
                                </div>
                            </div>

                            {activeRestoreJob.status === 'completed' && (
                                <Notice status="success" isDismissible={false} style={{ marginBottom: '16px' }}>
                                    <p><strong>{__('Restore completed successfully!', 'wp-backup-migrator')}</strong></p>
                                    <p>{__('Your WordPress installation has been restored to the selected backup state.', 'wp-backup-migrator')}</p>
                                </Notice>
                            )}

                            {activeRestoreJob.status === 'failed' && (
                                <Notice status="error" isDismissible={false} style={{ marginBottom: '16px' }}>
                                    <p><strong>{__('Restore failed.', 'wp-backup-migrator')}</strong></p>
                                    <p>{activeRestoreJob.error_message}</p>
                                    {activeRestoreJob.stage === 'database' && (
                                        <p style={{ fontSize: '12px', marginTop: '6px' }}>
                                            <em>{__('Note: Database was partially restored. MySQL DDL statements (such as DROP and CREATE TABLE) trigger implicit commits and cannot be automatically rolled back.', 'wp-backup-migrator')}</em>
                                        </p>
                                    )}
                                </Notice>
                            )}

                            <div style={{ display: 'flex', justifyContent: 'flex-end', gap: '8px', marginTop: '16px' }}>
                                {activeRestoreJob.status === 'completed' ? (
                                    <Button isPrimary onClick={() => window.location.reload()}>
                                        {__('Reload Site', 'wp-backup-migrator')}
                                    </Button>
                                ) : activeRestoreJob.status === 'failed' ? (
                                    <Button isSecondary onClick={closeRestoreModal}>
                                        {__('Close', 'wp-backup-migrator')}
                                    </Button>
                                ) : (
                                    <span style={{ fontSize: '12px', color: 'var(--wbm-text-muted)', alignSelf: 'center' }}>
                                        <Spinner /> {
                                            activeRestoreJob.stage === 'queued' || activeRestoreJob.stage === 'preflight'
                                                ? __('Validating package & preparing restore...', 'wp-backup-migrator')
                                                : activeRestoreJob.stage === 'database_import'
                                                ? __('Importing database...', 'wp-backup-migrator')
                                                : activeRestoreJob.stage === 'file_extraction'
                                                ? __('Extracting files to staging...', 'wp-backup-migrator')
                                                : activeRestoreJob.stage === 'file_sync'
                                                ? __('Synchronizing files to destination...', 'wp-backup-migrator')
                                                : activeRestoreJob.stage === 'post_checks'
                                                ? __('Cleaning up temporary staging files...', 'wp-backup-migrator')
                                                : __('Restoring site in progress...', 'wp-backup-migrator')
                                        }
                                    </span>
                                )}
                            </div>
                        </div>
                    ) : preflightLoading ? (
                        <div style={{ textAlign: 'center', padding: '32px' }}>
                            <Spinner />
                            <p>{__('Performing preflight integrity checks on archive...', 'wp-backup-migrator')}</p>
                        </div>
                    ) : preflightError ? (
                        <div>
                            <Notice status="error" isDismissible={false}>
                                <p><strong>{__('Preflight Check Failed', 'wp-backup-migrator')}</strong></p>
                                <p>{preflightError}</p>
                            </Notice>
                            <div style={{ display: 'flex', justifyContent: 'flex-end', marginTop: '16px' }}>
                                <Button isSecondary onClick={closeRestoreModal}>
                                    {__('Cancel', 'wp-backup-migrator')}
                                </Button>
                            </div>
                        </div>
                    ) : restorePreflight ? (
                        /* Preflight Configuration & Confirmation View */
                        <div>
                            <p style={{ marginTop: 0 }}>
                                {__('Select the restore mode and confirm to overwrite existing website data with this backup.', 'wp-backup-migrator')}
                            </p>

                            <table className="wbm-table" style={{ width: '100%', marginBottom: '16px' }}>
                                <tbody>
                                    <tr>
                                        <td style={{ width: '140px', fontWeight: 600 }}>{__('Package', 'wp-backup-migrator')}</td>
                                        <td>{restorePackage.name} ({formatBytes(restorePackage.file_size)})</td>
                                    </tr>
                                    <tr>
                                        <td style={{ fontWeight: 600 }}>{__('Components', 'wp-backup-migrator')}</td>
                                        <td>
                                            {restorePreflight.summary?.has_database && (
                                                <span className="wbm-tag" style={{ marginRight: '6px' }}>
                                                    {sprintf(__('Database (%d tables)', 'wp-backup-migrator'), restorePreflight.summary?.tables_count || 0)}
                                                </span>
                                            )}
                                            {restorePreflight.summary?.has_files && (
                                                <span className="wbm-tag">
                                                    {sprintf(__('Files (%d files, %s)', 'wp-backup-migrator'), restorePreflight.summary?.files_count || 0, formatBytes(restorePreflight.summary?.uncompressed_bytes || 0))}
                                                </span>
                                            )}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>

                            <div style={{ marginBottom: '16px', padding: '12px', background: 'var(--wbm-surface-subtle)', borderRadius: '4px' }}>
                                <label style={{ display: 'block', fontWeight: 600, marginBottom: '8px' }}>
                                    {__('Restore Mode:', 'wp-backup-migrator')}
                                </label>
                                {(() => {
                                    const hasDb = !!restorePreflight.summary?.has_database;
                                    const hasFiles = !!restorePreflight.summary?.has_files;
                                    const modeOptions = [];
                                    if (hasDb && hasFiles) {
                                        modeOptions.push({
                                            label: __('Full Restore (Database & Files)', 'wp-backup-migrator'),
                                            value: 'full',
                                        });
                                    }
                                    if (hasDb) {
                                        modeOptions.push({
                                            label: __('Database Only', 'wp-backup-migrator'),
                                            value: 'database',
                                        });
                                    }
                                    if (hasFiles) {
                                        modeOptions.push({
                                            label: __('Files Only', 'wp-backup-migrator'),
                                            value: 'files',
                                        });
                                    }
                                    return (
                                        <>
                                            <RadioControl
                                                selected={restoreMode}
                                                options={modeOptions}
                                                onChange={(val) => setRestoreMode(val)}
                                            />
                                            {(!hasDb || !hasFiles) && (
                                                <p style={{ margin: '6px 0 0', fontSize: '12px', color: 'var(--wbm-text-muted)' }}>
                                                    {hasDb
                                                        ? __('This backup contains only the database; only Database Only restore is available.', 'wp-backup-migrator')
                                                        : __('This backup contains only site files; only Files Only restore is available.', 'wp-backup-migrator')}
                                                </p>
                                            )}
                                        </>
                                    );
                                })()}
                            </div>

                            {/* Prominent Destructive Impact Warning */}
                            <div style={{ marginBottom: '16px', border: '1px solid var(--wbm-danger)', background: 'var(--wbm-danger-bg)', padding: '12px', borderRadius: '4px' }}>
                                <p style={{ color: 'var(--wbm-danger)', fontWeight: 700, margin: '0 0 6px 0' }}>
                                    ⚠️ {__('CRITICAL WARNING: Destructive Action', 'wp-backup-migrator')}
                                </p>
                                <p style={{ margin: 0, fontSize: '13px', color: 'var(--wbm-text)' }}>
                                    {restoreMode === 'full' && __('Existing database tables and website files will be replaced or overwritten. Any changes made since this backup was generated will be permanently lost.', 'wp-backup-migrator')}
                                    {restoreMode === 'database' && __('Existing database tables will be dropped and recreated from the backup. Any database entries created since this backup will be permanently lost.', 'wp-backup-migrator')}
                                    {restoreMode === 'files' && __('Existing website files will be overwritten by files from the archive. Any files modified since this backup will be replaced.', 'wp-backup-migrator')}
                                </p>
                                <p style={{ margin: '8px 0 0 0', fontSize: '12px', color: 'var(--wbm-text-muted)' }}>
                                    <em>{__('Notice: Database rollback is not guaranteed if an import error occurs mid-restoration, because MySQL schema changes (such as DROP and CREATE TABLE) trigger an implicit commit.', 'wp-backup-migrator')}</em>
                                </p>
                            </div>

                            <CheckboxControl
                                label={__('I understand that this action is irreversible and confirm overwriting existing data.', 'wp-backup-migrator')}
                                checked={restoreConfirmed}
                                onChange={(val) => setRestoreConfirmed(val)}
                            />

                            <div style={{ display: 'flex', justifyContent: 'flex-end', gap: '8px', marginTop: '20px' }}>
                                <Button isSecondary onClick={closeRestoreModal} disabled={isStartingRestore}>
                                    {__('Cancel', 'wp-backup-migrator')}
                                </Button>
                                <Button
                                    isPrimary
                                    isDestructive
                                    onClick={handleStartRestore}
                                    disabled={!restoreConfirmed || isStartingRestore}
                                    isBusy={isStartingRestore}
                                >
                                    {isStartingRestore
                                        ? __('Starting Restore...', 'wp-backup-migrator')
                                        : __('Start Restore Now', 'wp-backup-migrator')}
                                </Button>
                            </div>
                        </div>
                    ) : null}
                </Modal>
            )}

            {/* Details Modal */}
            {selectedPackage && (
                <Modal
                    title={sprintf(__('Backup Details: %s', 'wp-backup-migrator'), selectedPackage.name)}
                    onRequestClose={() => setSelectedPackage(null)}
                >
                    <table className="wbm-table" style={{ width: '100%', marginBottom: '16px' }}>
                        <tbody>
                            <tr>
                                <td style={{ width: '140px', fontWeight: 600 }}>{__('Package ID', 'wp-backup-migrator')}</td>
                                <td><code style={{ fontSize: '12px' }}>{selectedPackage.package_id}</code></td>
                            </tr>
                            <tr>
                                <td style={{ fontWeight: 600 }}>{__('Associated Job', 'wp-backup-migrator')}</td>
                                <td><code style={{ fontSize: '12px' }}>{selectedPackage.job_id}</code></td>
                            </tr>
                            <tr>
                                <td style={{ fontWeight: 600 }}>{__('File Name', 'wp-backup-migrator')}</td>
                                <td>{selectedPackage.file_name}</td>
                            </tr>
                            <tr>
                                <td style={{ fontWeight: 600 }}>{__('File Size', 'wp-backup-migrator')}</td>
                                <td>{formatBytes(selectedPackage.file_size)} ({selectedPackage.file_size} bytes)</td>
                            </tr>
                            <tr>
                                <td style={{ fontWeight: 600 }}>{__('SHA-256 Checksum', 'wp-backup-migrator')}</td>
                                <td><code style={{ fontSize: '11px', wordBreak: 'break-all' }}>{selectedPackage.checksum}</code></td>
                            </tr>
                            <tr>
                                <td style={{ fontWeight: 600 }}>{__('Created Date', 'wp-backup-migrator')}</td>
                                <td>{selectedPackage.created_at}</td>
                            </tr>
                            <tr>
                                <td style={{ fontWeight: 600 }}>{__('File on Disk', 'wp-backup-migrator')}</td>
                                <td>{selectedPackage.file_exists ? __('Present and Readable', 'wp-backup-migrator') : __('Missing or Deleted on Host', 'wp-backup-migrator')}</td>
                            </tr>
                        </tbody>
                    </table>

                    <div style={{ display: 'flex', justifyContent: 'flex-end', gap: '8px' }}>
                        {selectedPackage.file_exists && (
                            <>
                                <Button isPrimary href={`${restUrl}packages/${selectedPackage.package_id}/download?_wpnonce=${encodeURIComponent(nonce || '')}`} target="_blank">
                                    {__('Download ZIP', 'wp-backup-migrator')}
                                </Button>
                                <Button isSecondary href={`${restUrl}packages/${selectedPackage.package_id}/installer?_wpnonce=${encodeURIComponent(nonce || '')}`} target="_blank">
                                    {__('Download Installer (.php)', 'wp-backup-migrator')}
                                </Button>
                            </>
                        )}
                        <Button isSecondary onClick={() => setSelectedPackage(null)}>
                            {__('Close', 'wp-backup-migrator')}
                        </Button>
                    </div>
                </Modal>
            )}

            {/* Job Log Modal */}
            {logModal && (
                <Modal
                    title={sprintf(__('Execution Log: %s', 'wp-backup-migrator'), logModal.title)}
                    onRequestClose={() => setLogModal(null)}
                    style={{ maxWidth: '820px', width: '95%' }}
                >
                    {logModal.loading ? (
                        <div style={{ textAlign: 'center', padding: '24px' }}>
                            <Spinner />
                        </div>
                    ) : logModal.error ? (
                        <Notice status="error" isDismissible={false}>
                            <p>{logModal.error}</p>
                        </Notice>
                    ) : (
                        <pre style={{
                            background: 'var(--wbm-log-bg)',
                            color: 'var(--wbm-log-text)',
                            padding: '12px',
                            borderRadius: '4px',
                            maxHeight: '420px',
                            overflow: 'auto',
                            fontSize: '12px',
                            lineHeight: '1.5',
                            whiteSpace: 'pre-wrap',
                            wordBreak: 'break-word',
                        }}>
                            {logModal.content || __('(Log file is empty)', 'wp-backup-migrator')}
                        </pre>
                    )}
                    <div style={{ display: 'flex', justifyContent: 'flex-end', gap: '8px', marginTop: '16px' }}>
                        <Button
                            isSecondary
                            href={`${restUrl}logs/files/${encodeURIComponent(logModal.type)}/${encodeURIComponent(logModal.id)}/download?_wpnonce=${encodeURIComponent(nonce || '')}`}
                            target="_blank"
                        >
                            {__('Download (.log)', 'wp-backup-migrator')}
                        </Button>
                        <Button isPrimary onClick={() => setLogModal(null)}>
                            {__('Close', 'wp-backup-migrator')}
                        </Button>
                    </div>
                </Modal>
            )}

            {/* Bulk Delete Confirmation Modal */}
            <ConfirmationDialog
                isOpen={bulkConfirmOpen}
                title={__('Delete Selected Backup Packages', 'wp-backup-migrator')}
                message={sprintf(
                    __('Are you sure you want to permanently delete %d selected backup package(s)?', 'wp-backup-migrator'),
                    selectedPackages.length
                )}
                warning={__('This action cannot be undone. Physical archive files for non-active jobs will be permanently removed.', 'wp-backup-migrator')}
                confirmLabel={__('Delete Selected', 'wp-backup-migrator')}
                isDestructive
                isBusy={bulkDeleting}
                onConfirm={handleBulkDeletePackages}
                onCancel={() => setBulkConfirmOpen(false)}
            />

            {/* Delete Confirmation Modal */}
            <ConfirmationDialog
                isOpen={!!deleteTarget}
                title={__('Delete Backup Package', 'wp-backup-migrator')}
                message={deleteTarget ? sprintf(
                    __('Are you sure you want to permanently delete backup "%s" (%s)?', 'wp-backup-migrator'),
                    deleteTarget.name,
                    formatBytes(deleteTarget.file_size)
                ) : ''}
                warning={__('This action cannot be undone. The physical archive file on the server will be deleted.', 'wp-backup-migrator')}
                confirmLabel={__('Delete Permanently', 'wp-backup-migrator')}
                isDestructive
                isBusy={deleting}
                onConfirm={handleDelete}
                onCancel={() => setDeleteTarget(null)}
            />

            {/* Cancel Active Backup Confirmation Modal */}
            <ConfirmationDialog
                isOpen={cancelJobConfirmOpen}
                title={__('Cancel Active Backup', 'wp-backup-migrator')}
                message={activeBackupJob ? sprintf(
                    __('Are you sure you want to cancel background backup "%s"?', 'wp-backup-migrator'),
                    activeBackupJob.name || activeBackupJob.job_id
                ) : ''}
                warning={__('The current backup job will stop at the next safe checkpoint and no completed package will be created.', 'wp-backup-migrator')}
                confirmLabel={__('Cancel Backup', 'wp-backup-migrator')}
                isDestructive
                isBusy={cancellingJob}
                onConfirm={handleCancelBackup}
                onCancel={() => setCancelJobConfirmOpen(false)}
            />

            {/* Download Choice Modal */}
            {downloadTarget && (
                <Modal
                    title={sprintf(__('Download Backup: %s', 'wp-backup-migrator'), downloadTarget.name)}
                    onRequestClose={() => setDownloadTarget(null)}
                    style={{ maxWidth: '480px', width: '95%' }}
                >
                    <p style={{ margin: '0 0 14px', color: 'var(--wbm-text-secondary)', fontSize: '13px' }}>
                        {__('Choose what you would like to download for this backup package:', 'wp-backup-migrator')}
                    </p>
                    <div style={{ display: 'flex', flexDirection: 'column', gap: '10px' }}>
                        <Button
                            isPrimary
                            onClick={() => handleDownloadChoice(downloadTarget, 'both')}
                            style={{ justifyContent: 'space-between', height: 'auto', padding: '12px 14px', textAlign: 'left' }}
                        >
                            <span>
                                <strong style={{ display: 'block' }}>{__('Both (Installer + Backup ZIP)', 'wp-backup-migrator')}</strong>
                                <span style={{ fontSize: '11.5px', opacity: 0.9 }}>
                                    {__('Recommended for migrating to another server', 'wp-backup-migrator')}
                                </span>
                            </span>
                        </Button>
                        <Button
                            isSecondary
                            onClick={() => handleDownloadChoice(downloadTarget, 'zip')}
                            style={{ justifyContent: 'space-between', height: 'auto', padding: '10px 14px', textAlign: 'left' }}
                        >
                            <span>
                                <strong style={{ display: 'block' }}>{__('Backup ZIP Only', 'wp-backup-migrator')}</strong>
                                <span style={{ fontSize: '11.5px', color: 'var(--wbm-text-muted)' }}>
                                    {downloadTarget.file_name} ({formatBytes(downloadTarget.file_size)})
                                </span>
                            </span>
                        </Button>
                        <Button
                            isSecondary
                            onClick={() => handleDownloadChoice(downloadTarget, 'installer')}
                            style={{ justifyContent: 'space-between', height: 'auto', padding: '10px 14px', textAlign: 'left' }}
                        >
                            <span>
                                <strong style={{ display: 'block' }}>{__('Installer Only (.php)', 'wp-backup-migrator')}</strong>
                                <span style={{ fontSize: '11.5px', color: 'var(--wbm-text-muted)' }}>
                                    {__('Standalone PHP migration & restore script', 'wp-backup-migrator')}
                                </span>
                            </span>
                        </Button>
                    </div>
                    <div className="wbm-modal-actions">
                        <Button isSecondary onClick={() => setDownloadTarget(null)}>
                            {__('Cancel', 'wp-backup-migrator')}
                        </Button>
                    </div>
                </Modal>
            )}
        </div>
    );
}
