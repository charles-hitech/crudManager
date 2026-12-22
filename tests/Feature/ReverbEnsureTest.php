<?php

namespace Tests\Feature;

use App\Support\ReverbSettings;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ReverbEnsureTest extends TestCase
{
    protected function tearDown(): void
    {
        Cache::forget('reverb.settings');
        Cache::forget('reverb.autostart.lock');
        Cache::forget('reverb.autostart.fails');
        parent::tearDown();
    }

    public function test_auto_start_is_on_unless_saved_as_zero(): void
    {
        Cache::forever('reverb.settings', ['reverb_app_key' => 'k']);
        $this->assertTrue(ReverbSettings::autoStart());

        Cache::forever('reverb.settings', ['reverb_app_key' => 'k', 'reverb_auto_start' => '0']);
        $this->assertFalse(ReverbSettings::autoStart());
    }

    public function test_the_command_does_nothing_when_live_updates_are_not_configured(): void
    {
        config(['broadcasting.default' => 'log']);

        $this->artisan('reverb:ensure')->assertExitCode(0);

        $this->assertNull(Cache::get('reverb.autostart.lock'), 'no start attempt was made');
    }

    public function test_the_command_does_nothing_when_auto_start_is_switched_off(): void
    {
        Cache::forever('reverb.settings', ['reverb_app_key' => 'k', 'reverb_app_secret' => '', 'reverb_host' => '127.0.0.1', 'reverb_port' => '1', 'reverb_auto_start' => '0']);
        ReverbSettings::apply();

        $this->artisan('reverb:ensure')->assertExitCode(0);

        $this->assertNull(Cache::get('reverb.autostart.lock'));
    }
}
