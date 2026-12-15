<?php

namespace App\Console\Commands;

use App\Support\LaravelLog;
use Illuminate\Console\Command;
use Modules\Core\Services\ActivityLogger;

class ClearLaravelLog extends Command
{
    protected $signature = 'log:clear';

    protected $description = 'Empty the Laravel log files in storage/logs';

    public function handle(): int
    {
        $freed = LaravelLog::clear('scheduler');
        $this->info('Laravel log cleared ('.round($freed / 1024, 1).' KB freed).');
        app(ActivityLogger::class)->info('Laravel log cleared by scheduler/CLI ('.round($freed / 1024, 1).' KB)', 'cron');

        return self::SUCCESS;
    }
}
