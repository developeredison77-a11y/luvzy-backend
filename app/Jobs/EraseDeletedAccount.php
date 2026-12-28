<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Account\AccountErasureService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Erases a deleted member's personal data. Safe to run again: finished steps are skipped. */
final class EraseDeletedAccount implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** Shorter than the 30 minutes after which accounts:resume-erasures takes over a stuck run. */
    public int $uniqueFor = 1500;

    public function __construct(public readonly int $userId) {}

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 300, 600];
    }

    public function handle(AccountErasureService $erasure): void
    {
        $erasure->erase($this->userId);
    }
}
