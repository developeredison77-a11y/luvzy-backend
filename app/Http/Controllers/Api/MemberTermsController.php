<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Legal\AcceptMemberTermsRequest;
use App\Services\Legal\MemberTermsService;
use Illuminate\Http\JsonResponse;

final class MemberTermsController extends Controller
{
    /** Records the signed-in member's acceptance of the current Terms of Service and Community Guidelines (idempotent). */
    public function accept(AcceptMemberTermsRequest $request, MemberTermsService $terms): JsonResponse
    {
        $user = $request->user();
        if (! $terms->isCurrent((string) $request->validated('terms_of_service_version'), (string) $request->validated('community_guidelines_version'))) {
            return response()->json([
                'code' => 'terms_outdated',
                'message' => __('legal.member_terms.outdated'),
                'member_terms' => $terms->status($user),
            ], 422);
        }
        $terms->record($user, $request);

        return response()->json(['member_terms' => $terms->status($user)]);
    }
}
