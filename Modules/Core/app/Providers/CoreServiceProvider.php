<?php

namespace Modules\Core\Providers;

use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
use Modules\Core\Console\Commands\TenantActivateCommand;
use Modules\Core\Console\Commands\TenantCreateCommand;
use Modules\Core\Console\Commands\TenantDumpSchemaCommand;
use Modules\Core\Console\Commands\TenantMigrateCommand;
use Modules\Core\Console\Commands\TenantMoveBackCommand;
use Modules\Core\Console\Commands\TenantMoveDataCommand;
use Modules\Core\Console\Commands\TenantPurgeCentralCommand;
use Modules\Core\Services\ActivityLogger;
use Modules\Core\Services\ModeManager;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class CoreServiceProvider extends ServiceProvider
{

    protected string $name = 'Core';

    protected string $nameLower = 'core';

    /**
     * Boot the application events.
     */
    public function boot(): void
    {
        $this->registerCommands();
        $this->refreshTenantBaselineAfterMigrate();
        $this->registerCommandSchedules();
        $this->registerTranslations();
        $this->registerConfig();
        $this->registerViews();
        $this->loadMigrationsFrom(module_path($this->name, 'database/migrations'));
    }

    /**
     * Local development only: after `php artisan migrate` rewrite database/schema/tenant-baseline.sql from the
     * migrated database, so nobody has to remember `tenant:dump-schema`. The command only touches the file when
     * the schema really changed, and any problem here (a half-migrated database, no DB) is ignored.
     * Servers (production / staging) never rewrite it: the committed file is what `tenant:create` loads there.
     */
    protected function refreshTenantBaselineAfterMigrate(): void
    {
        if (! config('tenancy.visible') || ! $this->app->runningInConsole() || ! $this->app->environment('local') || $this->app->runningUnitTests()) {
            return;
        }

        $this->app['events']->listen(MigrationsEnded::class, function ($event) {
            if ($event->method !== 'up') {
                return;
            }
            try {
                Artisan::call('tenant:dump-schema', ['--quiet-unchanged' => true]);
            } catch (\Throwable) {
                // never break a migration because the baseline could not be refreshed
            }
        });
    }

    /**
     * Register the service provider.
     */
    public function register(): void
    {
        $this->app->singleton(ModeManager::class);
        $this->app->singleton(ActivityLogger::class);

        $this->app->register(EventServiceProvider::class);
        $this->app->register(RouteServiceProvider::class);
    }

    /**
     * Register commands in the format of Command::class
     */
    protected function registerCommands(): void
    {
        // tenant:* commands are hidden unless config('tenancy.visible') (TENANCY_VISIBLE=true).
        if (! config('tenancy.visible')) {
            return;
        }

        $this->commands([
            TenantDumpSchemaCommand::class,
            TenantCreateCommand::class,
            TenantMigrateCommand::class,
            TenantActivateCommand::class,
            TenantMoveDataCommand::class,
            TenantMoveBackCommand::class,
            TenantPurgeCentralCommand::class,
        ]);
    }

    /**
     * Register command Schedules.
     */
    protected function registerCommandSchedules(): void
    {
        // $this->app->booted(function () {
        //     $schedule = $this->app->make(Schedule::class);
        //     $schedule->command('inspire')->hourly();
        // });
    }

    /**
     * Register translations.
     */
    public function registerTranslations(): void
    {
        $langPath = resource_path('lang/modules/'.$this->nameLower);

        if (is_dir($langPath)) {
            $this->loadTranslationsFrom($langPath, $this->nameLower);
            $this->loadJsonTranslationsFrom($langPath);
        } else {
            $this->loadTranslationsFrom(module_path($this->name, 'lang'), $this->nameLower);
            $this->loadJsonTranslationsFrom(module_path($this->name, 'lang'));
        }
    }

    /**
     * Register config.
     */
    protected function registerConfig(): void
    {
        $relativeConfigPath = 'config';
        $configPath = module_path($this->name, $relativeConfigPath);

        if (is_dir($configPath)) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($configPath));

            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $relativePath = str_replace($configPath.DIRECTORY_SEPARATOR, '', $file->getPathname());
                    $configKey = $this->nameLower.'.'.str_replace([DIRECTORY_SEPARATOR, '.php'], ['.', ''], $relativePath);
                    $key = ($relativePath === 'config.php') ? $this->nameLower : $configKey;

                    $this->publishes([$file->getPathname() => config_path($relativePath)], 'config');
                    $this->mergeConfigFrom($file->getPathname(), $key);
                }
            }
        }
    }

    /**
     * Register views.
     */
    public function registerViews(): void
    {
        $viewPath = resource_path('views/modules/'.$this->nameLower);
        $sourcePath = module_path($this->name, 'resources/views');

        $this->publishes([$sourcePath => $viewPath], ['views', $this->nameLower.'-module-views']);

        $this->loadViewsFrom(array_merge($this->getPublishableViewPaths(), [$sourcePath]), $this->nameLower);

    }

    /**
     * Get the services provided by the provider.
     */
    public function provides(): array
    {
        return [];
    }

    private function getPublishableViewPaths(): array
    {
        $paths = [];
        foreach (config('view.paths') as $path) {
            if (is_dir($path.'/modules/'.$this->nameLower)) {
                $paths[] = $path.'/modules/'.$this->nameLower;
            }
        }

        return $paths;
    }
}
