import { useState, useEffect } from '@wordpress/element';
import { Card, CardHeader, CardBody, Button, Spinner, Notice, TextControl, Modal } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { BulkActionBar, PaginationBar } from '../components/TableControls';
import { StatusBadge, SegmentedTabs, ConfirmationDialog, EmptyState } from '../components/UiPrimitives';

export default function LogsView() {
    const [activeTab, setActiveTab] = useState('files');
    const [logs, setLogs] = useState([]);
    const [totalDbLogs, setTotalDbLogs] = useState(0);
    const [dbPage, setDbPage] = useState(1);
    const dbPerPage = 25;
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);
    const [jobIdFilter, setJobIdFilter] = useState('');

    const [fileLogs, setFileLogs] = useState([]);
    const [filesLoading, setFilesLoading] = useState(true);
    const [typeFilter, setTypeFilter] = useState('');
    const [viewingFile, setViewingFile] = useState(null);
    const [fileContent, setFileContent] = useState('');
    const [fileContentLoading, setFileContentLoading] = useState(false);

    const [selectedFiles, setSelectedFiles] = useState([]);
    const [fileBulkAction, setFileBulkAction] = useState('');
    const [fileBulkConfirmOpen, setFileBulkConfirmOpen] = useState(false);
    const [fileBulkDeleting, setFileBulkDeleting] = useState(false);
    const [deleteFileTarget, setDeleteFileTarget] = useState(null);
    const [deletingFile, setDeletingFile] = useState(false);
    const [fileNotice, setFileNotice] = useState(null);
    const [filesPage, setFilesPage] = useState(1);
    const filesPerPage = 10;

    const fileKey = (f) => `${f.type}:${f.id}`;
    const paginatedFileLogs = fileLogs.slice((filesPage - 1) * filesPerPage, filesPage * filesPerPage);
    const allFilesOnPageSelected = paginatedFileLogs.length > 0 && paginatedFileLogs.every((f) => selectedFiles.includes(fileKey(f)));

    const toggleSelectAllFilesOnPage = (checked) => {
        const pageKeys = paginatedFileLogs.map(fileKey);
        if (checked) {
            setSelectedFiles((prev) => Array.from(new Set([...prev, ...pageKeys])));
        } else {
            setSelectedFiles((prev) => prev.filter((k) => !pageKeys.includes(k)));
        }
    };

    const toggleSelectFile = (f) => {
        const k = fileKey(f);
        setSelectedFiles((prev) => (prev.includes(k) ? prev.filter((x) => x !== k) : [...prev, k]));
    };

    const handleDeleteSingleFile = async () => {
        if (!deleteFileTarget) return;
        setDeletingFile(true);
        try {
            const res = await fetch(`${restUrl}logs/files/${encodeURIComponent(deleteFileTarget.type)}/${encodeURIComponent(deleteFileTarget.id)}`, {
                method: 'DELETE',
                headers: { 'X-WP-Nonce': nonce },
            });
            const data = await res.json();
            if (!res.ok) {
                throw new Error(data.message || `HTTP ${res.status}`);
            }
            setFileNotice({ status: 'success', message: sprintf(__('Deleted log file %s.', 'wp-backup-migrator'), deleteFileTarget.filename) });
            setDeleteFileTarget(null);
            fetchFileLogs(typeFilter);
        } catch (err) {
            setFileNotice({ status: 'error', message: err.message });
        } finally {
            setDeletingFile(false);
        }
    };

    const handleBulkDeleteFiles = async () => {
        setFileBulkDeleting(true);
        try {
            const items = selectedFiles.map((k) => {
                const idx = k.indexOf(':');
                return { type: k.substring(0, idx), id: k.substring(idx + 1) };
            });
            const res = await fetch(`${restUrl}logs/files/bulk-delete`, {
                method: 'POST',
                headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
                body: JSON.stringify({ items }),
            });
            const data = await res.json();
            if (!res.ok) {
                throw new Error(data.message || `HTTP ${res.status}`);
            }
            setFileBulkConfirmOpen(false);
            setSelectedFiles([]);
            setFileBulkAction('');
            setFilesPage(1);
            setFileNotice({
                status: data.failed_count > 0 ? 'warning' : 'success',
                message: sprintf(
                    __('Deleted %d log file(s).%s', 'wp-backup-migrator'),
                    data.deleted_count || 0,
                    data.failed_count > 0 ? sprintf(__(' (%d skipped/active)', 'wp-backup-migrator'), data.failed_count) : ''
                ),
            });
            fetchFileLogs(typeFilter);
        } catch (err) {
            setFileNotice({ status: 'error', message: err.message });
        } finally {
            setFileBulkDeleting(false);
        }
    };

    const appData = window.wbmData || {};
    const restUrl = appData.restUrl || '/wp-json/wp-backup-migrator/v1/';
    const nonce = appData.nonce || '';

    const fetchFileLogs = async (opType = '') => {
        setFilesLoading(true);
        try {
            const query = opType ? `?type=${encodeURIComponent(opType)}` : '';
            const res = await fetch(`${restUrl}logs/files${query}`, {
                headers: { 'X-WP-Nonce': nonce },
            });
            if (res.ok) {
                const data = await res.json();
                setFileLogs(data.files || []);
            }
        } catch (err) {
            // Keep UI functional even if file listing fails
        } finally {
            setFilesLoading(false);
        }
    };

    const handleViewFile = async (file) => {
        setViewingFile(file);
        setFileContent('');
        setFileContentLoading(true);
        try {
            const res = await fetch(`${restUrl}logs/files/${encodeURIComponent(file.type)}/${encodeURIComponent(file.id)}`, {
                headers: { 'X-WP-Nonce': nonce },
            });
            const data = await res.json();
            if (!res.ok) {
                throw new Error(data.message || `HTTP ${res.status}`);
            }
            setFileContent(data.content || '');
        } catch (err) {
            setFileContent(`Failed to load log file: ${err.message}`);
        } finally {
            setFileContentLoading(false);
        }
    };

    const formatBytes = (bytes) => {
        if (!bytes) return '0 B';
        const k = 1024;
        const sizes = ['B', 'KB', 'MB', 'GB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
    };

    const fetchLogs = async (jobId = '', page = 1) => {
        setLoading(true);
        setError(null);
        try {
            const offset = (page - 1) * dbPerPage;
            const params = new URLSearchParams();
            params.set('limit', String(dbPerPage));
            params.set('offset', String(offset));
            if (jobId) params.set('job_id', jobId);
            const res = await fetch(`${restUrl}logs?${params.toString()}`, {
                headers: { 'X-WP-Nonce': nonce },
            });
            if (!res.ok) {
                throw new Error(`HTTP ${res.status}: ${res.statusText}`);
            }
            const data = await res.json();
            setLogs(data.logs || []);
            setTotalDbLogs(data.total_count ?? (data.logs ? data.logs.length : 0));
            setDbPage(page);
        } catch (err) {
            setError(err.message);
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        fetchLogs(jobIdFilter, 1);
        fetchFileLogs(typeFilter);
    }, []);

    const handleFilterSubmit = (e) => {
        if (e && e.preventDefault) e.preventDefault();
        fetchLogs(jobIdFilter, 1);
    };

    const getLevelBadgeClass = (level) => {
        switch (level) {
            case 'error': return 'wbm-badge-failed';
            case 'warning': return 'wbm-badge-partial';
            case 'debug': return 'wbm-badge-queued';
            default: return 'wbm-badge-completed';
        }
    };

    return (
        <div className="wbm-logs-view">
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '20px', flexWrap: 'wrap', gap: '12px' }}>
                <SegmentedTabs
                    tabs={[
                        { id: 'files', label: __('Operation Log Files', 'wp-backup-migrator'), count: fileLogs.length },
                        { id: 'database', label: __('Database Activity Logs', 'wp-backup-migrator'), count: totalDbLogs },
                    ]}
                    activeTab={activeTab}
                    onChange={setActiveTab}
                />
                <Button isSecondary onClick={() => { fetchLogs(jobIdFilter, dbPage); fetchFileLogs(typeFilter); }} disabled={loading || filesLoading}>
                    {__('Refresh Logs', 'wp-backup-migrator')}
                </Button>
            </div>

            {error && (
                <div style={{ marginBottom: '16px' }}>
                    <Notice status="error" onRemove={() => setError(null)}>
                        <p>{error}</p>
                    </Notice>
                </div>
            )}

            {/* Operation Log Files Card */}
            {activeTab === 'files' && (
            <Card className="wbm-card">
                <CardHeader style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', flexWrap: 'wrap', gap: '8px' }}>
                    <strong>{__('Operation Log Files', 'wp-backup-migrator')}</strong>
                    <div style={{ display: 'flex', gap: '6px', alignItems: 'center' }}>
                        {[
                            { value: '', label: __('All', 'wp-backup-migrator') },
                            { value: 'backup', label: __('Backup', 'wp-backup-migrator') },
                            { value: 'restore', label: __('Restore', 'wp-backup-migrator') },
                            { value: 'installer', label: __('Installer', 'wp-backup-migrator') },
                        ].map((opt) => (
                            <Button
                                key={opt.value || 'all'}
                                isSmall
                                isPrimary={typeFilter === opt.value}
                                isSecondary={typeFilter !== opt.value}
                                onClick={() => { setTypeFilter(opt.value); setFilesPage(1); setSelectedFiles([]); fetchFileLogs(opt.value); }}
                            >
                                {opt.label}
                            </Button>
                        ))}
                    </div>
                </CardHeader>
                <CardBody>
                    {fileNotice && (
                        <div style={{ marginBottom: '12px' }}>
                            <Notice status={fileNotice.status} isDismissible={true} onRemove={() => setFileNotice(null)}>
                                <p>{fileNotice.message}</p>
                            </Notice>
                        </div>
                    )}
                    {filesLoading ? (
                        <div style={{ textAlign: 'center', padding: '16px' }}>
                            <Spinner />
                        </div>
                    ) : fileLogs.length > 0 ? (
                        <>
                        <BulkActionBar
                            selectedCount={selectedFiles.length}
                            bulkAction={fileBulkAction}
                            onBulkActionChange={setFileBulkAction}
                            onApply={() => { if (fileBulkAction === 'delete' && selectedFiles.length > 0) setFileBulkConfirmOpen(true); }}
                            applying={fileBulkDeleting}
                        />
                        <div className="wbm-table-scroll">
                        <table className="wbm-table" style={{ width: '100%', borderCollapse: 'collapse', textAlign: 'left', fontSize: '12px' }}>
                            <thead>
                                <tr style={{ borderBottom: '1px solid var(--wbm-border)' }}>
                                    <th style={{ padding: '8px', width: '32px' }}>
                                        <input
                                            type="checkbox"
                                            checked={allFilesOnPageSelected}
                                            onChange={(e) => toggleSelectAllFilesOnPage(e.target.checked)}
                                            aria-label={__('Select all log files on this page', 'wp-backup-migrator')}
                                        />
                                    </th>
                                    <th style={{ padding: '8px' }}>{__('Operation', 'wp-backup-migrator')}</th>
                                    <th style={{ padding: '8px' }}>{__('Identifier', 'wp-backup-migrator')}</th>
                                    <th style={{ padding: '8px' }}>{__('Log File', 'wp-backup-migrator')}</th>
                                    <th style={{ padding: '8px' }}>{__('Size', 'wp-backup-migrator')}</th>
                                    <th style={{ padding: '8px' }}>{__('Modified (UTC)', 'wp-backup-migrator')}</th>
                                    <th style={{ padding: '8px', textAlign: 'right' }}>{__('Actions', 'wp-backup-migrator')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {paginatedFileLogs.map((file) => (
                                    <tr key={`${file.type}-${file.id}`} style={{ borderBottom: '1px solid var(--wbm-border)' }}>
                                        <td style={{ padding: '8px' }}>
                                            <input
                                                type="checkbox"
                                                checked={selectedFiles.includes(fileKey(file))}
                                                onChange={() => toggleSelectFile(file)}
                                                aria-label={sprintf(__('Select %s', 'wp-backup-migrator'), file.filename)}
                                            />
                                        </td>
                                        <td style={{ padding: '8px' }}>
                                            <span className="wbm-tag">{file.type.toUpperCase()}</span>
                                        </td>
                                        <td style={{ padding: '8px', fontFamily: 'monospace', color: 'var(--wbm-primary)' }}>{file.id}</td>
                                        <td style={{ padding: '8px', fontFamily: 'monospace' }}>{file.filename}</td>
                                        <td style={{ padding: '8px' }}>{formatBytes(file.size_bytes)}</td>
                                        <td style={{ padding: '8px', color: 'var(--wbm-text-muted)' }}>{file.modified_at}</td>
                                        <td style={{ padding: '8px', textAlign: 'right', whiteSpace: 'nowrap' }}>
                                            <div style={{ display: 'inline-flex', gap: '6px' }}>
                                                <Button isSmall isSecondary onClick={() => handleViewFile(file)}>
                                                    {__('View Log', 'wp-backup-migrator')}
                                                </Button>
                                                <Button
                                                    isSmall
                                                    isSecondary
                                                    href={`${restUrl}logs/files/${encodeURIComponent(file.type)}/${encodeURIComponent(file.id)}/download?_wpnonce=${encodeURIComponent(nonce)}`}
                                                    target="_blank"
                                                >
                                                    {__('Download (.log)', 'wp-backup-migrator')}
                                                </Button>
                                                <Button
                                                    isSmall
                                                    isDestructive
                                                    onClick={() => setDeleteFileTarget(file)}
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
                            currentPage={filesPage}
                            totalItems={fileLogs.length}
                            perPage={filesPerPage}
                            onPageChange={setFilesPage}
                        />
                        </>
                    ) : (
                        <EmptyState
                            title={__('No operation log files found', 'wp-backup-migrator')}
                            description={__('Log files for backups, restores, and migrations will appear here once operations run.', 'wp-backup-migrator')}
                        />
                    )}
                </CardBody>
            </Card>
            )}

            {viewingFile && (
                <Modal
                    title={sprintf(__('Log File: %s (%s)', 'wp-backup-migrator'), viewingFile.filename, viewingFile.type.toUpperCase())}
                    onRequestClose={() => setViewingFile(null)}
                    style={{ maxWidth: '820px', width: '95%' }}
                >
                    {fileContentLoading ? (
                        <div style={{ textAlign: 'center', padding: '24px' }}>
                            <Spinner />
                        </div>
                    ) : (
                        <pre className="wbm-log-viewer-pre">
                            {fileContent || __('(Log file is empty)', 'wp-backup-migrator')}
                        </pre>
                    )}
                    <div style={{ display: 'flex', justifyContent: 'flex-end', gap: '8px', marginTop: '16px' }}>
                        <Button
                            isSecondary
                            href={`${restUrl}logs/files/${encodeURIComponent(viewingFile.type)}/${encodeURIComponent(viewingFile.id)}/download?_wpnonce=${encodeURIComponent(nonce)}`}
                            target="_blank"
                        >
                            {__('Download (.log)', 'wp-backup-migrator')}
                        </Button>
                        <Button isPrimary onClick={() => setViewingFile(null)}>
                            {__('Close', 'wp-backup-migrator')}
                        </Button>
                    </div>
                </Modal>
            )}

            {activeTab === 'database' && (
            <Card className="wbm-card">
                <CardHeader style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
                    <form onSubmit={handleFilterSubmit} style={{ display: 'flex', gap: '8px', alignItems: 'center' }}>
                        <TextControl
                            placeholder={__('Filter by Job ID...', 'wp-backup-migrator')}
                            value={jobIdFilter}
                            onChange={setJobIdFilter}
                            style={{ margin: 0 }}
                        />
                        <Button isSecondary type="submit">{__('Filter', 'wp-backup-migrator')}</Button>
                        {jobIdFilter && (
                            <Button isTertiary onClick={() => { setJobIdFilter(''); fetchLogs('', 1); }}>
                                {__('Clear', 'wp-backup-migrator')}
                            </Button>
                        )}
                    </form>
                    <span style={{ fontSize: '13px', color: 'var(--wbm-text-muted)' }}>
                        {sprintf(__('Showing %d of %d log entries', 'wp-backup-migrator'), logs.length, totalDbLogs)}
                    </span>
                </CardHeader>
                <CardBody>
                    {loading ? (
                        <div style={{ textAlign: 'center', padding: '24px' }}>
                            <Spinner />
                            <p>{__('Loading logs...', 'wp-backup-migrator')}</p>
                        </div>
                    ) : logs.length > 0 ? (
                        <>
                        <table className="wbm-table" style={{ width: '100%', borderCollapse: 'collapse', textAlign: 'left', fontSize: '12px' }}>
                            <thead>
                                <tr style={{ borderBottom: '1px solid var(--wbm-border)' }}>
                                    <th style={{ padding: '8px' }}>{__('Timestamp', 'wp-backup-migrator')}</th>
                                    <th style={{ padding: '8px' }}>{__('Level', 'wp-backup-migrator')}</th>
                                    <th style={{ padding: '8px' }}>{__('Stage', 'wp-backup-migrator')}</th>
                                    <th style={{ padding: '8px' }}>{__('Job ID', 'wp-backup-migrator')}</th>
                                    <th style={{ padding: '8px' }}>{__('Message', 'wp-backup-migrator')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {logs.map((log) => (
                                    <tr key={log.id} style={{ borderBottom: '1px solid var(--wbm-border)' }}>
                                        <td style={{ padding: '8px', whiteSpace: 'nowrap', color: 'var(--wbm-text-muted)' }}>{log.created_at}</td>
                                        <td style={{ padding: '8px' }}>
                                            <span className={`wbm-badge ${getLevelBadgeClass(log.level)}`}>
                                                {log.level.toUpperCase()}
                                            </span>
                                        </td>
                                        <td style={{ padding: '8px', color: 'var(--wbm-text-secondary)' }}>{log.stage || '—'}</td>
                                        <td style={{ padding: '8px', fontFamily: 'monospace', color: 'var(--wbm-primary)' }}>
                                            {log.job_id ? log.job_id.substring(0, 8) + '...' : '—'}
                                        </td>
                                        <td style={{ padding: '8px', fontFamily: 'monospace' }}>{log.message}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                        <PaginationBar
                            currentPage={dbPage}
                            totalItems={totalDbLogs}
                            perPage={dbPerPage}
                            onPageChange={(p) => fetchLogs(jobIdFilter, p)}
                        />
                        </>
                    ) : (
                        <EmptyState
                            title={__('No activity log entries found', 'wp-backup-migrator')}
                            description={__('Database log events will appear here when jobs or system checks execute.', 'wp-backup-migrator')}
                        />
                    )}
                </CardBody>
            </Card>
            )}

            {/* Delete Single Log File Modal */}
            <ConfirmationDialog
                isOpen={!!deleteFileTarget}
                title={__('Delete Log File', 'wp-backup-migrator')}
                message={deleteFileTarget ? sprintf(__('Are you sure you want to delete log file "%s"?', 'wp-backup-migrator'), deleteFileTarget.filename) : ''}
                confirmLabel={__('Delete', 'wp-backup-migrator')}
                isDestructive
                isBusy={deletingFile}
                onConfirm={handleDeleteSingleFile}
                onCancel={() => setDeleteFileTarget(null)}
            />

            {/* Bulk Delete Log Files Modal */}
            <ConfirmationDialog
                isOpen={fileBulkConfirmOpen}
                title={__('Delete Selected Log Files', 'wp-backup-migrator')}
                message={sprintf(__('Are you sure you want to delete %d selected log file(s)? Active job logs will be protected.', 'wp-backup-migrator'), selectedFiles.length)}
                confirmLabel={__('Delete Selected', 'wp-backup-migrator')}
                isDestructive
                isBusy={fileBulkDeleting}
                onConfirm={handleBulkDeleteFiles}
                onCancel={() => setFileBulkConfirmOpen(false)}
            />
        </div>
    );
}
