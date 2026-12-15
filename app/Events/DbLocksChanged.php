<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** A Migrations & schema lock (Database manager / Migrations / Database tools) opened or closed. Super admins only; timestamps, no secrets. */
class DbLocksChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /** @param array<string, array{enabled:bool,unlocked:bool,until:?string,minutes:int}> $locks  UiMigrator::locks() */
    public function __construct(public array $locks = []) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('system-monitor')];
    }

    public function broadcastAs(): string
    {
        return 'DbLocksChanged';
    }

    public function broadcastWith(): array
    {
        return ['locks' => $this->locks];
    }
}
