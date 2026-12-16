<?php

use App\Support\CronJobs;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use Modules\Company\Models\MaintenanceLog;
use Modules\Company\Services\CurrentCompany;
use Modules\Settings\Models\AppSetting;
use Modules\Settings\Services\SystemMonitor;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Sync Schedule
|--------------------------------------------------------------------------
|
| Ports the hand-tuned cPanel cron schedule in CRON_SCHEDULE.md exactly
| — the minute offsets keep push commands from ever sharing a minute.
| withoutOverlapping() replaces the legacy file-lock mechanism (each
| command still also takes its own lock internally via RunsForAllModes,
| matching the legacy's lock TTLs, in case this scheduler and a leftover
| legacy cron ever run side by side during a cutover window).
|
*/

// Enabled flag + interval per job come from Settings -> Cron Jobs (see App\Support\CronJobs).
// Every company has its own settings, so each active company gets its own set of events; all reads
// and the run history happen with that company pinned (CurrentCompany::runAs).
$cronCompanyIds = [];
try {
    $cronCompanyIds = DB::table('companies')->whereNull('deleted_at')->where('is_active', true)->orderBy('id')->pluck('id')->all();
} catch (Throwable) {
    // DB not ready (fresh install / migrating): nothing to schedule yet.
}

foreach ($cronCompanyIds as $cid) {
    $as = fn (callable $fn) => app(CurrentCompany::class)->runAs((int) $cid, $fn);

    foreach ($as(fn () => CronJobs::jobs()) as $i => $job) {
        $name = $job['key'].'_c'.$cid;
        if (! empty($job['command'])) {
            // Maintenance commands (log:clear, db:backup, security:scan) do not take --company.
            $event = Schedule::command($job['command'])->name($name);
        } else {
            $event = Schedule::call(fn () => $as(fn () => CronJobs::callUrl($job)))->name($name);
        }

        // Seconds-based jobs run several times a minute; all others follow their minute / cron-expression schedule.
        ($sec = $as(fn () => CronJobs::seconds($job))) ? CronJobs::everySeconds($event, $sec) : $event->cron($as(fn () => CronJobs::schedule($job, $i)));

        $event
            ->withoutOverlapping()
            // A company that is down (or "down all") runs nothing; checked on every tick so it takes effect at once.
            ->when(fn () => ! app(CurrentCompany::class)->isDown((int) $cid))
            ->when(fn () => $as(fn () => CronJobs::due($job)))
            // Save the last run (date/time, result, duration) for this company's Cron Jobs tab.
            ->before(fn () => $as(fn () => CronJobs::markStart($job)))
            ->onSuccess(fn () => $as(fn () => CronJobs::markEnd($job, true)))
            ->onFailure(fn () => $as(fn () => CronJobs::markEnd($job, false)));
    }
}

// Heartbeat for the super admin System Monitor: shows whether the server cron (schedule:run) is alive. Never throws.
Schedule::call(function () {
    try {
        Cache::put(SystemMonitor::HEARTBEAT_KEY, now()->timestamp, 3600);
    } catch (Throwable) {
    }
})->everyMinute()->name('scheduler-heartbeat');

// Login Security history older than 90 days is deleted.
Schedule::call(fn () => \App\Support\LoginSecurityLog::prune())->daily()->name('login-security-prune');

// SyncCare Agent as watchdog: while the agent is ON it checks system / security health and sends alerts nobody sent yet.
Schedule::command('agent:watchdog')->everyMinute()->name('agent-watchdog')->withoutOverlapping(2);

// Live System Monitor over Reverb: a ~55s loop started every minute; it idles unless a super admin has the page open.
Schedule::command('monitor:broadcast --max-runtime=55')->everyMinute()->name('monitor-broadcast')->withoutOverlapping(2)->runInBackground();

// Maintenance auto up: CurrentCompany already treats an expired "down until" as up, so this only tidies the flags
// (and logs it) once the time has passed.
Schedule::call(function () {
    try {
        $db = DB::class;
        $expired = $db::table('companies')->where('is_down', true)->whereNotNull('down_until')->where('down_until', '<=', now());
        foreach ($expired->get(['id', 'name', 'down_until']) as $c) {
            Log::info("Company #{$c->id} {$c->name}: maintenance ended, auto up.");
            // History: an "auto up" event at the planned time (only when the period is still open there).
            if (MaintenanceLog::isOpen((int) $c->id)) {
                MaintenanceLog::upAuto((int) $c->id, $c->down_until);
            }
        }
        $expired->update(['is_down' => false, 'down_at' => null, 'down_until' => null, 'down_message' => null]);

        $sys = $db::table('app_settings')->whereNull('company_id')->whereNull('deleted_at')->where('setting_key', 'system_down_until')->value('setting_value');
        if ($sys && Carbon::parse($sys)->isPast()) {
            if (MaintenanceLog::isOpen(null)) {
                MaintenanceLog::upAuto(null, $sys);
            }
            AppSetting::setMany(['system_down' => '0', 'system_down_at' => null, 'system_down_until' => null, 'system_down_message' => null]);
            Log::info('All companies: maintenance ended, auto up.');
        }
    } catch (Throwable) {
        // DB not ready (fresh install / migrating).
    }
})->everyMinute()->name('maintenance-auto-up')->withoutOverlapping();
