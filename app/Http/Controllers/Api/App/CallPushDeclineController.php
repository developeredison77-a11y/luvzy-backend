<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\CallSession;
use App\Models\User;
use App\Services\Calls\CallService;
use Illuminate\Http\JsonResponse;

/**
 * Decline from the lock-screen notification while the app process is dead. No bearer token: the signed, short-lived URL
 * (valid until the ring deadline) carries the authority and names the callee. Idempotent: a repeat on a rejected call is
 * 200; a call that was answered, cancelled, ended or missed answers 409 (CallException) and is left untouched.
 */
final class CallPushDeclineController extends Controller
{
    public function __invoke(CallService $calls, CallSession $call, User $user): JsonResponse
    {
        $calls->reject($user, $call);

        return response()->json(['data' => ['status' => CallSession::STATUS_REJECTED]])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
