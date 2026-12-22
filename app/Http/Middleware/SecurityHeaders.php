<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Settings\Models\AppSetting;
use Symfony\Component\HttpFoundation\Response;

/**
 * Browser hardening headers on every web response (clickjacking, MIME sniffing, referrer leaks, plain-http downgrade).
 * Deliberately no strict script-src: the Inertia/Vite pages use inline bootstrapping, so a full CSP would break them.
 * A header that a route or the web server already set is left alone.
 */
class SecurityHeaders
{
    /** @param  Closure(Request): (Response)  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $h = $response->headers;

        $defaults = [
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'geolocation=(), payment=(), usb=()',
            'Content-Security-Policy' => "frame-ancestors 'self'; base-uri 'self'; object-src 'none'",
        ];
        if ($request->isSecure()) {
            $defaults['Strict-Transport-Security'] = 'max-age=31536000';
        }
        foreach ($defaults as $name => $value) {
            if (! $h->has($name)) {
                $h->set($name, $value);
            }
        }
        $h->remove('X-Powered-By');

        // Inspect blocked (Settings > General): drop the response headers technology-detect tools read.
        try {
            $hide = ! AppSetting::inspectAllowed();
        } catch (\Throwable) {
            $hide = false; // settings table not reachable: leave the headers alone
        }
        if ($hide) {
            foreach (array_keys($h->all()) as $name) {
                if (str_starts_with($name, 'x-inertia-devtools')) { // Inertia dev-tools ids only: X-Inertia, X-Inertia-Location etc. are needed by the client
                    $h->remove($name);
                }
            }
            // Inertia adds "Vary: X-Inertia". Every Inertia request also sends X-Requested-With, so varying on that keeps caches correct.
            if ($h->has('Vary')) {
                $vary = array_map('trim', explode(',', implode(',', $h->all('vary'))));
                $vary = array_values(array_unique(array_map(fn ($v) => strcasecmp($v, 'X-Inertia') === 0 ? 'X-Requested-With' : $v, array_filter($vary))));
                $h->set('Vary', implode(', ', $vary));
            }
        }
        if (! headers_sent()) {
            header_remove('X-Powered-By'); // the one PHP itself adds (expose_php)
        }

        return $response;
    }
}
