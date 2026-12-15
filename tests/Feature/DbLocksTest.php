<?php

namespace Tests\Feature;

use App\Events\DbLocksChanged;
use App\Support\Realtime;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Modules\Settings\Models\AppSetting;
use Modules\Settings\Services\UiMigrator;
use Tests\TestCase;

/** Unlock / lock rules of the two Migrations & schema locks (Migrations, Database tools), both locked by default. */
class DbLocksTest extends TestCase
{
    private array $before = [];

    protected function setUp(): void
    {
        parent::setUp();
        AppSetting::flushMemo();
        Cache::put('app_settings.all.'.AppSetting::companyId(), []);
        // setMany writes the real app_settings table; remember it so the test leaves it as found
        foreach (['ui_migrate_until', 'db_lock_tools_until'] as $k) {
            $this->before[$k] = AppSetting::get($k);
        }
    }

    protected function tearDown(): void
    {
        AppSetting::setMany($this->before + ['ui_migrate_until' => '', 'db_lock_tools_until' => '']);
        AppSetting::flushMemo();
        Cache::forget('app_settings.all.'.AppSetting::companyId());
        parent::tearDown();
    }

    public function test_each_lock_opens_and_closes_on_its_own(): void
    {
        UiMigrator::lock('migrations');
        UiMigrator::lock('tools');
        $this->assertFalse(UiMigrator::enabled());
        $this->assertFalse(UiMigrator::toolsEnabled());

        UiMigrator::unlock('tools');
        $this->assertTrue(UiMigrator::toolsEnabled());
        $this->assertFalse(UiMigrator::enabled(), 'Migrations stays locked');

        UiMigrator::unlock('migrations');
        $this->assertTrue(UiMigrator::enabled());

        UiMigrator::lock('tools');
        $this->assertFalse(UiMigrator::toolsEnabled());
        $this->assertTrue(UiMigrator::enabled(), 'locking one leaves the other open');
    }

    public function test_the_state_lists_only_the_two_locks(): void
    {
        $this->assertSame(['migrations', 'tools'], array_keys(UiMigrator::state()['locks']));
        $this->assertSame(['migrations', 'tools'], UiMigrator::LOCKS);
    }

    public function test_each_lock_runs_for_its_own_minutes(): void
    {
        AppSetting::setMany(['migrations_auto_off_minutes' => '30', 'db_tools_auto_lock_minutes' => '5']);
        try {
            $this->assertEqualsWithDelta(30 * 60, now()->diffInSeconds(UiMigrator::unlock('migrations'), false), 5);
            $this->assertEqualsWithDelta(5 * 60, now()->diffInSeconds(UiMigrator::unlock('tools'), false), 5);
        } finally {
            AppSetting::setMany(['migrations_auto_off_minutes' => '', 'db_tools_auto_lock_minutes' => '']);
        }
    }

    public function test_an_unknown_lock_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        UiMigrator::unlock('manager');
    }

    public function test_the_event_goes_to_the_super_admin_channel_with_the_locks(): void
    {
        $e = new DbLocksChanged(UiMigrator::locks());
        $this->assertSame('DbLocksChanged', $e->broadcastAs());
        $this->assertInstanceOf(PrivateChannel::class, $e->broadcastOn()[0]);
        $this->assertSame('private-system-monitor', $e->broadcastOn()[0]->name);
        $this->assertSame(['migrations', 'tools'], array_keys($e->broadcastWith()['locks']));
    }

    public function test_realtime_locks_fires_only_when_the_socket_is_available(): void
    {
        Cache::forget('rt.down');
        Event::fake([DbLocksChanged::class]);

        config(['broadcasting.default' => 'null']);
        Realtime::locks();
        Event::assertNotDispatched(DbLocksChanged::class);

        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key']);
        Realtime::locks();
        Event::assertDispatched(DbLocksChanged::class);
    }
}
