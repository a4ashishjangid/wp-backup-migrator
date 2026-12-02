import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { NAV_ITEMS } from './Navigation';

export default function Header({ activeTab, onNavigate, theme, onThemeChange, activeJob }) {
    const currentItem = NAV_ITEMS.find((i) => i.name === activeTab) || NAV_ITEMS[0];

    return (
        <header className="wbm-topbar">
            <div className="wbm-topbar-context">
                <div className="wbm-breadcrumb">
                    <span>{__('WP Backup & Migrator', 'wp-backup-migrator')}</span>
                    <span aria-hidden="true">/</span>
                    <span>{currentItem.title}</span>
                </div>
                <h1 className="wbm-topbar-title">{currentItem.title}</h1>
                {currentItem.description && (
                    <p style={{ margin: '2px 0 0', fontSize: '12px', color: 'var(--wbm-text-muted)' }}>
                        {currentItem.description}
                    </p>
                )}
            </div>

            <div className="wbm-topbar-actions">
                <div className="wbm-theme-toggle" role="group" aria-label={__('Theme selection', 'wp-backup-migrator')}>
                    <button
                        type="button"
                        className={`wbm-theme-btn ${theme === 'light' ? 'is-active' : ''}`}
                        onClick={() => onThemeChange('light')}
                        aria-pressed={theme === 'light'}
                    >
                        <span aria-hidden="true">&#9728;</span>
                        <span>{__('Light', 'wp-backup-migrator')}</span>
                    </button>
                    <button
                        type="button"
                        className={`wbm-theme-btn ${theme === 'dark' ? 'is-active' : ''}`}
                        onClick={() => onThemeChange('dark')}
                        aria-pressed={theme === 'dark'}
                    >
                        <span aria-hidden="true">&#9790;</span>
                        <span>{__('Dark', 'wp-backup-migrator')}</span>
                    </button>
                </div>

                {activeJob && (
                    <Button isSecondary onClick={() => onNavigate('backups')}>
                        {__('Backup Running...', 'wp-backup-migrator')}
                    </Button>
                )}

                {activeTab !== 'create-backup' && (
                    <Button
                        isPrimary
                        onClick={() => onNavigate('create-backup')}
                        disabled={!!activeJob}
                        title={activeJob ? __('A backup is already running. Only one backup can run at a time.', 'wp-backup-migrator') : undefined}
                    >
                        {__('+ New Backup', 'wp-backup-migrator')}
                    </Button>
                )}
            </div>
        </header>
    );
}
