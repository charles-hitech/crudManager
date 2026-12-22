<?php

namespace App\Support;

use App\Models\LoginSecurityEvent;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Login Security menu: one row for every unauthorized sign-in, lock, block and unblock, with the browser details of the
 * request. Never stores a password; a typed username is only kept when it belongs to a real user or passes
 * LoginAlerts::maskTyped(). Never throws. Rows older than RETAIN_DAYS are removed now and then.
 */
final class LoginSecurityLog
{
    public const RETAIN_DAYS = 90;

    /** event => [label, tone] */
    public const EVENTS = [
        'wrong_password' => ['Wrong password', 'warning'],
        'unknown_user' => ['Unknown user', 'warning'],
        'wrong_2fa' => ['Wrong 2FA code', 'warning'],
        'ip_not_allowed' => ['IP not allowed', 'warning'],
        'locked' => ['Locked', 'danger'],
        'auto_blocked' => ['Auto-blocked', 'danger'],
        'manual_blocked' => ['Blocked by admin', 'danger'],
        'unblocked' => ['Unblocked', 'success'],
        'trusted_added' => ['Trusted IP added', 'success'],
        'trusted_removed' => ['Trusted IP removed', 'secondary'],
    ];

    /** Failed attempts (not lock / block / unblock rows). */
    public const ATTEMPTS = ['wrong_password', 'unknown_user', 'wrong_2fa', 'ip_not_allowed'];

    /** @return array{browser: string, os: string, device: string} */
    public static function describe(string $ua): array
    {
        if ($ua === '') {
            return ['browser' => 'Unknown', 'os' => 'Unknown', 'device' => 'unknown'];
        }
        $device = match (true) {
            (bool) preg_match('~bot|crawl|spider|curl|wget|python|httpclient|postman|java/|go-http|libwww~i', $ua) => 'bot',
            (bool) preg_match('~iPad|Tablet~i', $ua) => 'tablet',
            (bool) preg_match('~Mobile|iPhone|Android~i', $ua) => 'mobile',
            default => 'desktop',
        };
        $p = LoginDevices::parts($ua);

        return ['browser' => $device === 'bot' ? 'Script / bot' : $p['browser'], 'os' => $p['os'], 'device' => $device];
    }

    /** Event for a LoginAlerts::failed() step. */
    public static function eventFor(string $step, ?User $user): string
    {
        return match ($step) {
            'ip' => 'ip_not_allowed',
            '2fa' => 'wrong_2fa',
            default => $user ? 'wrong_password' : 'unknown_user',
        };
    }

    /**
     * @param  array{strikes?: int, lock_seconds?: int, actor?: string, note?: string, request?: Request}  $extra
     */
    public static function record(string $event, string $ip, ?User $user = null, ?string $typed = null, array $extra = []): void
    {
        try {
            $req = $extra['request'] ?? (app()->bound('request') ? request() : null);
            $ua = $req ? mb_substr((string) $req->userAgent(), 0, 255) : '';
            $d = self::describe($ua);
            $name = $user ? $user->username : LoginAlerts::maskTyped($typed);

            LoginSecurityEvent::create([
                'event' => $event,
                'ip' => $ip,
                'user_id' => $user?->id,
                'username_typed' => $name !== null ? mb_substr($name, 0, 80) : null,
                'user_agent' => $ua !== '' ? $ua : null,
                'browser' => $d['browser'],
                'os' => $d['os'],
                'device' => $d['device'],
                'accept_language' => $req ? (mb_substr((string) $req->header('Accept-Language'), 0, 60) ?: null) : null,
                'path' => $req ? mb_substr('/'.ltrim($req->path(), '/'), 0, 120) : null,
                'strikes' => $extra['strikes'] ?? null,
                'lock_seconds' => $extra['lock_seconds'] ?? null,
                'actor' => isset($extra['actor']) ? mb_substr($extra['actor'], 0, 80) : null,
                'note' => isset($extra['note']) ? mb_substr($extra['note'], 0, 160) : null,
                'created_at' => now(),
            ]);

            if (random_int(1, 50) === 1) {
                LoginSecurityEvent::where('created_at', '<', now()->subDays(self::RETAIN_DAYS))->delete();
            }
        } catch (\Throwable) {
        }
    }
}
