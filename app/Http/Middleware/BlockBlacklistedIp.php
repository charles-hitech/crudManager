<?php

namespace App\Http\Middleware;

use App\Support\LoginBlocklist;
use Closure;
use Illuminate\Http\Request;

/** A permanently blocked IP (Login Security) gets 403 on every page until an admin unblocks it. */
class BlockBlacklistedIp
{
    public function handle(Request $request, Closure $next)
    {
        if (LoginBlocklist::isBlocked((string) $request->ip())) {
            abort(403, 'Your IP address is blocked.');
        }

        return $next($request);
    }
}
