<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Used to be the legacy "Setup Guard": it sent a signed-in user to Integration Settings until the ERPLY / Shopify
 * credentials and sync settings had been saved. Those integrations (and the Integration Setting tab where the settings
 * were saved) were removed, so nothing is left to configure first; the guard now lets every request through.
 * Kept registered so the middleware stack and its alias stay unchanged.
 */
class EnsureAppConfigured
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }
}
