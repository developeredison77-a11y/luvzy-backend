<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WithdrawalRequest;
use App\Models\WithdrawalStatusHistory;
use App\Services\HostWithdrawalService;
use App\Services\Notifications\MemberNotificationService;
use App\Services\Wallet\CallEarningsReceivableService;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

final class WithdrawalReviewService
{
    public function transition(Request $request, AdminUser $actor, WithdrawalRequest $withdrawal, string $to, string $reason): WithdrawalRequest
    {
        if ($to === 'approved' && ! $actor->hasPermission('withdrawals.approve')) {
            abort(403);
        }

        $reviewed = DB::transaction(function () use ($request, $actor, $withdrawal, $to, $reason): WithdrawalRequest {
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
                ['status' => $to],
            );

            return $locked;
        });

        $this->notifyHost($reviewed, $to);

        return $reviewed;
    }

    /** After commit: a notification problem must not undo the review. The dedupe key keeps it once-only. */
    private function notifyHost(WithdrawalRequest $withdrawal, string $status): void
    {
        if ($withdrawal->user_id === null) {
            return;
        }

        $amount = $withdrawal->currency.' '.intdiv($withdrawal->amount_minor, 100).'.'.str_pad((string) ($withdrawal->amount_minor % 100), 2, '0', STR_PAD_LEFT);

        try {
            app(MemberNotificationService::class)->notifyKey(
                (int) $withdrawal->user_id,
                $status === 'approved' ? 'notifications.withdrawal_approved.title' : 'notifications.withdrawal_rejected.title',
                $status === 'approved' ? 'notifications.withdrawal_approved.message' : 'notifications.withdrawal_rejected.message',
                ['amount' => $amount],
                'withdrawal.'.$status,
                ['withdrawal_id' => $withdrawal->getKey()],
                'withdrawal:'.$withdrawal->getKey().':'.$status,
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
