<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Website\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Website\Auth\RegisterCustomerRequest;
use App\Http\Requests\Api\Website\Auth\RequestLoginOtpRequest;
use App\Http\Requests\Api\Website\Auth\RequestPhoneLinkOtpRequest;
use App\Http\Requests\Api\Website\Auth\VerifyLoginOtpRequest;
use App\Http\Requests\Api\Website\Auth\VerifyPhoneLinkOtpRequest;
use App\Models\User;
use App\Services\Api\Website\Auth\WebsiteOtpAuthService;
use App\Services\Auth\CustomerRegistrationService;
use App\Services\Auth\MemberAccountLock;
use App\Services\Auth\RegistrationContext;
use App\Services\Auth\SmsOtpDeliveryFailed;
use App\Services\Auth\SmsOtpNotConfigured;
use App\Services\Legal\HostTermsService;
use App\Services\Legal\MemberTermsService;
use App\Support\MemberPhoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

final class WebsiteOtpAuthController extends Controller
{
    public function __construct(private readonly WebsiteOtpAuthService $auth) {}

    public function register(RegisterCustomerRequest $request, CustomerRegistrationService $registration): JsonResponse
    {
        $user = $registration->registerWithVerifiedPhone($request->validated(), 'website', new RegistrationContext($request->ip(), (string) $request->validated('challenge_id')));
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        app(MemberAccountLock::class)->markSession($request, $user);

        return response()->json(['user' => $this->userPayload($user)], 201);
    }

    public function requestOtp(RequestLoginOtpRequest $request): JsonResponse
    {
        try {
            $challengeId = $this->auth->requestLoginOtp($request->validated('phone'));
        } catch (SmsOtpNotConfigured) {
            return response()->json(['message' => __('errors.auth.otp_unavailable')], 503);
        } catch (SmsOtpDeliveryFailed) {
            return response()->json(['message' => __('errors.auth.otp_delivery_failed')], 503);
        }

        return $this->challengeResponse($challengeId);
    }

    public function requestPhoneLinkOtp(RequestPhoneLinkOtpRequest $request): JsonResponse
    {
        $data = $request->validated();
        try {
            $challengeId = $this->auth->requestPhoneLinkOtp($data['email'], $data['password'], $data['phone']);
        } catch (SmsOtpNotConfigured) {
            return response()->json(['message' => __('errors.auth.otp_unavailable')], 503);
        } catch (SmsOtpDeliveryFailed) {
            // Neutral on purpose: a distinct error here would reveal that the email and password were correct.
            $challengeId = (string) Str::uuid();
        }

        return $this->challengeResponse($challengeId, linking: true);
    }

    public function verifyPhoneLinkOtp(VerifyPhoneLinkOtpRequest $request): JsonResponse
    {
        $data = $request->validated();
        $user = $this->auth->verifyPhoneLinkOtp($data['phone'], $data['challenge_id'], $data['otp']);

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        app(MemberAccountLock::class)->markSession($request, $user);

        return response()->json(['user' => $this->userPayload($user)]);
    }

    private function challengeResponse(string $challengeId, bool $linking = false): JsonResponse
    {
        return response()->json([
            'challenge_id' => $challengeId,
            // The demo code (demo OTP mode) is never shown to members: the normal message is used.
            'message' => $linking ? __('auth.api.code_sent_linking') : __('auth.api.code_sent'),
        ], 202);
    }

    public function verifyOtp(VerifyLoginOtpRequest $request): JsonResponse
    {
        $data = $request->validated();
        $verification = $this->auth->verifyLoginOtp($data['phone'], $data['challenge_id'], $data['otp']);
        if (! $verification->user) {
            return response()->json([
                'registration_required' => true,
                'challenge_id' => $data['challenge_id'],
                'registration_token' => $verification->registrationToken,
                'message' => __('auth.api.mobile_verified_register'),
            ], 202);
        }

        $user = $verification->user;

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        // A member who is not active signs in to the Deactivated page only (a lock session, see MemberAccountLock).
        app(MemberAccountLock::class)->markSession($request, $user);

        return response()->json(['user' => $this->userPayload($user)]);
    }

    private function userPayload(User $user): array
    {
        $profile = $user->profile;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'profile_type' => $profile?->account_type,
            'date_of_birth' => $profile?->date_of_birth?->toDateString(),
            // `required`: confirm your date of birth (POST /profile/date-of-birth); `restricted`: under 18; else null.
            'age_check' => $user->ageCheck(),
            'city' => $profile?->city,
            'photo' => MemberPhoto::url($user),
            'notifications_enabled' => (bool) $profile?->notifications_enabled,
            // False when an administrator has hidden the member from Explore.
            'explore_visible' => (bool) ($user->explore_visible ?? true),
            // `pending`: a girl waiting for the LUVZY team's verification (the website shows its waiting page).
            'verification_status' => $user->verificationStatus(),
            // Hosts only: `required` until she accepts the current Host Terms; null for boys.
            'host_terms' => app(HostTermsService::class)->status($user),
            // Terms of Service and Community Guidelines: `required` until the member accepts the current versions.
            'member_terms' => app(MemberTermsService::class)->status($user),
            // Girls only: which of video calls, audio calls and chat she accepts; null for boys.
            'communication' => $user->communicationSettings(),
            // `deactivated` / `unverified` while the member is locked (see MemberAccountLock), else null.
            'account_lock' => app(MemberAccountLock::class)->lockFor($user),
        ];
    }
}
