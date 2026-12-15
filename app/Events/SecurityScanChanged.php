<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** The security scan found something new (or everything is clear again). Super admins only; counts, no file names. */
class SecurityScanChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $alerts = 0, public string $status = 'ok') {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('system-monitor')];
    }

    public function broadcastAs(): string
    {
        return 'SecurityScanChanged';
    }

    public function broadcastWith(): array
    {
        return ['alerts' => $this->alerts, 'status' => $this->status];
    }
}
