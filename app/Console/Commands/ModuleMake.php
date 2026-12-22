<?php

namespace App\Console\Commands;

use App\Support\Modules\ModuleRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class ModuleMake extends Command
{
    protected $signature = 'module:make {name : Module name, e.g. Invoice}';

    protected $description = 'Scaffold a new module in Modules/<Name> (providers, routes, controller, Inertia page)';

    public function handle(ModuleRegistry $modules): int
    {
        $name = Str::studly($this->argument('name'));
        if (! preg_match('/^[A-Z][A-Za-z0-9]*$/', $name)) {
            $this->error('Module name must be letters/digits, e.g. Invoice.');

            return self::FAILURE;
        }
        if ($modules->exists($name)) {
            $this->error("Module {$name} already exists.");

            return self::FAILURE;
        }

        $vars = ['{{NAME}}' => $name, '{{LOWER}}' => Str::lower($name), '{{KEBAB}}' => Str::kebab($name)];

        foreach ([
            'app/Http/Controllers', 'app/Models', 'app/Services', 'config', 'database/factories', 'database/migrations',
            'database/seeders', 'lang', 'resources/js/Pages', 'resources/views', 'tests',
        ] as $dir) {
            @mkdir($modules->path($name, $dir), 0777, true);
            file_put_contents($modules->path($name, $dir.'/.gitkeep'), '');
        }

        foreach ([
            'provider' => "app/Providers/{$name}ServiceProvider.php",
            'route-provider' => 'app/Providers/RouteServiceProvider.php',
            'event-provider' => 'app/Providers/EventServiceProvider.php',
            'controller' => "app/Http/Controllers/{$name}Controller.php",
            'routes-web' => 'routes/web.php',
            'routes-api' => 'routes/api.php',
            'page' => 'resources/js/Pages/Index.vue',
        ] as $stub => $target) {
            $file = $modules->path($name, $target);
            @mkdir(dirname($file), 0777, true);
            file_put_contents($file, strtr(file_get_contents(base_path("stubs/module/{$stub}.stub")), $vars));
        }

        $modules->setEnabled($name, true);

        $this->info("Module {$name} created in Modules/{$name} and enabled.");
        $this->line('Ready to use: no composer step needed (classes load through App\\Support\\Modules\\ModuleAutoloader).');

        return self::SUCCESS;
    }
}
