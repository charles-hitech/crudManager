<?php

namespace App\Console\Commands;

use App\Events\MonitorTick;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Modules\Settings\Models\AppSetting;
use Modules\Settings\Services\SystemMonitor;

/**
 * Pushes live CPU / memory to the System Monitor (super admins) over Reverb.
 * Reverb has no timer of its own, so this loop is the "tick". It only does work while somebody is watching:
 * the System Monitor page sets the cache flag WATCH_KEY whenever it loads, so an idle server costs nothing.
 * Scheduled every minute (routes/console.php) and also runnable under supervisor / `composer dev`.
 */
class MonitorBroadcast extends Command
{
    public const WATCH_KEY = 'rt.monitor.watch';

    protected $signature = 'monitor:broadcast {--interval=3 : Seconds between ticks} {--max-runtime=55 : Stop after this many seconds (0 = run forever)}';

    protected $description = 'Broadcast live System Monitor readings over Reverb while a super admin has the page open';

    public function handle(): int
    {
        if (! AppSetting::realtimeAvailable()) {
            $this->warn('Reverb is not configured (BROADCAST_CONNECTION=reverb and REVERB_APP_KEY); nothing to do.');

            return self::SUCCESS;
        }

        $interval = max(1, (int) $this->option('interval'));
        $max = (int) $this->option('max-runtime');
        $started = time();

        while (true) {
            if (Cache::get(self::WATCH_KEY)) {
                try {
                    event(new MonitorTick(SystemMonitor::live()));
                } catch (\Throwable $e) {
                    $this->error('Broadcast failed: '.$e->getMessage());
                    report($e);
                    sleep(10); // Reverb down: back off instead of hammering it
                }
            }
            if ($max > 0 && time() - $started + $interval >= $max) {
                return self::SUCCESS;
            }
            sleep($interval);
        }
    }
}
