<?php

use App\Http\Middleware\BlockBlacklistedIp;
use App\Http\Middleware\EnsureAppConfigured;
use App\Http\Middleware\EnsureCompanyNotDown;
use App\Http\Middleware\EnsureMenuAccess;
use App\Http\Middleware\EnforceTwoFactor;
use App\Http\Middleware\EnsureUserActive;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\IdentifyTenant;
use App\Http\Middleware\RequireMasterPin;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\VerifyCronApiKey;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

// Server without a plain .env: read the values from .env.encrypted in memory (no-op when a .env exists).
\App\Support\EncryptedEnv::load(dirname(__DIR__));

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // The site sits behind Cloudflare / a reverse proxy that terminates HTTPS. Trust its
        // X-Forwarded-* headers so Laravel sees the request as https and builds https redirects/URLs
        // (otherwise login redirects go to http:// and the browser blocks them as mixed content).
        // TRUSTED_PROXIES (comma separated IPs / CIDR, e.g. the Cloudflare ranges) limits who may set X-Forwarded-*; the default '*'
        // keeps the old behaviour. With '*', anybody who reaches the origin directly can fake their IP (login lockout, IP whitelist).
        $proxies = trim((string) env('TRUSTED_PROXIES', '*'));
        $middleware->trustProxies(at: $proxies === '*' ? '*' : array_values(array_filter(array_map('trim', explode(',', $proxies)))));

        // Setup Guard: no-ops for guests/API routes/exempt paths internally,
        // safe to append globally to the web stack (mirrors the legacy
        // guard block running after every route registration in index.php).
        // EnsureCompanyNotDown sits after HandleInertiaRequests so the maintenance page gets the shared props,
        // and before EnsureAppConfigured so a down company is never redirected to Settings.
        // IdentifyTenant first: points the tenant connection at the current company's database (no-op until ready).
        // Permanently blocked IPs (Login Security) get 403 before anything else runs.
        $middleware->web(prepend: [BlockBlacklistedIp::class]);
        $middleware->web(append: [SecurityHeaders::class, IdentifyTenant::class, EnsureUserActive::class, EnforceTwoFactor::class, HandleInertiaRequests::class, EnsureCompanyNotDown::class, EnsureAppConfigured::class]);

        $middleware->alias([
            'menu' => EnsureMenuAccess::class,
            'cron.key' => VerifyCronApiKey::class,
            'master.pin' => RequireMasterPin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // A request refused by a rate limit (429) is written to the activity log (category auth) so the agent can report
        // floods. One entry per IP and path every 5 minutes; returns null so the normal 429 response is unchanged.
        $exceptions->render(function (\Illuminate\Http\Exceptions\ThrottleRequestsException $e, \Illuminate\Http\Request $request) {
            try {
                $ip = (string) $request->ip();
                if (\Illuminate\Support\Facades\Cache::add('ratelimit.log.'.sha1($ip.'|'.$request->path()), 1, 300)) {
                    app(\Modules\Core\Services\ActivityLogger::class)->warning('Rate limit hit: '.$request->method().' /'.mb_substr($request->path(), 0, 80)." from IP {$ip}", 'auth');
                }
            } catch (\Throwable) {
            }

            return null;
        });
        // Database trouble (lock wait timeout, deadlock, too many connections, lost connection) becomes a push / bell alert.
        // It does not replace normal error reporting.
        $exceptions->report(function (\Illuminate\Database\QueryException $e) {
            \App\Support\DatabaseAlerts::report($e);
        });
    })->create();
