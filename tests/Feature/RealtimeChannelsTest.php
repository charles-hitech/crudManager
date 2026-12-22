<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Realtime;
use Closure;
use Illuminate\Support\Facades\Broadcast;
use Mockery;
use Modules\Company\Services\CurrentCompany;
use Modules\Settings\Models\AppSetting;
use RuntimeException;
use Tests\TestCase;

/**
 * Reverb channel authorization: a company channel is only for users allowed in that company;
 * the System Monitor channel is only for system super admins.
 */
class RealtimeChannelsTest extends TestCase
{
    private function channel(string $pattern): Closure
    {
        require_once base_path('routes/channels.php');

        return Broadcast::driver()->getChannels()[$pattern] ?? throw new RuntimeException("Channel {$pattern} is not registered");
    }

    public function test_company_channel_only_for_users_allowed_in_that_company(): void
    {
        $mock = Mockery::mock(CurrentCompany::class);
        $mock->shouldReceive('canUse')->with(1, Mockery::any())->andReturn(true);
        $mock->shouldReceive('canUse')->with(2, Mockery::any())->andReturn(false);
        $this->app->instance(CurrentCompany::class, $mock);

        $cb = $this->channel('company.{companyId}');
        $user = new User;

        $this->assertTrue($cb($user, '1'));
        $this->assertFalse($cb($user, '2'));
    }

    public function test_system_monitor_channel_only_for_super_admins(): void
    {
        $cb = $this->channel('system-monitor');

        $this->assertTrue($cb(new class
        {
            public function isSuperAdmin()
            {
                return true;
            }
        }));
        $this->assertFalse($cb(new class
        {
            public function isSuperAdmin()
            {
                return false;
            }
        }));
    }

    public function test_realtime_does_nothing_and_never_throws_when_not_configured(): void
    {
        config(['broadcasting.default' => 'log']);

        $this->assertFalse(AppSetting::realtimeAvailable());
        Realtime::sync('product');
        Realtime::cron('job', 'ok');
        $this->assertTrue(true);
    }
}
