<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\AccountReregistrationBlock;
use App\Models\HostCallPlan;
use App\Models\HostCallPlanSelection;
use App\Models\Referral;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\UserRiskSignal;
use App\Services\Legal\MemberTermsService;
use App\Services\Referrals\ReferralAttributionService;
use App\Services\Referrals\ReferralCodeAttemptLimiter;
use App\Services\Referrals\ReferralCodeRejected;
use App\Services\Referrals\UserRiskSignalRecorder;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CustomerRegistrationService
{
    public function __construct(
        private readonly OtpChallengeService $otp,
        private readonly MemberWalletService $wallets,
        private readonly DefaultProfilePhotoService $defaultPhotos,
        private readonly ReferralAttributionService $referrals,
        private readonly ReferralCodeAttemptLimiter $referralLimiter,
        private readonly UserRiskSignalRecorder $signals,
        private readonly MemberTermsService $memberTerms,
    ) {}

    /** `$client` is where the member signed up: `web` or `app` (null = the website). */
    public function register(array $data, ?string $client = null): User
    {
        $user = DB::transaction(function () use ($data, $client): User {
            $user = User::query()->create([
                'name' => trim($data['name']),
                'email' => mb_strtolower($data['email']),
                'password' => $data['password'],
            ]);
            $user->forceFill($this->registrationDefaults($data['account_type']))->save();
            $this->createProfile($user, $data);
            $this->assignInitialGirlPlan($user, $data['account_type']);
            $this->wallets->coinWallet($user);
            $this->recordTerms($user, $data, $client === 'app' ? 'app' : 'website');

            return $user;
        });
        // After commit: a file copy is not part of the database transaction.
        $this->defaultPhotos->assign($user, $data['account_type']);

        return $user;
    }

    public function registerWithVerifiedPhone(array $data, string $client, ?RegistrationContext $context = null): User
    {
        $referralCode = isset($data['referral_code']) && is_string($data['referral_code']) ? trim($data['referral_code']) : '';
        $wantsReferral = $referralCode !== '';
        $limiterChallenge = $context->challengeId ?? (string) ($data['challenge_id'] ?? '');
        if ($wantsReferral && $this->referralLimiter->exhausted($limiterChallenge, $context?->ip)) {
            throw $this->referralError('too_many_attempts', 429);
        }

        $failure = null;
        $create = function () use ($data, $client, $context, $referralCode, $wantsReferral, &$failure): ?User {
            $failure = $this->otp->consumeVerifiedRegistrationChallenge(
                $data['phone'],
                $data['challenge_id'],
                $data['registration_token'],
                $client,
            );
            if ($failure !== null) {
                return null;
            }
            // Checked only once the phone is proven, so nobody can probe which numbers are blocked.
            if (AccountReregistrationBlock::blocksPhone($data['phone'])) {
                throw new HttpResponseException(response()->json(['message' => __('registration.blocked'), 'code' => 'registration_blocked'], 403));
            }

            $user = User::query()->create([
                'name' => trim($data['name']),
                'email' => null,
                'password' => Str::random(64),
            ]);
            $user->forceFill([
                ...$this->registrationDefaults($data['account_type']),
                'phone_number' => $data['phone'],
                'phone_verified_at' => now(),
            ])->save();
            $this->createProfile($user, $data);
            $this->assignInitialGirlPlan($user, $data['account_type']);
            $this->wallets->coinWallet($user);
            $this->recordTerms($user, $data, $client === 'website' ? 'website' : 'app');

            if ($wantsReferral) {
                $this->referrals->attachAtRegistration($user, $data['account_type'], $referralCode, $context ?? new RegistrationContext(null, $data['challenge_id']), $client === 'website' ? Referral::SOURCE_WEBSITE : Referral::SOURCE_APP);
            }
            // Recorded for every account type (hashed): host/payer links are compared at withdrawal review.
            if ($context?->ip !== null) {
                $this->signals->record((int) $user->getKey(), UserRiskSignal::SIGNUP_IP, $context->ip);
            }

            return $user;
        };

        try {
            $user = DB::transaction($create);
        } catch (ReferralCodeRejected) {
            // The transaction rolled back: no account, and the challenge and token are still usable.
            $this->referralLimiter->hit($limiterChallenge, $context?->ip);

            throw $this->referralError('code_unusable', 422);
        }

        if (! $user) {
            if ($failure === 'phone') {
                throw ValidationException::withMessages(['phone' => __('errors.auth.phone_already_registered')]);
            }
            if ($failure === 'challenge_id') {
                throw ValidationException::withMessages(['challenge_id' => __('errors.auth.verify_phone_first')]);
            }
            if ($failure === 'registration_token') {
                throw ValidationException::withMessages(['registration_token' => __('errors.auth.registration_token_invalid')]);
            }

            throw ValidationException::withMessages(['phone' => __('errors.auth.phone_already_registered')]);
        }

        // After commit: a file copy is not part of the database transaction.
        $this->defaultPhotos->assign($user, $data['account_type']);

        return $user;
    }

    private function createProfile(User $user, array $data): void
    {
        $profile = $user->profile()->make([
            'account_type' => $data['account_type'],
            // Owner decision MOB-07: sign-up sends date_of_birth (18+ validated in the request). Never invented: with
            // REGISTRATION_REQUIRES_DOB off and none sent it stays empty and the member is asked (member.adult).
            'date_of_birth' => $data['date_of_birth'] ?? null,
            'city' => UserProfile::normalizeCity($data['city'] ?? null) ?? UserProfile::DEFAULT_CITY,
            'notifications_enabled' => (bool) ($data['notifications_enabled'] ?? true),
        ]);
        if ($profile->date_of_birth !== null) {
            $profile->confirmBirthDate(UserProfile::DOB_SOURCE_REGISTRATION);
        }
        $profile->save();
    }

    /** Only an explicit tick is recorded; a sign-up without it is prompted later. */
    private function recordTerms(User $user, array $data, string $channel): void
    {
        if (filter_var($data['terms_accepted'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $this->memberTerms->record($user, request(), $channel);
        }
    }

    private function referralError(string $key, int $status): ValidationException
    {
        $exception = ValidationException::withMessages(['referral_code' => __('errors.referrals.'.$key)]);
        $exception->status = $status;

        return $exception;
    }

    private function isVerifiedByDefault(string $accountType): bool
    {
        return mb_strtolower(trim($accountType)) === 'boy';
    }

    /** @return array{status: string, presence_status: string, is_verified: bool} */
    private function registrationDefaults(string $accountType): array
    {
        $isBoy = mb_strtolower(trim($accountType)) === 'boy';

        return [
            'status' => 'active',
            'presence_status' => $isBoy || mb_strtolower(trim($accountType)) === 'girl' ? 'online' : 'unknown',
            'is_verified' => $this->isVerifiedByDefault($accountType),
        ];
    }

    private function assignInitialGirlPlan(User $user, string $accountType): void
    {
        if (mb_strtolower(trim($accountType)) !== 'girl'
            || ! Schema::hasTable('host_call_plans')
            || ! Schema::hasTable('host_call_plan_selections')
            || ! Schema::hasColumn('users', 'host_call_plan_id')
            || ! Schema::hasColumn('users', 'host_plan_selected_at')) {
            return;
        }

        // The plan marked default in Admin → Host plans (else the first active one).
        $plan = HostCallPlan::query()
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
        if ($plan === null) {
            return;
        }

        $selectedAt = now();
        // host_plan_selected_at stays empty: the default is not her own choice, so she may pick another plan at once
        // (the 7-day wait applies between her own changes). The history row still records the assignment.
        // Every girl is a host who earns her plan share from the start (the admin can switch it off for one member).
        $user->forceFill([
            'is_paid_host' => true,
            'host_call_plan_id' => $plan->getKey(),
            'host_plan_selected_at' => null,
        ])->save();

        HostCallPlanSelection::query()->create([
            'host_user_id' => $user->getKey(),
            'host_call_plan_id' => $plan->getKey(),
            'plan_name' => $plan->name,
            'plan_slug' => $plan->slug,
            'chat_message_limit' => $plan->chat_message_limit,
            'chat_coins_per_package' => $plan->chat_coins_per_package,
            'audio_coins_per_minute' => $plan->audio_coins_per_minute,
            'video_coins_per_minute' => $plan->video_coins_per_minute,
            'commission_percentage' => $plan->commission_percentage,
            'selected_at' => $selectedAt,
        ]);
    }
}
