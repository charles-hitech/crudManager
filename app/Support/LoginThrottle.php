<?php

namespace App\Support;

/**
 * Login brute-force guard: 5 wrong attempts from one IP block that IP for 60 seconds.
 *
 * Wrong attempts are counted over a 15-minute window. The 5th one starts the lock and resets the counter, so
 * once the 60 seconds are over the user gets 5 fresh tries. The rule itself lives in AttemptLimiter; this class
 * only keys it by IP, so the sign-in password step and the two-factor code step share one counter per IP.
 */
class LoginThrottle
{
    public const MAX_ATTEMPTS = AttemptLimiter::MAX_ATTEMPTS;

    public const LOCK_SECONDS = AttemptLimiter::LOCK_SECONDS;

    public const WINDOW_SECONDS = AttemptLimiter::WINDOW_SECONDS;

    private static function key(string $ip): string
    {
        return 'login:'.$ip;
    }

    /** Seconds left on the lock for this IP (0 = not locked). */
    public static function remaining(string $ip): int
    {
        return LoginTrust::isTrusted($ip) ? 0 : AttemptLimiter::remaining(self::key($ip));
    }

    /** Count one wrong attempt. Returns the lock length in seconds when this attempt started the lock, otherwise 0. */
    public static function fail(string $ip): int
    {
        return LoginTrust::isTrusted($ip) ? 0 : AttemptLimiter::fail(self::key($ip), LoginPolicy::lockAfter());
    }

    /** Attempts left before the lock (for tests / messages). */
    public static function attemptsLeft(string $ip): int
    {
        return AttemptLimiter::attemptsLeft(self::key($ip), LoginPolicy::lockAfter());
    }

    /** Forget the wrong attempts after a successful login. */
    public static function clear(string $ip): void
    {
        AttemptLimiter::clear(self::key($ip));
    }
}
