<?php

namespace App\Support;

use Modules\Settings\Models\AppSetting;

/**
 * Incoming request limits (requests per minute, per IP and route) for the app's own throttled routes.
 * Four groups, each a super-admin setting (global app_settings key); defaults equal the old hard-coded values.
 */
class RequestLimits
{
    public const MIN = 1;

    public const MAX = 1000;

    /** limiter name => [setting key, default, label, used by] */
    public const GROUPS = [
        'app-login' => ['rl_login', 20, 'Login and 2FA', 'Two-factor check and login accent'],
        'app-sensitive' => ['rl_sensitive', 10, 'Sensitive actions', 'Run migrations, company database and maintenance, mode switch, master PIN and password changes'],
        'app-monitor' => ['rl_monitor', 120, 'System monitor polling', 'Live server data, processes, migration status'],
        'app-general' => ['rl_general', 60, 'General', 'Voice agent and other light requests'],
    ];

    /** Requests per minute allowed for one limiter name (default when unset, blank, invalid or the database is unavailable). */
    public static function limit(string $limiter): int
    {
        [$key, $default] = self::GROUPS[$limiter] ?? ['', 60];
        try {
            $raw = $key === '' ? null : AppSetting::get($key);
        } catch (\Throwable) {
            $raw = null;
        }

        return self::clamp($raw, $default);
    }

    public static function clamp(mixed $value, int $default): int
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return $default;
        }

        return max(self::MIN, min(self::MAX, (int) $value));
    }

    /** @return array<string, array{key: string, label: string, help: string, default: int, value: int}> keyed by setting key */
    public static function all(): array
    {
        $out = [];
        foreach (self::GROUPS as $limiter => [$key, $default, $label, $help]) {
            $out[$key] = ['key' => $key, 'label' => $label, 'help' => $help, 'default' => $default, 'value' => self::limit($limiter)];
        }

        return $out;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_column(self::GROUPS, 0);
    }
}
