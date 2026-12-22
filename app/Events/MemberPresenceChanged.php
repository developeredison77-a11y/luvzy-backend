<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A member's manual presence (`users.presence_status`) actually changed. Dispatched once per change, after the
 * transaction commits, by the presence recorder. Server-side only (not broadcast).
 *
 * [source] says who changed it: the member herself, an admin, the missed-call guard, or the end of her last session, or the loss of her last phone that can ring.
 */
final class MemberPresenceChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public const SOURCE_MEMBER = 'member';

    public const SOURCE_ADMIN = 'admin';

    public const SOURCE_MISSED_CALLS = 'missed_calls';

    public const SOURCE_SESSION_ENDED = 'session_ended';

    public const SOURCE_NO_RING_DEVICE = 'no_ring_device';

    public function __construct(
        public readonly int $userId,
        public readonly ?string $from,
        public readonly string $to,
        public readonly string $source,
    ) {}
}
