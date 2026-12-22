<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Core\Services\ActivityLogger;
use Modules\Settings\Models\AppNotification;
use Modules\Settings\Models\AppSetting;

/**
 * "Was this you?" for sign-ins from a device or network the user has not used before (like Google).
 * A device is a long-lived encrypted cookie; a network is the /24 (IPv4) or /48 (IPv6) prefix of the IP.
 * The first sign-in of a user is recorded silently. Nothing here ever throws: a failure must not block signing in.
 */
class LoginDevices
{
    public const COOKIE = 'sc_device';

    public const KEEP_DAYS = 90;

    /** The device id of this browser (a random value kept in an encrypted cookie); null when there is no cookie yet. */
    public static function deviceId(Request $request): ?string
    {
        $v = $request->cookie(self::COOKIE);

        return is_string($v) && strlen($v) >= 20 ? $v : null;
    }

    public static function deviceHash(Request $request): ?string
    {
        $id = self::deviceId($request);

        return $id === null ? null : hash('sha256', $id);
    }

    /** Record a sign-in and raise the alert when the device or network is new. Returns the stored event id (null on failure). */
    public static function record(Request $request, User $user): ?int
    {
        try {
            if (! Schema::hasTable('user_login_events')) {
                return null;
            }
            $id = self::deviceId($request) ?? Str::random(40);
            Cookie::queue(Cookie::make(self::COOKIE, $id, 60 * 24 * 365, '/', null, $request->isSecure(), true, false, 'lax'));
            $hash = hash('sha256', $id);
            $ip = $request->ip();
            $net = self::net($ip);
            $ua = (string) $request->userAgent();

            $q = DB::table('user_login_events')->where('user_id', $user->id);
            $hasHistory = (clone $q)->exists();
            $newDevice = $hasHistory && ! (clone $q)->where('device_hash', $hash)->exists();
            $newIp = $hasHistory && $net !== null && ! (clone $q)->where('ip_net', $net)->exists();
            $alert = $newDevice || $newIp;

            $eventId = (int) DB::table('user_login_events')->insertGetId([
                'user_id' => $user->id, 'device_hash' => $hash, 'ip' => $ip, 'ip_net' => $net,
                'label' => self::label($ua), 'user_agent' => mb_substr($ua, 0, 255),
                'is_new_device' => $newDevice, 'is_new_ip' => $newIp, 'status' => $alert ? 'pending' : 'ok',
                'created_at' => now(),
            ]);
            DB::table('user_login_events')->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();

            if ($alert) {
                self::alert($user, $eventId);
            }

            return $eventId;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Bell notification + e-mail (when SMTP is set up). */
    public static function alert(User $user, int $eventId): void
    {
        try {
            $e = DB::table('user_login_events')->where('id', $eventId)->first();
            if (! $e) {
                return;
            }
            $what = ($e->label ?: 'A new device').($e->ip ? " (IP {$e->ip})" : '');
            AppNotification::addFor([$user->id], 'new_login', 'New sign-in to your account', "{$what} signed in. If this was not you, secure your account.", '/profile#security');

            $to = array_filter([(string) $user->email], fn ($m) => filter_var($m, FILTER_VALIDATE_EMAIL));
            if ($to && AppSetting::get('mail_host', '') !== '') {
                CronAlerts::send(array_values($to), 'New sign-in to your account', "Hello {$user->name},\n\nYour account was just signed in to from a new device or network:\n\n  {$what}\n  ".now()->format('d M Y H:i')."\n\nIf this was you, you can ignore this message.\nIf it was NOT you, change your password now: ".url('/profile#password')."\n");
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** The newest pending event another device of the user should be asked about (null when none, or only this device's own). */
    public static function pendingFor(Request $request, User $user): ?array
    {
        try {
            if (! Schema::hasTable('user_login_events')) {
                return null;
            }
            $hash = self::deviceHash($request);
            $e = DB::table('user_login_events')->where('user_id', $user->id)->where('status', 'pending')
                ->when($hash !== null, fn ($q) => $q->where('device_hash', '!=', $hash))
                ->where('created_at', '>', now()->subDays(14))->orderByDesc('id')->first();

            return $e ? ['id' => (int) $e->id, 'label' => $e->label, 'ip' => $e->ip, 'at' => Carbon::parse($e->created_at)->format('d M Y H:i')] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** The user's own pending event, only when the acting device is a different one (a new device cannot vouch for itself). */
    private static function actionable(Request $request, User $user, int $eventId): ?object
    {
        $hash = self::deviceHash($request);
        $e = DB::table('user_login_events')->where('id', $eventId)->where('user_id', $user->id)->where('status', 'pending')->first();

        // No cookie = a session from before this feature existed: it may answer.
        return $e && $e->device_hash !== $hash ? $e : null;
    }

    public static function confirm(Request $request, User $user, int $eventId): bool
    {
        if (! self::actionable($request, $user, $eventId)) {
            return false;
        }
        DB::table('user_login_events')->where('id', $eventId)->update(['status' => 'confirmed']);

        return true;
    }

    /** "Not me": end every other session, invalidate remember-me cookies, log it and warn the admins. */
    public static function deny(Request $request, User $user, int $eventId): bool
    {
        $e = self::actionable($request, $user, $eventId);
        if (! $e) {
            return false;
        }
        DB::table('user_login_events')->where('id', $eventId)->update(['status' => 'denied']);
        self::endOtherSessions($request, $user);
        try {
            app(ActivityLogger::class)->warning("\"{$user->username}\" reported an unauthorized sign-in ({$e->label}, IP {$e->ip})", 'auth');
            PushNotifier::notify('login_failed', null, 'Account reported an unauthorized sign-in', "\"{$user->username}\": {$e->label}, IP {$e->ip}.", '/logs?category=auth');
        } catch (\Throwable $ex) {
            report($ex);
        }

        return true;
    }

    /** Delete the user's other sessions (database session driver) and rotate the remember-me token. */
    public static function endOtherSessions(Request $request, User $user): int
    {
        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();
        if (config('session.driver') !== 'database') {
            return 0;
        }

        return DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))
            ->where('user_id', $user->id)->where('id', '!=', $request->session()->getId())->delete();
    }

    /** The user's last sign-ins for Profile > Security. @return list<array<string,mixed>> */
    public static function recent(Request $request, User $user, int $limit = 10): array
    {
        try {
            if (! Schema::hasTable('user_login_events')) {
                return [];
            }
            $hash = self::deviceHash($request);

            return DB::table('user_login_events')->where('user_id', $user->id)->orderByDesc('id')->limit($limit)->get()
                ->map(fn ($e) => [
                    'id' => (int) $e->id, 'label' => $e->label ?: 'Unknown device', 'ip' => $e->ip, 'status' => $e->status,
                    'new' => (bool) ($e->is_new_device || $e->is_new_ip),
                    'at' => Carbon::parse($e->created_at)->format('d M Y H:i'),
                    'this_device' => $hash !== null && $e->device_hash === $hash,
                ])->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** /24 (IPv4) or /48 (IPv6) prefix of an IP; null when it is not an IP. */
    public static function net(?string $ip): ?string
    {
        $bin = $ip ? @inet_pton($ip) : false;
        if ($bin === false) {
            return null;
        }
        if (strlen($bin) === 4) {
            return implode('.', array_slice(array_map('ord', str_split($bin)), 0, 3)).'.0/24';
        }

        return bin2hex(substr($bin, 0, 6)).'/48';
    }

    /** "Chrome on Windows" from a user agent. */
    public static function label(string $ua): string
    {
        ['browser' => $browser, 'os' => $os] = self::parts($ua);

        return "{$browser} on {$os}";
    }

    /** @return array{browser: string, os: string} */
    public static function parts(string $ua): array
    {
        $browser = match (true) {
            (bool) preg_match('~Edg(e|A|iOS)?/~', $ua) => 'Edge',
            (bool) preg_match('~OPR/|Opera~', $ua) => 'Opera',
            (bool) preg_match('~Firefox/|FxiOS/~', $ua) => 'Firefox',
            (bool) preg_match('~Chrome/|CriOS/~', $ua) => 'Chrome',
            (bool) preg_match('~Safari/~', $ua) => 'Safari',
            default => 'Browser',
        };
        $os = match (true) {
            (bool) preg_match('~Windows~', $ua) => 'Windows',
            (bool) preg_match('~Android~', $ua) => 'Android',
            (bool) preg_match('~iPhone|iPad|iPod~', $ua) => 'iOS',
            (bool) preg_match('~Mac OS X|Macintosh~', $ua) => 'macOS',
            (bool) preg_match('~Linux|X11~', $ua) => 'Linux',
            default => 'unknown system',
        };

        return ['browser' => $browser, 'os' => $os];
    }
}
