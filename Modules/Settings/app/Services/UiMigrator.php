<?php

namespace Modules\Settings\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Settings\Models\AppSetting;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Lets a system super admin run `php artisan migrate` from the System Monitor > Database tab.
 * Read helpers (pending list, destructive scan, dry-run SQL) feed the confirm dialog; run() does the real thing.
 * Only the central database is migrated here: tenant databases still need `php artisan tenant:migrate`.
 */
class UiMigrator
{
    /** Statements that lose or rewrite data/structure. A pending file containing one needs an extra confirmation. */
    private const DESTRUCTIVE = '/->\s*(dropColumn|dropColumns|dropIndex|dropUnique|dropPrimary|dropForeign|dropConstrainedForeignId|renameColumn|rename|change)\s*\(|Schema::\s*(drop|dropIfExists|dropColumns|rename)\s*\(|\btruncate\s*\(|DB::\s*(statement|unprepared)\s*\(\s*[\'"]\s*(DROP|TRUNCATE|DELETE|ALTER\s+TABLE\s+\S+\s+(DROP|CHANGE|MODIFY|RENAME))|->\s*delete\s*\(/i';

    /** Default for how long a lock stays open (Settings > General can change each one, 1-120 minutes). */
    public const ON_MINUTES = 10;

    /**
     * The two locks of Migrations & schema, both locked by default: "migrations" = Schema change + Run migrations; "tools" =
     * Import, Export, Search, SQL query, Structure, Operations. Each has its own auto-lock time (Settings > General).
     */
    public const LOCKS = ['migrations', 'tools'];

    private const KEYS = ['migrations' => 'ui_migrate_until', 'tools' => 'db_lock_tools_until'];

    private const MINUTE_KEYS = ['migrations' => 'migrations_auto_off_minutes', 'tools' => 'db_tools_auto_lock_minutes'];

    /** A lock turns itself off after this many minutes (its own setting in Settings > General), so it is never left open by accident. */
    public static function minutes(string $lock = 'migrations'): int
    {
        return max(1, min(120, (int) AppSetting::get(self::MINUTE_KEYS[self::name($lock)]) ?: self::ON_MINUTES));
    }

    public static function onMinutes(): int
    {
        return self::minutes('migrations');
    }

    /** How long an ALTER may wait for the table's metadata lock before it fails (see limitLockWait). */
    public const LOCK_WAIT_SECONDS = 15;

    private static function name(string $lock): string
    {
        if (! in_array($lock, self::LOCKS, true)) {
            throw new \InvalidArgumentException("Unknown lock \"$lock\".");
        }

        return $lock;
    }

    /** Migrations (Schema change, Run migrations) is open. Locked by default. */
    public static function enabled(): bool
    {
        return self::effective('migrations');
    }

    /** The Database tools (Import, Export, Search, SQL query, Structure, Operations) are open. */
    public static function toolsEnabled(): bool
    {
        return self::effective('tools');
    }

    public static function effective(string $lock): bool
    {
        return self::until($lock) !== null;
    }

    /** When this lock turns itself off, or null when it is locked. */
    public static function until(string $lock = 'migrations'): ?Carbon
    {
        $v = AppSetting::get(self::KEYS[self::name($lock)]);
        if (! $v) {
            return null;
        }
        try {
            $t = Carbon::parse($v);
        } catch (\Throwable) {
            return null;
        }

        return $t->isFuture() ? $t : null;
    }

    /** Open a lock for its own number of minutes. */
    public static function unlock(string $lock = 'migrations'): Carbon
    {
        $lock = self::name($lock);
        $t = now()->addMinutes(self::minutes($lock));
        AppSetting::setMany([self::KEYS[$lock] => $t->toIso8601String()]);

        return $t;
    }

    public static function lock(string $lock = 'migrations'): void
    {
        AppSetting::setMany([self::KEYS[self::name($lock)] => '']);
    }

    public static function switchOn(): Carbon
    {
        return self::unlock('migrations');
    }

    public static function switchOff(): void
    {
        self::lock('migrations');
    }

    /** @return array<string, array{enabled:bool,unlocked:bool,until:?string,minutes:int}> */
    public static function locks(): array
    {
        $out = [];
        foreach (self::LOCKS as $l) {
            $own = self::until($l);
            $out[$l] = ['enabled' => $own !== null, 'unlocked' => $own !== null, 'until' => $own?->toIso8601String(), 'minutes' => self::minutes($l)];
        }

        return $out;
    }

    /** What the page needs to draw the locks. The top-level enabled / until / minutes are the Migrations lock (older callers). */
    public static function state(): array
    {
        $locks = self::locks();
        $m = $locks['migrations'];

        return ['enabled' => $m['enabled'], 'until' => $m['enabled'] ? $m['until'] : null, 'minutes' => $m['minutes'], 'locks' => $locks];
    }

    /**
     * An ALTER first needs the table's metadata lock; while it waits behind a long query, every new query on that
     * table queues behind the ALTER and the app freezes. Limit that wait so the ALTER fails instead (the migration
     * stays pending and can be retried). Only the metadata-lock wait is limited: the ALTER's own running time and the
     * row-lock waits of data migrations are not touched.
     *
     * @return int|null the previous session value (null when it could not be read: nothing was changed)
     */
    private static function limitLockWait(): ?int
    {
        try {
            $previous = (int) DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS v')->v;
            DB::statement('SET SESSION lock_wait_timeout = '.(int) self::LOCK_WAIT_SECONDS);

            return $previous;
        } catch (\Throwable) {
            return null; // not MySQL / not allowed: run without the limit
        }
    }

    private static function restoreLockWait(?int $previous): void
    {
        if ($previous === null) {
            return;
        }
        try {
            DB::statement('SET SESSION lock_wait_timeout = '.$previous);
        } catch (\Throwable) {
            // the connection is gone: nothing left to restore
        }
    }

    /**
     * Pending migrations (every registered path, module migrations included), oldest first.
     *
     * @return list<array{name:string,destructive:bool}>
     */
    public static function pending(): array
    {
        $migrator = app('migrator');
        $paths = array_merge($migrator->paths(), [database_path('migrations')]);
        $files = $migrator->getMigrationFiles($paths);
        $ran = $migrator->repositoryExists() ? $migrator->getRepository()->getRan() : [];

        $out = [];
        foreach (array_diff(array_keys($files), $ran) as $name) {
            $out[] = ['name' => $name, 'destructive' => self::isDestructive((string) @file_get_contents($files[$name]))];
        }

        return $out;
    }

    public static function isDestructive(string $source): bool
    {
        // Only the up() side matters: down() legitimately drops what up() created.
        $up = preg_split('/function\s+down\s*\(/i', $source)[0];

        return (bool) preg_match(self::DESTRUCTIVE, $up);
    }

    /** The SQL a real run would execute (`migrate --pretend`), capped so a huge dump cannot flood the page. */
    public static function dryRun(): string
    {
        try {
            $out = new BufferedOutput;
            Artisan::call('migrate', ['--pretend' => true, '--force' => true], $out);
            $sql = trim($out->fetch());
        } catch (\Throwable $e) {
            $sql = 'Dry run failed: '.$e->getMessage();
        }

        return mb_strlen($sql) > 20000 ? mb_substr($sql, 0, 20000)."\n… (truncated)" : $sql;
    }

    /**
     * Run the pending migrations. `--step` makes every file its own batch so one file can be rolled back from the CLI.
     *
     * @return array{ok:bool,output:string,ran:list<string>}
     */
    public static function run(): array
    {
        $before = array_column(self::pending(), 'name');
        $ok = true;
        $previousWait = self::limitLockWait();
        try {
            $out = new BufferedOutput;
            $code = Artisan::call('migrate', ['--force' => true, '--step' => true], $out);
            $output = trim($out->fetch());
            $ok = $code === 0;
        } catch (\Throwable $e) {
            $ok = false;
            $output = 'Migration failed: '.$e->getMessage();
        } finally {
            self::restoreLockWait($previousWait);
        }

        $left = array_column(self::pending(), 'name');

        return ['ok' => $ok, 'output' => $output, 'ran' => array_values(array_diff($before, $left))];
    }
}
