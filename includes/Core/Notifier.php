<?php

namespace WBM\Core;

defined('ABSPATH') || exit;

/**
 * Email notification service for WP Backup & Migrator.
 *
 * Dispatches branded HTML administrator notifications via wp_mail() for
 * scheduled backup starts, backup job failures, and test emails.
 */
class Notifier
{
    /**
     * Parse a comma-separated list of email addresses into valid addresses.
     *
     * @param string $raw
     * @return string[]
     */
    public static function parseEmailList($raw)
    {
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $valid = [];
        foreach (explode(',', $raw) as $candidate) {
            $cleaned = sanitize_email(trim($candidate));
            if ($cleaned !== '' && is_email($cleaned) && !in_array($cleaned, $valid, true)) {
                $valid[] = $cleaned;
            }
        }

        return $valid;
    }

    /**
     * Get configured notification recipients.
     *
     * @return string[]
     */
    public static function getRecipients()
    {
        return self::parseEmailList((string) Settings::get('notification_email', ''));
    }

    /**
     * Notify configured recipients when a scheduled auto backup starts.
     *
     * @param array  $schedule
     * @param string $jobId
     * @return bool
     */
    public static function notifyScheduledBackupStarted(array $schedule, $jobId)
    {
        if (!Settings::get('notify_on_scheduled_start', true)) {
            return false;
        }

        $recipients = self::getRecipients();
        if (empty($recipients)) {
            return false;
        }

        $siteName = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $scheduleName = isset($schedule['name']) ? (string) $schedule['name'] : __('Scheduled Backup', 'wp-backup-migrator');
        $type = isset($schedule['type']) ? ucfirst((string) $schedule['type']) : 'Full';
        $nowStr = self::formatCurrentSiteTime();

        $subject = sprintf(
            __('[%1$s] Scheduled Backup Started: %2$s', 'wp-backup-migrator'),
            $siteName,
            $scheduleName
        );

        $html = self::buildHtmlEmail([
            'badge'       => __('Scheduled Backup Started', 'wp-backup-migrator'),
            'badge_bg'    => '#dbeafe',
            'badge_color' => '#1d4ed8',
            'accent'      => '#2563eb',
            'title'       => sprintf(__('Backup "%s" is now running', 'wp-backup-migrator'), $scheduleName),
            'intro'       => sprintf(
                __('Your scheduled automated backup has been triggered on %s and is currently executing in the background.', 'wp-backup-migrator'),
                $siteName
            ),
            'rows'        => [
                __('Site', 'wp-backup-migrator')        => $siteName,
                __('Site URL', 'wp-backup-migrator')    => home_url(),
                __('Schedule', 'wp-backup-migrator')    => $scheduleName,
                __('Backup Type', 'wp-backup-migrator') => $type,
                __('Job ID', 'wp-backup-migrator')      => $jobId,
                __('Started At', 'wp-backup-migrator')  => $nowStr,
            ],
            'cta_label'   => __('Monitor Backup Progress', 'wp-backup-migrator'),
            'cta_url'     => admin_url('admin.php?page=wp-backup-migrator'),
        ]);

        return self::dispatchMail($recipients, $subject, $html, $jobId, 'scheduled_start');
    }

    /**
     * Notify configured recipients when a backup job fails.
     *
     * @param array $job Raw job row from wbm_jobs.
     * @return bool
     */
    public static function notifyBackupFailed(array $job)
    {
        if (!Settings::get('notify_on_backup_failed', true)) {
            return false;
        }

        $jobType = isset($job['type']) ? (string) $job['type'] : 'full';
        if ($jobType === 'restore') {
            return false;
        }

        $recipients = self::getRecipients();
        if (empty($recipients)) {
            return false;
        }

        $siteName = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $jobId = isset($job['job_id']) ? (string) $job['job_id'] : '';
        $jobName = isset($job['name']) ? (string) $job['name'] : __('Backup Job', 'wp-backup-migrator');
        $stage = isset($job['stage']) ? (string) $job['stage'] : 'unknown';
        $errorCode = !empty($job['error_code']) ? (string) $job['error_code'] : 'unknown_error';
        $errorMessage = !empty($job['error_message']) ? (string) $job['error_message'] : __('No error details recorded.', 'wp-backup-migrator');
        $nowStr = self::formatCurrentSiteTime();

        $subject = sprintf(
            __('[%1$s] Backup Failed: %2$s', 'wp-backup-migrator'),
            $siteName,
            $jobName
        );

        $html = self::buildHtmlEmail([
            'badge'       => __('Backup Failed', 'wp-backup-migrator'),
            'badge_bg'    => '#fee2e2',
            'badge_color' => '#b91c1c',
            'accent'      => '#dc2626',
            'title'       => sprintf(__('Backup "%s" could not complete', 'wp-backup-migrator'), $jobName),
            'intro'       => sprintf(
                __('A backup job on %s encountered an error and stopped. Please review the details below and check the plugin logs.', 'wp-backup-migrator'),
                $siteName
            ),
            'alert_text'  => $errorMessage,
            'rows'        => [
                __('Site', 'wp-backup-migrator')         => $siteName,
                __('Site URL', 'wp-backup-migrator')     => home_url(),
                __('Job Name', 'wp-backup-migrator')     => $jobName,
                __('Job ID', 'wp-backup-migrator')       => $jobId,
                __('Backup Type', 'wp-backup-migrator')  => ucfirst($jobType),
                __('Failed Stage', 'wp-backup-migrator') => $stage,
                __('Error Code', 'wp-backup-migrator')   => $errorCode,
                __('Failed At', 'wp-backup-migrator')    => $nowStr,
            ],
            'cta_label'   => __('View Logs & Diagnostics', 'wp-backup-migrator'),
            'cta_url'     => admin_url('admin.php?page=wp-backup-migrator'),
        ]);

        return self::dispatchMail($recipients, $subject, $html, $jobId, 'backup_failed');
    }

    /**
     * Send a test notification email to verify wp_mail() delivery.
     *
     * @param string|null $overrideEmail Optional unsaved email list from the settings UI.
     * @return true|\WP_Error
     */
    public static function sendTestEmail($overrideEmail = null)
    {
        $recipients = ($overrideEmail !== null && trim((string) $overrideEmail) !== '')
            ? self::parseEmailList((string) $overrideEmail)
            : self::getRecipients();

        if (empty($recipients)) {
            return new \WP_Error(
                'invalid_notification_email',
                __('Please enter at least one valid email address.', 'wp-backup-migrator'),
                ['status' => 400]
            );
        }

        $siteName = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $subject = sprintf(__('[%s] WP Backup & Migrator — Test Notification', 'wp-backup-migrator'), $siteName);

        $html = self::buildHtmlEmail([
            'badge'       => __('Test Notification', 'wp-backup-migrator'),
            'badge_bg'    => '#dcfce7',
            'badge_color' => '#15803d',
            'accent'      => '#16a34a',
            'title'       => __('Email notifications are working', 'wp-backup-migrator'),
            'intro'       => sprintf(
                __('This is a test notification from WP Backup & Migrator on %s. Your site is ready to deliver automated backup alerts.', 'wp-backup-migrator'),
                $siteName
            ),
            'rows'        => [
                __('Site', 'wp-backup-migrator')       => $siteName,
                __('Site URL', 'wp-backup-migrator')   => home_url(),
                __('Recipients', 'wp-backup-migrator') => implode(', ', $recipients),
                __('Sent At', 'wp-backup-migrator')    => self::formatCurrentSiteTime(),
            ],
            'cta_label'   => __('Open Plugin Settings', 'wp-backup-migrator'),
            'cta_url'     => admin_url('admin.php?page=wp-backup-migrator'),
        ]);

        $sent = self::dispatchMail($recipients, $subject, $html, null, 'test_email');
        if (!$sent) {
            return new \WP_Error(
                'wp_mail_failed',
                __('WordPress failed to send the test email. Check your server SMTP / mail configuration.', 'wp-backup-migrator'),
                ['status' => 500]
            );
        }

        return true;
    }

    /**
     * Build a branded, email-client-compatible HTML notification body.
     *
     * @param array $data
     * @return string
     */
    private static function buildHtmlEmail(array $data)
    {
        $version = defined('WBM_VERSION') ? WBM_VERSION : '0.1.0';
        $badge = esc_html((string) ($data['badge'] ?? 'Notification'));
        $badgeBg = esc_attr((string) ($data['badge_bg'] ?? '#dbeafe'));
        $badgeColor = esc_attr((string) ($data['badge_color'] ?? '#1d4ed8'));
        $accent = esc_attr((string) ($data['accent'] ?? '#2563eb'));
        $title = esc_html((string) ($data['title'] ?? ''));
        $intro = esc_html((string) ($data['intro'] ?? ''));
        $ctaLabel = esc_html((string) ($data['cta_label'] ?? __('Open Dashboard', 'wp-backup-migrator')));
        $ctaUrl = esc_url((string) ($data['cta_url'] ?? admin_url('admin.php?page=wp-backup-migrator')));
        $rows = isset($data['rows']) && is_array($data['rows']) ? $data['rows'] : [];

        $alertHtml = '';
        if (!empty($data['alert_text'])) {
            $alertText = esc_html((string) $data['alert_text']);
            $alertLabel = esc_html__('Error Details', 'wp-backup-migrator');
            $alertHtml = <<<HTML
                <tr>
                    <td style="padding:0 28px 18px 28px;">
                        <div style="background:#fef2f2;border:1px solid #fecaca;border-left:4px solid #dc2626;border-radius:6px;padding:12px 14px;color:#991b1b;font-size:13px;line-height:1.5;">
                            <strong style="display:block;margin-bottom:4px;font-size:12px;text-transform:uppercase;letter-spacing:0.4px;">{$alertLabel}</strong>
                            {$alertText}
                        </div>
                    </td>
                </tr>
HTML;
        }

        $rowsHtml = '';
        $i = 0;
        foreach ($rows as $label => $value) {
            $rowBg = ($i % 2 === 0) ? '#f8fafc' : '#ffffff';
            $safeLabel = esc_html((string) $label);
            $safeValue = esc_html((string) $value);
            $isMono = (stripos((string) $label, 'ID') !== false || stripos((string) $label, 'Code') !== false);
            $valStyle = $isMono
                ? 'font-family:Consolas,Monaco,monospace;font-size:12px;color:#0f172a;'
                : 'font-size:13px;color:#0f172a;';
            $rowsHtml .= <<<HTML
                <tr style="background:{$rowBg};">
                    <td style="padding:10px 14px;font-size:13px;font-weight:600;color:#475569;width:36%;border-bottom:1px solid #e2e8f0;vertical-align:top;">{$safeLabel}</td>
                    <td style="padding:10px 14px;{$valStyle}border-bottom:1px solid #e2e8f0;word-break:break-word;vertical-align:top;">{$safeValue}</td>
                </tr>
HTML;
            $i++;
        }

        $brandName = esc_html__('WP Backup & Migrator', 'wp-backup-migrator');
        $footerLine = esc_html(sprintf(
            __('Sent automatically by WP Backup & Migrator v%s. You can manage email alerts under Settings → Email Notifications.', 'wp-backup-migrator'),
            $version
        ));

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{$title}</title>
</head>
<body style="margin:0;padding:0;background-color:#f1f5f9;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#0f172a;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#f1f5f9;padding:28px 14px;">
        <tr>
            <td align="center">
                <table role="presentation" width="600" cellspacing="0" cellpadding="0" border="0" style="max-width:600px;width:100%;background-color:#ffffff;border-radius:10px;overflow:hidden;border:1px solid #e2e8f0;box-shadow:0 2px 8px rgba(15,23,42,0.06);">
                    <!-- Brand Header -->
                    <tr>
                        <td style="background:#0f172a;padding:20px 28px;border-bottom:3px solid {$accent};">
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                                <tr>
                                    <td style="font-size:17px;font-weight:700;color:#ffffff;letter-spacing:-0.2px;">
                                        {$brandName}
                                    </td>
                                    <td align="right">
                                        <span style="display:inline-block;background:{$badgeBg};color:{$badgeColor};font-size:11px;font-weight:700;padding:4px 10px;border-radius:999px;text-transform:uppercase;letter-spacing:0.4px;">
                                            {$badge}
                                        </span>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <!-- Title & Intro -->
                    <tr>
                        <td style="padding:26px 28px 16px 28px;">
                            <h1 style="margin:0 0 10px 0;font-size:20px;line-height:1.3;font-weight:700;color:#0f172a;">
                                {$title}
                            </h1>
                            <p style="margin:0;font-size:14px;line-height:1.6;color:#475569;">
                                {$intro}
                            </p>
                        </td>
                    </tr>

                    {$alertHtml}

                    <!-- Details Table -->
                    <tr>
                        <td style="padding:0 28px 22px 28px;">
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="border:1px solid #e2e8f0;border-radius:6px;overflow:hidden;border-collapse:collapse;">
                                {$rowsHtml}
                            </table>
                        </td>
                    </tr>

                    <!-- Action Button -->
                    <tr>
                        <td style="padding:0 28px 28px 28px;">
                            <a href="{$ctaUrl}" style="display:inline-block;background:{$accent};color:#ffffff;text-decoration:none;font-size:14px;font-weight:600;padding:11px 20px;border-radius:6px;">
                                {$ctaLabel}
                            </a>
                        </td>
                    </tr>

                    <!-- Footer -->
                    <tr>
                        <td style="background:#f8fafc;padding:16px 28px;border-top:1px solid #e2e8f0;font-size:12px;line-height:1.5;color:#64748b;">
                            {$footerLine}
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
HTML;
    }

    /**
     * Dispatch HTML email via wp_mail() and log the outcome without throwing.
     *
     * @param string[]    $recipients
     * @param string      $subject
     * @param string      $htmlBody
     * @param string|null $jobId
     * @param string      $eventType
     * @return bool
     */
    private static function dispatchMail(array $recipients, $subject, $htmlBody, $jobId, $eventType)
    {
        if (!function_exists('wp_mail')) {
            return false;
        }

        $headers = ['Content-Type: text/html; charset=UTF-8'];
        $sent = @wp_mail($recipients, $subject, $htmlBody, $headers);

        if ($sent) {
            Logger::info(
                sprintf('Email notification (%s) sent to: %s', $eventType, implode(', ', $recipients)),
                $jobId,
                'notifications'
            );
        } else {
            Logger::warning(
                sprintf('Email notification (%s) failed to send to: %s', $eventType, implode(', ', $recipients)),
                $jobId,
                'notifications'
            );
        }

        return (bool) $sent;
    }

    /**
     * Format current WordPress site time with timezone label.
     *
     * @return string
     */
    private static function formatCurrentSiteTime()
    {
        $tz = function_exists('wp_timezone_string') ? wp_timezone_string() : 'UTC';
        $time = function_exists('wp_date') ? wp_date('Y-m-d H:i:s') : gmdate('Y-m-d H:i:s');
        return sprintf('%s (%s)', $time, $tz ?: 'UTC');
    }
}
