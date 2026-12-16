<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Permanently blocked IPs (403 on every page until unblocked) and trusted IPs (never locked or blocked).
 * Lookups are cached for a minute; every change forgets the cache. Never throws: if the tables are missing nobody is blocked.
 */
final class LoginBlocklist
{
    private const TTL = 60;

    private static function lookup(string $table, string $ip): bool
    {
        if ($ip === '') {
            return false;
        }
        try {
            return (bool) Cache::remember("loginsec.{$table}.".sha1($ip), self::TTL, fn () => DB::table($table)->where('ip', $ip)->exists());
        } catch (\Throwable) {
            return false;
        }
    }

    public static function isBlocked(string $ip): bool
    {
        return self::lookup('blocked_ips', $ip);
    }

    public static function isTrusted(string $ip): bool
    {
        return self::lookup('trusted_ips', $ip);
    }

    private static function forget(string $ip): void
    {
        Cache::forget('loginsec.blocked_ips.'.sha1($ip));
        Cache::forget('loginsec.trusted_ips.'.sha1($ip));
    }

    /** Block an IP. Returns false when it was already blocked (or the write failed). */
    public static function block(string $ip, string $reason, int $attempts = 0, ?string $userAgent = null, string $by = 'system'): bool
    {
        try {
            $new = DB::table('blocked_ips')->insertOrIgnore([
                'ip' => $ip, 'reason' => mb_substr($reason, 0, 255), 'attempts' => $attempts,
                'user_agent' => $userAgent ? mb_substr($userAgent, 0, 255) : null, 'blocked_by' => mb_substr($by, 0, 80), 'blocked_at' => now(),
            ]) > 0;
            self::forget($ip);
            if ($new) {
                LoginSecurityLog::record('blocked', $ip, ['step' => null, 'attempt_no' => $attempts, 'by' => $by, 'ua' => $userAgent]);
            }

            return $new;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function unblock(string $ip, string $by = 'system'): bool
    {
        try {
            $gone = DB::table('blocked_ips')->where('ip', $ip)->delete() > 0;
            self::forget($ip);
            LoginThrottle::reset($ip); // fresh start: no lock, no counted attempts
            if ($gone) {
                LoginSecurityLog::record('unblocked', $ip, ['by' => $by]);
            }

            return $gone;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function trust(string $ip, ?string $note = null, string $by = 'system'): bool
    {
        try {
            $new = DB::table('trusted_ips')->insertOrIgnore(['ip' => $ip, 'note' => $note ? mb_substr($note, 0, 255) : null, 'added_by' => mb_substr($by, 0, 80), 'created_at' => now()]) > 0;
            self::forget($ip);
            if ($new) {
                LoginSecurityLog::record('trusted', $ip, ['by' => $by]);
                DB::table('blocked_ips')->where('ip', $ip)->delete(); // trusting a blocked IP lifts the block
            }

            return $new;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function untrust(string $ip): bool
    {
        try {
            $gone = DB::table('trusted_ips')->where('ip', $ip)->delete() > 0;
            self::forget($ip);

            return $gone;
        } catch (\Throwable) {
            return false;
        }
    }
}
