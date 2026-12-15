<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** System Monitor heartbeat (super admins only): live CPU / memory plus a nudge to reload the other tabs. */
class MonitorTick implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /** @param array<string, mixed> $live  SystemMonitor::live() */
    public function __construct(public array $live = []) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('system-monitor')];
    }

    public function broadcastAs(): string
    {
        return 'MonitorTick';
    }

    public function broadcastWith(): array
    {
        return ['live' => $this->live];
    }
}
