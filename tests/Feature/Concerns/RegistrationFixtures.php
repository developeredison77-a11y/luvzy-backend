<?php

declare(strict_types=1);

namespace Tests\Feature\Concerns;

use Illuminate\Testing\TestResponse;

trait RegistrationFixtures
{
    /** Asks for and verifies a sign-in code (demo code) through the app surface. */
    protected function verifyPhone(string $phone): TestResponse
    {
        $challengeId = $this->postJson('/api/v1/app/auth/otp/request', ['phone' => $phone])->assertAccepted()->json('challenge_id');

        return $this->postJson('/api/v1/app/auth/otp/verify', ['phone' => $phone, 'challenge_id' => $challengeId, 'otp' => '123456']);
    }

    /** @param array<string,mixed> $handoff the 202 verify body */
    protected function completeRegistration(string $phone, array $handoff, array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/app/auth/register', $extra + [
            'phone' => $phone,
            'challenge_id' => $handoff['challenge_id'],
            'registration_token' => $handoff['registration_token'],
            'name' => 'App Member',
            'city' => 'Mysuru',
            'account_type' => 'boy',
            'adult_consent' => true,
            'date_of_birth' => '1995-01-01',
        ]);
    }

    protected function register(string $phone, array $extra = []): TestResponse
    {
        return $this->completeRegistration($phone, $this->verifyPhone($phone)->assertAccepted()->json(), $extra);
    }
}
