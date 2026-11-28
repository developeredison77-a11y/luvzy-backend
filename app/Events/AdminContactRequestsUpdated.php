<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** Tells open admin Contact Requests pages to refresh (a member wrote, or read a reply). Carries only the request id. */
final class AdminContactRequestsUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;
    use InteractsWithSockets;

    public const CHANNEL = 'Admin.ContactRequests';

    public bool $afterCommit = true;

    public function __construct(public readonly int $requestId) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel(self::CHANNEL)];
    }

    public function broadcastAs(): string
    {
        return 'contact-requests.updated';
    }

    public function broadcastWith(): array
    {
        return ['request_id' => $this->requestId];
    }
}
