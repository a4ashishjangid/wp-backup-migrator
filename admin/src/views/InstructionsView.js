import { useState } from '@wordpress/element';
import { Card, CardHeader, CardBody, Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { SegmentedTabs, StatCard, StatusBadge } from '../components/UiPrimitives';

function CopyableCodeBlock({ title, description, flags, code }) {
    const [copied, setCopied] = useState(false);

    const handleCopy = () => {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(code).then(() => {
                setCopied(true);
                setTimeout(() => setCopied(false), 1800);
            }).catch(() => {});
        }
    };

    return (
        <div className="wbm-doc-cmd-block">
            <div className="wbm-doc-cmd-header">
                <div>
                    <div style={{ fontSize: '13.5px', fontWeight: 600, color: 'var(--wbm-text)' }}>{title}</div>
                    {description && (
                        <div style={{ fontSize: '12.5px', color: 'var(--wbm-text-muted)', marginTop: '3px', lineHeight: 1.45 }}>
                            {description}
                        </div>
                    )}
                </div>
                <Button isSmall isSecondary onClick={handleCopy}>
                    {copied ? __('Copied ✓', 'wp-backup-migrator') : __('Copy', 'wp-backup-migrator')}
                </Button>
            </div>
            {Array.isArray(flags) && flags.length > 0 && (
                <div className="wbm-doc-flags">
                    {flags.map((flag) => (
                        <span key={flag} className="wbm-doc-flag-pill">{flag}</span>
                    ))}
                </div>
            )}
            <pre className="wbm-code-pre">{code}</pre>
        </div>
    );
}

export default function InstructionsView({ onNavigate, activeJob = null }) {
    const [activeSection, setActiveSection] = useState('overview');
    const appData = window.wbmData || {};
    const version = appData.version || '0.1.0-alpha';
    const restUrl = appData.restUrl || '/wp-json/wp-backup-migrator/v1/';

    const tabs = [
        { id: 'overview', label: __('Plugin Details & Workflows', 'wp-backup-migrator') },
        { id: 'cli', label: __('WP-CLI Commands', 'wp-backup-migrator') },
        { id: 'config', label: __('Configuration & Server', 'wp-backup-migrator') },
        { id: 'api', label: __('REST API', 'wp-backup-migrator') },
    ];

    const workflows = [
        {
            num: '1',
            title: __('Create a Backup', 'wp-backup-migrator'),
            badge: { status: 'info', label: __('UI / CLI', 'wp-backup-migrator') },
            desc: __('Open New Backup, select Full Site, Database Only, or Files Only, run the Pre-Backup Scan to inspect directory sizes and table counts, then click Create Backup. Execution runs in bounded time slices via WP-Cron and live polling.', 'wp-backup-migrator'),
        },
        {
            num: '2',
            title: __('Same-Site Restore', 'wp-backup-migrator'),
            badge: { status: 'success', label: __('In-Place', 'wp-backup-migrator') },
            desc: __('In Backups, click Restore on any verified package. Preflight inspects archive contents and restricts available restore modes to what the package actually contains (Full, Database Only, or Files Only).', 'wp-backup-migrator'),
        },
        {
            num: '3',
            title: __('Standalone Migration (New Server / Domain)', 'wp-backup-migrator'),
            badge: { status: 'warning', label: __('Installer', 'wp-backup-migrator') },
            desc: __('Click Download -> Both (Installer + Backup ZIP), upload both files to the destination root, and open the installer PHP URL. It drops existing target tables, preserves the source table prefix, updates URLs/paths safely, and cleans up files after admin login.', 'wp-backup-migrator'),
        },
        {
            num: '4',
            title: __('Logs, Diagnostics & Retention', 'wp-backup-migrator'),
            badge: { status: 'neutral', label: __('Sanitized', 'wp-backup-migrator') },
            desc: __('Operation log files (backup, restore, installer) and database activity logs automatically redact passwords, tokens, and authorization headers. Use Diagnostics to export a redacted JSON health report.', 'wp-backup-migrator'),
        },
    ];

    return (
        <div className="wbm-instructions-view">
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '20px', flexWrap: 'wrap', gap: '12px' }}>
                <SegmentedTabs
                    tabs={tabs}
                    activeTab={activeSection}
                    onChange={setActiveSection}
                />
                {onNavigate && (
                    <div style={{ display: 'flex', gap: '8px' }}>
                        <Button isSecondary onClick={() => onNavigate('diagnostics')}>
                            {__('Run Diagnostics', 'wp-backup-migrator')}
                        </Button>
                        <Button
                            isPrimary
                            onClick={() => onNavigate('create-backup')}
                            disabled={!!activeJob}
                            title={activeJob ? __('A backup is already in progress. Please wait until it completes.', 'wp-backup-migrator') : undefined}
                        >
                            {activeJob ? __('Backup In Progress', 'wp-backup-migrator') : __('New Backup', 'wp-backup-migrator')}
                        </Button>
                    </div>
                )}
            </div>

            {/* TAB 1: OVERVIEW & PLUGIN DETAILS */}
            {activeSection === 'overview' && (
                <div className="wbm-doc-stack">
                    <div className="wbm-kpi-grid">
                        <StatCard
                            label={__('Plugin Version', 'wp-backup-migrator')}
                            value={`v${version}`}
                            meta={__('Active installed release', 'wp-backup-migrator')}
                            accent="primary"
                        />
                        <StatCard
                            label={__('Minimum PHP', 'wp-backup-migrator')}
                            value="7.4+"
                            meta={__('Verified on PHP 7.4 & 8.3', 'wp-backup-migrator')}
                        />
                        <StatCard
                            label={__('Minimum WordPress', 'wp-backup-migrator')}
                            value="5.9+"
                            meta={__('Requires manage_options', 'wp-backup-migrator')}
                        />
                        <StatCard
                            label={__('REST Namespace', 'wp-backup-migrator')}
                            value="v1"
                            meta="wp-backup-migrator/v1"
                        />
                    </div>

                    <div className="wbm-section-heading" style={{ marginTop: '4px' }}>
                        <span className="wbm-section-heading-title">{__('Environment & Storage Specifications', 'wp-backup-migrator')}</span>
                    </div>

                    <Card className="wbm-card">
                        <CardBody>
                            <div className="wbm-kv-grid">
                                <div className="wbm-kv-item">
                                    <span className="wbm-kv-label">{__('Required PHP Extensions', 'wp-backup-migrator')}</span>
                                    <span className="wbm-kv-value wbm-mono">mysqli, json</span>
                                </div>
                                <div className="wbm-kv-item">
                                    <span className="wbm-kv-label">{__('Archive & Security Extensions', 'wp-backup-migrator')}</span>
                                    <span className="wbm-kv-value wbm-mono">zip, mbstring, openssl, fileinfo</span>
                                </div>
                                <div className="wbm-kv-item">
                                    <span className="wbm-kv-label">{__('Database Tables', 'wp-backup-migrator')}</span>
                                    <span className="wbm-kv-value wbm-mono">{'{prefix}wbm_jobs, {prefix}wbm_packages, {prefix}wbm_logs'}</span>
                                </div>
                                <div className="wbm-kv-item">
                                    <span className="wbm-kv-label">{__('Default Storage Path', 'wp-backup-migrator')}</span>
                                    <span className="wbm-kv-value wbm-mono">wp-content/uploads/wbm-backups</span>
                                </div>
                                <div className="wbm-kv-item">
                                    <span className="wbm-kv-label">{__('Storage Override Constant', 'wp-backup-migrator')}</span>
                                    <span className="wbm-kv-value wbm-mono">WBM_STORAGE_DIR</span>
                                </div>
                                <div className="wbm-kv-item">
                                    <span className="wbm-kv-label">{__('Concurrency Policy', 'wp-backup-migrator')}</span>
                                    <span className="wbm-kv-value">{__('Single active job at a time (HTTP 409 lock)', 'wp-backup-migrator')}</span>
                                </div>
                            </div>
                        </CardBody>
                    </Card>

                    <div className="wbm-section-heading" style={{ marginTop: '4px' }}>
                        <span className="wbm-section-heading-title">{__('Operational Workflows', 'wp-backup-migrator')}</span>
                    </div>

                    <div className="wbm-doc-grid-2">
                        {workflows.map((wf) => (
                            <div key={wf.num} className="wbm-doc-workflow-card">
                                <div className="wbm-doc-workflow-head">
                                    <div className="wbm-doc-workflow-title">
                                        <span className="wbm-doc-step-num">{wf.num}</span>
                                        <span>{wf.title}</span>
                                    </div>
                                    <StatusBadge status={wf.badge.status} label={wf.badge.label} />
                                </div>
                                <p className="wbm-doc-workflow-desc">{wf.desc}</p>
                            </div>
                        ))}
                    </div>
                </div>
            )}

            {/* TAB 2: WP-CLI COMMANDS */}
            {activeSection === 'cli' && (
                <div className="wbm-doc-stack">
                    <div className="wbm-doc-callout">
                        <strong>{__('CLI Tip:', 'wp-backup-migrator')}</strong>{' '}
                        {__('All commands run under the wp wbm namespace directly in PHP CLI, bypassing web-server timeouts and HTTP Basic Auth.', 'wp-backup-migrator')}
                    </div>

                    <div className="wbm-doc-grid-2">
                        <CopyableCodeBlock
                            title={__('System Status & Diagnostics', 'wp-backup-migrator')}
                            description={__('Inspect PHP/WordPress requirements and export full environment health checks.', 'wp-backup-migrator')}
                            flags={['--format=json']}
                            code={`wp wbm system-status\nwp wbm diagnostics\nwp wbm diagnostics --format=json`}
                        />

                        <CopyableCodeBlock
                            title={__('Schedules & Retention', 'wp-backup-migrator')}
                            description={__('List automated schedules, trigger a schedule manually, or prune expired backups.', 'wp-backup-migrator')}
                            flags={['--yes']}
                            code={`wp wbm schedule list\nwp wbm schedule run <schedule_id>\nwp wbm retention status\nwp wbm retention cleanup --yes`}
                        />
                    </div>

                    <CopyableCodeBlock
                        title={__('Backup Management', 'wp-backup-migrator')}
                        description={__('List packages, create full/db/files backups with custom budgets, inspect metadata, or delete packages.', 'wp-backup-migrator')}
                        flags={['--type=full|db|files', '--name="..."', '--wait / --no-wait', '--budget=15', '--format=table']}
                        code={`wp wbm backup list --format=table\nwp wbm backup create --type=full --name="Pre-Deploy Backup"\nwp wbm backup create --type=db --name="Database Snapshot"\nwp wbm backup create --type=files --no-wait\nwp wbm backup get <package_id>\nwp wbm backup delete <package_id> --yes`}
                    />

                    <CopyableCodeBlock
                        title={__('Restore & Preflight', 'wp-backup-migrator')}
                        description={__('Validate an archive before restoring, or restore full/database/files. Note: --root_path only changes file extraction destination; database restores always target the active WordPress database.', 'wp-backup-migrator')}
                        flags={['--mode=full|db|files', '--root_path=/path', '--yes']}
                        code={`wp wbm restore preflight <package_id>\nwp wbm restore <package_id> --mode=full --yes\nwp wbm restore <package_id> --mode=db --yes\nwp wbm restore <package_id> --mode=files --root_path=/var/www/staging --yes`}
                    />
                </div>
            )}

            {/* TAB 3: CONFIGURATION & SERVER SETUP */}
            {activeSection === 'config' && (
                <div className="wbm-doc-stack">
                    <div className="wbm-doc-callout">
                        <strong>{__('Security Best Practice:', 'wp-backup-migrator')}</strong>{' '}
                        {__('On Nginx or shared hosting, define WBM_STORAGE_DIR outside your public web root so backup archives and operation logs are never directly web-accessible.', 'wp-backup-migrator')}
                    </div>

                    <CopyableCodeBlock
                        title={__('Store Backups & Logs Outside Web Root (wp-config.php)', 'wp-backup-migrator')}
                        description={__('Add this above "That\'s all, stop editing!" in wp-config.php. Ensure the target directory exists and is writable by PHP.', 'wp-backup-migrator')}
                        flags={['WBM_STORAGE_DIR']}
                        code={`define('WBM_STORAGE_DIR', '/var/www/private-wbm-storage');`}
                    />

                    <CopyableCodeBlock
                        title={__('Production System Crontab (Recommended)', 'wp-backup-migrator')}
                        description={__('If DISABLE_WP_CRON is true or your site uses HTTP Basic Auth (.htpasswd), run WP-Cron via system cron — or enter your HTTP Basic Auth credentials in Settings -> HTTP Basic Auth (Protected Sites).', 'wp-backup-migrator')}
                        flags={['DISABLE_WP_CRON', 'HTTP Basic Auth']}
                        code={`* * * * * wp --path=/var/www/html cron event run --due-now >/dev/null 2>&1`}
                    />
                </div>
            )}

            {/* TAB 4: REST API & SECURITY */}
            {activeSection === 'api' && (
                <div className="wbm-doc-stack">
                    <Card className="wbm-card">
                        <CardBody>
                            <div className="wbm-kv-grid">
                                <div className="wbm-kv-item">
                                    <span className="wbm-kv-label">{__('Base REST URL', 'wp-backup-migrator')}</span>
                                    <span className="wbm-kv-value wbm-mono">{restUrl}</span>
                                </div>
                                <div className="wbm-kv-item">
                                    <span className="wbm-kv-label">{__('Authentication & Capability', 'wp-backup-migrator')}</span>
                                    <span className="wbm-kv-value">{__('Admin Session + X-WP-Nonce (wp_rest) + manage_options', 'wp-backup-migrator')}</span>
                                </div>
                            </div>
                        </CardBody>
                    </Card>

                    <Card className="wbm-card">
                        <CardHeader>
                            <strong>{__('Core Endpoints', 'wp-backup-migrator')}</strong>
                        </CardHeader>
                        <CardBody style={{ padding: 0 }}>
                            <div className="wbm-table-scroll">
                                <table className="wbm-table" style={{ marginTop: 0, border: 'none' }}>
                                    <thead>
                                        <tr>
                                            <th style={{ width: '120px' }}>{__('Method', 'wp-backup-migrator')}</th>
                                            <th style={{ width: '260px' }}>{__('Endpoint', 'wp-backup-migrator')}</th>
                                            <th>{__('Purpose', 'wp-backup-migrator')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {[
                                            ['GET', 'dashboard', __('Dashboard KPIs, active jobs, and readiness summary', 'wp-backup-migrator')],
                                            ['POST', 'backup/scan', __('Run pre-backup readiness, file tree, and database sizing scan', 'wp-backup-migrator')],
                                            ['POST', 'jobs/create', __('Create a new persistent backup job (requires valid scan_token)', 'wp-backup-migrator')],
                                            ['GET', 'jobs/{id}', __('Poll job progress and advance worker slice', 'wp-backup-migrator')],
                                            ['POST', 'jobs/{id}/cancel', __('Request safe cancellation of an active job', 'wp-backup-migrator')],
                                            ['GET', 'packages', __('List completed backup packages and integrity metadata', 'wp-backup-migrator')],
                                            ['GET', 'packages/{id}/download', __('Stream backup ZIP archive download', 'wp-backup-migrator')],
                                            ['GET', 'packages/{id}/installer', __('Generate and download standalone migration installer (.php)', 'wp-backup-migrator')],
                                            ['POST', 'restore/preflight', __('Validate package and detect supported restore modes', 'wp-backup-migrator')],
                                            ['POST', 'restore/start', __('Start background same-site restoration job', 'wp-backup-migrator')],
                                            ['GET', 'diagnostics', __('Run full 6-category system & storage diagnostics', 'wp-backup-migrator')],
                                            ['GET', 'logs/files', __('List sanitized operation log files (backup, restore, installer)', 'wp-backup-migrator')],
                                            ['GET / POST', 'settings', __('Read or update worker limits, compression, logging, and HTTP auth', 'wp-backup-migrator')],
                                        ].map(([method, endpoint, purpose]) => (
                                            <tr key={endpoint}>
                                                <td style={{ whiteSpace: 'nowrap' }}><span className="wbm-tag wbm-mono">{method}</span></td>
                                                <td className="wbm-mono" style={{ fontSize: '12px', whiteSpace: 'nowrap' }}>{endpoint}</td>
                                                <td>{purpose}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </CardBody>
                    </Card>
                </div>
            )}
        </div>
    );
}
