<?php

namespace App\Support;

use App\Events\CronStatusChanged;
use App\Events\DbLocksChanged;
use App\Events\NotificationAdded;
use App\Events\SecurityScanChanged;
use App\Events\SyncActivity;
use App\Events\TablesChanged;
use Illuminate\Support\Facades\Cache;
use Modules\Company\Services\CurrentCompany;
use Modules\Settings\Models\AppSetting;
use Modules\Settings\Services\UiMigrator;

/**
 * One place that fires Reverb events for the CURRENT company (web, or cron/CLI pinned with CurrentCompany::runAs).
 * Never throws and never blocks a sync: when Reverb is not configured, switched off for the company
 * (Settings > General) or unreachable, it just does nothing and the pages keep polling.
 */
class Realtime
{
    /** Dashboard counts / sync history changed. Bursts collapse to one event per second per company. */
    public static function sync(string $entity = '', bool $throttle = true): void
    {
        self::tables();
        self::company('sync', $throttle, fn (int $cid) => new SyncActivity($cid, $entity));
    }

    /** A cron job started ("running") or finished ("ok" / "failed"). */
    public static function cron(string $job, string $state): void
    {
        self::company('cron', false, fn (int $cid) => new CronStatusChanged($cid, $job, $state));
    }

    /** Table rows changed (sync, cron, Data Studio edit): super admins reload their row counts. Global, max one per 2 seconds. */
    public static function tables(): void
    {
        try {
            if (! AppSetting::realtimeAvailable() || Cache::has('rt.down') || ! Cache::add('rt.tables', 1, 2)) {
                return;
            }
            event(new TablesChanged);
        } catch (\Throwable $e) {
            try {
                if (Cache::add('rt.down', 1, 30)) {
                    report($e);
                }
            } catch (\Throwable) {
            }
        }
    }

    /** A Database manager / Migrations / Database tools lock opened or closed: every open Migrations & schema page redraws at once. */
    public static function locks(): void
    {
        try {
            if (! AppSetting::realtimeAvailable() || Cache::has('rt.down')) {
                return;
            }
            event(new DbLocksChanged(UiMigrator::locks()));
        } catch (\Throwable $e) {
            try {
                if (Cache::add('rt.down', 1, 30)) {
                    report($e);
                }
            } catch (\Throwable) {
            }
        }
    }

    /** The security scan raised or cleared alerts: every open System Monitor page updates its badge and banner. */
    public static function security(): void
    {
        try {
            if (! AppSetting::realtimeAvailable() || Cache::has('rt.down')) {
                return;
            }
            event(new SecurityScanChanged((int) AppSetting::get('security_alerts', '0'), (string) AppSetting::get('security_status', 'ok')));
        } catch (\Throwable $e) {
            try {
                if (Cache::add('rt.down', 1, 30)) {
                    report($e);
                }
            } catch (\Throwable) {
            }
        }
    }

    /** New bell notifications for these users: their open pages refresh the bell at once. One broadcast, at most 100 users. */
    public static function notification(iterable $userIds): void
    {
        try {
            $ids = array_slice(array_values(array_unique(array_map('intval', is_array($userIds) ? $userIds : iterator_to_array($userIds, false)))), 0, 100);
            if ($ids === [] || ! AppSetting::realtimeAvailable() || Cache::has('rt.down')) {
                return;
            }
            event(new NotificationAdded($ids));
        } catch (\Throwable $e) {
            // Reverb unreachable: stop trying for 30s; the bell keeps polling.
            try {
                if (Cache::add('rt.down', 1, 30)) {
                    report($e);
                }
            } catch (\Throwable) {
            }
        }
    }

    private static function company(string $kind, bool $throttle, \Closure $make): void
    {
        try {
            if (! AppSetting::realtimeAvailable() || Cache::has('rt.down')) {
                return;
            }
            $cc = app(CurrentCompany::class);
            if (! $cc->hasContext() || ! ($cid = $cc->id()) || ! AppSetting::realtimeEnabled()) {
                return;
            }
            if ($throttle && ! Cache::add("rt.{$cid}.{$kind}", 1, 1)) {
                return;
            }
            event($make($cid));
        } catch (\Throwable $e) {
            // Reverb unreachable: stop trying for 30s (keeps syncs fast and the log quiet); pages fall back to polling.
            try {
                if (Cache::add('rt.down', 1, 30)) {
                    report($e);
                }
            } catch (\Throwable) {
            }
        }
    }
}
