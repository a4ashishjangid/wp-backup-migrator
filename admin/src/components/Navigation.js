import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export const NAV_ITEMS = [
    { name: 'dashboard', title: __('Dashboard', 'wp-backup-migrator'), description: __('Overview of backups, active jobs, and system readiness.', 'wp-backup-migrator'), icon: 'dashicons-dashboard', group: 'primary' },
    { name: 'create-backup', title: __('New Backup', 'wp-backup-migrator'), description: __('Configure scope, run pre-backup scan, and create a backup job.', 'wp-backup-migrator'), icon: 'dashicons-plus-alt', group: 'primary' },
    { name: 'backups', title: __('Backups', 'wp-backup-migrator'), description: __('Manage backup packages, monitor active jobs, restore, or download.', 'wp-backup-migrator'), icon: 'dashicons-archive', group: 'primary' },
    { name: 'scheduling', title: __('Scheduling', 'wp-backup-migrator'), description: __('Configure automated WP-Cron schedules and retention cleanup.', 'wp-backup-migrator'), icon: 'dashicons-calendar-alt', group: 'primary' },
    { name: 'migration', title: __('Migration', 'wp-backup-migrator'), description: __('Serialization-safe URL and path replacement across database tables.', 'wp-backup-migrator'), icon: 'dashicons-migrate', group: 'primary' },
    { name: 'diagnostics', title: __('Diagnostics', 'wp-backup-migrator'), description: __('System health checks, remediation guidance, and diagnostic export.', 'wp-backup-migrator'), icon: 'dashicons-heart', group: 'primary' },
    { name: 'logs', title: __('Logs', 'wp-backup-migrator'), description: __('Inspect operation log files and database activity records.', 'wp-backup-migrator'), icon: 'dashicons-media-text', group: 'primary' },
    { name: 'settings', title: __('Settings', 'wp-backup-migrator'), description: __('Configure worker budgets, compression, logging, and uninstall policy.', 'wp-backup-migrator'), icon: 'dashicons-admin-settings', group: 'primary' },
    { name: 'instructions', title: __('Instructions', 'wp-backup-migrator'), description: __('Plugin architecture details, WP-CLI commands, server setup, and REST API reference.', 'wp-backup-migrator'), icon: 'dashicons-book-alt', group: 'primary' },
    { name: 'system-status', title: __('System Status', 'wp-backup-migrator'), description: __('PHP, WordPress, and storage capability baseline.', 'wp-backup-migrator'), icon: 'dashicons-info-outline', group: 'engines' },
    { name: 'scanner', title: __('Scanner Engine', 'wp-backup-migrator'), description: __('Direct filesystem scanner and exclusion engine diagnostics.', 'wp-backup-migrator'), icon: 'dashicons-search', group: 'engines' },
    { name: 'database', title: __('Database Engine', 'wp-backup-migrator'), description: __('Direct database table inspection and SQL export diagnostics.', 'wp-backup-migrator'), icon: 'dashicons-database', group: 'engines' },
    { name: 'archive', title: __('Archive Engine', 'wp-backup-migrator'), description: __('Direct ZIP packaging and manifest inspection tools.', 'wp-backup-migrator'), icon: 'dashicons-portfolio', group: 'engines' },
];

export default function Navigation({ activeTab, onSelectTab, version, collapsed, onToggleCollapse, mobileOpen, onToggleMobile }) {
    const primaryItems = NAV_ITEMS.filter((i) => i.group === 'primary');
    const engineItems = NAV_ITEMS.filter((i) => i.group === 'engines');
    const isEngineActive = engineItems.some((i) => i.name === activeTab);
    const [devOpen, setDevOpen] = useState(isEngineActive);

    const handleSelect = (name) => {
        onSelectTab(name);
        if (mobileOpen && onToggleMobile) {
            onToggleMobile();
        }
    };

    const logoUrl = (typeof window !== 'undefined' && window.wbmData && window.wbmData.logoUrl) ? window.wbmData.logoUrl : '';

    return (
        <aside
            className={`wbm-sidebar ${collapsed ? 'is-collapsed' : ''} ${mobileOpen ? 'is-mobile-open' : ''}`}
            aria-label={__('Primary Navigation', 'wp-backup-migrator')}
        >
            <div className="wbm-sidebar-brand" style={{ justifyContent: 'space-between' }}>
                <div style={{ display: 'flex', alignItems: 'center', gap: '10px', minWidth: 0 }}>
                    <span className="wbm-brand-logo" aria-hidden="true">
                        {logoUrl ? (
                            <img src={logoUrl} alt="" style={{ width: '36px', height: '36px', objectFit: 'contain', display: 'block' }} />
                        ) : (
                            <span className="dashicons dashicons-database-export" />
                        )}
                    </span>
                    <div className="wbm-brand-text">
                        <span className="wbm-brand-name">{__('WP Backup & Migrator', 'wp-backup-migrator')}</span>
                        {version && <span className="wbm-brand-version">v{version}</span>}
                    </div>
                </div>
                <button
                    type="button"
                    className="wbm-mobile-nav-btn"
                    onClick={onToggleMobile}
                    aria-expanded={!!mobileOpen}
                    aria-label={__('Toggle navigation menu', 'wp-backup-migrator')}
                >
                    <span className={`dashicons ${mobileOpen ? 'dashicons-no-alt' : 'dashicons-menu-alt3'}`} aria-hidden="true" />
                </button>
            </div>

            <nav className="wbm-sidebar-nav">
                {primaryItems.map((item) => (
                    <button
                        key={item.name}
                        type="button"
                        className={`wbm-nav-item ${activeTab === item.name ? 'is-active' : ''}`}
                        onClick={() => handleSelect(item.name)}
                        aria-current={activeTab === item.name ? 'page' : undefined}
                        title={collapsed ? item.title : undefined}
                    >
                        <span className={`dashicons ${item.icon}`} aria-hidden="true" />
                        <span className="wbm-nav-label">{item.title}</span>
                    </button>
                ))}

                {!collapsed && (
                    <button
                        type="button"
                        className="wbm-dev-toggle"
                        aria-expanded={devOpen || isEngineActive}
                        onClick={() => setDevOpen((prev) => !prev)}
                    >
                        <span>{__('Developer Tools', 'wp-backup-migrator')}</span>
                        <span aria-hidden="true">{(devOpen || isEngineActive) ? '▾' : '▸'}</span>
                    </button>
                )}

                {(devOpen || isEngineActive || collapsed) && engineItems.map((item) => (
                    <button
                        key={item.name}
                        type="button"
                        className={`wbm-nav-item ${activeTab === item.name ? 'is-active' : ''}`}
                        onClick={() => handleSelect(item.name)}
                        aria-current={activeTab === item.name ? 'page' : undefined}
                        title={collapsed ? item.title : undefined}
                    >
                        <span className={`dashicons ${item.icon}`} aria-hidden="true" />
                        <span className="wbm-nav-label">{item.title}</span>
                    </button>
                ))}
            </nav>

            <div className="wbm-sidebar-footer">
                <button
                    type="button"
                    className="wbm-collapse-btn"
                    onClick={onToggleCollapse}
                    aria-label={collapsed ? __('Expand sidebar', 'wp-backup-migrator') : __('Collapse sidebar', 'wp-backup-migrator')}
                >
                    <span className={`dashicons ${collapsed ? 'dashicons-arrow-right-alt2' : 'dashicons-arrow-left-alt2'}`} aria-hidden="true" />
                    <span className="wbm-nav-label">{__('Collapse', 'wp-backup-migrator')}</span>
                </button>
            </div>
        </aside>
    );
}
