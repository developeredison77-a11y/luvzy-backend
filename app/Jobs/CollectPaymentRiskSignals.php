<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\CoinPurchase;
use App\Models\Referral;
use App\Services\Referrals\PaymentRiskSignalCollector;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Fetches the payer data of one purchase (hashed on arrival), then re-evaluates the referrals it can change: the buyer's
 * own referral and, when he is a referrer, his newest friends.
 */
final class CollectPaymentRiskSignals implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $purchaseId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(PaymentRiskSignalCollector $collector): void
    {
        $purchase = CoinPurchase::query()->find($this->purchaseId);
        if ($purchase === null || $purchase->user_id === null) {
            return;
        }
        $collector->collect($purchase);

        $ids = Referral::query()->where('referred_user_id', $purchase->user_id)->pluck('id')
            ->merge(Referral::query()->where('referrer_user_id', $purchase->user_id)->orderByDesc('id')->limit(50)->pluck('id'))
            ->unique();
        foreach ($ids as $id) {
            EvaluateReferral::dispatch((int) $id, 'signals');
        }
    }
}
