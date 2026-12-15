<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Modules\Settings\Services\SecurityAlerts;
use Modules\Settings\Services\SecurityScanner;
use Modules\Settings\Services\SecurityStore;

/**
 * For deploy scripts: run it right after `git pull` / uploading a release to trust the new files.
 * Command line only (the scheduler never calls it), so a web visitor or the cron job cannot re-baseline.
 */
class SecurityBaseline extends Command
{
    protected $signature = 'security:baseline {--user=deploy : Name stored as "accepted by"}';

    protected $description = 'Scan and accept the current files as the trusted security baseline (run after a deploy)';

    public function handle(): int
    {
        $r = SecurityScanner::make()->run(300);
        if ($r['counts']['critical'] > 0 && collect($r['findings'])->contains(fn ($f) => $f['severity'] === 'critical' && $f['type'] === 'code')) {
            $this->error('Refused: the scan found critical suspicious code. Review it in System Monitor > Security first.');

            return self::FAILURE;
        }
        SecurityStore::saveBaseline(SecurityStore::lastHashes(), SecurityStore::lastAccepted(), (string) $this->option('user'));
        SecurityAlerts::handle(SecurityScanner::make()->run(300), 'baseline');
        $this->info('Baseline accepted: '.count(SecurityStore::lastHashes()).' tracked files are now trusted.');

        return self::SUCCESS;
    }
}
