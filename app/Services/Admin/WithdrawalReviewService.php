<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminAuditLog;
use App\Models\AdminUser;
use App\Models\HostPayoutAccount;
use App\Models\ReferralReward;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WithdrawalRequest;
use App\Models\WithdrawalStatusHistory;
use App\Services\HostWithdrawalService;
use App\Services\Notifications\AutomaticNotificationDispatcher;
use App\Services\Notifications\AutomaticNotificationKeys;
use App\Services\Referrals\ReferralEarningsHoldService;
use App\Services\Wallet\CallEarningsReceivableService;
use App\Services\Wallet\MemberWalletService;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

final class WithdrawalReviewService
{
    /** Human wording of each status in the inbox text. */
    private const STATUS_WORDS = ['approved' => 'approved', 'rejected' => 'rejected', 'completed' => 'completed', 'failed' => 'failed'];

    private const NOTIFICATION_KEYS = ['approved' => 'approved', 'rejected' => 'rejected', 'completed' => 'paid', 'failed' => 'failed'];

    private const AGE_HOLD_MESSAGE = "This withdrawal is on hold: the host's date of birth must be confirmed as 18+ (age compliance review).";

    public function transition(Request $request, AdminUser $actor, WithdrawalRequest $withdrawal, string $to, string $reason, ?string $hostMessage = null, bool $acknowledgeFundingRisk = false, bool $acknowledgePayoutMismatch = false, ?string $seenFundingFlags = null): WithdrawalRequest
    {
        if ($to === 'approved' && ! $actor->hasPermission('withdrawals.approve')) {
            abort(403);
        }

        // Everything slow happens before the approval locks: fresh pending-dispute holds, the funding-risk panel and the insider checks.
        // Inside the locks only the results are compared.
        $panel = null;
        $preConflicts = [];
        if ($to === 'approved' && $withdrawal->user_id !== null) {
            $holds = app(ReferralEarningsHoldService::class);
            if (method_exists($holds, 'refreshPendingForHost')) {
                $holds->refreshPendingForHost((int) $withdrawal->user_id);
            }
            $panel = app(WithdrawalRiskPresenter::class)->panel((int) $withdrawal->user_id);
            $preConflicts = $this->insiderConflicts($actor, (int) $withdrawal->user_id);
        }

        $reviewed = DB::transaction(function () use ($request, $actor, $withdrawal, $to, $reason, $hostMessage, $acknowledgeFundingRisk, $acknowledgePayoutMismatch, $seenFundingFlags, $panel, $preConflicts): WithdrawalRequest {
            $verifierException = false;
            $dutyExceptions = [];
            $fundingFlags = [];
            $payoutMismatch = null;
            $referralHold = ['held' => 0, 'blocking' => 0, 'referral_ids' => []];
            $locked = WithdrawalRequest::query()->lockForUpdate()->findOrFail($withdrawal->getKey());
            if ($locked->status !== 'pending' || ! in_array($to, ['approved', 'rejected'], true)) {
                throw ValidationException::withMessages(['status' => 'This withdrawal request cannot transition from its current status.']);
            }
            if ($to === 'approved') {
                $host = User::query()->lockForUpdate()->find($locked->user_id);
                // Fail closed: a request whose host account is gone is never approved.
                if ($host === null) {
                    throw ValidationException::withMessages(['status' => 'This host account no longer exists, so the withdrawal cannot be approved. Reject it instead.']);
                }
                $this->refuseAgeLocked($host);
                // A refunded or charged-back payment paid this host: release the hold on her account first.
                if ($host?->earnings_held_at !== null) {
                    throw ValidationException::withMessages(['status' => 'This host\'s earnings are on hold for a payment review. Release the hold on her account before approving.']);
                }
                // The host or her bank details may have changed since she asked: a suspended host, or an account whose
                // verification was withdrawn or reset by a details change, is not paid.
                if ($host->status !== 'active') {
                    throw ValidationException::withMessages(['status' => 'This host account is not active. Restore it before approving a withdrawal.']);
                }
                $payoutAccount = $locked->payout_account_id !== null ? HostPayoutAccount::query()->lockForUpdate()->find($locked->payout_account_id) : null;
                if ($payoutAccount === null) {
                    throw ValidationException::withMessages(['status' => 'This request has no payout account on file, so it cannot be approved. Reject it instead.']);
                }
                if ($payoutAccount->verification_status !== 'verified') {
                    throw ValidationException::withMessages(['status' => 'The payout account is no longer verified. Verify it again before approving a withdrawal.']);
                }
                // Separation of duties: the admin who verified the bank account cannot also approve paying it, unless
                // no other active admin can approve withdrawals (then the exception is written to the audit log).
                $verifierException = false;
                $otherApprovers = null;
                $hasOtherApprover = function () use ($actor, &$otherApprovers): bool {
                    return $otherApprovers ??= AdminUser::query()->where('is_active', true)->whereKeyNot($actor->getKey())->get()->contains(fn (AdminUser $admin): bool => $admin->hasPermission('withdrawals.approve'));
                };
                if ((int) $payoutAccount->verified_by_admin_id === (int) $actor->getKey()) {
                    if ($hasOtherApprover()) {
                        throw ValidationException::withMessages(['status' => 'You verified this payout account, so another administrator must approve this withdrawal.']);
                    }
                    $verifierException = true;
                }
                // Money goes to the bank details snapshotted with the request, not to the current account: a change since then needs a confirmation.
                $payoutMismatch = app(WithdrawalRiskPresenter::class)->payoutMismatch($locked, $payoutAccount);
                if ($payoutMismatch !== null && ! $acknowledgePayoutMismatch) {
                    throw ValidationException::withMessages(['acknowledge_payout_mismatch' => 'The bank details saved with this request differ from the host\'s current payout account. Review the difference and confirm before approving.']);
                }
                // Wallet lock first, then locking receivable reads: a plain read would reuse the stale REPEATABLE READ snapshot.
                $wallet = $host ? WalletAccount::query()->where('user_id', $host->getKey())->where('asset_type', 'earnings')->lockForUpdate()->first() : null;
                if ($host && app(CallEarningsReceivableService::class)->outstanding((int) $host->getKey(), true) > 0) {
                    $wallet ??= app(MemberWalletService::class)->earningsWallet($host, true);
                    app(CallEarningsReceivableService::class)->collect($wallet);
                    if (app(CallEarningsReceivableService::class)->outstanding((int) $host->getKey(), true) > 0) {
                        throw ValidationException::withMessages(['status' => 'This host has an outstanding call earnings correction. Resolve it before approving a withdrawal.']);
                    }
                }
                // Earnings paid with reversed referral reward coins are held: approving must not pay them out.
                if ($host !== null) {
                    $referralHold = app(HostWithdrawalService::class)->referralHoldPosition($host, $locked);
                    if ($referralHold['blocking'] > 0) {
                        throw ValidationException::withMessages(['status' => $this->referralBlockMessage($referralHold)]);
                    }
                }
                // Separation of duties: whoever credited her earnings by hand cannot also approve paying them out.
                $selfCredited = DB::table('wallet_ledger_entries')
                    ->join('wallet_accounts', 'wallet_accounts.id', '=', 'wallet_ledger_entries.wallet_account_id')
                    ->where('wallet_accounts.user_id', $locked->user_id)->where('wallet_accounts.asset_type', 'earnings')
                    ->where('wallet_ledger_entries.reference_type', 'admin_adjustment')->where('wallet_ledger_entries.direction', 'credit')
                    ->where('wallet_ledger_entries.admin_user_id', $actor->getKey())
                    ->where('wallet_ledger_entries.created_at', '>=', now()->subDays(90))
                    ->exists();
                if ($selfCredited) {
                    throw ValidationException::withMessages(['status' => 'You added to this host\'s earnings by hand recently, so another administrator must approve this withdrawal.']);
                }
                // The same rule for the insider path through her payers: coins credited by hand to someone who then paid her,
                // or a release of her earnings hold. With no other active approver the exception is audited.
                $conflicts = (int) $host->getKey() === (int) $withdrawal->user_id ? $preConflicts : $this->insiderConflicts($actor, (int) $host->getKey());
                if ($conflicts !== []) {
                    if ($hasOtherApprover()) {
                        throw ValidationException::withMessages(['status' => $conflicts[0]['message']]);
                    }
                    $dutyExceptions = array_column($conflicts, 'code');
                }
                // Where her earnings came from: any flag needs an audited acknowledgement.
                $panel ??= app(WithdrawalRiskPresenter::class)->panel((int) $host->getKey());
                $fundingFlags = $panel['flags'];
                if ($fundingFlags !== [] && ! $acknowledgeFundingRisk) {
                    throw ValidationException::withMessages(['acknowledge_funding_risk' => 'The funding-risk review shows warnings for this host ('.implode(' ', array_column($fundingFlags, 'text')).') Review them and confirm before approving.']);
                }
                // The confirmation covers the warnings the administrator saw: other warnings need a fresh review.
                if ($fundingFlags !== [] && ($seenFundingFlags === null || ! hash_equals($panel['flagsHash'], $seenFundingFlags))) {
                    throw ValidationException::withMessages(['acknowledge_funding_risk' => 'The funding-risk warnings for this host changed after you opened this page. Reload the page and review the current warnings before confirming.']);
                }
            }

            $before = ['status' => $locked->status];
            $locked->forceFill([
                'status' => $to,
                'reviewed_by_admin_id' => $actor->getKey(),
                'reviewed_at' => now(),
                'review_reason' => $reason,
                'host_message' => $to === 'rejected' ? $hostMessage : null,
            ])->save();
            WithdrawalStatusHistory::query()->create([
                'withdrawal_request_id' => $locked->getKey(),
                'admin_user_id' => $actor->getKey(),
                'from_status' => $before['status'],
                'to_status' => $to,
                'reason' => $reason,
            ]);
            if ($to === 'rejected') {
                app(HostWithdrawalService::class)->releaseReservation($locked);
            }
            app(AdminAuditService::class)->record(
                $request,
                'withdrawals.'.($to === 'approved' ? 'approved' : 'rejected'),
                'succeeded',
                $actor,
                WithdrawalRequest::class,
                $locked->getKey(),
                $reason,
                $before,
                ['status' => $to] + ($to === 'rejected' ? ['host_note' => $hostMessage] : []) + ($to === 'approved' ? ['referral_held_paise' => $referralHold['held'], 'referral_blocking_paise' => $referralHold['blocking']] : []) + ($verifierException ? ['separation_of_duties_exception' => 'verifier_is_only_active_approver'] : []) + ($dutyExceptions !== [] ? ['separation_of_duties_exceptions' => $dutyExceptions] : [])
                    + ($fundingFlags !== [] ? ['funding_risk_acknowledged' => true, 'funding_risk_flags' => array_map(static fn (array $flag): array => ['code' => $flag['code'], 'payer_user_id' => $flag['payerUserId']], $fundingFlags)] : [])
                    + ($payoutMismatch !== null ? ['payout_mismatch_acknowledged' => true, 'payout_mismatch_fields' => $payoutMismatch['fields']] : []),
            );

            return $locked;
        });

        $this->notifyHost($reviewed, $to);

        return $reviewed;
    }

    /**
     * Record the outcome of the manual transfer for an approved request: `completed` (paid, with the bank/UTR reference)
     * or `failed` (the transfer bounced; the held funds go back to the host's available balance). Only an approved request
     * can settle, once: the row is locked, the status moves away from `approved`, and the reference is unique, so a second
     * operator cannot record or pay the same request again.
     */
    public function settle(Request $request, AdminUser $actor, WithdrawalRequest $withdrawal, string $to, string $reason, ?string $settlementReference, ?string $hostMessage = null, bool $acknowledgeEarningsHold = false, ?string $expectedEarningsHeldAt = null, bool $acknowledgeReferralHold = false, ?int $expectedReferralHeldMinor = null, ?string $expectedReferralHoldIdsHash = null, bool $acknowledgeAgeHold = false, ?int $paymentProofId = null): WithdrawalRequest
    {
        if (! $actor->hasPermission('withdrawals.execute')) {
            abort(403);
        }
        if (! in_array($to, ['completed', 'failed'], true)) {
            throw ValidationException::withMessages(['status' => 'Unknown payout outcome.']);
        }
        // Fresh pending-dispute holds before the settle locks (same as approval): the expected-hold comparison below then sees them.
        if ($to === 'completed' && $withdrawal->user_id !== null) {
            $holds = app(ReferralEarningsHoldService::class);
            if (method_exists($holds, 'refreshPendingForHost')) {
                $holds->refreshPendingForHost((int) $withdrawal->user_id);
            }
        }
        $reference = $to === 'completed' ? trim((string) $settlementReference) : null;
        if ($to === 'completed' && $reference === '') {
            throw ValidationException::withMessages(['settlement_reference' => 'Enter the bank transfer (UTR) reference of the payout.']);
        }

        $settled = DB::transaction(function () use ($request, $actor, $withdrawal, $to, $reason, $reference, $hostMessage, $acknowledgeEarningsHold, $expectedEarningsHeldAt, $acknowledgeReferralHold, $expectedReferralHeldMinor, $expectedReferralHoldIdsHash, $acknowledgeAgeHold, $paymentProofId): WithdrawalRequest {
            $locked = WithdrawalRequest::query()->lockForUpdate()->findOrFail($withdrawal->getKey());
            if ($locked->status !== 'approved') {
                throw ValidationException::withMessages(['status' => 'Only an approved withdrawal that has not been settled yet can be marked paid or failed.']);
            }
            // Paid needs evidence: one of the proofs uploaded to this very request. Proofs are append-only.
            if ($to === 'completed' && ($paymentProofId === null || ! $locked->paymentProofs()->whereKey($paymentProofId)->exists())) {
                throw ValidationException::withMessages(['payment_proof_id' => 'Upload the payment proof before marking this payout paid.']);
            }
            // A hold may have been applied after approval: paying her anyway needs an explicit, audited confirmation.
            $heldAt = null;
            $holdReason = null;
            $ageHold = false;
            if ($to === 'completed') {
                $host = $locked->user_id !== null ? User::query()->lockForUpdate()->find($locked->user_id, ['id', 'earnings_held_at', 'earnings_hold_reason']) : null;
                // Recording a transfer that was already sent stays possible for an age-locked host, with an audited confirmation.
                if ($host !== null && $this->isAgeLocked($host)) {
                    if (! $acknowledgeAgeHold) {
                        throw ValidationException::withMessages(['acknowledge_age_hold' => 'This host is on an age compliance hold (date of birth not confirmed as 18+). Only if the transfer was already sent, confirm that to record it as paid.']);
                    }
                    $ageHold = true;
                }
                if ($host?->earnings_held_at !== null) {
                    if (! $acknowledgeEarningsHold) {
                        throw ValidationException::withMessages(['acknowledge_earnings_hold' => "This host's earnings are on hold (refund or chargeback review). Confirm that you reviewed the hold before marking this payout paid."]);
                    }
                    // The confirmation covers the hold the admin saw: a hold released and placed again meanwhile needs a fresh review.
                    if (! $this->sameInstant($expectedEarningsHeldAt, $host->earnings_held_at)) {
                        throw ValidationException::withMessages(['acknowledge_earnings_hold' => "This host's earnings hold changed after you opened this page. Reload the page and review the current hold before confirming."]);
                    }
                    $heldAt = $host->earnings_held_at->toISOString();
                    $holdReason = $host->earnings_hold_reason;
                }
            }
            // Referral-held earnings: paying more than the remaining balance would pay held paise. Needs an audited acknowledgement of the amount seen.
            $referralHold = ['held' => 0, 'blocking' => 0, 'referral_ids' => []];
            if ($to === 'completed' && $locked->user_id !== null) {
                $host = User::query()->find($locked->user_id);
                $referralHold = $host === null ? $referralHold : app(HostWithdrawalService::class)->referralHoldPosition($host, $locked);
                if ($referralHold['blocking'] > 0) {
                    if (! $acknowledgeReferralHold) {
                        throw ValidationException::withMessages(['acknowledge_referral_hold' => $this->referralBlockMessage($referralHold, true)]);
                    }
                    if ($expectedReferralHeldMinor !== $referralHold['held'] || $expectedReferralHoldIdsHash === null || ! hash_equals(self::holdIdsHash((int) $locked->user_id), $expectedReferralHoldIdsHash)) {
                        throw ValidationException::withMessages(['acknowledge_referral_hold' => 'The referral hold on this host changed after you opened this page. Reload the page and review the current hold before confirming.']);
                    }
                }
            }
            if ($reference !== null && WithdrawalRequest::query()->where('settlement_reference', $reference)->where('id', '!=', $locked->getKey())->exists()) {
                throw ValidationException::withMessages(['settlement_reference' => 'This payout reference is already recorded on another withdrawal.']);
            }

            $before = ['status' => $locked->status, 'settlement_reference' => $locked->settlement_reference] + ($heldAt !== null ? ['earnings_held_at' => $heldAt] : []);
            try {
                $locked->forceFill([
                    'status' => $to,
                    'settlement_reference' => $reference,
                    'completed_at' => $to === 'completed' ? now() : null,
                    'host_message' => $to === 'failed' ? $hostMessage : null,
                ] + ($to === 'completed' ? ['payment_proof_id' => $paymentProofId] : []))->save();
            } catch (UniqueConstraintViolationException) {
                // Another request recorded the same reference between the check above and this save.
                throw ValidationException::withMessages(['settlement_reference' => 'This payout reference is already recorded on another withdrawal.']);
            }
            WithdrawalStatusHistory::query()->create([
                'withdrawal_request_id' => $locked->getKey(),
                'admin_user_id' => $actor->getKey(),
                'from_status' => $before['status'],
                'to_status' => $to,
                'reason' => $reason,
            ]);
            if ($to === 'failed') {
                // The reservation was debited from her earnings wallet when she asked; a failed transfer gives it back (once).
                app(HostWithdrawalService::class)->releaseReservation($locked);
            }
            app(AdminAuditService::class)->record(
                $request,
                'withdrawals.'.($to === 'completed' ? 'paid' : 'payout_failed'),
                'succeeded',
                $actor,
                WithdrawalRequest::class,
                $locked->getKey(),
                $reason,
                $before,
                ['status' => $to, 'settlement_reference' => $reference] + ($to === 'completed' ? ['payment_proof_id' => $paymentProofId, 'net_payable_minor' => $locked->netPayableMinor(), 'service_fee_minor' => $locked->serviceFeeMinor()] : []) + ($to === 'failed' ? ['host_note' => $hostMessage] : []) + ($ageHold ? ['age_hold_acknowledged' => true] : []) + ($heldAt !== null ? ['earnings_hold_acknowledged' => true, 'earnings_held_at' => $heldAt, 'earnings_hold_reason' => $holdReason] : []) + ($to === 'completed' ? ['referral_held_paise' => $referralHold['held'], 'referral_blocking_paise' => $referralHold['blocking']] + ($referralHold['blocking'] > 0 ? ['referral_hold_acknowledged' => true] : []) : []),
            );

            return $locked;
        });

        $this->notifyHost($settled, $to);

        return $settled;
    }

    /**
     * Insider paths to a payout: the approver credited coins by hand to a member who paid this host (the payment within the last
     * 90 days and within 90 days after the credit), resolved a referral case that released holds on this host (90 days),
     * approved a referral reward whose referrer paid this host (90 days), or released this host's account-level earnings
     * hold (30 days).
     *
     * @return list<array{code: string, message: string}>
     */
    private function insiderConflicts(AdminUser $actor, int $hostId): array
    {
        $conflicts = [];
        $payers = null;
        $payerTotals = function () use (&$payers, $hostId): array {
            return $payers ??= app(WithdrawalRiskPresenter::class)->payerTotals($hostId, now()->subDays(90));
        };
        // A credit of the actor counts when a payment from that member to this host followed it within 90 days, and that payment
        // is itself within the last 90 days (so a credit up to 180 days ago can matter, an older one cannot).
        $credits = DB::table('wallet_ledger_entries as e')
            ->join('wallet_accounts as w', 'w.id', '=', 'e.wallet_account_id')
            ->where('w.asset_type', 'coins')->whereNotNull('w.user_id')->where('e.reference_type', 'admin_adjustment')->where('e.direction', 'credit')
            ->where('e.admin_user_id', $actor->getKey())->where('e.created_at', '>=', now()->subDays(180))
            ->get(['w.user_id as member', 'e.created_at'])->groupBy('member');
        if ($credits->isNotEmpty()) {
            $candidates = array_values(array_filter($credits->keys()->map(static fn ($id): int => (int) $id)->all(), fn (int $member): bool => isset($payerTotals()[$member])));
            $payments = $candidates === [] ? [] : app(WithdrawalRiskPresenter::class)->paymentTimes($hostId, now()->subDays(90), $candidates);
            foreach ($candidates as $member) {
                $followed = $credits[$member]->contains(function ($credit) use ($payments, $member): bool {
                    $from = Carbon::parse($credit->created_at);
                    $until = $from->copy()->addDays(90);

                    return collect($payments[$member] ?? [])->contains(static fn (string $at): bool => Carbon::parse($at)->gte($from) && Carbon::parse($at)->lte($until));
                });
                if ($followed) {
                    $conflicts[] = ['code' => 'admin_coin_credit_to_payer', 'message' => 'You added coins by hand to a member who later paid this host, so another administrator must approve this withdrawal.'];
                    break;
                }
            }
        }
        $since = now()->subDays(90);
        $released = DB::table('referral_earning_holds')->where('host_user_id', $hostId)->where('released_by_admin_id', $actor->getKey())->where('released_at', '>=', $since)->exists();
        if (! $released) {
            $rewardIds = DB::table('referral_earning_holds')->where('host_user_id', $hostId)->distinct()->limit(500)->pluck('referral_reward_id')->map(static fn ($id): string => (string) $id)->all();
            if ($rewardIds !== []) {
                $released = AdminAuditLog::query()->where('admin_user_id', $actor->getKey())->where('action', 'referrals.case.resolved')->where('result', 'succeeded')
                    ->where('subject_type', ReferralReward::class)->whereIn('subject_id', $rewardIds)->where('created_at', '>=', $since)->get(['after_values'])
                    ->contains(static fn (AdminAuditLog $log): bool => (int) ($log->after_values['released_paise'] ?? 0) > 0);
            }
        }
        if ($released) {
            $conflicts[] = ['code' => 'referral_case_release', 'message' => 'You resolved a referral case that released earnings held on this host, so another administrator must approve this withdrawal.'];
        }
        $approvedRewards = DB::table('referral_rewards')->where('approved_by_admin_id', $actor->getKey())->whereNotNull('credited_at')->where('credited_at', '>=', $since)->distinct()->pluck('referrer_user_id');
        if ($approvedRewards->isNotEmpty() && $approvedRewards->contains(fn ($referrer): bool => isset($payerTotals()[(int) $referrer]))) {
            $conflicts[] = ['code' => 'referral_reward_approved_for_payer', 'message' => 'You approved a referral reward for a member who paid this host, so another administrator must approve this withdrawal.'];
        }
        $holdReleased = AdminAuditLog::query()->where('admin_user_id', $actor->getKey())->where('action', 'users.earnings_hold_released')->where('result', 'succeeded')
            ->where('subject_type', User::class)->where('subject_id', (string) $hostId)->where('created_at', '>=', now()->subDays(30))->exists();
        if ($holdReleased) {
            $conflicts[] = ['code' => 'earnings_hold_release', 'message' => 'You released this host\'s earnings hold recently, so another administrator must approve this withdrawal.'];
        }

        return $conflicts;
    }

    /**
     * No payout to a host who fails the age rule (rejecting or failing the request still returns the money to her
     * balance). A locking read: it must not open the transaction's consistent snapshot before the wallet locks.
     *
     * @throws ValidationException
     */
    private function refuseAgeLocked(User $host): void
    {
        if ($this->isAgeLocked($host)) {
            throw ValidationException::withMessages(['status' => self::AGE_HOLD_MESSAGE]);
        }
    }

    private function isAgeLocked(User $host): bool
    {
        $host->setRelation('profile', $host->profile()->sharedLock()->first());

        return ! $host->meetsAgeRule();
    }

    /** @param array{held: int, blocking: int, referral_ids: list<int>} $position */
    private function referralBlockMessage(array $position, bool $paying = false): string
    {
        $money = static fn (int $paise): string => '₹'.number_format($paise / 100, 2);
        $cases = '#'.implode(', #', $position['referral_ids']);
        $base = $money($position['held'])." of this host's earnings is held for referral case(s) $cases; ";

        return $paying
            ? $base.$money($position['blocking']).' of it would be paid out. Confirm that you reviewed the referral hold, or resolve the case first.'
            : $base.'approving would pay '.$money($position['blocking']).' of it. Reject (the host can request a smaller amount) or resolve the case first.';
    }

    /** Hash of the ids of the host's active referral holds: the page shows it and a confirmation must carry it back. */
    public static function holdIdsHash(int $hostId): string
    {
        $ids = DB::table('referral_earning_holds')->where('host_user_id', $hostId)->where('status', 'active')->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        return hash('sha256', implode(',', $ids));
    }

    /** True when the hold time the admin page showed (ISO string) is the hold currently on the host row. */
    private function sameInstant(?string $expected, CarbonInterface $actual): bool
    {
        if ($expected === null || trim($expected) === '') {
            return false;
        }
        try {
            return Carbon::parse($expected)->getTimestamp() === $actual->getTimestamp();
        } catch (Throwable) {
            return false;
        }
    }

    /** After commit: a notification problem must not undo the review. The dedupe key keeps it once-only. */
    private function notifyHost(WithdrawalRequest $withdrawal, string $status): void
    {
        if ($withdrawal->user_id === null) {
            return;
        }

        // A paid notification names what was transferred (net of any fee); the other outcomes name the requested amount.
        $paise = $status === 'completed' ? $withdrawal->netPayableMinor() : $withdrawal->amount_minor;
        $amount = $withdrawal->currency.' '.intdiv($paise, 100).'.'.str_pad((string) ($paise % 100), 2, '0', STR_PAD_LEFT);

        try {
            app(AutomaticNotificationDispatcher::class)->send(
                AutomaticNotificationKeys::WITHDRAWAL_UPDATE,
                (int) $withdrawal->user_id,
                ['amount' => $amount, 'status' => self::STATUS_WORDS[$status] ?? $status],
                ['withdrawal_id' => $withdrawal->getKey(), 'link' => '/earnings'],
                'withdrawal:'.$withdrawal->getKey().':'.$status,
                null,
                false,
                'withdrawal.'.$status,
                [
                    'title' => 'notifications.withdrawal_'.self::NOTIFICATION_KEYS[$status].'.title',
                    'message' => 'notifications.withdrawal_'.self::NOTIFICATION_KEYS[$status].'.message',
                ],
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
