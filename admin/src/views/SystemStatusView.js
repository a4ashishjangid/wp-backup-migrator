import { useState, useEffect } from '@wordpress/element';
import { Card, CardHeader, CardBody, Notice, Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import LoadingState from '../components/LoadingState';

export default function SystemStatusView() {
    const [diagnostics, setDiagnostics] = useState(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);

    const fetchDiagnostics = () => {
        setLoading(true);
        setError(null);

        const restUrl = window.wbmData?.restUrl;
        const nonce = window.wbmData?.nonce;

        if (!restUrl) {
            setError(__('REST API configuration is missing.', 'wp-backup-migrator'));
            setLoading(false);
            return;
        }

        fetch(restUrl + 'system-status', {
            headers: {
                'X-WP-Nonce': nonce || '',
            },
        })
            .then((res) => {
                if (!res.ok) {
                    throw new Error(__('Server returned HTTP ', 'wp-backup-migrator') + res.status);
                }
                return res.json();
            })
            .then((data) => {
                setDiagnostics(data);
                setLoading(false);
            })
            .catch((err) => {
                setError(err.message || __('Failed to fetch system diagnostics.', 'wp-backup-migrator'));
                setLoading(false);
            });
    };

    useEffect(() => {
        fetchDiagnostics();
    }, []);

    // 1. Loading State
    if (loading) {
        return <LoadingState message={__('Evaluating environment diagnostics...', 'wp-backup-migrator')} />;
    }

    // 2. Error State
    if (error) {
        return (
            <div className="wbm-system-status-container">
                <Notice status="error" isDismissible={false} className="wbm-status-notice">
                    <p>
                        <strong>{__('Unable to retrieve system diagnostics.', 'wp-backup-migrator')}</strong>
                    </p>
                    <p>{error}</p>
                    <div style={{ marginTop: '12px' }}>
                        <Button isSecondary onClick={fetchDiagnostics}>
                            {__('Retry Check', 'wp-backup-migrator')}
                        </Button>
                    </div>
                </Notice>
            </div>
        );
    }

    // 3. Success State
    if (!diagnostics) {
        return null;
    }

    const { status, can_backup, environment, foundation_extensions, backup_extensions, optional_extensions } = diagnostics;

    const getBadgeClass = (statusType) => {
        switch (statusType) {
            case 'pass':
                return 'wbm-badge wbm-badge-pass';
            case 'warning':
                return 'wbm-badge wbm-badge-warning';
            case 'fail':
                return 'wbm-badge wbm-badge-fail';
            case 'info':
            default:
                return 'wbm-badge wbm-badge-info';
        }
    };

    return (
        <div className="wbm-system-status-container">
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '16px' }}>
                <Notice
                    status={status === 'ok' ? (can_backup ? 'success' : 'warning') : 'error'}
                    isDismissible={false}
                    className="wbm-status-notice"
                    style={{ flex: 1, margin: 0, marginRight: '16px' }}
                >
                    <p style={{ margin: 0 }}>
                        <strong>
                            {status === 'ok'
                                ? (can_backup
                                    ? __('Environment satisfies all foundation and backup requirements.', 'wp-backup-migrator')
                                    : __('Foundation requirements satisfied. Some backup capabilities are missing.', 'wp-backup-migrator'))
                                : __('Foundation environment check failed. Plugin operations blocked.', 'wp-backup-migrator')}
                        </strong>
                    </p>
                </Notice>
                <Button isSecondary onClick={fetchDiagnostics}>
                    {__('Refresh', 'wp-backup-migrator')}
                </Button>
            </div>

            <div className="wbm-status-grid">
                {/* Environment Specifications */}
                <Card className="wbm-card">
                    <CardHeader>
                        <strong>{__('Environment Specifications', 'wp-backup-migrator')}</strong>
                    </CardHeader>
                    <CardBody>
                        <table className="wbm-table">
                            <thead>
                                <tr>
                                    <th>{__('Metric', 'wp-backup-migrator')}</th>
                                    <th>{__('Required', 'wp-backup-migrator')}</th>
                                    <th>{__('Detected Value', 'wp-backup-migrator')}</th>
                                    <th>{__('Status', 'wp-backup-migrator')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {environment && Object.entries(environment).map(([key, item]) => (
                                    <tr key={key}>
                                        <td><strong>{item.label}</strong></td>
                                        <td>{item.required || '—'}</td>
                                        <td>{item.value}</td>
                                        <td>
                                            <span className={getBadgeClass(item.status)}>
                                                {item.status.toUpperCase()}
                                            </span>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </CardBody>
                </Card>

                {/* Foundation Requirements */}
                <Card className="wbm-card">
                    <CardHeader>
                        <strong>{__('Foundation Requirements (Mandatory)', 'wp-backup-migrator')}</strong>
                    </CardHeader>
                    <CardBody>
                        <p className="description" style={{ marginBottom: '10px' }}>
                            {__('These PHP extensions are required for plugin activation and basic operation.', 'wp-backup-migrator')}
                        </p>
                        <table className="wbm-table">
                            <thead>
                                <tr>
                                    <th>{__('Extension', 'wp-backup-migrator')}</th>
                                    <th>{__('Status', 'wp-backup-migrator')}</th>
                                    <th>{__('Details', 'wp-backup-migrator')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {foundation_extensions && Object.entries(foundation_extensions).map(([key, item]) => (
                                    <tr key={key}>
                                        <td><strong>{item.label}</strong></td>
                                        <td>
                                            <span className={getBadgeClass(item.status)}>
                                                {item.status.toUpperCase()}
                                            </span>
                                        </td>
                                        <td>{item.message}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </CardBody>
                </Card>
            </div>

            <div className="wbm-status-grid">
                {/* Backup & Capability Diagnostics */}
                <Card className="wbm-card">
                    <CardHeader>
                        <strong>{__('Backup & Migration Capabilities (Non-blocking)', 'wp-backup-migrator')}</strong>
                    </CardHeader>
                    <CardBody>
                        <p className="description" style={{ marginBottom: '10px' }}>
                            {__('These extensions do not block activation, but are required for backup archives and migration workflows.', 'wp-backup-migrator')}
                        </p>
                        <table className="wbm-table">
                            <thead>
                                <tr>
                                    <th>{__('Capability', 'wp-backup-migrator')}</th>
                                    <th>{__('Status', 'wp-backup-migrator')}</th>
                                    <th>{__('Details', 'wp-backup-migrator')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {backup_extensions && Object.entries(backup_extensions).map(([key, item]) => (
                                    <tr key={key}>
                                        <td><strong>{item.label}</strong></td>
                                        <td>
                                            <span className={getBadgeClass(item.status)}>
                                                {item.status.toUpperCase()}
                                            </span>
                                        </td>
                                        <td>{item.message}</td>
                                    </tr>
                                ))}
                                {optional_extensions && Object.entries(optional_extensions).map(([key, item]) => (
                                    <tr key={key}>
                                        <td><strong>{item.label}</strong></td>
                                        <td>
                                            <span className={getBadgeClass(item.status)}>
                                                {item.status.toUpperCase()}
                                            </span>
                                        </td>
                                        <td>{item.message}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </CardBody>
                </Card>
            </div>
        </div>
    );
}
