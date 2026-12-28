<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Website\Account;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Website\Account\ConfirmDeletionRequest;
use App\Http\Requests\Api\Website\Account\RequestDeletionOtpRequest;
use App\Services\Account\AccountAlreadyClosed;
use App\Services\Account\AccountDeletionService;
use App\Services\Auth\OtpChallengeService;
use App\Services\Auth\SmsOtpNotConfigured;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/** Signed-out account deletion: the member proves the account phone by SMS code, then the same closing as in the app runs. */
final class WebsiteAccountDeletionController extends Controller
{
    public function requestOtp(RequestDeletionOtpRequest $request, OtpChallengeService $otp): JsonResponse
    {
        try {
            $challengeId = $otp->requestDeletionOtp($request->validated('phone'));
        } catch (SmsOtpNotConfigured) {
            return response()->json(['message' => __('errors.auth.otp_unavailable')], 503);
        }

        // Identical for a number with an account and one without.
        return response()->json([
            'challenge_id' => $challengeId,
            'message' => __('safety.delete_account.website_code_sent'),
        ]);
    }

    public function confirm(ConfirmDeletionRequest $request, OtpChallengeService $otp, AccountDeletionService $deletion): JsonResponse
    {
        $data = $request->validated();
        $user = $otp->verifyDeletionOtp($data['phone'], $data['challenge_id'], $data['otp']);

        if (! in_array($user->status, AccountDeletionService::DELETABLE_STATUSES, true)) {
            return response()->json(['already_closed' => true, 'message' => __('safety.delete_account.website_already_closed')]);
        }

        try {
            $deletion->close($user, (string) ($data['reason'] ?? ''), 'website');
        } catch (ValidationException $exception) {
            $otp->reopenDeletionChallenge($data['challenge_id']);

            throw $exception;
        } catch (AccountAlreadyClosed) {
            // A concurrent confirmation (another code, or the app) closed it between the check above and the lock.
            return response()->json(['already_closed' => true, 'message' => __('safety.delete_account.website_already_closed')]);
        }

        return response()->json([
            'message' => __('safety.delete_account.closed'),
            'closed_at' => now()->toISOString(),
            'erasure' => 'scheduled',
        ]);
    }
}
