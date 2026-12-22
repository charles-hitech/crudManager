<?php

namespace Modules\Settings\Services;

use App\Support\SecretCrypt;
use Carbon\Carbon;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Modules\Settings\Models\AppSetting;

/**
 * Keeps a copy of every backup on ANOTHER server (SFTP or FTP) so a backup survives the web server dying.
 * Files go to "{root}/{central|tenant-ID-DB}/db_*.sql[.gz]" (+ .json manifest). A remote problem never fails the local backup:
 * it is written into the manifest (remote.ok / error) and retried by the next run ("catch-up").
 * Secrets (password, private key) are stored encrypted and never leave the server again: the UI only learns "saved".
 */
final class BackupRemote
{
    public const DRIVERS = ['sftp', 'ftp'];

    /** Tests plug a fake disk in here. @var (\Closure():Filesystem)|null */
    public static ?\Closure $diskResolver = null;

    /** @return array<string,mixed> without secrets */
    public static function settings(): array
    {
        $g = fn (string $k, string $d = '') => (string) AppSetting::get('backup_remote_'.$k, $d);

        return [
            'enabled' => $g('enabled', '0') === '1',
            'driver' => in_array($g('driver', 'sftp'), self::DRIVERS, true) ? $g('driver', 'sftp') : 'sftp',
            'host' => self::plain('host'),
            'port' => (int) ($g('port') ?: ($g('driver', 'sftp') === 'ftp' ? 21 : 22)),
            'username' => self::plain('username'),
            'root' => $g('root', '/backups'),
            'ssl' => $g('ssl', '0') === '1',
            'passive' => $g('passive', '1') === '1',
            'keep_count' => max(0, min(365, (int) $g('keep_count', '14'))),
            'keep_days' => max(0, min(3650, (int) $g('keep_days', '60'))),
            'password_set' => AppSetting::getSecret('backup_remote_password') !== null,
            'key_set' => AppSetting::getSecret('backup_remote_key') !== null,
        ];
    }

    /** Host / username are stored encrypted; a value saved in plain text before that still reads (and is encrypted on the next save). */
    private static function plain(string $name): string
    {
        return SecretCrypt::read(AppSetting::get('backup_remote_'.$name));
    }

    public static function enabled(): bool
    {
        return (self::settings()['enabled'] && self::settings()['host'] !== '') || self::$diskResolver !== null;
    }

    /**
     * @param  array<string,mixed>  $in  password / key: '' keeps the saved one, a text replaces it, `clear_secrets` removes both
     */
    public static function save(array $in): void
    {
        $vals = [
            'backup_remote_enabled' => ! empty($in['enabled']) ? '1' : '0',
            'backup_remote_driver' => in_array($in['driver'] ?? 'sftp', self::DRIVERS, true) ? $in['driver'] : 'sftp',
            'backup_remote_host' => AppSetting::encryptOrEmpty(trim((string) ($in['host'] ?? ''))),
            'backup_remote_port' => (string) max(1, min(65535, (int) ($in['port'] ?? 22))),
            'backup_remote_username' => AppSetting::encryptOrEmpty(trim((string) ($in['username'] ?? ''))),
            'backup_remote_root' => '/'.trim(str_replace(['\\', '..'], ['/', ''], (string) ($in['root'] ?? '/backups')), '/'),
            'backup_remote_ssl' => ! empty($in['ssl']) ? '1' : '0',
            'backup_remote_passive' => ! empty($in['passive']) ? '1' : '0',
            'backup_remote_keep_count' => (string) max(0, min(365, (int) ($in['keep_count'] ?? 14))),
            'backup_remote_keep_days' => (string) max(0, min(3650, (int) ($in['keep_days'] ?? 60))),
        ];
        if (! empty($in['clear_secrets'])) {
            $vals['backup_remote_password'] = '';
            $vals['backup_remote_key'] = '';
        }
        foreach (['password' => 'backup_remote_password', 'key' => 'backup_remote_key'] as $field => $key) {
            $v = (string) ($in[$field] ?? '');
            if ($v !== '') {
                $vals[$key] = AppSetting::encrypt($v);
            }
        }
        AppSetting::setMany($vals);
    }

    /** The remote disk (SFTP / FTP, rooted at the configured path). */
    public static function disk(): Filesystem
    {
        if (self::$diskResolver) {
            return (self::$diskResolver)();
        }
        $s = self::settings();
        $base = ['host' => $s['host'], 'username' => $s['username'], 'port' => $s['port'], 'root' => $s['root'], 'timeout' => 30, 'throw' => true];
        if ($s['driver'] === 'ftp') {
            $cfg = $base + ['driver' => 'ftp', 'password' => (string) AppSetting::getSecret('backup_remote_password'), 'passive' => $s['passive'], 'ssl' => $s['ssl']];
        } else {
            $cfg = $base + ['driver' => 'sftp', 'password' => (string) AppSetting::getSecret('backup_remote_password')];
            if (($key = AppSetting::getSecret('backup_remote_key')) !== null) {
                $cfg['privateKey'] = $key;
            }
        }

        return Storage::build($cfg);
    }

    /** @return array{ok:bool,message:string,ms:?int} */
    public static function test(): array
    {
        $t = microtime(true);
        try {
            $d = self::disk();
            $probe = '.write-test-'.bin2hex(random_bytes(4));
            $d->put($probe, 'ok');
            $ok = $d->get($probe) === 'ok';
            $d->delete($probe);

            return ['ok' => $ok, 'message' => $ok ? 'Connected: a test file was written, read and removed.' : 'Connected, but the test file could not be read back.', 'ms' => (int) round((microtime(true) - $t) * 1000)];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => self::clean($e), 'ms' => null];
        }
    }

    /** Copy one local backup (file + manifest) to the remote. @return array{ok:bool,message:string} */
    public static function push(string $file): array
    {
        $path = BackupManager::resolve($file);
        if (! $path) {
            return ['ok' => false, 'message' => 'That backup no longer exists.'];
        }
        try {
            $d = self::disk();
            $h = fopen($path, 'rb');
            $d->writeStream($file, $h);
            if (is_resource($h)) {
                fclose($h);
            }
            if ((int) $d->size($file) !== (int) filesize($path)) {
                throw new \RuntimeException('The copy on the other server has a different size.');
            }
            BackupManager::patchManifest($file, ['remote' => ['ok' => true, 'at' => now()->toIso8601String(), 'driver' => self::$diskResolver ? 'test' : self::settings()['driver'], 'error' => null]]);
            $d->put($file.'.json', json_encode(BackupManager::manifest($file), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return ['ok' => true, 'message' => 'Copied to the other server.'];
        } catch (\Throwable $e) {
            $msg = self::clean($e);
            try {
                BackupManager::patchManifest($file, ['remote' => ['ok' => false, 'at' => now()->toIso8601String(), 'error' => $msg]]);
            } catch (\Throwable) {
            }

            return ['ok' => false, 'message' => $msg];
        }
    }

    /** Copies every local backup that is not on the other server yet (newest first, at most $max). @return list<array<string,mixed>> */
    public static function pushPending(int $max = 5): array
    {
        $out = [];
        foreach (BackupManager::list() as $b) {
            if (count($out) >= $max) {
                break;
            }
            if (empty($b['remote']['ok'])) {
                $out[] = ['file' => $b['file']] + self::push($b['file']);
            }
        }

        return $out;
    }

    /** Backups on the other server, newest first. @return list<array<string,mixed>> */
    public static function list(): array
    {
        $d = self::disk();
        $out = [];
        foreach ($d->directories() as $dir) {
            $dir = basename($dir);
            if ($dir !== 'central' && ! preg_match('/^tenant-\d+-/', $dir)) {
                continue;
            }
            foreach ($d->files($dir) as $f) {
                if (! preg_match('/db_(\d{8}_\d{6})\.sql(\.gz)?$/', $f, $m)) {
                    continue;
                }
                $file = $dir.'/'.basename($f);
                $out[] = ['file' => $file, 'dir' => $dir, 'size' => (int) $d->size($f), 'stamp' => $m[1], 'created_at' => Carbon::createFromFormat('Ymd_His', $m[1])->toIso8601String(), 'local' => BackupManager::resolve($file) !== null];
            }
        }
        usort($out, fn ($a, $b) => strcmp($b['stamp'], $a['stamp']) ?: strcmp($a['dir'], $b['dir']));

        return $out;
    }

    /** Download a remote backup into the local backup folder (checksum-verified). @return array{ok:bool,message:string} */
    public static function pull(string $file): array
    {
        if (! preg_match('#^(central|tenant-\d+-[A-Za-z0-9_]*)/(db_\d{8}_\d{6}\.sql(?:\.gz)?)$#', $file)) {
            return ['ok' => false, 'message' => 'Not a backup name.'];
        }
        if (BackupManager::resolve($file)) {
            return ['ok' => true, 'message' => 'Already on this server.'];
        }
        $local = BackupManager::disk();
        $rel = BackupManager::DIR.'/'.$file;
        $part = null;
        try {
            $d = self::disk();
            if (! $d->exists($file)) {
                throw new \RuntimeException('That backup is not on the other server.');
            }
            $local->makeDirectory(dirname($rel));
            $abs = $local->path($rel);
            $part = $abs.'.part';
            $in = $d->readStream($file);
            $out = fopen($part, 'wb');
            stream_copy_to_stream($in, $out);
            fclose($out);
            if (is_resource($in)) {
                fclose($in);
            }
            $meta = $d->exists($file.'.json') ? (json_decode((string) $d->get($file.'.json'), true) ?: []) : [];
            if (! empty($meta['sha256']) && ! hash_equals((string) $meta['sha256'], (string) hash_file('sha256', $part))) {
                throw new \RuntimeException('The downloaded file does not match its checksum.');
            }
            rename($part, $abs);
            $local->put($rel.'.json', json_encode($meta + ['label' => $file], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return ['ok' => true, 'message' => 'Downloaded from the other server.'];
        } catch (\Throwable $e) {
            if ($part) {
                @unlink($part);
            }

            return ['ok' => false, 'message' => self::clean($e)];
        }
    }

    public static function delete(string $file): bool
    {
        if (! preg_match('#^(central|tenant-\d+-[A-Za-z0-9_]*)/(db_\d{8}_\d{6}\.sql(?:\.gz)?)$#', $file)) {
            return false;
        }
        try {
            self::disk()->delete([$file, $file.'.json']);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** The remote's own retention (keep last N / N days, newest of each folder always stays). @return int files removed */
    public static function prune(): int
    {
        $s = self::settings();
        $removed = 0;
        try {
            $byDir = [];
            foreach (self::list() as $b) {
                $byDir[$b['dir']][] = $b;
            }
            foreach ($byDir as $items) {
                foreach (array_values($items) as $i => $b) {
                    if ($i === 0) {
                        continue;
                    }
                    $tooMany = $s['keep_count'] > 0 && $i >= $s['keep_count'];
                    $tooOld = $s['keep_days'] > 0 && Carbon::parse($b['created_at'])->lt(now()->subDays($s['keep_days']));
                    if (($tooMany || $tooOld) && self::delete($b['file'])) {
                        $removed++;
                    }
                }
            }
        } catch (\Throwable) {
        }

        return $removed;
    }

    /** Error text without paths / credentials. */
    private static function clean(\Throwable $e): string
    {
        $m = preg_replace('/\s+/', ' ', $e->getMessage()) ?? '';
        foreach ([self::plain('host'), self::plain('username')] as $secret) { // the login never leaves in an error text
            if (strlen($secret) >= 3) {
                $m = str_ireplace($secret, '***', $m);
            }
        }

        return mb_substr($m !== '' ? $m : class_basename($e), 0, 240);
    }
}
