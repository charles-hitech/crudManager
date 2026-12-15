<?php

if (! function_exists('module_path')) {
    /** Absolute path inside Modules/<Name>/ (e.g. module_path('Core', 'database/migrations')). */
    function module_path(string $name, string $path = ''): string
    {
        return base_path('Modules/'.$name.($path !== '' ? '/'.ltrim($path, '/') : ''));
    }
}
