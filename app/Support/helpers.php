<?php

use App\Support\Modules\ModuleRegistry;

if (! function_exists('module_path')) {
    /** Absolute path inside Modules/<Name>/ (e.g. module_path('Core', 'database/migrations')). */
    function module_path(string $name, string $path = ''): string
    {
        return base_path('Modules/'.$name.($path !== '' ? '/'.ltrim($path, '/') : ''));
    }
}

if (! function_exists('module_enabled')) {
    /** True when Modules/<Name> exists and is enabled in modules_statuses.json. */
    function module_enabled(string $name): bool
    {
        return app(ModuleRegistry::class)->isEnabled($name);
    }
}
