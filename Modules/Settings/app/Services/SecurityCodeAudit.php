<?php

namespace Modules\Settings\Services;

/**
 * Static code analysis (SAST) of the first-party source: the application bugs a web vulnerability scanner reports
 * (SQL injection, XSS, SSRF, path traversal, unsafe upload / deserialization, weak crypto, hard-coded secrets, routes without login).
 *
 * Pattern based, so some hits are "please review" (low / medium) and only request data flowing straight into a dangerous call is
 * "high". At most one hit per rule per file. SecurityScanner stores medium / low hits as accepted when the baseline is accepted.
 */
final class SecurityCodeAudit
{
    /** Raw-SQL entry points. */
    private const SQLFN = 'whereRaw|selectRaw|orderByRaw|havingRaw|groupByRaw|DB::(?:raw|select|statement|unprepared|insert|update|delete)';

    private const REQ = '\$request\b|\brequest\s*\(|\$_(?:GET|POST|REQUEST|COOKIE|FILES)\b';

    /**
     * [regex, severity, rule, message, applies to (php|blade|vue), cheap pre-check words (case-insensitive; any must occur in the file)]
     *
     * @var list<array{0:string,1:string,2:string,3:string,4:string,5:list<string>}>
     */
    private const RULES = [
        ['/\b(?:'.self::SQLFN.')\s*\(\s*(?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|[^,;\'"()])*?(?:'.self::REQ.'|->input\s*\()|\b(?:'.self::SQLFN.')\s*\(\s*"[^"]*\$request\b/', 'high', 'sqli_request', 'Request data goes into a raw SQL fragment (SQL injection). Use bindings (?) or a whitelist.', 'php', ['raw', 'DB::']],
        ['/\b(?:whereRaw|selectRaw|orderByRaw|havingRaw|groupByRaw|DB::(?:raw|select|statement|unprepared))\s*\(\s*(?:"[^"]*\$|(?:\'[^\']*\'|"[^"]*")\s*\.\s*\$|\$)/', 'low', 'sqli_interp', 'Raw SQL built from a variable: confirm it is a whitelisted identifier, never user input (use bindings for values).', 'php', ['raw', 'DB::']],
        ['/(?:\$pdo|\$db|\$conn\w*|\$connection|getPdo\(\))\s*->(?:query|exec)\s*\(\s*(?:"[^"]*\$|(?:\'[^\']*\'|"[^"]*")\s*\.\s*\$|\$)/', 'medium', 'sqli_pdo', 'PDO query built from a variable (SQL injection if it holds user input).', 'php', ['->query', '->exec']],
        ['/\b(?:echo|print)\s+[^;]*\$_(?:GET|POST|REQUEST|COOKIE)\b/', 'high', 'xss_echo', 'Request data is printed without escaping (XSS).', 'php', ['echo', 'print']],
        ['/\bunserialize\s*\(\s*(?:'.self::REQ.')/', 'high', 'unserialize_input', 'unserialize() of request data (object injection / remote code execution).', 'php', ['unserialize']],
        ['/(?<![\w>:$])unserialize\s*\((?!.*allowed_classes)/', 'medium', 'unserialize_use', 'unserialize() without allowed_classes: object injection if the data can be influenced. Prefer json_decode.', 'php', ['unserialize']],
        ['/\b(?:Http::(?:get|post|put|patch|delete|head)|file_get_contents|curl_init|fopen|get_headers)\s*\(\s*(?:'.self::REQ.')/', 'high', 'ssrf_input', 'The server fetches a URL taken from the request (SSRF). Whitelist the host.', 'php', ['Http::', 'file_get_contents', 'curl_init', 'fopen', 'get_headers']],
        ['/\b(?:readfile|file_get_contents|file_put_contents|unlink|include|require|include_once|require_once|Storage::(?:get|delete|download|put))\s*\(\s*[^,;)]*(?:'.self::REQ.')/', 'high', 'file_input', 'A file path is built from request data (path traversal / file inclusion). Validate against a whitelist, use basename().', 'php', ['readfile', 'file_get_contents', 'file_put_contents', 'unlink', 'include', 'require', 'Storage::']],
        ['/->(?:getClientOriginalName|getClientOriginalExtension)\s*\(/', 'medium', 'upload_name', 'Uses the client file name / extension (can be "x.php"). Generate the name and check the real MIME type.', 'php', ['getClientOriginal']],
        ['/\$guarded\s*=\s*\[\s*\]/', 'medium', 'mass_assign', 'Model with $guarded = [] (mass assignment: any request field can be written).', 'php', ['$guarded']],
        ['/\b(?:md5|sha1)\s*\(\s*\$\w*(?:pass|pwd|secret)/i', 'medium', 'weak_hash', 'Password / secret hashed with md5 or sha1. Use Hash::make().', 'php', ['md5', 'sha1']],
        ['/(?:token|password|passwd|otp|secret|nonce|api_?key|reset).*(?<![\w>:$])(?:rand|mt_rand|uniqid|str_shuffle)\s*\(/i', 'medium', 'weak_random', 'Predictable random value used for a secret / token. Use random_bytes() or Str::random().', 'php', ['rand', 'uniqid', 'str_shuffle']],
        ['/openssl_(?:en|de)crypt\s*\([^;]*[\'"](?:des[\w-]*|rc4|aes-\d+-ecb)[\'"]/i', 'medium', 'weak_crypto', 'Weak cipher (DES / RC4 / ECB).', 'php', ['openssl_']],
        ['/[\'"]verify[\'"]\s*=>\s*false|withoutVerifying\s*\(|CURLOPT_SSL_VERIFYPEER\s*,\s*(?:false|0)/', 'medium', 'tls_verify_off', 'TLS certificate verification is turned off (man-in-the-middle).', 'php', ['verify', 'withoutVerifying', 'VERIFYPEER']],
        ['/(?:->away|Redirect::to)\s*\(\s*\$request|\bredirect\s*\(\s*(?:\$request\b|request\s*\()/', 'medium', 'open_redirect', 'Redirects to an address taken from the request (open redirect / phishing).', 'php', ['redirect', 'away']],
        ['/validateCsrfTokens\s*\(\s*except|\$except\s*=\s*\[\s*[\'"]/', 'medium', 'csrf_except', 'Routes are excluded from CSRF protection.', 'php', ['validateCsrfTokens', '$except']],
        ['/(?<![\w>:$])phpinfo\s*\(/', 'medium', 'phpinfo', 'phpinfo() leaks the server configuration.', 'php', ['phpinfo']],
        ['/(?<![\w>:$])(?<!function )(?:dd|dump|var_dump|ray)\s*\(/', 'low', 'debug_call', 'Debug call (dd / dump / var_dump) left in the code: can leak data.', 'php', ['dd(', 'dump(', 'var_dump', 'ray(']],
        ['/[\'"](?:sk_live_[0-9a-zA-Z]{16,}|shpat_[0-9a-f]{20,}|shpss_[0-9a-f]{20,}|AKIA[0-9A-Z]{16}|AIza[0-9A-Za-z_\-]{35}|xox[abp]-[0-9A-Za-z\-]{10,}|ghp_[0-9A-Za-z]{30,})/', 'high', 'hardcoded_secret', 'A live-looking API key / token is written in the source. Move it to .env and rotate it.', 'php', ['sk_live_', 'shpat_', 'shpss_', 'AKIA', 'AIza', 'xox', 'ghp_']],
        ['/[\'"]\w*(?i:password|passwd|secret|api_?key|access_?token|private_?key)[\'"]\s*=>\s*[\'"](?=[^\'"]*[0-9A-Z])[A-Za-z0-9\/+=_\-.@!#%^&]{12,}[\'"]/', 'medium', 'hardcoded_cred', 'A password / secret looks hard-coded in the source. Use env().', 'php', ['password', 'passwd', 'secret', 'api_key', 'apikey', 'access_token', 'private_key']],
        ['/\{!!(?![^}]*\b(?:e|csrf_field|json_encode|Vite::\w+)\s*\()[^}]*!!\}/', 'medium', 'xss_blade_raw', 'Blade prints unescaped output ({!! !!}). XSS if it can hold user data; use {{ }}.', 'blade', ['{!!']],
        ['/\sv-html\s*=/', 'medium', 'xss_vhtml', 'v-html renders raw HTML (XSS if the value can hold user data). Use {{ }} or sanitize.', 'vue', ['v-html']],
        ['/\.innerHTML\s*=(?!=)|insertAdjacentHTML\s*\(|document\.write\s*\(/', 'medium', 'xss_innerhtml', 'Writes HTML into the page (XSS if the value can hold user data).', 'vue', ['innerHTML', 'insertAdjacentHTML', 'document.write']],
        ['/localStorage\.setItem\s*\(\s*[\'"][^\'"]*(?:token|password|secret)/i', 'low', 'token_in_storage', 'A token / secret is kept in localStorage (readable by any XSS).', 'vue', ['localStorage']],
    ];

    /** Kind of a source file by its path, or null when it is not analysed. */
    public static function kind(string $rel): ?string
    {
        if (preg_match('/\.blade\.php$/i', $rel)) {
            return 'blade';
        }
        if (preg_match('/\.php$/i', $rel)) {
            return 'php';
        }

        return preg_match('/\.vue$/i', $rel) ? 'vue' : null;
    }

    /**
     * @return list<array{0:string,1:string,2:?int,3:string,4:string}> [severity, rule, line, message, excerpt]
     */
    public static function scan(string $rel, string $src): array
    {
        $kind = self::kind($rel);
        if ($kind === null || $src === '') {
            return [];
        }
        $active = [];
        foreach (self::RULES as $r) {
            // a Blade file is PHP too: it gets the php rules and the blade rules
            if ($r[4] !== $kind && ! ($kind === 'blade' && $r[4] === 'php')) {
                continue;
            }
            foreach ($r[5] as $needle) {
                if (stripos($src, $needle) !== false) {
                    $active[] = $r;
                    break;
                }
            }
        }
        $out = [];
        if ($active) {
            $done = [];
            foreach (explode("\n", $src) as $i => $line) {
                $t = ltrim($line);
                if ($t === '' || str_starts_with($t, '//') || str_starts_with($t, '*') || str_starts_with($t, '/*') || str_starts_with($t, '#')) {
                    continue;
                }
                foreach ($active as $r) {
                    if (isset($done[$r[2]]) || ! preg_match($r[0], $line)) {
                        continue;
                    }
                    $done[$r[2]] = true;
                    $out[] = [$r[1], $r[2], $i + 1, $r[3], SecurityScanner::mask(mb_substr(trim($line), 0, 200))];
                }
            }
        }
        if (preg_match('#(?:^|/)routes/web\.php$#', $rel) && ! str_starts_with($rel, 'Modules/Auth/')) {
            $out = [...$out, ...self::routes($src)];
        }

        return $out;
    }

    /** A state-changing route (POST / PUT / PATCH / DELETE) declared before any auth / key middleware in the file. */
    private static function routes(string $src): array
    {
        foreach (explode("\n", $src) as $i => $line) {
            if (preg_match('/\b(?:auth|cron\.key|master\.pin|auth:\w+)\b/', $line)) {
                return [];
            }
            if (preg_match('/Route::(?:post|put|patch|delete|any|match)\s*\(/', $line)) {
                return [['medium', 'route_no_auth', $i + 1, 'A route that changes data is declared without any "auth" middleware before it.', SecurityScanner::mask(mb_substr(trim($line), 0, 200))]];
            }
        }

        return [];
    }
}
