<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Push / bell alerts for sign-in trouble (Settings > Notifications: "Failed / unauthorized sign-in" and "Login locked").
 * Throttled per IP so a bot cannot flood the bell. Never contains a password, and a typed username is only named when it
 * belongs to a real user (people sometimes type the password into the username box). Never throws.
 */
final class LoginAlerts
{
    public const THROTTLE_SECONDS = 900;

    /** An unknown-user attack gets an extra alert when one IP reaches these many attempts inside the window (the 15-min throttle would hide them). */
    private const ESCALATE_AT = [3, 10, 25, 50];

    /**
     * The typed username, made safe to store: null when it is empty, has spaces, is long, or looks like a password (people type the
     * password into the username box); otherwise its first 2 characters and "***" (an email keeps its domain).
     */
    public static function maskTyped(?string $typed): ?string
    {
        $t = trim((string) $typed);
        if ($t === '' || mb_strlen($t) > 40 || preg_match('/\s/u', $t)) {
            return null;
        }
        $isEmail = (bool) preg_match('/^[^@]+@[^@]+\.[^@]+$/', $t);
        if (! $isEmail && mb_strlen($t) >= 8 && preg_match('/[A-Za-z]/', $t) && preg_match('/\d/', $t) && preg_match('/[^A-Za-z0-9._-]/', $t)) {
            return null; // letters + digits + symbols: most likely a password
        }
        if ($isEmail) {
            [$local, $domain] = explode('@', $t, 2);

            return mb_substr($local, 0, 2).'***@'.$domain;
        }

        return mb_substr($t, 0, 2).'***';
    }

    /** Attempts from this IP by unknown users inside the window: [count, distinct masked names]. @return array{0: int, 1: int} */
    private static function countUnknown(string $ip, ?string $masked): array
    {
        $key = 'push.loginfail.n.'.sha1($ip);
        Cache::add($key, 0, self::THROTTLE_SECONDS);
        $n = (int) Cache::increment($key);
        $names = (array) Cache::get($key.'.names', []);
        if ($masked !== null) {
            $names[$masked] = true;
            Cache::put($key.'.names', array_slice($names, 0, 50, true), self::THROTTLE_SECONDS);
        }

        return [$n, count($names)];
    }

    /**
     * @param 'password'|'ip'|'2fa' $step
     * @param string|null $typed what was typed in the username box (only used, masked, when the user does not exist)
     */
    public static function failed(string $ip, ?User $user, string $step, ?string $typed = null): void
    {
        $masked = (! $user && $step === 'password') ? self::maskTyped($typed) : null;
        // History for Login Security (attempt number = this wrong attempt in the consecutive run; the throttle counts it right after).
        LoginSecurityLog::record('failed', $ip, ['step' => $step, 'typed' => $user ? $user->username : $masked, 'user_id' => $user?->id, 'attempt_no' => LoginThrottle::consecutive($ip) + 1]);
        // Every wrong attempt goes to the activity log (the lockout caps how many one IP can make). The "ip" step is already
        // logged by the login controller as "Login refused". A typed name is stored only when it is a real user or a masked, username-like text.
        if ($step !== 'ip') {
            try {
                $who = $user ? ' for "'.$user->username.'"' : ($masked ? ' "'.$masked.'"' : '');
                $msg = $step === '2fa' ? "Login failed: wrong two-factor code{$who} from IP {$ip}" : ($user ? "Login failed: wrong password{$who} from IP {$ip}" : "Login failed: unknown user{$who} from IP {$ip}");
                app(\Modules\Core\Services\ActivityLogger::class)->warning($msg, 'auth', $user ? null : ['unknown' => true, 'ua' => mb_substr((string) request()->userAgent(), 0, 120)]);
            } catch (\Throwable) {
            }
        }
        try {
            $unknown = ! $user && $step !== 'ip';
            [$n, $names] = $unknown ? self::countUnknown($ip, $masked) : [0, 0];
            $escalate = $unknown && in_array($n, self::ESCALATE_AT, true);
            if (! Cache::add('push.loginfail.'.sha1($ip), 1, self::THROTTLE_SECONDS) && ! $escalate) {
                return;
            }
            $what = match ($step) {
                'ip' => $user ? "Correct password for \"{$user->username}\" but from a blocked IP" : 'Sign-in from a blocked IP',
                '2fa' => $user ? "Wrong two-factor code for \"{$user->username}\"" : 'Wrong two-factor code',
                default => $user ? "Wrong password for \"{$user->username}\"" : 'Sign-in with an unknown user'.($masked ? " \"{$masked}\"" : ''),
            };
            if ($unknown && $n > 1) {
                $what = "Unknown-user sign-in attempts: {$n} from this IP".($names > 1 ? " ({$names} different names)" : '');
            }
            $level = $unknown && $n >= 25 ? 'critical' : null; // a sustained attack is critical; the event's own level (high) covers the rest
            PushNotifier::notify('login_failed', null, $unknown && $n > 1 ? 'Possible attack: unknown user' : 'Failed sign-in attempt', "{$what}. IP {$ip}.", '/logs?category=auth', $level);
        } catch (\Throwable) {
        }
    }

    /** A wrong master password (the PIN for risky actions). One alert per user per 15 minutes; the lock itself always alerts once. */
    public static function pinFailed(User $user, string $ip, string $where, bool $locked): void
    {
        try {
            $key = 'push.pin'.($locked ? 'lock.' : 'fail.').$user->id;
            if (! Cache::add($key, 1, self::THROTTLE_SECONDS)) {
                return;
            }
            $msg = $locked
                ? "Master password locked for \"{$user->username}\" after repeated wrong tries on {$where}. IP {$ip}."
                : "Wrong master password for \"{$user->username}\" on {$where}. IP {$ip}.";
            PushNotifier::notify('pin_failed', null, $locked ? 'Master password locked' : 'Wrong master password', $msg, '/logs?category=auth');
        } catch (\Throwable) {
        }
    }

    public static function locked(string $ip, int $seconds): void
    {
        LoginSecurityLog::record('locked', $ip, ['lock_seconds' => $seconds, 'attempt_no' => LoginThrottle::consecutive($ip)]);
        try {
            if (! Cache::add('push.loginlock.'.sha1($ip), 1, self::THROTTLE_SECONDS)) {
                return;
            }
            PushNotifier::notify('login_locked', null, 'Sign-in locked', "IP {$ip} was locked for {$seconds} seconds after ".LoginProtection::lockAfter().' wrong attempts.', '/settings/login-security', 'critical');
        } catch (\Throwable) {
        }
    }

    /** An IP was blocked permanently (403 on every page until an admin unblocks it in Login Security). Always alerts, critical. */
    public static function blocked(string $ip, int $attempts): void
    {
        try {
            PushNotifier::notify('login_blocked', null, 'IP blocked permanently', "IP {$ip} was blocked after {$attempts} consecutive unauthorized sign-in attempts. Unblock it in Login Security.", '/settings/login-security', 'critical');
            app(\Modules\Core\Services\ActivityLogger::class)->warning("Login blocked: IP {$ip} blocked permanently after {$attempts} consecutive unauthorized attempts", 'auth');
        } catch (\Throwable) {
        }
    }
}
