<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Presence patch for a chunk of recipients. One event covers many private channels; each recipient is subscribed to
 * only their own `App.Models.User.{id}`, so nobody receives it unless they were chosen (blocked pairs are never chosen).
 * It uses the `member.page.updated` name with no resources, so apps and the website that only read resources ignore it.
 */
final class MemberPresencePatched implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;

    /**
     * @param  list<int>  $recipientIds
     * @param  list<array{id: int, online: bool}>  $members
     */
    public function __construct(
        public readonly array $recipientIds,
        public readonly array $members,
    ) {}

    public function broadcastOn(): array
    {
        return array_map(fn (int $id): PrivateChannel => new PrivateChannel('App.Models.User.'.$id), $this->recipientIds);
    }

    public function broadcastAs(): string
    {
        return 'member.page.updated';
    }

    public function broadcastWith(): array
    {
        return ['resources' => [], 'members' => $this->members];
    }
}
