import { Component } from '@wordpress/element';
import { Card, CardBody, Notice, Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export default class ErrorBoundary extends Component {
    constructor(props) {
        super(props);
        this.state = {
            hasError: false,
            errorMessage: '',
        };
    }

    static getDerivedStateFromError(error) {
        return {
            hasError: true,
            errorMessage: error?.message || __('An unexpected UI error occurred.', 'wp-backup-migrator'),
        };
    }

    componentDidCatch(error, errorInfo) {
        // Output to browser console only; zero external telemetry or tracking.
        if (typeof console !== 'undefined' && console.error) {
            console.error('WBM UI ErrorBoundary caught error:', error, errorInfo);
        }
    }

    handleReload = () => {
        if (typeof window !== 'undefined') {
            // Bust cache on manual reload from error state
            const url = new URL(window.location.href);
            url.searchParams.set('_wbm_r', Date.now().toString());
            window.location.href = url.toString();
        }
    };

    render() {
        if (this.state.hasError) {
            return (
                <Card className="wbm-error-boundary-card">
                    <CardBody>
                        <Notice status="error" isDismissible={false}>
                            <p>
                                <strong>{__('Unable to render WP Backup & Migrator interface.', 'wp-backup-migrator')}</strong>
                            </p>
                            <p className="wbm-error-message">{this.state.errorMessage}</p>
                            <div style={{ marginTop: '12px' }}>
                                <Button variant="secondary" onClick={this.handleReload}>
                                    {__('Reload Page', 'wp-backup-migrator')}
                                </Button>
                            </div>
                        </Notice>
                    </CardBody>
                </Card>
            );
        }

        return this.props.children;
    }
}
