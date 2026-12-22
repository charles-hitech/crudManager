<?php

namespace App\Http\Middleware;

use App\Support\AttemptLimiter;
use App\Support\LoginAlerts;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Core\Services\ActivityLogger;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards risky actions (cron on/off/delete, company database actions, company delete) with the signed-in user's
 * master password (4 digit PIN from Profile). The PIN is read from the "master_password" input or the
 * X-Master-Pin header. Wrong PINs are rate limited per user (5 tries, then 60 seconds).
 *
 * Usage: ->middleware('master.pin')  or  ->middleware('master.pin:action=test')  (skip when the input equals the value).
 * Controllers that only need it for some requests call RequireMasterPin::verify($request) themselves.
 */
class RequireMasterPin
{
    public const FIELD = 'master_password';

    private const MAX_ATTEMPTS = 5;

    private const LOCK_SECONDS = 60;

    public function handle(Request $request, Closure $next, string ...$skipWhen): Response
    {
        foreach ($skipWhen as $rule) {
            [$field, $value] = array_pad(explode('=', $rule, 2), 2, '');
            if ($field !== '' && (string) $request->input($field) === $value) {
                return $next($request);
            }
        }

        return self::verify($request) ?? $next($request);
    }

    /** Null when the PIN is right; otherwise the response to send back (JSON 422 for fetch calls, redirect with errors for Inertia). */
    public static function verify(Request $request): ?Response
    {
        $user = $request->user();
        if (! $user) {
            return self::fail($request, 'Please sign in again.', 401);
        }
        if (! $user->canUseMasterPin()) {
            return self::fail($request, 'Master password is not enabled for your account. Ask a super admin to allow it (Users > edit).', 403);
        }
        if (! $user->hasMasterPin()) {
            return self::fail($request, 'Set a master password first (My Profile → Master password).');
        }

        $key = 'master-pin:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            return self::fail($request, 'Too many wrong master passwords. Try again in '.RateLimiter::availableIn($key).' seconds.', 429);
        }

        $given = trim((string) ($request->input(self::FIELD) ?? $request->header('X-Master-Pin', '')));
        if ($given === '' || ! hash_equals((string) $user->master_password, $given)) {
            RateLimiter::hit($key, self::LOCK_SECONDS);
            app(ActivityLogger::class)->warning("Wrong master password from \"{$user->username}\" on ".$request->method().' /'.$request->path(), 'auth');

            $locked = RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS);
            LoginAlerts::pinFailed($user, (string) $request->ip(), $request->method().' /'.$request->path(), $locked);

            // The 5th wrong one starts the lock: say so with the seconds, so the dialog can count down.
            if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
                return self::fail($request, 'Too many wrong master passwords. Try again in '.RateLimiter::availableIn($key).' seconds.', 429);
            }

            return self::fail($request, $given === ''
                ? 'Enter your master password.'
                : 'The master password is not right. '.AttemptLimiter::leftText(RateLimiter::remaining($key, self::MAX_ATTEMPTS)).'.');
        }

        RateLimiter::clear($key);

        return null;
    }

    private static function fail(Request $request, string $message, int $status = 422): Response
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['success' => false, 'message' => $message, 'errors' => [self::FIELD => [$message]]], $status);
        }

        return back()->withErrors([self::FIELD => $message]);
    }
}
