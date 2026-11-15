<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class UserProfileUpdateService
{
    /** @param array{name:string,account_type:?string,date_of_birth:?string,city:?string,occupation:?string,bio:?string} $attributes */
    public function update(Request $request, AdminUser $actor, User $user, array $attributes, string $reason, ?UploadedFile $profileImage = null): User
    {
        $newImagePath = $profileImage?->store('user-profile-images/'.$user->getKey(), 'local');
        if ($profileImage !== null && ! is_string($newImagePath)) {
            throw new RuntimeException('The profile image could not be stored.');
        }

        $oldImagePath = null;

        try {
            $updated = DB::transaction(function () use ($request, $actor, $user, $attributes, $reason, $newImagePath, &$oldImagePath): User {
                $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
                $oldImagePath = $locked->profile_image_path;
                $profile = UserProfile::query()->where('user_id', $locked->getKey())->lockForUpdate()->first()
                    ?? new UserProfile(['user_id' => $locked->getKey()]);

                $profileAttributes = array_intersect_key(
                    $attributes,
                    array_flip(['account_type', 'date_of_birth', 'city', 'occupation', 'bio']),
                );

                $before = ['name' => $locked->name];
                $after = ['name' => $attributes['name']];
                foreach ($profileAttributes as $field => $value) {
                    $current = $field === 'date_of_birth'
                        ? $profile->date_of_birth?->toDateString()
                        : $profile->getAttribute($field);
                    $next = $field === 'date_of_birth' && $value !== null
                        ? Carbon::parse($value)->toDateString()
                        : $value;
                    $before['profile.'.$field] = $current;
                    $after['profile.'.$field] = $next;
                }

                $changedFields = [];
                foreach ($after as $field => $value) {
                    if ($before[$field] !== $value) {
                        $changedFields[] = $field;
                    }
                }

                if ($newImagePath !== null) {
                    $changedFields[] = 'profile_image';
                }

                if ($changedFields === []) {
                    throw ValidationException::withMessages(['name' => 'No changes were made.']);
                }

                $locked->forceFill([
                    'name' => $attributes['name'],
                    'profile_image_path' => $newImagePath ?? $locked->profile_image_path,
                ])->save();
                if ($profileAttributes !== []) {
                    $profile->forceFill($profileAttributes)->save();
                }

                app(AdminAuditService::class)->record(
                    $request,
                    'users.updated',
                    'succeeded',
                    $actor,
                    User::class,
                    $locked->getKey(),
                    $reason,
                    null,
                    ['changed_fields' => $changedFields],
                );

                return $locked;
            });
        } catch (Throwable $exception) {
            if ($newImagePath !== null) {
                $this->deleteImage($newImagePath, $user->getKey(), 'rollback');
            }

            throw $exception;
        }

        if ($newImagePath !== null && $oldImagePath !== null && $newImagePath !== $oldImagePath) {
            $this->deleteImage($oldImagePath, $user->getKey(), 'replacement');
        }

        return $updated;
    }

    private function deleteImage(string $path, int $userId, string $context): void
    {
        if (! str_starts_with($path, 'user-profile-images/'.$userId.'/')) {
            Log::warning('User profile image cleanup skipped for an unexpected path.', [
                'user_id' => $userId,
                'context' => $context,
            ]);

            return;
        }

        try {
            if (Storage::disk('local')->delete($path)) {
                return;
            }
        } catch (Throwable $exception) {
            Log::warning('User profile image cleanup failed.', [
                'user_id' => $userId,
                'context' => $context,
                'exception' => $exception::class,
            ]);

            return;
        }

        Log::warning('User profile image cleanup failed.', [
            'user_id' => $userId,
            'context' => $context,
        ]);
    }
}
