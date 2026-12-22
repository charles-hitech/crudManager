<?php

namespace Modules\Settings\Services;

use App\Support\CronAlerts;
use App\Support\PushNotifier;
use App\Support\Realtime;
use Modules\Core\Services\ActivityLogger;
use Modules\Settings\Models\AppSetting;

/**
 * What happens when a scan finishes: the badge numbers are saved, and when the set of high / critical findings CHANGED
 * (a new one appeared) the Activity Log gets an entry, every open System Monitor page is told over the socket and the developers
 * get one email. The same set never sends a second email; a clean scan re-arms it. Never throws.
 */
final class SecurityAlerts
{
    /** @param  array<string,mixed>  $result  SecurityScanner result */
    public static function handle(array $result, string $trigger = 'scheduler'): void
    {
        try {
            $alerts = collect($result['findings'])->filter(fn ($f) => in_array($f['severity'], ['critical', 'high'], true));
            $hash = $alerts->isEmpty() ? '' : sha1($alerts->pluck('id')->sort()->implode(','));
            $before = (string) AppSetting::get('security_alert_hash', '');
            $changed = $hash !== $before;

            AppSetting::setMany([
                'security_alerts' => (string) $alerts->count(),
                'security_last_scan_at' => (string) $result['scanned_at'],
                'security_status' => (string) $result['status'],
                'security_alert_hash' => $hash,
            ], true);

            $log = app(ActivityLogger::class);
            if ($hash !== '' && $changed) {
                $log->log($result['status'] === 'compromised' ? ActivityLogger::ERROR : ActivityLogger::WARNING, self::headline($result), 'security', [
                    'event' => 'security_alert', 'trigger' => $trigger, 'critical' => $result['counts']['critical'], 'high' => $result['counts']['high'],
                    'paths' => $alerts->pluck('path')->take(15)->implode(', '),
                ]);
                self::email($result, $alerts);
                try {
                    PushNotifier::notify('security_scan', null, $result['status'] === 'compromised' ? 'Possible compromise detected' : 'Security warning', self::headline($result), '/settings/system-monitor/security');
                } catch (\Throwable) {
                }
            } elseif ($hash === '' && $before !== '') {
                $log->info('Security scan: all earlier alerts are cleared.', 'security');
            }
            if ($changed) {
                Realtime::security();
            }
        } catch (\Throwable $e) {
            try {
                app(ActivityLogger::class)->warning('Security alert handling failed: '.$e->getMessage(), 'security');
            } catch (\Throwable) {
            }
        }
    }

    public static function headline(array $result): string
    {
        $c = $result['counts'];
        $parts = [];
        if ($c['critical']) {
            $parts[] = $c['critical'].' critical';
        }
        if ($c['high']) {
            $parts[] = $c['high'].' high';
        }

        return ($result['status'] === 'compromised' ? 'Possible compromise: ' : 'Security warning: ').implode(' and ', $parts).' finding(s) in the file scan.';
    }

    private static function email(array $result, $alerts): void
    {
        $to = CronAlerts::developerRecipients((string) AppSetting::get('developer_email', ''));
        if ($to === [] || AppSetting::get('mail_enabled', '0') !== '1') {
            return;
        }
        $appName = AppSetting::get('app_name') ?: config('app.name');
        $lines = $alerts->take(15)->map(fn ($f) => '- ['.strtoupper($f['severity']).'] '.$f['path'].($f['line'] ? ':'.$f['line'] : '').' — '.$f['message'])->implode("\n");
        $body = self::headline($result)."\n\n".$lines.($alerts->count() > 15 ? "\n… and ".($alerts->count() - 15).' more' : '')
            ."\n\nTime: ".now()->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s')
            ."\nReview: ".rtrim((string) config('app.url'), '/')."/settings/system-monitor/security\n";
        CronAlerts::send($to, "[{$appName}] ".($result['status'] === 'compromised' ? 'SECURITY ALERT: possible compromise' : 'Security warning'), $body);
    }
}
