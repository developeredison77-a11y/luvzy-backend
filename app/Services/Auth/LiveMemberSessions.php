<?php

declare(strict_types=1);

namespace App\Services\Auth;

/**
 * Per-request memo of the decoded live web-session member ids (see MemberSessionPayload::liveMemberIds). Registered as a
 * scoped binding, so the container drops it after every request and queue job: nothing survives into the next one.
 */
final class LiveMemberSessions
{
    /** @var array<int,list<int>> keyed by the active-since timestamp */
    private array $memo = [];

    /** @return list<int> */
    public function ids(int $activeSince): array
    {
        return $this->memo[$activeSince] ??= MemberSessionPayload::liveMemberIds($activeSince);
    }
}
