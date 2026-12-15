<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Modules\Settings\Models\AppSetting;
use Modules\Settings\Services\SecurityAlerts;
use Modules\Settings\Services\SecurityScanner;
use Modules\Settings\Services\SecurityStore;
use Tests\TestCase;

/** Scans a throw-away folder with the 'local' disk faked: nothing of the real project or its security state is touched. */
class SecurityScannerTest extends TestCase
{
    private string $dir;

    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->dir = sys_get_temp_dir().'/zz_sec_'.bin2hex(random_bytes(4));
        foreach (['app', 'storage/app', 'public', 'routes', 'vendor/x'] as $d) {
            mkdir($this->dir.'/'.$d, 0777, true);
        }
        file_put_contents($this->dir.'/app/Ok.php', "<?php\nclass Ok { function a() { return 1; } }\n");
        file_put_contents($this->dir.'/public/index.php', "<?php\nrequire 'x';\n");
        file_put_contents($this->dir.'/vendor/x/evil.php', "<?php eval(base64_decode(\$_POST['a']));");
        foreach (['security_alerts', 'security_last_scan_at', 'security_status', 'security_alert_hash'] as $k) {
            $this->saved[$k] = AppSetting::get($k);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $k => $v) {
            AppSetting::setMany([$k => $v ?? '']);
        }
        $rm = function (string $p) use (&$rm) {
            foreach (glob($p.'/{,.}*', GLOB_BRACE) ?: [] as $f) {
                if (in_array(basename($f), ['.', '..'], true)) {
                    continue;
                }
                is_dir($f) ? $rm($f) : @unlink($f);
            }
            @rmdir($p);
        };
        $rm($this->dir);
        parent::tearDown();
    }

    private function scanner(array $cfg = []): SecurityScanner
    {
        return new SecurityScanner($this->dir, $this->dir.'/public', $cfg + ['app_debug' => false, 'app_env' => 'production', 'app_url' => 'https://x.test', 'session_secure' => true, 'session_encrypt' => true, 'display_errors' => false, 'is_windows' => true]);
    }

    private function rules(array $r): array
    {
        return array_map(fn ($f) => $f['rule'].'@'.$f['path'], $r['findings']);
    }

    private function baselineNow(): void
    {
        $this->scanner()->run(30);
        SecurityStore::saveBaseline(SecurityStore::lastHashes(), SecurityStore::lastAccepted(), 'tester');
    }

    public function test_clean_tree_is_ok_and_vendor_is_not_scanned(): void
    {
        $r = $this->scanner()->run(30);
        $this->assertSame('ok', $r['status']);
        $this->assertSame([], array_filter($this->rules($r), fn ($x) => str_contains($x, 'vendor')));
    }

    public function test_detects_modified_added_and_deleted_files_after_baseline(): void
    {
        $this->baselineNow();
        $this->assertSame('ok', $this->scanner()->run(30)['status']);

        file_put_contents($this->dir.'/app/Ok.php', "<?php\nclass Ok { function a() { return 2; } }\n");
        file_put_contents($this->dir.'/app/New.php', "<?php\nclass N {}\n");
        $r = $this->scanner()->run(30);
        $rules = $this->rules($r);
        $this->assertContains('file_modified@app/Ok.php', $rules);
        $this->assertContains('file_added@app/New.php', $rules);
        $this->assertSame('compromised', $r['status']);

        unlink($this->dir.'/app/Ok.php');
        $this->assertContains('file_deleted@app/Ok.php', $this->rules($this->scanner()->run(30)));
    }

    public function test_webshell_samples_flagged_and_benign_code_is_not(): void
    {
        file_put_contents($this->dir.'/app/Shell.php', "<?php\neval(base64_decode(\$_POST['x']));\n");
        file_put_contents($this->dir.'/app/Shell2.php', "<?php\n\$f = \$_GET['f'];\n\$f(\$_POST['c']);\n");
        file_put_contents($this->dir.'/app/Benign.php', "<?php\nclass B { function run() { \$this->exec(\$cmd); return \$x->system(\$y); } }\n");
        $rules = $this->rules($this->scanner()->run(30));
        $this->assertContains('eval_decoder@app/Shell.php', $rules);
        $this->assertContains('varfunc_input@app/Shell2.php', $rules);
        $this->assertSame([], array_filter($rules, fn ($x) => str_contains($x, 'Benign.php')));
    }

    public function test_php_in_storage_and_double_extension_are_critical(): void
    {
        file_put_contents($this->dir.'/storage/app/up.php', '<?php echo 1;');
        file_put_contents($this->dir.'/storage/app/pic.php.jpg', 'x');
        $r = $this->scanner()->run(30);
        $crit = collect($r['findings'])->where('severity', 'critical')->pluck('path')->all();
        $this->assertContains('storage/app/up.php', $crit);
        $this->assertContains('storage/app/pic.php.jpg', $crit);
        $this->assertSame('compromised', $r['status']);
    }

    public function test_config_findings(): void
    {
        $r = $this->scanner(['app_debug' => true, 'app_env' => 'production'])->run(30);
        $this->assertTrue(collect($r['findings'])->contains(fn ($f) => $f['type'] === 'config' && $f['severity'] === 'critical'));
        $this->assertNotSame('ok', $r['status']);
    }

    public function test_ignore_hides_a_finding(): void
    {
        file_put_contents($this->dir.'/app/Shell.php', "<?php\neval(base64_decode(\$_POST['x']));\n");
        $mine = collect($this->scanner()->run(30)['findings'])->where('path', 'app/Shell.php');
        $this->assertGreaterThan(0, $mine->count());
        foreach ($mine as $f) {
            SecurityStore::ignore($f['id'], ['path' => $f['path'], 'rule' => $f['rule'], 'severity' => $f['severity']]);
        }
        $r = $this->scanner()->run(30);
        $this->assertSame([], array_filter($this->rules($r), fn ($x) => str_contains($x, 'Shell.php')));
        $this->assertSame($mine->count(), $r['ignored']);
    }

    public function test_resumed_scan_equals_single_pass(): void
    {
        for ($i = 0; $i < 6; $i++) {
            file_put_contents($this->dir."/app/F$i.php", "<?php\nclass F$i {}\n");
        }
        file_put_contents($this->dir.'/app/Shell.php', "<?php\neval(base64_decode(\$_POST['x']));\n");
        $one = $this->rules($this->scanner()->run(30));
        $s = $this->scanner();
        $r = $s->step(0, true);
        $steps = 1;
        while (! $r['done'] && $steps < 100) {
            $r = $s->step(0);
            $steps++;
        }
        $this->assertGreaterThan(2, $steps);
        $this->assertSame($one, $this->rules($r['result']));
    }

    public function test_tampered_baseline_is_detected(): void
    {
        $this->baselineNow();
        $p = 'security/baseline.json';
        $d = json_decode(Storage::disk('local')->get($p), true);
        $d['files']['app/Ok.php'] = str_repeat('0', 64);
        Storage::disk('local')->put($p, json_encode($d));
        $this->assertSame('tampered', SecurityStore::baseline()['state']);
        $this->assertContains('baseline_tampered@storage/app/private/security/baseline.json', $this->rules($this->scanner()->run(30)));
    }

    public function test_alert_fires_once_per_changed_set_and_rearms(): void
    {
        file_put_contents($this->dir.'/app/Shell.php', "<?php\neval(base64_decode(\$_POST['x']));\n");
        $bad = $this->scanner()->run(30);
        SecurityAlerts::handle($bad, 'test');
        $hash = AppSetting::get('security_alert_hash');
        $this->assertNotEmpty($hash);
        $this->assertGreaterThan(0, (int) AppSetting::get('security_alerts'));

        SecurityAlerts::handle($this->scanner()->run(30), 'test');
        $this->assertSame($hash, AppSetting::get('security_alert_hash'), 'same set: no new alert');

        unlink($this->dir.'/app/Shell.php');
        SecurityAlerts::handle($this->scanner()->run(30), 'test');
        $this->assertSame(0, (int) AppSetting::get('security_alerts'));
        $this->assertEmpty(AppSetting::get('security_alert_hash'));
    }

    public function test_world_writable_code_file_is_flagged(): void
    {
        chmod($this->dir.'/app/Ok.php', 0666);
        $r = $this->scanner(['is_windows' => false])->run(30);
        $this->assertContains('perms_writable@app/Ok.php', $this->rules($r));
    }

    public function test_endpoints_refuse_guests(): void
    {
        $this->postJson('/settings/system-monitor/security/baseline')->assertStatus(401);
        $this->postJson('/settings/system-monitor/security/scan')->assertStatus(401);
    }
}
