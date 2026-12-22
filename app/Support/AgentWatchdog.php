<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Core\Services\ActivityLogger;
use Modules\Settings\Models\AppSetting;
use Modules\Settings\Services\BackupManager;

/**
 * The SyncCare Agent as a watchdog. While the agent is ON it looks for system / security trouble by itself and, when an
 * issue is active and nobody was alerted about it yet, sends the alert at once (bell + push + developer email + Activity Log).
 * Each issue has a marker: alerted once, repeated every REPEAT_HOURS while it lasts, re-armed when it is gone.
 * Never throws: a failing check or a failing alert must not break anything.
 */
final class AgentWatchdog
{
    public const MARKERS = 'agent.watchdog.alerted';

    public const REPEAT_HOURS = 6;

    /** Most single alerts per run; the rest goes out as ONE summary (no flood on the first run after a deploy). */
    public const MAX_PER_RUN = 5;

    /** Test seam: when set, called as fn(array $issue) instead of sending. */
    public static ?\Closure $sender = null;

    /** Test seam: replaces the checks with a fixed issue list. */
    public static ?\Closure $issueSource = null;

    /** Is the agent switched on (Settings > General) for the CURRENT company? */
    public static function enabled(): bool
    {
        return AppSetting::voiceAgentEnabled();
    }

    /**
     * Active problems right now.
     *
     * @return list<array{key:string,event:string,title:string,detail:string,url:string,severity:string}>
     */
    public static function issues(): array
    {
        if (self::$issueSource) {
            return (self::$issueSource)();
        }
        $issues = [];
        foreach (['failedJobs', 'cronFailing', 'queueStuck', 'backup', 'database', 'reverb', 'disk', 'security'] as $check) {
            try {
                foreach (self::$check() as $i) {
                    $issues[] = $i;
                }
            } catch (\Throwable) {
                // a broken check is skipped, the others still run
            }
        }

        return $issues;
    }

    /** Check, then alert every issue nobody was told about. Returns the number of alerts sent. */
    public static function run(): int
    {
        if (! self::enabled()) {
            return 0;
        }
        $issues = self::issues();
        $marks = (array) Cache::get(self::MARKERS, []);
        $now = time();
        $keys = array_column($issues, 'key');
        $marks = array_intersect_key($marks, array_flip($keys)); // gone => re-armed

        $due = array_values(array_filter($issues, fn ($i) => ! isset($marks[$i['key']]) || $now - (int) $marks[$i['key']] >= self::REPEAT_HOURS * 3600));
        $sent = 0;
        foreach (array_slice($due, 0, self::MAX_PER_RUN) as $i) {
            self::deliver($i);
            $sent++;
        }
        if (count($due) > self::MAX_PER_RUN) {
            $rest = array_slice($due, self::MAX_PER_RUN);
            self::deliver([
                'key' => 'summary', 'event' => 'system', 'severity' => 'high', 'url' => '/settings/system-monitor',
                'title' => count($rest).' more problems found',
                'detail' => implode('; ', array_map(fn ($i) => $i['title'], array_slice($rest, 0, 10))),
            ]);
            $sent++;
        }
        foreach ($due as $i) {
            $marks[$i['key']] = $now;
        }
        Cache::put(self::MARKERS, $marks, now()->addDays(2));

        return $sent;
    }

    private static function deliver(array $i): void
    {
        if (self::$sender) {
            (self::$sender)($i);

            return;
        }
        try {
            PushNotifier::notify($i['event'], null, $i['title'], mb_substr($i['detail'], 0, 300), $i['url']);
        } catch (\Throwable) {
        }
        try {
            $to = CronAlerts::recipients((string) AppSetting::get('developer_email', ''));
            $to = array_values(array_unique(array_merge($to, CronAlerts::developerUserEmails())));
            if ($to && AppSetting::get('mail_host', '') !== '') {
                CronAlerts::send($to, '[Alert] '.$i['title'], "The SyncCare Agent found a problem:\n\n{$i['title']}\n{$i['detail']}\n\nOpen: ".url($i['url'])."\n");
            }
        } catch (\Throwable) {
        }
        try {
            $log = app(ActivityLogger::class);
            $msg = "SyncCare Agent raised an alert: {$i['title']} - {$i['detail']}";
            $i['severity'] === 'critical' ? $log->error($msg, 'system') : $log->warning($msg, 'system');
        } catch (\Throwable) {
        }
    }

    private static function issue(string $key, string $event, string $title, string $detail, string $url, string $severity = 'high'): array
    {
        return compact('key', 'event', 'title', 'detail', 'url', 'severity');
    }

    // ------------------------------------------------------------------ checks

    private static function failedJobs(): array
    {
        $n = DB::table('failed_jobs')->count();

        return $n >= 10 ? [self::issue('failed_jobs', 'queue_failed', 'Queue has failed jobs', "{$n} jobs are in the failed list. Check the queue worker and the jobs.", '/logs?level=error')] : [];
    }

    private static function cronFailing(): array
    {
        $s = CronJobs::errorSummary();

        return ($s['count'] ?? 0) > 0 ? [self::issue('cron_failing', 'cron_failed', 'Cron jobs are failing', implode(', ', array_slice($s['jobs'], 0, 5)), '/settings/cron')] : [];
    }

    private static function queueStuck(): array
    {
        if (config('queue.default') !== 'database') {
            return [];
        }
        $old = DB::table('jobs')->whereNull('reserved_at')->where('available_at', '<=', time() - 600)->count();

        return $old > 0 ? [self::issue('queue_stuck', 'queue_failed', 'Queue is not being worked', "{$old} job(s) wait for more than 10 minutes. Is the queue worker running?", '/settings/system-monitor')] : [];
    }

    private static function backup(): array
    {
        $last = BackupManager::list()[0]['created_at'] ?? null;
        if ($last === null || Carbon::parse($last)->gt(now()->subHours(36))) {
            return [];
        }

        return [self::issue('backup_old', 'backup', 'No recent database backup', 'The last backup is from '.Carbon::parse($last)->diffForHumans().'.', '/settings/migrate')];
    }

    private static function database(): array
    {
        DB::select('select 1');

        return [];
    }

    private static function reverb(): array
    {
        return AppSetting::realtimeAvailable() && Cache::has('rt.down')
            ? [self::issue('reverb_down', 'system', 'Live updates (Reverb) are down', 'The socket server does not answer. Pages fall back to polling.', '/settings/system-monitor', 'medium')]
            : [];
    }

    private static function disk(): array
    {
        $free = @disk_free_space(base_path());
        $total = @disk_total_space(base_path());
        if (! $free || ! $total || $free / $total >= 0.10) {
            return [];
        }

        return [self::issue('disk_low', 'system', 'Disk space is low', round($free / $total * 100, 1).'% free ('.round($free / 1073741824, 1).' GB).', '/settings/system-monitor', 'critical')];
    }

    private static function security(): array
    {
        $out = [];
        $status = (string) AppSetting::get('security_status', '');
        $alerts = (int) AppSetting::get('security_alerts', '0');
        if (in_array($status, ['compromised', 'danger'], true) && $alerts > 0) {
            $out[] = self::issue('security_alerts', 'security_scan', $status === 'compromised' ? 'Possible compromise detected' : 'Security warning', "{$alerts} critical / high finding(s) are open.", '/settings/security', $status === 'compromised' ? 'critical' : 'high');
        }
        $at = (string) AppSetting::get('security_last_scan_at', '');
        if ($at !== '') {
            $when = ctype_digit($at) ? Carbon::createFromTimestamp((int) $at) : Carbon::parse($at);
            if ($when->lt(now()->subHours(12))) {
                $out[] = self::issue('security_stale', 'security_scan', 'Security scan has not run', 'The last scan is from '.$when->diffForHumans().'. The scheduler may not be running.', '/settings/security', 'medium');
            }
        }

        return $out;
    }
}
