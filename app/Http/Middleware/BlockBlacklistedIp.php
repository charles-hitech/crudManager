<?php

namespace App\Http\Middleware;

use App\Support\LoginBlocklist;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** First in the web stack: an IP on the permanent blacklist (too many wrong sign-ins) gets a plain 403 everywhere. */
class BlockBlacklistedIp
{
    public function handle(Request $request, Closure $next): Response
    {
        if (LoginBlocklist::isBlocked((string) $request->ip())) {
            LoginBlocklist::touch((string) $request->ip(), $request->userAgent());

            return response('Access denied.', 403);
        }

        return $next($request);
    }
}
