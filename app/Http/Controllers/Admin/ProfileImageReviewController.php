<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\RefusesDeletedMembers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReviewProfileImageRequest;
use App\Models\User;
use App\Services\Admin\ProfileImageReviewService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class ProfileImageReviewController extends Controller
{
    use RefusesDeletedMembers;

    public function index(Request $request): Response
    {
        $submissions = User::query()
            ->whereNotNull('pending_profile_image_path')
            ->orderBy('profile_image_submitted_at')
            ->orderBy('id')
            ->paginate(20)
            ->through(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'submittedAt' => $user->profile_image_submitted_at?->toISOString(),
                'mediaUrl' => route('admin.profile-image-reviews.media', $user),
            ]);

        return Inertia::render('Admin/ProfileImages/Review', ['submissions' => $submissions]);
    }

    public function media(Request $request, User $user): BinaryFileResponse
    {
        $path = $user->pending_profile_image_path;
        abort_unless(is_string($path) && str_starts_with($path, 'user-profile-images/'.$user->getKey().'/submissions/'), 404);
        abort_unless(Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function update(ReviewProfileImageRequest $request, User $user, ProfileImageReviewService $review): RedirectResponse
    {
        $this->refuseDeleted($user);
        $review->decide(
            $request,
            $request->user('admin'),
            $user,
            $request->string('decision')->toString(),
            $request->string('reason')->trim()->toString(),
        );

        return back()->with('success', $request->string('decision')->toString() === 'approved'
            ? 'Profile photo approved and published.'
            : 'Profile photo rejected; the existing approved photo remains active.');
    }
}
