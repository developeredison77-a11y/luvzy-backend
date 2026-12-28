<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\App\Auth\LoginCustomerRequest;
use App\Http\Requests\Api\Legacy\RegisterCustomerRequest;
use App\Models\User;
use App\Services\Auth\CustomerRegistrationService;
use App\Services\Auth\MemberAccountLock;
use App\Services\Calls\CalleeReachability;
use App\Services\Calls\CallService;
use App\Services\Calls\RingDevicePresence;
use App\Services\Legal\HostTermsService;
use App\Services\Legal\MemberTermsService;
use App\Services\Presence\SessionEndPresence;
use App\Support\MemberPhoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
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
        $email = mb_strtolower($data['email']);
        // Lockout per account, whatever IPs the guesses come from.
        $lockKey = 'legacy-login-failed:'.hash('sha256', $email);
        $maxFailures = max(1, (int) config('auth.legacy_login_failed_limit', 10));
        if (RateLimiter::tooManyAttempts($lockKey, $maxFailures)) {
            return response()->json(['message' => __('errors.auth.login_locked')], 429, ['Retry-After' => RateLimiter::availableIn($lockKey)]);
        }
        $user = User::query()->where('email', $email)->first();

        if (! $user || ! Hash::check($data['password'], $user->password) || $user->status !== 'active') {
            RateLimiter::hit($lockKey, 86400);

            return response()->json(['message' => __('errors.auth.invalid_credentials')], 422);
        }
        RateLimiter::clear($lockKey);

        return $this->authenticate($request, $user);
    }

    public function current(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->userPayload($request->user())]);
    }

    public function logout(Request $request): JsonResponse
    {
        $member = $request->user();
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

        // A host with no live session left cannot answer: her waiting rings stop now instead of ringing a signed-out phone.
        try {
            if ($member instanceof User && ! app(CalleeReachability::class)->hasLiveSession($member)) {
                app(CallService::class)->endRingingCallsFor($member);
            }
        } catch (\Throwable $exception) {
            report($exception);
        }

        if ($member instanceof User) {
            app(SessionEndPresence::class)->afterSessionEnded($member);
            // Signing out of her phone deletes its ring registration (push_devices cascade with the token). If that was her
            // last phone that can ring, she goes offline now instead of staying listed online, unreachable, until the
            // scheduled sweep. Never throws.
            app(RingDevicePresence::class)->reconcile($member->refresh());
        }

        return response()->json(['message' => __('auth.api.signed_out')]);
    }

    private function authenticate(Request $request, User $user, int $status = 200): JsonResponse
    {
        if ($request->hasSession()) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();
            app(MemberAccountLock::class)->markSession($request, $user);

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
