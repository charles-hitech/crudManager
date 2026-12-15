<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route-level enforcement of the per-role menu permissions:
 *   ->middleware('menu:orders,read')   // read or write access to the "orders" menu
 *   ->middleware('menu:orders,write')  // write access only
 * Super roles always pass (handled by the menu-read / menu-write gates).
 */
class EnsureMenuAccess
{
    public function handle(Request $request, Closure $next, string $menuKey, string $level = 'read'): Response
    {
        $gate = $level === 'write' ? 'menu-write' : 'menu-read';

        if (! Gate::allows($gate, $menuKey)) {
            if ($request->expectsJson()) {
                abort(403, 'You do not have permission to perform this action.');
            }
            abort(403);
        }

        return $next($request);
    }
}
