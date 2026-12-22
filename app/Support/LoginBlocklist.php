<?php

namespace App\Support;

use App\Models\LoginIpStrike;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Core\Services\ActivityLogger;

/**
 * Permanent IP blacklist for sign-in abuse. Every wrong sign-in adds a strike to the IP; a successful sign-in clears it.
 * When the strikes reach LoginPolicy::blockAfter() the IP is blacklisted (until a super admin unblocks it) and every
 * request from it gets a 403 (see BlockBlacklistedIp). Every step is also written to LoginSecurityLog (Login Security menu).
 * Never throws: a database problem must not break sign-in.
 */
final class LoginBlocklist
{
    private const CACHE_PREFIX = 'loginblock.';

    private const CACHE_SECONDS = 300;

    /** Loopback / private / reserved addresses are never auto-blocked (dev machines, the office LAN, a misconfigured proxy). */
    public static function isProtected(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /** Blocks older than the "unblock after" setting end by themselves (0 = never). Called before the blacklist is read. */
    public static function releaseExpired(): void
    {
        $hours = LoginPolicy::unblockAfterHours();
        if ($hours <= 0) {
            return;
        }
        try {
            LoginIpStrike::whereNotNull('blocked_at')->where('blocked_at', '<=', now()->subHours($hours))->get()->each(function ($r) {
                self::unblock($r->ip, 'auto (time passed)');
            });
        } catch (\Throwable) {
        }
    }

    public static function isBlocked(string $ip): bool
    {
        if ($ip === '' || LoginTrust::isTrusted($ip)) {
            return false;
        }
        try {
            if (LoginPolicy::unblockAfterHours() > 0 && Cache::add('loginblock.sweep', 1, 60)) {
                self::releaseExpired();
            }

            return (bool) Cache::remember(self::CACHE_PREFIX.sha1($ip), self::CACHE_SECONDS,
                fn () => LoginIpStrike::where('ip', $ip)->whereNotNull('blocked_at')->exists());
        } catch (\Throwable) {
            return false; // fail open
        }
    }

    /** A blocked IP asked for a page: count it (at most one database write a minute per IP). */
    public static function touch(string $ip, ?string $userAgent): void
    {
        try {
            if (! Cache::add('loginblock.hit.'.sha1($ip), 1, 60)) {
                return;
            }
            LoginIpStrike::where('ip', $ip)->whereNotNull('blocked_at')->update([
                'blocked_hits' => DB::raw('blocked_hits + 1'),
                'last_seen_at' => now(),
                'last_user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 255) : null,
            ]);
        } catch (\Throwable) {
        }
    }

    /**
     * Count one wrong sign-in (and write it to the Login Security log). Returns true when this one blacklisted the IP.
     *
     * @param  string|null  $step  'password' | 'ip' | '2fa'
     */
    public static function strike(string $ip, string $reason = 'wrong sign-in', ?User $user = null, ?string $typed = null, string $step = 'password'): bool
    {
        try {
            if (LoginTrust::isTrusted($ip)) { // trusted IP: logged, never counted or blocked
                LoginSecurityLog::record(LoginSecurityLog::eventFor($step, $user), $ip, $user, $typed, ['note' => 'Trusted IP: not counted']);

                return false;
            }
            $row = LoginIpStrike::firstOrCreate(['ip' => $ip], ['strikes' => 0]);
            if ($row->blocked_at) {
                return false;
            }
            $row->strikes++;
            $row->last_failed_at = now();
            $limit = LoginPolicy::blockAfter();
            $block = $limit > 0 && $row->strikes >= $limit && (LoginPolicy::blockLocal() || ! self::isProtected($ip));
            if ($block) {
                $row->blocked_at = now();
                $row->reason = mb_substr($reason, 0, 120);
                $row->blocked_by = 'system';
            }
            $row->save();

            LoginSecurityLog::record(LoginSecurityLog::eventFor($step, $user), $ip, $user, $typed, ['strikes' => (int) $row->strikes]);

            if ($block) {
                Cache::forget(self::CACHE_PREFIX.sha1($ip));
                LoginSecurityLog::record('auto_blocked', $ip, null, null, ['strikes' => (int) $row->strikes, 'actor' => 'system', 'note' => "Reached {$limit} consecutive unauthorized attempts"]);
                self::announce($ip, (int) $row->strikes);
            }

            return $block;
        } catch (\Throwable) {
            return false;
        }
    }

    /** A successful sign-in: forget the strikes (a blacklisted row is never touched). */
    public static function reset(string $ip): void
    {
        try {
            LoginIpStrike::where('ip', $ip)->whereNull('blocked_at')->delete();
        } catch (\Throwable) {
        }
    }

    /** Super admin: blacklist an IP by hand. */
    public static function block(string $ip, string $actor, string $reason = 'blocked by an admin'): void
    {
        $row = LoginIpStrike::firstOrCreate(['ip' => $ip], ['strikes' => 0]);
        $row->forceFill(['blocked_at' => now(), 'reason' => mb_substr($reason, 0, 120), 'blocked_by' => mb_substr($actor, 0, 80)])->save();
        Cache::forget(self::CACHE_PREFIX.sha1($ip));
        LoginSecurityLog::record('manual_blocked', $ip, null, null, ['strikes' => (int) $row->strikes, 'actor' => $actor, 'note' => $reason]);
    }

    public static function unblock(string $ip, string $actor = 'system'): bool
    {
        $row = LoginIpStrike::where('ip', $ip)->first();
        $n = LoginIpStrike::where('ip', $ip)->delete();
        Cache::forget(self::CACHE_PREFIX.sha1($ip));
        if ($n > 0) {
            LoginSecurityLog::record('unblocked', $ip, null, null, ['strikes' => (int) ($row?->strikes ?? 0), 'actor' => $actor]);
        }

        return $n > 0;
    }

    /** @return list<array<string, mixed>> */
    public static function blocked(): array
    {
        self::releaseExpired();
        $hours = LoginPolicy::unblockAfterHours();
        try {
            return LoginIpStrike::whereNotNull('blocked_at')->orderByDesc('blocked_at')->limit(500)->get()->map(function ($r) use ($hours) {
                $ua = (string) $r->last_user_agent;
                $d = LoginSecurityLog::describe($ua);

                return [
                    'ip' => $r->ip, 'strikes' => (int) $r->strikes, 'reason' => $r->reason, 'blocked_by' => $r->blocked_by,
                    'blocked_at' => $r->blocked_at?->toDateTimeString(), 'last_seen_at' => $r->last_seen_at?->toDateTimeString(),
                    'hits' => (int) $r->blocked_hits,
                    'expires_at' => ($hours > 0 && $r->blocked_at) ? $r->blocked_at->copy()->addHours($hours)->toIso8601String() : null,
                    'last_browser' => $ua !== '' ? "{$d['browser']} on {$d['os']}" : null,
                ];
            })->all();
        } catch (\Throwable) {
            return [];
        }
    }

    public static function blockedCount(): int
    {
        self::releaseExpired();
        try {
            return LoginIpStrike::whereNotNull('blocked_at')->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    private static function announce(string $ip, int $strikes): void
    {
        try {
            app(ActivityLogger::class)->warning("IP {$ip} permanently blacklisted after {$strikes} consecutive unauthorized sign-in attempts", 'auth');
            PushNotifier::notify('ip_blocked', null, 'IP permanently blocked', "IP {$ip} was blacklisted after {$strikes} consecutive unauthorized sign-in attempts. Unblock it in Settings > Login Security.", '/settings/login-security', 'critical');
        } catch (\Throwable) {
        }
    }
}
