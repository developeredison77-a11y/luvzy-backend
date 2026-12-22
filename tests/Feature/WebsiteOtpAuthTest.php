<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\WebsiteLoginOtpChallenge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class WebsiteOtpAuthTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+919876543210';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Referer' => 'http://localhost:5173/',
        ]);
    }

    public function test_local_demo_otp_works_undisclosed_and_unknown_number_gets_registration_handoff_only_after_verification(): void
    {
        $challengeId = $this->requestOtp(self::PHONE);

        $response = $this->postJson('/api/v1/website/auth/otp/verify', [
            'phone' => self::PHONE,
            'challenge_id' => $challengeId,
            'otp' => '123456',
        ])->assertAccepted()
            ->assertJsonPath('registration_required', true)
            ->assertJsonPath('challenge_id', $challengeId);

        $this->assertMatchesRegularExpression('/^\d{10}[A-Za-z0-9]{16}$/', $response->json('registration_token'));
        $this->assertNotNull(WebsiteLoginOtpChallenge::query()->findOrFail($challengeId)->verified_at);
        $this->assertGuest('web');
    }

    public function test_production_requests_send_a_random_code_without_disclosing_the_local_demo_code(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');
        config([
            'services.twilio.account_sid' => 'AC'.str_repeat('a', 32),
            'services.twilio.auth_token' => 'test-auth-token',
            'services.twilio.from' => '+15555550100',
        ]);
        Http::fake();

        $this->withHeaders(['Origin' => 'http://example.test', 'Referer' => 'http://example.test/']);
        $response = $this->postJson('/api/v1/website/auth/otp/request', ['phone' => self::PHONE])
            ->assertAccepted();

        $this->assertStringNotContainsString('123456', $response->json('message'));
        Http::assertSent(static function (Request $request): bool {
            preg_match('/Your LUVZY sign-in code is (\d{6})\./', (string) $request['Body'], $matches);

            return $request['To'] === self::PHONE
                && isset($matches[1])
                && $matches[1] !== '123456';
        });
    }

    public function test_existing_database_user_can_sign_in_and_receives_a_rotated_web_session(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->forceFill(['phone_number' => self::PHONE, 'phone_verified_at' => null])->save();
        $user->profile()->create([
            'account_type' => 'girl',
            'date_of_birth' => '1995-03-04',
            'city' => 'Mysuru',
            'notifications_enabled' => true,
        ]);
        $challengeId = $this->requestOtp(self::PHONE);

        $this->postJson('/api/v1/website/auth/otp/verify', [
            'phone' => self::PHONE,
            'challenge_id' => $challengeId,
            'otp' => '123456',
        ])->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.name', $user->name)
            ->assertJsonPath('user.profile_type', 'girl')
            ->assertJsonPath('user.city', 'Mysuru');

        $this->assertAuthenticatedAs($user, 'web');
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.id', $user->id);
        $this->assertNotNull($user->fresh()->phone_verified_at);
        $this->assertNotNull(WebsiteLoginOtpChallenge::query()->findOrFail($challengeId)->consumed_at);
        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertGuest('web');
    }

    public function test_in_app_notifications_are_on_when_registration_does_not_say(): void
    {
        $challengeId = $this->requestOtp(self::PHONE);
        $handoff = $this->postJson('/api/v1/website/auth/otp/verify', ['phone' => self::PHONE, 'challenge_id' => $challengeId, 'otp' => '123456'])->assertAccepted()->json();

        $this->postJson('/api/v1/website/auth/register', [
            'phone' => self::PHONE,
            'challenge_id' => $challengeId,
            'registration_token' => $handoff['registration_token'],
            'name' => 'Default Member',
            'account_type' => 'girl',
            'adult_consent' => true,
            'date_of_birth' => '1995-01-01',
        ])->assertCreated()->assertJsonPath('user.notifications_enabled', true);
    }

    public function test_verified_new_phone_registers_one_database_user_and_logs_it_in(): void
    {
        $challengeId = $this->requestOtp(self::PHONE);
        $handoff = $this->postJson('/api/v1/website/auth/otp/verify', [
            'phone' => self::PHONE,
            'challenge_id' => $challengeId,
            'otp' => '123456',
        ])->assertAccepted()->json();

        $this->postJson('/api/v1/website/auth/register', [
            'phone' => self::PHONE,
            'challenge_id' => $challengeId,
            'registration_token' => $handoff['registration_token'],
            'name' => 'New Website Member',
            'account_type' => 'boy',
            'notifications_enabled' => false,
            'adult_consent' => true,
            'date_of_birth' => '1995-01-01',
        ])->assertCreated()
            ->assertJsonPath('user.name', 'New Website Member')
            ->assertJsonPath('user.profile_type', 'boy')
            ->assertJsonPath('user.city', 'Kochi');

        $user = User::query()->where('phone_number', self::PHONE)->firstOrFail();
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertSame('boy', $user->profile->account_type);
        $this->assertFalse($user->profile->notifications_enabled);
        // The submitted birth date is stored as given.
        $this->assertSame('1995-01-01', $user->profile->date_of_birth->toDateString());
        $this->assertGreaterThanOrEqual(18, $user->profile->date_of_birth->age);
        $this->assertNotNull(WebsiteLoginOtpChallenge::query()->findOrFail($challengeId)->consumed_at);

        $this->postJson('/api/v1/website/auth/register', [
            'phone' => self::PHONE,
            'challenge_id' => $challengeId,
            'registration_token' => $handoff['registration_token'],
            'name' => 'Duplicate Member',
            'account_type' => 'boy',
            'adult_consent' => true,
            'date_of_birth' => '1995-01-01',
        ])->assertUnprocessable()->assertJsonValidationErrors(['challenge_id']);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_registration_saves_the_given_city_and_defaults_a_blank_one_to_kochi(): void
    {
        foreach ([
            ['+919876543210', ['city' => ' Chennai '], 'Chennai'],
            ['+919876543211', ['city' => ''], 'Kochi'],
            ['+919876543212', ['city' => "\u{00a0} \t"], 'Kochi'],
            ['+919876543213', ['city' => null], 'Kochi'],
            ['+919876543214', [], 'Kochi'],
        ] as [$phone, $extra, $expected]) {
            $challengeId = $this->requestOtp($phone);
            $handoff = $this->postJson('/api/v1/website/auth/otp/verify', ['phone' => $phone, 'challenge_id' => $challengeId, 'otp' => '123456'])->assertAccepted()->json();

            $this->postJson('/api/v1/website/auth/register', [
                'phone' => $phone,
                'challenge_id' => $challengeId,
                'registration_token' => $handoff['registration_token'],
                'name' => 'City Member',
                'account_type' => 'boy',
                'adult_consent' => true,
                'date_of_birth' => '1995-01-01',
                ...$extra,
            ])->assertCreated()->assertJsonPath('user.city', $expected);

            $profile = User::query()->where('phone_number', $phone)->firstOrFail()->profile;
            $this->assertSame($expected, $profile->city);
            $this->assertNull($profile->signup_latitude);
            $this->assertNull($profile->signup_longitude);
        }
    }

    public function test_registration_rejects_an_unusable_city(): void
    {
        $challengeId = $this->requestOtp(self::PHONE);
        $handoff = $this->postJson('/api/v1/website/auth/otp/verify', ['phone' => self::PHONE, 'challenge_id' => $challengeId, 'otp' => '123456'])->assertAccepted()->json();
        $payload = [
            'phone' => self::PHONE,
            'challenge_id' => $challengeId,
            'registration_token' => $handoff['registration_token'],
            'name' => 'City Member',
            'account_type' => 'boy',
            'adult_consent' => true,
            'date_of_birth' => '1995-01-01',
        ];

        // Also invisible control/format characters: a right-to-left override, a zero-width space and a newline.
        foreach (['K', '--', '!!!', str_repeat('a', 121), "Koch\u{202E}ilaref", "Ko\u{200B}chi", "Kochi\nBangalore"] as $city) {
            $this->postJson('/api/v1/website/auth/register', [...$payload, 'city' => $city])->assertUnprocessable()->assertJsonValidationErrors(['city']);
        }
        $this->assertDatabaseCount('users', 0);
    }

    public function test_registration_does_not_collect_or_store_a_location(): void
    {
        $challengeId = $this->requestOtp(self::PHONE);
        $handoff = $this->postJson('/api/v1/website/auth/otp/verify', ['phone' => self::PHONE, 'challenge_id' => $challengeId, 'otp' => '123456'])->assertAccepted()->json();

        // An older client may still send coordinates; they are ignored.
        $this->postJson('/api/v1/website/auth/register', [
            'phone' => self::PHONE,
            'challenge_id' => $challengeId,
            'registration_token' => $handoff['registration_token'],
            'name' => 'No Location Member',
            'account_type' => 'girl',
            'adult_consent' => true,
            'date_of_birth' => '1995-01-01',
            'latitude' => 9.9312,
            'longitude' => 76.2673,
            'location_accuracy_m' => 40,
        ])->assertCreated();

        $profile = User::query()->where('phone_number', self::PHONE)->firstOrFail()->profile;
        $this->assertNull($profile->signup_latitude);
        $this->assertNull($profile->signup_longitude);
        $this->assertNull($profile->signup_location_accuracy_m);
    }

    public function test_registration_rejects_a_phone_claimed_after_registration_proof_was_issued(): void
    {
        $challengeId = $this->requestOtp(self::PHONE);
        $handoff = $this->postJson('/api/v1/website/auth/otp/verify', [
            'phone' => self::PHONE,
            'challenge_id' => $challengeId,
            'otp' => '123456',
        ])->assertAccepted()->json();

        $existingUser = User::factory()->create(['status' => 'active']);
        $existingUser->forceFill(['phone_number' => self::PHONE])->save();

        $this->postJson('/api/v1/website/auth/register', [
            'phone' => self::PHONE,
            'challenge_id' => $challengeId,
            'registration_token' => $handoff['registration_token'],
            'name' => 'Duplicate Phone Member',
            'account_type' => 'boy',
            'adult_consent' => true,
            'date_of_birth' => '1995-01-01',
        ])->assertUnprocessable()->assertJsonValidationErrors(['phone']);

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseMissing('users', ['name' => 'Duplicate Phone Member']);
        $this->assertGuest('web');
        $this->assertNull(WebsiteLoginOtpChallenge::query()->findOrFail($challengeId)->consumed_at);
    }

    public function test_invalid_otp_is_rejected_and_fifth_failure_exhausts_challenge(): void
    {
        $challengeId = $this->requestOtp(self::PHONE);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/website/auth/otp/verify', [
                'phone' => self::PHONE,
                'challenge_id' => $challengeId,
                'otp' => '000000',
            ])->assertUnprocessable()->assertJsonValidationErrors(['otp']);
        }

        $this->assertSame(5, WebsiteLoginOtpChallenge::query()->findOrFail($challengeId)->attempts);
        $this->postJson('/api/v1/website/auth/otp/verify', [
            'phone' => self::PHONE,
            'challenge_id' => $challengeId,
            'otp' => '123456',
        ])->assertUnprocessable()->assertJsonValidationErrors(['otp']);
        $this->assertDatabaseCount('users', 0);
        $this->assertGuest('web');
    }

    public function test_invalid_and_expired_registration_proofs_do_not_create_an_account(): void
    {
        $challengeId = $this->requestOtp(self::PHONE);
        $handoff = $this->postJson('/api/v1/website/auth/otp/verify', [
            'phone' => self::PHONE,
            'challenge_id' => $challengeId,
            'otp' => '123456',
        ])->assertAccepted()->json();
        $invalidToken = ($handoff['registration_token'][0] === '0' ? '1' : '0').substr($handoff['registration_token'], 1);

        $payload = [
            'phone' => self::PHONE,
            'challenge_id' => $challengeId,
            'registration_token' => $invalidToken,
            'name' => 'Unverified Member',
            'account_type' => 'girl',
            'adult_consent' => true,
            'date_of_birth' => '1995-01-01',
        ];
        $this->postJson('/api/v1/website/auth/register', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors(['registration_token']);
        $this->assertSame(1, WebsiteLoginOtpChallenge::query()->findOrFail($challengeId)->registration_attempts);

        Carbon::setTestNow(now()->addMinutes(11));
        try {
            $this->postJson('/api/v1/website/auth/register', [
                ...$payload,
                'registration_token' => $handoff['registration_token'],
            ])->assertUnprocessable()->assertJsonValidationErrors(['challenge_id']);
        } finally {
            Carbon::setTestNow();
        }

        $this->assertDatabaseCount('users', 0);
        $this->assertGuest('web');
    }

    public function test_phone_validation_and_adult_consent_are_enforced_before_account_creation(): void
    {
        $this->postJson('/api/v1/website/auth/otp/request', ['phone' => '123'])->assertUnprocessable()->assertJsonValidationErrors(['phone']);

        $challengeId = $this->requestOtp(self::PHONE);
        $handoff = $this->postJson('/api/v1/website/auth/otp/verify', [
            'phone' => self::PHONE,
            'challenge_id' => $challengeId,
            'otp' => '123456',
        ])->assertAccepted()->json();
        $this->postJson('/api/v1/website/auth/register', [
            'phone' => self::PHONE,
            'challenge_id' => $challengeId,
            'registration_token' => $handoff['registration_token'],
            'name' => 'Consent Missing',
            'account_type' => 'girl',
            'adult_consent' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors(['adult_consent']);

        $this->assertDatabaseCount('users', 0);
        $this->assertGuest('web');
    }

    private function requestOtp(string $phone): string
    {
        $response = $this->postJson('/api/v1/website/auth/otp/request', ['phone' => $phone])
            ->assertAccepted()
            ->assertJsonStructure(['challenge_id', 'message']);

        // The demo code still works but is never shown to the member (owner decision).
        $this->assertStringNotContainsString('123456', $response->json('message'));

        return $response->json('challenge_id');
    }
}
