<?php

namespace Modules\Settings\Services;

use App\Support\OpsAlerts;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Company\Models\Company;
use Modules\Core\Tenancy\TenantManager;
use Modules\Settings\Models\AppSetting;

/**
 * Backup files on the private local disk (storage/app/private/backups): one folder for the central database and one per
 * company database. A file is written as .part and renamed when complete, so a half-written dump never looks like a backup.
 * Each .sql(.gz) has a .json manifest beside it. Retention runs after every successful run.
 */
final class BackupManager
{
    public const DIR = 'backups';

    public const KEYS = ['backup_keep_count', 'backup_keep_days', 'backup_include_tenants', 'backup_gzip', 'backup_skip_data'];

    private const LOCK = 'db_backup_running';

    /** Backups and restores never run together: one shared lock. */
    public static function lock(int $seconds = 3600): ?Lock
    {
        $lock = Cache::lock(self::LOCK, $seconds);

        return $lock->get() ? $lock : null;
    }

    public static function disk()
    {
        return Storage::disk('local');
    }

    /** @return array{keep_count:int,keep_days:int,include_tenants:bool,gzip:bool,skip_data:string} */
    public static function settings(): array
    {
        return [
            'keep_count' => max(0, min(365, (int) AppSetting::get('backup_keep_count', '7'))),
            'keep_days' => max(0, min(3650, (int) AppSetting::get('backup_keep_days', '30'))),
            'include_tenants' => AppSetting::get('backup_include_tenants', '1') === '1',
            'gzip' => AppSetting::get('backup_gzip', '1') === '1' && function_exists('gzopen'),
            'skip_data' => (string) AppSetting::get('backup_skip_data', implode(',', DatabaseDumper::DEFAULT_SKIP_DATA)),
        ];
    }

    /** @param  array<string,mixed>  $in */
    public static function saveSettings(array $in): void
    {
        AppSetting::setMany([
            'backup_keep_count' => (string) max(0, min(365, (int) ($in['keep_count'] ?? 7))),
            'backup_keep_days' => (string) max(0, min(3650, (int) ($in['keep_days'] ?? 30))),
            'backup_include_tenants' => ! empty($in['include_tenants']) ? '1' : '0',
            'backup_gzip' => ! empty($in['gzip']) ? '1' : '0',
            'backup_skip_data' => implode(',', self::tableList((string) ($in['skip_data'] ?? ''))),
        ]);
    }

    /** @return list<string> */
    public static function tableList(string $csv): array
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', strtolower($csv)) ?: [] as $t) {
            if ($t !== '' && preg_match('/^[a-z0-9_]{1,64}$/', $t)) {
                $out[$t] = $t;
            }
        }

        return array_values($out);
    }

    /** @return list<string> */
    public static function skipData(): array
    {
        return self::tableList(self::settings()['skip_data']);
    }

    public static function running(): bool
    {
        $lock = Cache::lock(self::LOCK, 5);
        if ($lock->get()) {
            $lock->release();

            return false;
        }

        return true;
    }

    /**
     * Back up the central database and (when asked) every ready company database.
     *
     * @param  'central'|'tenants'|'all'  $scope
     * @return array{ok:bool,busy:bool,results:list<array<string,mixed>>}
     */
    public static function run(string $scope = 'all', string $trigger = 'manual', ?string $by = null): array
    {
        $lock = Cache::lock(self::LOCK, 3600);
        if (! $lock->get()) {
            return ['ok' => false, 'busy' => true, 'results' => []];
        }
        @set_time_limit(0);
        @ignore_user_abort(true);
        $results = [];
        try {
            if (in_array($scope, ['central', 'all'], true)) {
                $results[] = self::backup(DB::connection(), 'central', null, $trigger, $by);
            }
            if (in_array($scope, ['tenants', 'all'], true) && ($scope === 'tenants' || self::settings()['include_tenants'])) {
                foreach (self::tenantCompanies() as $company) {
                    $results[] = self::backup(self::tenantConnection($company), 'tenant-'.$company->id.'-'.preg_replace('/[^A-Za-z0-9_]/', '', (string) $company->db_name), $company->name, $trigger, $by);
                }
            }
            foreach ($results as $i => $r) {
                if ($r['ok']) {
                    self::prune($r['dir']);
                }
            }
            // Second server: the new files plus anything an earlier run could not send. A remote problem never fails the backup.
            if (BackupRemote::enabled()) {
                $sent = BackupRemote::pushPending();
                foreach ($results as $i => $r) {
                    $hit = collect($sent)->firstWhere('file', $r['file'] ?? '');
                    $results[$i]['remote'] = $hit ? ['ok' => $hit['ok'], 'message' => $hit['message']] : null;
                }
                BackupRemote::prune();
            }
        } finally {
            $lock->release();
        }

        $out = ['ok' => $results !== [] && collect($results)->every(fn ($r) => $r['ok']), 'busy' => false, 'results' => $results];
        OpsAlerts::backupFailed($out, $trigger);

        return $out;
    }

    /** @return Collection<int,Company> */
    public static function tenantCompanies()
    {
        try {
            return Company::query()->whereNotNull('db_created_at')->where('db_ready', true)->whereNotNull('db_name')->orderBy('id')->get();
        } catch (\Throwable) {
            return collect();
        }
    }

    public static function tenantConnection(Company $company): Connection
    {
        TenantManager::configure($company);

        return DB::connection(TenantManager::CONNECTION);
    }

    /** @return array<string,mixed> */
    public static function backup($conn, string $dir, ?string $label, string $trigger, ?string $by, ?array $skipData = null): array
    {
        $cfg = self::settings();
        $disk = self::disk();
        $disk->makeDirectory(self::DIR.'/'.$dir);
        $ext = $cfg['gzip'] ? 'sql.gz' : 'sql';
        $at = now();
        while ($disk->exists(self::DIR.'/'.$dir.'/db_'.$at->format('Ymd_His').'.'.$ext)) { // same second as an earlier file: never overwrite it
            $at = $at->copy()->addSecond();
        }
        $stamp = $at->format('Ymd_His');
        $rel = self::DIR.'/'.$dir."/db_$stamp.$ext";
        $abs = $disk->path($rel);
        $part = $abs.'.part';
        $started = microtime(true);
        $res = ['ok' => false, 'dir' => $dir, 'file' => $dir."/db_$stamp.$ext", 'label' => $label ?? 'Central database', 'error' => null];
        try {
            $gz = $cfg['gzip'];
            $h = $gz ? gzopen($part, 'wb6') : fopen($part, 'wb');
            if (! $h) {
                throw new \RuntimeException('The backup folder is not writable.');
            }
            try {
                $stats = DatabaseDumper::dump($conn, function (string $s) use ($h, $gz) {
                    $gz ? gzwrite($h, $s) : fwrite($h, $s);
                }, ['skip_data' => $skipData ?? self::skipData()]);
            } finally {
                $gz ? gzclose($h) : fclose($h);
            }
            if (! @rename($part, $abs)) {
                throw new \RuntimeException('Could not finish the backup file.');
            }
            $manifest = [
                'database' => $stats['database'], 'label' => $res['label'], 'tables' => $stats['tables'], 'views' => $stats['views'], 'rows' => $stats['rows'],
                'size' => (int) @filesize($abs), 'sha256' => hash_file('sha256', $abs), 'gzip' => $gz, 'trigger' => $trigger, 'by' => $by,
                'seconds' => round(microtime(true) - $started, 2), 'created_at' => now()->toIso8601String(),
            ];
            $disk->put($rel.'.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $res = array_merge($res, $manifest, ['ok' => true]);
        } catch (\Throwable $e) {
            @unlink($part);
            $res['error'] = $e->getMessage();
        }

        return $res;
    }

    /** Manifest (.json beside the file) of a listed backup. @return array<string,mixed> */
    public static function manifest(string $file): array
    {
        $rel = self::DIR.'/'.$file.'.json';

        return self::disk()->exists($rel) ? (json_decode((string) self::disk()->get($rel), true) ?: []) : [];
    }

    /** @param  array<string,mixed>  $patch */
    public static function patchManifest(string $file, array $patch): void
    {
        self::disk()->put(self::DIR.'/'.$file.'.json', json_encode(array_merge(self::manifest($file), $patch), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /** Backups of one folder, newest first. @return list<array<string,mixed>> */
    public static function list(?string $onlyDir = null): array
    {
        $disk = self::disk();
        $out = [];
        $dirs = $onlyDir ? [self::DIR.'/'.$onlyDir] : $disk->directories(self::DIR);
        foreach ($dirs as $d) {
            foreach ($disk->files($d) as $f) {
                if (! preg_match('/db_(\d{8}_\d{6})\.sql(\.gz)?$/', $f, $m)) {
                    continue;
                }
                $meta = [];
                if ($disk->exists($f.'.json')) {
                    $meta = json_decode((string) $disk->get($f.'.json'), true) ?: [];
                }
                $dir = basename($d);
                $out[] = [
                    'file' => $dir.'/'.basename($f),
                    'dir' => $dir,
                    'label' => $meta['label'] ?? ($dir === 'central' ? 'Central database' : $dir),
                    'database' => $meta['database'] ?? null,
                    'size' => (int) $disk->size($f),
                    'tables' => $meta['tables'] ?? null,
                    'rows' => $meta['rows'] ?? null,
                    'sha256' => $meta['sha256'] ?? null,
                    'trigger' => $meta['trigger'] ?? 'unknown',
                    'by' => $meta['by'] ?? null,
                    'seconds' => $meta['seconds'] ?? null,
                    'remote' => $meta['remote'] ?? null,
                    'created_at' => $meta['created_at'] ?? Carbon::createFromFormat('Ymd_His', $m[1])->toIso8601String(),
                    'stamp' => $m[1],
                ];
            }
        }
        usort($out, fn ($a, $b) => strcmp($b['stamp'], $a['stamp']) ?: strcmp($a['dir'], $b['dir']));

        return $out;
    }

    /** Absolute path of a listed backup, or null. Only exact "folder/db_stamp.sql[.gz]" names that exist are accepted. */
    public static function resolve(string $file): ?string
    {
        if (! preg_match('#^(central|tenant-\d+-[A-Za-z0-9_]*)/(db_\d{8}_\d{6}\.sql(?:\.gz)?)$#', $file)) {
            return null;
        }
        $rel = self::DIR.'/'.$file;

        return self::disk()->exists($rel) ? self::disk()->path($rel) : null;
    }

    public static function delete(string $file): bool
    {
        if (! self::resolve($file)) {
            return false;
        }
        $rel = self::DIR.'/'.$file;
        self::disk()->delete([$rel, $rel.'.json']);

        return true;
    }

    /** Retention of one folder: beyond "keep last N" or older than "keep N days" goes; the newest backup always stays. */
    public static function prune(string $dir): int
    {
        $cfg = self::settings();
        $removed = 0;
        foreach (array_values(self::list($dir)) as $i => $b) {
            if ($i === 0) {
                continue;
            }
            $tooMany = $cfg['keep_count'] > 0 && $i >= $cfg['keep_count'];
            $tooOld = $cfg['keep_days'] > 0 && Carbon::parse($b['created_at'])->lt(now()->subDays($cfg['keep_days']));
            if (($tooMany || $tooOld) && self::delete($b['file'])) {
                $removed++;
            }
        }

        return $removed;
    }

    /** Retention of every folder (the "Delete after N days" / "Keep last N" plan), also when no backup was made. @return int files removed */
    public static function pruneAll(): int
    {
        $removed = 0;
        foreach (self::disk()->directories(self::DIR) as $d) {
            $removed += self::prune(basename($d));
        }

        return $removed;
    }

    /** @return array{path:string,writable:bool,used:int,count:int,free:?int} */
    public static function disk_info(): array
    {
        $disk = self::disk();
        $disk->makeDirectory(self::DIR);
        $root = $disk->path(self::DIR);
        $all = self::list();
        $free = @disk_free_space($root);

        return [
            'path' => 'storage/app/private/'.self::DIR,
            'full_path' => str_replace('\\', '/', $root),
            'writable' => is_dir($root) && is_writable($root),
            'used' => (int) array_sum(array_column($all, 'size')),
            'count' => count($all),
            'free' => $free === false ? null : (int) $free,
        ];
    }
}
