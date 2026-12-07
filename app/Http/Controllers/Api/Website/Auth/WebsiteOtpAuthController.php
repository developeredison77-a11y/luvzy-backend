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
use App\Services\Auth\SmsOtpDeliveryFailed;
use App\Services\Auth\SmsOtpNotConfigured;
use App\Services\Legal\HostTermsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

final class WebsiteOtpAuthController extends Controller
{
    public function __construct(private readonly WebsiteOtpAuthService $auth) {}

    public function register(RegisterCustomerRequest $request, CustomerRegistrationService $registration): JsonResponse
    {
        $user = $registration->registerWithVerifiedPhone($request->validated(), 'website');
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json(['user' => $this->userPayload($user)], 201);
    }

    public function requestOtp(RequestLoginOtpRequest $request): JsonResponse
    {
        try {
            $challengeId = $this->auth->requestLoginOtp($request->validated('phone'));
        } catch (SmsOtpNotConfigured) {
            return response()->json(['message' => __('errors.auth.otp_unavailable')], 503);
        } catch (SmsOtpDeliveryFailed) {
            $challengeId = (string) Str::uuid();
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

        return response()->json(['user' => $this->userPayload($user)]);
    }

    private function challengeResponse(string $challengeId, bool $linking = false): JsonResponse
    {
        return response()->json([
            'challenge_id' => $challengeId,
            'message' => $linking
                ? ($this->auth->demoOtpEnabled()
                    ? __('auth.api.code_demo_linking')
                    : __('auth.api.code_sent_linking'))
                : ($this->auth->demoOtpEnabled()
                    ? __('auth.api.code_demo')
                    : __('auth.api.code_sent')),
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
            'city' => $profile?->city,
            'photo' => $user->profile_image_path !== null
                ? route('api.website.home.profile-photo', ['user' => $user->id])
                : null,
            'notifications_enabled' => (bool) $profile?->notifications_enabled,
            // False when an administrator has hidden the member from Explore.
            'explore_visible' => (bool) ($user->explore_visible ?? true),
            // `pending`: a girl waiting for the LUVZY team's verification (the website shows its waiting page).
            'verification_status' => $user->verificationStatus(),
            // Hosts only: `required` until she accepts the current Host Terms; null for boys.
            'host_terms' => app(HostTermsService::class)->status($user),
            // Girls only: which of video calls, audio calls and chat she accepts; null for boys.
            'communication' => $user->communicationSettings(),
        ];
    }
}
