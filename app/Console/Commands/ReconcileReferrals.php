<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CoinPurchase;
use App\Models\Referral;
use App\Models\ReferralEarningHold;
use App\Models\ReferralReward;
use App\Models\WalletLedgerEntry;
use App\Services\Referrals\ReferralEarningsHoldService;
use App\Services\Referrals\ReferralRewardService;
use App\Support\PaymentSecurityLog;
use Illuminate\Console\Command;
use Throwable;

final class ReconcileReferrals extends Command
{
    protected $signature = 'referrals:reconcile {--referral= : Only this referral id}';

    protected $description = 'Re-evaluate referrals whose queued evaluation may have been lost, then check referral rewards against the wallet ledger (the check changes nothing)';

    public function handle(ReferralRewardService $rewards, ReferralEarningsHoldService $holds): int
    {
        $only = $this->option('referral');
        $evaluated = 0;
        foreach ($this->candidates($only !== null ? (int) $only : null) as $referralId) {
            try {
                $rewards->evaluate($referralId, 'sweep');
                $evaluated++;
            } catch (Throwable $exception) {
                report($exception);
                $this->components->warn("Referral {$referralId} could not be evaluated.");
            }
        }
        $this->components->info("Evaluated {$evaluated} referral(s).");

        // Reversed rewards with an open case: backfill the host earnings holds (idempotent; also covers older cases).
        $backfilled = 0;
        $reversed = ReferralReward::query()->where('status', ReferralReward::REVERSED)->where('case_status', ReferralReward::CASE_OPEN)
            ->when($only !== null, fn ($query) => $query->where('referral_id', (int) $only))->orderBy('id')->pluck('referral_id');
        foreach ($reversed as $referralId) {
            try {
                $backfilled += $holds->backfillReversal((int) $referralId);
            } catch (Throwable $exception) {
                report($exception);
                $this->components->warn("Referral {$referralId} earnings holds could not be backfilled.");
            }
        }
        $this->components->info("Added {$backfilled} referral earnings hold(s).");

        $mismatches = $this->ledgerMismatches($only !== null ? (int) $only : null);
        foreach ($mismatches as $check => $ids) {
            $this->components->error(sprintf('%s: %d (reward ids %s)', $check, count($ids), implode(',', array_slice($ids, 0, 20))));
            PaymentSecurityLog::warning('Referral reward ledger discrepancy found.', ['check' => $check, 'count' => count($ids)]);
        }

        return $mismatches === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @return \Generator<int, int> */
    private function candidates(?int $only): \Generator
    {
        if ($only !== null) {
            yield from Referral::query()->whereKey($only)->pluck('id')->map(static fn ($id): int => (int) $id);

            return;
        }

        // Pending referrals whose friend has a credited Razorpay or Google Play (INR) purchase, and referrals with a live reward.
        $pending = Referral::query()->where('status', Referral::PENDING)
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('coin_purchases')
                ->whereColumn('coin_purchases.user_id', 'referrals.referred_user_id')
                ->where(fn ($provider) => $provider
                    ->where('coin_purchases.provider', 'razorpay')
                    ->orWhere(fn ($play) => $play->where('coin_purchases.provider', CoinPurchase::PROVIDER_GOOGLE_PLAY)->where('coin_purchases.currency', 'INR')))
                ->whereIn('coin_purchases.status', CoinPurchase::CREDITED_STATUSES));
        $live = Referral::query()->whereExists(fn ($query) => $query->selectRaw('1')->from('referral_rewards')
            ->whereColumn('referral_rewards.referral_id', 'referrals.id')
            ->whereIn('referral_rewards.status', [ReferralReward::CREDITED, ReferralReward::PENDING_REVIEW]));

        foreach ([$pending, $live] as $query) {
            foreach ($query->orderBy('id')->select('id')->lazyById(200) as $referral) {
                yield (int) $referral->id;
            }
        }
    }

    /** @return array<string, list<int>> check name => reward ids */
    private function ledgerMismatches(?int $only): array
    {
        $found = ['credit_entry_missing' => [], 'reversal_entry_missing' => [], 'orphan_ledger_entry' => [], 'active_hold_on_resolved_case' => []];
        $rewards = ReferralReward::query()->when($only !== null, fn ($query) => $query->where('referral_id', $only));

        foreach ((clone $rewards)->whereIn('status', [ReferralReward::CREDITED, ReferralReward::REVERSED])->orderBy('id')->lazyById(200) as $reward) {
            $credit = WalletLedgerEntry::query()->where('idempotency_key', 'referral-reward:'.$reward->id)->first();
            if ($credit === null || $credit->direction !== 'credit' || (int) $credit->units !== (int) $reward->coins) {
                $found['credit_entry_missing'][] = (int) $reward->id;
            }
            if ($reward->status === ReferralReward::REVERSED && (int) $reward->reversed_units > 0) {
                $debit = WalletLedgerEntry::query()->where('idempotency_key', 'referral-reward:'.$reward->id.':reversal')->first();
                if ($debit === null || $debit->direction !== 'debit' || (int) $debit->units !== (int) $reward->reversed_units) {
                    $found['reversal_entry_missing'][] = (int) $reward->id;
                }
            }
        }

        // Read-only: an active hold on a reward whose case is not open would block a host with nobody left to release it.
        $stuck = ReferralEarningHold::query()->where('status', ReferralEarningHold::ACTIVE)
            ->whereIn('referral_reward_id', (clone $rewards)->where('case_status', '!=', ReferralReward::CASE_OPEN)->select('id'))
            ->distinct()->orderBy('referral_reward_id')->pluck('referral_reward_id');
        foreach ($stuck as $rewardId) {
            $found['active_hold_on_resolved_case'][] = (int) $rewardId;
        }

        if ($only === null) {
            $entries = WalletLedgerEntry::query()->whereIn('reference_type', ['referral_reward', 'referral_reward_reversal'])->orderBy('id');
            foreach ($entries->lazyById(200) as $entry) {
                $reward = ReferralReward::query()->find((int) $entry->reference_id);
                $valid = $reward !== null && ($entry->reference_type === 'referral_reward'
                    ? (int) $reward->credit_ledger_entry_id === (int) $entry->id
                    : (int) $reward->reversal_ledger_entry_id === (int) $entry->id);
                if (! $valid) {
                    $found['orphan_ledger_entry'][] = (int) $entry->reference_id;
                }
            }
        }

        return array_filter($found);
    }
}
