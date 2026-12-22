<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Modules\Core\Services\ActivityLogger;

/**
 * Push / bell alerts for sign-in trouble (Settings > Notifications: "Failed / unauthorized sign-in" and "Login locked").
 * Throttled per IP so a bot cannot flood the bell. Never contains a password, and a typed username is only named when it
 * belongs to a real user (people sometimes type the password into the username box). Never throws.
 */
final class LoginAlerts
{
    public const THROTTLE_SECONDS = 900;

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

    /**
     * @param  'password'|'ip'|'2fa'  $step
     * @param  string|null  $typed  what was typed in the username box (only used, masked, when the user does not exist)
     */
    public static function failed(string $ip, ?User $user, string $step, ?string $typed = null): void
    {
        $masked = (! $user && $step === 'password') ? self::maskTyped($typed) : null;
        // Every wrong attempt goes to the activity log (the lockout caps how many one IP can make). The "ip" step is already
        // logged by the login controller as "Login refused". A typed name is stored only when it is a real user or a masked, username-like text.
        if ($step !== 'ip') {
            try {
                $who = $user ? ' for "'.$user->username.'"' : ($masked ? ' "'.$masked.'"' : '');
                $msg = $step === '2fa' ? "Login failed: wrong two-factor code{$who} from IP {$ip}" : ($user ? "Login failed: wrong password{$who} from IP {$ip}" : "Login failed: unknown user{$who} from IP {$ip}");
                app(ActivityLogger::class)->warning($msg, 'auth', $user ? null : ['unknown' => true, 'ua' => mb_substr((string) request()->userAgent(), 0, 120)]);
            } catch (\Throwable) {
            }
        }
        // No push for a single wrong attempt. The CRITICAL alert goes out when the IP reaches the lock limit (see locked()),
        // and again when it is permanently blacklisted (LoginBlocklist::strike).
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
        LoginSecurityLog::record('locked', $ip, null, null, ['lock_seconds' => $seconds, 'strikes' => LoginPolicy::lockAfter(), 'actor' => 'system']);
        try {
            if (! Cache::add('push.loginlock.'.sha1($ip), 1, self::THROTTLE_SECONDS)) {
                return;
            }
            PushNotifier::notify('login_locked', null, 'Critical: repeated unauthorized sign-in', "IP {$ip} made ".LoginPolicy::lockAfter()." consecutive unauthorized sign-in attempts and was locked for {$seconds} seconds.", '/logs?category=auth');
        } catch (\Throwable) {
        }
    }
}
