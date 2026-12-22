<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Reverb connection settings kept in the database (Settings > General > Live updates, super admin only) instead of .env.
 * One Reverb server for every company, so these are global app_settings rows (company_id NULL).
 * The secret is stored encrypted (SecretCrypt). When the DB has no key, the .env values keep working.
 *
 *  - Server side (Laravel -> Reverb, and the reverb:start process): host / port / scheme, applied to config at boot.
 *  - Browser side: public host / port / scheme + the public app key, handed to the page as an Inertia prop at runtime,
 *    so no npm build is needed when they change.
 */
final class ReverbSettings
{
    public const KEYS = [
        'reverb_app_id', 'reverb_app_key', 'reverb_app_secret',
        'reverb_host', 'reverb_port', 'reverb_scheme',
        'reverb_public_host', 'reverb_public_port', 'reverb_public_scheme',
        'reverb_auto_start',
    ];

    private const CACHE_KEY = 'reverb.settings';

    /** @return array<string, string> only the keys that have a value */
    public static function stored(): array
    {
        try {
            return Cache::rememberForever(self::CACHE_KEY, fn () => DB::table('app_settings')
                ->whereNull('company_id')->whereNull('deleted_at')->whereIn('setting_key', self::KEYS)
                ->pluck('setting_value', 'setting_key')->filter(fn ($v) => $v !== null && $v !== '')->all());
        } catch (\Throwable) {
            return [];
        }
    }

    /** Override broadcasting + reverb config from the database. No-op while no app key is saved there. */
    public static function apply(): void
    {
        $s = self::stored();
        if (empty($s['reverb_app_key'])) {
            return;
        }
        $secret = SecretCrypt::decrypt($s['reverb_app_secret'] ?? '');
        $host = $s['reverb_host'] ?? '127.0.0.1';
        $scheme = self::serverScheme($host, $s['reverb_scheme'] ?? 'http');
        $options = [
            'host' => $host,
            'port' => (int) ($s['reverb_port'] ?? 8080),
            'scheme' => $scheme,
            'useTLS' => $scheme === 'https',
        ];

        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => $s['reverb_app_key'],
            'broadcasting.connections.reverb.secret' => $secret,
            'broadcasting.connections.reverb.app_id' => $s['reverb_app_id'] ?? '1',
            'broadcasting.connections.reverb.options' => $options,
            // The reverb:start process reads its apps from here.
            'reverb.apps.apps.0.key' => $s['reverb_app_key'],
            'reverb.apps.apps.0.secret' => $secret,
            'reverb.apps.apps.0.app_id' => $s['reverb_app_id'] ?? '1',
            'reverb.apps.apps.0.options' => $options,
        ]);
    }

    /**
     * Reverb itself only speaks plain http, so a server address on this machine can never use https
     * (the usual mistake: scheme https with 127.0.0.1 makes every broadcast time out). TLS belongs to the
     * browser address / the web server in front of it.
     */
    public static function serverScheme(string $host, string $scheme): string
    {
        return in_array(strtolower($host), ['127.0.0.1', 'localhost', '::1'], true) ? 'http' : $scheme;
    }

    /** What the browser needs to connect (never the secret). Null when live updates are not configured. */
    public static function client(): ?array
    {
        $key = config('broadcasting.connections.reverb.key');
        if (config('broadcasting.default') !== 'reverb' || blank($key)) {
            return null;
        }
        $s = self::stored();
        $o = config('broadcasting.connections.reverb.options', []);
        $db = ! empty($s['reverb_app_key']);

        return [
            'key' => (string) $key,
            // Public values fall back to the server-side ones; an empty host means "the host the page was loaded from".
            'host' => $s['reverb_public_host'] ?? ($db ? '' : (string) ($o['host'] ?? '')),
            'port' => (int) ($s['reverb_public_port'] ?? ($o['port'] ?? 443)),
            'scheme' => $s['reverb_public_scheme'] ?? ($o['scheme'] ?? 'https'),
        ];
    }

    /** Start the socket server again when it stops (Settings > Live updates). On unless saved as '0'. */
    public static function autoStart(): bool
    {
        return (self::stored()['reverb_auto_start'] ?? '1') !== '0';
    }

    /** Values for the settings form (secret is never sent back). */
    public static function form(): array
    {
        $s = self::stored();

        return [
            'app_id' => $s['reverb_app_id'] ?? '',
            'app_key' => $s['reverb_app_key'] ?? '',
            'has_secret' => ! empty($s['reverb_app_secret']),
            'host' => $s['reverb_host'] ?? '127.0.0.1',
            'port' => $s['reverb_port'] ?? '8080',
            'scheme' => self::serverScheme($s['reverb_host'] ?? '127.0.0.1', $s['reverb_scheme'] ?? 'http'),
            'public_host' => $s['reverb_public_host'] ?? '',
            'public_port' => $s['reverb_public_port'] ?? '443',
            'public_scheme' => $s['reverb_public_scheme'] ?? 'https',
            'auto_start' => self::autoStart(),
            'source' => ! empty($s['reverb_app_key']) ? 'database' : (filled(env('REVERB_APP_KEY')) ? 'env' : 'none'),
        ];
    }

    /** @param array<string, mixed> $in validated input; a blank secret keeps the stored one */
    public static function save(array $in): void
    {
        $values = [
            'reverb_app_id' => trim((string) ($in['app_id'] ?? '')),
            'reverb_app_key' => trim((string) ($in['app_key'] ?? '')),
            'reverb_host' => trim((string) ($in['host'] ?? '')),
            'reverb_port' => (string) ($in['port'] ?? ''),
            'reverb_scheme' => self::serverScheme(trim((string) ($in['host'] ?? '')), (string) ($in['scheme'] ?? 'http')),
            'reverb_public_host' => trim((string) ($in['public_host'] ?? '')),
            'reverb_public_port' => (string) ($in['public_port'] ?? ''),
            'reverb_public_scheme' => (string) ($in['public_scheme'] ?? 'https'),
            'reverb_auto_start' => array_key_exists('auto_start', $in) ? (filter_var($in['auto_start'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0') : (self::autoStart() ? '1' : '0'),
        ];
        if (filled($in['app_secret'] ?? null)) {
            $values['reverb_app_secret'] = SecretCrypt::encrypt((string) $in['app_secret']);
        }
        // Clearing the key switches the database settings off (falls back to .env).
        if ($values['reverb_app_key'] === '') {
            $values['reverb_app_secret'] = '';
        }

        foreach ($values as $key => $value) {
            $row = DB::table('app_settings')->whereNull('company_id')->where('setting_key', $key)->first();
            if ($row) {
                DB::table('app_settings')->where('id', $row->id)->update(['setting_value' => $value, 'deleted_at' => null]);
            } else {
                DB::table('app_settings')->insert(['company_id' => null, 'setting_key' => $key, 'setting_value' => $value]);
            }
        }
        Cache::forget(self::CACHE_KEY);

        // Tell a running `reverb:start` to reload (it picks the new key/secret up on restart). Never fatal.
        try {
            ReverbProcess::signalRestart();
        } catch (\Throwable) {
        }
    }

    /** Is the Reverb server reachable with the saved server-side address? @return array{ok: bool, message: string} */
    public static function test(): array
    {
        $o = config('broadcasting.connections.reverb.options', []);
        if (config('broadcasting.default') !== 'reverb' || blank(config('broadcasting.connections.reverb.key'))) {
            return ['ok' => false, 'message' => 'Save an app key and secret first.'];
        }
        $url = ($o['scheme'] ?? 'http').'://'.($o['host'] ?? '127.0.0.1').':'.($o['port'] ?? 8080).'/up';
        try {
            $res = Http::timeout(3)->connectTimeout(1)->get($url);

            return $res->successful()
                ? ['ok' => true, 'message' => 'Socket server is running at '.$url]
                : ['ok' => false, 'message' => "The socket server answered HTTP {$res->status()} at {$url}"];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => "Cannot reach the socket server at {$url}. Is it started (Start button, or `php artisan reverb:start`)?"];
        }
    }
}
