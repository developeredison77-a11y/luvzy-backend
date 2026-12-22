<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Jobs\CollectPaymentRiskSignals;
use App\Jobs\EvaluateReferral;
use App\Models\Referral;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Called after money code changed a purchase (settled, refunded, disputed). It only queues work: the reward engine runs
 * later in its own transaction. Never throws into the caller, whatever fails here.
 */
final class ReferralHooks
{
    public function purchaseChanged(?int $buyerId, int $purchaseId, string $trigger): void
    {
        try {
            if ($buyerId === null || $buyerId < 1) {
                return;
            }
            $referralId = Referral::query()->where('referred_user_id', $buyerId)->value('id');
            if ($referralId !== null) {
                $this->afterCommit(static fn () => EvaluateReferral::dispatch((int) $referralId, $trigger)->afterCommit());
            }
            if ($trigger === 'settled' && ($referralId !== null || Referral::query()->where('referrer_user_id', $buyerId)->exists())) {
                $this->afterCommit(static fn () => CollectPaymentRiskSignals::dispatch($purchaseId)->afterCommit());
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function afterCommit(callable $dispatch): void
    {
        DB::afterCommit(static function () use ($dispatch): void {
            try {
                $dispatch();
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
