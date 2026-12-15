<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * New bell notification(s) for some users: their open pages reload the bell at once instead of waiting for the next poll.
 * Goes to each user's own private channel (authorised in routes/channels.php). Carries no text, only the signal.
 */
class NotificationAdded implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /** @param list<int> $userIds */
    public function __construct(public array $userIds = []) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return array_map(fn ($id) => new PrivateChannel('App.Models.User.'.(int) $id), $this->userIds);
    }

    public function broadcastAs(): string
    {
        return 'NotificationAdded';
    }

    public function broadcastWith(): array
    {
        return [];
    }
}
