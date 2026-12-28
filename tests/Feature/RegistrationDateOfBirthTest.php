<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Owner decision MOB-07: phone-OTP registration takes date_of_birth and enforces 18+ on the server. */
final class RegistrationDateOfBirthTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+919876543277';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    }

    /** @return array<string, array{string}> */
    public static function surfaces(): array
    {
        return [
            'app' => ['/api/v1/app/auth'],
            'mobile alias' => ['/api/mobile/v1/auth'],
            'website' => ['/api/v1/website/auth'],
        ];
    }

    /** @dataProvider surfaces */
    public function test_under_18_by_one_day_is_rejected_and_code_stays_usable(string $base): void
    {
        [$challengeId, $token] = $this->handoff($base);
        $tooYoung = now('Asia/Kolkata')->subYearsNoOverflow(18)->addDay()->toDateString();

        $this->register($base, $challengeId, $token, ['date_of_birth' => $tooYoung])
            ->assertUnprocessable()->assertJsonValidationErrors(['date_of_birth']);
        $this->assertDatabaseMissing('users', ['phone_number' => self::PHONE]);

        // The rejected DOB did not burn the verified code: the same handoff still registers.
        $this->register($base, $challengeId, $token, ['date_of_birth' => '1995-01-01'])->assertCreated();
    }

    /** @dataProvider surfaces */
    public function test_exactly_18_today_passes_and_is_stored(string $base): void
    {
        [$challengeId, $token] = $this->handoff($base);
        $eighteenToday = now('Asia/Kolkata')->subYearsNoOverflow(18)->toDateString();

        $this->register($base, $challengeId, $token, ['date_of_birth' => $eighteenToday])->assertCreated();

        $user = User::query()->where('phone_number', self::PHONE)->firstOrFail();
        self::assertSame($eighteenToday, $user->profile->date_of_birth->toDateString());
        self::assertSame('registration', $user->profile->date_of_birth_confirmation_source);
        self::assertNotNull($user->profile->date_of_birth_confirmed_at);
    }

    /** @dataProvider surfaces */
    public function test_missing_malformed_or_too_old_dob_is_rejected(string $base): void
    {
        [$challengeId, $token] = $this->handoff($base);

        $this->register($base, $challengeId, $token, [])
            ->assertUnprocessable()->assertJsonValidationErrors(['date_of_birth']);
        foreach (['not-a-date', '2024-13-45', now('Asia/Kolkata')->subYearsNoOverflow(111)->toDateString(), '1800-01-01'] as $bad) {
            $this->register($base, $challengeId, $token, ['date_of_birth' => $bad])
                ->assertUnprocessable()->assertJsonValidationErrors(['date_of_birth']);
        }
        $this->assertDatabaseMissing('users', ['phone_number' => self::PHONE]);
    }

    /** @dataProvider surfaces */
    public function test_missing_dob_with_config_off_stores_none_and_the_member_is_asked(string $base): void
    {
        config(['auth.registration_requires_date_of_birth' => false]);
        [$challengeId, $token] = $this->handoff($base);

        $this->register($base, $challengeId, $token, [])->assertCreated()->assertJsonPath('user.age_check', 'required');

        $user = User::query()->where('phone_number', self::PHONE)->firstOrFail();
        self::assertNull($user->profile->date_of_birth);
        self::assertNull($user->profile->date_of_birth_confirmed_at);
    }

    public function test_config_off_still_rejects_an_underage_dob_when_one_is_sent(): void
    {
        config(['auth.registration_requires_date_of_birth' => false]);
        [$challengeId, $token] = $this->handoff('/api/v1/app/auth');

        $this->register('/api/v1/app/auth', $challengeId, $token, ['date_of_birth' => now('Asia/Kolkata')->subYearsNoOverflow(17)->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors(['date_of_birth']);
    }

    public function test_leap_day_does_not_overflow_the_18_year_bound(): void
    {
        Carbon::setTestNow(Carbon::parse('2028-02-29 10:00:00', 'Asia/Kolkata'));
        [$challengeId, $token] = $this->handoff('/api/v1/app/auth');

        // Turns 18 on 1 Mar 2028, so he is 17 on 29 Feb.
        $this->register('/api/v1/app/auth', $challengeId, $token, ['date_of_birth' => '2010-03-01'])
            ->assertUnprocessable()->assertJsonValidationErrors(['date_of_birth']);
        $this->register('/api/v1/app/auth', $challengeId, $token, ['date_of_birth' => '2010-02-28'])->assertCreated();
    }

    public function test_the_bound_uses_the_india_date_when_utc_is_still_the_day_before(): void
    {
        // 00:30 IST on 19 Dec 2026.
        Carbon::setTestNow(Carbon::parse('2026-12-18T19:00:00Z'));
        [$challengeId, $token] = $this->handoff('/api/v1/app/auth');

        $this->register('/api/v1/app/auth', $challengeId, $token, ['date_of_birth' => '2008-12-19'])->assertCreated();
    }

    /** @return array{string, string} */
    private function handoff(string $base): array
    {
        Carbon::setTestNow(now());
        $challengeId = $this->postJson("$base/otp/request", ['phone' => self::PHONE])->assertAccepted()->json('challenge_id');
        $handoff = $this->postJson("$base/otp/verify", ['phone' => self::PHONE, 'challenge_id' => $challengeId, 'otp' => '123456'])
            ->assertAccepted()->json();

        return [$challengeId, $handoff['registration_token']];
    }

    /** @param array<string, mixed> $extra */
    private function register(string $base, string $challengeId, string $token, array $extra): TestResponse
    {
        return $this->postJson("$base/register", [
            'phone' => self::PHONE,
            'challenge_id' => $challengeId,
            'registration_token' => $token,
            'name' => 'Dob Member',
            'city' => 'Kochi',
            'account_type' => 'boy',
            'adult_consent' => true,
            ...$extra,
        ]);
    }
}
