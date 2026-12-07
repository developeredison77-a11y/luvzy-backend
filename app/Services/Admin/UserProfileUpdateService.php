<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Events\MemberPageUpdated;
use App\Models\AdminUser;
use App\Models\HostCallPlan;
use App\Models\HostCallPlanSelection;
use App\Models\HostCallPlanSetting;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Media\MediaMetadataStripper;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class UserProfileUpdateService
{
    /** @param array{name:string,host_call_plan_id?:int|null,video_call_enabled?:bool,audio_call_enabled?:bool,chat_enabled?:bool,is_paid_host:bool,account_type:?string,date_of_birth:?string,city:?string,occupation:?string,bio:?string} $attributes */
    /** `$allowUnchanged`: no profile field changed is not an error (the edit form only moved the member's listing position). */
    public function update(Request $request, AdminUser $actor, User $user, array $attributes, string $reason, ?UploadedFile $profileImage = null, bool $allowUnchanged = false): User
    {
        $newImagePath = null;
        if ($profileImage !== null) {
            // Same as member uploads: re-encode without EXIF/GPS and other metadata; failure rejects with a 422.
            $clean = app(MediaMetadataStripper::class)->image($profileImage->getPathname(), 'profile_image');
            try {
                $newImagePath = Storage::disk('local')->putFileAs('user-profile-images/'.$user->getKey(), $clean->file(), Str::random(40).'.'.$clean->extension);
            } finally {
                $clean->discard();
            }
            if (! is_string($newImagePath)) {
                throw new RuntimeException('The profile image could not be stored.');
            }
        }

        $oldImagePath = null;
        $oldPendingImagePath = null;

        try {
            $updated = DB::transaction(function () use ($request, $actor, $user, $attributes, $reason, $newImagePath, $allowUnchanged, &$oldImagePath, &$oldPendingImagePath): User {
                $locked = User::query()->with('hostCallPlan')->lockForUpdate()->findOrFail($user->getKey());
                $oldImagePath = $locked->profile_image_path;
                $oldPendingImagePath = $newImagePath !== null ? $locked->pending_profile_image_path : null;
                $profile = UserProfile::query()->where('user_id', $locked->getKey())->lockForUpdate()->first()
                    ?? new UserProfile(['user_id' => $locked->getKey()]);
                $previousAccountType = $profile->account_type;
                $isPaidHost = (bool) ($attributes['is_paid_host'] ?? $locked->is_paid_host);
                $nextPhoneNumber = array_key_exists('phone_number', $attributes)
                    ? ($attributes['phone_number'] === '' ? null : $attributes['phone_number'])
                    : $locked->phone_number;
                $phoneChanged = $locked->phone_number !== $nextPhoneNumber;

                $profileAttributes = array_intersect_key(
                    $attributes,
                    array_flip(['account_type', 'date_of_birth', 'city', 'occupation', 'bio']),
                );
                $accountType = strtolower(trim((string) ($profileAttributes['account_type'] ?? $profile->account_type)));
                // A boy or girl without a city is invisible to girls and blocked from Spotlight, so it can never be saved blank.
                $resultingCity = array_key_exists('city', $profileAttributes) ? $profileAttributes['city'] : $profile->city;
                if (in_array($accountType, ['boy', 'girl'], true) && UserProfile::normalizeCity($resultingCity === null ? null : (string) $resultingCity) === null) {
                    throw ValidationException::withMessages(['city' => 'City is required for member accounts.']);
                }
                if ($isPaidHost && $accountType !== 'girl') {
                    throw ValidationException::withMessages(['is_paid_host' => 'Only female community host accounts can be designated as paid hosts.']);
                }

                $requestedPlanId = array_key_exists('host_call_plan_id', $attributes)
                    ? ($attributes['host_call_plan_id'] === null ? null : (int) $attributes['host_call_plan_id'])
                    : ($locked->host_call_plan_id === null ? null : (int) $locked->host_call_plan_id);
                if ($requestedPlanId !== null && $accountType !== 'girl') {
                    throw ValidationException::withMessages(['host_call_plan_id' => 'Host plans can only be assigned to girl accounts.']);
                }

                // A switch the admin did not send keeps its stored value (the member may have changed it since the form loaded).
                $communication = [];
                foreach (['video_call_enabled', 'audio_call_enabled', 'chat_enabled'] as $flag) {
                    $communication[$flag] = array_key_exists($flag, $attributes) ? (bool) $attributes[$flag] : (bool) $locked->{$flag};
                }
                $submittedCommunication = array_intersect_key($attributes, $communication) !== [];
                $becomesGirl = $accountType === 'girl' && strtolower(trim((string) $previousAccountType)) !== 'girl';
                if ($accountType === 'girl' && ! in_array(true, $communication, true) && ($submittedCommunication || $becomesGirl)) {
                    throw ValidationException::withMessages(['communication' => 'Keep at least one of video calls, audio calls or chat turned on.']);
                }

                $plan = null;
                if ($requestedPlanId !== null || $isPaidHost) {
                    // Catalog mutations lock settings before plans; keep one lock order
                    // so plan assignment serializes with price/default/deactivation edits.
                    HostCallPlanSetting::query()->lockForUpdate()->findOrFail(1);
                }
                if ($isPaidHost && $requestedPlanId === null) {
                    $requestedPlanId = (int) HostCallPlan::query()
                        ->where('is_active', true)
                        ->where('is_default', true)
                        ->value('id');
                }
                if ($requestedPlanId !== null) {
                    // Lock the row before checking activity or snapshotting its rates.
                    $plan = $requestedPlanId > 0
                        ? HostCallPlan::query()->lockForUpdate()->find($requestedPlanId)
                        : null;
                    if ($plan === null) {
                        throw ValidationException::withMessages(['host_call_plan_id' => 'Select an available host plan.']);
                    }
                    if ((int) $plan->getKey() !== (int) $locked->host_call_plan_id && ! $plan->is_active) {
                        throw ValidationException::withMessages(['host_call_plan_id' => 'New host assignments require an active plan.']);
                    }
                }
                if ($isPaidHost && $plan === null) {
                    throw ValidationException::withMessages(['host_call_plan_id' => 'Select an active host plan before enabling paid host pricing.']);
                }
                $nextPlanId = $accountType === 'girl' ? $plan?->getKey() : null;
                $planChanged = (int) ($locked->host_call_plan_id ?? 0) !== (int) ($nextPlanId ?? 0);

                $before = [
                    'name' => $locked->name,
                    'phone_number' => $locked->phone_number,
                    'host_call_plan_id' => $locked->host_call_plan_id,
                    'video_call_enabled' => $locked->video_call_enabled,
                    'audio_call_enabled' => $locked->audio_call_enabled,
                    'chat_enabled' => $locked->chat_enabled,
                    'is_paid_host' => $locked->is_paid_host,
                ];
                $after = [
                    'name' => $attributes['name'],
                    'phone_number' => $nextPhoneNumber,
                    'host_call_plan_id' => $nextPlanId,
                    ...$communication,
                    'is_paid_host' => $isPaidHost,
                ];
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
                if ($changedFields === [] && $allowUnchanged) {
                    return $locked;
                }
                if ($changedFields === []) {
                    throw ValidationException::withMessages(['name' => 'No changes were made.']);
                }

                $imageReviewAttributes = $newImagePath === null ? [] : [
                    'pending_profile_image_path' => null,
                    'profile_image_moderation_status' => 'approved',
                    'profile_image_moderation_reason' => $reason,
                    'profile_image_submitted_at' => now('UTC'),
                    'profile_image_reviewed_at' => now('UTC'),
                    'profile_image_reviewed_by' => $actor->getKey(),
                ];
                $locked->forceFill([
                    'name' => $attributes['name'],
                    'phone_number' => $nextPhoneNumber,
                    'phone_verified_at' => $phoneChanged ? null : $locked->phone_verified_at,
                    'host_call_plan_id' => $nextPlanId,
                    'host_plan_selected_at' => $nextPlanId === null ? null : ($planChanged ? now() : $locked->host_plan_selected_at),
                    ...$communication,
                    'is_paid_host' => $isPaidHost,
                    'profile_image_path' => $newImagePath ?? $locked->profile_image_path,
                    ...$imageReviewAttributes,
                ])->save();
                if ($planChanged && $plan !== null) {
                    HostCallPlanSelection::query()->create([
                        'host_user_id' => $locked->getKey(),
                        'host_call_plan_id' => $plan->getKey(),
                        'plan_name' => $plan->name,
                        'plan_slug' => $plan->slug,
                        'chat_message_limit' => $plan->chat_message_limit,
                        'chat_coins_per_package' => $plan->chat_coins_per_package,
                        'audio_coins_per_minute' => $plan->audio_coins_per_minute,
                        'video_coins_per_minute' => $plan->video_coins_per_minute,
                        'commission_percentage' => $plan->commission_percentage,
                        'selected_at' => now(),
                    ]);
                }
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

                app(AdminMemberPageUpdates::class)->broadcastForAccountTypes($previousAccountType, $accountType);
                if (strtolower(trim((string) $previousAccountType)) !== $accountType) {
                    // Only girls wait for verification: a changed account type can start or end her wait, so her own
                    // pages re-check the account (the website's waiting page opens or closes at once).
                    event(new MemberPageUpdated((int) $locked->getKey(), ['account']));
                }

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
        if ($oldPendingImagePath !== null && $oldPendingImagePath !== $newImagePath) {
            $this->deleteImage($oldPendingImagePath, $user->getKey(), 'pending_replaced_by_admin');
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
