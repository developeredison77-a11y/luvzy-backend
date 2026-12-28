<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Profile\StoreDateOfBirthRequest;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class DateOfBirthController extends Controller
{
    /** Saves the birth date of a member who has none confirmed. Later changes go through Edit profile. */
    public function store(StoreDateOfBirthRequest $request): JsonResponse
    {
        $birthDate = (string) $request->validated('date_of_birth');

        $underReview = false;
        $saved = DB::transaction(function () use ($request, $birthDate, &$underReview) {
            $user = User::query()->whereKey($request->user()->getKey())->lockForUpdate()->firstOrFail();
            $profile = $user->profile()->firstOrNew();
            if (! $profile->needsBirthDate()) {
                return null;
            }
            if ($profile->date_of_birth_confirmation_source === UserProfile::DOB_SOURCE_ADMIN_EDIT) {
                $underReview = true;

                return null;
            }
            // Confirmed here even when the date equals the unconfirmed one already saved.
            $profile->forceFill(['date_of_birth' => $birthDate])->confirmBirthDate(UserProfile::DOB_SOURCE_MEMBER)->save();

            return $profile;
        });
        if ($underReview) {
            return response()->json(['message' => __('profile.dob.under_review'), 'code' => 'date_of_birth_under_review'], 409);
        }
        if ($saved === null) {
            return response()->json(['message' => __('errors.age_check.already_set'), 'code' => 'date_of_birth_already_set'], 409);
        }
        $request->user()->setRelation('profile', $saved);

        return response()->json(['age_check' => $request->user()->ageCheck(), 'date_of_birth' => $saved->date_of_birth->toDateString()]);
    }
}
