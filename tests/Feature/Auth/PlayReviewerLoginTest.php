<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Models\WebsiteLoginOtpChallenge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Google Play reviewer login: off by default, allowlisted + expiring, login only, ordinary OTP untouched. */
final class PlayReviewerLoginTest extends TestCase
{
    use RefreshDatabase;

    private const REVIEWER_PHONE = '+919876500001';

    private const OTHER_PHONE = '+919876500002';

    private const REVIEWER_CODE = '482913';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
        // Real random codes by SMS (Twilio faked), no demo code.
        config([
            'auth.demo_otp_enabled' => false,
            'services.apitxt.enabled' => false,
            'services.twilio.account_sid' => 'AC'.str_repeat('a', 32),
            'services.twilio.auth_token' => 'test-auth-token',
            'services.twilio.from' => '+15555550100',
        ]);
        Http::fake();
    }

    private function enableReviewer(array $override = []): void
    {
        config(['auth.play_reviewer' => array_merge([
            'enabled' => true,
            'phones' => self::REVIEWER_PHONE,
            'code_hash' => Hash::make(self::REVIEWER_CODE),
            'expires_at' => now()->addDays(7)->toIso8601String(),
        ], $override)]);
    }

    private function member(string $phone, string $status = 'active'): User
    {
        $user = User::factory()->create(['status' => $status]);
        $user->forceFill(['phone_number' => $phone, 'phone_verified_at' => now()])->save();

        return $user;
    }

    private function request(string $phone, string $client = 'website'): string
    {
        return $this->postJson("/api/v1/{$client}/auth/otp/request", ['phone' => $phone])->assertAccepted()->json('challenge_id');
    }

    private function verify(string $phone, string $challengeId, string $code, string $client = 'website')
    {
        return $this->postJson("/api/v1/{$client}/auth/otp/verify", ['phone' => $phone, 'challenge_id' => $challengeId, 'otp' => $code]);
    }

    private function smsCount(): int
    {
        return Http::recorded()->count();
    }

    public function test_disabled_by_default_in_config(): void
    {
        $this->assertFalse((bool) config('auth.play_reviewer.enabled'));
    }

    public function test_reviewer_signs_in_with_reviewer_code_without_sms_and_is_audited(): void
    {
        $this->enableReviewer();
        $user = $this->member(self::REVIEWER_PHONE);
        Log::spy();

        $challengeId = $this->request(self::REVIEWER_PHONE);
        $this->assertSame(0, $this->smsCount());

        $this->verify(self::REVIEWER_PHONE, $challengeId, self::REVIEWER_CODE)->assertOk()->assertJsonPath('user.id', $user->id);
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNotNull(WebsiteLoginOtpChallenge::query()->findOrFail($challengeId)->consumed_at);

        Log::shouldHaveReceived('notice')->withArgs(static fn (string $m, array $c = []): bool => str_contains($m, 'challenge issued') && $c === ['user_id' => $user->id, 'phone_last4' => '0001'])->once();
        Log::shouldHaveReceived('notice')->withArgs(static fn (string $m, array $c = []): bool => str_contains($m, 'signed in') && ! str_contains(json_encode($c), self::REVIEWER_CODE))->once();
    }

    public function test_reviewer_works_on_the_app_client_too(): void
    {
        $this->enableReviewer();
        $user = $this->member(self::REVIEWER_PHONE);

        $challengeId = $this->request(self::REVIEWER_PHONE, 'app');
        $this->verify(self::REVIEWER_PHONE, $challengeId, self::REVIEWER_CODE, 'app')->assertOk()->assertJsonPath('user.id', $user->id);
        $this->assertSame(0, $this->smsCount());
    }

    public function test_wrong_reviewer_code_fails_counts_attempts_and_is_logged(): void
    {
        $this->enableReviewer();
        $this->member(self::REVIEWER_PHONE);
        Log::spy();

        $challengeId = $this->request(self::REVIEWER_PHONE);
        $this->verify(self::REVIEWER_PHONE, $challengeId, '000000')->assertUnprocessable();

        $this->assertSame(1, WebsiteLoginOtpChallenge::query()->findOrFail($challengeId)->attempts);
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $m, array $c = []): bool => str_contains($m, 'wrong code') && ! str_contains(json_encode($c), '000000'))->once();
        $this->assertGuest('web');
    }

    public function test_challenge_locks_after_five_wrong_codes_even_with_the_right_reviewer_code(): void
    {
        $this->enableReviewer();
        $this->member(self::REVIEWER_PHONE);
        $challengeId = $this->request(self::REVIEWER_PHONE);

        foreach (range(1, 5) as $i) {
            $this->verify(self::REVIEWER_PHONE, $challengeId, '10000'.$i)->assertUnprocessable();
        }
        $this->verify(self::REVIEWER_PHONE, $challengeId, self::REVIEWER_CODE)->assertUnprocessable();
        $this->assertGuest('web');
    }

    public function test_reviewer_challenge_expires_after_five_minutes(): void
    {
        $this->enableReviewer();
        $this->member(self::REVIEWER_PHONE);
        $challengeId = $this->request(self::REVIEWER_PHONE);

        $this->travel(6)->minutes();
        $this->verify(self::REVIEWER_PHONE, $challengeId, self::REVIEWER_CODE)->assertUnprocessable();
    }

    public function test_reviewer_code_does_not_work_for_a_non_allowlisted_phone_and_ordinary_codes_still_work(): void
    {
        $this->enableReviewer();
        $this->member(self::REVIEWER_PHONE);
        $ordinary = $this->member(self::OTHER_PHONE);

        $challengeId = $this->request(self::OTHER_PHONE);
        $this->assertSame(1, $this->smsCount());
        $this->verify(self::OTHER_PHONE, $challengeId, self::REVIEWER_CODE)->assertUnprocessable();

        $sent = null;
        Http::assertSent(function (Request $request) use (&$sent): bool {
            preg_match('/sign-in code is (\d{6})\./', (string) $request['Body'], $m);
            $sent = $m[1] ?? null;

            return $sent !== null;
        });
        $this->assertNotSame(self::REVIEWER_CODE, $sent);
        $this->verify(self::OTHER_PHONE, $challengeId, (string) $sent)->assertOk()->assertJsonPath('user.id', $ordinary->id);
    }

    public function test_reviewer_code_does_not_work_when_disabled(): void
    {
        $this->enableReviewer(['enabled' => false]);
        $this->member(self::REVIEWER_PHONE);

        $challengeId = $this->request(self::REVIEWER_PHONE);
        $this->assertSame(1, $this->smsCount());
        $this->verify(self::REVIEWER_PHONE, $challengeId, self::REVIEWER_CODE)->assertUnprocessable();
    }

    /** @return array<string, array{array<string, string>}> */
    public static function unsafeConfigs(): array
    {
        return [
            'expired' => [['expires_at' => '2020-01-01T00:00:00+00:00']],
            'no expiry' => [['expires_at' => '']],
            'invalid expiry' => [['expires_at' => 'not a date']],
            'relative expiry never expires' => [['expires_at' => '+7 days']],
            'relative word expiry' => [['expires_at' => 'tomorrow']],
            'date only expiry' => [['expires_at' => '2099-01-15']],
            'no offset expiry' => [['expires_at' => '2099-01-15T18:00:00']],
            'more than 30 days ahead' => [['expires_at' => '2099-01-15T18:00:00+05:30']],
            'no hash' => [['code_hash' => '']],
        ];
    }

    /** @param array<string, string> $override */
    #[DataProvider('unsafeConfigs')]
    public function test_reviewer_code_does_not_work_when_expired_or_without_expiry_or_hash(array $override): void
    {
        $this->member(self::REVIEWER_PHONE);
        $this->enableReviewer($override);

        $challengeId = $this->request(self::REVIEWER_PHONE);
        $this->assertSame(1, $this->smsCount());
        $this->verify(self::REVIEWER_PHONE, $challengeId, self::REVIEWER_CODE)->assertUnprocessable();
        $this->assertGuest('web');
    }

    public function test_a_valid_absolute_expiry_with_an_offset_or_z_works(): void
    {
        $expiries = [
            '+919876500011' => now()->addDays(10)->setTimezone('Asia/Kolkata')->format('Y-m-d\\TH:i:sP'),
            '+919876500012' => now()->addDays(10)->utc()->format('Y-m-d\\TH:i:s\\Z'),
        ];
        foreach ($expiries as $phone => $expiry) {
            $this->enableReviewer(['expires_at' => $expiry, 'phones' => $phone]);
            $user = $this->member($phone);

            $challengeId = $this->request($user->phone_number);
            $this->assertSame(0, $this->smsCount(), $expiry);
            $this->verify($user->phone_number, $challengeId, self::REVIEWER_CODE)->assertOk();
            Http::fake();
            $this->app['auth']->guard('web')->logout();
        }
    }

    private function wrongCodeKey(): string
    {
        return 'play-reviewer:wrong-codes:'.hash('sha256', (string) config('auth.play_reviewer.code_hash'));
    }

    public function test_twenty_wrong_reviewer_codes_in_total_switch_the_reviewer_path_off_until_the_code_is_rotated(): void
    {
        $this->enableReviewer();
        $this->member(self::REVIEWER_PHONE);
        Cache::put($this->wrongCodeKey(), 18, now()->addDay());
        Log::spy();

        $challengeId = $this->request(self::REVIEWER_PHONE);
        $this->verify(self::REVIEWER_PHONE, $challengeId, '000001')->assertUnprocessable();
        $this->assertSame(19, (int) Cache::get($this->wrongCodeKey()));
        // Still on: the right code works for a fresh challenge.
        $this->assertSame(0, $this->smsCount());

        $second = $this->request(self::REVIEWER_PHONE);
        $this->verify(self::REVIEWER_PHONE, $second, '000002')->assertUnprocessable();
        $this->assertSame(20, (int) Cache::get($this->wrongCodeKey()));
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $m, array $c = []): bool => str_contains($m, 'switched off') && $c === ['phone_last4' => '0001'])->once();

        // Cut off: a request now sends a real SMS, and the reviewer code no longer signs in.
        $third = $this->request(self::REVIEWER_PHONE);
        $this->assertSame(1, $this->smsCount());
        $this->verify(self::REVIEWER_PHONE, $third, self::REVIEWER_CODE)->assertUnprocessable();
        $this->assertGuest('web');
        $this->assertSame(20, (int) Cache::get($this->wrongCodeKey()));

        // Rotating the code (new hash) resets the count.
        $this->travel(2)->hours();
        $this->enableReviewer();
        $user = User::query()->where('phone_number', self::REVIEWER_PHONE)->firstOrFail();
        $fresh = $this->request(self::REVIEWER_PHONE);
        $this->verify(self::REVIEWER_PHONE, $fresh, self::REVIEWER_CODE)->assertOk()->assertJsonPath('user.id', $user->id);
    }

    public function test_expiry_reached_between_request_and_verify_blocks_the_reviewer_code(): void
    {
        $this->enableReviewer(['expires_at' => now()->addMinutes(2)->toIso8601String()]);
        $this->member(self::REVIEWER_PHONE);
        $challengeId = $this->request(self::REVIEWER_PHONE);

        $this->travel(3)->minutes();
        $this->verify(self::REVIEWER_PHONE, $challengeId, self::REVIEWER_CODE)->assertUnprocessable();
    }

    public function test_allowlisted_phone_without_an_account_gets_no_special_path(): void
    {
        $this->enableReviewer();
        $usersBefore = User::query()->count();

        $challengeId = $this->request(self::REVIEWER_PHONE);
        $this->assertSame(1, $this->smsCount());
        $this->verify(self::REVIEWER_PHONE, $challengeId, self::REVIEWER_CODE)->assertUnprocessable();
        $this->assertSame($usersBefore, User::query()->count());
        $this->assertGuest('web');
    }

    public function test_allowlisted_phone_of_a_suspended_account_gets_no_special_path(): void
    {
        $this->enableReviewer();
        $this->member(self::REVIEWER_PHONE, 'suspended');

        $challengeId = $this->request(self::REVIEWER_PHONE);
        $this->assertSame(1, $this->smsCount());
        $this->verify(self::REVIEWER_PHONE, $challengeId, self::REVIEWER_CODE)->assertUnprocessable();
    }

    public function test_allowlist_is_normalised_and_matches_exactly(): void
    {
        $this->enableReviewer(['phones' => ' 98765 00003 , +91 98765-00001 ']);
        $this->member(self::REVIEWER_PHONE);
        $this->member('+919876500004');

        $challengeId = $this->request(self::REVIEWER_PHONE);
        $this->verify(self::REVIEWER_PHONE, $challengeId, self::REVIEWER_CODE)->assertOk();

        $other = $this->request('+919876500004');
        $this->verify('+919876500004', $other, self::REVIEWER_CODE)->assertUnprocessable();
    }

    public function test_reviewer_code_is_not_accepted_for_account_deletion(): void
    {
        $this->enableReviewer();
        $this->member(self::REVIEWER_PHONE);

        $challengeId = $this->postJson('/api/v1/website/account/deletion/otp', ['phone' => self::REVIEWER_PHONE])->assertOk()->json('challenge_id');
        $this->postJson('/api/v1/website/account/deletion/confirm', [
            'phone' => self::REVIEWER_PHONE, 'challenge_id' => $challengeId, 'otp' => self::REVIEWER_CODE, 'confirmation' => 'DELETE',
        ])->assertUnprocessable();
        $this->assertNotNull(User::query()->where('phone_number', self::REVIEWER_PHONE)->first());
    }
}
