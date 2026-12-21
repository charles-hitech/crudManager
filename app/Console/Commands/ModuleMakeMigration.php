<?php

namespace App\Console\Commands;

use App\Support\Modules\ModuleRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class ModuleMakeMigration extends Command
{
    protected $signature = 'module:make-migration {name : e.g. create_invoices_table} {module : Module name}';

    protected $description = 'Create a migration in Modules/<Module>/database/migrations';

    public function handle(ModuleRegistry $modules): int
    {
        $module = Str::studly($this->argument('module'));
        if (! $modules->exists($module)) {
            $this->error("Module {$module} does not exist.");

            return self::FAILURE;
        }

        $name = Str::snake($this->argument('name'));
        $table = preg_match('/^create_(.+)_table$/', $name, $m) ? $m[1] : $name;
        $dir = $modules->path($module, 'database/migrations');
        @mkdir($dir, 0777, true);
        $file = $dir.'/'.date('Y_m_d_His').'_'.$name.'.php';
        file_put_contents($file, strtr(file_get_contents(base_path('stubs/module/migration.stub')), ['{{TABLE}}' => $table]));

        $this->info('Created '.str_replace(base_path().DIRECTORY_SEPARATOR, '', $file));

        return self::SUCCESS;
    }
}
