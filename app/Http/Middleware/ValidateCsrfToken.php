<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken as BaseValidateCsrfToken;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Same CSRF check as Laravel's, but the readable token cookie is called "_xt" instead of "XSRF-TOKEN".
 * The default name is how technology-detect tools (Wappalyzer) recognise Laravel. The header the browser sends back
 * is unchanged (X-XSRF-TOKEN), and the Inertia client is told the new name in resources/js/app.js (http.setClient).
 */
class ValidateCsrfToken extends BaseValidateCsrfToken
{
    public const COOKIE = '_xt';

    /** Also removes a leftover "XSRF-TOKEN" cookie from before the rename (it would keep giving Laravel away until it expired). */
    protected function addCookieToResponse($request, $response)
    {
        $response = parent::addCookieToResponse($request, $response);
        if ($request->cookies->has('XSRF-TOKEN')) {
            $config = config('session');
            $response->headers->clearCookie('XSRF-TOKEN', $config['path'] ?? '/', $config['domain'] ?? null, (bool) ($config['secure'] ?? false), false, $config['same_site'] ?? null);
        }

        return $response;
    }

    protected function newCookie($request, $config)
    {
        return new Cookie(
            self::COOKIE,
            $request->session()->token(),
            $this->availableAt(60 * $config['lifetime']),
            $config['path'],
            $config['domain'],
            $config['secure'],
            false,
            false,
            $config['same_site'] ?? null,
            $config['partitioned'] ?? false
        );
    }
}
