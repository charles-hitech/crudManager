<?php

namespace Tests\Feature;

use App\Models\LoginIpStrike;
use App\Support\LoginBlocklist;
use App\Support\LoginPolicy;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Modules\Settings\Models\AppSetting;
use Tests\TestCase;

class LoginAutoUnblockTest extends TestCase
{
    use DatabaseTransactions;

    public function test_policy_default_is_never_and_is_clamped(): void
    {
        AppSetting::setMany([LoginPolicy::UNBLOCK_KEY => '']);
        $this->assertSame(0, LoginPolicy::unblockAfterHours());
        AppSetting::setMany([LoginPolicy::UNBLOCK_KEY => '5000']);
        $this->assertSame(LoginPolicy::UNBLOCK_MAX, LoginPolicy::unblockAfterHours());
        AppSetting::setMany([LoginPolicy::UNBLOCK_KEY => '6']);
        $this->assertSame(6, LoginPolicy::all()['unblock_after']);
    }

    public function test_an_old_block_is_released_by_itself_only_when_the_setting_is_on(): void
    {
        $ip = '203.0.113.99';
        LoginIpStrike::query()->where('ip', $ip)->delete();
        $row = LoginIpStrike::create(['ip' => $ip, 'strikes' => 10]);
        $row->forceFill(['blocked_at' => now()->subHours(3), 'blocked_by' => 'system', 'reason' => 'test'])->save();
        Cache::forget('loginblock.'.sha1($ip));
        Cache::forget('loginblock.sweep');

        AppSetting::setMany([LoginPolicy::UNBLOCK_KEY => '0']);
        $this->assertTrue(LoginBlocklist::isBlocked($ip), 'never = stays blocked');

        AppSetting::setMany([LoginPolicy::UNBLOCK_KEY => '2']);
        Cache::forget('loginblock.'.sha1($ip));
        Cache::forget('loginblock.sweep');
        $this->assertFalse(LoginBlocklist::isBlocked($ip), 'blocked 3 h ago, limit 2 h = released');
        $this->assertSame(0, LoginIpStrike::where('ip', $ip)->count());
    }

    public function test_a_young_block_gets_an_expiry_time_and_stays(): void
    {
        $ip = '203.0.113.98';
        LoginIpStrike::query()->where('ip', $ip)->delete();
        $row = LoginIpStrike::create(['ip' => $ip, 'strikes' => 10]);
        $row->forceFill(['blocked_at' => now()->subMinutes(10), 'blocked_by' => 'system', 'reason' => 'test'])->save();
        AppSetting::setMany([LoginPolicy::UNBLOCK_KEY => '2']);

        $mine = collect(LoginBlocklist::blocked())->firstWhere('ip', $ip);
        $this->assertNotNull($mine);
        $this->assertNotNull($mine['expires_at']);
    }

    public function test_saving_the_protection_numbers_needs_the_master_password(): void
    {
        $route = collect(Route::getRoutes()->getRoutes())->first(
            fn ($r) => $r->uri() === 'settings/login-security/policy' && in_array('POST', $r->methods(), true)
        );
        $this->assertNotNull($route);
        $this->assertContains('master.pin', $route->gatherMiddleware());
    }
}
