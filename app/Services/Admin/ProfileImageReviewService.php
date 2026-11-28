<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class ProfileImageReviewService
{
    public function decide(Request $request, AdminUser $actor, User $user, string $decision, string $reason): User
    {
        $oldImagePath = null;
        $pendingImagePath = null;
        $updated = DB::transaction(function () use ($request, $actor, $user, $decision, $reason, &$oldImagePath, &$pendingImagePath): User {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $pendingImagePath = $locked->pending_profile_image_path;
            if (! is_string($pendingImagePath) || ! str_starts_with($pendingImagePath, 'user-profile-images/'.$locked->getKey().'/submissions/')) {
                throw ValidationException::withMessages(['decision' => 'This profile photo is no longer waiting for review.']);
            }

            $now = now('UTC');
            $attributes = [
                'pending_profile_image_path' => null,
                'profile_image_moderation_status' => $decision,
                'profile_image_moderation_reason' => $reason,
                'profile_image_reviewed_at' => $now,
                'profile_image_reviewed_by' => $actor->getKey(),
            ];
            if ($decision === 'approved') {
                $oldImagePath = $locked->profile_image_path;
                $attributes['profile_image_path'] = $pendingImagePath;
            }

            $locked->forceFill($attributes)->save();
            app(AdminAuditService::class)->record(
                $request,
                'users.profile_image_'.$decision,
                'succeeded',
                $actor,
                User::class,
                $locked->getKey(),
                $reason,
                ['profile_image_moderation_status' => 'pending'],
                ['profile_image_moderation_status' => $decision],
            );

            return $locked;
        });

        if ($decision === 'approved' && $oldImagePath !== null && $oldImagePath !== $pendingImagePath) {
            $this->deleteOwnedImage($oldImagePath, (int) $user->getKey());
        } elseif ($decision === 'rejected' && $pendingImagePath !== null) {
            Storage::disk('local')->delete($pendingImagePath);
        }

        return $updated->fresh() ?? $updated;
    }

    private function deleteOwnedImage(string $path, int $userId): void
    {
        if (str_starts_with($path, 'user-profile-images/'.$userId.'/')) {
            Storage::disk('local')->delete($path);
        }
    }
}
