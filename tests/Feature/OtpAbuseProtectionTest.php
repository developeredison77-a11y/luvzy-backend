<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\WebsiteLoginOtpChallenge;
use App\Support\Auth\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class OtpAbuseProtectionTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+919876543210';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- M-01

    public function test_registration_limiter_never_uses_an_empty_key_and_separates_phones_and_ips(): void
    {
        $limiter = RateLimiter::limiter('customer-register');
        $a = $limiter(Request::create('/x', 'POST', ['phone' => '+919876500001'], [], [], ['REMOTE_ADDR' => '10.0.0.1']));
        $b = $limiter(Request::create('/x', 'POST', ['phone' => '+919876500002'], [], [], ['REMOTE_ADDR' => '10.0.0.2']));

        foreach ([...$a, ...$b] as $limit) {
            $this->assertNotSame('', (string) $limit->key);
        }
        $this->assertEmpty(array_intersect(array_map(fn ($l) => $l->key, $a), array_map(fn ($l) => $l->key, $b)));

        $legacy = RateLimiter::limiter('customer-auth');
        foreach ($legacy(Request::create('/x', 'POST', [], [], [], ['REMOTE_ADDR' => '10.0.0.1'])) as $limit) {
            $this->assertNotSame('', (string) $limit->key);
        }
    }

    public function test_one_client_exhausting_its_register_budget_does_not_block_other_clients(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.9.0.1'])
                ->postJson('/api/v1/website/auth/register', ['phone' => self::PHONE])->assertStatus(422);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.0.1'])
            ->postJson('/api/v1/website/auth/register', ['phone' => self::PHONE])->assertStatus(429);

        for ($i = 1; $i <= 9; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.9.1.'.$i])
                ->postJson('/api/v1/website/auth/register', ['phone' => '+9198765001'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)])
                ->assertStatus(422);
        }
    }

    // ---- M-02: guess budget (hard lock per phone+requester, soft brake per phone)

    public function test_a_requester_is_locked_out_after_too_many_wrong_codes_across_challenges(): void
    {
        config(['auth.otp_phone_failed_limit' => 10, 'auth.otp_keep_pending_seconds' => 0]);
        $ip = '10.5.0.1';
        for ($round = 0; $round < 2; $round++) {
            $challenge = $this->requestOtp(self::PHONE, $ip);
            for ($i = 0; $i < 5; $i++) {
                $this->verify($challenge, '000000', $ip)->assertStatus(422);
            }
        }

        $this->travel(11)->minutes(); // past the route's own 10 checks per 10 minutes; the per-phone lock is 24 h
        // The 11th check is refused without evaluating the code, and so is a new code request from the same IP.
        $this->verify($challenge, '123456', $ip)->assertStatus(429)->assertJsonPath('message', __('errors.auth.otp_locked'));
        $this->assertNull(WebsiteLoginOtpChallenge::query()->findOrFail($challenge)->consumed_at);
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/v1/website/auth/otp/request', ['phone' => self::PHONE])
            ->assertStatus(429)->assertJsonPath('message', __('errors.auth.otp_locked'));
    }

    public function test_a_stranger_cannot_lock_the_owner_out(): void
    {
        config(['auth.otp_phone_failed_limit' => 3]);
        $strangerChallenge = $this->requestOtp(self::PHONE, '10.6.6.6');
        for ($i = 0; $i < 3; $i++) {
            $this->verify($strangerChallenge, '000000', '10.6.6.6')->assertStatus(422);
        }
        $this->verify($strangerChallenge, '123456', '10.6.6.6')->assertStatus(429);

        // The owner, from another network, can still request and verify.
        $owner = $this->requestOtp(self::PHONE, '10.6.0.1');
        $this->verify($owner, '123456', '10.6.0.1')->assertStatus(202);
    }

    public function test_many_requesters_are_slowed_by_the_soft_brake_and_the_guess_budget_stays_bounded(): void
    {
        config(['auth.otp_phone_brake_threshold' => 3, 'auth.otp_phone_failed_limit' => 10]);
        $challenges = [];
        foreach (range(1, 6) as $i) {
            $challenges[$i] = $this->requestOtp(self::PHONE, '10.20.0.'.$i);
        }
        // Three wrong guesses from three different IPs trip the brake for the phone.
        foreach ([1, 2, 3] as $i) {
            $this->verify($challenges[$i], '000000', '10.20.0.'.$i)->assertStatus(422);
        }

        // Braked: the next check passes the interval gate, but a wrong code voids its challenge (one guess per challenge).
        $this->verify($challenges[4], '000000', '10.20.0.4')->assertStatus(422);
        $this->assertSame(5, (int) WebsiteLoginOtpChallenge::query()->findOrFail($challenges[4])->attempts);
        $this->verify($challenges[4], '123456', '10.20.0.4')->assertStatus(429)->assertJsonPath('message', __('errors.auth.otp_brake'));

        // Another IP inside the interval is refused too: at most one evaluated guess per minute for the phone.
        $this->verify($challenges[5], '000000', '10.20.0.5')->assertStatus(429);
        $this->assertSame(0, (int) WebsiteLoginOtpChallenge::query()->findOrFail($challenges[5])->attempts);

        // After the interval the owner still gets in with a correct code.
        $this->travel(61)->seconds();
        $this->verify($challenges[6], '123456', '10.20.0.6')->assertStatus(202);
    }

    public function test_the_owners_successful_verification_resets_the_phones_failure_counters(): void
    {
        $key = 'otp-phone-failed:'.PhoneNumber::fingerprint(self::PHONE);
        $challenge = $this->requestOtp(self::PHONE, '10.21.0.1');
        $this->verify($challenge, '000000', '10.21.0.1')->assertStatus(422);
        $this->assertSame(1, RateLimiter::attempts($key));

        $this->verify($challenge, '123456', '10.21.0.1')->assertStatus(202);
        $this->assertSame(0, RateLimiter::attempts($key));
    }

    public function test_a_locked_requester_is_refused_before_the_code_is_evaluated(): void
    {
        config(['auth.otp_phone_failed_limit' => 2]);
        $challenge = $this->requestOtp(self::PHONE, '10.22.0.1');
        $this->verify($challenge, '000000', '10.22.0.1')->assertStatus(422);
        $this->verify($challenge, '000000', '10.22.0.1')->assertStatus(422);
        $before = (int) WebsiteLoginOtpChallenge::query()->findOrFail($challenge)->attempts;

        $this->verify($challenge, '123456', '10.22.0.1')->assertStatus(429);
        $this->assertSame($before, (int) WebsiteLoginOtpChallenge::query()->findOrFail($challenge)->attempts);
        $this->assertNull(WebsiteLoginOtpChallenge::query()->findOrFail($challenge)->verified_at);
        // The counter is incremented before the check, so the budget is exactly the limit (no check-then-count gap).
        $this->assertSame(3, RateLimiter::attempts('otp-attempts:'.PhoneNumber::fingerprint(self::PHONE).'|'.hash('sha256', '10.22.0.1')));
    }

    public function test_code_requests_are_capped_per_phone_and_requester_not_per_phone_alone(): void
    {
        config(['auth.otp_requester_daily_limit' => 3, 'auth.otp_phone_hourly_limit' => 100, 'auth.otp_phone_daily_ceiling' => 100]);
        for ($i = 0; $i < 3; $i++) {
            $this->requestOtp(self::PHONE, '10.8.0.1');
        }
        $this->travel(11)->minutes(); // past the route's own 3 per 10 minutes
        $this->withServerVariables(['REMOTE_ADDR' => '10.8.0.1'])->postJson('/api/v1/website/auth/otp/request', ['phone' => self::PHONE])
            ->assertStatus(429)->assertJsonPath('message', __('errors.auth.otp_daily_limit'));

        // The owner on another IP is not affected by the stranger's cap.
        $this->requestOtp(self::PHONE, '10.8.0.2');
    }

    public function test_the_per_phone_daily_ceiling_is_a_generous_cost_brake(): void
    {
        $this->assertGreaterThanOrEqual(50, (int) config('auth.otp_phone_daily_ceiling'));
        config(['auth.otp_requester_daily_limit' => 100, 'auth.otp_phone_hourly_limit' => 100, 'auth.otp_phone_daily_ceiling' => 3]);
        for ($i = 1; $i <= 3; $i++) {
            $this->requestOtp(self::PHONE, '10.9.1.'.$i);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.9.1.9'])->postJson('/api/v1/website/auth/otp/request', ['phone' => self::PHONE])
            ->assertStatus(429);
    }

    public function test_one_ip_cannot_spread_its_daily_budget_over_many_numbers(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        // The shipped default is 500 (shared carrier IPs); a small cap keeps this test fast.
        $this->assertSame(500, (int) config('auth.otp_requester_all_numbers_daily_limit'));
        config([
            'auth.otp_global_hourly_limit' => 0,
            'auth.otp_phone_hourly_limit' => 100,
            'auth.otp_requester_all_numbers_daily_limit' => 20,
        ]);

        foreach (range(1, 20) as $i) {
            $this->requestOtp('+9198765'.str_pad((string) (10000 + $i), 5, '0', STR_PAD_LEFT), '10.40.0.1');
        }
        $this->withServerVariables(['REMOTE_ADDR' => '10.40.0.1'])->postJson('/api/v1/website/auth/otp/request', ['phone' => '+919876520021'])
            ->assertStatus(429)->assertJsonPath('message', __('errors.auth.otp_daily_limit'));

        // Another IP is unaffected.
        $this->requestOtp('+919876520021', '10.40.0.2');
    }

    public function test_an_active_members_number_is_exempt_from_the_per_phone_daily_ceiling_but_not_the_hourly_cap(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['auth.otp_phone_daily_ceiling' => 50, 'auth.otp_phone_hourly_limit' => 100, 'auth.otp_global_hourly_limit' => 0]);
        $member = User::factory()->create(['status' => 'active']);
        $member->forceFill(['phone_number' => self::PHONE])->save();

        // Strangers from 50 different IPs fill what would be the ceiling.
        foreach (range(1, 50) as $i) {
            $this->requestOtp(self::PHONE, '10.41.'.intdiv($i, 250).'.'.$i);
        }
        $this->assertSame(0, RateLimiter::attempts('otp-phone-day:'.PhoneNumber::fingerprint(self::PHONE)));

        // The owner still gets a code.
        $this->requestOtp(self::PHONE, '10.41.9.9');

        // The hourly cap still applies.
        config(['auth.otp_phone_hourly_limit' => 52]);
        $this->requestOtp(self::PHONE, '10.41.9.10');
        $this->withServerVariables(['REMOTE_ADDR' => '10.41.9.11'])->postJson('/api/v1/website/auth/otp/request', ['phone' => self::PHONE])->assertStatus(429);
    }

    public function test_a_suspended_members_number_is_exempt_from_the_per_phone_daily_ceiling(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['auth.otp_phone_daily_ceiling' => 50, 'auth.otp_phone_hourly_limit' => 100, 'auth.otp_global_hourly_limit' => 0]);
        $member = User::factory()->create(['status' => 'suspended']);
        $member->forceFill(['phone_number' => self::PHONE])->save();

        foreach (range(1, 50) as $i) {
            $this->requestOtp(self::PHONE, '10.43.'.intdiv($i, 250).'.'.$i);
        }
        $this->assertSame(0, RateLimiter::attempts('otp-phone-day:'.PhoneNumber::fingerprint(self::PHONE)));

        // The deactivated owner still gets a code, so she can sign in and contact support.
        $this->requestOtp(self::PHONE, '10.43.9.9');
    }

    public function test_a_non_member_number_still_hits_the_per_phone_daily_ceiling_at_50(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['auth.otp_phone_daily_ceiling' => 50, 'auth.otp_phone_hourly_limit' => 100, 'auth.otp_global_hourly_limit' => 0]);

        foreach (range(1, 50) as $i) {
            $this->requestOtp(self::PHONE, '10.42.'.intdiv($i, 250).'.'.$i);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '10.42.9.9'])->postJson('/api/v1/website/auth/otp/request', ['phone' => self::PHONE])
            ->assertStatus(429)->assertJsonPath('message', __('errors.auth.otp_daily_limit'));
    }

    public function test_the_brake_decision_follows_the_increment_result(): void
    {
        config(['auth.otp_phone_brake_threshold' => 3, 'auth.otp_phone_failed_limit' => 100]);
        $key = 'otp-phone-failed:'.PhoneNumber::fingerprint(self::PHONE);

        // Counter at 1: this wrong guess makes it 2 (not above 3), so the challenge only loses one attempt.
        RateLimiter::increment($key, 86400);
        $a = $this->requestOtp(self::PHONE, '10.43.0.1');
        $this->verify($a, '000000', '10.43.0.1')->assertStatus(422);
        $this->assertSame(1, (int) WebsiteLoginOtpChallenge::query()->findOrFail($a)->attempts);

        // Counter at 3 after the next one; the guess after it increments to 4 (> 3) and voids its challenge.
        $b = $this->requestOtp(self::PHONE, '10.43.0.2');
        $this->verify($b, '000000', '10.43.0.2')->assertStatus(422); // counter 3
        $this->assertSame(1, (int) WebsiteLoginOtpChallenge::query()->findOrFail($b)->attempts);
        $this->travel(61)->seconds();
        $c = $this->requestOtp(self::PHONE, '10.43.0.3');
        $this->verify($c, '000000', '10.43.0.3')->assertStatus(422); // counter 4 > 3
        $this->assertSame(5, (int) WebsiteLoginOtpChallenge::query()->findOrFail($c)->attempts);
    }

    // ---- global SMS cap

    public function test_global_cap_exempts_active_accounts_and_warns_at_80_percent_and_when_hit(): void
    {
        Log::spy();
        config(['auth.otp_global_hourly_limit' => 5]);
        $member = User::factory()->create(['status' => 'active']);
        $member->forceFill(['phone_number' => '+919876500777'])->save();

        foreach (range(1, 5) as $i) {
            $this->requestOtp('+9198765001'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), '10.30.0.'.$i);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '10.30.0.9'])->postJson('/api/v1/website/auth/otp/request', ['phone' => '+919876500199'])->assertStatus(429);

        // An existing member can still sign in while new numbers are refused.
        $this->requestOtp('+919876500777', '10.30.1.1');

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, '80%'))->once();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'cap reached'))->once();
    }

    public function test_the_default_global_cap_is_high_enough_not_to_be_an_easy_target(): void
    {
        $this->assertGreaterThanOrEqual(20000, (int) config('auth.otp_global_hourly_limit'));
    }

    // ---- M-03

    public function test_a_stranger_requesting_a_code_does_not_cancel_the_owners_pending_code(): void
    {
        $owner = $this->requestOtp(self::PHONE, '10.10.0.1');
        $this->requestOtp(self::PHONE, '10.10.0.2');

        $this->assertNull(WebsiteLoginOtpChallenge::query()->findOrFail($owner)->consumed_at);
        $this->verify($owner, '123456', '10.10.0.1')->assertStatus(202);
    }

    public function test_older_pending_codes_are_cancelled_after_the_keep_window(): void
    {
        $first = $this->requestOtp(self::PHONE, '10.11.0.1');
        Carbon::setTestNow(now()->addMinutes(3));
        $this->requestOtp(self::PHONE, '10.11.0.2');

        $this->assertNotNull(WebsiteLoginOtpChallenge::query()->findOrFail($first)->consumed_at);
    }

    public function test_a_global_hourly_sms_cap_is_on_by_default(): void
    {
        $this->assertGreaterThan(0, (int) config('auth.otp_global_hourly_limit'));
    }

    // ---- M-04

    public function test_legacy_email_register_and_login_are_gone_by_default(): void
    {
        $this->postJson('/api/v1/auth/register', ['name' => 'X', 'email' => 'x@example.test', 'password' => 'Passw0rd!Passw0rd'])->assertStatus(410);
        $this->postJson('/api/v1/auth/login', ['email' => 'x@example.test', 'password' => 'whatever-pass'])->assertStatus(410);
        $this->assertSame(0, User::query()->count());
    }

    public function test_legacy_login_locks_an_account_after_repeated_failures_when_enabled(): void
    {
        config(['auth.legacy_email_auth_enabled' => true, 'auth.legacy_login_failed_limit' => 3]);
        User::factory()->create(['email' => 'lock@example.test', 'password' => 'right-password-1', 'status' => 'active']);

        for ($i = 1; $i <= 3; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.12.0.'.$i])
                ->postJson('/api/v1/auth/login', ['email' => 'lock@example.test', 'password' => 'wrong-password-'.$i])->assertStatus(422);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.12.1.1'])
            ->postJson('/api/v1/auth/login', ['email' => 'lock@example.test', 'password' => 'right-password-1'])->assertStatus(429);
    }

    private function requestOtp(string $phone, string $ip): string
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/website/auth/otp/request', ['phone' => $phone])
            ->assertAccepted()->json('challenge_id');
    }

    private function verify(string $challenge, string $otp, string $ip, string $phone = self::PHONE): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/website/auth/otp/verify', ['phone' => $phone, 'challenge_id' => $challenge, 'otp' => $otp]);
    }
}
