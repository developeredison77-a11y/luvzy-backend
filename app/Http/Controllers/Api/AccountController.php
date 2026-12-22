<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Account\RequestAccountDeletionRequest;
use App\Services\Account\AccountAlreadyClosed;
use App\Services\Account\AccountDeletionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

final class AccountController extends Controller
{
    /**
     * Close the member's account. Nothing is deleted: the account moves to the existing `suspended`
     * status, financial and call history stay intact, and an administrator can restore it from the Users page.
     * Legacy password sign-in refuses a non-active member. OTP sign-in still succeeds, but reaches only the
     * Deactivated Account page (a lock session, see MemberAccountLock) where she can contact support.
     */
    public function requestDeletion(RequestAccountDeletionRequest $request, AccountDeletionService $deletion): JsonResponse
    {
        $user = $request->user();

        try {
            $deletion->close($user, (string) $request->validated('reason', ''), 'app');
        } catch (AccountAlreadyClosed) {
            // A concurrent closing won: the in-app contract stays the 403 it always was.
            abort(403);
        }

        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json([
            'message' => __('safety.delete_account.closed'),
            'data' => ['closed_at' => now()->toISOString()],
        ]);
    }
}
