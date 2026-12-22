<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class MemberPageUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    public bool $afterCommit = true;

    /** @param list<string> $resources */
    public function __construct(
        public readonly int $userId,
        public readonly array $resources,
        public readonly ?string $audienceRole = null,
        public readonly bool $immediate = false,
    ) {}

    /** Admin settings changes are sent in the request itself: a queued broadcast could lag behind the saved change. */
    public function shouldBroadcastNow(): bool
    {
        return $this->immediate;
    }

    public function broadcastOn(): array
    {
        $channels = $this->userId > 0 ? [new PrivateChannel('App.Models.User.'.$this->userId)] : [];
        if (in_array($this->audienceRole, ['boy', 'girl'], true)) {
            $channels[] = new PrivateChannel('App.Members.'.$this->audienceRole);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'member.page.updated';
    }

    public function broadcastWith(): array
    {
        return ['resources' => $this->resources];
    }
}
