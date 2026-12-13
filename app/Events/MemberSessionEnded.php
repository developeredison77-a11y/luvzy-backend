<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Tells every open client of one member (website tabs, mobile app) to sign out right now, because an admin
 * suspended the account or removed its verification. Sent immediately (no queue worker needed). The clients show
 * `message` and treat the event like a 401 with the same `code`.
 */
final class MemberSessionEnded implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;

    public const CODE_ACCOUNT_INACTIVE = 'account_inactive';

    public const CODE_VERIFICATION_REMOVED = 'verification_removed';

    public function __construct(
        public readonly int $userId,
        public readonly string $code,
        public readonly string $message,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('App.Models.User.'.$this->userId)];
    }

    public function broadcastAs(): string
    {
        return 'member.session.ended';
    }

    public function broadcastWith(): array
    {
        return ['code' => $this->code, 'message' => $this->message];
    }
}
