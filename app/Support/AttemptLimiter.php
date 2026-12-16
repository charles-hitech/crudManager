<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Wrong-attempt guard for anything with a secret to guess: 5 wrong attempts under one key lock that key for
 * 60 seconds, after which there are 5 fresh tries.
 *
 * Wrong attempts are counted over a 15-minute window. The 5th starts the lock and resets the counter. Uses the
 * app's cache store; time comes from now() so tests can fake it. The key says what is guarded (an IP for sign-in,
 * "2fa-setup:{user}" for the Profile code box ...), see LoginThrottle for the sign-in one.
 */
class AttemptLimiter
{
    public const MAX_ATTEMPTS = 5;

    public const LOCK_SECONDS = 60;

    public const WINDOW_SECONDS = 900;

    private static function failKey(string $key): string
    {
        return 'attempts:fail:'.$key;
    }

    private static function lockKey(string $key): string
    {
        return 'attempts:lock:'.$key;
    }

    /** Seconds left on the lock for this key (0 = not locked). */
    public static function remaining(string $key): int
    {
        $until = (int) Cache::get(self::lockKey($key), 0);

        return max(0, $until - now()->getTimestamp());
    }

    /** Count one wrong attempt. Returns the lock length in seconds when this attempt started the lock, otherwise 0. */
    public static function fail(string $key, ?int $max = null): int
    {
        $count = (int) Cache::get(self::failKey($key), 0) + 1;

        if ($count >= ($max ?? self::MAX_ATTEMPTS)) {
            Cache::forget(self::failKey($key));
            Cache::put(self::lockKey($key), now()->getTimestamp() + self::LOCK_SECONDS, self::LOCK_SECONDS);

            return self::LOCK_SECONDS;
        }

        Cache::put(self::failKey($key), $count, self::WINDOW_SECONDS);

        return 0;
    }

    /** Wrong attempts left before the lock. */
    public static function attemptsLeft(string $key, ?int $max = null): int
    {
        return max(0, ($max ?? self::MAX_ATTEMPTS) - (int) Cache::get(self::failKey($key), 0));
    }

    /** Forget the wrong attempts (after a right answer). */
    public static function clear(string $key): void
    {
        Cache::forget(self::failKey($key));
    }

    /** "3 attempts left" / "1 attempt left", for messages. */
    public static function leftText(int $left): string
    {
        return $left.' attempt'.($left === 1 ? '' : 's').' left';
    }
}
