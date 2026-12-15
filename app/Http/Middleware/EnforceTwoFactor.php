<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * When the company requires two-factor (Settings > General) a signed-in user without it can only reach the pages needed to
 * set it up (Profile), sign out, and the bell. Everything else goes to Profile > Security until it is done.
 */
class EnforceTwoFactor
{
    /** Paths that stay open while two-factor is still missing. */
    private const OPEN = ['profile', 'profile/*', 'logout', 'login/*', 'broadcasting/auth', 'notifications', 'notifications/*', 'login-alert/*', 'up'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || $user->hasTwoFactor() || ! $user->twoFactorRequired() || $request->is(...self::OPEN)) {
            return $next($request);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => 'Two-factor authentication is required. Set it up in Profile > Security.', 'two_factor_required' => true], 403);
        }

        return redirect('/profile#security')->with('flash_message', 'Your company requires two-factor sign-in. Set it up here to continue.')->with('flash_type', 'warning');
    }
}
