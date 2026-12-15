<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Modules\Settings\Services\SystemMonitor;

/** Run once on a new server (live / staging): shows what the System Monitor can read there, and why not when it cannot. Read-only. */
class MonitorCheck extends Command
{
    protected $signature = 'monitor:check';

    protected $description = 'Check which System Monitor metrics work on this server (CPU, memory, processes, disk, MySQL)';

    public function handle(): int
    {
        $this->info('System Monitor check (takes about 2 seconds)');
        $this->line('');

        $failed = 0;
        foreach (SystemMonitor::diagnose() as $row) {
            $row['ok'] ? $this->line('  <fg=green>OK  </> '.str_pad($row['name'], 22).$row['detail'])
                : $this->line('  <fg=red>FAIL</> '.str_pad($row['name'], 22).$row['detail']);
            $failed += $row['ok'] ? 0 : 1;
        }

        $this->line('');
        $this->line($failed
            ? "{$failed} item(s) unavailable on this host: the page shows \"unavailable\" for those and works for the rest."
            : 'Everything the monitor needs is readable here. Compare the numbers above with the commands in brackets.');

        return self::SUCCESS;
    }
}
