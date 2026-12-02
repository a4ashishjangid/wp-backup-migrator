import { useState, useEffect } from '@wordpress/element';
import {
    Card,
    CardHeader,
    CardBody,
    Notice,
    Button,
    CheckboxControl,
    Spinner,
    ProgressBar,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import LoadingState from '../components/LoadingState';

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

export default function DatabaseView() {
    const [loadingTables, setLoadingTables] = useState(true);
    const [tables, setTables] = useState([]);
    const [summary, setSummary] = useState(null);
    const [selectedTables, setSelectedTables] = useState([]);
    const [exporting, setExporting] = useState(false);
    const [exportResult, setExportResult] = useState(null);
    const [error, setError] = useState(null);

    const restUrl = window.wbmData?.restUrl;
    const nonce = window.wbmData?.nonce;

    const fetchTables = async () => {
        setLoadingTables(true);
        setError(null);

        if (!restUrl) {
            setError(__('REST API configuration is missing.', 'wp-backup-migrator'));
            setLoadingTables(false);
            return;
        }

        try {
            const res = await fetch(restUrl + 'database/tables', {
                headers: {
                    'X-WP-Nonce': nonce || '',
                },
            });

            if (!res.ok) {
                throw new Error(__('Failed to discover database tables (HTTP ' + res.status + ')', 'wp-backup-migrator'));
            }

            const data = await res.json();
            setTables(data.tables || []);
            setSummary(data.summary || null);

            // Default selection: select all non-view tables.
            const initialSelected = (data.tables || [])
                .filter((t) => !t.is_view)
                .map((t) => t.name);
            setSelectedTables(initialSelected);
        } catch (err) {
            setError(err.message || __('Error loading database tables.', 'wp-backup-migrator'));
        } finally {
            setLoadingTables(false);
        }
    };

    useEffect(() => {
        fetchTables();
    }, []);

    const toggleTable = (tableName) => {
        setSelectedTables((prev) =>
            prev.includes(tableName) ? prev.filter((t) => t !== tableName) : [...prev, tableName]
        );
    };

    const selectAll = () => {
        const allBaseTables = tables.filter((t) => !t.is_view).map((t) => t.name);
        setSelectedTables(allBaseTables);
    };

    const deselectAll = () => {
        setSelectedTables([]);
    };

    const selectCoreOnly = () => {
        const coreTables = tables.filter((t) => t.is_core && !t.is_view).map((t) => t.name);
        setSelectedTables(coreTables);
    };

    const handleStartExport = async () => {
        if (selectedTables.length === 0) {
            setError(__('Please select at least one database table to export.', 'wp-backup-migrator'));
            return;
        }

        setExporting(true);
        setError(null);
        setExportResult(null);

        try {
            // 1. Initial Slice / Start Export
            const startRes = await fetch(restUrl + 'database/export/start', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce || '',
                },
                body: JSON.stringify({
                    tables: selectedTables,
                    budget_seconds: 15.0,
                }),
            });

            if (!startRes.ok) {
                const errJson = await startRes.json().catch(() => ({}));
                throw new Error(errJson.message || __('Failed to start export (HTTP ' + startRes.status + ')', 'wp-backup-migrator'));
            }

            let currentData = await startRes.json();
            setExportResult(currentData);

            let currentStatus = currentData.status;
            const token = currentData.token;

            // 2. Client-driven Slicing Loop
            while (currentStatus === 'exporting') {
                const sliceRes = await fetch(restUrl + 'database/export/slice', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-WP-Nonce': nonce || '',
                    },
                    body: JSON.stringify({
                        token: token,
                        budget_seconds: 15.0,
                    }),
                });

                if (!sliceRes.ok) {
                    const sliceErr = await sliceRes.json().catch(() => ({}));
                    throw new Error(sliceErr.message || __('Database export slice failed (HTTP ' + sliceRes.status + ')', 'wp-backup-migrator'));
                }

                currentData = await sliceRes.json();
                setExportResult(currentData);
                currentStatus = currentData.status;

                if (currentStatus === 'completed' || currentStatus === 'partial' || currentStatus === 'failed') {
                    break;
                }
            }
        } catch (err) {
            setError(err.message || __('An error occurred during database export.', 'wp-backup-migrator'));
        } finally {
            setExporting(false);
        }
    };

    if (loadingTables) {
        return <LoadingState message={__('Discovering WordPress database tables and metrics...', 'wp-backup-migrator')} />;
    }

    const progressPercent = exportResult && exportResult.total_tables > 0
        ? Math.round((exportResult.completed_tables / exportResult.total_tables) * 100)
        : 0;

    return (
        <div className="wbm-database-view">
            <div className="wbm-view-header">
                <h2>{__('Database Export Engine', 'wp-backup-migrator')}</h2>
                <p className="wbm-view-description">
                    {__(
                        'Discover, select, and export WordPress database tables into streaming SQL format with foreign key safety, character set preservation, and time-sliced chunking.',
                        'wp-backup-migrator'
                    )}
                </p>
            </div>

            {/* Error Notice */}
            {error && (
                <Notice status="error" isDismissible={false} className="wbm-notice">
                    <p>
                        <strong>{__('Database Error:', 'wp-backup-migrator')}</strong> {error}
                    </p>
                    <Button isSecondary onClick={fetchTables} disabled={exporting} style={{ marginTop: '8px' }}>
                        {__('Reload Tables', 'wp-backup-migrator')}
                    </Button>
                </Notice>
            )}

            {/* Export Progress Notice */}
            {exporting && (
                <Notice status="info" isDismissible={false} className="wbm-notice">
                    <div style={{ display: 'flex', alignItems: 'center', gap: '10px' }}>
                        <Spinner />
                        <span>
                            <strong>{__('Exporting database...', 'wp-backup-migrator')}</strong>{' '}
                            {exportResult?.phase === 'schema'
                                ? __('Exporting table creation definitions (DROP / CREATE TABLE)...', 'wp-backup-migrator')
                                : sprintf(
                                      __('Streaming data for `%s` (%d of %d tables)...', 'wp-backup-migrator'),
                                      exportResult?.current_table || '',
                                      (exportResult?.completed_tables || 0) + 1,
                                      exportResult?.total_tables || 0
                                  )}
                        </span>
                    </div>
                </Notice>
            )}

            {!exporting && exportResult?.status === 'completed' && (
                <Notice status="success" isDismissible={false} className="wbm-notice">
                    <p>
                        <strong>{__('Database Export Completed Successfully!', 'wp-backup-migrator')}</strong>{' '}
                        {sprintf(
                            __('Exported %d tables (%s rows) in %s seconds. SQL size: %s.', 'wp-backup-migrator'),
                            exportResult.total_tables,
                            exportResult.total_rows_exported?.toLocaleString() || 0,
                            exportResult.elapsed_seconds,
                            formatBytes(exportResult.file_size_bytes)
                        )}
                    </p>
                    <div style={{ marginTop: '10px' }}>
                        <Button
                            isPrimary
                            href={`${restUrl}database/export/download?token=${exportResult.token}&_wpnonce=${encodeURIComponent(nonce || '')}`}
                            target="_blank"
                            rel="noopener noreferrer"
                        >
                            {__('Download SQL File', 'wp-backup-migrator')}
                        </Button>
                    </div>
                </Notice>
            )}

            {/* Main Grid: Table Selection & Live Export Status */}
            <div className="wbm-database-grid">
                {/* Column 1: Table Discovery & Selection */}
                <Card className="wbm-card">
                    <CardHeader>
                        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', width: '100%' }}>
                            <h3>{__('Database Tables Selection', 'wp-backup-migrator')}</h3>
                            <span className="wbm-badge wbm-badge-info">
                                {sprintf(__('%d selected', 'wp-backup-migrator'), selectedTables.length)}
                            </span>
                        </div>
                    </CardHeader>
                    <CardBody>
                        {/* Bulk Selection Actions */}
                        <div className="wbm-table-actions">
                            <Button isLink onClick={selectAll} disabled={exporting}>
                                {__('Select All', 'wp-backup-migrator')}
                            </Button>
                            <span className="wbm-action-sep">|</span>
                            <Button isLink onClick={selectCoreOnly} disabled={exporting}>
                                {__('Core Tables Only', 'wp-backup-migrator')}
                            </Button>
                            <span className="wbm-action-sep">|</span>
                            <Button isLink onClick={deselectAll} disabled={exporting}>
                                {__('Deselect All', 'wp-backup-migrator')}
                            </Button>
                        </div>

                        {/* Scrollable Table List */}
                        <div className="wbm-table-list-container">
                            {tables.map((t) => (
                                <div
                                    key={t.name}
                                    className={`wbm-table-item ${selectedTables.includes(t.name) ? 'is-selected' : ''}`}
                                    onClick={() => !exporting && !t.is_view && toggleTable(t.name)}
                                >
                                    <div className="wbm-table-item-header">
                                        <CheckboxControl
                                            label={<strong>{t.name}</strong>}
                                            checked={selectedTables.includes(t.name)}
                                            onChange={() => toggleTable(t.name)}
                                            disabled={exporting || t.is_view}
                                        />
                                        <span className={`wbm-badge ${t.is_core ? 'wbm-badge-core' : t.is_view ? 'wbm-badge-view' : 'wbm-badge-custom'}`}>
                                            {t.is_core ? __('Core', 'wp-backup-migrator') : t.is_view ? __('View', 'wp-backup-migrator') : __('Custom', 'wp-backup-migrator')}
                                        </span>
                                    </div>
                                    <div className="wbm-table-item-meta">
                                        <span>{sprintf(__('~%s rows', 'wp-backup-migrator'), t.rows_estimated?.toLocaleString() || 0)}</span>
                                        <span>•</span>
                                        <span>{formatBytes(t.total_size_bytes)}</span>
                                        {t.engine && (
                                            <>
                                                <span>•</span>
                                                <span>{t.engine}</span>
                                            </>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>

                        <Button
                            isPrimary
                            isBusy={exporting}
                            disabled={exporting || selectedTables.length === 0}
                            onClick={handleStartExport}
                            style={{ width: '100%', justifyContent: 'center', marginTop: '16px' }}
                        >
                            {exporting
                                ? __('Exporting Selected Tables...', 'wp-backup-migrator')
                                : sprintf(__('Export Selected Tables (%d)', 'wp-backup-migrator'), selectedTables.length)}
                        </Button>
                    </CardBody>
                </Card>

                {/* Column 2: Export Metrics & Progress Card */}
                <Card className="wbm-card">
                    <CardHeader>
                        <h3>{__('Database Overview & Live Progress', 'wp-backup-migrator')}</h3>
                    </CardHeader>
                    <CardBody>
                        {/* Summary Overview */}
                        {summary && (
                            <div className="wbm-db-summary-box">
                                <div className="wbm-summary-stat">
                                    <span className="wbm-stat-label">{__('Total Tables:', 'wp-backup-migrator')}</span>
                                    <span className="wbm-stat-value">{summary.total_tables}</span>
                                </div>
                                <div className="wbm-summary-stat">
                                    <span className="wbm-stat-label">{__('Core WordPress Tables:', 'wp-backup-migrator')}</span>
                                    <span className="wbm-stat-value">{summary.core_tables_count}</span>
                                </div>
                                <div className="wbm-summary-stat">
                                    <span className="wbm-stat-label">{__('Custom / Plugin Tables:', 'wp-backup-migrator')}</span>
                                    <span className="wbm-stat-value">{summary.custom_tables_count}</span>
                                </div>
                                <div className="wbm-summary-stat">
                                    <span className="wbm-stat-label">{__('Estimated Total Size:', 'wp-backup-migrator')}</span>
                                    <span className="wbm-stat-value">{formatBytes(summary.total_size_bytes)}</span>
                                </div>
                            </div>
                        )}

                        {/* Live Export Metrics */}
                        {exportResult && (
                            <div className="wbm-export-progress-section" style={{ marginTop: '20px' }}>
                                <h4>{__('Active Export Progress', 'wp-backup-migrator')}</h4>
                                <ProgressBar value={progressPercent} />
                                <div style={{ display: 'flex', justifyContent: 'space-between', marginTop: '6px', fontSize: '12px', color: 'var(--wbm-text-muted)' }}>
                                    <span>{sprintf(__('%d%% Completed', 'wp-backup-migrator'), progressPercent)}</span>
                                    <span>
                                        {sprintf(__('%d of %d tables completed', 'wp-backup-migrator'), exportResult.completed_tables, exportResult.total_tables)}
                                    </span>
                                </div>

                                <div className="wbm-metrics-container" style={{ marginTop: '16px' }}>
                                    <div className="wbm-metric-row highlight">
                                        <span className="wbm-metric-label">{__('Current Phase:', 'wp-backup-migrator')}</span>
                                        <span className="wbm-metric-value" style={{ textTransform: 'uppercase' }}>{exportResult.phase}</span>
                                    </div>
                                    <div className="wbm-metric-row">
                                        <span className="wbm-metric-label">{__('Active Table:', 'wp-backup-migrator')}</span>
                                        <span className="wbm-metric-value">{exportResult.current_table || __('(All Complete)', 'wp-backup-migrator')}</span>
                                    </div>
                                    <div className="wbm-metric-row">
                                        <span className="wbm-metric-label">{__('Total Rows Streamed:', 'wp-backup-migrator')}</span>
                                        <span className="wbm-metric-value">{exportResult.total_rows_exported?.toLocaleString() || 0}</span>
                                    </div>
                                    <div className="wbm-metric-row">
                                        <span className="wbm-metric-label">{__('Exported SQL File Size:', 'wp-backup-migrator')}</span>
                                        <span className="wbm-metric-value">{formatBytes(exportResult.file_size_bytes)}</span>
                                    </div>
                                    <div className="wbm-metric-row">
                                        <span className="wbm-metric-label">{__('Elapsed Execution Time:', 'wp-backup-migrator')}</span>
                                        <span className="wbm-metric-value">{exportResult.elapsed_seconds}s</span>
                                    </div>
                                </div>
                            </div>
                        )}

                        {!exportResult && (
                            <div className="wbm-empty-state" style={{ marginTop: '20px' }}>
                                <p>{__('Select tables and click "Export Selected Tables" to start pure PHP streaming database export.', 'wp-backup-migrator')}</p>
                            </div>
                        )}
                    </CardBody>
                </Card>
            </div>
        </div>
    );
}
