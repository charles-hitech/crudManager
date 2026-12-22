<?php

namespace App\Console\Commands;

use App\Support\Modules\ModuleRegistry;
use Illuminate\Console\Command;

class ModuleDisable extends Command
{
    protected $signature = 'module:disable {name}';

    protected $description = 'Disable a module (modules_statuses.json)';

    public function handle(ModuleRegistry $modules): int
    {
        $name = $this->argument('name');
        if (! $modules->exists($name)) {
            $this->error("Module {$name} does not exist.");

            return self::FAILURE;
        }
        if (in_array($name, ModuleRegistry::FIRST, true)) {
            $this->error("{$name} is required by the other modules and cannot be disabled.");

            return self::FAILURE;
        }
        $modules->setEnabled($name, false);
        $this->info("{$name} disabled.");

        return self::SUCCESS;
    }
}
