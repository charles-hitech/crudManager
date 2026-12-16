<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Login brute-force guard, keyed by IP. N wrong attempts (Settings > General > Login protection, default 5) lock the IP for
 * 60 seconds; M consecutive wrong attempts (default 10, 0 = never) block it permanently (see LoginBlocklist, 403 everywhere).
 *
 * Wrong attempts are counted over a 15-minute window for the lock (the rule itself lives in AttemptLimiter). The permanent
 * counter is separate: it only grows with wrong attempts and is cleared by a successful sign-in. The sign-in password step and
 * the two-factor code step share both counters per IP. Trusted IPs are never locked or blocked; private / local IPs are never
 * blocked unless the testing switch is on.
 */
class LoginThrottle
{
    /** Default number of attempts before the lock; the live number is LoginProtection::lockAfter(). */
    public const MAX_ATTEMPTS = AttemptLimiter::MAX_ATTEMPTS;

    public const LOCK_SECONDS = AttemptLimiter::LOCK_SECONDS;

    public const WINDOW_SECONDS = AttemptLimiter::WINDOW_SECONDS;

    private const CONSEC_TTL = 2592000; // 30 days

    private static function key(string $ip): string
    {
        return 'login:'.$ip;
    }

    private static function consecKey(string $ip): string
    {
        return 'login:consec:'.$ip;
    }

    /** Seconds left on the lock for this IP (0 = not locked). */
    public static function remaining(string $ip): int
    {
        return AttemptLimiter::remaining(self::key($ip));
    }

    /** Consecutive wrong attempts counted for this IP so far. */
    public static function consecutive(string $ip): int
    {
        return (int) Cache::get(self::consecKey($ip), 0);
    }

    /**
     * Count one wrong attempt. Returns the lock length in seconds when this attempt started the lock, otherwise 0.
     * Check LoginBlocklist::isBlocked($ip) afterwards: the attempt that reaches the block number blocks the IP.
     */
    public static function fail(string $ip): int
    {
        if (LoginBlocklist::isTrusted($ip)) {
            return 0; // trusted: no lock, no block, no counting
        }
        Cache::add(self::consecKey($ip), 0, self::CONSEC_TTL);
        $n = (int) Cache::increment(self::consecKey($ip));

        $lock = AttemptLimiter::fail(self::key($ip), LoginProtection::lockAfter());

        $block = LoginProtection::blockAfter();
        if ($block > 0 && $n >= $block && LoginProtection::mayBlock($ip)) {
            LoginBlocklist::block($ip, "{$n} consecutive unauthorized sign-in attempts", $n, request()->userAgent());
            LoginAlerts::blocked($ip, $n);
        }

        return $lock;
    }

    /** Attempts left before the lock (for tests / messages). */
    public static function attemptsLeft(string $ip): int
    {
        return AttemptLimiter::attemptsLeft(self::key($ip), LoginProtection::lockAfter());
    }

    /** Forget the wrong attempts after a successful login. */
    public static function clear(string $ip): void
    {
        AttemptLimiter::clear(self::key($ip));
        Cache::forget(self::consecKey($ip));
    }

    /** Clear everything for this IP, including a running lock (admin unblocked it). */
    public static function reset(string $ip): void
    {
        self::clear($ip);
        Cache::forget('attempts:lock:'.self::key($ip));
    }
}
