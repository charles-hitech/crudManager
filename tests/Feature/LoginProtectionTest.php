<?php

namespace Tests\Feature;

use App\Support\LoginBlocklist;
use App\Support\LoginProtection;
use App\Support\LoginSecurityLog;
use App\Support\LoginThrottle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Core\Services\ActivityLogger;
use Modules\MenuManagement\Services\MenuAccessService;
use Tests\TestCase;

/**
 * Login protection: lock after N wrong sign-ins (default 5), block the IP for good after M (default 10), 403 on every page
 * until unblocked; private IPs and trusted IPs are never blocked. Uses documentation IPs (203.0.113.x) and removes its rows.
 */
class LoginProtectionTest extends TestCase
{
    private const WRONG = ['login' => 'nobody-with-this-name', 'password' => 'wrong-password'];

    private const PUBLIC_IP = '203.0.113.77';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->mock(ActivityLogger::class)->shouldIgnoreMissing();
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->cleanup();
        parent::tearDown();
    }

    private function cleanup(): void
    {
        foreach (['blocked_ips', 'trusted_ips', 'login_security_events'] as $t) {
            DB::table($t)->where('ip', 'like', '203.0.113.%')->delete();
        }
    }

    private function wrong(string $ip, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/login', self::WRONG);
        }
    }

    public function test_defaults_and_block_number_is_always_above_the_lock_number(): void
    {
        $this->assertSame(5, LoginProtection::lockAfter());
        $this->assertGreaterThan(LoginProtection::lockAfter(), LoginProtection::blockAfter());
    }

    public function test_private_and_local_addresses_are_recognised(): void
    {
        foreach (['127.0.0.1', '10.1.2.3', '192.168.0.9', '172.16.5.5', '::1'] as $ip) {
            $this->assertTrue(LoginProtection::isPrivate($ip), $ip);
        }
        $this->assertFalse(LoginProtection::isPrivate('8.8.8.8'));
    }

    public function test_one_wrong_attempt_is_only_recorded(): void
    {
        $this->wrong(self::PUBLIC_IP, 1);

        $this->assertSame(0, LoginThrottle::remaining(self::PUBLIC_IP));
        $this->assertFalse(LoginBlocklist::isBlocked(self::PUBLIC_IP));
        $this->assertSame(1, DB::table('login_security_events')->where('ip', self::PUBLIC_IP)->where('kind', 'failed')->count());
        $this->assertSame(0, DB::table('login_security_events')->where('ip', self::PUBLIC_IP)->where('kind', 'locked')->count());
    }

    public function test_fifth_attempt_locks_and_the_tenth_blocks_the_ip_for_good(): void
    {
        $this->wrong(self::PUBLIC_IP, 5);
        $this->assertSame(60, LoginThrottle::remaining(self::PUBLIC_IP));
        $this->assertSame(1, DB::table('login_security_events')->where('ip', self::PUBLIC_IP)->where('kind', 'locked')->count());
        $this->assertFalse(LoginBlocklist::isBlocked(self::PUBLIC_IP));

        Carbon::setTestNow(now()->addSeconds(61)); // lock over: five fresh tries
        $this->wrong(self::PUBLIC_IP, 4);
        $this->assertFalse(LoginBlocklist::isBlocked(self::PUBLIC_IP));

        // The 10th wrong attempt blocks the IP and that very response is already the 403.
        $this->withServerVariables(['REMOTE_ADDR' => self::PUBLIC_IP])->post('/login', self::WRONG)->assertForbidden();
        $this->assertTrue(LoginBlocklist::isBlocked(self::PUBLIC_IP));
        $this->assertSame(1, DB::table('login_security_events')->where('ip', self::PUBLIC_IP)->where('kind', 'blocked')->count());

        // Every page is 403 for it, other IPs are untouched.
        $this->withServerVariables(['REMOTE_ADDR' => self::PUBLIC_IP])->get('/login')->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => self::PUBLIC_IP])->get('/')->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.78'])->get('/login')->assertOk();
    }

    public function test_unblocking_restores_access_with_a_fresh_count(): void
    {
        LoginBlocklist::block(self::PUBLIC_IP, 'test', 10);
        $this->withServerVariables(['REMOTE_ADDR' => self::PUBLIC_IP])->get('/login')->assertForbidden();

        $this->assertTrue(LoginBlocklist::unblock(self::PUBLIC_IP, 'tester'));

        $this->withServerVariables(['REMOTE_ADDR' => self::PUBLIC_IP])->get('/login')->assertOk();
        $this->assertSame(0, LoginThrottle::consecutive(self::PUBLIC_IP));
        $this->assertSame(1, DB::table('login_security_events')->where('ip', self::PUBLIC_IP)->where('kind', 'unblocked')->count());
    }

    public function test_a_local_address_is_locked_but_never_blocked(): void
    {
        for ($round = 0; $round < 3; $round++) { // 15 consecutive wrong attempts from 127.0.0.1
            $this->wrong('127.0.0.1', 5);
            $this->assertSame(60, LoginThrottle::remaining('127.0.0.1'));
            Carbon::setTestNow(now()->addSeconds(61));
        }

        $this->assertFalse(LoginBlocklist::isBlocked('127.0.0.1'));
        $this->get('/login')->assertOk();
    }

    public function test_a_trusted_ip_is_never_locked_or_blocked(): void
    {
        LoginBlocklist::trust(self::PUBLIC_IP, 'office', 'tester');

        $this->wrong(self::PUBLIC_IP, 12);

        $this->assertSame(0, LoginThrottle::remaining(self::PUBLIC_IP));
        $this->assertFalse(LoginBlocklist::isBlocked(self::PUBLIC_IP));
    }

    public function test_a_successful_style_reset_clears_the_consecutive_count(): void
    {
        $this->wrong(self::PUBLIC_IP, 3);
        $this->assertSame(3, LoginThrottle::consecutive(self::PUBLIC_IP));

        LoginThrottle::clear(self::PUBLIC_IP);

        $this->assertSame(0, LoginThrottle::consecutive(self::PUBLIC_IP));
    }

    public function test_the_login_security_menu_and_page_are_super_admin_only(): void
    {
        $this->assertTrue(MenuAccessService::isSuperOnly('login-security'));
        $this->get('/settings/login-security')->assertRedirect('/login');
        $this->post('/settings/login-security/unblock', ['ip' => self::PUBLIC_IP])->assertRedirect('/login');
    }

    public function test_history_rows_are_pruned_after_ninety_days(): void
    {
        LoginSecurityLog::record('failed', self::PUBLIC_IP, ['step' => 'password', 'ua' => 'Mozilla/5.0 (Linux; Android 13) Chrome/120 Mobile Safari/537']);
        DB::table('login_security_events')->where('ip', self::PUBLIC_IP)->update(['created_at' => now()->subDays(91)]);
        LoginSecurityLog::record('failed', self::PUBLIC_IP, ['step' => 'password']);

        LoginSecurityLog::prune();

        $this->assertSame(1, DB::table('login_security_events')->where('ip', self::PUBLIC_IP)->count());
        $this->assertSame(['browser' => 'Chrome', 'os' => 'Android', 'device' => 'mobile'], LoginSecurityLog::parseAgent('Mozilla/5.0 (Linux; Android 13) Chrome/120 Mobile Safari/537'));
    }
}
