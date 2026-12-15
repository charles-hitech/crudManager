<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\LoginDevices;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Services\ActivityLogger;
use Tests\TestCase;

/** New device / network sign-in alerts. Uses a made-up user id and removes its rows afterwards. */
class LoginDevicesTest extends TestCase
{
    private const UID = 990001;

    protected function setUp(): void
    {
        parent::setUp();
        if (! Schema::hasTable('user_login_events')) {
            $this->markTestSkipped('Run the migrations first.');
        }
        $this->mock(ActivityLogger::class)->shouldIgnoreMissing();
        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();
        parent::tearDown();
    }

    private function clean(): void
    {
        DB::table('user_login_events')->where('user_id', self::UID)->delete();
        DB::table('app_notifications')->where('user_id', self::UID)->delete();
        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', self::UID)->delete();
        }
    }

    private function user(): User
    {
        $u = new class extends User
        {
            public function saveQuietly(array $options = []): bool
            {
                return true;
            }
        };
        $u->forceFill(['id' => self::UID, 'username' => 'devtest', 'name' => 'Dev Test', 'email' => '']);

        return $u;
    }

    private function req(string $ip, ?string $device = null, string $ua = 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0 Safari/537.36'): Request
    {
        $r = Request::create('/login', 'POST', [], $device ? [LoginDevices::COOKIE => $device] : [], [], ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $ua]);
        $r->setLaravelSession(app('session')->driver('array'));

        return $r;
    }

    private function evStatus(int $id): string
    {
        return (string) DB::table('user_login_events')->where('id', $id)->value('status');
    }

    private function bells(): int
    {
        return DB::table('app_notifications')->where('user_id', self::UID)->where('event', 'new_login')->count();
    }

    public function test_first_sign_in_is_silent_and_same_device_and_network_stay_silent(): void
    {
        $dev = str_repeat('a', 40);
        $first = LoginDevices::record($this->req('10.1.2.3', $dev), $this->user());
        $this->assertSame('ok', $this->evStatus($first));
        $again = LoginDevices::record($this->req('10.1.2.77', $dev), $this->user()); // same /24
        $this->assertSame('ok', $this->evStatus($again));
        $this->assertSame(0, $this->bells());
    }

    public function test_new_network_alerts(): void
    {
        $dev = str_repeat('a', 40);
        LoginDevices::record($this->req('10.1.2.3', $dev), $this->user());
        $id = LoginDevices::record($this->req('203.0.113.9', $dev), $this->user());
        $this->assertSame('pending', $this->evStatus($id));
        $this->assertTrue((bool) DB::table('user_login_events')->where('id', $id)->value('is_new_ip'));
        $this->assertSame(1, $this->bells());
    }

    public function test_new_device_alerts(): void
    {
        LoginDevices::record($this->req('10.1.2.3', str_repeat('a', 40)), $this->user());
        $id = LoginDevices::record($this->req('10.1.2.4', str_repeat('b', 40)), $this->user());
        $this->assertSame('pending', $this->evStatus($id));
        $this->assertTrue((bool) DB::table('user_login_events')->where('id', $id)->value('is_new_device'));
        $this->assertSame(1, $this->bells());
    }

    public function test_banner_goes_to_other_devices_and_only_they_can_answer(): void
    {
        $old = str_repeat('a', 40);
        $new = str_repeat('b', 40);
        LoginDevices::record($this->req('10.1.2.3', $old), $this->user());
        $id = LoginDevices::record($this->req('203.0.113.9', $new), $this->user());

        $this->assertNull(LoginDevices::pendingFor($this->req('203.0.113.9', $new), $this->user()));
        $this->assertSame($id, LoginDevices::pendingFor($this->req('10.1.2.3', $old), $this->user())['id']);
        $this->assertFalse(LoginDevices::confirm($this->req('203.0.113.9', $new), $this->user(), $id), 'a new device cannot vouch for itself');
        $this->assertFalse(LoginDevices::deny($this->req('203.0.113.9', $new), $this->user(), $id));
        $this->assertTrue(LoginDevices::confirm($this->req('10.1.2.3', $old), $this->user(), $id));
        $this->assertSame('confirmed', $this->evStatus($id));
        $this->assertNull(LoginDevices::pendingFor($this->req('10.1.2.3', $old), $this->user()));
    }

    public function test_deny_ends_other_sessions_but_keeps_the_current_one(): void
    {
        if (! Schema::hasTable('sessions')) {
            $this->markTestSkipped('No sessions table.');
        }
        config(['session.driver' => 'database']);
        $old = str_repeat('a', 40);
        LoginDevices::record($this->req('10.1.2.3', $old), $this->user());
        $id = LoginDevices::record($this->req('203.0.113.9', str_repeat('b', 40)), $this->user());

        $request = $this->req('10.1.2.3', $old);
        $keep = $request->session()->getId();
        foreach ([$keep, 'other-session-1', 'other-session-2'] as $sid) {
            DB::table('sessions')->updateOrInsert(['id' => $sid], ['user_id' => self::UID, 'ip_address' => '1.1.1.1', 'user_agent' => 'x', 'payload' => '', 'last_activity' => time()]);
        }

        $this->assertTrue(LoginDevices::deny($request, $this->user(), $id));
        $this->assertSame('denied', $this->evStatus($id));
        $this->assertSame([$keep], DB::table('sessions')->where('user_id', self::UID)->pluck('id')->all());
        DB::table('sessions')->where('id', $keep)->delete();
    }

    public function test_old_events_are_pruned(): void
    {
        DB::table('user_login_events')->insert(['user_id' => self::UID, 'device_hash' => 'x', 'ip' => '1.1.1.1', 'ip_net' => '1.1.1.0/24', 'status' => 'ok', 'created_at' => now()->subDays(100)]);
        LoginDevices::record($this->req('10.1.2.3', str_repeat('a', 40)), $this->user());
        $this->assertSame(1, DB::table('user_login_events')->where('user_id', self::UID)->count());
    }

    public function test_labels_and_networks(): void
    {
        $this->assertSame('Chrome on Windows', LoginDevices::label('Mozilla/5.0 (Windows NT 10.0) AppleWebKit Chrome/120 Safari/537'));
        $this->assertSame('Edge on Windows', LoginDevices::label('Mozilla/5.0 (Windows NT 10.0) Chrome/120 Safari/537 Edg/120'));
        $this->assertSame('Firefox on Linux', LoginDevices::label('Mozilla/5.0 (X11; Linux x86_64; rv:120.0) Gecko/20100101 Firefox/120.0'));
        $this->assertSame('Safari on macOS', LoginDevices::label('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit Version/17 Safari/605'));
        $this->assertSame('Safari on iOS', LoginDevices::label('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit Version/17 Mobile Safari/604'));
        $this->assertSame('Chrome on Android', LoginDevices::label('Mozilla/5.0 (Linux; Android 14) AppleWebKit Chrome/120 Mobile Safari/537'));
        $this->assertSame('10.1.2.0/24', LoginDevices::net('10.1.2.200'));
        $this->assertSame(LoginDevices::net('2001:db8:1:2::1'), LoginDevices::net('2001:db8:1:ffff::9'));
        $this->assertNull(LoginDevices::net('not-an-ip'));
    }
}
