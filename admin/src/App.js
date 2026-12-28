import { useState, useEffect } from '@wordpress/element';
import { Notice, Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import Header from './components/Header';
import Navigation from './components/Navigation';
import ErrorBoundary from './components/ErrorBoundary';
import DashboardView from './views/DashboardView';
import CreateBackupView from './views/CreateBackupView';
import BackupsView from './views/BackupsView';
import SettingsView from './views/SettingsView';
import LogsView from './views/LogsView';
import SystemStatusView from './views/SystemStatusView';
import ScannerView from './views/ScannerView';
import DatabaseView from './views/DatabaseView';
import ArchiveView from './views/ArchiveView';
import MigrationView from './views/MigrationView';
import SchedulingView from './views/SchedulingView';
import DiagnosticsView from './views/DiagnosticsView';
import InstructionsView from './views/InstructionsView';

function getInitialTheme() {
    try {
        const saved = window.localStorage.getItem('wbm_admin_theme');
        if (saved === 'dark' || saved === 'light') {
            return saved;
        }
    } catch (e) {
        // Ignore storage errors
    }
    return 'light';
}

function getInitialTab() {
    try {
        const view = new URLSearchParams(window.location.search).get('view');
        const allowed = ['dashboard', 'create-backup', 'backups', 'scheduling', 'migration', 'settings', 'instructions', 'logs', 'system-status', 'diagnostics', 'scanner', 'database', 'archive'];
        if (view && allowed.includes(view)) {
            return view;
        }
    } catch (e) {
        // Ignore URL parsing errors
    }
    return 'dashboard';
}

export default function App() {
    const [activeTab, setActiveTab] = useState(getInitialTab);
    const [theme, setTheme] = useState(getInitialTheme);
    const [sidebarCollapsed, setSidebarCollapsed] = useState(false);
    const [mobileNavOpen, setMobileNavOpen] = useState(false);
    const [activeJob, setActiveJob] = useState(null);
    const [orphanSummary, setOrphanSummary] = useState(null);
    const appData = window.wbmData || {};
    const [cleanupNotice, setCleanupNotice] = useState(appData.cleanupNotice || null);

    useEffect(() => {
        const restUrl = appData.restUrl || '/wp-json/wp-backup-migrator/v1/';
        const nonce = appData.nonce || '';
        const fetchOrphans = async () => {
            try {
                const res = await fetch(`${restUrl}system/orphans`, {
                    headers: { 'X-WP-Nonce': nonce },
                });
                if (res.ok) {
                    const data = await res.json();
                    setOrphanSummary(data);
                }
            } catch (e) {
                // Ignore transient errors
            }
        };
        fetchOrphans();
    }, [activeTab]);

    useEffect(() => {
        const restUrl = appData.restUrl || '/wp-json/wp-backup-migrator/v1/';
        const nonce = appData.nonce || '';
        const fetchActive = async () => {
            try {
                const res = await fetch(`${restUrl}jobs?active=1`, {
                    headers: { 'X-WP-Nonce': nonce },
                    cache: 'no-store',
                });
                if (!res.ok) return;
                const data = await res.json();
                const found = (data.jobs || [])[0] || null;
                setActiveJob(found);
            } catch (e) {
                // Ignore transient errors
            }
        };
        fetchActive();
        const timer = setInterval(fetchActive, 5000);
        return () => clearInterval(timer);
    }, [activeTab]);

    useEffect(() => {
        document.body.setAttribute('data-wbm-theme', theme);
        try {
            window.localStorage.setItem('wbm_admin_theme', theme);
        } catch (e) {
            // Ignore storage errors
        }
        return () => {
            document.body.removeAttribute('data-wbm-theme');
        };
    }, [theme]);

    return (
        <div className="wbm-app-container" data-theme={theme}>
            <div className="wbm-shell">
                <Navigation
                    activeTab={activeTab}
                    onSelectTab={setActiveTab}
                    version={appData.version || '0.1.0'}
                    collapsed={sidebarCollapsed}
                    onToggleCollapse={() => setSidebarCollapsed((prev) => !prev)}
                    mobileOpen={mobileNavOpen}
                    onToggleMobile={() => setMobileNavOpen((prev) => !prev)}
                />

                <div className="wbm-main-area">
                    <Header
                        activeTab={activeTab}
                        onNavigate={setActiveTab}
                        theme={theme}
                        onThemeChange={setTheme}
                        activeJob={activeJob}
                    />

                    <main
                        className="wbm-main-content"
                        style={(appData.watermarkUrl || appData.logoUrl) ? { '--wbm-watermark-url': `url("${appData.watermarkUrl || appData.logoUrl}")` } : undefined}
                    >
                        {orphanSummary && orphanSummary.count > 0 && activeTab !== 'backups' && (
                            <div style={{ marginBottom: '16px' }}>
                                <Notice status="warning" isDismissible={false}>
                                    <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: '12px', flexWrap: 'wrap' }}>
                                        <span>
                                            {sprintf(
                                                __('Leftover backup, installer, or orphan files (%d item(s)) were detected on the server and are occupying disk space.', 'wp-backup-migrator'),
                                                orphanSummary.count
                                            )}
                                        </span>
                                        <Button isSecondary isSmall onClick={() => setActiveTab('backups')}>
                                            {__('Review & Delete Files →', 'wp-backup-migrator')}
                                        </Button>
                                    </div>
                                </Notice>
                            </div>
                        )}
                        {cleanupNotice && (
                            <div style={{ marginBottom: '16px' }}>
                                <Notice status="success" isDismissible={true} onRemove={() => setCleanupNotice(null)}>
                                    <p style={{ margin: '0 0 6px', fontWeight: 600 }}>
                                        {__('Migration Cleanup Complete: Backup & installer files have been removed.', 'wp-backup-migrator')}
                                    </p>
                                    {Array.isArray(cleanupNotice.deleted) && cleanupNotice.deleted.length > 0 ? (
                                        <ul style={{ margin: '4px 0 0 18px', fontSize: '12px', fontFamily: 'monospace' }}>
                                            {cleanupNotice.deleted.map((item, idx) => (
                                                <li key={idx}>
                                                    <strong>{item.name}</strong> &mdash; {item.path}
                                                </li>
                                            ))}
                                        </ul>
                                    ) : (
                                        <p style={{ margin: 0, fontSize: '12px' }}>
                                            {__('No leftover installer or backup archive files remained in the site root.', 'wp-backup-migrator')}
                                        </p>
                                    )}
                                    {Array.isArray(cleanupNotice.failed) && cleanupNotice.failed.length > 0 && (
                                        <div style={{ marginTop: '8px', color: 'var(--wbm-danger)', fontSize: '12px' }}>
                                            <strong>{__('Could not remove (check permissions):', 'wp-backup-migrator')}</strong>
                                            <ul style={{ margin: '4px 0 0 18px', fontFamily: 'monospace' }}>
                                                {cleanupNotice.failed.map((item, idx) => (
                                                    <li key={idx}>
                                                        <strong>{item.name}</strong> &mdash; {item.path}
                                                    </li>
                                                ))}
                                            </ul>
                                        </div>
                                    )}
                                </Notice>
                            </div>
                        )}
                        <ErrorBoundary>
                            {activeTab === 'dashboard' && <DashboardView onNavigate={setActiveTab} activeJob={activeJob} />}
                            {activeTab === 'create-backup' && <CreateBackupView onNavigate={setActiveTab} activeJob={activeJob} />}
                            {activeTab === 'backups' && <BackupsView onNavigate={setActiveTab} activeJob={activeJob} />}
                            {activeTab === 'scheduling' && <SchedulingView />}
                            {activeTab === 'migration' && <MigrationView onNavigate={setActiveTab} />}
                            {activeTab === 'settings' && <SettingsView />}
                            {activeTab === 'instructions' && <InstructionsView onNavigate={setActiveTab} activeJob={activeJob} />}
                            {activeTab === 'logs' && <LogsView />}
                            {activeTab === 'system-status' && <SystemStatusView />}
                            {activeTab === 'diagnostics' && <DiagnosticsView />}
                            {activeTab === 'scanner' && <ScannerView />}
                            {activeTab === 'database' && <DatabaseView />}
                            {activeTab === 'archive' && <ArchiveView />}
                        </ErrorBoundary>
                    </main>
                </div>
            </div>
        </div>
    );
}
