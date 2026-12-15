<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Modules\Settings\Services\SecurityCodeAudit;
use Modules\Settings\Services\SecurityDatabaseAudit;
use Modules\Settings\Services\SecurityPackageAudit;
use Modules\Settings\Services\SecurityScanner;
use Modules\Settings\Services\SecurityWebsiteProbe;
use Tests\TestCase;

/** The vulnerability checks of System Monitor > Security: code (SAST), packages, website, database, response headers. */
class SecurityAuditsTest extends TestCase
{
    private function rules(array $hits): array
    {
        return array_column($hits, 1);
    }

    public function test_code_audit_flags_request_data_in_raw_sql_and_unsafe_output(): void
    {
        $src = <<<'PHP'
<?php
class A {
    function a($request) {
        DB::table('t')->whereRaw("name = '".$request->name."'")->get();
        $x = unserialize($_POST['d']);
        Http::get($request->url);
        file_put_contents($request->path, 'x');
        $m->guarded = 1;
    }
}
PHP;
        $r = $this->rules(SecurityCodeAudit::scan('app/A.php', $src));
        $this->assertContains('sqli_request', $r);
        $this->assertContains('unserialize_input', $r);
        $this->assertContains('ssrf_input', $r);
        $this->assertContains('file_input', $r);
    }

    public function test_code_audit_is_quiet_on_safe_code(): void
    {
        $src = "<?php\nclass A { function a(\$request) {\n DB::table('t')->whereRaw('name = ?', [\$request->name])->get();\n \$v = \$request->validate(['a' => 'required']);\n} }\n";
        $this->assertSame([], SecurityCodeAudit::scan('app/A.php', $src));
        // request->query() is not PDO; a function named dump() is not a debug call; a config key name is not a password
        $this->assertSame([], SecurityCodeAudit::scan("app/B.php", "<?php\n\$v = \$request->query(\$k, '');\npublic static function dump(\$x) {}\n\$f = ['password' => 'backup_remote_key'];\n"));
        $this->assertSame(["sqli_pdo"], $this->rules(SecurityCodeAudit::scan("app/C.php", "<?php\n\$pdo->exec(\"DROP TABLE \".\$t);\n")));
    }

    public function test_code_audit_vue_blade_and_comments(): void
    {
        $this->assertSame(['xss_vhtml'], $this->rules(SecurityCodeAudit::scan('resources/js/A.vue', '<template><div v-html="x"></div></template>')));
        $this->assertSame(['xss_blade_raw'], $this->rules(SecurityCodeAudit::scan('resources/views/a.blade.php', '<p>{!! $body !!}</p>')));
        $this->assertSame([], SecurityCodeAudit::scan('resources/views/a.blade.php', '<p>{!! e($body) !!}</p>'));
        $this->assertSame([], SecurityCodeAudit::scan('app/A.php', "<?php\n// DB::raw(\$request->x)\n"));
    }

    public function test_code_audit_route_without_auth(): void
    {
        $bad = "<?php\nRoute::post('/x', [C::class, 'a']);\nRoute::middleware('auth')->group(function () {});\n";
        $ok = "<?php\nRoute::middleware('auth')->group(function () {\n Route::post('/x', [C::class, 'a']);\n});\n";
        $this->assertSame(['route_no_auth'], $this->rules(SecurityCodeAudit::scan('Modules/X/routes/web.php', $bad)));
        $this->assertSame([], SecurityCodeAudit::scan('Modules/X/routes/web.php', $ok));
        $this->assertSame([], SecurityCodeAudit::scan('Modules/Auth/routes/web.php', $bad));
    }

    public function test_scanner_reports_code_vulnerabilities_without_calling_it_a_compromise(): void
    {
        Storage::fake('local');
        $dir = sys_get_temp_dir().'/zz_audit_'.bin2hex(random_bytes(4));
        foreach (['app', 'storage/app', 'public', 'resources/js'] as $d) {
            mkdir($dir.'/'.$d, 0777, true);
        }
        file_put_contents($dir.'/public/index.php', "<?php\n");
        file_put_contents($dir.'/app/Bad.php', "<?php\nDB::select(\"select * from t where id = \".\$request->id);\n");
        file_put_contents($dir.'/resources/js/P.vue', '<template><i v-html="x"></i></template>');
        $cfg = ['app_debug' => false, 'app_env' => 'production', 'app_url' => 'https://x.test', 'session_secure' => true, 'session_encrypt' => true, 'display_errors' => false, 'is_windows' => true, 'audits' => ['code']];
        try {
            $r = (new SecurityScanner($dir, $dir.'/public', $cfg))->run(30);
            $rules = array_map(fn ($f) => $f['type'].':'.$f['rule'].'@'.$f['path'], $r['findings']);
            $this->assertContains('sast:sqli_request@app/Bad.php', $rules);
            $this->assertContains('sast:xss_vhtml@resources/js/P.vue', $rules);
            $this->assertSame('danger', $r['status']);
        } finally {
            @unlink($dir.'/app/Bad.php');
            @unlink($dir.'/resources/js/P.vue');
            @unlink($dir.'/public/index.php');
            foreach (['app', 'storage/app', 'storage', 'public', 'resources/js', 'resources'] as $d) {
                @rmdir($dir.'/'.$d);
            }
            @rmdir($dir);
        }
    }

    public function test_website_probe_reports_missing_headers_unsafe_cookies_and_exposed_env(): void
    {
        Http::fake([
            '*/.env' => Http::response("APP_KEY=base64:abc\nDB_PASSWORD=x\n", 200),
            '*/login' => Http::response('ok', 200, ['Set-Cookie' => 'laravel_session=abc; path=/', 'Server' => 'Apache/2.4.58']),
            '*' => Http::response('Not found', 404),
        ]);
        $r = SecurityWebsiteProbe::run('https://shop.test');
        $rules = $this->rules($r);
        foreach (['hdr_clickjacking', 'hdr_hsts', 'hdr_nosniff', 'hdr_server_version', 'cookie_no_secure', 'cookie_no_httponly', 'web_exposed', 'web_no_https_redirect'] as $rule) {
            $this->assertContains($rule, $rules, $rule);
        }
        $exposed = collect($r)->firstWhere(1, 'web_exposed');
        $this->assertSame(['critical', '/.env'], [$exposed[0], $exposed[2]]);
    }

    public function test_website_probe_is_clean_for_a_hardened_site(): void
    {
        Http::fake([
            '*/login' => Http::response('ok', 200, ['X-Frame-Options' => 'SAMEORIGIN', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'same-origin', 'Content-Security-Policy' => "frame-ancestors 'self'", 'Strict-Transport-Security' => 'max-age=1']),
            '*' => Http::response('Not found', 404),
        ]);
        $r = SecurityWebsiteProbe::run('https://shop.test');
        // only the plain-http redirect can still be reported (the fake answers 200 for http://shop.test/login too)
        $this->assertSame([], array_values(array_diff($this->rules($r), ['web_no_https_redirect'])));
    }

    public function test_package_audit_reads_the_lock_files_and_maps_the_severity(): void
    {
        Cache::flush();
        $dir = sys_get_temp_dir().'/zz_pkg_'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/composer.lock', json_encode(['packages' => [['name' => 'acme/lib', 'version' => 'v1.0.0'], ['name' => 'old/pkg', 'version' => '2.0.0', 'abandoned' => 'new/pkg']]]));
        Http::fake([
            'api.osv.dev/v1/querybatch' => Http::response(['results' => [['vulns' => [['id' => 'GHSA-xxxx']]], []]]),
            'api.osv.dev/v1/vulns/*' => Http::response(['summary' => 'Remote code execution', 'database_specific' => ['severity' => 'CRITICAL'], 'affected' => [['package' => ['name' => 'acme/lib'], 'ranges' => [['events' => [['introduced' => '0'], ['fixed' => '1.0.1']]]]]]]),
        ]);
        try {
            $r = SecurityPackageAudit::run($dir);
            $vuln = collect($r)->firstWhere(1, 'pkg_vulnerable');
            $this->assertSame('critical', $vuln[0]);
            $this->assertStringContainsString('acme/lib 1.0.0', $vuln[4]);
            $this->assertSame('Fixed in 1.0.1', $vuln[5]);
            $this->assertContains('pkg_abandoned', $this->rules($r));
        } finally {
            @unlink($dir.'/composer.lock');
            @rmdir($dir);
        }
    }

    public function test_package_audit_degrades_to_info_when_osv_is_unreachable(): void
    {
        Cache::flush();
        $dir = sys_get_temp_dir().'/zz_pkg_'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/composer.lock', json_encode(['packages' => [['name' => 'acme/lib', 'version' => '1.0.0']]]));
        Http::fake(['api.osv.dev/*' => Http::response('', 500)]);
        try {
            $this->assertSame(['pkg_unchecked'], $this->rules(SecurityPackageAudit::run($dir)));
        } finally {
            @unlink($dir.'/composer.lock');
            @rmdir($dir);
        }
    }

    public function test_database_audit_runs_read_only_and_returns_findings_in_the_common_shape(): void
    {
        $r = SecurityDatabaseAudit::run();
        $this->assertIsArray($r);
        foreach ($r as $f) {
            $this->assertCount(6, $f);
            $this->assertContains($f[0], ['critical', 'high', 'medium', 'low', 'info']);
        }
    }

    public function test_every_web_response_carries_the_security_headers(): void
    {
        $res = $this->get('/login');
        $res->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $res->assertHeader('X-Content-Type-Options', 'nosniff');
        $res->assertHeader('Referrer-Policy');
        $res->assertHeader('Content-Security-Policy');
        $this->assertFalse($res->headers->has('X-Powered-By'));
    }

    public function test_fixed_version_is_the_one_for_the_installed_branch(): void
    {
        $adv = ['affected' => [['package' => ['name' => 'laravel/framework'], 'ranges' => [['events' => [['introduced' => '10.0.0'], ['fixed' => '10.50.4']]]]],
            ['package' => ['name' => 'laravel/framework'], 'ranges' => [['events' => [['introduced' => '12.0.0'], ['fixed' => '12.68.0']]]]]],
            'references' => [['url' => 'https://github.com/laravel/framework/releases/tag/v11.56.1'], ['url' => 'https://github.com/laravel/framework/releases/tag/v10.50.4']]];
        $this->assertSame('11.56.1', SecurityPackageAudit::fixedIn($adv, 'laravel/framework', '11.55.0'));
        $this->assertSame('12.68.0', SecurityPackageAudit::fixedIn($adv, 'laravel/framework', '12.1.0'));
        $this->assertSame('', SecurityPackageAudit::fixedIn($adv, 'laravel/framework', '13.0.0'));
    }
}
