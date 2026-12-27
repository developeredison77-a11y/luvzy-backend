<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Website;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Website\Home\UploadProfileImageRequest;
use App\Services\ProfileImageSubmissionService;
use App\Services\Stories\StoryUploadLimits;
use App\Support\MemberPhoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ProfileImageController extends Controller
{
    public function status(Request $request, StoryUploadLimits $limits): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->status === 'active', 403);

        return response()->json([
            'status' => $user->profile_image_moderation_status,
            'reason' => $user->profile_image_moderation_reason,
            'submitted_at' => $user->profile_image_submitted_at?->toISOString(),
            'reviewed_at' => $user->profile_image_reviewed_at?->toISOString(),
            'photo' => MemberPhoto::url($user),
            'upload_limits' => $limits->uploadLimits(),
        ]);
    }

    public function store(UploadProfileImageRequest $request, ProfileImageSubmissionService $submissions): JsonResponse
    {
        $result = $submissions->submit($request->user(), $request->file('profile_image'));

        return response()->json($result, $result['status'] === 'pending' ? 202 : 200);
    }
}
