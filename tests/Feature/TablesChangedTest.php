<?php

namespace Tests\Feature;

use App\Events\TablesChanged;
use App\Support\Realtime;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class TablesChangedTest extends TestCase
{
    public function test_event_goes_to_the_super_admin_channel(): void
    {
        $e = new TablesChanged;
        $this->assertSame('TablesChanged', $e->broadcastAs());
        $this->assertInstanceOf(PrivateChannel::class, $e->broadcastOn()[0]);
        $this->assertSame('private-system-monitor', $e->broadcastOn()[0]->name);
    }

    public function test_tables_is_a_silent_noop_when_the_socket_is_not_available(): void
    {
        config(['broadcasting.default' => 'null']);
        Event::fake([TablesChanged::class]);
        Realtime::tables();
        Event::assertNotDispatched(TablesChanged::class);
    }
}
