<?php

namespace App\Console\Commands;

use App\Support\Modules\ModuleRegistry;
use Illuminate\Console\Command;

class ModuleList extends Command
{
    protected $signature = 'module:list';

    protected $description = 'List modules and whether they are enabled';

    public function handle(ModuleRegistry $modules): int
    {
        $this->table(['Module', 'Status', 'Path'], array_map(fn ($n) => [
            $n, $modules->isEnabled($n) ? 'enabled' : 'disabled', 'Modules/'.$n,
        ], $modules->all()));

        return self::SUCCESS;
    }
}
