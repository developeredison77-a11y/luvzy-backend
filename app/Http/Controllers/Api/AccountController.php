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
     * Delete the member's account: immediate and permanent. Personal data is erased right after (see
     * AccountDeletionService); financial records are kept. A suspended member can delete too.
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
            'data' => ['closed_at' => now()->toISOString(), 'erasure' => 'scheduled'],
        ]);
    }
}
