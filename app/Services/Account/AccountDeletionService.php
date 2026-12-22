<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Events\MemberSessionEnded;
use App\Models\CallSession;
use App\Models\User;
use App\Models\UserStatusHistory;
use App\Models\WithdrawalRequest;
use App\Services\Admin\AdminMemberPageUpdates;
use App\Services\Auth\MemberSessionTerminator;
use App\Services\Calls\CallService;
use App\Services\HostWithdrawalService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Closes a member's account on her own request, from the app (`app`) or from the signed-out website page (`website`,
 * proven by an SMS code). Nothing is deleted: the account moves to the existing `suspended` status, financial and call
 * history stay intact, and an administrator can restore it from the Users page. Ending the web session of the current
 * request is the caller's job (only the in-app caller has one).
 */
final class AccountDeletionService
{
    public function __construct(private readonly CallService $calls) {}

    /**
     * @throws ValidationException when a call is in progress or a withdrawal is pending (field `account`)
     * @throws AccountAlreadyClosed when the account is not active (checked under the row lock)
     */
    public function close(User $user, string $reason, string $source): void
    {
        $reason = trim(strip_tags($reason));

        // Settle expired rings / lost connections first so a stale "ringing" row cannot block closing.
        $this->calls->history($user, 1);

        DB::transaction(function () use ($user, $reason): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            if ($locked->status !== 'active') {
                throw new AccountAlreadyClosed;
            }

            $inCall = CallSession::query()
                ->whereIn('status', CallSession::ACTIVE_STATUSES)
                ->where(fn ($query) => $query->where('caller_id', $locked->getKey())->orWhere('callee_id', $locked->getKey()))
                ->exists();
            if ($inCall) {
                throw ValidationException::withMessages(['account' => __('errors.account.close_in_call')]);
            }

            $pendingWithdrawal = WithdrawalRequest::query()
                ->where('user_id', $locked->getKey())
                ->whereIn('status', HostWithdrawalService::RESERVED_STATUSES)
                ->exists();
            if ($pendingWithdrawal) {
                throw ValidationException::withMessages(['account' => __('errors.account.close_withdrawal_pending')]);
            }

            $locked->forceFill(['status' => 'suspended'])->save();
            UserStatusHistory::query()->create([
                'user_id' => $locked->getKey(),
                'admin_user_id' => null,
                'from_status' => 'active',
                'to_status' => 'suspended',
                'reason' => 'Member requested account deletion'.($reason === '' ? '.' : ': '.$reason),
            ]);
        });

        Log::info('Member account closed on request.', ['user_id' => $user->getKey(), 'source' => $source]);

        // Members of the other role must stop seeing this member at once. A realtime failure must not leave the closed account signed in.
        try {
            $user->loadMissing('profile');
            $type = $user->profile?->account_type;
            app(AdminMemberPageUpdates::class)->broadcastForAccountTypes($type, $type);
        } catch (Throwable $exception) {
            report($exception);
        }

        // The closing already told the other role's pages (above), so going offline does not repeat that hint.
        app(MemberSessionTerminator::class)->revoke($user, announceToAudience: false);

        // Other open devices get the realtime sign-out and any live call is ended. defer() runs this at request
        // termination (after the response under FPM). The deleting client also receives the push and ignores it.
        defer(static fn () => app(MemberSessionTerminator::class)->terminateAfterCommit($user, MemberSessionEnded::CODE_ACCOUNT_INACTIVE));
    }
}
