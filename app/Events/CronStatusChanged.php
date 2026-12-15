<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** A cron job of one company started or finished: Workflow, Settings > Cron and the header error bell refresh. */
class CronStatusChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $companyId, public string $job = '', public string $state = '') {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('company.'.$this->companyId)];
    }

    public function broadcastAs(): string
    {
        return 'CronStatusChanged';
    }

    public function broadcastWith(): array
    {
        return ['job' => $this->job, 'state' => $this->state];
    }
}
