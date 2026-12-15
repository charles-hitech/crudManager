<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Push / bell alerts for operations trouble: backups, API connections, failed queue jobs, user / role changes.
 * Each one is throttled so it cannot flood the bell, never contains a secret, and never throws.
 */
final class OpsAlerts
{
    private static function send(string $event, string $throttleKey, int $seconds, string $title, string $body, string $url): void
    {
        try {
            if ($throttleKey !== '' && ! Cache::add('push.ops.'.$throttleKey, 1, $seconds)) {
                return;
            }
            PushNotifier::notify($event, null, $title, mb_substr($body, 0, 300), $url);
        } catch (\Throwable) {
        }
    }

    /** A backup run that did not finish OK (scheduler or manual). */
    public static function backupFailed(array $run, string $trigger): void
    {
        if (($run['busy'] ?? false) || ($run['ok'] ?? true)) {
            return;
        }
        $bad = collect($run['results'] ?? [])->filter(fn ($r) => ! ($r['ok'] ?? false))->map(fn ($r) => ($r['dir'] ?? 'backup').': '.($r['message'] ?? 'failed'))->take(3)->implode('; ');
        self::send('backup', 'backupfail', 3600, 'Backup failed', ($bad !== '' ? $bad : 'The database backup did not finish.')." (trigger: {$trigger})", '/settings/migrate');
    }

    /** Restore started / finished / failed (the schema audit calls this). */
    public static function restore(string $event, string $message): void
    {
        $title = match ($event) {
            'restore_done' => 'Database restored',
            'restore_failed' => 'Database restore FAILED',
            default => 'Database restore started',
        };
        self::send('backup', '', 0, $title, $message, '/logs?category=database');
    }

    /** The ERPLY / Shopify connection is rejected (bad or expired token / credentials). Once per service per hour. */
    public static function apiRejected(string $service, string $detail): void
    {
        self::send('api_failed', 'api.'.strtolower($service), 3600, "{$service} connection failed", $detail, '/logs?category='.(strtolower($service) === 'erply' ? 'erply' : 'shopify'));
    }

    /** Failed jobs pile up: alert when the failed_jobs table reaches the limit (once an hour). */
    public static function failedJobs(int $limit = 10): void
    {
        try {
            $n = DB::table('failed_jobs')->count();
        } catch (\Throwable) {
            return;
        }
        if ($n >= $limit) {
            self::send('queue_failed', 'failedjobs', 3600, 'Queue has failed jobs', "{$n} jobs are in the failed list. Check the queue worker and the jobs.", '/logs?level=error');
        }
    }

    /** A user or role was created / changed / removed. */
    public static function accessChanged(string $what, string $by, string $category = 'user'): void
    {
        self::send('user_changes', '', 0, 'User / role change', "{$what} (by {$by})", '/logs?category='.$category);
    }
}
