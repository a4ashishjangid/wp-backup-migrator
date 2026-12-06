import { Spinner } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export default function LoadingState({ message }) {
    return (
        <div className="wbm-loading-state">
            <Spinner />
            <p className="wbm-loading-text">
                {message || __('Loading system diagnostics...', 'wp-backup-migrator')}
            </p>
        </div>
    );
}
