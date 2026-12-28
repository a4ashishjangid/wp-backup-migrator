import { useState, useEffect, useRef, createPortal } from '@wordpress/element';
import { Button, Modal } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Unified semantic status badge.
 */
export function StatusBadge({ status, label }) {
    const norm = String(status || 'info').toLowerCase();
    let variant = 'info';
    if (['good', 'pass', 'completed', 'success', 'enabled'].includes(norm)) {
        variant = 'success';
    } else if (['warning', 'partial', 'cancel_requested'].includes(norm)) {
        variant = 'warning';
    } else if (['error', 'fail', 'failed'].includes(norm)) {
        variant = 'danger';
    } else if (['queued', 'pending', 'cancelled', 'disabled'].includes(norm)) {
        variant = 'neutral';
    } else if (['in_progress', 'running', 'preflight', 'scanning', 'database_export', 'archive_build', 'validating', 'database_import', 'file_extraction', 'file_sync', 'post_checks'].includes(norm)) {
        variant = 'info';
    }

    const text = label || String(status || '').toUpperCase();

    return (
        <span className={`wbm-pill wbm-pill-${variant}`}>
            <span className="wbm-pill-dot" aria-hidden="true" />
            <span>{text}</span>
        </span>
    );
}

/**
 * Compact KPI metric card with tabular numerals.
 */
export function StatCard({ label, value, meta, accent }) {
    return (
        <div className={`wbm-stat-card ${accent ? `is-${accent}` : ''}`}>
            <div className="wbm-stat-card-label">{label}</div>
            <div className="wbm-stat-card-value">{value}</div>
            {meta && <div className="wbm-stat-card-meta">{meta}</div>}
        </div>
    );
}

/**
 * Accessible button-based accordion row for Scan Results and Diagnostics.
 */
export function AccordionRow({ title, summary, status, statusLabel, expanded, onToggle, children }) {
    return (
        <div className={`wbm-accordion-row ${expanded ? 'is-expanded' : ''}`}>
            <button
                type="button"
                className="wbm-accordion-trigger"
                aria-expanded={!!expanded}
                onClick={onToggle}
            >
                <div className="wbm-accordion-title-group">
                    <span className="wbm-accordion-title">{title}</span>
                    {summary && <span className="wbm-accordion-summary">{summary}</span>}
                </div>
                <div className="wbm-accordion-meta">
                    {status && <StatusBadge status={status} label={statusLabel} />}
                    <span className={`wbm-accordion-chevron ${expanded ? 'is-expanded' : ''}`} aria-hidden="true">
                        <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                            <polyline points="6 4 10 8 6 12" />
                        </svg>
                    </span>
                </div>
            </button>
            {expanded && (
                <div className="wbm-accordion-content">
                    {children}
                </div>
            )}
        </div>
    );
}

/**
 * Themed confirmation modal replacing native window.confirm().
 */
export function ConfirmationDialog({ isOpen, title, message, warning, confirmLabel, cancelLabel, isDestructive, isBusy, onConfirm, onCancel }) {
    if (!isOpen) return null;

    return (
        <Modal title={title} onRequestClose={onCancel}>
            <div className="wbm-confirm-body">
                <p style={{ margin: '0 0 12px' }}>{message}</p>
                {warning && (
                    <div className="wbm-inline-alert wbm-inline-alert-danger">
                        {warning}
                    </div>
                )}
                <div className="wbm-modal-actions">
                    <Button isSecondary onClick={onCancel} disabled={isBusy}>
                        {cancelLabel || __('Cancel', 'wp-backup-migrator')}
                    </Button>
                    <Button
                        isPrimary={!isDestructive}
                        isDestructive={!!isDestructive}
                        onClick={onConfirm}
                        isBusy={isBusy}
                    >
                        {confirmLabel || __('Confirm', 'wp-backup-migrator')}
                    </Button>
                </div>
            </div>
        </Modal>
    );
}

/**
 * Compact overflow action menu for table rows.
 */
export function ActionMenu({ items, label }) {
    const [open, setOpen] = useState(false);
    const [coords, setCoords] = useState(null);
    const wrapRef = useRef(null);
    const triggerRef = useRef(null);
    const popoverRef = useRef(null);

    const updatePosition = () => {
        if (!triggerRef.current) return;
        const rect = triggerRef.current.getBoundingClientRect();
        const menuWidth = 190;
        const estimatedHeight = Math.min(260, items.length * 36 + 16);
        const openUpward = rect.bottom + estimatedHeight > window.innerHeight - 12 && rect.top > estimatedHeight;
        const top = openUpward ? Math.max(8, rect.top - estimatedHeight - 4) : rect.bottom + 4;
        const left = Math.max(8, Math.min(rect.right - menuWidth, window.innerWidth - menuWidth - 8));
        setCoords({ top, left, width: menuWidth });
    };

    useEffect(() => {
        if (!open) return;
        updatePosition();
        const onDocClick = (e) => {
            const inTrigger = wrapRef.current && wrapRef.current.contains(e.target);
            const inPopover = popoverRef.current && popoverRef.current.contains(e.target);
            if (!inTrigger && !inPopover) {
                setOpen(false);
            }
        };
        const onKeyDown = (e) => {
            if (e.key === 'Escape') {
                setOpen(false);
            }
        };
        const onScrollOrResize = () => setOpen(false);
        document.addEventListener('mousedown', onDocClick);
        document.addEventListener('keydown', onKeyDown);
        window.addEventListener('scroll', onScrollOrResize, true);
        window.addEventListener('resize', onScrollOrResize);
        return () => {
            document.removeEventListener('mousedown', onDocClick);
            document.removeEventListener('keydown', onKeyDown);
            window.removeEventListener('scroll', onScrollOrResize, true);
            window.removeEventListener('resize', onScrollOrResize);
        };
    }, [open]);

    const portalTarget = typeof document !== 'undefined'
        ? (document.querySelector('.wbm-app-container') || document.body)
        : null;

    const popoverEl = open && coords ? (
        <div
            ref={popoverRef}
            className="wbm-action-menu-popover"
            role="menu"
            style={{ position: 'fixed', top: `${coords.top}px`, left: `${coords.left}px`, minWidth: `${coords.width}px` }}
        >
            {items.map((item, idx) => {
                if (item.divider) {
                    return <div key={`div-${idx}`} className="wbm-action-menu-divider" role="separator" />;
                }
                if (item.href && !item.disabled) {
                    return (
                        <a
                            key={item.label}
                            href={item.href}
                            target={item.target || '_blank'}
                            rel="noopener noreferrer"
                            className={`wbm-action-menu-item ${item.destructive ? 'is-destructive' : ''}`}
                            role="menuitem"
                            onClick={() => setOpen(false)}
                        >
                            {item.label}
                        </a>
                    );
                }
                return (
                    <button
                        key={item.label}
                        type="button"
                        className={`wbm-action-menu-item ${item.destructive ? 'is-destructive' : ''} ${item.disabled ? 'is-disabled' : ''}`}
                        role="menuitem"
                        disabled={item.disabled}
                        onClick={() => {
                            setOpen(false);
                            if (item.onClick) item.onClick();
                        }}
                    >
                        {item.label}
                    </button>
                );
            })}
        </div>
    ) : null;

    return (
        <div className="wbm-action-menu" ref={wrapRef}>
            <button
                ref={triggerRef}
                type="button"
                className="wbm-action-menu-trigger"
                aria-haspopup="menu"
                aria-expanded={open}
                aria-label={label || __('More actions', 'wp-backup-migrator')}
                onClick={() => setOpen((prev) => !prev)}
            >
                &#8943;
            </button>
            {popoverEl && portalTarget ? createPortal(popoverEl, portalTarget) : popoverEl}
        </div>
    );
}

/**
 * Clean segmented tab switcher.
 */
export function SegmentedTabs({ tabs, activeTab, onChange }) {
    return (
        <div className="wbm-segmented-tabs" role="tablist">
            {tabs.map((tab) => (
                <button
                    key={tab.id}
                    type="button"
                    role="tab"
                    aria-selected={activeTab === tab.id}
                    className={`wbm-segmented-tab ${activeTab === tab.id ? 'is-active' : ''}`}
                    onClick={() => onChange(tab.id)}
                >
                    <span>{tab.label}</span>
                    {typeof tab.count === 'number' && (
                        <span className="wbm-segmented-count">{tab.count}</span>
                    )}
                </button>
            ))}
        </div>
    );
}

/**
 * Consistent empty state block.
 */
export function EmptyState({ title, description, actionLabel, onAction, actionDisabled = false, actionTitle, actionNote }) {
    return (
        <div className="wbm-empty-state">
            <div className="wbm-empty-state-title">{title}</div>
            {description && <p className="wbm-empty-state-desc">{description}</p>}
            {actionLabel && onAction && (
                <Button
                    isPrimary
                    onClick={onAction}
                    disabled={!!actionDisabled}
                    title={actionTitle}
                    style={{ marginTop: '12px' }}
                >
                    {actionLabel}
                </Button>
            )}
            {actionNote && (
                <p style={{ margin: '8px 0 0', fontSize: '12px', color: 'var(--wbm-warning, #b45309)' }}>
                    {actionNote}
                </p>
            )}
        </div>
    );
}
