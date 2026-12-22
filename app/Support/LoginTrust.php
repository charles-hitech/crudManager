<?php

namespace App\Support;

use App\Models\LoginTrustedIp;
use Illuminate\Support\Facades\Cache;

/**
 * Trusted IPs: an IP (or CIDR range) here is never counted, locked or blacklisted by the sign-in protection. This is the
 * "unblock permanently" list on the Login Security page. Never throws (a database problem means "not trusted").
 */
final class LoginTrust
{
    private const CACHE_KEY = 'logintrust.list';

    /** @return list<string> */
    private static function entries(): array
    {
        try {
            return Cache::remember(self::CACHE_KEY, 300, fn () => LoginTrustedIp::pluck('entry')->all());
        } catch (\Throwable) {
            return [];
        }
    }

    public static function isTrusted(string $ip): bool
    {
        $list = self::entries();

        return $ip !== '' && $list !== [] && IpWhitelist::matches($ip, $list);
    }

    /** @return list<array{entry:string,note:?string,added_by:?string,added_at:?string}> */
    public static function all(): array
    {
        try {
            return LoginTrustedIp::orderByDesc('id')->limit(500)->get()->map(fn ($r) => [
                'entry' => $r->entry, 'note' => $r->note, 'added_by' => $r->added_by, 'added_at' => $r->created_at?->toDateTimeString(),
            ])->all();
        } catch (\Throwable) {
            return [];
        }
    }

    public static function add(string $entry, string $actor, ?string $note = null): void
    {
        LoginTrustedIp::updateOrCreate(['entry' => $entry], ['added_by' => mb_substr($actor, 0, 80), 'note' => $note !== null ? mb_substr($note, 0, 160) : null]);
        Cache::forget(self::CACHE_KEY);
        LoginSecurityLog::record('trusted_added', $entry, null, null, ['actor' => $actor, 'note' => $note]);
    }

    public static function remove(string $entry, string $actor): bool
    {
        $n = LoginTrustedIp::where('entry', $entry)->delete();
        Cache::forget(self::CACHE_KEY);
        if ($n > 0) {
            LoginSecurityLog::record('trusted_removed', $entry, null, null, ['actor' => $actor]);
        }

        return $n > 0;
    }
}
