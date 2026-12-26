<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Events\MemberPageUpdated;
use App\Models\AdminUser;
use App\Models\CoinPurchase;
use App\Models\Referral;
use App\Models\ReferralCode;
use App\Models\ReferralEarningHold;
use App\Models\ReferralEvent;
use App\Models\ReferralReward;
use App\Models\ReferralSetting;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * The referral reward engine. One reward per referred member, ever (unique referral_id), created pending_review the moment
 * his eligible payments reach the threshold (owner rule: every reward needs admin approval before any coin is credited),
 * and reversed (up to the referrer's balance, never negative) when an approved reward's payments are later refunded or lost
 * in a dispute. Caps and fraud signals only add reasons the admin sees.
 *
 * Lock order, everywhere: (1) the referrer's referral_codes row, (2) the referrals row, (3) the reward row, (4) the
 * referrer's coin wallet. Totals are read only after the locks, and the ids that choose the code row are read BEFORE the
 * transaction starts, so the REPEATABLE READ snapshot is taken after the locks and never shows stale payments.
 * Purchases, host earnings, withdrawals and existing ledger rows are never modified.
 *
 * Play review hold (owner rule): a reward is Play-qualified when the friend's Razorpay payments alone would not have reached
 * the threshold. Once the referrer already has config('referrals.play_qualified_review_after') Play-qualified rewards (any
 * status, so voided and reversed ones still count), each further one is created pending_review with the reason
 * play_qualified_limit. Only an admin approval credits a reward, once.
 */
final class ReferralRewardService
{
    public const DEFERRED = 'deferred';

    public const PENDING = 'pending';

    public const CREDITED = 'credited';

    public const HELD = 'held';

    public const REVERSED = 'reversed';

    public const CASE_OPENED = 'case_opened';

    public const UNCHANGED = 'unchanged';

    private const MONTH_TIMEZONE = 'Asia/Kolkata';

    public function __construct(
        private readonly MemberWalletService $wallets,
        private readonly ReferralQualification $qualification,
        private readonly ReferralRiskAssessor $risk,
        private readonly PaymentRiskSignalCollector $collector,
        private readonly ReferralEarningsHoldService $holds,
    ) {}

    /**
     * Re-read the referred member's payments and bring the referral, its reward and the referrer's wallet in line.
     * Safe to repeat and to run concurrently. Call it outside any transaction.
     *
     * @param  string  $trigger  What caused the run (settled, refund, dispute, sweep...); informational only.
     * @return string One of the outcome constants of this class.
     */
    public function evaluate(int $referralId, string $trigger): string
    {
        // Inside a caller's transaction the REPEATABLE READ snapshot may already exist and show stale payments.
        if (DB::transactionLevel() !== 0 && ! app()->runningUnitTests()) {
            report(new LogicException('ReferralRewardService::evaluate() must run outside a database transaction.'));

            return self::DEFERRED;
        }

        $referral = Referral::query()->find($referralId);
        if ($referral === null) {
            return self::UNCHANGED;
        }

        $this->collectFriendSignals($referral);

        try {
            return DB::transaction(fn (): string => $this->evaluateLocked((int) $referral->getKey(), (int) $referral->referral_code_id), 3);
        } catch (ReferralEvaluationDeferred) {
            return self::DEFERRED;
        }
    }

    /** Step A: payer data of the friend's payments, fetched before any transaction opens. */
    private function collectFriendSignals(Referral $referral): void
    {
        try {
            $purchases = CoinPurchase::query()
                ->where('user_id', $referral->referred_user_id)
                ->where('provider', 'razorpay')
                ->whereIn('status', CoinPurchase::CREDITED_STATUSES)
                ->whereNotNull('provider_payment_id')
                ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('user_risk_signals')->whereColumn('user_risk_signals.coin_purchase_id', 'coin_purchases.id'))
                ->orderByDesc('id')
                ->limit(10)
                ->get();
            foreach ($purchases as $purchase) {
                $this->collector->collect($purchase);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function evaluateLocked(int $referralId, int $codeId): string
    {
        // (1) code row, (2) referral row: both locking reads, so no snapshot exists yet.
        ReferralCode::query()->lockForUpdate()->find($codeId);
        $referral = Referral::query()->lockForUpdate()->find($referralId);
        if ($referral === null) {
            return self::UNCHANGED;
        }

        // (3) totals only now.
        $result = $this->qualification->compute((int) $referral->referred_user_id);
        $settings = ReferralSetting::current();
        $assessment = $this->assessSafely($referral);
        $this->recordProgress($referral, $result, $assessment);

        $reward = ReferralReward::query()->where('referral_id', $referral->getKey())->lockForUpdate()->first();
        if ($reward === null) {
            if ((int) $settings->threshold_minor <= 0 || (int) $settings->reward_coins <= 0) {
                // Broken settings would hand out free or empty rewards. Create nothing until an operator fixes the row.
                report(new RuntimeException('Referral settings are invalid: threshold_minor and reward_coins must be positive.'));

                return self::DEFERRED;
            }

            return $result->qualifyingMinor >= (int) $settings->threshold_minor
                ? $this->createReward($referral, $result, $settings, $assessment)
                : self::PENDING;
        }
        if ($reward->status !== ReferralReward::CREDITED) {
            return self::UNCHANGED;
        }

        return $this->reviewCredited($referral, $reward, $result);
    }

    /**
     * Risk is advisory: a failing assessment keeps the previous level and flags, so credit and reversal never depend on it.
     *
     * @return array{level: string, flags: list<string>}
     */
    private function assessSafely(Referral $referral): array
    {
        try {
            return $this->risk->assess($referral);
        } catch (Throwable $exception) {
            report($exception);

            return [
                'level' => is_string($referral->risk_level) && $referral->risk_level !== '' ? $referral->risk_level : Referral::RISK_NONE,
                'flags' => array_values($referral->risk_flags ?? []),
            ];
        }
    }

    /** @param array{level: string, flags: list<string>} $assessment */
    private function recordProgress(Referral $referral, QualificationResult $result, array $assessment): void
    {
        $previousFlags = array_values($referral->risk_flags ?? []);
        $newFlags = array_values(array_diff($assessment['flags'], $previousFlags));
        $qualifyingChanged = (int) $referral->qualifying_minor !== $result->qualifyingMinor;

        if ($assessment['level'] === Referral::RISK_NONE) {
            $suspicious = false;
        } elseif ($referral->reviewed_at === null) {
            $suspicious = true;
        } else {
            $suspicious = $referral->suspicious || $newFlags !== [];
        }

        $referral->forceFill([
            'qualifying_minor' => $result->qualifyingMinor,
            'retained_minor' => $result->retainedMinor,
            'risk_level' => $assessment['level'],
            'risk_flags' => $assessment['flags'] === [] ? null : $assessment['flags'],
            'suspicious' => $suspicious,
            'last_evaluated_at' => now(),
        ])->save();

        if ($newFlags !== []) {
            $this->event($referral, ReferralEvent::RISK_FLAGGED, null, ['flags' => $newFlags, 'level' => $assessment['level']]);
        }
        if ($qualifyingChanged) {
            $this->broadcast((int) $referral->referrer_user_id, ['referrals']);
        }
    }

    /** @param array{level: string, flags: list<string>} $assessment */
    private function createReward(Referral $referral, QualificationResult $result, ReferralSetting $settings, array $assessment): string
    {
        $playQualified = $this->isPlayQualified($result, (int) $settings->threshold_minor);
        $playCount = null;
        // Owner rule: every reward waits for an admin. The approval reason always comes first; flagged rewards add their reasons.
        $holds = [ReferralReward::HOLD_ADMIN_APPROVAL, ...$this->holdReasons($referral, $settings, $assessment, $playQualified, $playCount)];

        $reward = (new ReferralReward)->forceFill([
            'referral_id' => $referral->getKey(),
            'referrer_user_id' => $referral->referrer_user_id,
            'coins' => (int) $settings->reward_coins,
            'threshold_minor' => (int) $settings->threshold_minor,
            'qualifying_minor' => $result->qualifyingMinor,
            'status' => ReferralReward::PENDING_REVIEW,
            'hold_reasons' => $holds,
            'play_qualified' => $playQualified,
        ]);
        $reward->save();

        $referral->forceFill(['status' => Referral::QUALIFIED, 'qualified_at' => now()])->save();
        $this->event($referral, ReferralEvent::QUALIFIED, $reward, ['qualifying_minor' => $result->qualifyingMinor, 'play_qualified' => $playQualified, 'play_minor' => $result->playQualifyingMinor]);
        $this->event($referral, ReferralEvent::REWARD_HELD, $reward, ['reasons' => $holds] + ($playCount !== null ? ['play_qualified_count' => $playCount] : []));
        $this->broadcast((int) $referral->referrer_user_id, ['referrals']);
        $this->notifyAfterCommit((int) $reward->getKey(), 'pending');

        return self::HELD;
    }

    /**
     * Cap usage of one referrer: rewards already credited (or credited and later reversed) this month (Asia/Kolkata) and in
     * total. Same counting the cap holds use. Callers that decide on it must hold the referrer's code-row lock.
     *
     * @return array{month: int, lifetime: int}
     */
    public function capUsage(int $referrerId): array
    {
        $counted = fn () => ReferralReward::query()
            ->where('referrer_user_id', $referrerId)
            ->whereIn('status', [ReferralReward::CREDITED, ReferralReward::REVERSED])
            ->whereNotNull('credited_at');
        $monthStart = now(self::MONTH_TIMEZONE)->startOfMonth();
        $inMonth = $counted()
            ->where('credited_at', '>=', $monthStart->copy()->setTimezone(config('app.timezone')))
            ->where('credited_at', '<', $monthStart->copy()->addMonth()->setTimezone(config('app.timezone')))
            ->count();

        return ['month' => $inMonth, 'lifetime' => $counted()->count()];
    }

    /** Push and inbox for the referrer, only after the surrounding transaction commits (a rollback drops it). */
    private function notifyAfterCommit(int $rewardId, string $state): void
    {
        DB::afterCommit(static function () use ($rewardId, $state): void {
            try {
                $notifier = app(ReferralRewardNotifier::class);
                match ($state) {
                    'pending' => $notifier->pending($rewardId),
                    'approved' => $notifier->approved($rewardId),
                    default => $notifier->rejected($rewardId),
                };
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    /**
     * Why a new reward must wait for an admin instead of being credited. Counts run under the referrer's code-row lock,
     * so two friends reaching the threshold together can never both slip under a cap.
     *
     * @param  array{level: string, flags: list<string>}  $assessment
     * @param  int|null  $playCount  Set to the referrer's earlier Play-qualified rewards when the Play limit hold applies.
     * @return list<string>
     */
    private function holdReasons(Referral $referral, ReferralSetting $settings, array $assessment, bool $playQualified, ?int &$playCount): array
    {
        $holds = [];
        if (! $settings->rewards_enabled) {
            $holds[] = ReferralReward::HOLD_PROGRAM_PAUSED;
        }

        $referrer = User::query()->with('profile')->find($referral->referrer_user_id);
        $walletActive = WalletAccount::query()->where('user_id', $referral->referrer_user_id)->where('asset_type', MemberWalletService::COINS)->value('is_active');
        if ($referrer === null || $referrer->status !== 'active' || ! $this->isBoy($referrer) || $walletActive === false) {
            $holds[] = ReferralReward::HOLD_REFERRER_INACTIVE;
        }
        $friend = User::query()->with('profile')->find($referral->referred_user_id);
        if ($friend === null || ! $this->isBoy($friend)) {
            $holds[] = ReferralReward::HOLD_ACCOUNT_TYPE_CHANGED;
        }

        $usage = $this->capUsage((int) $referral->referrer_user_id);
        if ($usage['month'] >= (int) $settings->monthly_cap) {
            $holds[] = ReferralReward::HOLD_MONTHLY_CAP;
        }
        if ($settings->lifetime_cap !== null && $usage['lifetime'] >= (int) $settings->lifetime_cap) {
            $holds[] = ReferralReward::HOLD_LIFETIME_CAP;
        }
        if ($settings->hold_on_strong_risk && $assessment['level'] === Referral::RISK_STRONG) {
            $holds[] = ReferralReward::HOLD_STRONG_RISK;
        }
        if ($playQualified) {
            $prior = ReferralReward::query()
                ->where('referrer_user_id', $referral->referrer_user_id)
                ->where('play_qualified', true)
                ->count();
            if ($prior >= max(0, (int) config('referrals.play_qualified_review_after', 3))) {
                $holds[] = ReferralReward::HOLD_PLAY_QUALIFIED_LIMIT;
                $playCount = $prior;
            }
        }

        return $holds;
    }

    /** True when Google Play purchases were needed to reach the threshold: the non-Play part alone is below it. */
    private function isPlayQualified(QualificationResult $result, int $thresholdMinor): bool
    {
        return $result->playQualifyingMinor > 0 && ($result->qualifyingMinor - $result->playQualifyingMinor) < $thresholdMinor;
    }

    private function isBoy(User $user): bool
    {
        return mb_strtolower(trim((string) $user->profile?->account_type)) === 'boy';
    }

    /** (4) The only place a reward credit is posted (admin approval); the fixed ledger key makes it exist once. */
    private function postCredit(ReferralReward $reward, ?AdminUser $approver = null): void
    {
        $wallet = $this->wallets->coinWallet((int) $reward->referrer_user_id, lock: true);
        $entry = $this->wallets->credit(
            $wallet,
            (int) $reward->coins,
            'referral-reward:'.$reward->getKey(),
            'referral_reward',
            (string) $reward->getKey(),
            'Referral reward',
        );
        $reward->forceFill([
            'status' => ReferralReward::CREDITED,
            'credit_ledger_entry_id' => $entry->getKey(),
            'credited_at' => now(),
            'approved_by_admin_id' => $approver?->getKey(),
        ])->save();
    }

    private function reviewCredited(Referral $referral, ReferralReward $reward, QualificationResult $result): string
    {
        if ($result->retainedMinor < (int) $reward->threshold_minor) {
            $this->reverse($referral, $reward, $result);

            return self::REVERSED;
        }
        if ($result->hasPendingDispute && $this->shouldOpenDisputeCase($reward, $result)) {
            $reward->forceFill([
                'case_status' => ReferralReward::CASE_OPEN,
                'case_reason' => ReferralReward::CASE_REASON_DISPUTE_PENDING,
                'case_resolved_at' => null,
                'case_resolved_by_admin_id' => null,
            ])->save();
            $this->event($referral, ReferralEvent::CASE_OPENED, $reward, ['reason' => ReferralReward::CASE_REASON_DISPUTE_PENDING]);
            $this->broadcast((int) $referral->referrer_user_id, ['referrals']);
            $this->holds->syncPendingDispute($referral, $reward);

            return self::CASE_OPENED;
        }
        if ($result->hasPendingDispute) {
            if ($reward->case_status === ReferralReward::CASE_OPEN && $reward->case_reason === ReferralReward::CASE_REASON_DISPUTE_PENDING) {
                $this->holds->syncPendingDispute($referral, $reward);
            }
        } else {
            // The dispute is gone (won): what it held is released, once.
            $this->holds->release($reward, ReferralEarningHold::BASIS_DISPUTE_PENDING, ReferralEarningHold::REASON_DISPUTE_CLEARED);
        }

        return self::UNCHANGED;
    }

    /** A resolved case reopens when a counted dispute changed after the admin closed it. */
    private function shouldOpenDisputeCase(ReferralReward $reward, QualificationResult $result): bool
    {
        if ($reward->case_status === ReferralReward::CASE_NONE) {
            return true;
        }

        return $reward->case_status === ReferralReward::CASE_RESOLVED
            && $reward->case_reason === ReferralReward::CASE_REASON_DISPUTE_PENDING
            && $reward->case_resolved_at !== null
            && $result->pendingDisputeChangedAt !== null
            && $result->pendingDisputeChangedAt > $reward->case_resolved_at;
    }

    private function reverse(Referral $referral, ReferralReward $reward, QualificationResult $result): void
    {
        $wallet = $this->wallets->coinWallet((int) $reward->referrer_user_id, lock: true);
        // A debit on an inactive wallet throws and would roll back the whole evaluation: record the full amount as shortfall.
        $walletInactive = ! $wallet->is_active;
        $debit = $walletInactive ? 0 : min((int) $reward->coins, (int) $wallet->balance_units);
        $entryId = null;
        if ($debit > 0) {
            $entryId = $this->wallets->debit(
                $wallet,
                $debit,
                'referral-reward:'.$reward->getKey().':reversal',
                'referral_reward_reversal',
                (string) $reward->getKey(),
                'Referral reward reversed',
            )->getKey();
        }

        $reason = match (true) {
            $result->refundedMinor > 0 && $result->lostDisputeMinor > 0 => ReferralReward::REVERSAL_REFUND_AND_DISPUTE,
            $result->lostDisputeMinor > 0 => ReferralReward::REVERSAL_DISPUTE_LOST,
            default => ReferralReward::REVERSAL_REFUND,
        };
        $reward->forceFill([
            'status' => ReferralReward::REVERSED,
            'reversal_ledger_entry_id' => $entryId,
            'reversed_units' => $debit,
            'reversal_shortfall' => (int) $reward->coins - $debit,
            'reversal_reason' => $reason,
            'reversed_at' => now(),
            'case_status' => ReferralReward::CASE_OPEN,
            'case_reason' => ReferralReward::CASE_REASON_REVERSAL,
            'case_resolved_at' => null,
            'case_resolved_by_admin_id' => null,
        ])->save();

        $this->event($referral, ReferralEvent::REWARD_REVERSED, $reward, ['reversed_units' => $debit, 'shortfall' => $reward->reversal_shortfall, 'reason' => $reason] + ($walletInactive ? ['wallet_inactive' => true] : []));
        $this->event($referral, ReferralEvent::CASE_OPENED, $reward, ['reason' => ReferralReward::CASE_REASON_REVERSAL]);
        $this->broadcast((int) $referral->referrer_user_id, ['wallet', 'referrals']);
        $this->holds->applyReversal($referral, $reward);
    }

    /**
     * Credit a reward waiting for review: the only place a referral reward is credited, once (ledger key referral-reward:{id}).
     * Caps and risk flags are advisory for the admin and never block it, but the friend's payments must still count for the
     * threshold right now.
     *
     * @throws ReferralActionRejected
     */
    public function approve(ReferralReward $reward, AdminUser $admin, string $note): ReferralReward
    {
        $codeId = $this->codeIdOf($reward);

        return DB::transaction(function () use ($reward, $admin, $note, $codeId): ReferralReward {
            [$referral, $locked] = $this->lockForAction($reward, $codeId);
            if ($locked->status !== ReferralReward::PENDING_REVIEW) {
                throw new ReferralActionRejected(ReferralActionRejected::NOT_PENDING_REVIEW);
            }
            try {
                $result = $this->qualification->compute((int) $referral->referred_user_id);
            } catch (ReferralEvaluationDeferred) {
                throw new ReferralActionRejected(ReferralActionRejected::EVALUATION_DEFERRED);
            }
            if ($result->qualifyingMinor < (int) $locked->threshold_minor) {
                throw new ReferralActionRejected(ReferralActionRejected::NO_LONGER_QUALIFIES);
            }
            $referrer = User::query()->with('profile')->find($locked->referrer_user_id);
            $friend = User::query()->with('profile')->find($referral->referred_user_id);
            if ($referrer === null || $referrer->status !== 'active' || ! $this->isBoy($referrer) || $friend === null || ! $this->isBoy($friend)) {
                throw new ReferralActionRejected(ReferralActionRejected::REFERRER_NOT_ELIGIBLE);
            }
            $active = WalletAccount::query()->where('user_id', $locked->referrer_user_id)->where('asset_type', MemberWalletService::COINS)->value('is_active');
            if ($active === false) {
                throw new ReferralActionRejected(ReferralActionRejected::WALLET_INACTIVE);
            }

            $referral->forceFill([
                'qualifying_minor' => $result->qualifyingMinor,
                'retained_minor' => $result->retainedMinor,
                'status' => Referral::QUALIFIED,
                'qualified_at' => $referral->qualified_at ?? now(),
            ])->save();
            $locked->forceFill(['qualifying_minor' => $result->qualifyingMinor])->save();
            $this->postCredit($locked, $admin);
            $this->event($referral, ReferralEvent::REWARD_APPROVED, $locked, ['coins' => $locked->coins], $admin, $note);
            $this->broadcast((int) $locked->referrer_user_id, ['wallet', 'referrals']);
            $this->notifyAfterCommit((int) $locked->getKey(), 'approved');

            return $locked;
        }, 3);
    }

    /** Reject a reward waiting for review: it will never be paid and no money moves. Final. (Stored as `voided`.) @throws ReferralActionRejected */
    public function void(ReferralReward $reward, AdminUser $admin, string $reason): ReferralReward
    {
        $codeId = $this->codeIdOf($reward);

        return DB::transaction(function () use ($reward, $admin, $reason, $codeId): ReferralReward {
            [$referral, $locked] = $this->lockForAction($reward, $codeId);
            if ($locked->status !== ReferralReward::PENDING_REVIEW) {
                throw new ReferralActionRejected(ReferralActionRejected::NOT_PENDING_REVIEW);
            }
            $locked->forceFill([
                'status' => ReferralReward::VOIDED,
                'voided_at' => now(),
                'voided_by_admin_id' => $admin->getKey(),
            ])->save();
            $this->event($referral, ReferralEvent::REWARD_VOIDED, $locked, null, $admin, $reason);
            $this->broadcast((int) $locked->referrer_user_id, ['referrals']);
            $this->notifyAfterCommit((int) $locked->getKey(), 'rejected');

            return $locked;
        }, 3);
    }

    /** Close the admin case of a reversal or a dispute. Moves no money. @throws ReferralActionRejected */
    public function resolveCase(ReferralReward $reward, AdminUser $admin, string $note, array &$releasedHoldIds = []): ReferralReward
    {
        $codeId = $this->codeIdOf($reward);

        return DB::transaction(function () use ($reward, $admin, $note, $codeId, &$releasedHoldIds): ReferralReward {
            [$referral, $locked] = $this->lockForAction($reward, $codeId);
            if ($locked->case_status !== ReferralReward::CASE_OPEN) {
                throw new ReferralActionRejected(ReferralActionRejected::NO_OPEN_CASE);
            }
            // Releasing held host earnings lets money leave: the admin needs the payout approval permission. So does closing a
            // dispute case whose dispute is still open: its holds are re-synced until it ends, and closing it freezes them.
            if (! $admin->hasPermission('withdrawals.approve')) {
                if ($this->holds->hasActive($locked)) {
                    throw new ReferralActionRejected(ReferralActionRejected::RELEASE_NEEDS_PAYOUT_APPROVER);
                }
                if ($this->disputeStillOpen($referral, $locked)) {
                    throw new ReferralActionRejected(ReferralActionRejected::RESOLVE_OPEN_DISPUTE_NEEDS_PAYOUT_APPROVER);
                }
            }
            $locked->forceFill([
                'case_status' => ReferralReward::CASE_RESOLVED,
                'case_resolved_at' => now(),
                'case_resolved_by_admin_id' => $admin->getKey(),
            ])->save();
            $this->event($referral, ReferralEvent::CASE_RESOLVED, $locked, null, $admin, $note);
            $releasedHoldIds = $this->holds->release($locked, null, ReferralEarningHold::REASON_CASE_RESOLVED, $admin);

            return $locked;
        }, 3);
    }

    /** True while a dispute_pending case still has an open (or in admin review) dispute. An undecidable evaluation counts as open. */
    private function disputeStillOpen(Referral $referral, ReferralReward $reward): bool
    {
        if ($reward->case_reason !== ReferralReward::CASE_REASON_DISPUTE_PENDING) {
            return false;
        }
        try {
            return $this->qualification->compute((int) $referral->referred_user_id)->hasPendingDispute;
        } catch (ReferralEvaluationDeferred) {
            return true;
        }
    }

    /** The admin has looked at the flags: the referral stops counting as suspicious until a new flag appears. */
    public function markReviewed(Referral $referral, AdminUser $admin, ?string $note = null): Referral
    {
        $codeId = (int) $referral->referral_code_id;

        return DB::transaction(function () use ($referral, $admin, $note, $codeId): Referral {
            ReferralCode::query()->lockForUpdate()->find($codeId);
            $locked = Referral::query()->lockForUpdate()->findOrFail($referral->getKey());
            $locked->forceFill([
                'reviewed_at' => now(),
                'reviewed_by_admin_id' => $admin->getKey(),
                'suspicious' => false,
            ])->save();
            $this->event($locked, ReferralEvent::REVIEWED, null, null, $admin, $note);

            return $locked;
        }, 3);
    }

    public function addNote(Referral $referral, AdminUser $admin, string $note): ReferralEvent
    {
        return $this->event($referral, ReferralEvent::NOTE, null, null, $admin, $note);
    }

    /** Switch a member's code on or off. Existing referrals stay; only new sign-ups with the code are refused. */
    public function setCodeActive(ReferralCode $code, AdminUser $admin, bool $active, ?string $reason = null): ReferralCode
    {
        return DB::transaction(function () use ($code, $admin, $active, $reason): ReferralCode {
            $locked = ReferralCode::query()->lockForUpdate()->findOrFail($code->getKey());
            $locked->forceFill([
                'is_active' => $active,
                'disabled_reason' => $active ? null : ($reason !== null ? mb_substr($reason, 0, 255) : null),
            ])->save();

            $type = $active ? ReferralEvent::CODE_ENABLED : ReferralEvent::CODE_DISABLED;
            $payload = json_encode(['code_id' => $locked->getKey()], JSON_THROW_ON_ERROR);
            Referral::query()->where('referral_code_id', $locked->getKey())->orderBy('id')->chunkById(500, function ($referrals) use ($type, $admin, $reason, $payload): void {
                DB::table('referral_events')->insert($referrals->map(static fn (Referral $referral): array => [
                    'referral_id' => $referral->getKey(),
                    'referral_reward_id' => null,
                    'type' => $type,
                    'actor_admin_id' => $admin->getKey(),
                    'data' => $payload,
                    'note' => $reason,
                    'created_at' => now(),
                ])->all());
            });

            return $locked;
        }, 3);
    }

    /** Read before the transaction opens: it chooses the first lock, and a read inside would fix the snapshot too early. */
    private function codeIdOf(ReferralReward $reward): int
    {
        return (int) Referral::query()->whereKey($reward->referral_id)->value('referral_code_id');
    }

    /** @return array{0: Referral, 1: ReferralReward} */
    private function lockForAction(ReferralReward $reward, int $codeId): array
    {
        ReferralCode::query()->lockForUpdate()->find($codeId);
        $referral = Referral::query()->lockForUpdate()->findOrFail($reward->referral_id);
        $locked = ReferralReward::query()->lockForUpdate()->findOrFail($reward->getKey());

        return [$referral, $locked];
    }

    /** @param array<string, mixed>|null $data */
    private function event(Referral $referral, string $type, ?ReferralReward $reward, ?array $data, ?AdminUser $admin = null, ?string $note = null): ReferralEvent
    {
        $event = (new ReferralEvent)->forceFill([
            'referral_id' => $referral->getKey(),
            'referral_reward_id' => $reward?->getKey(),
            'type' => $type,
            'actor_admin_id' => $admin?->getKey(),
            'data' => $data,
            'note' => $note,
        ]);
        $event->save();

        return $event;
    }

    /**
     * Tell the referrer's open pages to refresh once the surrounding transaction has committed. A broadcast problem must
     * never affect money, so it is only reported.
     *
     * @param  list<string>  $resources
     */
    private function broadcast(int $userId, array $resources): void
    {
        DB::afterCommit(static function () use ($userId, $resources): void {
            try {
                event(new MemberPageUpdated($userId, $resources));
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
