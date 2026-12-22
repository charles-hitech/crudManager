<?php

namespace Modules\Settings\Services;

use App\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Black-box check of the running site (the part of a web vulnerability scanner that sends real requests): it requests the
 * application's own URL the way a stranger would and reports missing security headers, unsafe cookies, readable secrets
 * (/.env, /.git, logs), directory listing, debug pages, open CORS and a missing https redirect. Only GET requests, no attack payloads.
 */
final class SecurityWebsiteProbe
{
    /** path => [what must be in the body to count as exposed, severity, message] */
    private const EXPOSED = [
        '/.env' => ['/^\s*[A-Z][A-Z0-9_]*=/m', 'critical', 'The .env file can be downloaded (passwords and keys).'],
        '/.git/HEAD' => ['/^ref:\s/', 'critical', 'The .git folder is public: the whole source code can be downloaded.'],
        '/storage/logs/laravel.log' => ['/\[\d{4}-\d{2}-\d{2}/', 'high', 'The application log is public (it contains errors, paths and sometimes data).'],
        '/vendor/composer/installed.json' => ['/"packages"/', 'high', 'vendor/ is reachable from the web.'],
        '/composer.json' => ['/"require"/', 'medium', 'composer.json is reachable from the web (reveals the packages and versions).'],
        '/phpinfo.php' => ['/phpinfo\(\)|PHP Version/i', 'high', 'phpinfo() page is public.'],
        '/_ignition/health-check' => ['/canExecute|can_execute/i', 'high', 'Ignition debug endpoint is reachable (remote code execution history).'],
        '/telescope' => ['/Telescope/i', 'high', 'Laravel Telescope is public.'],
        '/backup.sql' => ['/INSERT INTO|CREATE TABLE/i', 'critical', 'A database dump is public.'],
        '/dump.sql' => ['/INSERT INTO|CREATE TABLE/i', 'critical', 'A database dump is public.'],
    ];

    /**
     * @return list<array{0:string,1:string,2:string,3:?int,4:string,5:string}> [severity, rule, path, line, message, detail]
     */
    public static function run(string $appUrl): array
    {
        $base = rtrim(trim($appUrl), '/');
        if (! preg_match('#^https?://[^/\s]+#i', $base)) {
            return [['info', 'web_no_url', 'website', null, 'APP_URL is not set: the website checks were skipped.', '']];
        }
        $out = [];
        $add = function (string $sev, string $rule, string $path, string $msg, string $detail = '') use (&$out) {
            $out[] = [$sev, $rule, $path, null, $msg, $detail];
        };
        $https = str_starts_with(strtolower($base), 'https://');
        $httpBase = $https ? 'http://'.substr($base, 8) : null;
        $missing = '/zz-no-such-page-'.bin2hex(random_bytes(3));
        $paths = array_keys(self::EXPOSED);

        try {
            $res = Http::pool(function (Pool $pool) use ($base, $httpBase, $paths, $missing) {
                $req = fn (string $k) => $pool->as($k)->timeout(6)->withoutRedirecting()->withHeaders(['User-Agent' => 'SecurityScan/1.0']);
                $calls = [
                    $req('home')->get($base.'/login'),
                    $req('cors')->withHeaders(['Origin' => 'https://evil.example'])->get($base.'/login'),
                    $req('missing')->get($base.$missing),
                    $req('listing')->get($base.'/storage/'),
                ];
                if ($httpBase) {
                    $calls[] = $req('http')->get($httpBase.'/login');
                }
                foreach ($paths as $i => $p) {
                    $calls[] = $req('x'.$i)->get($base.$p);
                }

                return $calls;
            });
        } catch (\Throwable $e) {
            return [['info', 'web_unreachable', 'website', null, 'The website checks could not run: '.mb_substr($e->getMessage(), 0, 160), '']];
        }

        $home = $res['home'] ?? null;
        if (! $home instanceof Response) {
            $why = $home instanceof ConnectionException ? mb_substr($home->getMessage(), 0, 160) : 'no answer';

            return [['info', 'web_unreachable', 'website', null, "Could not open {$base}/login from the server itself ({$why}): the website checks were skipped.", '']];
        }

        // APP_URL must lead to this application: a 404 / 5xx on /login means another site (or a broken one) answered
        if ($home->status() >= 400) {
            return [['info', 'web_not_app', 'website', null, "{$base}/login answered HTTP {$home->status()}: APP_URL does not point to this application (or the site is down), so the website checks were skipped.", '']];
        }

        // --- headers
        $h = fn (Response $r, string $n) => $r->header($n);
        if (! $h($home, 'X-Frame-Options') && ! preg_match('/frame-ancestors/i', $h($home, 'Content-Security-Policy'))) {
            $add('medium', 'hdr_clickjacking', '/login', 'No X-Frame-Options / frame-ancestors: the site can be framed by another site (clickjacking).');
        }
        if (strtolower($h($home, 'X-Content-Type-Options')) !== 'nosniff') {
            $add('low', 'hdr_nosniff', '/login', 'X-Content-Type-Options: nosniff is missing.');
        }
        if ($https && ! $h($home, 'Strict-Transport-Security')) {
            $add('medium', 'hdr_hsts', '/login', 'Strict-Transport-Security (HSTS) is missing: browsers may use plain http.');
        }
        if (! $h($home, 'Referrer-Policy')) {
            $add('low', 'hdr_referrer', '/login', 'Referrer-Policy is missing (full URLs may leak to other sites).');
        }
        if (! $h($home, 'Content-Security-Policy')) {
            $add('info', 'hdr_csp', '/login', 'No Content-Security-Policy.');
        }
        if (preg_match('/\d+\.\d+/', $h($home, 'Server'))) {
            $add('low', 'hdr_server_version', '/login', 'The Server header shows the exact version ('.$h($home, 'Server').'). Hide it (ServerTokens Prod).');
        }
        if ($h($home, 'X-Powered-By') !== '') {
            $add('low', 'hdr_powered_by', '/login', 'X-Powered-By shows the technology ('.$h($home, 'X-Powered-By').'). Set expose_php=Off.');
        }

        // --- cookies
        foreach ((array) $home->toPsrResponse()->getHeader('Set-Cookie') as $c) {
            $name = trim(explode('=', $c, 2)[0]);
            if ($name === '' || strcasecmp($name, 'XSRF-TOKEN') === 0 || strcasecmp($name, ValidateCsrfToken::COOKIE) === 0) { // the XSRF cookie must be readable by the page script
                continue;
            }
            if ($https && ! preg_match('/;\s*secure\b/i', $c)) {
                $add('medium', 'cookie_no_secure', 'cookie:'.$name, "Cookie {$name} has no Secure flag: it can be sent over plain http.");
            }
            if (! preg_match('/;\s*httponly\b/i', $c)) {
                $add('medium', 'cookie_no_httponly', 'cookie:'.$name, "Cookie {$name} has no HttpOnly flag: a script (XSS) can read it.");
            }
            if (! preg_match('/;\s*samesite=/i', $c)) {
                $add('low', 'cookie_no_samesite', 'cookie:'.$name, "Cookie {$name} has no SameSite attribute (CSRF).");
            }
        }

        // --- https redirect
        if (($r = $res['http'] ?? null) instanceof Response) {
            $loc = strtolower($r->header('Location'));
            if (! ($r->status() >= 300 && $r->status() < 400 && str_starts_with($loc, 'https://'))) {
                $add('medium', 'web_no_https_redirect', '/login', 'http:// does not redirect to https:// (status '.$r->status().').');
            }
        }

        // --- CORS
        if (($r = $res['cors'] ?? null) instanceof Response) {
            $o = $r->header('Access-Control-Allow-Origin');
            if ($o === 'https://evil.example' || ($o === '*' && strtolower($r->header('Access-Control-Allow-Credentials')) === 'true')) {
                $add('high', 'cors_open', '/login', 'CORS reflects any origin ('.$o.'): another site can read answers with the visitor\'s login.');
            }
        }

        // --- error pages and directory listing
        if (($r = $res['missing'] ?? null) instanceof Response && preg_match('#Stack trace|Whoops|vendor/laravel/framework|Illuminate\\\\#', $r->body())) {
            $add('high', 'web_debug_page', $missing, 'The error page shows a stack trace / source paths (debug mode).');
        }
        if (($r = $res['listing'] ?? null) instanceof Response && $r->status() === 200 && preg_match('/<title>Index of|Directory listing for/i', $r->body())) {
            $add('high', 'web_dir_listing', '/storage/', 'Directory listing is on: visitors can browse the folder.');
        }

        // --- exposed files
        foreach ($paths as $i => $p) {
            $r = $res['x'.$i] ?? null;
            if (! $r instanceof Response || $r->status() !== 200) {
                continue;
            }
            [$re, $sev, $msg] = self::EXPOSED[$p];
            if (preg_match($re, mb_substr($r->body(), 0, 4000))) {
                $add($sev, 'web_exposed', $p, $msg);
            }
        }

        return $out;
    }
}
