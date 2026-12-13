<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\HostPayoutAccount;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WithdrawalRequest;
use App\Models\WithdrawalStatusHistory;
use App\Services\HostWithdrawalService;
use App\Services\Notifications\AutomaticNotificationDispatcher;
use App\Services\Notifications\AutomaticNotificationKeys;
use App\Services\Wallet\CallEarningsReceivableService;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

final class WithdrawalReviewService
{
    /** Human wording of each status in the inbox text. */
    private const STATUS_WORDS = ['approved' => 'approved', 'rejected' => 'rejected', 'completed' => 'completed', 'failed' => 'failed'];

    private const NOTIFICATION_KEYS = ['approved' => 'approved', 'rejected' => 'rejected', 'completed' => 'paid', 'failed' => 'failed'];

    public function transition(Request $request, AdminUser $actor, WithdrawalRequest $withdrawal, string $to, string $reason): WithdrawalRequest
    {
        if ($to === 'approved' && ! $actor->hasPermission('withdrawals.approve')) {
            abort(403);
        }

        $reviewed = DB::transaction(function () use ($request, $actor, $withdrawal, $to, $reason): WithdrawalRequest {
            $verifierException = false;
            $locked = WithdrawalRequest::query()->lockForUpdate()->findOrFail($withdrawal->getKey());
            if ($locked->status !== 'pending' || ! in_array($to, ['approved', 'rejected'], true)) {
                throw ValidationException::withMessages(['status' => 'This withdrawal request cannot transition from its current status.']);
            }
            if ($to === 'approved') {
                $host = User::query()->lockForUpdate()->find($locked->user_id);
                // A refunded or charged-back payment paid this host: release the hold on her account first.
                if ($host?->earnings_held_at !== null) {
                    throw ValidationException::withMessages(['status' => 'This host\'s earnings are on hold for a payment review. Release the hold on her account before approving.']);
                }
                // The host or her bank details may have changed since she asked: a suspended host, or an account whose
                // verification was withdrawn or reset by a details change, is not paid.
                if ($host !== null && $host->status !== 'active') {
                    throw ValidationException::withMessages(['status' => 'This host account is not active. Restore it before approving a withdrawal.']);
                }
                $payoutAccount = $locked->payout_account_id !== null ? HostPayoutAccount::query()->lockForUpdate()->find($locked->payout_account_id) : null;
                if ($payoutAccount !== null && $payoutAccount->verification_status !== 'verified') {
                    throw ValidationException::withMessages(['status' => 'The payout account is no longer verified. Verify it again before approving a withdrawal.']);
                }
                // Separation of duties: the admin who verified the bank account cannot also approve paying it, unless
                // no other active admin can approve withdrawals (then the exception is written to the audit log).
                $verifierException = false;
                if ($payoutAccount !== null && (int) $payoutAccount->verified_by_admin_id === (int) $actor->getKey()) {
                    $others = AdminUser::query()->where('is_active', true)->whereKeyNot($actor->getKey())->get()->contains(fn (AdminUser $admin): bool => $admin->hasPermission('withdrawals.approve'));
                    if ($others) {
                        throw ValidationException::withMessages(['status' => 'You verified this payout account, so another administrator must approve this withdrawal.']);
                    }
                    $verifierException = true;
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
            }

            $before = ['status' => $locked->status];
            $locked->forceFill([
                'status' => $to,
                'reviewed_by_admin_id' => $actor->getKey(),
                'reviewed_at' => now(),
                'review_reason' => $reason,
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
                ['status' => $to] + ($verifierException ? ['separation_of_duties_exception' => 'verifier_is_only_active_approver'] : []),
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
    public function settle(Request $request, AdminUser $actor, WithdrawalRequest $withdrawal, string $to, string $reason, ?string $settlementReference): WithdrawalRequest
    {
        if (! $actor->hasPermission('withdrawals.approve')) {
            abort(403);
        }
        if (! in_array($to, ['completed', 'failed'], true)) {
            throw ValidationException::withMessages(['status' => 'Unknown payout outcome.']);
        }
        $reference = $to === 'completed' ? trim((string) $settlementReference) : null;
        if ($to === 'completed' && $reference === '') {
            throw ValidationException::withMessages(['settlement_reference' => 'Enter the bank transfer (UTR) reference of the payout.']);
        }

        $settled = DB::transaction(function () use ($request, $actor, $withdrawal, $to, $reason, $reference): WithdrawalRequest {
            $locked = WithdrawalRequest::query()->lockForUpdate()->findOrFail($withdrawal->getKey());
            if ($locked->status !== 'approved') {
                throw ValidationException::withMessages(['status' => 'Only an approved withdrawal that has not been settled yet can be marked paid or failed.']);
            }
            if ($reference !== null && WithdrawalRequest::query()->where('settlement_reference', $reference)->where('id', '!=', $locked->getKey())->exists()) {
                throw ValidationException::withMessages(['settlement_reference' => 'This payout reference is already recorded on another withdrawal.']);
            }

            $before = ['status' => $locked->status, 'settlement_reference' => $locked->settlement_reference];
            try {
                $locked->forceFill([
                    'status' => $to,
                    'settlement_reference' => $reference,
                    'completed_at' => $to === 'completed' ? now() : null,
                ])->save();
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
                ['status' => $to, 'settlement_reference' => $reference],
            );

            return $locked;
        });

        $this->notifyHost($settled, $to);

        return $settled;
    }

    /** After commit: a notification problem must not undo the review. The dedupe key keeps it once-only. */
    private function notifyHost(WithdrawalRequest $withdrawal, string $status): void
    {
        if ($withdrawal->user_id === null) {
            return;
        }

        $amount = $withdrawal->currency.' '.intdiv($withdrawal->amount_minor, 100).'.'.str_pad((string) ($withdrawal->amount_minor % 100), 2, '0', STR_PAD_LEFT);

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
