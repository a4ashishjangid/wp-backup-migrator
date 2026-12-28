import { useState, useEffect } from '@wordpress/element';
import { Card, CardHeader, CardBody, Button, Spinner, Notice, TextControl, CheckboxControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { StatusBadge, StatCard, AccordionRow } from '../components/UiPrimitives';

function collectDirPaths(node, acc = []) {
    if (!node || node.type !== 'dir') return acc;
    acc.push(node.path);
    if (Array.isArray(node.children)) {
        node.children.forEach((child) => collectDirPaths(child, acc));
    }
    return acc;
}

function hasLargeDescendant(node) {
    if (!node) return false;
    if (node.is_large) return true;
    if (Array.isArray(node.children)) {
        return node.children.some((child) => hasLargeDescendant(child));
    }
    return false;
}

function FileTreeViewer({ tree }) {
    const [expandedPaths, setExpandedPaths] = useState({ '/': true });
    const [largeOnly, setLargeOnly] = useState(false);

    if (!tree) {
        return (
            <p style={{ margin: '12px 0 0', fontSize: '12px', color: 'var(--wbm-text-muted)' }}>
                {__('Directory tree breakdown is unavailable for this scan.', 'wp-backup-migrator')}
            </p>
        );
    }

    const togglePath = (path) => {
        setExpandedPaths((prev) => ({ ...prev, [path]: !prev[path] }));
    };

    const expandAll = () => {
        const all = {};
        collectDirPaths(tree).forEach((p) => { all[p] = true; });
        setExpandedPaths(all);
    };

    const collapseAll = () => {
        setExpandedPaths({ '/': true });
    };

    const renderNode = (node, depth = 0) => {
        if (!node) return null;
        if (largeOnly && !hasLargeDescendant(node)) return null;

        const isDir = node.type === 'dir';
        const isExpanded = !!expandedPaths[node.path];
        const hasChildren = isDir && Array.isArray(node.children) && node.children.length > 0;

        return (
            <div key={node.path}>
                <div
                    className={`wbm-file-tree-row ${isDir ? 'is-dir' : 'is-file'} ${node.is_large ? 'is-large' : ''}`}
                    onClick={isDir && hasChildren ? () => togglePath(node.path) : undefined}
                    role={isDir && hasChildren ? 'button' : undefined}
                    tabIndex={isDir && hasChildren ? 0 : undefined}
                    onKeyDown={isDir && hasChildren ? (e) => {
                        if (e.key === 'Enter' || e.key === ' ') {
                            e.preventDefault();
                            togglePath(node.path);
                        }
                    } : undefined}
                >
                    <div className="wbm-file-tree-cell-name" style={{ paddingLeft: `${depth * 18}px` }}>
                        <span className={`wbm-file-tree-caret ${isExpanded ? 'is-expanded' : ''}`} aria-hidden="true">
                            {hasChildren ? (
                                <svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                                    <polyline points="6 4 10 8 6 12" />
                                </svg>
                            ) : null}
                        </span>
                        <span className="wbm-file-tree-icon" aria-hidden="true">
                            {isDir ? (isExpanded ? '📂' : '📁') : '📄'}
                        </span>
                        <span className="wbm-file-tree-name" title={node.path}>
                            {node.name}
                        </span>
                    </div>
                    <div className="wbm-file-tree-nodes">
                        {isDir && typeof node.nodes === 'number' ? node.nodes.toLocaleString() : ''}
                    </div>
                    <div className="wbm-file-tree-size">
                        {node.size_fmt}
                    </div>
                </div>
                {isDir && isExpanded && hasChildren && (
                    <div>
                        {node.children.map((child) => renderNode(child, depth + 1))}
                    </div>
                )}
            </div>
        );
    };

    return (
        <div className="wbm-file-tree-card">
            <div className="wbm-file-tree-toolbar">
                <strong style={{ fontSize: '12px' }}>
                    {__('Directory & File Tree Breakdown', 'wp-backup-migrator')}
                </strong>
                <div style={{ display: 'flex', gap: '6px', alignItems: 'center', flexWrap: 'wrap' }}>
                    <Button isSmall isSecondary onClick={expandAll}>
                        {__('Expand All', 'wp-backup-migrator')}
                    </Button>
                    <Button isSmall isSecondary onClick={collapseAll}>
                        {__('Collapse All', 'wp-backup-migrator')}
                    </Button>
                    <Button
                        isSmall
                        isPrimary={largeOnly}
                        isSecondary={!largeOnly}
                        onClick={() => setLargeOnly((v) => !v)}
                    >
                        {largeOnly ? __('Showing Large (>= 5 MB)', 'wp-backup-migrator') : __('Large Only (>= 5 MB)', 'wp-backup-migrator')}
                    </Button>
                </div>
            </div>
            <div className="wbm-file-tree-header">
                <span>{__('Name', 'wp-backup-migrator')}</span>
                <span style={{ textAlign: 'right' }}>{__('Nodes', 'wp-backup-migrator')}</span>
                <span style={{ textAlign: 'right' }}>{__('Size', 'wp-backup-migrator')}</span>
            </div>
            <div className="wbm-file-tree-scroll">
                {renderNode(tree, 0)}
            </div>
        </div>
    );
}

export default function CreateBackupView({ onNavigate, activeJob = null }) {
    const [viewStage, setViewStage] = useState('config');

    // Configuration State
    const [name, setName] = useState('');
    const [type, setType] = useState('full');
    const [compression, setCompression] = useState('deflate');
    const [useDefaultExclusions, setUseDefaultExclusions] = useState(true);
    const [customExclusionsText, setCustomExclusionsText] = useState('');
    const [showAdvanced, setShowAdvanced] = useState(false);

    // Table selection state
    const [tables, setTables] = useState([]);
    const [selectedTables, setSelectedTables] = useState([]);
    const [loadingTables, setLoadingTables] = useState(false);

    // Scan State
    const [scanProgress, setScanProgress] = useState(0);
    const [scanStage, setScanStage] = useState('');
    const [scanResult, setScanResult] = useState(null);
    const [scanError, setScanError] = useState(null);

    // Accordion expansion state on Results screen
    const [expandedSections, setExpandedSections] = useState({
        system: false,
        wordpress: false,
        db_setup: false,
        files: false,
        size: false,
        db_archive: false,
    });

    // Job creation state
    const [isCreating, setIsCreating] = useState(false);
    const [createError, setCreateError] = useState(null);
    const [conflictJob, setConflictJob] = useState(null);
    const [activeBackupJob, setActiveBackupJob] = useState(null);

    const appData = window.wbmData || {};
    const restUrl = appData.restUrl || '/wp-json/wp-backup-migrator/v1/';
    const nonce = appData.nonce || '';

    const checkActiveJobs = async () => {
        try {
            const res = await fetch(`${restUrl}jobs?active=1`, {
                headers: { 'X-WP-Nonce': nonce },
                cache: 'no-store',
            });
            if (!res.ok) return;
            const data = await res.json();
            const jobs = data.jobs || [];
            setActiveBackupJob(jobs[0] || null);
        } catch (err) {
            // Non-critical; backend 409 check still enforces single active backup
        }
    };

    useEffect(() => {
        if (activeJob) {
            setActiveBackupJob(activeJob);
        }
        checkActiveJobs();
    }, [activeJob?.job_id, activeJob?.status]);

    useEffect(() => {
        if (!activeBackupJob) return;
        const timer = setInterval(checkActiveJobs, 4000);
        return () => clearInterval(timer);
    }, [activeBackupJob?.job_id]);

    useEffect(() => {
        if (type === 'full' || type === 'database') {
            fetchTables();
        }
    }, [type]);

    const fetchTables = async () => {
        if (tables.length > 0) return;
        setLoadingTables(true);
        try {
            const res = await fetch(`${restUrl}database/tables`, {
                headers: { 'X-WP-Nonce': nonce },
            });
            if (res.ok) {
                const data = await res.json();
                const list = data.tables || [];
                setTables(list);
                setSelectedTables(list.filter(t => !t.is_view).map(t => t.name));
            }
        } catch (err) {
            // Non-critical if table list cannot be preloaded
        } finally {
            setLoadingTables(false);
        }
    };

    const toggleSection = (key) => {
        setExpandedSections(prev => ({ ...prev, [key]: !prev[key] }));
    };

    const toggleTable = (tableName) => {
        if (selectedTables.includes(tableName)) {
            setSelectedTables(selectedTables.filter(t => t !== tableName));
        } else {
            setSelectedTables([...selectedTables, tableName]);
        }
    };

    const selectAllTables = () => setSelectedTables(tables.filter(t => !t.is_view).map(t => t.name));
    const deselectAllTables = () => setSelectedTables([]);

    const formatBytes = (bytes) => {
        if (!bytes || bytes === 0) return '0 B';
        const k = 1024;
        const sizes = ['B', 'KB', 'MB', 'GB', 'TB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
    };

    const statusLabelMap = {
        good: __('Good', 'wp-backup-migrator'),
        notice: __('Notice', 'wp-backup-migrator'),
        warning: __('Warning', 'wp-backup-migrator'),
        error: __('Error', 'wp-backup-migrator'),
    };

    const customExclusionsList = customExclusionsText
        .split('\n')
        .map(line => line.trim())
        .filter(line => line.length > 0);

    const handleRunScan = async () => {
        setViewStage('scanning');
        setScanError(null);
        setScanProgress(20);
        setScanStage(__('Checking System and PHP Requirements...', 'wp-backup-migrator'));

        const payload = {
            type,
            compression,
            use_default_exclusions: useDefaultExclusions,
            custom_exclusions: customExclusionsList,
            tables: selectedTables,
        };

        const timer1 = setTimeout(() => {
            setScanProgress(45);
            setScanStage(__('Inspecting WordPress Environment & Filesystem...', 'wp-backup-migrator'));
        }, 600);

        const timer2 = setTimeout(() => {
            setScanProgress(75);
            setScanStage(__('Inspecting Database Tables and Calculating Sizing...', 'wp-backup-migrator'));
        }, 1200);

        try {
            const res = await fetch(`${restUrl}backup/scan`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce,
                },
                body: JSON.stringify(payload),
            });

            clearTimeout(timer1);
            clearTimeout(timer2);
            setScanProgress(100);

            if (!res.ok) {
                const errData = await res.json().catch(() => ({}));
                throw new Error(errData.message || `HTTP ${res.status}: ${res.statusText}`);
            }

            const data = await res.json();
            setScanResult(data);
            setViewStage('results');

            setExpandedSections({
                system: data.setup?.system?.status !== 'good',
                wordpress: data.setup?.wordpress?.status !== 'good',
                db_setup: data.setup?.database?.status !== 'good',
                files: type !== 'database' || data.archive?.files?.status !== 'good',
                size: data.archive?.size?.status !== 'good',
                db_archive: type !== 'files' || data.archive?.database?.status !== 'good',
            });
        } catch (err) {
            clearTimeout(timer1);
            clearTimeout(timer2);
            setScanError(err.message);
        }
    };

    const handleCreateBackup = async () => {
        if (!scanResult || !scanResult.can_backup) return;

        setIsCreating(true);
        setCreateError(null);
        setConflictJob(null);

        try {
            const payload = {
                name: name.trim(),
                type,
                compression,
                use_default_exclusions: useDefaultExclusions,
                custom_exclusions: customExclusionsList,
                tables: selectedTables,
                scan_token: scanResult.scan_token,
            };

            const res = await fetch(`${restUrl}jobs/create`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce,
                },
                body: JSON.stringify(payload),
            });

            const data = await res.json().catch(() => ({}));

            if (res.status === 409) {
                setCreateError(data.message || __('Another backup or restore job is already active.', 'wp-backup-migrator'));
                setConflictJob(data.data?.active_job_id || 'active');
                setIsCreating(false);
                return;
            }

            if (!res.ok) {
                throw new Error(data.message || `HTTP ${res.status}: ${res.statusText}`);
            }

            onNavigate('backups');
        } catch (err) {
            setCreateError(err.message);
            setIsCreating(false);
        }
    };

    const scopeOptions = [
        {
            value: 'full',
            title: __('Full Site', 'wp-backup-migrator'),
            desc: __('Database tables plus all WordPress core, plugins, themes, and uploads.', 'wp-backup-migrator'),
            badge: __('Recommended', 'wp-backup-migrator'),
        },
        {
            value: 'database',
            title: __('Database Only', 'wp-backup-migrator'),
            desc: __('Fast streaming SQL export of selected database tables only.', 'wp-backup-migrator'),
        },
        {
            value: 'files',
            title: __('Files Only', 'wp-backup-migrator'),
            desc: __('WordPress filesystem archive without exporting database tables.', 'wp-backup-migrator'),
        },
    ];

    const compressionOptions = [
        {
            value: 'deflate',
            title: __('Deflate (ZIP)', 'wp-backup-migrator'),
            desc: __('Standard ZIP compression for smaller archive files.', 'wp-backup-migrator'),
        },
        {
            value: 'store',
            title: __('Store (Uncompressed)', 'wp-backup-migrator'),
            desc: __('Faster packaging with lower CPU load on shared hosts.', 'wp-backup-migrator'),
        },
    ];

    const typeLabel = scopeOptions.find(o => o.value === type)?.title || type;
    const compLabel = compressionOptions.find(o => o.value === compression)?.title || compression;

    return (
        <div className="wbm-create-backup-view">
            {/* Active Job Lockout Banner (Single Backup at a Time) */}
            {activeBackupJob && (
                <div style={{ marginBottom: '16px' }}>
                    <Notice status="warning" isDismissible={false}>
                        <p style={{ margin: '0 0 8px' }}>
                            <strong>{__('Backup Already in Progress:', 'wp-backup-migrator')}</strong>{' '}
                            {sprintf(
                                __('"%s" is currently %s (%d%%). Only one backup can run at a time.', 'wp-backup-migrator'),
                                activeBackupJob.name || activeBackupJob.job_id,
                                activeBackupJob.status,
                                activeBackupJob.progress_percent || 0
                            )}
                        </p>
                        <Button isPrimary onClick={() => onNavigate('backups')}>
                            {__('Monitor Active Backup →', 'wp-backup-migrator')}
                        </Button>
                    </Notice>
                </div>
            )}

            {/* Error & Conflict Notices */}
            {createError && (
                <div style={{ marginBottom: '16px' }}>
                    <Notice status="error" isDismissible={false}>
                        <p><strong>{__('Backup Creation Failed:', 'wp-backup-migrator')}</strong> {createError}</p>
                        {conflictJob && (
                            <div style={{ marginTop: '8px' }}>
                                <Button isPrimary onClick={() => onNavigate('backups')}>
                                    {__('Monitor Active Job in Backups List →', 'wp-backup-migrator')}
                                </Button>
                            </div>
                        )}
                    </Notice>
                </div>
            )}

            {/* STAGE 1: Configuration View */}
            {viewStage === 'config' && (
                <div className="wbm-builder-grid">
                    <div style={{ display: 'flex', flexDirection: 'column', gap: '16px' }}>
                        <Card className="wbm-card">
                            <CardHeader>
                                <strong>{__('Backup Configuration', 'wp-backup-migrator')}</strong>
                            </CardHeader>
                            <CardBody>
                                <div style={{ marginBottom: '20px' }}>
                                    <TextControl
                                        label={__('Backup Name (Optional)', 'wp-backup-migrator')}
                                        value={name}
                                        placeholder={sprintf(__('e.g. Pre-Update Backup %s', 'wp-backup-migrator'), new Date().toISOString().slice(0, 10))}
                                        onChange={setName}
                                        help={__('Leave blank to use a default timestamped package name.', 'wp-backup-migrator')}
                                    />
                                </div>

                                <div style={{ marginBottom: '20px' }}>
                                    <div className="wbm-form-label">{__('Backup Scope', 'wp-backup-migrator')}</div>
                                    <div className="wbm-option-grid" role="radiogroup" aria-label={__('Backup Scope', 'wp-backup-migrator')}>
                                        {scopeOptions.map((opt) => (
                                            <button
                                                key={opt.value}
                                                type="button"
                                                role="radio"
                                                aria-checked={type === opt.value}
                                                className={`wbm-option-card ${type === opt.value ? 'is-selected' : ''}`}
                                                onClick={() => setType(opt.value)}
                                            >
                                                <div className="wbm-option-card-header">
                                                    <span className="wbm-option-card-title">{opt.title}</span>
                                                    {opt.badge && <StatusBadge status="info" label={opt.badge} />}
                                                </div>
                                                <span className="wbm-option-card-desc">{opt.desc}</span>
                                            </button>
                                        ))}
                                    </div>
                                </div>

                                <div>
                                    <div className="wbm-form-label">{__('Archive Compression', 'wp-backup-migrator')}</div>
                                    <div className="wbm-option-grid" role="radiogroup" aria-label={__('Archive Compression', 'wp-backup-migrator')}>
                                        {compressionOptions.map((opt) => (
                                            <button
                                                key={opt.value}
                                                type="button"
                                                role="radio"
                                                aria-checked={compression === opt.value}
                                                className={`wbm-option-card ${compression === opt.value ? 'is-selected' : ''}`}
                                                onClick={() => setCompression(opt.value)}
                                            >
                                                <div className="wbm-option-card-header">
                                                    <span className="wbm-option-card-title">{opt.title}</span>
                                                </div>
                                                <span className="wbm-option-card-desc">{opt.desc}</span>
                                            </button>
                                        ))}
                                    </div>
                                </div>
                            </CardBody>
                        </Card>

                        <div className="wbm-accordion-list">
                            <AccordionRow
                                title={__('Advanced Exclusions & Database Tables', 'wp-backup-migrator')}
                                summary={__('Customize excluded paths, wildcard patterns, or individual database tables.', 'wp-backup-migrator')}
                                expanded={showAdvanced}
                                onToggle={() => setShowAdvanced(!showAdvanced)}
                            >
                                {(type === 'full' || type === 'files') && (
                                    <div style={{ marginBottom: '16px' }}>
                                        <CheckboxControl
                                            label={__('Apply Standard Exclusions (wp-content/cache, node_modules, .git, wbm-backups)', 'wp-backup-migrator')}
                                            checked={useDefaultExclusions}
                                            onChange={setUseDefaultExclusions}
                                        />
                                        <div style={{ marginTop: '10px' }}>
                                            <label className="wbm-form-label" htmlFor="wbm-custom-exclusions">
                                                {__('Custom Exclusions (One per line: directory path or *.extension wildcard)', 'wp-backup-migrator')}
                                            </label>
                                            <textarea
                                                id="wbm-custom-exclusions"
                                                rows={3}
                                                style={{ width: '100%', fontFamily: 'monospace', fontSize: '12px', padding: '8px' }}
                                                value={customExclusionsText}
                                                onChange={(e) => setCustomExclusionsText(e.target.value)}
                                            />
                                        </div>
                                    </div>
                                )}

                                {(type === 'full' || type === 'database') && (
                                    <div>
                                        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '8px' }}>
                                            <span className="wbm-form-label" style={{ margin: 0 }}>{__('Database Tables Selection', 'wp-backup-migrator')}</span>
                                            <div>
                                                <Button isSmall isTertiary onClick={selectAllTables}>{__('Select All', 'wp-backup-migrator')}</Button>
                                                {' | '}
                                                <Button isSmall isTertiary onClick={deselectAllTables}>{__('Deselect All', 'wp-backup-migrator')}</Button>
                                            </div>
                                        </div>
                                        {loadingTables ? (
                                            <Spinner />
                                        ) : (
                                            <div className="wbm-tree-box" style={{ maxHeight: '180px' }}>
                                                {tables.map(t => (
                                                    <div key={t.name} style={{ display: 'flex', alignItems: 'center', gap: '8px', padding: '3px 0' }}>
                                                        <input
                                                            type="checkbox"
                                                            id={`tbl_${t.name}`}
                                                            checked={selectedTables.includes(t.name)}
                                                            onChange={() => toggleTable(t.name)}
                                                        />
                                                        <label htmlFor={`tbl_${t.name}`} className="wbm-tabular" style={{ fontSize: '12px', fontFamily: 'monospace' }}>
                                                            {t.name} {t.is_core ? '(core)' : ''} — {t.rows || 0} rows ({formatBytes(t.total_size_bytes || 0)})
                                                        </label>
                                                    </div>
                                                ))}
                                            </div>
                                        )}
                                    </div>
                                )}
                            </AccordionRow>
                        </div>
                    </div>

                    {/* Contextual Sticky Summary Panel */}
                    <Card className="wbm-card" style={{ position: 'sticky', top: '44px' }}>
                        <CardHeader>
                            <strong>{__('Configuration Summary', 'wp-backup-migrator')}</strong>
                        </CardHeader>
                        <CardBody>
                            <div className="wbm-metrics-container" style={{ marginBottom: '16px' }}>
                                <div className="wbm-metric-row">
                                    <span className="wbm-metric-label">{__('Package Name', 'wp-backup-migrator')}</span>
                                    <span className="wbm-metric-value">{name.trim() || __('Auto Timestamp', 'wp-backup-migrator')}</span>
                                </div>
                                <div className="wbm-metric-row">
                                    <span className="wbm-metric-label">{__('Scope', 'wp-backup-migrator')}</span>
                                    <span className="wbm-metric-value">{typeLabel}</span>
                                </div>
                                <div className="wbm-metric-row">
                                    <span className="wbm-metric-label">{__('Compression', 'wp-backup-migrator')}</span>
                                    <span className="wbm-metric-value">{compLabel}</span>
                                </div>
                                {(type === 'full' || type === 'files') && (
                                    <div className="wbm-metric-row">
                                        <span className="wbm-metric-label">{__('Exclusions', 'wp-backup-migrator')}</span>
                                        <span className="wbm-metric-value wbm-tabular">
                                            {useDefaultExclusions ? __('Standard', 'wp-backup-migrator') : __('None', 'wp-backup-migrator')}
                                            {customExclusionsList.length > 0 ? ` + ${customExclusionsList.length}` : ''}
                                        </span>
                                    </div>
                                )}
                                {(type === 'full' || type === 'database') && (
                                    <div className="wbm-metric-row">
                                        <span className="wbm-metric-label">{__('Selected Tables', 'wp-backup-migrator')}</span>
                                        <span className="wbm-metric-value wbm-tabular">
                                            {loadingTables ? '...' : `${selectedTables.length} / ${tables.length}`}
                                        </span>
                                    </div>
                                )}
                            </div>

                            <Button
                                isPrimary
                                onClick={handleRunScan}
                                disabled={!!activeBackupJob}
                                style={{ width: '100%', justifyContent: 'center', padding: '10px 16px', height: 'auto' }}
                            >
                                {activeBackupJob ? __('Backup In Progress', 'wp-backup-migrator') : __('Run Pre-Backup Scan', 'wp-backup-migrator')}
                            </Button>
                            <p style={{ margin: '10px 0 0', fontSize: '12px', color: 'var(--wbm-text-muted)', textAlign: 'center' }}>
                                {__('Scanning inspects readiness and sizing without starting a backup.', 'wp-backup-migrator')}
                            </p>
                        </CardBody>
                    </Card>
                </div>
            )}

            {/* STAGE 2: Scanning in Progress */}
            {viewStage === 'scanning' && (
                <Card className="wbm-card">
                    <CardHeader>
                        <strong>{__('Pre-Backup System & Environment Scan', 'wp-backup-migrator')}</strong>
                    </CardHeader>
                    <CardBody>
                        {scanError ? (
                            <Notice status="error" isDismissible={false}>
                                <p>{scanError}</p>
                                <div style={{ marginTop: '12px', display: 'flex', gap: '8px' }}>
                                    <Button isPrimary onClick={handleRunScan}>{__('Retry Scan', 'wp-backup-migrator')}</Button>
                                    <Button isSecondary onClick={() => setViewStage('config')}>{__('Back to Options', 'wp-backup-migrator')}</Button>
                                </div>
                            </Notice>
                        ) : (
                            <div style={{ textAlign: 'center', padding: '40px 20px', maxWidth: '540px', margin: 'auto' }}>
                                <Spinner />
                                <h3 style={{ margin: '16px 0 8px', fontSize: '16px' }}>{scanStage}</h3>
                                <p style={{ color: 'var(--wbm-text-muted)', fontSize: '13px', margin: '0 0 20px' }}>
                                    {__('Inspecting PHP capabilities, WordPress paths, database tables, and filesystem capacity...', 'wp-backup-migrator')}
                                </p>
                                <div style={{ background: 'var(--wbm-border)', borderRadius: '999px', height: '8px', overflow: 'hidden' }}>
                                    <div
                                        style={{
                                            background: 'var(--wbm-primary)',
                                            height: '100%',
                                            width: `${scanProgress}%`,
                                            transition: 'width 0.4s ease',
                                        }}
                                    />
                                </div>
                            </div>
                        )}
                    </CardBody>
                </Card>
            )}

            {/* STAGE 3: Scan Results Screen */}
            {viewStage === 'results' && scanResult && (
                <div>
                    {/* Readiness Header Bar */}
                    <Card className="wbm-card" style={{ marginBottom: '16px' }}>
                        <CardBody>
                            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '16px', flexWrap: 'wrap' }}>
                                <div style={{ display: 'flex', alignItems: 'center', gap: '12px', flexWrap: 'wrap' }}>
                                    <StatusBadge
                                        status={scanResult.can_backup ? scanResult.overall_status : 'error'}
                                        label={
                                            !scanResult.can_backup
                                                ? __('Blocked by Critical Issues', 'wp-backup-migrator')
                                                : scanResult.overall_status === 'good'
                                                    ? __('System Ready', 'wp-backup-migrator')
                                                    : __('Ready with Advisories', 'wp-backup-migrator')
                                        }
                                    />
                                    <span className="wbm-tabular" style={{ fontSize: '13px', color: 'var(--wbm-text-muted)' }}>
                                        {sprintf(__('Scan completed in %ss', 'wp-backup-migrator'), scanResult.scan_duration_seconds)}
                                    </span>
                                </div>

                                <div style={{ display: 'flex', gap: '8px', flexWrap: 'wrap' }}>
                                    <Button isSecondary onClick={() => setViewStage('config')}>
                                        {__('Back', 'wp-backup-migrator')}
                                    </Button>
                                    <Button isSecondary onClick={handleRunScan} disabled={!!activeBackupJob}>
                                        {__('Rescan', 'wp-backup-migrator')}
                                    </Button>
                                    <Button
                                        isPrimary
                                        onClick={handleCreateBackup}
                                        disabled={!scanResult.can_backup || isCreating || !!activeBackupJob}
                                        isBusy={isCreating}
                                    >
                                        {isCreating ? __('Initiating Backup...', 'wp-backup-migrator') : __('Create Backup', 'wp-backup-migrator')}
                                    </Button>
                                </div>
                            </div>
                        </CardBody>
                    </Card>

                    {/* Sizing Summary KPIs */}
                    <div className="wbm-kpi-grid">
                        <StatCard
                            label={__('Estimated Files', 'wp-backup-migrator')}
                            value={type === 'database' ? __('Excluded', 'wp-backup-migrator') : scanResult.archive?.size?.estimated_files_fmt}
                            meta={type === 'database' ? __('Database only', 'wp-backup-migrator') : sprintf(__('%d eligible files', 'wp-backup-migrator'), scanResult.archive?.files?.total_files || 0)}
                        />
                        <StatCard
                            label={__('Estimated Database', 'wp-backup-migrator')}
                            value={type === 'files' ? __('Excluded', 'wp-backup-migrator') : scanResult.archive?.size?.estimated_db_fmt}
                            meta={type === 'files' ? __('Files only', 'wp-backup-migrator') : sprintf(__('%d tables (%d rows)', 'wp-backup-migrator'), scanResult.archive?.database?.selected_tables || 0, scanResult.archive?.database?.total_rows || 0)}
                        />
                        <StatCard
                            label={__('Total Estimated Backup', 'wp-backup-migrator')}
                            value={scanResult.archive?.size?.total_estimated_fmt}
                            meta={sprintf(__('Free disk: %s', 'wp-backup-migrator'), scanResult.archive?.size?.free_disk_fmt)}
                            accent="primary"
                        />
                        <StatCard
                            label={__('Scan Duration', 'wp-backup-migrator')}
                            value={`${scanResult.scan_duration_seconds}s`}
                            meta={__('Preflight inspection', 'wp-backup-migrator')}
                        />
                    </div>

                    {/* Section 1: Setup Checks */}
                    <div style={{ marginBottom: '16px' }}>
                        <div className="wbm-section-heading">
                            <span className="wbm-section-heading-title">
                                1. {__('Setup Checks', 'wp-backup-migrator')}
                            </span>
                            <StatusBadge status={scanResult.setup?.status} label={statusLabelMap[scanResult.setup?.status] || scanResult.setup?.status} />
                        </div>
                        <div className="wbm-accordion-list">
                            <AccordionRow
                                title={__('System & PHP Environment', 'wp-backup-migrator')}
                                summary={`PHP ${scanResult.setup?.system?.checks?.php?.current || ''}`}
                                status={scanResult.setup?.system?.status}
                                statusLabel={statusLabelMap[scanResult.setup?.system?.status]}
                                expanded={expandedSections.system}
                                onToggle={() => toggleSection('system')}
                            >
                                <div className="wbm-kv-grid">
                                    <div className="wbm-kv-item">
                                        <span className="wbm-kv-label">PHP</span>
                                        <span className="wbm-kv-value">{scanResult.setup?.system?.checks?.php?.current} ({scanResult.setup?.system?.checks?.php?.status})</span>
                                    </div>
                                    <div className="wbm-kv-item">
                                        <span className="wbm-kv-label">{__('Required Extensions', 'wp-backup-migrator')}</span>
                                        <span className="wbm-kv-value">{scanResult.setup?.system?.checks?.required_extensions?.current}</span>
                                    </div>
                                    <div className="wbm-kv-item">
                                        <span className="wbm-kv-label">{__('Archive Extensions', 'wp-backup-migrator')}</span>
                                        <span className="wbm-kv-value">{scanResult.setup?.system?.checks?.backup_extensions?.current}</span>
                                    </div>
                                    <div className="wbm-kv-item">
                                        <span className="wbm-kv-label">{__('Memory Limit', 'wp-backup-migrator')}</span>
                                        <span className="wbm-kv-value">{scanResult.setup?.system?.checks?.environment?.memory_limit}</span>
                                    </div>
                                    <div className="wbm-kv-item">
                                        <span className="wbm-kv-label">{__('Web Server', 'wp-backup-migrator')}</span>
                                        <span className="wbm-kv-value">{scanResult.setup?.system?.checks?.environment?.web_server || '—'}</span>
                                    </div>
                                    <div className="wbm-kv-item">
                                        <span className="wbm-kv-label">{__('PHP Architecture', 'wp-backup-migrator')}</span>
                                        <span className="wbm-kv-value">{scanResult.setup?.system?.checks?.environment?.architecture || '—'}</span>
                                    </div>
                                    <div className="wbm-kv-item">
                                        <span className="wbm-kv-label">{__('Storage Directory', 'wp-backup-migrator')}</span>
                                        <span className="wbm-kv-value"><code>{scanResult.setup?.system?.checks?.storage_dir?.path}</code></span>
                                    </div>
                                </div>
                            </AccordionRow>

                            <AccordionRow
                                title={__('WordPress Environment', 'wp-backup-migrator')}
                                summary={`WordPress ${scanResult.setup?.wordpress?.checks?.version?.current || ''}`}
                                status={scanResult.setup?.wordpress?.status}
                                statusLabel={statusLabelMap[scanResult.setup?.wordpress?.status]}
                                expanded={expandedSections.wordpress}
                                onToggle={() => toggleSection('wordpress')}
                            >
                                <div className="wbm-kv-grid">
                                    <div className="wbm-kv-item">
                                        <span className="wbm-kv-label">{__('WordPress Version', 'wp-backup-migrator')}</span>
                                        <span className="wbm-kv-value">{scanResult.setup?.wordpress?.checks?.version?.current}</span>
                                    </div>
                                    <div className="wbm-kv-item">
                                        <span className="wbm-kv-label">{__('Site URL', 'wp-backup-migrator')}</span>
                                        <span className="wbm-kv-value">{scanResult.setup?.wordpress?.checks?.site_url?.current}</span>
                                    </div>
                                    <div className="wbm-kv-item">
                                        <span className="wbm-kv-label">{__('Installation Path', 'wp-backup-migrator')}</span>
                                        <span className="wbm-kv-value"><code>{scanResult.setup?.wordpress?.checks?.root_path?.current}</code></span>
                                    </div>
                                    <div className="wbm-kv-item">
                                        <span className="wbm-kv-label">{__('Configuration File', 'wp-backup-migrator')}</span>
                                        <span className="wbm-kv-value">{scanResult.setup?.wordpress?.checks?.wp_config?.current}</span>
                                    </div>
                                    <div className="wbm-kv-item">
                                        <span className="wbm-kv-label">{__('Network Mode', 'wp-backup-migrator')}</span>
                                        <span className="wbm-kv-value">{scanResult.setup?.wordpress?.checks?.multisite?.current}</span>
                                    </div>
                                </div>
                            </AccordionRow>

                            <AccordionRow
                                title={__('Database Connectivity', 'wp-backup-migrator')}
                                summary={scanResult.setup?.database?.checks?.version?.current}
                                status={scanResult.setup?.database?.status}
                                statusLabel={statusLabelMap[scanResult.setup?.database?.status]}
                                expanded={expandedSections.db_setup}
                                onToggle={() => toggleSection('db_setup')}
                            >
                                <div className="wbm-kv-grid">
                                    <div className="wbm-kv-item">
                                        <span className="wbm-kv-label">{__('Connection', 'wp-backup-migrator')}</span>
                                        <span className="wbm-kv-value">{scanResult.setup?.database?.checks?.connection?.current}</span>
                                    </div>
                                    <div className="wbm-kv-item">
                                        <span className="wbm-kv-label">{__('MySQL Version', 'wp-backup-migrator')}</span>
                                        <span className="wbm-kv-value">{scanResult.setup?.database?.checks?.version?.current}</span>
                                    </div>
                                    <div className="wbm-kv-item">
                                        <span className="wbm-kv-label">{__('Table Prefix', 'wp-backup-migrator')}</span>
                                        <span className="wbm-kv-value"><code>{scanResult.setup?.database?.checks?.prefix?.current}</code></span>
                                    </div>
                                </div>
                            </AccordionRow>
                        </div>
                    </div>

                    {/* Section 2: Archive & Sizing Checks */}
                    <div style={{ marginBottom: '16px' }}>
                        <div className="wbm-section-heading">
                            <span className="wbm-section-heading-title">
                                2. {__('Archive & Sizing Checks', 'wp-backup-migrator')}
                            </span>
                            <StatusBadge status={scanResult.archive?.status} label={statusLabelMap[scanResult.archive?.status] || scanResult.archive?.status} />
                        </div>
                        <div className="wbm-accordion-list">
                            <AccordionRow
                                title={__('Filesystem & Exclusions', 'wp-backup-migrator')}
                                summary={sprintf(__('%s files · %s dirs (%s)', 'wp-backup-migrator'), scanResult.archive?.files?.total_files?.toLocaleString() || '0', scanResult.archive?.files?.total_dirs?.toLocaleString() || '0', scanResult.archive?.size?.estimated_files_fmt || '0 B')}
                                status={scanResult.archive?.files?.status}
                                statusLabel={statusLabelMap[scanResult.archive?.files?.status]}
                                expanded={expandedSections.files}
                                onToggle={() => toggleSection('files')}
                            >
                                <div className="wbm-scan-summary-strip">
                                    <span><strong>{__('Size:', 'wp-backup-migrator')}</strong> {scanResult.archive?.size?.estimated_files_fmt}</span>
                                    <span><strong>{__('Files:', 'wp-backup-migrator')}</strong> {scanResult.archive?.files?.total_files?.toLocaleString() || 0}</span>
                                    <span><strong>{__('Directories:', 'wp-backup-migrator')}</strong> {scanResult.archive?.files?.total_dirs?.toLocaleString() || 0}</span>
                                    <span><strong>{__('Excluded:', 'wp-backup-migrator')}</strong> {scanResult.archive?.files?.excluded_files?.toLocaleString() || 0}</span>
                                    <span><strong>{__('Unreadable:', 'wp-backup-migrator')}</strong> {scanResult.archive?.files?.unreadable_files || 0}</span>
                                </div>
                                {type === 'database' ? (
                                    <p style={{ margin: 0, fontSize: '12px', color: 'var(--wbm-text-muted)' }}>
                                        {scanResult.archive?.files?.message}
                                    </p>
                                ) : (
                                    <FileTreeViewer tree={scanResult.archive?.files?.file_tree} />
                                )}
                            </AccordionRow>

                            <AccordionRow
                                title={__('Storage Capacity Check', 'wp-backup-migrator')}
                                summary={sprintf(__('Estimated %s vs %s free', 'wp-backup-migrator'), scanResult.archive?.size?.total_estimated_fmt || '0 B', scanResult.archive?.size?.free_disk_fmt || '')}
                                status={scanResult.archive?.size?.status}
                                statusLabel={statusLabelMap[scanResult.archive?.size?.status]}
                                expanded={expandedSections.size}
                                onToggle={() => toggleSection('size')}
                            >
                                <div className="wbm-kv-grid">
                                    <div className="wbm-kv-item">
                                        <span className="wbm-kv-label">{__('Total Estimated Backup Size', 'wp-backup-migrator')}</span>
                                        <span className="wbm-kv-value wbm-tabular">{scanResult.archive?.size?.total_estimated_fmt}</span>
                                    </div>
                                    <div className="wbm-kv-item">
                                        <span className="wbm-kv-label">{__('Available Disk Space on Host', 'wp-backup-migrator')}</span>
                                        <span className="wbm-kv-value wbm-tabular">{scanResult.archive?.size?.free_disk_fmt}</span>
                                    </div>
                                </div>
                                {scanResult.archive?.size?.message && (
                                    <p style={{ color: 'var(--wbm-warning)', margin: '8px 0 0', fontSize: '12px' }}>
                                        {scanResult.archive?.size?.message}
                                    </p>
                                )}
                            </AccordionRow>

                            <AccordionRow
                                title={__('Database Tables Overview', 'wp-backup-migrator')}
                                summary={sprintf(__('%d / %d tables (%s)', 'wp-backup-migrator'), scanResult.archive?.database?.selected_tables || 0, scanResult.archive?.database?.total_tables || 0, scanResult.archive?.size?.estimated_db_fmt || '0 B')}
                                status={scanResult.archive?.database?.status}
                                statusLabel={statusLabelMap[scanResult.archive?.database?.status]}
                                expanded={expandedSections.db_archive}
                                onToggle={() => toggleSection('db_archive')}
                            >
                                <div className="wbm-scan-summary-strip">
                                    <span><strong>{__('Total Size:', 'wp-backup-migrator')}</strong> {scanResult.archive?.size?.estimated_db_fmt}</span>
                                    <span><strong>{__('Tables:', 'wp-backup-migrator')}</strong> {scanResult.archive?.database?.selected_tables} / {scanResult.archive?.database?.total_tables}</span>
                                    <span><strong>{__('Records:', 'wp-backup-migrator')}</strong> {scanResult.archive?.database?.total_rows?.toLocaleString()}</span>
                                </div>
                                {(scanResult.archive?.database?.tables || scanResult.archive?.database?.largest_tables)?.length > 0 && (
                                    <div style={{ marginTop: '8px' }}>
                                        <div style={{ fontWeight: 700, fontSize: '11px', textTransform: 'uppercase', letterSpacing: '0.04em', color: 'var(--wbm-text-muted)' }}>
                                            {__('Table Details', 'wp-backup-migrator')}
                                        </div>
                                        <div className="wbm-table-details-box">
                                            {(scanResult.archive?.database?.tables || scanResult.archive?.database?.largest_tables).map((tbl) => (
                                                <div key={tbl.name} className="wbm-table-details-row">
                                                    <div className="wbm-table-details-name">{tbl.name}</div>
                                                    <div className="wbm-table-details-meta">
                                                        <span>{__('Uppercase:', 'wp-backup-migrator')} {tbl.has_uppercase ? 1 : 0}</span>
                                                        <span>{__('Rows:', 'wp-backup-migrator')} {Number(tbl.rows || 0).toLocaleString()}</span>
                                                        <span>{__('Size:', 'wp-backup-migrator')} {tbl.size_fmt}</span>
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                )}
                            </AccordionRow>
                        </div>
                    </div>

                    {scanResult.warnings?.length > 0 && (
                        <div style={{ marginBottom: '16px' }}>
                            <Notice status="warning" isDismissible={false}>
                                <strong>{__('Warnings & Advisories:', 'wp-backup-migrator')}</strong>
                                <ul style={{ margin: '4px 0 0 16px' }}>
                                    {scanResult.warnings.map((w, idx) => <li key={idx}>{w}</li>)}
                                </ul>
                            </Notice>
                        </div>
                    )}

                    {scanResult.critical_errors?.length > 0 && (
                        <div style={{ marginBottom: '16px' }}>
                            <Notice status="error" isDismissible={false}>
                                <strong>{__('Critical Blocking Errors:', 'wp-backup-migrator')}</strong>
                                <ul style={{ margin: '4px 0 0 16px' }}>
                                    {scanResult.critical_errors.map((e, idx) => <li key={idx}>{e}</li>)}
                                </ul>
                            </Notice>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
