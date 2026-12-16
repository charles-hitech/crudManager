<?php

namespace App\Support;

use Modules\Settings\Models\AppSetting;

/**
 * Login protection numbers (Settings > General > Login protection, global, super admin):
 * lock + critical alert after N consecutive unauthorized sign-ins from one IP, permanent block after M (0 = never),
 * and whether local / private IPs may be blocked too (testing only).
 */
final class LoginProtection
{
    public const LOCK_DEFAULT = 5;

    public const BLOCK_DEFAULT = 10;

    public const LOCK_MIN = 2;

    public const LOCK_MAX = 50;

    public const BLOCK_MAX = 500;

    private static function raw(string $key): ?string
    {
        try {
            return AppSetting::get($key);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function lockAfter(): int
    {
        $v = self::raw('login_lock_after');

        return ($v === null || ! is_numeric($v)) ? self::LOCK_DEFAULT : max(self::LOCK_MIN, min(self::LOCK_MAX, (int) $v));
    }

    /** 0 = never block permanently. Always above lockAfter() otherwise. */
    public static function blockAfter(): int
    {
        $v = self::raw('login_block_after');
        if ($v === null || ! is_numeric($v)) {
            return max(self::BLOCK_DEFAULT, self::lockAfter() + 1);
        }
        $n = (int) $v;

        return $n <= 0 ? 0 : max(self::lockAfter() + 1, min(self::BLOCK_MAX, $n));
    }

    public static function blockPrivate(): bool
    {
        return self::raw('login_block_private') === '1';
    }

    /** Loopback, LAN (10.x, 172.16-31.x, 192.168.x), link-local and reserved ranges. */
    public static function isPrivate(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /** May this IP be blocked automatically? (not trusted; not private unless the testing switch is on). */
    public static function mayBlock(string $ip): bool
    {
        if (self::isPrivate($ip) && ! self::blockPrivate()) {
            return false;
        }

        return ! LoginBlocklist::isTrusted($ip);
    }

    /** @return array{lock_after: int, block_after: int, block_private: bool, lock_default: int, block_default: int} */
    public static function all(): array
    {
        return [
            'lock_after' => self::lockAfter(), 'block_after' => self::blockAfter(), 'block_private' => self::blockPrivate(),
            'lock_default' => self::LOCK_DEFAULT, 'block_default' => self::BLOCK_DEFAULT,
        ];
    }
}
