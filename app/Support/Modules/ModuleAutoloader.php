<?php

namespace App\Support\Modules;

/**
 * One autoload rule for every module, so composer.json needs no per-module lines and a new module
 * (php artisan module:make) works at once, without `composer dump-autoload`.
 *
 *   Modules\<Name>\Database\Factories\X -> Modules/<Name>/database/factories/X.php
 *   Modules\<Name>\Database\Seeders\X   -> Modules/<Name>/database/seeders/X.php
 *   Modules\<Name>\Tests\X              -> Modules/<Name>/tests/X.php
 *   Modules\<Name>\X                    -> Modules/<Name>/app/X.php
 *
 * Registered from composer's "files" (app/Support/modules_autoload.php), like helpers.php.
 */
final class ModuleAutoloader
{
    private const PREFIX = 'Modules\\';

    /** Namespace sub-prefix (after the module name) => folder inside the module. Checked in order; the rest maps to app/. */
    private const SUB_PATHS = [
        'Database\\Factories\\' => 'database/factories/',
        'Database\\Seeders\\' => 'database/seeders/',
        'Tests\\' => 'tests/',
    ];

    private static bool $registered = false;

    public static function register(string $modulesPath): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        $modulesPath = rtrim($modulesPath, '/\\');
        spl_autoload_register(static function (string $class) use ($modulesPath): void {
            if (! str_starts_with($class, self::PREFIX)) {
                return;
            }
            $rest = substr($class, strlen(self::PREFIX));
            $cut = strpos($rest, '\\');
            if ($cut === false) {
                return;
            }
            $module = substr($rest, 0, $cut);
            $relative = substr($rest, $cut + 1);

            $dir = 'app/';
            foreach (self::SUB_PATHS as $subPrefix => $subDir) {
                if (str_starts_with($relative, $subPrefix)) {
                    $dir = $subDir;
                    $relative = substr($relative, strlen($subPrefix));
                    break;
                }
            }

            $file = $modulesPath.'/'.$module.'/'.$dir.str_replace('\\', '/', $relative).'.php';
            if (is_file($file)) {
                require $file;
            }
        }, true, true);
    }
}
