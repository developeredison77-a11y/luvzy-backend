<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Events\MemberPresencePatched;
use App\Models\User;
use App\Services\Realtime\PresencePayload;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Sends one member's current presence to the opposite-role members who can see her, in chunks of
 * {@see PresencePayload::CHUNK} private channels. State is read when the job runs, and a job already waiting for the
 * same member absorbs repeated toggles (the lock is released when processing starts).
 */
final class BroadcastMemberPresence implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $uniqueFor = 30;

    public function __construct(public readonly int $userId)
    {
        $this->afterCommit();
    }

    /** Two jobs for the same member never run at once, so an older run cannot send a stale state after a newer one. */
    public function middleware(): array
    {
        return [(new WithoutOverlapping((string) $this->userId))->releaseAfter(5)->expireAfter(60)];
    }

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(): void
    {
        $member = User::query()->with('profile')->find($this->userId);
        $members = $member === null ? [] : PresencePayload::for($member);
        if ($member === null || $members === []) {
            return;
        }

        PresencePayload::recipients($member)->select('users.id')->chunkById(
            PresencePayload::CHUNK,
            function ($chunk) use ($members): void {
                event(new MemberPresencePatched($chunk->pluck('id')->map(fn ($id): int => (int) $id)->all(), $members));
            },
            'users.id',
            'id',
        );
    }
}
