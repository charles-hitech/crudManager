<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** Some table rows changed (sync, cron, Data Studio edit). Super admins reload their row counts; no payload. */
class TablesChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function broadcastOn(): array
    {
        return [new PrivateChannel('system-monitor')];
    }

    public function broadcastAs(): string
    {
        return 'TablesChanged';
    }
}
