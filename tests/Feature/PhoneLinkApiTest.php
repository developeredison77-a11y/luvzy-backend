<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\WebsiteLoginOtpChallenge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Linking a phone number to an existing email account through an OTP, on the app and website auth APIs. */
final class PhoneLinkApiTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+919876543210';

    private const OTHER_PHONE = '+919123456780';

    private const PASSWORD = 'password';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Referer' => 'http://localhost:5173/',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function clients(): array
    {
        return ['app' => ['app'], 'website' => ['website']];
    }

    #[DataProvider('clients')]
    public function test_valid_credentials_and_demo_code_link_the_phone_and_sign_the_account_in(string $client): void
    {
        $user = $this->account();

        $challengeId = $this->requestLink($client, $user->email, self::PHONE);
        $this->assertDatabaseHas('website_login_otp_challenges', ['id' => $challengeId, 'user_id' => $user->id, 'purpose' => $client.'_link']);

        $response = $this->verifyLink($client, self::PHONE, $challengeId, '123456')->assertOk()->assertJsonPath('user.id', $user->id);

        if ($client === 'app') {
            $this->assertNotEmpty($response->json('token'));
        } else {
            $this->assertAuthenticatedAs($user, 'web');
        }
        $fresh = $user->fresh();
        $this->assertSame(self::PHONE, $fresh->phone_number);
        $this->assertNotNull($fresh->phone_verified_at);
        $this->assertNotNull(WebsiteLoginOtpChallenge::query()->findOrFail($challengeId)->consumed_at);
    }

    #[DataProvider('clients')]
    public function test_email_is_matched_case_insensitively(string $client): void
    {
        $user = $this->account();

        $challengeId = $this->requestLink($client, strtoupper($user->email), self::PHONE);

        $this->assertDatabaseHas('website_login_otp_challenges', ['id' => $challengeId, 'user_id' => $user->id]);
    }

    #[DataProvider('clients')]
    public function test_request_validates_its_fields(string $client): void
    {
        $user = $this->account();

        $this->postJson("/api/v1/{$client}/auth/phone/link/request", [])->assertUnprocessable()->assertJsonValidationErrors(['email', 'password', 'phone']);
        $this->postJson("/api/v1/{$client}/auth/phone/link/request", ['email' => $user->email, 'password' => self::PASSWORD, 'phone' => '12345'])
            ->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->postJson("/api/v1/{$client}/auth/phone/link/request", ['email' => 'not-an-email', 'password' => self::PASSWORD, 'phone' => self::PHONE])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertDatabaseCount('website_login_otp_challenges', 0);
    }

    #[DataProvider('clients')]
    public function test_verify_validates_its_fields(string $client): void
    {
        $this->postJson("/api/v1/{$client}/auth/phone/link/verify", [])->assertUnprocessable()->assertJsonValidationErrors(['phone', 'challenge_id', 'otp']);
        $this->postJson("/api/v1/{$client}/auth/phone/link/verify", ['phone' => self::PHONE, 'challenge_id' => 'nope', 'otp' => '12'])
            ->assertUnprocessable()->assertJsonValidationErrors(['challenge_id', 'otp']);
    }

    #[DataProvider('clients')]
    public function test_wrong_password_or_unknown_email_issues_no_real_challenge_and_cannot_be_verified(string $client): void
    {
        $user = $this->account();

        $wrongPassword = $this->requestLink($client, $user->email, self::PHONE, 'not-the-password');
        $unknown = $this->requestLink($client, 'nobody@example.test', self::PHONE);

        $this->assertDatabaseCount('website_login_otp_challenges', 0);
        $this->assertNotSame($wrongPassword, $unknown);
        $this->verifyLink($client, self::PHONE, $wrongPassword, '123456')->assertUnprocessable()->assertJsonValidationErrors('otp');
        $this->verifyLink($client, self::PHONE, $unknown, '123456')->assertUnprocessable()->assertJsonValidationErrors('otp');
        $this->assertNull($user->fresh()->phone_number);
    }

    #[DataProvider('clients')]
    public function test_inactive_account_cannot_link_a_phone(string $client): void
    {
        $user = $this->account(['status' => 'suspended']);

        $challengeId = $this->requestLink($client, $user->email, self::PHONE);

        $this->assertDatabaseCount('website_login_otp_challenges', 0);
        $this->verifyLink($client, self::PHONE, $challengeId, '123456')->assertUnprocessable();
        $this->assertNull($user->fresh()->phone_number);
    }

    #[DataProvider('clients')]
    public function test_wrong_code_is_rejected_and_attempts_are_bounded_to_five(string $client): void
    {
        $user = $this->account();
        $challengeId = $this->requestLink($client, $user->email, self::PHONE);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->verifyLink($client, self::PHONE, $challengeId, '000000')->assertUnprocessable()->assertJsonValidationErrors('otp');
            $this->assertSame($attempt, (int) WebsiteLoginOtpChallenge::query()->findOrFail($challengeId)->attempts);
        }

        // The correct code no longer works once the budget is spent, and the counter stops growing.
        $this->verifyLink($client, self::PHONE, $challengeId, '123456')->assertUnprocessable()->assertJsonValidationErrors('otp');
        $this->assertSame(5, (int) WebsiteLoginOtpChallenge::query()->findOrFail($challengeId)->attempts);
        $this->assertNull($user->fresh()->phone_number);
        $this->assertNull(WebsiteLoginOtpChallenge::query()->findOrFail($challengeId)->consumed_at);
        $this->assertGuest('web');
    }

    #[DataProvider('clients')]
    public function test_expired_challenge_is_rejected(string $client): void
    {
        $user = $this->account();
        $challengeId = $this->requestLink($client, $user->email, self::PHONE);

        Carbon::setTestNow(now()->addMinutes(6));

        $this->verifyLink($client, self::PHONE, $challengeId, '123456')->assertUnprocessable()->assertJsonValidationErrors('otp');
        $this->assertNull($user->fresh()->phone_number);
    }

    #[DataProvider('clients')]
    public function test_a_challenge_cannot_be_used_twice(string $client): void
    {
        $user = $this->account();
        $challengeId = $this->requestLink($client, $user->email, self::PHONE);
        $this->verifyLink($client, self::PHONE, $challengeId, '123456')->assertOk();

        $this->verifyLink($client, self::PHONE, $challengeId, '123456')->assertUnprocessable()->assertJsonValidationErrors('otp');
    }

    #[DataProvider('clients')]
    public function test_requesting_a_new_code_consumes_a_previous_challenge_only_after_the_keep_window(string $client): void
    {
        $user = $this->account();
        $first = $this->requestLink($client, $user->email, self::PHONE);
        Carbon::setTestNow(now()->addMinutes(3));
        try {
            $second = $this->requestLink($client, $user->email, self::PHONE);

            $this->verifyLink($client, self::PHONE, $first, '123456')->assertUnprocessable();
            $this->verifyLink($client, self::PHONE, $second, '123456')->assertOk();
        } finally {
            Carbon::setTestNow();
        }
    }

    #[DataProvider('clients')]
    public function test_challenge_is_bound_to_the_phone_it_was_issued_for(string $client): void
    {
        $user = $this->account();
        $challengeId = $this->requestLink($client, $user->email, self::PHONE);

        $this->verifyLink($client, self::OTHER_PHONE, $challengeId, '123456')->assertUnprocessable()->assertJsonValidationErrors('otp');
        $this->assertNull($user->fresh()->phone_number);
    }

    #[DataProvider('clients')]
    public function test_phone_owned_by_another_account_cannot_be_linked_and_that_account_is_untouched(string $client): void
    {
        $owner = $this->account();
        $owner->forceFill(['phone_number' => self::PHONE, 'phone_verified_at' => now()])->save();
        $attacker = $this->account();

        $challengeId = $this->requestLink($client, $attacker->email, self::PHONE);

        $this->assertDatabaseCount('website_login_otp_challenges', 0);
        $this->verifyLink($client, self::PHONE, $challengeId, '123456')->assertUnprocessable()->assertJsonValidationErrors('otp');
        $this->assertNull($attacker->fresh()->phone_number);
        $this->assertSame(self::PHONE, $owner->fresh()->phone_number);
        $this->assertSame(2, User::query()->count());
        $this->assertGuest('web');
    }

    #[DataProvider('clients')]
    public function test_phone_claimed_by_another_account_after_the_request_is_still_rejected_at_verify(string $client): void
    {
        $user = $this->account();
        $challengeId = $this->requestLink($client, $user->email, self::PHONE);
        $owner = $this->account();
        $owner->forceFill(['phone_number' => self::PHONE, 'phone_verified_at' => now()])->save();

        $this->verifyLink($client, self::PHONE, $challengeId, '123456')->assertUnprocessable()->assertJsonValidationErrors('otp');

        $this->assertNull($user->fresh()->phone_number);
        $this->assertSame(self::PHONE, $owner->fresh()->phone_number);
        $this->assertGuest('web');
    }

    #[DataProvider('clients')]
    public function test_a_login_challenge_for_the_same_phone_cannot_be_replayed_as_a_link(string $client): void
    {
        $user = $this->account();
        $loginResponse = $this->postJson("/api/v1/{$client}/auth/otp/request", ['phone' => self::PHONE])->assertAccepted();

        $this->verifyLink($client, self::PHONE, $loginResponse->json('challenge_id'), '123456')->assertUnprocessable();

        $this->assertNull($user->fresh()->phone_number);
    }

    #[DataProvider('clients')]
    public function test_link_endpoints_are_public_and_carry_the_otp_throttles(string $client): void
    {
        $request = Route::getRoutes()->getByName("api.{$client}.auth.phone.link.request");
        $verify = Route::getRoutes()->getByName("api.{$client}.auth.phone.link.verify");

        $this->assertNotNull($request);
        $this->assertNotNull($verify);
        $this->assertContains('throttle:customer-otp-request', $request->gatherMiddleware());
        $this->assertContains('throttle:customer-otp-verify', $verify->gatherMiddleware());
        $this->assertNotContains('auth:sanctum', $request->gatherMiddleware());
        $this->assertNotContains('auth:sanctum', $verify->gatherMiddleware());
    }

    #[DataProvider('clients')]
    public function test_verify_endpoint_is_rate_limited_per_phone_after_ten_attempts(string $client): void
    {
        $payload = ['phone' => self::PHONE, 'challenge_id' => '11111111-1111-4111-8111-111111111111', 'otp' => '000000'];

        for ($i = 0; $i < 10; $i++) {
            $this->postJson("/api/v1/{$client}/auth/phone/link/verify", $payload)->assertUnprocessable();
        }

        $this->postJson("/api/v1/{$client}/auth/phone/link/verify", $payload)->assertStatus(429);
    }

    /** @param array<string, mixed> $attributes */
    #[DataProvider('clients')]
    public function test_repeated_wrong_passwords_lock_the_account_whatever_the_ip(string $client): void
    {
        config(['auth.legacy_login_failed_limit' => 3]);
        $user = $this->account();
        foreach (['10.40.0.1', '10.40.0.2', '10.40.0.3'] as $ip) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson("/api/v1/{$client}/auth/phone/link/request", [
                'email' => $user->email, 'password' => 'wrong-password', 'phone' => self::PHONE,
            ])->assertAccepted();
        }

        // Even the right password is refused from a fresh IP until the lock decays.
        $this->withServerVariables(['REMOTE_ADDR' => '10.40.0.4'])->postJson("/api/v1/{$client}/auth/phone/link/request", [
            'email' => $user->email, 'password' => self::PASSWORD, 'phone' => self::PHONE,
        ])->assertStatus(429)->assertJsonPath('message', __('errors.auth.login_locked'));
        $this->assertDatabaseCount('website_login_otp_challenges', 0);
    }

    #[DataProvider('clients')]
    public function test_an_account_with_a_verified_phone_cannot_be_relinked_to_another_number(string $client): void
    {
        $user = $this->account();
        $user->forceFill(['phone_number' => self::PHONE, 'phone_verified_at' => now()])->save();

        $this->postJson("/api/v1/{$client}/auth/phone/link/request", [
            'email' => $user->email, 'password' => self::PASSWORD, 'phone' => self::OTHER_PHONE,
        ])->assertAccepted(); // same answer as for a wrong password: no oracle

        $this->assertDatabaseCount('website_login_otp_challenges', 0);
        $this->assertSame(self::PHONE, $user->fresh()->phone_number);
    }

    #[DataProvider('clients')]
    public function test_an_account_with_an_unverified_phone_can_still_link(string $client): void
    {
        $user = $this->account();
        $user->forceFill(['phone_number' => self::OTHER_PHONE, 'phone_verified_at' => null])->save();

        $challengeId = $this->requestLink($client, $user->email, self::PHONE);
        $this->verifyLink($client, self::PHONE, $challengeId, '123456')->assertOk();

        $this->assertSame(self::PHONE, $user->fresh()->phone_number);
    }

    private function account(array $attributes = []): User
    {
        return User::factory()->create(['status' => 'active', ...$attributes]);
    }

    private function requestLink(string $client, string $email, string $phone, string $password = self::PASSWORD): string
    {
        return (string) $this->postJson("/api/v1/{$client}/auth/phone/link/request", [
            'email' => $email,
            'password' => $password,
            'phone' => $phone,
        ])->assertAccepted()->json('challenge_id');
    }

    private function verifyLink(string $client, string $phone, string $challengeId, string $otp): TestResponse
    {
        return $this->postJson("/api/v1/{$client}/auth/phone/link/verify", ['phone' => $phone, 'challenge_id' => $challengeId, 'otp' => $otp]);
    }
}
