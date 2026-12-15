<?php

namespace Modules\Settings\Services;

use Illuminate\Support\Facades\Storage;
use Modules\Settings\Models\AppSetting;

/**
 * Files of the security scanner (storage/app/private/security, never web-served): the trusted baseline, the last scan result,
 * the scan that is still running (it is resumable) and the list of findings an admin chose to ignore.
 * The baseline carries an HMAC keyed by APP_KEY, so a baseline file that was edited by hand is noticed and not trusted.
 */
final class SecurityStore
{
    public const DIR = 'security';

    private static function disk()
    {
        return Storage::disk('local');
    }

    /** @return array<string,mixed>|null */
    private static function read(string $name): ?array
    {
        $rel = self::DIR.'/'.$name;
        if (! self::disk()->exists($rel)) {
            return null;
        }

        return json_decode((string) self::disk()->get($rel), true) ?: null;
    }

    private static function write(string $name, array $data): void
    {
        self::disk()->makeDirectory(self::DIR);
        self::disk()->put(self::DIR.'/'.$name, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    // ---- running scan ----
    public static function state(): ?array
    {
        return self::read('state.json');
    }

    public static function saveState(array $s): void
    {
        self::write('state.json', $s);
    }

    public static function clearState(): void
    {
        self::disk()->delete(self::DIR.'/state.json');
    }

    // ---- last result ----
    public static function last(): ?array
    {
        return self::read('last_scan.json');
    }

    public static function saveLast(array $result): void
    {
        self::write('last_scan.json', $result);
    }

    /** Hashes of the tracked files at the last scan (what "Accept as baseline" freezes). @return array<string,string> */
    public static function lastHashes(): array
    {
        return self::read('last_hashes.json')['files'] ?? [];
    }

    public static function saveLastHashes(array $files, array $accepted, int $at): void
    {
        self::write('last_hashes.json', ['files' => $files, 'accepted' => $accepted, 'at' => $at]);
    }

    public static function lastHashesAt(): int
    {
        return (int) (self::read('last_hashes.json')['at'] ?? 0);
    }

    public static function lastAccepted(): array
    {
        return self::read('last_hashes.json')['accepted'] ?? [];
    }

    // ---- baseline ----
    private static function sign(array $files, array $accepted, string $createdAt): string
    {
        return hash_hmac('sha256', json_encode([$files, $accepted, $createdAt], JSON_UNESCAPED_SLASHES), (string) config('app.key'));
    }

    public static function saveBaseline(array $files, array $accepted, ?string $by): void
    {
        $at = now()->toIso8601String();
        self::write('baseline.json', ['created_at' => $at, 'created_by' => $by, 'env' => config('app.env'), 'files' => $files, 'accepted' => $accepted, 'hmac' => self::sign($files, $accepted, $at)]);
    }

    /**
     * @return array{state:'none'|'ok'|'tampered',created_at:?string,created_by:?string,files:array<string,string>,accepted:array<string,string>}
     */
    public static function baseline(): array
    {
        $b = self::read('baseline.json');
        if (! $b) {
            return ['state' => 'none', 'created_at' => null, 'created_by' => null, 'files' => [], 'accepted' => []];
        }
        $ok = isset($b['hmac'], $b['files'], $b['created_at']) && hash_equals(self::sign($b['files'], $b['accepted'] ?? [], (string) $b['created_at']), (string) $b['hmac']);

        return ['state' => $ok ? 'ok' : 'tampered', 'created_at' => $b['created_at'] ?? null, 'created_by' => $b['created_by'] ?? null, 'files' => $ok ? $b['files'] : [], 'accepted' => $ok ? ($b['accepted'] ?? []) : []];
    }

    // ---- ignore list ----
    /** @return array<string,array{path:?string,rule:?string,by:?string,at:string}> */
    public static function ignored(): array
    {
        return self::read('ignore.json') ?? [];
    }

    public static function ignore(string $id, array $meta): void
    {
        $all = self::ignored();
        $all[$id] = $meta + ['at' => now()->toIso8601String()];
        self::write('ignore.json', $all);
    }

    public static function unignore(string $id): void
    {
        $all = self::ignored();
        unset($all[$id]);
        self::write('ignore.json', $all);
    }

    // ---- summary kept in settings (cheap badges on every Monitor tab) ----
    public static function alertCount(): int
    {
        return (int) AppSetting::get('security_alerts', '0');
    }
}
