<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * Says that something changed and nothing else: no id, text or name. Open
 * pages answer by loading again, which authorizes every person as usual.
 */
class PortalChanged implements ShouldBroadcastNow
{
    /** @param list<string> $channels */
    public function __construct(public readonly array $channels) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return array_map(fn (string $channel) => new PrivateChannel($channel), $this->channels);
    }

    public function broadcastAs(): string
    {
        return 'changed';
    }

    public function broadcastWith(): array
    {
        return [];
    }
}
