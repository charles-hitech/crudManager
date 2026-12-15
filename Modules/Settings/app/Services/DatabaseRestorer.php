<?php

namespace Modules\Settings\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Settings\Models\AppSetting;

/**
 * Restores a stored backup (.sql / .sql.gz made by DatabaseDumper) into the database it came from.
 * Safe by design: the file must be a listed backup whose SHA-256 matches its manifest, every statement is checked against a
 * short allow-list BEFORE anything runs (a tampered file cannot smuggle in anything else), a pre-restore backup of the current
 * data is written first (and the restore stops if that fails), and the tables this very request depends on (sessions, cache,
 * queue) are left alone. DDL cannot be rolled back, so the pre-restore backup is the way back.
 */
final class DatabaseRestorer
{
    public const PROGRESS_KEY = 'db_restore_progress';

    /** Cache flag read by CurrentCompany::downState(): the app is paused while the database is replaced. */
    public const FREEZE_KEY = 'db_restore_freeze';

    /** How long a running sync may take to finish before the restore gives up (nothing is changed then). */
    public static int $drainSeconds = 120;

    /** Tables a restore never touches: the admin's own session, the cache that holds the backup lock, the queue, and the Activity Log (an audit trail must never be rolled back). */
    public const SKIP = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'activity_log'];

    private const ALLOWED = [
        '/^SET\s+(NAMES\s+utf8mb4|FOREIGN_KEY_CHECKS\s*=\s*[01]|UNIQUE_CHECKS\s*=\s*[01]|SQL_MODE\s*=\s*\'NO_AUTO_VALUE_ON_ZERO\'|time_zone\s*=\s*\'\+00:00\')$/i',
        '/^DROP\s+(?:TABLE|VIEW)\s+IF\s+EXISTS\s+`[A-Za-z0-9_$]+`$/i',
        '/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`[A-Za-z0-9_$]+`\s*\(/i',
        '/^CREATE\s+(?:ALGORITHM\s*=\s*\w+\s+)?(?:SQL\s+SECURITY\s+\w+\s+)?VIEW\s+`[A-Za-z0-9_$]+`/i',
        '/^INSERT\s+INTO\s+`[A-Za-z0-9_$]+`\s*\(/i',
    ];

    /** The connection a backup folder belongs to: "central" or "tenant-ID-DB". */
    public static function connectionFor(string $dir): ?Connection
    {
        if ($dir === 'central') {
            return DB::connection();
        }
        if (preg_match('/^tenant-(\d+)-/', $dir, $m)) {
            $company = BackupManager::tenantCompanies()->firstWhere('id', (int) $m[1]);

            return $company ? BackupManager::tenantConnection($company) : null;
        }

        return null;
    }

    /**
     * What a restore of this file would do (nothing is changed).
     *
     * @return array<string,mixed>
     *
     * @throws SchemaChangeException
     */
    public static function inspect(string $file, ?Connection $override = null): array
    {
        $path = BackupManager::resolve($file);
        if (! $path) {
            throw new SchemaChangeException('file', 'That backup no longer exists.');
        }
        $dir = explode('/', $file)[0];
        $conn = $override ?? self::connectionFor($dir);
        if (! $conn) {
            throw new SchemaChangeException('file', 'The company this backup belongs to has no ready database any more.');
        }
        $meta = BackupManager::manifest($file);
        if (! empty($meta['sha256']) && ! hash_equals((string) $meta['sha256'], (string) hash_file('sha256', $path))) {
            throw new SchemaChangeException('file', 'This backup file does not match its checksum (damaged or changed). It will not be restored.');
        }
        $head = self::head($path);
        if (! str_starts_with($head, '-- Database backup of')) {
            throw new SchemaChangeException('file', 'This is not a backup made by this tool.');
        }
        $target = $conn->getDatabaseName();

        return [
            'file' => $file,
            'dir' => $dir,
            'label' => $meta['label'] ?? $dir,
            'backup_database' => $meta['database'] ?? null,
            'target_database' => $target,
            'same_database' => ! isset($meta['database']) || $meta['database'] === $target,
            'size' => (int) filesize($path),
            'tables' => $meta['tables'] ?? null,
            'rows' => $meta['rows'] ?? null,
            'created_at' => $meta['created_at'] ?? null,
            'checksum_verified' => ! empty($meta['sha256']),
            'skipped_tables' => self::SKIP,
        ];
    }

    private static function head(string $path): string
    {
        $gz = str_ends_with(strtolower($path), '.gz');
        $h = $gz ? gzopen($path, 'rb') : fopen($path, 'rb');
        if (! $h) {
            return '';
        }
        $s = (string) ($gz ? gzread($h, 200) : fread($h, 200));
        $gz ? gzclose($h) : fclose($h);

        return $s;
    }

    /** Table a statement works on, or null for SET. */
    public static function tableOf(string $stmt): ?string
    {
        return preg_match('/^(?:DROP\s+(?:TABLE|VIEW)\s+IF\s+EXISTS|CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|INSERT\s+INTO|CREATE\s+[^`]*?VIEW)\s+`([A-Za-z0-9_$]+)`/i', $stmt, $m) ? strtolower($m[1]) : null;
    }

    public static function allowed(string $stmt): bool
    {
        foreach (self::ALLOWED as $re) {
            if (preg_match($re, $stmt)) {
                return true;
            }
        }

        return false;
    }

    /** Pass 1: every statement must be on the allow-list; returns how many will run. @throws SchemaChangeException */
    public static function validate(string $path): int
    {
        $n = 0;
        foreach (SqlStatementReader::statements($path) as $i => $stmt) {
            if (! self::allowed($stmt)) {
                throw new SchemaChangeException('file', 'Statement '.($i + 1).' is not a statement this tool writes ('.mb_substr(preg_replace('/\s+/', ' ', $stmt), 0, 60).'…). The file was not restored.');
            }
            $n++;
        }

        return $n;
    }

    /** @return array<string,mixed>|null */
    public static function progress(): ?array
    {
        $p = Cache::get(self::PROGRESS_KEY);

        return is_array($p) ? $p : null;
    }

    /** Pause the app for everyone but super admins: all companies (central database) or just one (a company database). */
    public static function freeze(string $dir): void
    {
        $company = preg_match('/^tenant-(\d+)-/', $dir, $m) ? [(int) $m[1]] : [];
        Cache::put(self::FREEZE_KEY, ['all' => $company === [], 'companies' => $company, 'since' => time()], 7200); // 2 h safety net
    }

    public static function unfreeze(): void
    {
        Cache::forget(self::FREEZE_KEY);
    }

    /** Names of sync commands that are running right now (their lock file is fresh: same rule as the sync commands use). @return list<string> */
    public static function runningSyncs(): array
    {
        $out = [];
        clearstatcache(); // the wait loop polls this: never trust a cached mtime
        foreach ((array) glob(sys_get_temp_dir().'/erply_sync_*.lock') as $f) {
            if (time() - (int) @filemtime($f) < 590) {
                $out[] = preg_replace('/^erply_sync_|\.lock$/', '', basename($f));
            }
        }

        return $out;
    }

    /** Waits until no sync is running. @return list<string> what is still running after the wait (empty = ready) */
    private static function drain(callable $progress): array
    {
        $until = microtime(true) + self::$drainSeconds;
        while (($running = self::runningSyncs()) && microtime(true) < $until) {
            $progress($running);
            sleep(2);
        }

        return $running;
    }

    /**
     * Restore $file. Never throws: the result says what happened.
     *
     * @return array{ok:bool,busy?:bool,message:string,statements?:int,pre_restore?:?string,failed_at?:?int,seconds?:float}
     */
    public static function restore(string $file, ?string $by = null, ?Connection $override = null): array
    {
        try {
            $info = self::inspect($file, $override);
        } catch (SchemaChangeException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
        $lock = BackupManager::lock();
        if (! $lock) {
            return ['ok' => false, 'busy' => true, 'message' => 'A backup or restore is already running.'];
        }
        @set_time_limit(0);
        @ignore_user_abort(true);
        $started = microtime(true);
        $path = (string) BackupManager::resolve($file);
        $conn = $override ?? self::connectionFor($info['dir']);
        $pre = null;
        $done = 0;
        $total = 0;
        try {
            $total = self::validate($path);
            // 0. pause the app (the real database only: a scratch target is not what the app runs on) and wait for running syncs
            if ($override === null) {
                self::freeze($info['dir']);
                Log::warning("Database restore: app paused ({$info['dir']})");
                $still = self::drain(fn ($r) => self::mark(['state' => 'draining', 'done' => 0, 'total' => $total, 'file' => $file, 'running' => $r]));
                if ($still) {
                    throw new \RuntimeException('A sync is still running ('.implode(', ', $still).'). Nothing was changed: try again in a minute.');
                }
            }
            self::mark(['state' => 'backup', 'done' => 0, 'total' => $total, 'file' => $file]);

            // 1. the way back: a full backup of what is there now
            $b = BackupManager::backup($conn, $info['dir'], $info['label'], 'pre-restore', $by);
            if (! $b['ok']) {
                throw new \RuntimeException('Could not make the pre-restore backup, nothing was changed: '.$b['error']);
            }
            $pre = $b['file'];

            // 2. replay
            Log::warning("Database restore started: $file -> {$info['target_database']} (pre-restore backup $pre) by ".($by ?? 'unknown'));
            $skip = array_flip(self::SKIP);
            $session = (array) $conn->selectOne('SELECT @@sql_mode AS m, @@time_zone AS z');
            $conn->statement('SET FOREIGN_KEY_CHECKS=0');
            foreach (SqlStatementReader::statements($path) as $i => $stmt) {
                $table = self::tableOf($stmt);
                if ($table !== null && isset($skip[$table])) {
                    continue;
                }
                try {
                    $conn->unprepared($stmt);
                } catch (\Throwable $e) {
                    throw new RestoreFailure('Statement '.($i + 1).' failed: '.mb_substr($e->getMessage(), 0, 300), $i + 1);
                }
                $done = $i + 1;
                if ($done % 100 === 0) {
                    self::mark(['state' => 'restore', 'done' => $done, 'total' => $total, 'file' => $file]);
                }
            }
            self::resetSession($conn, $session);
        } catch (\Throwable $e) {
            self::resetSession($conn, $session ?? []);
            if ($override === null) {
                self::unfreeze();
            }
            self::mark(['state' => 'failed', 'done' => $done, 'total' => $total, 'file' => $file, 'message' => $e->getMessage()]);
            $lock->release();
            Log::error("Database restore FAILED: $file: ".$e->getMessage());

            return ['ok' => false, 'message' => $e->getMessage().($pre && $e instanceof RestoreFailure ? " The data may be half restored: restore the pre-restore backup $pre to go back." : ''),
                'pre_restore' => $pre, 'failed_at' => $e instanceof RestoreFailure ? $e->statement : null];
        }

        // 3. settings came back with the data: forget caches, close both locks again
        // An explicit $override is a scratch / test target: the application's own settings stay as they are.
        if ($override === null) {
            try {
                AppSetting::flushMemo();
                AppSetting::forgetAllCaches();
                if ($info['dir'] === 'central') {
                    UiMigrator::lock('migrations');
                    UiMigrator::lock('tools');
                }
            } catch (\Throwable) {
            }
        }
        if ($override === null) {
            self::unfreeze();
        }
        self::mark(['state' => 'done', 'done' => $total, 'total' => $total, 'file' => $file]);
        $lock->release();
        $seconds = round(microtime(true) - $started, 2);
        Log::warning("Database restore done: $file ($done statements, {$seconds}s) by ".($by ?? 'unknown'));

        return ['ok' => true, 'message' => 'Database restored.', 'statements' => $done, 'pre_restore' => $pre, 'seconds' => $seconds];
    }

    /**
     * The dump's SET lines changed this connection's sql_mode / time zone: put them back.
     *
     * @param  array<string,mixed>  $session
     */
    private static function resetSession(?Connection $conn, array $session): void
    {
        try {
            $conn?->statement('SET FOREIGN_KEY_CHECKS=1');
            $conn?->statement('SET UNIQUE_CHECKS=1');
            if (isset($session['m'])) {
                $conn->statement('SET SESSION sql_mode = ?', [$session['m']]);
            }
            if (isset($session['z'])) {
                $conn->statement('SET SESSION time_zone = ?', [$session['z']]);
            }
        } catch (\Throwable) {
        }
    }

    /** @param  array<string,mixed>  $p */
    private static function mark(array $p): void
    {
        try {
            Cache::put(self::PROGRESS_KEY, $p + ['at' => now()->toIso8601String()], 600);
        } catch (\Throwable) {
        }
    }
}
