<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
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
        if (! headers_sent()) {
            header_remove('X-Powered-By'); // the one PHP itself adds (expose_php)
        }

        return $response;
    }
}
