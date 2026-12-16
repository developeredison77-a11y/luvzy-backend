<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Events\MemberSessionEnded;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Account\RequestAccountDeletionRequest;
use App\Models\CallSession;
use App\Models\User;
use App\Models\UserStatusHistory;
use App\Models\WithdrawalRequest;
use App\Services\Admin\AdminMemberPageUpdates;
use App\Services\Auth\MemberSessionTerminator;
use App\Services\Calls\CallService;
use App\Services\HostWithdrawalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

use function Illuminate\Support\defer;

final class AccountController extends Controller
{
    /**
     * Close the member's account. Nothing is deleted: the account moves to the existing `suspended`
     * status, financial and call history stay intact, and an administrator can restore it from the Users page.
     * Legacy password sign-in refuses a non-active member. OTP sign-in still succeeds, but reaches only the
     * Deactivated Account page (a lock session, see MemberAccountLock) where she can contact support.
     */
    public function requestDeletion(RequestAccountDeletionRequest $request, CallService $calls): JsonResponse
    {
        $user = $request->user();
        $reason = trim(strip_tags((string) $request->validated('reason', '')));

        // Settle expired rings / lost connections first so a stale "ringing" row cannot block closing.
        $calls->history($user, 1);

        DB::transaction(function () use ($user, $reason): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            abort_unless($locked->status === 'active', 403);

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

        // Members of the other role must stop seeing this member at once. A realtime failure must not leave the closed account signed in.
        try {
            $user->loadMissing('profile');
            $type = $user->profile?->account_type;
            app(AdminMemberPageUpdates::class)->broadcastForAccountTypes($type, $type);
        } catch (Throwable $exception) {
            report($exception);
        }

        $this->endAllSessions($request, $user);

        // Other open devices get the realtime sign-out and any live call is ended. defer() runs this at request
        // termination (after the response under FPM). The deleting client also receives the push and ignores it.
        defer(static fn () => app(MemberSessionTerminator::class)->terminateAfterCommit($user, MemberSessionEnded::CODE_ACCOUNT_INACTIVE));

        return response()->json([
            'message' => __('safety.delete_account.closed'),
            'data' => ['closed_at' => now()->toISOString()],
        ]);
    }

    private function endAllSessions(RequestAccountDeletionRequest $request, User $user): void
    {
        // The closing already told the other role's pages (above), so going offline does not repeat that hint.
        app(MemberSessionTerminator::class)->revoke($user, announceToAudience: false);

        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }
}
