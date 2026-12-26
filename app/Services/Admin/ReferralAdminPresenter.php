<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\CoinPurchase;
use App\Models\Referral;
use App\Models\ReferralEarningHold;
use App\Models\ReferralEvent;
use App\Models\ReferralReward;
use App\Models\ReferralSetting;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\DisputeSettlementService;
use App\Services\Payments\RazorpayClient;
use App\Services\Referrals\ReferralEvaluationDeferred;
use App\Services\Referrals\ReferralQualification;
use App\Services\Referrals\ReferralRewardService;
use Illuminate\Support\Collection;

/**
 * Shapes referrals for the admin pages. Phones are masked, risk is shown as flag codes only (never a signal hash or a
 * raw value), and every list is loaded with a fixed number of queries.
 */
final class ReferralAdminPresenter
{
    /** Most purchases shown on one detail page. */
    private const PURCHASE_LIMIT = 100;

    private const EVENT_LIMIT = 200;

    public function __construct(
        private readonly ReferralQualification $qualification,
        private readonly RazorpayClient $razorpay,
        private readonly ReferralHoldPresenter $holds,
        private readonly ReferralRewardService $rewards,
    ) {}

    /** @return array<string, int> */
    public function metrics(): array
    {
        $referrals = Referral::query()->selectRaw('COUNT(*) as invited, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as qualified', [Referral::QUALIFIED])->first();
        $rewards = ReferralReward::query()->selectRaw(
            'COALESCE(SUM(CASE WHEN credited_at IS NOT NULL THEN coins ELSE 0 END), 0) as credited, COALESCE(SUM(reversed_units), 0) as reversed, '
            .'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending_review, SUM(CASE WHEN case_status = ? THEN 1 ELSE 0 END) as open_cases',
            [ReferralReward::PENDING_REVIEW, ReferralReward::CASE_OPEN],
        )->first();

        return [
            'invited' => (int) $referrals?->invited,
            'qualified' => (int) $referrals?->qualified,
            'coinsCredited' => (int) $rewards?->credited,
            'coinsReversed' => (int) $rewards?->reversed,
            'pendingReview' => (int) $rewards?->pending_review,
            'openCases' => (int) $rewards?->open_cases,
        ];
    }

    /** @return array<string, mixed> */
    public function settings(ReferralSetting $settings): array
    {
        return [
            'rewards_enabled' => (bool) $settings->rewards_enabled,
            'monthly_cap' => (int) $settings->monthly_cap,
            'lifetime_cap' => $settings->lifetime_cap === null ? null : (int) $settings->lifetime_cap,
            'hold_on_strong_risk' => (bool) $settings->hold_on_strong_risk,
            'threshold_minor' => (int) $settings->threshold_minor,
            'reward_coins' => (int) $settings->reward_coins,
        ];
    }

    /** One list row. Relations code, referrer, referred and reward must be eager loaded. @return array<string, mixed> */
    public function row(Referral $referral, int $thresholdMinor): array
    {
        $reward = $referral->reward;

        return [
            'id' => $referral->id,
            'code' => $referral->code?->code,
            'codeActive' => (bool) $referral->code?->is_active,
            'referrer' => $this->member($referral->referrer, (int) $referral->referrer_user_id),
            'friend' => $this->member($referral->referred, (int) $referral->referred_user_id),
            'source' => $referral->source,
            'status' => $referral->status,
            'qualifyingMinor' => (int) $referral->qualifying_minor,
            'thresholdMinor' => (int) ($reward?->threshold_minor ?? $thresholdMinor),
            'rewardStatus' => $reward?->status,
            'rewardCoins' => $reward?->coins,
            'caseStatus' => $reward?->case_status === ReferralReward::CASE_NONE ? null : $reward?->case_status,
            'playQualified' => (bool) $reward?->play_qualified,
            'riskLevel' => $referral->risk_level,
            'riskFlags' => array_values($referral->risk_flags ?? []),
            'suspicious' => (bool) $referral->suspicious,
            'createdAt' => $referral->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function detail(Referral $referral, AdminUser $admin): array
    {
        $referral->loadMissing(['code', 'referrer', 'referred', 'reward', 'reviewedByAdmin:id,name']);
        $settings = ReferralSetting::current();
        $reward = $referral->reward;
        $threshold = (int) ($reward?->threshold_minor ?? $settings->threshold_minor);
        [$purchases, $cumulative] = $this->purchases($referral);

        return [
            'referral' => [
                'id' => $referral->id,
                'source' => $referral->source,
                'status' => $referral->status,
                'createdAt' => $referral->created_at?->toIso8601String(),
                'qualifiedAt' => $referral->qualified_at?->toIso8601String(),
                'qualifyingMinor' => (int) $referral->qualifying_minor,
                'retainedMinor' => (int) $referral->retained_minor,
                'thresholdMinor' => $threshold,
                'riskLevel' => $referral->risk_level,
                'riskFlags' => array_values($referral->risk_flags ?? []),
                'suspicious' => (bool) $referral->suspicious,
                'reviewedAt' => $referral->reviewed_at?->toIso8601String(),
                'reviewedBy' => $referral->reviewedByAdmin?->name,
                'lastEvaluatedAt' => $referral->last_evaluated_at?->toIso8601String(),
                'referrerAccountType' => $referral->referrer_account_type,
                'referredAccountType' => $referral->referred_account_type,
            ],
            'code' => [
                'id' => $referral->code?->id,
                'code' => $referral->code?->code,
                'isActive' => (bool) $referral->code?->is_active,
                'disabledReason' => $referral->code?->disabled_reason,
            ],
            'referrer' => $this->member($referral->referrer, (int) $referral->referrer_user_id),
            'friend' => $this->member($referral->referred, (int) $referral->referred_user_id),
            'purchases' => $purchases,
            'cumulative' => $cumulative,
            'reward' => $reward === null ? null : $this->reward($reward, $cumulative['qualifyingMinor'], $settings),
            'ledger' => $reward === null ? [] : $this->ledger($reward),
            'affectedEarnings' => $reward === null ? null : $this->affectedEarnings($reward, $admin),
            'events' => $this->events($referral),
            'can' => [
                'manage' => $admin->hasPermission('referrals.manage'),
                'viewUsers' => $admin->hasPermission('users.view'),
                'viewPayments' => $admin->hasPermission('payments.view'),
                'approveWithdrawals' => $admin->hasPermission('withdrawals.approve'),
            ],
        ];
    }

    /** @return array{id: int, name: string|null, phone: string|null, status: string|null}|null */
    private function member(?User $user, int $id): ?array
    {
        if ($user === null) {
            return null;
        }

        return ['id' => $id, 'name' => $user->name, 'phone' => PhoneMask::mask($user->phone_number), 'status' => $user->status];
    }

    /** @return array<string, mixed> */
    private function reward(ReferralReward $reward, ?int $liveQualifyingMinor, ReferralSetting $settings): array
    {
        $reward->loadMissing(['approvedByAdmin:id,name', 'voidedByAdmin:id,name', 'caseResolvedByAdmin:id,name']);
        $pending = $reward->status === ReferralReward::PENDING_REVIEW;
        $usage = $this->rewards->capUsage((int) $reward->referrer_user_id);
        $monthlyCap = (int) $settings->monthly_cap;
        $lifetimeCap = $settings->lifetime_cap === null ? null : (int) $settings->lifetime_cap;
        $afterMonth = $usage['month'] + 1;
        $afterLifetime = $usage['lifetime'] + 1;

        return [
            'id' => $reward->id,
            'status' => $reward->status,
            'coins' => (int) $reward->coins,
            'thresholdMinor' => (int) $reward->threshold_minor,
            'qualifyingMinor' => (int) $reward->qualifying_minor,
            'holdReasons' => array_values($reward->hold_reasons ?? []),
            'playQualified' => (bool) $reward->play_qualified,
            'creditedAt' => $reward->credited_at?->toIso8601String(),
            'approvedBy' => $reward->approvedByAdmin?->name,
            'voidedAt' => $reward->voided_at?->toIso8601String(),
            'voidedBy' => $reward->voidedByAdmin?->name,
            'reversedUnits' => (int) $reward->reversed_units,
            'reversalShortfall' => (int) $reward->reversal_shortfall,
            'reversalReason' => $reward->reversal_reason,
            'reversedAt' => $reward->reversed_at?->toIso8601String(),
            'caseStatus' => $reward->case_status,
            'caseReason' => $reward->case_reason,
            'caseResolvedAt' => $reward->case_resolved_at?->toIso8601String(),
            'caseResolvedBy' => $reward->caseResolvedByAdmin?->name,
            'canApprove' => $pending,
            'canVoid' => $pending,
            // Live friend total below the threshold: approving would be refused, so the page says reject instead.
            'noLongerQualifies' => $pending && $liveQualifyingMinor !== null && $liveQualifyingMinor < (int) $reward->threshold_minor,
            // Caps are advisory at approval: the admin is warned, never blocked.
            'capUsage' => [
                'month' => $usage['month'],
                'monthlyCap' => $monthlyCap,
                'lifetime' => $usage['lifetime'],
                'lifetimeCap' => $lifetimeCap,
                'approvalReachesCap' => $pending && ($afterMonth >= $monthlyCap || ($lifetimeCap !== null && $afterLifetime >= $lifetimeCap)),
                'approvalExceedsCap' => $pending && ($afterMonth > $monthlyCap || ($lifetimeCap !== null && $afterLifetime > $lifetimeCap)),
            ],
            'canResolveCase' => $reward->case_status === ReferralReward::CASE_OPEN,
        ];
    }

    /**
     * Host earnings held (or once held) because of this reward: rows, plus totals of the active ones.
     *
     * @return array{holds: list<array<string, mixed>>, activeCount: int, activeHeldPaise: int, activeHostCount: int, releasedCount: int}
     */
    private function affectedEarnings(ReferralReward $reward, AdminUser $admin): array
    {
        $holds = ReferralEarningHold::query()->where('referral_reward_id', $reward->id)->orderBy('id')->get();
        $active = $holds->where('status', ReferralEarningHold::ACTIVE);

        return [
            'holds' => $this->holds->rows($holds, $admin->hasPermission('referrals.view')),
            'activeCount' => $active->count(),
            'activeHeldPaise' => (int) $active->sum('held_paise'),
            'activeHostCount' => $active->pluck('host_user_id')->unique()->count(),
            'releasedCount' => $holds->count() - $active->count(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function ledger(ReferralReward $reward): array
    {
        $keys = ['referral-reward:'.$reward->id, 'referral-reward:'.$reward->id.':reversal'];

        return WalletLedgerEntry::query()->whereIn('idempotency_key', $keys)->orderBy('id')->get()
            ->map(static fn (WalletLedgerEntry $entry): array => [
                'id' => $entry->id,
                'direction' => $entry->direction,
                'units' => (int) $entry->units,
                'balanceAfter' => (int) $entry->balance_after,
                'type' => $entry->reference_type,
                'reason' => $entry->reason,
                'createdAt' => $entry->created_at?->toIso8601String(),
            ])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function events(Referral $referral): array
    {
        return ReferralEvent::query()->with('actorAdmin:id,name')
            ->where('referral_id', $referral->id)->orderByDesc('id')->limit(self::EVENT_LIMIT)->get()
            ->map(fn (ReferralEvent $event): array => [
                'id' => $event->id,
                'type' => $event->type,
                'actor' => $event->actorAdmin?->name,
                'note' => $event->note,
                'data' => $this->safeEventData($event->data),
                'createdAt' => $event->created_at?->toIso8601String(),
            ])->all();
    }

    /**
     * Event data holds flag codes, amounts and ids only. Only those keys pass, and only scalar values, as a guard
     * against anything else ever landing there.
     *
     * @param  array<string, mixed>|null  $data
     * @return array<string, scalar|list<scalar>>|null
     */
    private function safeEventData(?array $data): ?array
    {
        if ($data === null) {
            return null;
        }
        $allowed = ['flags', 'level', 'reasons', 'reason', 'coins', 'qualifying_minor', 'retained_minor', 'reversed_units', 'shortfall', 'code_id', 'basis', 'rule', 'consumed', 'total', 'bound_ledger_entry_id', 'hold_ids', 'play_qualified', 'play_minor', 'play_qualified_count'];
        $out = [];
        foreach ($data as $key => $value) {
            if (! in_array($key, $allowed, true)) {
                continue;
            }
            if (is_scalar($value)) {
                $out[$key] = $value;
            } elseif (is_array($value) && array_is_list($value) && collect($value)->every('is_scalar')) {
                $out[$key] = $value;
            }
        }

        return $out === [] ? null : $out;
    }

    /**
     * Every purchase of the friend with the reason it counts or not, plus the live cumulative amount.
     *
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>}
     */
    private function purchases(Referral $referral): array
    {
        $deferred = false;
        $counted = [];
        $qualifying = null;
        $retained = null;
        try {
            $result = $this->qualification->compute((int) $referral->referred_user_id);
            $counted = array_flip($result->countedPurchaseIds);
            $qualifying = $result->qualifyingMinor;
            $retained = $result->retainedMinor;
        } catch (ReferralEvaluationDeferred) {
            $deferred = true;
        }
        $expectedMode = app()->isProduction() ? 'live' : $this->razorpay->mode();

        /** @var Collection<int, CoinPurchase> $purchases */
        $purchases = CoinPurchase::query()->where('user_id', $referral->referred_user_id)
            ->orderByDesc('id')->limit(self::PURCHASE_LIMIT)->get();

        $rows = $purchases->map(function (CoinPurchase $purchase) use ($counted, $deferred, $expectedMode): array {
            $isCounted = isset($counted[$purchase->id]);

            return [
                'id' => $purchase->id,
                'amountMinor' => (int) $purchase->amount_minor,
                'refundedMinor' => (int) $purchase->refunded_minor,
                'status' => $purchase->status,
                'mode' => $purchase->mode,
                'provider' => $purchase->provider,
                'disputeStatus' => $purchase->dispute_status,
                'paidAt' => $purchase->paid_at?->toIso8601String(),
                'createdAt' => $purchase->created_at?->toIso8601String(),
                'counted' => $isCounted,
                'reason' => $isCounted ? null : ($deferred ? 'Not evaluated: the payment mode could not be determined.' : $this->exclusionReason($purchase, $expectedMode)),
            ];
        })->values()->all();

        return [$rows, [
            'qualifyingMinor' => $qualifying,
            'retainedMinor' => $retained,
            'deferred' => $deferred,
            'truncated' => $purchases->count() >= self::PURCHASE_LIMIT,
        ]];
    }

    private function exclusionReason(CoinPurchase $purchase, ?string $expectedMode): string
    {
        if ($purchase->provider === CoinPurchase::PROVIDER_GOOGLE_PLAY) {
            if ($purchase->currency !== 'INR') {
                return 'Google Play purchase is not in INR.';
            }
        } elseif ($purchase->provider !== 'razorpay') {
            return 'Not a Razorpay or Google Play payment.';
        }
        if (! in_array($purchase->status, [CoinPurchase::PAID, CoinPurchase::PARTIALLY_REFUNDED, CoinPurchase::REFUNDED], true) || $purchase->paid_at === null || $purchase->provider_payment_id === null) {
            return 'Payment not completed.';
        }
        if ($purchase->play_report_status === CoinPurchase::PLAY_REPORT_SIDELOAD_TEST) {
            return 'Sideload test checkout.';
        }
        if ($purchase->mode === null) {
            return 'Older payment without a recorded mode.';
        }
        if ($expectedMode !== null && $purchase->mode !== $expectedMode) {
            return ucfirst((string) $purchase->mode).'-mode payment does not count in '.$expectedMode.' mode.';
        }
        if ($purchase->dispute_status === 'lost') {
            return 'Dispute lost.';
        }
        if ($purchase->dispute_status !== null && $purchase->dispute_status !== 'won') {
            return in_array($purchase->dispute_status, [...DisputeSettlementService::OPEN_STATUSES, 'closed'], true) ? 'Dispute not settled yet.' : 'Dispute '.$purchase->dispute_status.'.';
        }
        if ((int) $purchase->amount_minor - (int) $purchase->refunded_minor <= 0) {
            return 'Fully refunded.';
        }

        return 'Held back by a pending refund.';
    }
}
