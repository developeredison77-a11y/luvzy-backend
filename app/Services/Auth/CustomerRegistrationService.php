<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CustomerRegistrationService
{
    public function __construct(private readonly OtpChallengeService $otp) {}

    public function register(array $data): User
    {
        return DB::transaction(function () use ($data): User {
            $user = User::query()->create([
                'name' => trim($data['name']),
                'email' => mb_strtolower($data['email']),
                'password' => $data['password'],
            ]);
            $user->profile()->create([
                'account_type' => $data['account_type'],
                'date_of_birth' => $data['date_of_birth'],
                'city' => trim($data['city']),
                'notifications_enabled' => (bool) ($data['notifications_enabled'] ?? false),
            ]);

            return $user;
        });
    }

    public function registerWithVerifiedPhone(array $data, string $client): User
    {
        $failure = null;
        $user = DB::transaction(function () use ($data, $client, &$failure): ?User {
            $failure = $this->otp->consumeVerifiedRegistrationChallenge(
                $data['phone'],
                $data['challenge_id'],
                $data['registration_token'],
                $client,
            );
            if ($failure !== null) {
                return null;
            }

            $user = User::query()->create([
                'name' => trim($data['name']),
                'email' => null,
                'password' => Str::random(64),
            ]);
            $user->forceFill([
                'phone_number' => $data['phone'],
                'phone_verified_at' => now(),
            ])->save();
            $user->profile()->create([
                'account_type' => $data['account_type'],
                'date_of_birth' => null,
                'city' => null,
                'signup_latitude' => isset($data['latitude']) ? (string) $data['latitude'] : null,
                'signup_longitude' => isset($data['longitude']) ? (string) $data['longitude'] : null,
                'signup_location_accuracy_m' => isset($data['location_accuracy_m']) ? (string) $data['location_accuracy_m'] : null,
                'notifications_enabled' => (bool) ($data['notifications_enabled'] ?? false),
            ]);

            return $user;
        });

        if (! $user) {
            if ($failure === 'phone') {
                throw ValidationException::withMessages(['phone' => 'This mobile number already has an account. Sign in instead.']);
            }
            if ($failure === 'challenge_id') {
                throw ValidationException::withMessages(['challenge_id' => 'Verify your mobile number before creating an account.']);
            }
            if ($failure === 'registration_token') {
                throw ValidationException::withMessages(['registration_token' => 'This registration verification has expired or is invalid. Verify your number again.']);
            }

            throw ValidationException::withMessages(['phone' => 'This mobile number already has an account. Sign in instead.']);
        }

        return $user;
    }
}
