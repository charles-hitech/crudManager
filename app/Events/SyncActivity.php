<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Something was written to sync_log / sync_state for one company: dashboard counts should refresh.
 * Carries no data on purpose; the page re-reads its own props (company + mode scoping stays server-side).
 * Broadcast "now" because cron/CLI processes have no queue worker guarantee.
 */
class SyncActivity implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $companyId, public string $entity = '') {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('company.'.$this->companyId)];
    }

    public function broadcastAs(): string
    {
        return 'SyncActivity';
    }

    public function broadcastWith(): array
    {
        return ['entity' => $this->entity];
    }
}
