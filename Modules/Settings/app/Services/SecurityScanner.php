<?php

namespace Modules\Settings\Services;

/**
 * Security scan of the application folder: (1) tracked files against the trusted baseline, (2) suspicious (webshell-like) code and
 * executable files in places that must never hold any, (3) weak configuration / exposed files.
 *
 * Built for shared hosting: every call to step() works inside a time budget and the scan continues where it stopped (state in
 * SecurityStore), so a short PHP time limit never kills it. vendor/ is not hashed file by file: composer.lock and
 * vendor/composer/installed.json are, and they describe it. Paths are injectable, so tests scan a temp folder.
 */
final class SecurityScanner
{
    public const SEVERITIES = ['critical' => 5, 'high' => 4, 'medium' => 3, 'low' => 2, 'info' => 1];

    /** Folders whose *.php are first-party code (hashed + content-scanned). */
    private const CODE_DIRS = ['app', 'Modules', 'routes', 'config', 'database', 'resources', 'bootstrap'];

    private const TRACKED_FILES = ['artisan', 'composer.json', 'composer.lock', 'vendor/composer/installed.json', 'vendor/composer/autoload_real.php', 'vendor/composer/autoload_static.php', 'vendor/composer/autoload_psr4.php', 'vendor/composer/autoload_classmap.php', 'vendor/composer/autoload_files.php'];

    private const SKIP_DIRS = ['node_modules', 'vendor', '.git', 'cache'];

    /** Executable in the web server's eyes. */
    private const EXEC_EXT = '/\.(php\d?|phtml|pht|phar)$/i';

    private const DOUBLE_EXT = '/\.(php\d?|phtml|pht|phar)\.[a-z0-9]{1,6}$/i';

    private const MAX_FILE = 1_048_576;

    /** @var list<array{0:string,1:string,2:string,3:string}> [regex, severity, rule, message] */
    private const PATTERNS = [
        ['/\beval\s*\(\s*(?:base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|rawurldecode|hex2bin|convert_uudecode)\s*\(/i', 'critical', 'eval_decoder', 'eval() of decoded data (typical obfuscated webshell)'],
        ['/(?<![\w>:$])(?:eval|assert|system|shell_exec|passthru|exec|popen|proc_open|pcntl_exec)\s*\(\s*\$_(?:REQUEST|POST|GET|COOKIE|SERVER|FILES)\b/i', 'critical', 'exec_input', 'Runs request data as code / a command'],
        ['/\bbase64_decode\s*\(\s*\$_(?:REQUEST|POST|GET|COOKIE)\b/i', 'critical', 'decode_input', 'Decodes request data (payload loader)'],
        ['/(?<![\w>:$\\\\])\$\w+\s*\(\s*\$_(?:REQUEST|POST|GET|COOKIE)\b/', 'critical', 'varfunc_input', 'Calls a variable function with request data'],
        ['/preg_replace\s*\(\s*([\'"])(.).*?\2[a-df-z]*e[a-df-z]*\1/is', 'critical', 'preg_e', 'preg_replace with the /e modifier (code execution)'],
        ['/\b(?:c99shell|r57shell|b374k|WSO\s*Shell|FilesMan|IndoXploit|Mini\s*Shell)\b/i', 'critical', 'known_shell', 'Name of a known webshell'],
        ['/\b(?:gzinflate|gzuncompress)\s*\(\s*base64_decode\s*\(/i', 'high', 'packed_payload', 'Packed (gzip + base64) payload'],
        ['/(?<![\w>:$])(?<!function )(?:eval|assert|create_function)\s*\(/i', 'medium', 'eval_use', 'Uses eval / assert / create_function'],
        ['/(?<![\w>:$])(?:shell_exec|passthru|popen|proc_open|pcntl_exec)\s*\(/i', 'medium', 'shell_use', 'Starts a system command'],
    ];

    /** @var array<string,mixed> */
    private array $cfg;

    /** @param  array<string,mixed>  $cfg  overrides of liveConfig() (tests) */
    public function __construct(private string $base, private string $public, array $cfg = [])
    {
        $this->base = rtrim(str_replace('\\', '/', $base), '/');
        $this->public = rtrim(str_replace('\\', '/', $public), '/');
        $this->cfg = $cfg + self::liveConfig();
    }

    /** Audits beyond file integrity: code (SAST), database, packages (CVE), website (black-box). Off unless a caller asks, so tests stay offline. */
    public const AUDITS = ['code', 'database', 'packages', 'website'];

    /** These files spell out the rules themselves: hashed (integrity) but not content-scanned. */
    private const RULE_FILES = [
        'Modules/Settings/app/Services/SecurityScanner.php', 'Modules/Settings/app/Services/SecurityCodeAudit.php',
        'Modules/Settings/app/Services/SecurityDatabaseAudit.php', 'Modules/Settings/app/Services/SecurityPackageAudit.php',
        'Modules/Settings/app/Services/SecurityWebsiteProbe.php',
    ];

    public static function make(): self
    {
        return new self(base_path(), public_path(), [
            'audits' => self::AUDITS,
            'trust_all_proxies' => trim((string) env('TRUSTED_PROXIES', '*')) === '*',
        ]);
    }

    private function audit(string $name): bool
    {
        return in_array($name, (array) ($this->cfg['audits'] ?? []), true);
    }

    /**
     * Whole-site checks run once per scan: database, packages, website. A failing audit never stops the scan.
     *
     * @return list<array<string,mixed>>
     */
    private function extraFindings(): array
    {
        $out = [];
        $run = [
            'database' => ['database', fn () => SecurityDatabaseAudit::run()],
            'packages' => ['packages', fn () => SecurityPackageAudit::run($this->base)],
            'website' => ['website', fn () => SecurityWebsiteProbe::run((string) $this->cfg['app_url'])],
        ];
        foreach ($run as $name => [$type, $fn]) {
            if (! $this->audit($name)) {
                continue;
            }
            try {
                foreach ($fn() as [$sev, $rule, $path, $line, $msg, $detail]) {
                    $out[] = $this->finding($sev, $type, $rule, $path, $line, $msg, SecurityScanner::mask((string) $detail), null);
                }
            } catch (\Throwable $e) {
                $out[] = $this->finding('info', $type, 'audit_failed', $type, null, ucfirst($name).' audit failed: '.mb_substr($e->getMessage(), 0, 160), '', null);
            }
        }

        return $out;
    }

    /** @return array<string,mixed> */
    public static function liveConfig(): array
    {
        return [
            'app_debug' => (bool) config('app.debug'),
            'app_env' => (string) config('app.env'),
            'app_url' => (string) config('app.url'),
            'app_key' => (string) config('app.key') !== '',
            'session_secure' => config('session.secure'),
            'session_encrypt' => (bool) config('session.encrypt'),
            'display_errors' => in_array(strtolower((string) ini_get('display_errors')), ['1', 'on', 'true', 'stdout'], true),
            'exec_enabled' => function_exists('exec') && ! in_array('exec', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true),
            'is_windows' => DIRECTORY_SEPARATOR === '\\',
        ];
    }

    // ------------------------------------------------------------------ run

    /** Scan to the end (command line / tests). @return array<string,mixed> */
    public function run(float $budget = 300): array
    {
        $r = $this->step($budget, true);
        while (! $r['done']) {
            $r = $this->step($budget);
        }

        return $r['result'];
    }

    /**
     * Work for at most $budget seconds, then stop; the next call continues. $restart starts a new scan.
     *
     * @return array{done:bool,progress:array{done:int,total:int},result:?array<string,mixed>}
     */
    public function step(float $budget = 20, bool $restart = false): array
    {
        $t0 = microtime(true);
        $s = $restart ? null : SecurityStore::state();
        if (! $s || ($s['base'] ?? '') !== $this->base) {
            $s = ['base' => $this->base, 'started' => time(), 'list' => $this->discover(), 'i' => 0, 'hashes' => [], 'accepted' => [], 'findings' => [...$this->configFindings(), ...$this->extraFindings()]];
        }
        $n = count($s['list']);
        while ($s['i'] < $n) {
            $f = $s['list'][$s['i']];
            $this->scanFile($f, $s);
            $s['i']++;
            if (microtime(true) - $t0 > $budget) {
                break;
            }
        }
        if ($s['i'] < $n) {
            SecurityStore::saveState($s);

            return ['done' => false, 'progress' => ['done' => $s['i'], 'total' => $n], 'result' => null];
        }
        SecurityStore::clearState();

        return ['done' => true, 'progress' => ['done' => $n, 'total' => $n], 'result' => $this->finish($s)];
    }

    // ------------------------------------------------------------------ discovery

    /** @return list<array{p:string,t:bool,s:bool,z:bool}> p = path relative to the base, t = tracked, s = scan content, z = zone where executable files must not exist */
    private function discover(): array
    {
        $out = [];
        $add = function (string $rel, bool $t, bool $s, bool $z) use (&$out) {
            $out[$rel] = ['p' => $rel, 't' => ($out[$rel]['t'] ?? false) || $t, 's' => ($out[$rel]['s'] ?? false) || $s, 'z' => ($out[$rel]['z'] ?? false) || $z];
        };

        foreach (self::TRACKED_FILES as $f) {
            if (is_file($this->base.'/'.$f)) {
                $add($f, true, str_ends_with($f, '.php'), false);
            }
        }
        foreach (['index.php', '.htaccess'] as $f) { // the web root may live outside the project folder (cPanel public_html)
            if (is_file($this->public.'/'.$f)) {
                $add($this->relative($this->public.'/'.$f), true, $f === 'index.php', false);
            }
        }
        foreach (self::CODE_DIRS as $d) {
            foreach ($this->walk($this->base.'/'.$d) as $rel) {
                if (preg_match('/\.php$/i', $rel)) {
                    $add($d.'/'.$rel, true, true, false);
                }
            }
        }
        // Vue sources: content-scanned only (XSS patterns); they are built into public/build, so not hash-tracked
        if ($this->audit('code')) {
            foreach (['resources', 'Modules'] as $d) {
                foreach ($this->walk($this->base.'/'.$d) as $rel) {
                    if (preg_match('/\.vue$/i', $rel)) {
                        $add($d.'/'.$rel, false, true, false);
                    }
                }
            }
        }
        // bootstrap/cache holds generated PHP (legit) but is still scanned for code
        foreach ($this->walk($this->base.'/bootstrap/cache', skip: ['node_modules']) as $rel) {
            if (preg_match('/\.php$/i', $rel)) {
                $add('bootstrap/cache/'.$rel, false, true, false);
            }
        }
        // web root: no PHP except index.php, no .htaccess / .user.ini besides the main .htaccess
        foreach ($this->walk($this->public, skip: ['node_modules', '.git']) as $rel) {
            $abs = $this->public.'/'.$rel;
            $relBase = $this->relative($abs);
            $isMainIndex = $rel === 'index.php' || $rel === '.htaccess';
            if ($isMainIndex) {
                continue;
            }
            if (preg_match(self::EXEC_EXT, $rel) || preg_match(self::DOUBLE_EXT, $rel) || preg_match('#(^|/)(\.htaccess|\.user\.ini)$#i', $rel)) {
                $add($relBase, false, (bool) preg_match(self::EXEC_EXT, $rel), true);
            }
        }
        // storage: same rule (compiled Blade views are legit PHP and skipped)
        foreach ($this->walk($this->base.'/storage', skip: ['node_modules', '.git', 'views']) as $rel) {
            if (preg_match(self::EXEC_EXT, $rel) || preg_match(self::DOUBLE_EXT, $rel) || preg_match('#(^|/)(\.htaccess|\.user\.ini)$#i', $rel)) {
                if (preg_match('#^framework/views/#', $rel)) {
                    continue;
                }
                $add('storage/'.$rel, false, (bool) preg_match(self::EXEC_EXT, $rel), true);
            }
        }
        // Vite output: file names carry a content hash and change on every build, so only the manifest is tracked (it names every asset)
        $manifest = $this->public.'/build/manifest.json';
        if (is_file($manifest)) {
            $add($this->relative($manifest), true, false, false);
        }
        ksort($out);

        return array_values($out);
    }

    /** Files below $dir as paths relative to it; symlinks are not followed. @return \Generator<string> */
    private function walk(string $dir, array $skip = self::SKIP_DIRS): \Generator
    {
        if (! is_dir($dir) || is_link($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            function (\SplFileInfo $f) use ($skip) {
                if ($f->isLink()) {
                    return false;
                }

                return ! ($f->isDir() && in_array($f->getFilename(), $skip, true));
            }
        ));
        $len = strlen(str_replace('\\', '/', $dir)) + 1;
        foreach ($it as $f) {
            if ($f->isFile()) {
                yield substr(str_replace('\\', '/', $f->getPathname()), $len);
            }
        }
    }

    private function relative(string $abs): string
    {
        $abs = str_replace('\\', '/', $abs);

        if (str_starts_with($abs, $this->base.'/')) {
            return substr($abs, strlen($this->base) + 1);
        }

        return str_starts_with($abs, $this->public.'/') ? '@public/'.substr($abs, strlen($this->public) + 1) : ltrim($abs, '/');
    }

    /** Absolute path of a path made by relative(). */
    private function abs(string $p): string
    {
        return str_starts_with($p, '@public/') ? $this->public.'/'.substr($p, 8) : $this->base.'/'.$p;
    }

    // ------------------------------------------------------------------ one file

    /** @param array{p:string,t:bool,s:bool,z:bool} $f */
    private function scanFile(array $f, array &$s): void
    {
        $abs = $this->abs($f['p']);
        if (! is_file($abs)) {
            return;
        }
        $hash = null;
        if ($f['t'] || $f['z'] || $f['s']) {
            $hash = @hash_file('sha256', $abs) ?: null;
        }
        if ($f['t'] && $hash) {
            $s['hashes'][$f['p']] = $hash;
        }
        // permissions: a file anybody on the server can modify (or a private file anybody can read) is a way in
        if (! $this->cfg['is_windows'] && ($f['t'] || $f['z'] || $f['s'])) {
            $mode = @fileperms($abs) ?: 0;
            $name = basename($f['p']);
            $bad = null;
            if ($mode & 0002) {
                $bad = ['high', 'perms_writable', $f['p'].' can be changed by every user on the server (permission '.substr(sprintf('%o', $mode), -3).'). Set it to 644: an attacker on the same host could edit it.'];
            } elseif (str_starts_with($name, '.env') && ($mode & 0004)) {
                $bad = ['high', 'perms_readable', $f['p'].' can be read by every user on the server (permission '.substr(sprintf('%o', $mode), -3).'). Set it to 600 or 640.'];
            } elseif ($f['z'] && ($mode & 0111)) {
                $bad = ['medium', 'perms_exec', $f['p'].' is marked executable (permission '.substr(sprintf('%o', $mode), -3).').'];
            }
            if ($bad) {
                if (($s['perm_count'] ?? 0) < 40) {
                    $s['findings'][] = $this->finding($bad[0], 'config', $bad[1], $f['p'], null, $bad[2], '', $hash);
                } else {
                    $s['perm_more'] = ($s['perm_more'] ?? 0) + 1;
                }
                $s['perm_count'] = ($s['perm_count'] ?? 0) + 1;
            }
        }
        if ($f['z']) {
            $why = preg_match(self::DOUBLE_EXT, $f['p']) ? 'A PHP file hidden behind a harmless extension' : (preg_match(self::EXEC_EXT, $f['p']) ? 'An executable PHP file where none should exist' : 'A server config file where none should exist');
            $s['findings'][] = $this->finding('critical', 'code', 'php_in_zone', $f['p'], null, $why, '', $hash);
        }
        // the rule list itself spells out every pattern: it is hashed (integrity) but its text is not content-scanned
        if ($f['s'] && filesize($abs) <= self::MAX_FILE && ! in_array($f['p'], self::RULE_FILES, true)) {
            $this->scanContent($f['p'], $abs, (string) $hash, $s);
        }
    }

    private function scanContent(string $rel, string $abs, string $hash, array &$s): void
    {
        $src = (string) @file_get_contents($abs);
        if ($src === '') {
            return;
        }
        $lines = null;
        // static code analysis: application bugs (SQL injection, XSS, ...), not malware
        if ($this->audit('code')) {
            foreach (SecurityCodeAudit::scan($rel, $src) as [$sev, $rule, $line, $msg, $excerpt]) {
                if ($sev === 'medium' || $sev === 'low') { // "Accept as baseline" freezes these reviewed hints while the file is unchanged
                    $s['accepted_candidates'][$rel] = $hash;
                }
                $s['findings'][] = $this->finding($sev, 'sast', $rule, $rel, $line, $msg, $excerpt, $hash);
            }
        }
        if (! preg_match('/\.php$/i', $rel)) { // Vue files are not PHP: no webshell rules, no long-line rule
            return;
        }
        foreach (self::PATTERNS as [$re, $sev, $rule, $msg]) {
            if (! preg_match($re, $src, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            $line = substr_count($src, "\n", 0, $m[0][1]) + 1;
            $excerpt = $this->excerpt($src, $m[0][1]);
            if ($sev === 'medium') { // "Accept as baseline" freezes these: they stay quiet while the file is unchanged
                $s['accepted_candidates'][$rel] = $hash;
            }
            $s['findings'][] = $this->finding($sev, 'code', $rule, $rel, $line, $msg, $excerpt, $hash);
        }
        // long obfuscated lines
        $lines ??= explode("\n", $src);
        foreach ($lines as $i => $l) {
            if (strlen($l) > 2000 && ! str_ends_with($rel, '.blade.php')) {
                $s['findings'][] = $this->finding('medium', 'code', 'long_line', $rel, $i + 1, 'Very long line ('.number_format(strlen($l)).' characters): obfuscated or generated code', substr($l, 0, 120).'…', $hash);
                break;
            }
        }
    }

    private function excerpt(string $src, int $offset): string
    {
        $start = strrpos(substr($src, 0, $offset), "\n");
        $start = $start === false ? 0 : $start + 1;
        $end = strpos($src, "\n", $offset);
        $line = substr($src, $start, ($end === false ? strlen($src) : $end) - $start);

        return self::mask(mb_substr(trim($line), 0, 200));
    }

    /** Secrets never go into a result file or a screen. */
    public static function mask(string $text): string
    {
        return preg_replace('/((?:pass(?:word)?|secret|token|api[_-]?key|private[_-]?key)[\'"]?\s*(?:=>|=|:)\s*[\'"])[^\'"]{3,}([\'"])/i', '$1***$2', $text) ?? $text;
    }

    // ------------------------------------------------------------------ config

    /** @return list<array<string,mixed>> */
    private function configFindings(): array
    {
        $c = $this->cfg;
        $out = [];
        $add = function (string $sev, string $rule, string $msg, ?string $path = null) use (&$out) {
            $out[] = $this->finding($sev, 'config', $rule, $path ?? '', null, $msg, '', null);
        };
        $prod = in_array($c['app_env'], ['production', 'prod'], true);

        if (! $c['app_key']) {
            $add('critical', 'no_app_key', 'APP_KEY is empty: sessions and encrypted data are not protected.');
        }
        if ($c['app_debug'] && $prod) {
            $add('critical', 'debug_on', 'APP_DEBUG is on in production: errors show paths, queries and secrets to visitors.');
        } elseif ($c['app_debug']) {
            $add('low', 'debug_on_dev', 'APP_DEBUG is on (fine on a developer machine, never on the live site).');
        }
        if (! $prod) {
            $add('low', 'env_not_production', 'APP_ENV is "'.$c['app_env'].'" (set it to production on the live site).');
        }
        if ($prod && str_starts_with(strtolower($c['app_url']), 'http://') && ! str_contains($c['app_url'], 'localhost')) {
            $add('medium', 'url_http', 'APP_URL is not https.');
        }
        if ($prod && str_starts_with(strtolower($c['app_url']), 'https://') && ! $c['session_secure']) {
            $add('medium', 'cookie_not_secure', 'SESSION_SECURE_COOKIE is not set: the session cookie can travel over plain http.');
        }
        if ($prod && $c['display_errors']) {
            $add('medium', 'display_errors', 'PHP display_errors is on in production.');
        }
        if (! $c['session_encrypt']) {
            $add('info', 'session_plain', 'Session data is not encrypted (SESSION_ENCRYPT=false).');
        }
        if (! empty($c['trust_all_proxies'])) {
            $add('low', 'trust_all_proxies', 'Every proxy is trusted (TRUSTED_PROXIES is not set): anybody who reaches the server directly can fake their IP address (login lockout, IP whitelist). Set TRUSTED_PROXIES to your proxy / Cloudflare ranges.');
        }
        if ($c['exec_enabled']) {
            $add('info', 'exec_enabled', 'PHP exec() is enabled: a webshell could run commands. Disable it in php.ini if nothing needs it.');
        }

        // .env and other secrets must not be reachable from the web root
        $web = realpath($this->public) ?: $this->public;
        $baseReal = realpath($this->base) ?: $this->base;
        if (str_replace('\\', '/', $web) === str_replace('\\', '/', $baseReal)) {
            $add('critical', 'webroot_is_base', 'The web root is the project folder: .env, vendor/ and storage/ can be downloaded.');
        }
        foreach (['.env', '.env.encrypted', '.git', 'composer.json', 'composer.lock', 'artisan', 'phpinfo.php', 'info.php', 'backups', 'backup', 'dump.sql', 'database.sql', 'db.sql'] as $name) {
            if (str_replace('\\', '/', $web) !== str_replace('\\', '/', $baseReal) && file_exists($this->public.'/'.$name)) {
                $add($name === '.git' || str_starts_with($name, '.env') ? 'critical' : 'high', 'exposed_file', 'A private file is inside the web root: '.$name, $this->relative($this->public.'/'.$name));
            }
        }
        foreach (new \DirectoryIterator(is_dir($this->public) ? $this->public : $this->base) as $f) {
            if ($f->isDot() || ! $f->isFile()) {
                continue;
            }
            if (preg_match('/\.(sql|sql\.gz|zip|tar|tar\.gz|tgz|bak|old|orig|swp|log)$/i', $f->getFilename()) || preg_match('/~$/', $f->getFilename())) {
                $add('high', 'exposed_file', 'A backup / dump / log file is inside the web root: '.$f->getFilename(), $this->relative($f->getPathname()));
            }
        }
        if (! is_file($this->public.'/.htaccess') && ! $c['is_windows']) {
            $add('low', 'no_htaccess', 'public/.htaccess is missing (rewrite rules and directory listing protection).');
        }

        // file permissions (not meaningful on Windows)
        if (! $c['is_windows']) {
            foreach (['.env' => 0004, 'storage' => 0002, 'bootstrap/cache' => 0002] as $rel => $bit) {
                $p = $this->base.'/'.$rel;
                if (file_exists($p) && (@fileperms($p) & $bit)) {
                    $add($rel === '.env' ? 'high' : 'medium', 'perms', $rel === '.env' ? '.env is readable by every user on the server.' : "$rel is writable by every user on the server (chmod 775 or 755).", $rel);
                }
            }
        }

        $headers = $this->base.'/bootstrap/app.php';
        $hasHeaders = false;
        foreach ([$headers, ...glob($this->base.'/app/Http/Middleware/*.php') ?: []] as $f) {
            if (is_file($f) && preg_match('/X-Frame-Options|Strict-Transport-Security|Content-Security-Policy/i', (string) file_get_contents($f))) {
                $hasHeaders = true;
                break;
            }
        }
        if (! $hasHeaders) {
            $add('info', 'no_security_headers', 'No security headers (X-Frame-Options, HSTS, Content-Security-Policy) are sent by the application; set them in .htaccess / the server if you can.');
        }

        return $out;
    }

    // ------------------------------------------------------------------ result

    /** @return array<string,mixed> */
    private function finish(array $s): array
    {
        $base = SecurityStore::baseline();
        $ignored = SecurityStore::ignored();
        $findings = $s['findings'];
        if (! empty($s['perm_more'])) {
            $findings[] = $this->finding('medium', 'config', 'perms_many', '', null, $s['perm_more'].' more files have unsafe permissions (only the first 40 are listed). Fix them in bulk: find . -type f -exec chmod 644 {} \; and find . -type d -exec chmod 755 {} \;', '', null);
        }

        // 1. integrity against the baseline
        $integrity = 0;
        if ($base['state'] === 'ok') {
            $old = $base['files'];
            $new = $s['hashes'];
            foreach ($new as $path => $hash) {
                if (! isset($old[$path])) {
                    $findings[] = $this->finding('high', 'integrity', 'file_added', $path, null, 'New file since the baseline', '', $hash);
                    $integrity++;
                } elseif ($old[$path] !== $hash) {
                    $findings[] = $this->finding('high', 'integrity', 'file_modified', $path, null, 'File changed since the baseline', '', $hash);
                    $integrity++;
                }
            }
            foreach ($old as $path => $hash) {
                if (str_contains($path, 'build/assets/')) { // older baselines tracked Vite assets one by one: no longer tracked, not "deleted"
                    continue;
                }
                if (! isset($new[$path])) {
                    $findings[] = $this->finding('high', 'integrity', 'file_deleted', $path, null, 'File deleted since the baseline', '', $hash);
                    $integrity++;
                }
            }
        } elseif ($base['state'] === 'tampered') {
            $findings[] = $this->finding('critical', 'integrity', 'baseline_tampered', 'storage/app/private/security/baseline.json', null, 'The baseline file does not match its signature: it was edited outside this tool. Review the files, then accept a new baseline.', '', null);
        }

        // 2. medium code hits the admin accepted with the baseline stay quiet while that file is unchanged
        $accepted = $base['accepted'];
        $findings = array_values(array_filter($findings, function ($f) use ($accepted) {
            $frozen = ($f['severity'] === 'medium' && $f['type'] === 'code') || (in_array($f['severity'], ['medium', 'low'], true) && $f['type'] === 'sast');

            return ! ($frozen && isset($accepted[$f['path']]) && $accepted[$f['path']] === ($f['file_hash'] ?? null));
        }));

        // 3. ignored by an admin
        $shown = [];
        $ignoredCount = 0;
        foreach ($findings as $f) {
            if (isset($ignored[$f['id']])) {
                $ignoredCount++;

                continue;
            }
            $shown[] = $f;
        }
        usort($shown, fn ($a, $b) => (self::SEVERITIES[$b['severity']] <=> self::SEVERITIES[$a['severity']]) ?: strcmp($a['path'], $b['path']));

        $counts = array_fill_keys(array_keys(self::SEVERITIES), 0);
        foreach ($shown as $f) {
            $counts[$f['severity']]++;
        }
        // "compromised" = signs of a hack (malware in files, changed files). Vulnerabilities (sast / packages / database / website) are "danger" at most.
        $compromise = collect($shown)->contains(fn ($f) => ($f['severity'] === 'critical' && in_array($f['type'], ['code', 'integrity'], true)) || ($f['type'] === 'integrity' && $f['severity'] === 'high'));
        $status = $compromise ? 'compromised' : ($counts['critical'] || $counts['high'] ? 'danger' : ($counts['medium'] || $counts['low'] ? 'warning' : 'ok'));

        SecurityStore::saveLastHashes($s['hashes'], $s['accepted_candidates'] ?? [], time());

        $result = [
            'scanned_at' => now()->toIso8601String(),
            'seconds' => max(0, time() - (int) $s['started']),
            'files' => count($s['list']),
            'tracked' => count($s['hashes']),
            'status' => $status,
            'counts' => $counts,
            'alerts' => $counts['critical'] + $counts['high'],
            'integrity_changed' => $integrity,
            'baseline' => ['state' => $base['state'], 'created_at' => $base['created_at'], 'created_by' => $base['created_by'], 'files' => count($base['files'])],
            'ignored' => $ignoredCount,
            'findings' => array_slice($shown, 0, 500),
            'truncated' => max(0, count($shown) - 500),
        ];
        SecurityStore::saveLast($result);

        return $result;
    }

    /** @return array<string,mixed> */
    private function finding(string $sev, string $type, string $rule, string $path, ?int $line, string $message, string $detail, ?string $hash): array
    {
        return [
            'id' => substr(sha1($type.'|'.$rule.'|'.$path.'|'.($hash ?? '').'|'.(in_array($type, ['code', 'integrity', 'sast'], true) ? ($type === 'sast' ? (string) $line : '') : $message)), 0, 16),
            'severity' => $sev, 'type' => $type, 'rule' => $rule, 'path' => $path, 'line' => $line,
            'message' => $message, 'detail' => $detail, 'file_hash' => $hash,
        ];
    }

    /** Lines around a finding for the "View snippet" button (escaped by the page, secrets masked, small). */
    public function snippet(array $finding): ?array
    {
        if (! in_array($finding['type'], ['code', 'integrity', 'sast'], true) || $finding['rule'] === 'file_deleted' || $finding['path'] === '') {
            return null;
        }
        $abs = $this->abs($finding['path']);
        $real = realpath($abs);
        $root = realpath($this->base);
        if (! $real || ! $root || ! str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $root).'/') || ! is_file($real) || filesize($real) > self::MAX_FILE) {
            return null;
        }
        $lines = explode("\n", (string) file_get_contents($real));
        $at = max(1, (int) ($finding['line'] ?? 1));
        $from = max(1, $at - 3);
        $out = [];
        $bytes = 0;
        for ($i = $from; $i <= min(count($lines), $at + 3); $i++) {
            $t = self::mask(mb_substr(rtrim($lines[$i - 1], "\r"), 0, 300));
            $bytes += strlen($t);
            if ($bytes > 4096) {
                break;
            }
            $out[] = ['n' => $i, 'text' => $t, 'hit' => $i === $at];
        }

        return ['path' => $finding['path'], 'lines' => $out];
    }
}
