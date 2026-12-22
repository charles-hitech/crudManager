<?php

namespace App\Support\Modules;

/**
 * In-house replacement for nwidart/laravel-modules: finds Modules/<Name> folders and keeps the
 * enabled/disabled state in modules_statuses.json (also read by vite-module-loader.js).
 */
class ModuleRegistry
{
    /** Modules registered before all others (the rest follow alphabetically). */
    public const FIRST = ['Core'];

    private ?array $statuses = null;

    public function __construct(
        private readonly string $modulesPath,
        private readonly string $statusFile,
    ) {}

    public function modulesPath(): string
    {
        return $this->modulesPath;
    }

    public function path(string $name, string $sub = ''): string
    {
        return $this->modulesPath.DIRECTORY_SEPARATOR.$name.($sub !== '' ? DIRECTORY_SEPARATOR.ltrim($sub, '/\\') : '');
    }

    /** All module folder names on disk, Core first. */
    public function all(): array
    {
        $names = [];
        foreach (glob($this->modulesPath.DIRECTORY_SEPARATOR.'*', GLOB_ONLYDIR) ?: [] as $dir) {
            $names[] = basename($dir);
        }
        sort($names);

        return array_values(array_unique(array_merge(array_intersect(self::FIRST, $names), $names)));
    }

    /** Enabled module names. A module missing from the status file counts as enabled. */
    public function enabled(): array
    {
        return array_values(array_filter($this->all(), fn (string $n) => $this->isEnabled($n)));
    }

    public function exists(string $name): bool
    {
        return is_dir($this->path($name));
    }

    public function isEnabled(string $name): bool
    {
        return $this->exists($name) && ($this->statuses()[$name] ?? true) === true;
    }

    public function providerClass(string $name): string
    {
        return "Modules\\{$name}\\Providers\\{$name}ServiceProvider";
    }

    public function setEnabled(string $name, bool $enabled): void
    {
        $statuses = $this->statuses();
        $statuses[$name] = $enabled;
        $this->writeStatuses($statuses);
    }

    /** Rewrite the status file: one entry per module on disk, existing values kept, new modules enabled. */
    public function sync(): void
    {
        $current = $this->statuses();
        $new = [];
        foreach ($this->all() as $name) {
            $new[$name] = $current[$name] ?? true;
        }
        $this->writeStatuses($new);
    }

    private function statuses(): array
    {
        if ($this->statuses === null) {
            $this->statuses = is_file($this->statusFile)
                ? (json_decode((string) file_get_contents($this->statusFile), true) ?: [])
                : [];
        }

        return $this->statuses;
    }

    private function writeStatuses(array $statuses): void
    {
        $this->statuses = $statuses;
        file_put_contents(
            $this->statusFile,
            json_encode($statuses, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL
        );
    }
}
