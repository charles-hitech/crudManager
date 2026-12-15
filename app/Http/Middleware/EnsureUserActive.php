<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs out any logged-in user whose account (or role) has been deactivated
 * since they logged in, so deactivation takes effect immediately.
 */
class EnsureUserActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Also checked on every request, so a changed whitelist (or a session used from another network) ends at once.
        $blocked = $user && ! $user->canAuthenticate()
            ? $user->authBlockedMessage()
            : ($user && ! $user->ipAllowed($request->ip()) ? $user->ipBlockedMessage($request->ip()) : null);

        if ($blocked !== null) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/login')->with('login_error', $blocked);
        }

        return $next($request);
    }
}
