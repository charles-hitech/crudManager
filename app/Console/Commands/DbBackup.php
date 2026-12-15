<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Modules\Core\Services\ActivityLogger;
use Modules\Settings\Services\BackupManager;

class DbBackup extends Command
{
    protected $signature = 'db:backup {--scope=all : central, tenants or all}';

    protected $description = 'Back up the database(s) to storage/app/private/backups and apply the retention rules';

    public function handle(): int
    {
        $scope = in_array($this->option('scope'), ['central', 'tenants', 'all'], true) ? $this->option('scope') : 'all';

        // The scheduler registers every cron job once per company: only the first call of a minute does the work.
        if (! Cache::add('db_backup_tick', 1, 50)) {
            $this->info('Backup already handled in this scheduler tick.');

            return self::SUCCESS;
        }

        $r = BackupManager::run($scope, 'scheduler');
        if ($r['busy']) {
            $this->warn('Another backup is already running.');

            return self::SUCCESS;
        }
        $logger = app(ActivityLogger::class);
        // Old backups go even when today's backup failed (otherwise a broken backup would also stop the clean-up).
        $removed = BackupManager::pruneAll();
        if ($removed > 0) {
            $this->info("Removed $removed old backup(s) (retention plan).");
            $logger->info("Old database backups removed by the retention plan: $removed file(s)", 'cron');
        }
        foreach ($r['results'] as $x) {
            if ($x['ok']) {
                $this->info("{$x['label']}: {$x['file']} (".round($x['size'] / 1048576, 2)." MB, {$x['rows']} rows)");
                $logger->info("Database backup created by scheduler: {$x['file']} ({$x['tables']} tables, {$x['rows']} rows, {$x['size']} bytes)", 'cron');
                if (is_array($x['remote'] ?? null)) {
                    if ($x['remote']['ok']) {
                        $this->info('  copied to the other server');
                    } else {
                        $this->warn('  other server: '.$x['remote']['message']);
                        $logger->warning("Backup copy to the other server failed ({$x['file']}): {$x['remote']['message']}", 'cron');
                    }
                }
            } else {
                $this->error("{$x['label']}: {$x['error']}");
                $logger->error("Database backup failed ({$x['label']}): {$x['error']}", 'cron');
            }
        }

        return $r['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
