<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Referrals\ReferralRewardService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Re-evaluates one referral (reward, caps, risk, reversal). Unique per referral until it starts, so a burst of payment
 * events queues one run, while an event arriving mid-run still queues the next one. The evaluation is idempotent.
 */
final class EvaluateReferral implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $uniqueFor = 300;

    public function __construct(public readonly int $referralId, public readonly string $trigger = 'sweep') {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function uniqueId(): string
    {
        return (string) $this->referralId;
    }

    public function handle(ReferralRewardService $rewards): void
    {
        if ($rewards->evaluate($this->referralId, $this->trigger) === ReferralRewardService::DEFERRED && $this->job !== null) {
            // Payment mode not determinable yet: try again later instead of failing.
            $this->release(300);
        }
    }
}
