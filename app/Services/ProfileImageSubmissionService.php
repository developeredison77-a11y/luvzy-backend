<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\StorySetting;
use App\Models\User;
use App\Services\Media\MediaMetadataStripper;
use App\Support\MemberPhotoVariants;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ProfileImageSubmissionService
{
    /** @return array{status:string,message:string} */
    public function submit(User $user, UploadedFile $image): array
    {
        // Profile photos are re-encoded without EXIF/GPS and other metadata; failure rejects the upload (422).
        $clean = app(MediaMetadataStripper::class)->image($image->getPathname(), 'profile_image');
        try {
            $path = Storage::disk('local')->putFileAs(
                'user-profile-images/'.$user->getKey().'/submissions',
                $clean->file(),
                Str::random(40).'.'.$clean->extension,
            );
        } finally {
            $clean->discard();
        }
        if (! is_string($path)) {
            throw new \RuntimeException('The profile image could not be stored.');
        }

        $oldImagePath = null;
        try {
            $status = DB::transaction(function () use ($user, $path, &$oldImagePath): string {
                $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
                if ($locked->pending_profile_image_path !== null) {
                    throw ValidationException::withMessages(['profile_image' => __('errors.profile.image_pending_review')]);
                }

                $now = now('UTC');
                $reviewRequired = StorySetting::current()->media_review_required;
                $attributes = [
                    'profile_image_moderation_status' => $reviewRequired ? 'pending' : 'approved',
                    'profile_image_moderation_reason' => null,
                    'profile_image_submitted_at' => $now,
                    'profile_image_reviewed_at' => $reviewRequired ? null : $now,
                    'profile_image_reviewed_by' => null,
                ];

                if ($reviewRequired) {
                    $attributes['pending_profile_image_path'] = $path;
                } else {
                    $oldImagePath = $locked->profile_image_path;
                    $attributes['profile_image_path'] = $path;
                }

                $locked->forceFill($attributes)->save();

                return $reviewRequired ? 'pending' : 'approved';
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);
            MemberPhotoVariants::delete($path);
            throw $exception;
        }

        if ($oldImagePath !== null && $oldImagePath !== $path) {
            $this->deleteOwnedImage($oldImagePath, (int) $user->getKey());
        }

        return [
            'status' => $status,
            'message' => $status === 'pending'
                ? __('profile.image.submitted_pending')
                : __('profile.image.updated'),
        ];
    }

    private function deleteOwnedImage(string $path, int $userId): void
    {
        if (str_starts_with($path, 'user-profile-images/'.$userId.'/')) {
            Storage::disk('local')->delete($path);
            MemberPhotoVariants::delete($path);
        }
    }
}
