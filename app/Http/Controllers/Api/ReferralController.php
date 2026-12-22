<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ReferralSummaryRequest;
use App\Services\Referrals\ReferralSummaryPresenter;
use Illuminate\Http\JsonResponse;

/** A boy's referral code, share link, QR and progress. Girls have no referral programme. */
final class ReferralController extends Controller
{
    public function __construct(private readonly ReferralSummaryPresenter $summary) {}

    public function show(ReferralSummaryRequest $request): JsonResponse
    {
        $user = $request->user();
        $user->loadMissing('profile');
        if ($user->profile?->account_type !== 'boy') {
            return response()->json(['message' => __('errors.referrals.boys_only')], 403);
        }

        return response()->json($this->summary->forMember($user, (int) $request->validated('page', 1)));
    }
}
