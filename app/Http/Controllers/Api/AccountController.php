<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Account\RequestAccountDeletionRequest;
use App\Models\CallSession;
use App\Models\User;
use App\Models\UserStatusHistory;
use App\Models\WithdrawalRequest;
use App\Services\Calls\CallService;
use App\Services\HostWithdrawalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AccountController extends Controller
{
    /**
     * Close the member's account. Nothing is deleted: the account moves to the existing `suspended`
     * status (which every sign-in path already refuses), financial and call history stay intact, and
     * an administrator can restore it from the Users page.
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

        $this->endAllSessions($request, $user);

        return response()->json([
            'message' => __('safety.delete_account.closed'),
            'data' => ['closed_at' => now()->toISOString()],
        ]);
    }

    private function endAllSessions(RequestAccountDeletionRequest $request, User $user): void
    {
        $user->tokens()->delete();

        if (config('session.driver') === 'database') {
            DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->getKey())->delete();
        }

        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }
}
