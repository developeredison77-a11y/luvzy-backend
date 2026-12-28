<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Events\AdminUsersUpdated;
use App\Events\MemberPageUpdated;
use App\Exceptions\Admin\StaleMemberEditException;
use App\Models\AdminUser;
use App\Models\HostCallPlan;
use App\Models\HostCallPlanSelection;
use App\Models\HostCallPlanSetting;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Auth\MemberSessionTerminator;
use App\Services\Calls\CallService;
use App\Services\HostPlans\HostPlanEligibility;
use App\Services\Media\MediaMetadataStripper;
use App\Support\MemberPhotoVariants;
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
    /**
     * Only the fields present in `$attributes` are written; a field that was not sent keeps its locked current value.
     *
     * @param  array{name?:string,phone_number?:?string,host_call_plan_id?:int|string|null,video_call_enabled?:bool,audio_call_enabled?:bool,chat_enabled?:bool,is_paid_host?:bool,account_type?:?string,date_of_birth?:?string,city?:?string,occupation?:?string,bio?:?string}  $attributes
     * @param  array<string, mixed>  $expected  Each sent field's value as the admin's form loaded it; any mismatch with the locked current value rejects the whole save.
     *
     * `$allowUnchanged`: no profile field changed is not an error (the edit form only moved the member's listing position).
     *
     * @throws StaleMemberEditException when a sent field's expected value no longer matches the member
     */
    public function update(Request $request, AdminUser $actor, User $user, array $attributes, string $reason, ?UploadedFile $profileImage = null, bool $allowUnchanged = false, array $expected = []): User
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
            $updated = DB::transaction(function () use ($request, $actor, $user, $attributes, $reason, $newImagePath, $allowUnchanged, $expected, &$oldImagePath, &$oldPendingImagePath): User {
                $locked = User::query()->with('hostCallPlan')->lockForUpdate()->findOrFail($user->getKey());
                $oldImagePath = $locked->profile_image_path;
                $oldPendingImagePath = $newImagePath !== null ? $locked->pending_profile_image_path : null;
                $profile = UserProfile::query()->where('user_id', $locked->getKey())->lockForUpdate()->first()
                    ?? new UserProfile(['user_id' => $locked->getKey()]);
                $this->assertNotStale($expected, $attributes, $locked, $profile);
                $previousAccountType = $profile->account_type;
                $nextName = $attributes['name'] ?? $locked->name;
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
                // The plan is only resolved (and a selection row only written) when the admin sent a plan or paid-host change;
                // otherwise the member's own current plan stays untouched, whatever the default plan is now.
                $planTouched = array_key_exists('host_call_plan_id', $attributes) || array_key_exists('is_paid_host', $attributes);
                if ($planTouched && ($requestedPlanId !== null || $isPaidHost)) {
                    // Catalog mutations lock settings before plans; keep one lock order
                    // so plan assignment serializes with price/default/deactivation edits.
                    HostCallPlanSetting::query()->lockForUpdate()->findOrFail(1);
                }
                if ($planTouched && $isPaidHost && $requestedPlanId === null) {
                    $requestedPlanId = (int) HostCallPlan::query()
                        ->where('is_active', true)
                        ->where('is_default', true)
                        ->value('id');
                }
                if ($planTouched && $requestedPlanId !== null) {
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
                if ($planTouched && $isPaidHost && $plan === null) {
                    throw ValidationException::withMessages(['host_call_plan_id' => 'Select an active host plan before enabling paid host pricing.']);
                }
                if ($plan !== null && $accountType === 'girl' && (int) $plan->getKey() !== (int) $locked->host_call_plan_id) {
                    app(HostPlanEligibility::class)->assertEligible($plan, $locked, 'host_call_plan_id');
                }
                $nextPlanId = $accountType === 'girl'
                    ? ($planTouched ? $plan?->getKey() : $locked->host_call_plan_id)
                    : null;
                $planChanged = (int) ($locked->host_call_plan_id ?? 0) !== (int) ($nextPlanId ?? 0);

                // Read before the profile is changed: an edit that takes the member out of the age rule ends their calls.
                $wasAllowed = $locked->setRelation('profile', $profile->exists ? $profile : null)->meetsAgeRule();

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
                    'name' => $nextName,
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
                    'name' => $nextName,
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
                $birthDateChanged = in_array('profile.date_of_birth', $changedFields, true);
                $birthDateBefore = $birthDateChanged ? $this->birthDateState($profile) : null;
                if ($profileAttributes !== []) {
                    $profile->forceFill($profileAttributes);
                    // An admin edit never confirms a birth date; confirmDateOfBirth() does.
                    if ($birthDateChanged && $profile->date_of_birth !== null) {
                        $profile->holdBirthDateForReview();
                    }
                    $profile->save();
                    if ($wasAllowed) {
                        $this->endCallsUnlessAllowed($locked, $profile);
                    }
                }

                app(AdminAuditService::class)->record(
                    $request,
                    'users.updated',
                    'succeeded',
                    $actor,
                    User::class,
                    $locked->getKey(),
                    $reason,
                    $birthDateBefore,
                    ['changed_fields' => $changedFields] + ($phoneChanged ? ['sessions_revoked' => true] : []) + ($birthDateChanged ? $this->birthDateState($profile) : []),
                );

                if ($phoneChanged) {
                    // The phone number is the member's only login factor: whoever held the old number or a session must not
                    // keep access after an admin moved it. Tokens and website sessions end once the change is committed.
                    $lockedId = (int) $locked->getKey();
                    DB::afterCommit(static function () use ($lockedId): void {
                        try {
                            $member = User::query()->find($lockedId);
                            if ($member instanceof User) {
                                app(MemberSessionTerminator::class)->revoke($member);
                            }
                        } catch (Throwable $exception) {
                            report($exception);
                        }
                    });
                }

                app(AdminMemberPageUpdates::class)->broadcastForAccountTypes($previousAccountType, $accountType);
                if (strtolower(trim((string) $previousAccountType)) !== $accountType) {
                    // Only girls wait for verification: a changed account type can start or end her wait, so her own
                    // pages re-check the account (the website's waiting page opens or closes at once).
                    event(new MemberPageUpdated((int) $locked->getKey(), ['account']));
                }
                // The member's own devices reload what an admin changed: account and profile always, earnings when the plan or paid-host switch moved.
                $ownResources = ['account', 'profile'];
                if ($planChanged || (bool) $before['is_paid_host'] !== $isPaidHost) {
                    $ownResources[] = 'earnings';
                }
                event(new MemberPageUpdated((int) $locked->getKey(), $ownResources));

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

    /**
     * The explicit admin confirmation of a member's saved birth date, recorded with who, when and why.
     * `$expected` is the date the admin saw; another date saved meanwhile refuses the confirmation.
     */
    public function confirmDateOfBirth(Request $request, AdminUser $actor, User $user, ?string $expected, string $reason): void
    {
        DB::transaction(function () use ($request, $actor, $user, $expected, $reason): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $profile = UserProfile::query()->where('user_id', $locked->getKey())->lockForUpdate()->first();
            if ($profile?->date_of_birth === null) {
                throw ValidationException::withMessages(['date_of_birth' => 'This member has no date of birth to confirm.']);
            }
            if ($profile->date_of_birth->toDateString() !== $expected) {
                throw ValidationException::withMessages(['date_of_birth' => 'The date of birth changed after you opened this page. Reload and review it again.']);
            }
            if (! $profile->needsBirthDate() && $profile->date_of_birth_confirmation_source === UserProfile::DOB_SOURCE_ADMIN) {
                throw ValidationException::withMessages(['date_of_birth' => 'An administrator has already confirmed this date of birth.']);
            }

            $before = $this->birthDateState($profile);
            $profile->confirmBirthDate(UserProfile::DOB_SOURCE_ADMIN, (int) $actor->getKey())->save();

            app(AdminAuditService::class)->record($request, 'users.date_of_birth_confirmed', 'succeeded', $actor, User::class, $locked->getKey(), $reason, $before, $this->birthDateState($profile));
            // Whatever the state before: a confirmed under-18 date never leaves a call running.
            $this->endCallsUnlessAllowed($locked, $profile);

            app(AdminMemberPageUpdates::class)->broadcastForAccountTypes($profile->account_type, $profile->account_type);
            event(new MemberPageUpdated((int) $locked->getKey(), ['account', 'profile']));
            // No field the profile observer watches changed, so open admin pages are told here.
            AdminUsersUpdated::dispatch([(int) $locked->getKey()], ['date_of_birth']);
        });
    }

    /** @return array<string, mixed> */
    private function birthDateState(UserProfile $profile): array
    {
        return [
            'date_of_birth' => $profile->date_of_birth?->toDateString(),
            'date_of_birth_confirmed_at' => $profile->date_of_birth_confirmed_at?->toISOString(),
            'date_of_birth_confirmed_by' => $profile->date_of_birth_confirmed_by,
            'date_of_birth_confirmation_source' => $profile->date_of_birth_confirmation_source,
        ];
    }

    /** After commit: ends the ringing or ongoing calls of a member who does not meet the age rule. */
    private function endCallsUnlessAllowed(User $member, UserProfile $profile): void
    {
        if ($member->setRelation('profile', $profile)->meetsAgeRule()) {
            return;
        }
        $memberId = (int) $member->getKey();
        DB::afterCommit(static function () use ($memberId): void {
            try {
                $member = User::query()->find($memberId);
                if ($member instanceof User) {
                    app(CallService::class)->endActiveCallsFor($member, 'ineligible');
                }
            } catch (Throwable $exception) {
                Log::error('Could not end the calls of a member who no longer meets the age rule.', ['user_id' => $memberId, 'exception' => $exception::class]);
            }
        });
    }

    /**
     * Compares each sent field's expected (as-loaded) value with the locked current one, normalised the way the edit
     * page loads it. Fields sent without an expected entry are accepted.
     *
     * @param  array<string, mixed>  $expected
     * @param  array<string, mixed>  $attributes
     *
     * @throws StaleMemberEditException
     */
    private function assertNotStale(array $expected, array $attributes, User $locked, UserProfile $profile): void
    {
        $expected = array_intersect_key($expected, $attributes);
        if ($expected === []) {
            return;
        }

        $stale = [];
        foreach ($expected as $field => $value) {
            $current = $this->currentForCompare((string) $field, $locked, $profile);
            if ($current === null) {
                continue;
            }
            if (self::normalizeExpected($value) !== Str::trim($current)) {
                $stale[] = (string) $field;
            }
        }
        if ($stale !== []) {
            throw new StaleMemberEditException($stale);
        }
    }

    /** The stored value in the form the edit page loads it (see UserController::edit and Edit.tsx); null for a field not compared here. */
    private function currentForCompare(string $field, User $locked, UserProfile $profile): ?string
    {
        return match ($field) {
            'name' => (string) $locked->name,
            'phone_number' => (string) ($locked->phone_number ?? ''),
            // Edit.tsx shows the default plan for a paid host who has no stored plan.
            'host_call_plan_id' => $locked->host_call_plan_id !== null
                ? (string) (int) $locked->host_call_plan_id
                : ($locked->is_paid_host ? (string) ((int) HostCallPlan::query()->where('is_active', true)->where('is_default', true)->value('id') ?: '') : ''),
            'video_call_enabled', 'audio_call_enabled', 'chat_enabled', 'is_paid_host' => $locked->{$field} ? '1' : '0',
            'account_type' => (string) ($profile->account_type ?? ''),
            'date_of_birth' => $profile->date_of_birth?->toDateString() ?? '',
            'city', 'occupation', 'bio' => (string) ($profile->getAttribute($field) ?? ''),
            default => null,
        };
    }

    private static function normalizeExpected(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            $value === true => '1',
            $value === false => '0',
            // Str::trim is what TrimStrings applies to the request, so both sides of the compare are cut the same way.
            default => Str::trim((string) $value),
        };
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
                MemberPhotoVariants::delete($path);

                return;
            }
        } catch (Throwable $exception) {
            Log::warning('User profile image cleanup failed.', [
                'user_id' => $userId,
                'context' => $context,
                'exception' => $exception::class,
            ]);

            MemberPhotoVariants::delete($path);

            return;
        }

        Log::warning('User profile image cleanup failed.', [
            'user_id' => $userId,
            'context' => $context,
        ]);
    }
}
