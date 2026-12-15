<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Services\ActivityLogger;
use Modules\Settings\Models\AppSetting;

/** Emails the developer (Settings > General > Developer email) when a cron job keeps failing. */
class CronAlerts
{
    /** Split a comma / semicolon / whitespace separated list into unique, trimmed addresses. */
    public static function recipients(string $raw): array
    {
        return array_values(array_unique(array_filter(array_map('trim', preg_split('/[,;\s]+/', $raw) ?: []))));
    }

    /** Emails of the active users with the Developer role: they always receive developer alerts (no setup needed). */
    public static function developerUserEmails(): array
    {
        try {
            return User::where('role', User::ROLE_DEVELOPER)->where('is_active', true)
                ->whereNotNull('email')->where('email', '!=', '')->pluck('email')
                ->filter(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))->values()->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Everyone who gets a developer alert: the developer users' emails (automatic) plus the extra addresses typed in
     * Settings > General > Developer Alerts. Unique, case-insensitive.
     */
    public static function developerRecipients(string $extra): array
    {
        $out = [];
        foreach (array_merge(self::developerUserEmails(), self::recipients($extra)) as $e) {
            $out[strtolower($e)] ??= $e;
        }

        return array_values($out);
    }

    /** Sends once when the consecutive error count passes CronJobs::ALERT_AFTER; re-armed by a successful run. Never throws. */
    public static function maybeSend(array $job, int $count, string $error): void
    {
        try {
            if ($count <= CronJobs::ALERT_AFTER || AppSetting::get("cron_{$job['key']}_alerted", '0') === '1') {
                return;
            }
            $to = self::developerRecipients((string) AppSetting::get('developer_email', ''));
            if ($to === [] || AppSetting::get('mail_enabled', '0') !== '1') {
                return;
            }

            $appName = AppSetting::get('app_name') ?: config('app.name');
            $link = rtrim((string) config('app.url'), '/').'/workflow?errors=1';

            $body = "The cron job \"{$job['label']}\" has failed {$count} times in a row.\n\n"
                .'Job: '.$job['label'].' ('.($job['group'] ?? '').")\n"
                ."Error count: {$count}\n"
                .'Time: '.now()->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s')."\n\n"
                ."Last error:\n{$error}\n\n"
                ."Details: {$link}\n";

            self::send($to, "[{$appName}] Cron job failing: {$job['label']}", $body);

            AppSetting::setMany(["cron_{$job['key']}_alerted" => '1']);
        } catch (\Throwable $e) {
            app(ActivityLogger::class)->warning('Cron alert email failed: '.$e->getMessage(), 'cron');
        }
    }

    /** Send through the saved Email Setting (SMTP). Throws on failure. */
    public static function send(array $to, string $subject, string $body): void
    {
        $appName = AppSetting::get('app_name') ?: config('app.name');
        $cfg = [
            'mail_host' => AppSetting::get('mail_host', ''), 'mail_port' => AppSetting::get('mail_port', '587'),
            'mail_encryption' => AppSetting::get('mail_encryption', 'tls'), 'mail_username' => AppSetting::get('mail_username', ''),
            'mail_password' => AppSetting::getSecret('mail_password'),
        ];
        $from = AppSetting::get('mail_from_address', '');
        $fromName = AppSetting::get('mail_from_name', '') ?: $appName;

        Mail::build(AppSetting::smtpConfig($cfg))->raw($body, function ($m) use ($to, $from, $fromName, $subject) {
            $m->to($to)->from($from, $fromName)->subject($subject);
        });
    }
}
