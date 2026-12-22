<?php

namespace App\Console\Commands;

use App\Support\Modules\ModuleRegistry;
use Illuminate\Console\Command;

class ModuleEnable extends Command
{
    protected $signature = 'module:enable {name}';

    protected $description = 'Enable a module (modules_statuses.json)';

    public function handle(ModuleRegistry $modules): int
    {
        $name = $this->argument('name');
        if (! $modules->exists($name)) {
            $this->error("Module {$name} does not exist.");

            return self::FAILURE;
        }
        $modules->setEnabled($name, true);
        $this->info("{$name} enabled.");

        return self::SUCCESS;
    }
}
