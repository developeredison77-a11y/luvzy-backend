<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\App\Auth\LoginCustomerRequest;
use App\Http\Requests\Api\Legacy\RegisterCustomerRequest;
use App\Models\User;
use App\Services\Auth\CustomerRegistrationService;
use App\Services\Legal\HostTermsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

final class CustomerAuthController extends Controller
{
    public function register(RegisterCustomerRequest $request, CustomerRegistrationService $registration): JsonResponse
    {
        $user = $registration->register($request->validated(), $request->hasSession() ? 'web' : 'app');

        return $this->authenticate($request, $user, 201);
    }

    public function login(LoginCustomerRequest $request): JsonResponse
    {
        $data = $request->validated();
        $user = User::query()->where('email', mb_strtolower($data['email']))->first();

        if (! $user || ! Hash::check($data['password'], $user->password) || $user->status !== 'active') {
            return response()->json(['message' => __('errors.auth.invalid_credentials')], 422);
        }

        return $this->authenticate($request, $user);
    }

    public function current(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->userPayload($request->user())]);
    }

    public function logout(Request $request): JsonResponse
    {
        $accessToken = $request->user()->currentAccessToken();
        if ($accessToken instanceof PersonalAccessToken) {
            $accessToken->delete();
        } else {
            Auth::guard('web')->logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
        }

        return response()->json(['message' => __('auth.api.signed_out')]);
    }

    private function authenticate(Request $request, User $user, int $status = 200): JsonResponse
    {
        if ($request->hasSession()) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();

            return response()->json(['user' => $this->userPayload($user)], $status);
        }

        $token = $user->createToken('luvzy-mobile')->plainTextToken;

        return response()->json(['user' => $this->userPayload($user), 'token' => $token], $status);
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
