import { useState, useEffect } from '@wordpress/element';
import {
    Card,
    CardHeader,
    CardBody,
    Button,
    Spinner,
    Notice,
    Modal,
    TextControl,
    SelectControl,
    CheckboxControl
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { BulkActionBar, PaginationBar } from '../components/TableControls';
import { StatusBadge, SegmentedTabs, ConfirmationDialog, EmptyState } from '../components/UiPrimitives';

export default function SchedulingView() {
    const [activeSubTab, setActiveSubTab] = useState('schedules');

    // Schedules state
    const [schedules, setSchedules] = useState([]);
    const [loadingSchedules, setLoadingSchedules] = useState(true);
    const [scheduleModalOpen, setScheduleModalOpen] = useState(false);
    const [editingSchedule, setEditingSchedule] = useState(null);
    const [deleteScheduleTarget, setDeleteScheduleTarget] = useState(null);
    const [savingSchedule, setSavingSchedule] = useState(false);
    const [scheduleNotice, setScheduleNotice] = useState(null);
    const [selectedSchedules, setSelectedSchedules] = useState([]);
    const [schedBulkAction, setSchedBulkAction] = useState('');
    const [schedBulkConfirmOpen, setSchedBulkConfirmOpen] = useState(false);
    const [schedBulkDeleting, setSchedBulkDeleting] = useState(false);
    const [schedPage, setSchedPage] = useState(1);
    const schedPerPage = 10;

    const paginatedSchedules = schedules.slice((schedPage - 1) * schedPerPage, schedPage * schedPerPage);
    const allSchedOnPageSelected = paginatedSchedules.length > 0 && paginatedSchedules.every((s) => selectedSchedules.includes(s.id));

    const toggleSelectAllSchedOnPage = (checked) => {
        const pageIds = paginatedSchedules.map((s) => s.id);
        if (checked) {
            setSelectedSchedules((prev) => Array.from(new Set([...prev, ...pageIds])));
        } else {
            setSelectedSchedules((prev) => prev.filter((id) => !pageIds.includes(id)));
        }
    };

    const toggleSelectSchedule = (id) => {
        setSelectedSchedules((prev) =>
            prev.includes(id) ? prev.filter((item) => item !== id) : [...prev, id]
        );
    };

    const handleBulkDeleteSchedules = async () => {
        setSchedBulkDeleting(true);
        try {
            const res = await fetch(`${restUrl}schedules/bulk-delete`, {
                method: 'POST',
                headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
                body: JSON.stringify({ schedule_ids: selectedSchedules }),
            });
            const data = await res.json();
            if (!res.ok) {
                throw new Error(data.message || `HTTP ${res.status}`);
            }
            setSchedBulkConfirmOpen(false);
            setSelectedSchedules([]);
            setSchedBulkAction('');
            setSchedPage(1);
            setScheduleNotice({
                status: data.failed_count > 0 ? 'warning' : 'success',
                message: sprintf(__('Deleted %d schedule(s).', 'wp-backup-migrator'), data.deleted_count || 0),
            });
            fetchSchedules();
        } catch (err) {
            setScheduleNotice({ status: 'error', message: err.message });
        } finally {
            setSchedBulkDeleting(false);
        }
    };

    // Form fields for create/edit
    const [formName, setFormName] = useState('');
    const [formType, setFormType] = useState('full');
    const [formFrequency, setFormFrequency] = useState('daily');
    const [formTime, setFormTime] = useState('02:00');
    const [formDayOfWeek, setFormDayOfWeek] = useState(0);
    const [formDayOfMonth, setFormDayOfMonth] = useState(1);
    const [formEnabled, setFormEnabled] = useState(true);
    const [formRetentionCount, setFormRetentionCount] = useState('');
    const [formRetentionDays, setFormRetentionDays] = useState('');

    // Retention state
    const [retentionPolicy, setRetentionPolicy] = useState({ max_count: 10, max_age_days: 30 });
    const [loadingPolicy, setLoadingPolicy] = useState(true);
    const [savingPolicy, setSavingPolicy] = useState(false);
    const [policyNotice, setPolicyNotice] = useState(null);

    const [retentionStatus, setRetentionStatus] = useState(null);
    const [retentionPreview, setRetentionPreview] = useState(null);
    const [loadingPreview, setLoadingPreview] = useState(false);
    const [cleanupModalOpen, setCleanupModalOpen] = useState(false);
    const [runningCleanup, setRunningCleanup] = useState(false);
    const [cleanupResult, setCleanupResult] = useState(null);

    const appData = window.wbmData || {};
    const restUrl = appData.restUrl || '/wp-json/wp-backup-migrator/v1/';
    const nonce = appData.nonce || '';

    // Live clock state for Current Time (browser local) & Server Time (WordPress site timezone)
    const [nowMs, setNowMs] = useState(() => Date.now());
    const parsedServerTs = Number(appData.serverTimestamp);
    const [serverOffsetMs, setServerOffsetMs] = useState(() => {
        const pageLoadMs = (typeof window !== 'undefined' && window.__wbmPageLoadLocalMs) ? window.__wbmPageLoadLocalMs : Date.now();
        return Number.isFinite(parsedServerTs) && parsedServerTs > 0
            ? (parsedServerTs * 1000) - pageLoadMs
            : 0;
    });
    const parsedSiteOffset = Number(appData.siteOffsetSeconds);
    const siteOffsetSeconds = Number.isFinite(parsedSiteOffset) ? parsedSiteOffset : 0;
    const siteTimezoneLabel = appData.siteTimezone || 'UTC';
    const localTimezoneLabel = (() => {
        try {
            return Intl.DateTimeFormat().resolvedOptions().timeZone || __('Local', 'wp-backup-migrator');
        } catch (e) {
            return __('Local', 'wp-backup-migrator');
        }
    })();

    useEffect(() => {
        const timer = setInterval(() => setNowMs(Date.now()), 1000);
        return () => clearInterval(timer);
    }, []);

    const pad2 = (n) => String(n).padStart(2, '0');
    const formatLocalTime = (ms) => {
        const d = new Date(ms);
        return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())} ${pad2(d.getHours())}:${pad2(d.getMinutes())}:${pad2(d.getSeconds())}`;
    };
    const formatServerTime = (ms) => {
        const d = new Date(ms + serverOffsetMs + (siteOffsetSeconds * 1000));
        return `${d.getUTCFullYear()}-${pad2(d.getUTCMonth() + 1)}-${pad2(d.getUTCDate())} ${pad2(d.getUTCHours())}:${pad2(d.getUTCMinutes())}:${pad2(d.getUTCSeconds())}`;
    };

    // Fetch schedules
    const fetchSchedules = async () => {
        setLoadingSchedules(true);
        try {
            const res = await fetch(`${restUrl}schedules`, {
                headers: { 'X-WP-Nonce': nonce },
            });
            if (!res.ok) {
                throw new Error(`HTTP ${res.status}: ${res.statusText}`);
            }
            const serverDateHdr = res.headers.get('Date');
            if (serverDateHdr) {
                const parsedHdrMs = Date.parse(serverDateHdr);
                if (Number.isFinite(parsedHdrMs)) {
                    setServerOffsetMs(parsedHdrMs - Date.now());
                }
            }
            const data = await res.json();
            setSchedules(Array.isArray(data) ? data : []);
        } catch (err) {
            setScheduleNotice({ status: 'error', message: err.message });
        } finally {
            setLoadingSchedules(false);
        }
    };

    // Fetch retention policy & status
    const fetchRetentionConfig = async () => {
        setLoadingPolicy(true);
        try {
            const [policyRes, statusRes] = await Promise.all([
                fetch(`${restUrl}retention/config`, { headers: { 'X-WP-Nonce': nonce } }),
                fetch(`${restUrl}retention/status`, { headers: { 'X-WP-Nonce': nonce } })
            ]);

            if (policyRes.ok) {
                const pData = await policyRes.json();
                setRetentionPolicy(pData);
            }
            if (statusRes.ok) {
                const sData = await statusRes.json();
                setRetentionStatus(sData);
            }
        } catch (err) {
            setPolicyNotice({ status: 'error', message: err.message });
        } finally {
            setLoadingPolicy(false);
        }
    };

    useEffect(() => {
        fetchSchedules();
        fetchRetentionConfig();
    }, []);

    // Format bytes
    const formatBytes = (bytes) => {
        if (!bytes || bytes === 0) return '0 B';
        const k = 1024;
        const sizes = ['B', 'KB', 'MB', 'GB', 'TB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
    };

    // Open modal for Create
    const handleOpenCreateModal = () => {
        setEditingSchedule(null);
        setFormName('');
        setFormType('full');
        setFormFrequency('daily');
        setFormTime('02:00');
        setFormDayOfWeek(0);
        setFormDayOfMonth(1);
        setFormEnabled(true);
        setFormRetentionCount('');
        setFormRetentionDays('');
        setScheduleModalOpen(true);
    };

    // Open modal for Edit
    const handleOpenEditModal = (sched) => {
        setEditingSchedule(sched);
        setFormName(sched.name || '');
        setFormType(sched.type || 'full');
        setFormFrequency(sched.frequency || 'daily');
        setFormTime(sched.time || '02:00');
        setFormDayOfWeek(sched.day_of_week ?? 0);
        setFormDayOfMonth(sched.day_of_month ?? 1);
        setFormEnabled(sched.enabled !== false);
        setFormRetentionCount(sched.retention_count !== null && sched.retention_count !== undefined ? String(sched.retention_count) : '');
        setFormRetentionDays(sched.retention_days !== null && sched.retention_days !== undefined ? String(sched.retention_days) : '');
        setScheduleModalOpen(true);
    };

    // Save schedule (Create or Update)
    const handleSaveSchedule = async () => {
        if (!formName.trim()) {
            setScheduleNotice({ status: 'error', message: __('Schedule name is required.', 'wp-backup-migrator') });
            return;
        }

        setSavingSchedule(true);
        setScheduleNotice(null);

        const payload = {
            name: formName.trim(),
            type: formType,
            frequency: formFrequency,
            time: formTime,
            day_of_week: parseInt(formDayOfWeek, 10),
            day_of_month: parseInt(formDayOfMonth, 10),
            enabled: formEnabled,
            retention_count: formRetentionCount !== '' ? parseInt(formRetentionCount, 10) : null,
            retention_days: formRetentionDays !== '' ? parseInt(formRetentionDays, 10) : null,
        };

        try {
            const url = editingSchedule
                ? `${restUrl}schedules/${editingSchedule.id}`
                : `${restUrl}schedules`;

            const res = await fetch(url, {
                method: editingSchedule ? 'PUT' : 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce,
                },
                body: JSON.stringify(payload),
            });

            const data = await res.json();
            if (!res.ok) {
                throw new Error(data.message || `HTTP ${res.status}`);
            }

            setScheduleModalOpen(false);
            setScheduleNotice({
                status: 'success',
                message: editingSchedule
                    ? __('Schedule updated successfully.', 'wp-backup-migrator')
                    : __('Schedule created successfully.', 'wp-backup-migrator'),
            });
            fetchSchedules();
        } catch (err) {
            setScheduleNotice({ status: 'error', message: err.message });
        } finally {
            setSavingSchedule(false);
        }
    };

    // Toggle Schedule
    const handleToggleSchedule = async (id) => {
        try {
            const res = await fetch(`${restUrl}schedules/${id}/toggle`, {
                method: 'POST',
                headers: { 'X-WP-Nonce': nonce },
            });
            if (!res.ok) {
                const errData = await res.json();
                throw new Error(errData.message || `HTTP ${res.status}`);
            }
            fetchSchedules();
        } catch (err) {
            setScheduleNotice({ status: 'error', message: err.message });
        }
    };

    // Delete Schedule
    const handleDeleteSchedule = async () => {
        if (!deleteScheduleTarget) return;

        try {
            const res = await fetch(`${restUrl}schedules/${deleteScheduleTarget.id}`, {
                method: 'DELETE',
                headers: { 'X-WP-Nonce': nonce },
            });
            if (!res.ok) {
                const errData = await res.json();
                throw new Error(errData.message || `HTTP ${res.status}`);
            }
            setDeleteScheduleTarget(null);
            setScheduleNotice({ status: 'success', message: __('Schedule deleted successfully.', 'wp-backup-migrator') });
            fetchSchedules();
        } catch (err) {
            setScheduleNotice({ status: 'error', message: err.message });
        }
    };

    // Save Retention Policy
    const handleSavePolicy = async () => {
        setSavingPolicy(true);
        setPolicyNotice(null);
        try {
            const res = await fetch(`${restUrl}retention/config`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce,
                },
                body: JSON.stringify(retentionPolicy),
            });
            const data = await res.json();
            if (!res.ok) {
                throw new Error(data.message || `HTTP ${res.status}`);
            }
            setRetentionPolicy(data);
            setPolicyNotice({ status: 'success', message: __('Retention policy updated successfully.', 'wp-backup-migrator') });
            fetchRetentionConfig();
        } catch (err) {
            setPolicyNotice({ status: 'error', message: err.message });
        } finally {
            setSavingPolicy(false);
        }
    };

    // Preview Retention (Dry-Run)
    const handlePreviewRetention = async () => {
        setLoadingPreview(true);
        setPolicyNotice(null);
        try {
            const res = await fetch(`${restUrl}retention/preview`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce,
                },
                body: JSON.stringify({ policy: retentionPolicy }),
            });
            const data = await res.json();
            if (!res.ok) {
                throw new Error(data.message || `HTTP ${res.status}`);
            }
            setRetentionPreview(data);
        } catch (err) {
            setPolicyNotice({ status: 'error', message: err.message });
        } finally {
            setLoadingPreview(false);
        }
    };

    // Execute Retention Cleanup
    const handleExecuteCleanup = async () => {
        setRunningCleanup(true);
        setCleanupResult(null);
        try {
            const res = await fetch(`${restUrl}retention/cleanup`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce,
                },
                body: JSON.stringify({ policy: retentionPolicy }),
            });
            const data = await res.json();
            if (!res.ok) {
                throw new Error(data.message || `HTTP ${res.status}`);
            }
            setCleanupResult(data);
            setCleanupModalOpen(false);
            const msg = data.has_more
                ? sprintf(
                    __('Retention cleanup slice completed: deleted %d package(s), freed %s of storage (%d remaining).', 'wp-backup-migrator'),
                    data.deleted_count || 0,
                    formatBytes(data.bytes_freed || 0),
                    data.remaining_count || 0
                )
                : sprintf(
                    __('Retention cleanup completed: deleted %d package(s), freed %s of storage.', 'wp-backup-migrator'),
                    data.deleted_count || 0,
                    formatBytes(data.bytes_freed || 0)
                );

            setPolicyNotice({
                status: 'success',
                message: msg,
            });
            setRetentionPreview(null);
            fetchRetentionConfig();
        } catch (err) {
            setPolicyNotice({ status: 'error', message: err.message });
        } finally {
            setRunningCleanup(false);
        }
    };

    // Helper text for frequency
    const getFrequencyLabel = (sched) => {
        const days = [
            __('Sunday', 'wp-backup-migrator'),
            __('Monday', 'wp-backup-migrator'),
            __('Tuesday', 'wp-backup-migrator'),
            __('Wednesday', 'wp-backup-migrator'),
            __('Thursday', 'wp-backup-migrator'),
            __('Friday', 'wp-backup-migrator'),
            __('Saturday', 'wp-backup-migrator')
        ];

        if (sched.frequency === 'daily') {
            return sprintf(__('Daily at %s', 'wp-backup-migrator'), sched.time || '00:00');
        } else if (sched.frequency === 'weekly') {
            const dName = days[sched.day_of_week] || __('Sunday', 'wp-backup-migrator');
            return sprintf(__('Weekly on %s at %s', 'wp-backup-migrator'), dName, sched.time || '00:00');
        } else if (sched.frequency === 'monthly') {
            return sprintf(__('Monthly on day %d at %s', 'wp-backup-migrator'), sched.day_of_month || 1, sched.time || '00:00');
        }
        return sched.frequency;
    };

    const tabs = [
        { id: 'schedules', label: __('Backup Schedules', 'wp-backup-migrator'), count: schedules.length },
        { id: 'retention', label: __('Retention Policy & Cleanup', 'wp-backup-migrator') },
    ];

    return (
        <div className="wbm-scheduling-view">
            <div style={{ marginBottom: '20px' }}>
                <SegmentedTabs
                    tabs={tabs}
                    activeTab={activeSubTab}
                    onChange={setActiveSubTab}
                />
            </div>

            {/* TAB 1: SCHEDULES */}
            {activeSubTab === 'schedules' && (
                <div className="wbm-schedules-section" style={{ marginTop: '20px' }}>
                    {scheduleNotice && (
                        <Notice
                            status={scheduleNotice.status}
                            isDismissible
                            onRemove={() => setScheduleNotice(null)}
                            style={{ marginBottom: '16px' }}
                        >
                            {scheduleNotice.message}
                        </Notice>
                    )}

                    <Card>
                        <CardHeader style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
                            <div>
                                <h3 style={{ margin: 0 }}>{__('Automated Backup Schedules', 'wp-backup-migrator')}</h3>
                                <p style={{ margin: '4px 0 0 0', color: 'var(--wbm-text-muted)', fontSize: '13px' }}>
                                    {__('Configure automated recurring backups using WP-Cron.', 'wp-backup-migrator')}
                                </p>
                                <p style={{ margin: '4px 0 0 0', color: 'var(--wbm-text-muted)', fontSize: '12px', fontFamily: 'monospace' }}>
                                    {__('Current Time:', 'wp-backup-migrator')} <strong>{formatLocalTime(nowMs)}</strong> ({localTimezoneLabel})
                                    {' · '}
                                    {__('Server Time:', 'wp-backup-migrator')} <strong>{formatServerTime(nowMs)}</strong> ({siteTimezoneLabel})
                                </p>
                            </div>
                            <Button isPrimary onClick={handleOpenCreateModal}>
                                {__('+ Add Schedule', 'wp-backup-migrator')}
                            </Button>
                        </CardHeader>
                        <CardBody>
                            {loadingSchedules ? (
                                <div style={{ textAlign: 'center', padding: '30px' }}>
                                    <Spinner />
                                    <p>{__('Loading schedules...', 'wp-backup-migrator')}</p>
                                </div>
                            ) : schedules.length === 0 ? (
                                <EmptyState
                                    title={__('No backup schedules configured', 'wp-backup-migrator')}
                                    description={__('Set up recurring automated backups on a daily, weekly, or monthly cadence.', 'wp-backup-migrator')}
                                    actionLabel={__('Create your first schedule', 'wp-backup-migrator')}
                                    onAction={handleOpenCreateModal}
                                />
                            ) : (
                                <>
                                <BulkActionBar
                                    selectedCount={selectedSchedules.length}
                                    bulkAction={schedBulkAction}
                                    onBulkActionChange={setSchedBulkAction}
                                    onApply={() => { if (schedBulkAction === 'delete' && selectedSchedules.length > 0) setSchedBulkConfirmOpen(true); }}
                                    applying={schedBulkDeleting}
                                />
                                <div className="wbm-table-scroll">
                                <table className="wbm-table">
                                    <thead>
                                        <tr>
                                            <th style={{ width: '32px' }}>
                                                <input
                                                    type="checkbox"
                                                    checked={allSchedOnPageSelected}
                                                    onChange={(e) => toggleSelectAllSchedOnPage(e.target.checked)}
                                                    aria-label={__('Select all schedules on this page', 'wp-backup-migrator')}
                                                />
                                            </th>
                                            <th style={{ width: '22%' }}>{__('Name', 'wp-backup-migrator')}</th>
                                            <th style={{ width: '12%' }}>{__('Type', 'wp-backup-migrator')}</th>
                                            <th style={{ width: '22%' }}>{__('Frequency & Time', 'wp-backup-migrator')}</th>
                                            <th style={{ width: '12%' }}>{__('Status', 'wp-backup-migrator')}</th>
                                            <th style={{ width: '15%' }}>{__('Next Run', 'wp-backup-migrator')}</th>
                                            <th style={{ width: '15%' }}>{__('Actions', 'wp-backup-migrator')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {paginatedSchedules.map((sched) => (
                                            <tr key={sched.id}>
                                                <td>
                                                    <input
                                                        type="checkbox"
                                                        checked={selectedSchedules.includes(sched.id)}
                                                        onChange={() => toggleSelectSchedule(sched.id)}
                                                        aria-label={sprintf(__('Select %s', 'wp-backup-migrator'), sched.name)}
                                                    />
                                                </td>
                                                <td>
                                                    <strong>{sched.name}</strong>
                                                    {sched.last_run_at && (
                                                        <div style={{ fontSize: '11px', color: 'var(--wbm-text-muted)' }}>
                                                            {sprintf(__('Last run: %s', 'wp-backup-migrator'), sched.last_run_at)} ({sched.last_status || 'unknown'})
                                                        </div>
                                                    )}
                                                </td>
                                                <td>
                                                    <span className={`wbm-badge wbm-badge-${sched.type}`}>
                                                        {sched.type.toUpperCase()}
                                                    </span>
                                                </td>
                                                <td>{getFrequencyLabel(sched)}</td>
                                                <td>
                                                    <Button
                                                        isSmall
                                                        isSecondary={!sched.enabled}
                                                        isPrimary={sched.enabled}
                                                        onClick={() => handleToggleSchedule(sched.id)}
                                                    >
                                                        {sched.enabled ? __('Enabled', 'wp-backup-migrator') : __('Disabled', 'wp-backup-migrator')}
                                                    </Button>
                                                </td>
                                                <td style={{ fontSize: '12px' }}>
                                                    {sched.enabled ? (sched.next_run_at || __('Pending calculation', 'wp-backup-migrator')) : __('Disabled', 'wp-backup-migrator')}
                                                </td>
                                                <td>
                                                    <div style={{ display: 'flex', gap: '6px' }}>
                                                        <Button
                                                            isSmall
                                                            isSecondary
                                                            onClick={() => handleOpenEditModal(sched)}
                                                        >
                                                            {__('Edit', 'wp-backup-migrator')}
                                                        </Button>
                                                        <Button
                                                            isSmall
                                                            isDestructive
                                                            onClick={() => setDeleteScheduleTarget(sched)}
                                                        >
                                                            {__('Delete', 'wp-backup-migrator')}
                                                        </Button>
                                                    </div>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                                </div>
                                <PaginationBar
                                    currentPage={schedPage}
                                    totalItems={schedules.length}
                                    perPage={schedPerPage}
                                    onPageChange={setSchedPage}
                                />
                                </>
                            )}
                        </CardBody>
                    </Card>
                </div>
            )}

            {/* TAB 2: RETENTION POLICY & CLEANUP */}
            {activeSubTab === 'retention' && (
                <div className="wbm-retention-section" style={{ marginTop: '20px' }}>
                    {policyNotice && (
                        <Notice
                            status={policyNotice.status}
                            isDismissible
                            onRemove={() => setPolicyNotice(null)}
                            style={{ marginBottom: '16px' }}
                        >
                            {policyNotice.message}
                        </Notice>
                    )}

                    <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '20px' }}>
                        {/* Policy Settings Card */}
                        <Card>
                            <CardHeader>
                                <h3 style={{ margin: 0 }}>{__('Global Retention Policy', 'wp-backup-migrator')}</h3>
                            </CardHeader>
                            <CardBody>
                                <p style={{ color: 'var(--wbm-text-muted)', fontSize: '13px', marginTop: 0 }}>
                                    {__('Define automated retention rules to prevent backups from exhausting server disk space.', 'wp-backup-migrator')}
                                </p>

                                <TextControl
                                    label={__('Maximum Backup Count (Keep newest N backups)', 'wp-backup-migrator')}
                                    help={__('Set to 0 for unlimited. Excess older backups beyond this count will be pruned.', 'wp-backup-migrator')}
                                    type="number"
                                    min="0"
                                    value={retentionPolicy.max_count ?? 10}
                                    onChange={(val) => setRetentionPolicy({ ...retentionPolicy, max_count: parseInt(val, 10) || 0 })}
                                />

                                <TextControl
                                    label={__('Maximum Backup Age in Days', 'wp-backup-migrator')}
                                    help={__('Set to 0 for unlimited. Backups older than this number of days will be expired.', 'wp-backup-migrator')}
                                    type="number"
                                    min="0"
                                    value={retentionPolicy.max_age_days ?? 30}
                                    onChange={(val) => setRetentionPolicy({ ...retentionPolicy, max_age_days: parseInt(val, 10) || 0 })}
                                />

                                <div style={{ background: 'var(--wbm-info-bg)', borderLeft: '4px solid var(--wbm-info)', padding: '12px', marginBottom: '16px', borderRadius: 'var(--wbm-radius-sm)' }}>
                                    <strong style={{ display: 'block', marginBottom: '4px' }}>{__('Safety Protections:', 'wp-backup-migrator')}</strong>
                                    <ul style={{ margin: 0, paddingLeft: '18px', fontSize: '12px', color: 'var(--wbm-text-secondary)' }}>
                                        <li>{__('Never deletes packages currently associated with running backups or active restores.', 'wp-backup-migrator')}</li>
                                        <li>{__('Always preserves at least 1 newest valid backup regardless of age.', 'wp-backup-migrator')}</li>
                                        <li>{__('Protects freshly created backups from immediate accidental pruning.', 'wp-backup-migrator')}</li>
                                    </ul>
                                </div>

                                <Button
                                    isPrimary
                                    isBusy={savingPolicy}
                                    disabled={savingPolicy || loadingPolicy}
                                    onClick={handleSavePolicy}
                                >
                                    {savingPolicy ? __('Saving Policy...', 'wp-backup-migrator') : __('Save Retention Policy', 'wp-backup-migrator')}
                                </Button>
                            </CardBody>
                        </Card>

                        {/* Retention Status & Actions Card */}
                        <Card>
                            <CardHeader>
                                <h3 style={{ margin: 0 }}>{__('Storage Status & Dry-Run Preview', 'wp-backup-migrator')}</h3>
                            </CardHeader>
                            <CardBody>
                                {loadingPolicy ? (
                                    <Spinner />
                                ) : (
                                    <div style={{ marginBottom: '20px' }}>
                                        <div style={{ display: 'flex', justifyContent: 'space-between', padding: '8px 0', borderBottom: '1px solid var(--wbm-border)' }}>
                                            <span>{__('Total Backup Packages:', 'wp-backup-migrator')}</span>
                                            <strong>{retentionStatus ? retentionStatus.total_packages : 0}</strong>
                                        </div>
                                        <div style={{ display: 'flex', justifyContent: 'space-between', padding: '8px 0', borderBottom: '1px solid var(--wbm-border)' }}>
                                            <span>{__('Packages Eligible for Cleanup:', 'wp-backup-migrator')}</span>
                                            <strong style={{ color: retentionStatus && retentionStatus.packages_to_delete > 0 ? 'var(--wbm-danger)' : 'var(--wbm-primary)' }}>
                                                {retentionStatus ? retentionStatus.packages_to_delete : 0}
                                            </strong>
                                        </div>
                                        <div style={{ display: 'flex', justifyContent: 'space-between', padding: '8px 0', borderBottom: '1px solid var(--wbm-border)' }}>
                                            <span>{__('Estimated Storage to Free:', 'wp-backup-migrator')}</span>
                                            <strong>{retentionStatus ? retentionStatus.formatted_bytes : '0 B'}</strong>
                                        </div>
                                    </div>
                                )}

                                <div style={{ display: 'flex', gap: '10px' }}>
                                    <Button
                                        isSecondary
                                        isBusy={loadingPreview}
                                        disabled={loadingPreview}
                                        onClick={handlePreviewRetention}
                                    >
                                        {loadingPreview ? __('Evaluating...', 'wp-backup-migrator') : __('Preview Retention (Dry Run)', 'wp-backup-migrator')}
                                    </Button>

                                    <Button
                                        isDestructive
                                        disabled={!retentionStatus || retentionStatus.packages_to_delete === 0}
                                        onClick={() => setCleanupModalOpen(true)}
                                    >
                                        {__('Run Cleanup Now', 'wp-backup-migrator')}
                                    </Button>
                                </div>
                            </CardBody>
                        </Card>
                    </div>

                    {/* Dry Run Preview Table */}
                    {retentionPreview && (
                        <Card style={{ marginTop: '20px' }}>
                            <CardHeader>
                                <h3 style={{ margin: 0 }}>
                                    {sprintf(
                                        __('Dry-Run Evaluation Preview (%d to delete, %d to keep)', 'wp-backup-migrator'),
                                        retentionPreview.to_delete.length,
                                        retentionPreview.to_keep.length
                                    )}
                                </h3>
                            </CardHeader>
                            <CardBody>
                                {retentionPreview.to_delete.length === 0 ? (
                                    <p style={{ color: 'var(--wbm-success)', fontWeight: 'bold' }}>
                                        {__('All existing backup packages satisfy the current retention policy. No packages need to be deleted.', 'wp-backup-migrator')}
                                    </p>
                                ) : (
                                    <div>
                                        <h4 style={{ color: 'var(--wbm-danger)', marginTop: 0 }}>{__('Packages to be Deleted:', 'wp-backup-migrator')}</h4>
                                        <table className="wp-list-table widefat fixed striped" style={{ marginBottom: '20px' }}>
                                            <thead>
                                                <tr>
                                                    <th>{__('Package Name', 'wp-backup-migrator')}</th>
                                                    <th>{__('Type', 'wp-backup-migrator')}</th>
                                                    <th>{__('Created At', 'wp-backup-migrator')}</th>
                                                    <th>{__('Size', 'wp-backup-migrator')}</th>
                                                    <th>{__('Reason', 'wp-backup-migrator')}</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {retentionPreview.to_delete.map((pkg) => (
                                                    <tr key={pkg.package_id}>
                                                        <td><strong>{pkg.name}</strong></td>
                                                        <td>{pkg.type.toUpperCase()}</td>
                                                        <td>{pkg.created_at}</td>
                                                        <td>{formatBytes(pkg.size)}</td>
                                                        <td>
                                                            <span style={{ color: 'var(--wbm-danger)' }}>
                                                                {pkg.reason === 'age_exceeded' ? __('Age Exceeded', 'wp-backup-migrator') : __('Count Limit Exceeded', 'wp-backup-migrator')}
                                                            </span>
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                )}

                                <h4>{__('Packages to be Retained:', 'wp-backup-migrator')}</h4>
                                <table className="wp-list-table widefat fixed striped">
                                    <thead>
                                        <tr>
                                            <th>{__('Package Name', 'wp-backup-migrator')}</th>
                                            <th>{__('Type', 'wp-backup-migrator')}</th>
                                            <th>{__('Created At', 'wp-backup-migrator')}</th>
                                            <th>{__('Size', 'wp-backup-migrator')}</th>
                                            <th>{__('Status', 'wp-backup-migrator')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {retentionPreview.to_keep.map((pkg) => (
                                            <tr key={pkg.package_id}>
                                                <td><strong>{pkg.name}</strong></td>
                                                <td>{pkg.type.toUpperCase()}</td>
                                                <td>{pkg.created_at}</td>
                                                <td>{formatBytes(pkg.size)}</td>
                                                <td>
                                                    {pkg.protected ? (
                                                        <span style={{ color: 'var(--wbm-info)' }}>
                                                            {pkg.protect_reason === 'active_job' ? __('Protected (Active Job)', 'wp-backup-migrator') : __('Protected (Minimum Retained Backup)', 'wp-backup-migrator')}
                                                        </span>
                                                    ) : (
                                                        <span style={{ color: 'var(--wbm-success)' }}>{__('Retained within policy', 'wp-backup-migrator')}</span>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </CardBody>
                        </Card>
                    )}
                </div>
            )}

            {/* CREATE / EDIT SCHEDULE MODAL */}
            {scheduleModalOpen && (
                <Modal
                    title={editingSchedule ? __('Edit Backup Schedule', 'wp-backup-migrator') : __('Create Backup Schedule', 'wp-backup-migrator')}
                    onRequestClose={() => setScheduleModalOpen(false)}
                    style={{ maxWidth: '550px' }}
                >
                    <div style={{ display: 'flex', flexDirection: 'column', gap: '14px' }}>
                        <TextControl
                            label={__('Schedule Name', 'wp-backup-migrator')}
                            value={formName}
                            placeholder={__('e.g. Daily Midnight Backup', 'wp-backup-migrator')}
                            onChange={setFormName}
                            required
                        />

                        <SelectControl
                            label={__('Backup Type', 'wp-backup-migrator')}
                            value={formType}
                            options={[
                                { label: __('Full (Database + Files)', 'wp-backup-migrator'), value: 'full' },
                                { label: __('Database Only', 'wp-backup-migrator'), value: 'database' },
                                { label: __('Files Only', 'wp-backup-migrator'), value: 'files' },
                            ]}
                            onChange={setFormType}
                        />

                        <SelectControl
                            label={__('Frequency', 'wp-backup-migrator')}
                            value={formFrequency}
                            options={[
                                { label: __('Daily', 'wp-backup-migrator'), value: 'daily' },
                                { label: __('Weekly', 'wp-backup-migrator'), value: 'weekly' },
                                { label: __('Monthly', 'wp-backup-migrator'), value: 'monthly' },
                            ]}
                            onChange={setFormFrequency}
                        />

                        {formFrequency === 'weekly' && (
                            <SelectControl
                                label={__('Day of the Week', 'wp-backup-migrator')}
                                value={formDayOfWeek}
                                options={[
                                    { label: __('Sunday', 'wp-backup-migrator'), value: 0 },
                                    { label: __('Monday', 'wp-backup-migrator'), value: 1 },
                                    { label: __('Tuesday', 'wp-backup-migrator'), value: 2 },
                                    { label: __('Wednesday', 'wp-backup-migrator'), value: 3 },
                                    { label: __('Thursday', 'wp-backup-migrator'), value: 4 },
                                    { label: __('Friday', 'wp-backup-migrator'), value: 5 },
                                    { label: __('Saturday', 'wp-backup-migrator'), value: 6 },
                                ]}
                                onChange={(val) => setFormDayOfWeek(parseInt(val, 10))}
                            />
                        )}

                        {formFrequency === 'monthly' && (
                            <TextControl
                                label={__('Day of the Month (1 - 31)', 'wp-backup-migrator')}
                                type="number"
                                min="1"
                                max="31"
                                value={formDayOfMonth}
                                onChange={(val) => setFormDayOfMonth(parseInt(val, 10) || 1)}
                            />
                        )}

                        <TextControl
                            label={__('Execution Time (24-hour HH:MM format)', 'wp-backup-migrator')}
                            value={formTime}
                            placeholder="02:00"
                            help={__('Time is evaluated according to WordPress site timezone setting.', 'wp-backup-migrator')}
                            onChange={setFormTime}
                        />

                        <div
                            style={{
                                display: 'grid',
                                gridTemplateColumns: '1fr 1fr',
                                gap: '10px',
                                padding: '10px 12px',
                                borderRadius: '6px',
                                background: 'var(--wbm-surface-muted, #f6f7f7)',
                                border: '1px solid var(--wbm-border)',
                                fontSize: '12px',
                            }}
                        >
                            <div>
                                <div style={{ color: 'var(--wbm-text-muted)', marginBottom: '2px' }}>
                                    {__('Current Time', 'wp-backup-migrator')} ({localTimezoneLabel})
                                </div>
                                <strong style={{ fontFamily: 'monospace', fontSize: '13px' }}>
                                    {formatLocalTime(nowMs)}
                                </strong>
                            </div>
                            <div>
                                <div style={{ color: 'var(--wbm-text-muted)', marginBottom: '2px' }}>
                                    {__('Server Time', 'wp-backup-migrator')} ({siteTimezoneLabel})
                                </div>
                                <strong style={{ fontFamily: 'monospace', fontSize: '13px' }}>
                                    {formatServerTime(nowMs)}
                                </strong>
                            </div>
                        </div>

                        <div style={{ borderTop: '1px solid var(--wbm-border)', paddingTop: '12px' }}>
                            <strong style={{ display: 'block', marginBottom: '8px' }}>
                                {__('Optional Schedule-Specific Retention Override:', 'wp-backup-migrator')}
                            </strong>
                            <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '10px' }}>
                                <TextControl
                                    label={__('Max Count', 'wp-backup-migrator')}
                                    placeholder={__('Default', 'wp-backup-migrator')}
                                    type="number"
                                    min="0"
                                    value={formRetentionCount}
                                    onChange={setFormRetentionCount}
                                />
                                <TextControl
                                    label={__('Max Days', 'wp-backup-migrator')}
                                    placeholder={__('Default', 'wp-backup-migrator')}
                                    type="number"
                                    min="0"
                                    value={formRetentionDays}
                                    onChange={setFormRetentionDays}
                                />
                            </div>
                        </div>

                        <CheckboxControl
                            label={__('Enable this schedule immediately', 'wp-backup-migrator')}
                            checked={formEnabled}
                            onChange={setFormEnabled}
                        />

                        <div style={{ display: 'flex', justifyContent: 'flex-end', gap: '10px', marginTop: '10px' }}>
                            <Button isSecondary onClick={() => setScheduleModalOpen(false)}>
                                {__('Cancel', 'wp-backup-migrator')}
                            </Button>
                            <Button
                                isPrimary
                                isBusy={savingSchedule}
                                disabled={savingSchedule}
                                onClick={handleSaveSchedule}
                            >
                                {savingSchedule ? __('Saving...', 'wp-backup-migrator') : __('Save Schedule', 'wp-backup-migrator')}
                            </Button>
                        </div>
                    </div>
                </Modal>
            )}

            {/* BULK DELETE SCHEDULES CONFIRMATION MODAL */}
            <ConfirmationDialog
                isOpen={schedBulkConfirmOpen}
                title={__('Delete Selected Schedules', 'wp-backup-migrator')}
                message={sprintf(
                    __('Are you sure you want to delete %d selected schedule(s)? Any scheduled cron events will be cancelled.', 'wp-backup-migrator'),
                    selectedSchedules.length
                )}
                confirmLabel={__('Delete Selected', 'wp-backup-migrator')}
                isDestructive
                isBusy={schedBulkDeleting}
                onConfirm={handleBulkDeleteSchedules}
                onCancel={() => setSchedBulkConfirmOpen(false)}
            />

            {/* DELETE SCHEDULE CONFIRMATION MODAL */}
            <ConfirmationDialog
                isOpen={!!deleteScheduleTarget}
                title={__('Delete Schedule Confirmation', 'wp-backup-migrator')}
                message={deleteScheduleTarget ? sprintf(
                    __('Are you sure you want to delete schedule "%s"? Any scheduled cron event will be cancelled.', 'wp-backup-migrator'),
                    deleteScheduleTarget.name
                ) : ''}
                confirmLabel={__('Confirm Delete', 'wp-backup-migrator')}
                isDestructive
                onConfirm={handleDeleteSchedule}
                onCancel={() => setDeleteScheduleTarget(null)}
            />

            {/* RUN CLEANUP CONFIRMATION MODAL */}
            <ConfirmationDialog
                isOpen={cleanupModalOpen}
                title={__('Run Retention Cleanup Confirmation', 'wp-backup-migrator')}
                message={__('This action cannot be undone. Do you wish to continue?', 'wp-backup-migrator')}
                warning={sprintf(
                    __('Warning: This will permanently delete %d backup package(s) freeing %s of storage space.', 'wp-backup-migrator'),
                    retentionStatus ? retentionStatus.packages_to_delete : 0,
                    retentionStatus ? retentionStatus.formatted_bytes : '0 B'
                )}
                confirmLabel={__('Confirm & Run Cleanup', 'wp-backup-migrator')}
                isDestructive
                isBusy={runningCleanup}
                onConfirm={handleExecuteCleanup}
                onCancel={() => setCleanupModalOpen(false)}
            />
        </div>
    );
}
