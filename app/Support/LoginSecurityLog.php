<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** History behind the Login Security page: one row per wrong attempt / lock / block / unblock. Never throws. */
final class LoginSecurityLog
{
    public const KEEP_DAYS = 90;

    /** @return array{browser: string, os: string, device: string} */
    public static function parseAgent(?string $ua): array
    {
        $ua = (string) $ua;
        $browser = match (true) {
            (bool) preg_match('~Edg(e|A|iOS)?/~', $ua) => 'Edge',
            (bool) preg_match('~OPR/|Opera~', $ua) => 'Opera',
            (bool) preg_match('~Firefox/|FxiOS/~', $ua) => 'Firefox',
            (bool) preg_match('~Chrome/|CriOS/~', $ua) => 'Chrome',
            (bool) preg_match('~Safari/~', $ua) => 'Safari',
            $ua === '' => 'Unknown',
            default => 'Other',
        };
        $os = match (true) {
            (bool) preg_match('~Windows~', $ua) => 'Windows',
            (bool) preg_match('~Android~', $ua) => 'Android',
            (bool) preg_match('~iPhone|iPad|iPod~', $ua) => 'iOS',
            (bool) preg_match('~Mac OS X|Macintosh~', $ua) => 'macOS',
            (bool) preg_match('~Linux|X11~', $ua) => 'Linux',
            default => 'Unknown',
        };

        return ['browser' => $browser, 'os' => $os, 'device' => preg_match('~Mobile|Android|iPhone|iPad|iPod~', $ua) ? 'mobile' : 'desktop'];
    }

    /** @param array{step?: ?string, typed?: ?string, user_id?: ?int, attempt_no?: ?int, lock_seconds?: ?int, by?: string, ua?: ?string} $d */
    public static function record(string $kind, string $ip, array $d = []): void
    {
        try {
            $ua = $d['ua'] ?? (app()->runningInConsole() ? null : request()->userAgent());
            $p = self::parseAgent($ua);
            DB::table('login_security_events')->insert([
                'ip' => $ip, 'kind' => $kind, 'step' => $d['step'] ?? null,
                'username_tried' => isset($d['typed']) ? mb_substr((string) $d['typed'], 0, 80) : null,
                'user_id' => $d['user_id'] ?? null, 'user_agent' => $ua ? mb_substr($ua, 0, 255) : null,
                'browser' => $p['browser'], 'os' => $p['os'], 'device' => $p['device'],
                'language' => app()->runningInConsole() ? null : (mb_substr((string) request()->header('Accept-Language'), 0, 60) ?: null),
                'path' => app()->runningInConsole() ? null : '/'.mb_substr(request()->path() === '/' ? '' : request()->path(), 0, 118),
                'attempt_no' => $d['attempt_no'] ?? null, 'lock_seconds' => $d['lock_seconds'] ?? null,
                'by' => mb_substr($d['by'] ?? 'system', 0, 80), 'created_at' => now(),
            ]);
        } catch (\Throwable) {
        }
    }

    public static function prune(): int
    {
        try {
            return DB::table('login_security_events')->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
        } catch (\Throwable) {
            return 0;
        }
    }
}
