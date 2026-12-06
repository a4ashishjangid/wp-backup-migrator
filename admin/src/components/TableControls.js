import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

export function BulkActionBar({ selectedCount, bulkAction, onBulkActionChange, onApply, applying }) {
    return (
        <div style={{ display: 'flex', alignItems: 'center', gap: '8px', marginBottom: '12px', flexWrap: 'wrap' }}>
            <select
                value={bulkAction}
                onChange={(e) => onBulkActionChange(e.target.value)}
                style={{ height: '30px', fontSize: '13px', minWidth: '150px' }}
                aria-label={__('Bulk Actions', 'wp-backup-migrator')}
            >
                <option value="">{__('Bulk Actions', 'wp-backup-migrator')}</option>
                <option value="delete">{__('Delete Selected', 'wp-backup-migrator')}</option>
            </select>
            <Button
                isSecondary
                isSmall
                onClick={onApply}
                disabled={!bulkAction || selectedCount === 0 || applying}
                isBusy={applying}
            >
                {__('Apply', 'wp-backup-migrator')}
            </Button>
            {selectedCount > 0 && (
                <span style={{ fontSize: '12px', color: 'var(--wbm-primary)', fontWeight: 600 }}>
                    {sprintf(__('%d selected', 'wp-backup-migrator'), selectedCount)}
                </span>
            )}
        </div>
    );
}

export function PaginationBar({ currentPage, totalItems, perPage, onPageChange }) {
    const totalPages = Math.max(1, Math.ceil(totalItems / perPage));
    if (totalItems <= perPage) {
        return null;
    }

    const startItem = (currentPage - 1) * perPage + 1;
    const endItem = Math.min(totalItems, currentPage * perPage);

    return (
        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginTop: '14px', paddingTop: '10px', borderTop: '1px solid var(--wbm-border)', fontSize: '12px', color: 'var(--wbm-text-muted)', flexWrap: 'wrap', gap: '8px' }}>
            <span>
                {sprintf(__('Showing %d–%d of %d items', 'wp-backup-migrator'), startItem, endItem, totalItems)}
            </span>
            <div style={{ display: 'flex', alignItems: 'center', gap: '6px' }}>
                <Button isSmall isSecondary onClick={() => onPageChange(1)} disabled={currentPage <= 1}>
                    &laquo;
                </Button>
                <Button isSmall isSecondary onClick={() => onPageChange(currentPage - 1)} disabled={currentPage <= 1}>
                    {__('Previous', 'wp-backup-migrator')}
                </Button>
                <span style={{ padding: '0 6px', fontWeight: 600, color: 'var(--wbm-text)' }}>
                    {sprintf(__('Page %d of %d', 'wp-backup-migrator'), currentPage, totalPages)}
                </span>
                <Button isSmall isSecondary onClick={() => onPageChange(currentPage + 1)} disabled={currentPage >= totalPages}>
                    {__('Next', 'wp-backup-migrator')}
                </Button>
                <Button isSmall isSecondary onClick={() => onPageChange(totalPages)} disabled={currentPage >= totalPages}>
                    &raquo;
                </Button>
            </div>
        </div>
    );
}
