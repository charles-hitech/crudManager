<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Modules\Core\Services\ActivityLogger;
use Modules\Settings\Services\SecurityAlerts;
use Modules\Settings\Services\SecurityScanner;

class SecurityScan extends Command
{
    protected $signature = 'security:scan';

    protected $description = 'Scan critical files, suspicious code and security settings; alert when something new is found';

    public function handle(): int
    {
        // The scheduler registers every cron job once per company: only the first call of a tick does the work.
        if (! Cache::add('security_scan_tick', 1, 50)) {
            $this->info('Already handled in this scheduler tick.');

            return self::SUCCESS;
        }
        if (! Cache::add('security_scan_running', 1, 900)) {
            $this->warn('A scan is already running.');

            return self::SUCCESS;
        }
        @set_time_limit(0);
        try {
            $r = SecurityScanner::make()->run(300);
        } catch (\Throwable $e) {
            app(ActivityLogger::class)->error('Security scan failed: '.$e->getMessage(), 'cron');
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            Cache::forget('security_scan_running');
        }
        SecurityAlerts::handle($r, 'scheduler');
        $c = $r['counts'];
        $this->info("Scanned {$r['files']} files in {$r['seconds']}s: {$c['critical']} critical, {$c['high']} high, {$c['medium']} medium, {$c['low']} low.");
        app(ActivityLogger::class)->info("Security scan by scheduler/CLI: {$r['status']} ({$c['critical']} critical, {$c['high']} high, {$c['medium']} medium)", 'cron');

        return self::SUCCESS;
    }
}
