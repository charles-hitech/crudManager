<?php

namespace App\Support;

use Modules\Settings\Models\AppSetting;

/**
 * Sign-in protection numbers (Login Security > Protection settings, super admin, global):
 *  - lock_after:  consecutive wrong attempts from one IP before the 60 s lock and the CRITICAL alert (default 5)
 *  - block_after: consecutive wrong attempts before the IP is blacklisted permanently (default 10, 0 = never)
 *  - unblock_after: hours after which a blocked IP is unblocked by itself (default 0 = only a super admin unblocks)
 * "Consecutive" = no successful sign-in from that IP in between.
 */
class LoginPolicy
{
    public const LOCK_KEY = 'login_lock_after';

    public const BLOCK_KEY = 'login_block_after';

    public const UNBLOCK_KEY = 'login_unblock_after_hours';

    public const UNBLOCK_MAX = 720;

    public const LOCK_DEFAULT = 5;

    public const BLOCK_DEFAULT = 10;

    public const LOCK_MIN = 1;

    public const LOCK_MAX = 20;

    public const BLOCK_MAX = 100;

    /** Testing switch: also blacklist loopback / private IPs (normally never blocked, so a dev machine cannot lock itself out). */
    public const LOCAL_KEY = 'login_block_local';

    private static function raw(string $key): mixed
    {
        try {
            return AppSetting::get($key);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function lockAfter(): int
    {
        $v = self::raw(self::LOCK_KEY);

        return ($v === null || $v === '' || ! is_numeric($v)) ? self::LOCK_DEFAULT : max(self::LOCK_MIN, min(self::LOCK_MAX, (int) $v));
    }

    /** 0 = permanent blocking is off; otherwise always greater than lockAfter(). */
    public static function blockAfter(): int
    {
        $v = self::raw(self::BLOCK_KEY);
        if ($v === null || $v === '' || ! is_numeric($v)) {
            $n = self::BLOCK_DEFAULT;
        } else {
            $n = (int) $v;
        }
        if ($n <= 0) {
            return 0;
        }

        return max(self::lockAfter() + 1, min(self::BLOCK_MAX, $n));
    }

    /** Hours after which a blocked IP is released automatically; 0 = never (only a super admin unblocks). */
    public static function unblockAfterHours(): int
    {
        $v = self::raw(self::UNBLOCK_KEY);

        return ($v === null || $v === '' || ! is_numeric($v)) ? 0 : max(0, min(self::UNBLOCK_MAX, (int) $v));
    }

    public static function blockLocal(): bool
    {
        return self::raw(self::LOCAL_KEY) === '1';
    }

    /** @return array{lock_after: int, block_after: int, lock_default: int, block_default: int, block_local: bool, unblock_after: int} */
    public static function all(): array
    {
        return [
            'lock_after' => self::lockAfter(),
            'block_after' => self::blockAfter(),
            'lock_default' => self::LOCK_DEFAULT,
            'block_default' => self::BLOCK_DEFAULT,
            'block_local' => self::blockLocal(),
            'unblock_after' => self::unblockAfterHours(),
        ];
    }
}
