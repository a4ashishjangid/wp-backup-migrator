import { useState, useEffect } from '@wordpress/element';
import { Card, CardHeader, CardBody, Button, Spinner, Notice, RangeControl, SelectControl, TextControl, CheckboxControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export default function SettingsView() {
    const [settings, setSettings] = useState(null);
    const [initialSettings, setInitialSettings] = useState(null);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [sendingTestEmail, setSendingTestEmail] = useState(false);
    const [notice, setNotice] = useState(null);

    const appData = window.wbmData || {};
    const restUrl = appData.restUrl || '/wp-json/wp-backup-migrator/v1/';
    const nonce = appData.nonce || '';

    useEffect(() => {
        const fetchSettings = async () => {
            try {
                const res = await fetch(`${restUrl}settings`, {
                    headers: { 'X-WP-Nonce': nonce },
                });
                if (res.ok) {
                    const data = await res.json();
                    setSettings(data);
                    setInitialSettings(data);
                }
            } catch (err) {
                setNotice({ status: 'error', message: err.message });
            } finally {
                setLoading(false);
            }
        };

        fetchSettings();
    }, []);

    const isDirty = settings && initialSettings && JSON.stringify(settings) !== JSON.stringify(initialSettings);

    const handleReset = () => {
        if (initialSettings) {
            setSettings({ ...initialSettings });
        }
    };

    const handleSave = async () => {
        setSaving(true);
        setNotice(null);
        try {
            const res = await fetch(`${restUrl}settings`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce,
                },
                body: JSON.stringify(settings),
            });
            if (!res.ok) {
                throw new Error(`HTTP ${res.status}`);
            }
            const updated = await res.json();
            setSettings({ ...updated, clear_http_auth: false });
            setInitialSettings({ ...updated, clear_http_auth: false });
            setNotice({ status: 'success', message: __('Settings saved successfully.', 'wp-backup-migrator') });
        } catch (err) {
            setNotice({ status: 'error', message: err.message });
        } finally {
            setSaving(false);
        }
    };

    const handleSendTestEmail = async () => {
        setSendingTestEmail(true);
        setNotice(null);
        try {
            const res = await fetch(`${restUrl}settings/test-email`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce,
                },
                body: JSON.stringify({ email: settings?.notification_email || '' }),
            });
            const data = await res.json();
            if (!res.ok) {
                throw new Error(data?.message || `HTTP ${res.status}`);
            }
            setNotice({ status: 'success', message: data?.message || __('Test email sent successfully.', 'wp-backup-migrator') });
        } catch (err) {
            setNotice({ status: 'error', message: err.message });
        } finally {
            setSendingTestEmail(false);
        }
    };

    if (loading) {
        return (
            <div style={{ textAlign: 'center', padding: '24px' }}>
                <Spinner />
                <p>{__('Loading settings...', 'wp-backup-migrator')}</p>
            </div>
        );
    }

    return (
        <div className="wbm-settings-view">
            {notice && (
                <div style={{ marginBottom: '16px' }}>
                    <Notice status={notice.status} isDismissible onRemove={() => setNotice(null)}>
                        <p>{notice.message}</p>
                    </Notice>
                </div>
            )}

            <div className="wbm-settings-grid">
                <Card className="wbm-card">
                    <CardHeader><strong>{__('Worker & Execution', 'wp-backup-migrator')}</strong></CardHeader>
                    <CardBody>
                        <RangeControl
                            label={__('Worker Slice Time Budget (Seconds)', 'wp-backup-migrator')}
                            value={settings?.worker_time_budget || 15}
                            onChange={(val) => setSettings({ ...settings, worker_time_budget: val })}
                            min={5}
                            max={30}
                            help={__('Time allocated to each worker execution slice before yielding and saving progress. Lower values prevent 504 timeouts on shared hosts.', 'wp-backup-migrator')}
                        />

                        <div style={{ marginTop: '16px' }}>
                            <RangeControl
                                label={__('Server Throttle Delay (Milliseconds)', 'wp-backup-migrator')}
                                value={settings?.server_throttle_ms || 0}
                                onChange={(val) => setSettings({ ...settings, server_throttle_ms: val })}
                                min={0}
                                max={500}
                                step={25}
                                help={__('Optional micro-pause between batch slices to reduce CPU load on entry-level shared hosting.', 'wp-backup-migrator')}
                            />
                        </div>
                    </CardBody>
                </Card>

                <Card className="wbm-card">
                    <CardHeader><strong>{__('Archive & Compression', 'wp-backup-migrator')}</strong></CardHeader>
                    <CardBody>
                        <SelectControl
                            label={__('Default Archive Compression', 'wp-backup-migrator')}
                            value={settings?.compression || 'deflate'}
                            options={[
                                { label: __('Deflate (Compressed - standard size)', 'wp-backup-migrator'), value: 'deflate' },
                                { label: __('Store (No compression - fast)', 'wp-backup-migrator'), value: 'store' },
                            ]}
                            onChange={(val) => setSettings({ ...settings, compression: val })}
                            help={__('Store mode trades larger archive files for faster backup generation on CPU-constrained servers.', 'wp-backup-migrator')}
                        />
                    </CardBody>
                </Card>

                <Card className="wbm-card">
                    <CardHeader><strong>{__('Logging & Retention', 'wp-backup-migrator')}</strong></CardHeader>
                    <CardBody>
                        <SelectControl
                            label={__('Log Severity Level', 'wp-backup-migrator')}
                            value={settings?.log_level || 'info'}
                            options={[
                                { label: __('Debug (Verbose logging)', 'wp-backup-migrator'), value: 'debug' },
                                { label: __('Info (Standard operational events)', 'wp-backup-migrator'), value: 'info' },
                                { label: __('Warning (Warnings and errors only)', 'wp-backup-migrator'), value: 'warning' },
                                { label: __('Error (Critical failures only)', 'wp-backup-migrator'), value: 'error' },
                            ]}
                            onChange={(val) => setSettings({ ...settings, log_level: val })}
                            help={__('Controls the minimum severity recorded in the database activity log.', 'wp-backup-migrator')}
                        />
                    </CardBody>
                </Card>

                <Card className="wbm-card">
                    <CardHeader><strong>{__('HTTP Basic Auth (Protected Sites)', 'wp-backup-migrator')}</strong></CardHeader>
                    <CardBody>
                        <TextControl
                            label={__('HTTP Auth Username', 'wp-backup-migrator')}
                            value={settings?.http_auth_username || ''}
                            onChange={(val) => setSettings({ ...settings, http_auth_username: val, clear_http_auth: false })}
                            placeholder={__('Optional (.htpasswd username)', 'wp-backup-migrator')}
                            autoComplete="off"
                        />
                        <div style={{ marginTop: '12px' }}>
                            <TextControl
                                label={__('HTTP Auth Password', 'wp-backup-migrator')}
                                type="password"
                                value={settings?.http_auth_password || ''}
                                onChange={(val) => setSettings({ ...settings, http_auth_password: val, clear_http_auth: false })}
                                placeholder={settings?.has_http_auth_password ? __('Saved (leave blank to keep existing)', 'wp-backup-migrator') : __('Enter password', 'wp-backup-migrator')}
                                autoComplete="new-password"
                                help={__('Used for same-site WP-Cron loopback requests when the site is behind HTTP Basic Authentication. Stored encrypted.', 'wp-backup-migrator')}
                            />
                        </div>
                        {(settings?.http_auth_username || settings?.has_http_auth_password) && (
                            <div style={{ marginTop: '8px' }}>
                                <Button
                                    isSmall
                                    isDestructive
                                    onClick={() => setSettings({
                                        ...settings,
                                        http_auth_username: '',
                                        http_auth_password: '',
                                        has_http_auth_password: false,
                                        clear_http_auth: true,
                                    })}
                                >
                                    {__('Clear HTTP Auth Credentials', 'wp-backup-migrator')}
                                </Button>
                            </div>
                        )}
                    </CardBody>
                </Card>

                <Card className="wbm-card">
                    <CardHeader><strong>{__('Email Notifications', 'wp-backup-migrator')}</strong></CardHeader>
                    <CardBody>
                        <TextControl
                            label={__('Notification Email Address(es)', 'wp-backup-migrator')}
                            type="text"
                            value={settings?.notification_email || ''}
                            onChange={(val) => setSettings({ ...settings, notification_email: val })}
                            placeholder="admin@example.com"
                            help={__('Receive email alerts via WordPress (wp_mail). Separate multiple addresses with commas.', 'wp-backup-migrator')}
                        />
                        <div style={{ marginTop: '12px', display: 'flex', flexDirection: 'column', gap: '8px' }}>
                            <CheckboxControl
                                label={__('Send email when a scheduled auto backup starts', 'wp-backup-migrator')}
                                checked={settings?.notify_on_scheduled_start ?? true}
                                onChange={(val) => setSettings({ ...settings, notify_on_scheduled_start: val })}
                            />
                            <CheckboxControl
                                label={__('Send email when a backup fails', 'wp-backup-migrator')}
                                checked={settings?.notify_on_backup_failed ?? true}
                                onChange={(val) => setSettings({ ...settings, notify_on_backup_failed: val })}
                            />
                        </div>
                        <div style={{ marginTop: '12px' }}>
                            <Button
                                isSecondary
                                isSmall
                                isBusy={sendingTestEmail}
                                disabled={sendingTestEmail || !(settings?.notification_email || '').trim()}
                                onClick={handleSendTestEmail}
                            >
                                {sendingTestEmail ? __('Sending...', 'wp-backup-migrator') : __('Send Test Email', 'wp-backup-migrator')}
                            </Button>
                        </div>
                    </CardBody>
                </Card>

                <Card className="wbm-card">
                    <CardHeader><strong>{__('Storage & Privacy', 'wp-backup-migrator')}</strong></CardHeader>
                    <CardBody>
                        <div className="wbm-kv-grid">
                            <div className="wbm-kv-item">
                                <span className="wbm-kv-label">{__('Storage Root Constant', 'wp-backup-migrator')}</span>
                                <span className="wbm-kv-value wbm-mono">WBM_STORAGE_DIR</span>
                            </div>
                            <div className="wbm-kv-item">
                                <span className="wbm-kv-label">{__('Credential Redaction', 'wp-backup-migrator')}</span>
                                <span className="wbm-kv-value">{__('Enabled (Passwords, tokens, and keys stripped from logs)', 'wp-backup-migrator')}</span>
                            </div>
                        </div>
                    </CardBody>
                </Card>
            </div>

            <div className={`wbm-sticky-save-bar ${isDirty ? 'is-dirty' : ''}`}>
                <span style={{ fontSize: '13px', color: isDirty ? 'var(--wbm-text)' : 'var(--wbm-text-muted)', fontWeight: isDirty ? 500 : 400 }}>
                    {isDirty
                        ? __('You have unsaved configuration changes.', 'wp-backup-migrator')
                        : __('All settings are up to date.', 'wp-backup-migrator')}
                </span>
                <div style={{ display: 'flex', gap: '8px' }}>
                    {isDirty && (
                        <Button isSecondary onClick={handleReset} disabled={saving}>
                            {__('Discard Changes', 'wp-backup-migrator')}
                        </Button>
                    )}
                    <Button isPrimary onClick={handleSave} isBusy={saving} disabled={!isDirty && !saving}>
                        {__('Save Settings', 'wp-backup-migrator')}
                    </Button>
                </div>
            </div>
        </div>
    );
}
