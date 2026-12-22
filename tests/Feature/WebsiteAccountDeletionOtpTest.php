<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use App\Models\User;
use App\Models\UserStatusHistory;
use App\Models\WebsiteLoginOtpChallenge;
use App\Services\Account\AccountAlreadyClosed;
use App\Services\Account\AccountDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Signed-out account deletion from the website: SMS code to the account phone (SMS faked, APITxT is never called). */
final class WebsiteAccountDeletionOtpTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+919876543210';

    private const OTHER_PHONE = '+919876500001';

    private bool $smsFails = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
        config([
            'services.apitxt.enabled' => true,
            'services.apitxt.auth_key' => 'fake-apitxt-key-k3y',
            'services.apitxt.base_url' => 'https://apitxt.com',
            'services.apitxt.otp_endpoint' => '/api/sendOTP',
            'services.apitxt.channel' => 'sms',
            'services.apitxt.country' => '91',
        ]);
        Http::preventStrayRequests();
        Http::fake(fn () => $this->smsFails ? Http::response(['status' => 'error', 'message' => 'boom'], 500) : Http::response(['status' => 'success']));
    }

    public function test_registered_and_unregistered_numbers_get_the_same_answer_but_only_the_account_gets_an_sms(): void
    {
        $this->member();

        $registered = $this->requestOtp(self::PHONE)->assertOk();
        Http::assertSentCount(1);
        $unregistered = $this->requestOtp(self::OTHER_PHONE)->assertOk();
        Http::assertSentCount(1);

        $this->assertSame(array_keys($registered->json()), array_keys($unregistered->json()));
        $this->assertSame($registered->json('message'), $unregistered->json('message'));
        $this->assertSame('If this number has an account, we sent a code.', $unregistered->json('message'));
        $this->assertTrue(Str::isUuid($unregistered->json('challenge_id')));
        // The unregistered number gets a real, undelivered challenge row (no user), so it behaves exactly like a member for the brakes.
        $this->assertSame(2, WebsiteLoginOtpChallenge::query()->count());
        $decoy = WebsiteLoginOtpChallenge::query()->findOrFail($unregistered->json('challenge_id'));
        $this->assertNull($decoy->user_id);
        $this->assertSame('website_delete', $decoy->purpose);
    }

    public function test_send_limits_count_for_unregistered_numbers_too(): void
    {
        config(['auth.otp_requester_daily_limit' => 2]);

        $this->requestOtp(self::OTHER_PHONE)->assertOk();
        $this->requestOtp(self::OTHER_PHONE)->assertOk();
        $this->requestOtp(self::OTHER_PHONE)->assertStatus(429);
        Http::assertNothingSent();
    }

    public function test_an_sms_failure_still_gives_the_neutral_answer_and_leaves_no_challenge(): void
    {
        $this->member();
        $this->smsFails = true;

        $this->requestOtp(self::PHONE)->assertOk()->assertJsonStructure(['challenge_id', 'message']);
        $this->assertSame(0, WebsiteLoginOtpChallenge::query()->count());
    }

    public function test_a_valid_code_closes_the_account_like_the_in_app_deletion(): void
    {
        $user = $this->member();
        $token = $user->createToken('luvzy-mobile')->plainTextToken;
        $this->assertNotEmpty($token);

        $challengeId = $this->requestOtp(self::PHONE)->json('challenge_id');
        $this->confirm($challengeId, $this->sentCode(), ['reason' => 'Moving <b>on</b>'])
            ->assertOk()
            ->assertJsonStructure(['message', 'closed_at']);

        $this->assertSame('suspended', $user->fresh()->status);
        $this->assertSame(0, $user->tokens()->count());
        $history = UserStatusHistory::query()->where('user_id', $user->id)->sole();
        $this->assertSame('Member requested account deletion: Moving on', $history->reason);
        $this->assertNull($history->admin_user_id);
        $this->assertNotNull(WebsiteLoginOtpChallenge::query()->findOrFail($challengeId)->consumed_at);

        // The code works once: a second confirmation is refused.
        $this->confirm($challengeId, $this->sentCode())->assertUnprocessable()->assertJsonValidationErrors('otp');
    }

    public function test_an_already_closed_account_answers_already_closed(): void
    {
        $user = $this->member(['status' => 'suspended']);

        $challengeId = $this->requestOtp(self::PHONE)->assertOk()->json('challenge_id');
        $this->confirm($challengeId, $this->sentCode())->assertOk()->assertJsonPath('already_closed', true);

        $this->assertSame('suspended', $user->fresh()->status);
        $this->assertSame(0, UserStatusHistory::query()->count());
    }

    public function test_wrong_codes_count_toward_the_attempt_limit_and_then_the_right_code_is_refused(): void
    {
        $user = $this->member();
        $challengeId = $this->requestOtp(self::PHONE)->json('challenge_id');
        $code = $this->sentCode();
        $wrong = $code === '000000' ? '000001' : '000000';

        $this->confirm($challengeId, $wrong)->assertUnprocessable()->assertJsonValidationErrors('otp');
        $this->assertSame(1, WebsiteLoginOtpChallenge::query()->findOrFail($challengeId)->attempts);

        WebsiteLoginOtpChallenge::query()->whereKey($challengeId)->update(['attempts' => 4]);
        $this->confirm($challengeId, $wrong)->assertUnprocessable()->assertJsonValidationErrors('otp');
        $this->assertSame(5, WebsiteLoginOtpChallenge::query()->findOrFail($challengeId)->attempts);

        $this->confirm($challengeId, $code)->assertUnprocessable()->assertJsonValidationErrors('otp');
        $this->assertSame('active', $user->fresh()->status);
    }

    public function test_a_login_challenge_cannot_be_used_to_delete_an_account(): void
    {
        $user = $this->member();
        $this->postJson('/api/v1/website/auth/otp/request', ['phone' => self::PHONE])->assertAccepted();
        $loginChallenge = WebsiteLoginOtpChallenge::query()->where('purpose', 'website_login')->sole();
        $this->assertSame('website_login', $loginChallenge->purpose);

        $this->confirm((string) DB::table('website_login_otp_challenges')->where('purpose', 'website_login')->value('id'), $this->sentCode())->assertUnprocessable()->assertJsonValidationErrors('otp');
        $this->assertSame('active', $user->fresh()->status);
        $this->assertSame(0, UserStatusHistory::query()->count());
    }

    public function test_a_random_challenge_id_and_a_wrong_phone_never_close_anything(): void
    {
        $user = $this->member();
        $challengeId = $this->requestOtp(self::PHONE)->json('challenge_id');
        $code = $this->sentCode();

        $this->confirm((string) Str::uuid(), $code)->assertUnprocessable();
        $this->confirm($challengeId, $code, ['phone' => self::OTHER_PHONE])->assertUnprocessable();
        $this->assertSame('active', $user->fresh()->status);
    }

    public function test_confirmation_word_is_required_and_reason_is_bounded(): void
    {
        $user = $this->member();
        $challengeId = $this->requestOtp(self::PHONE)->json('challenge_id');
        $code = $this->sentCode();

        $this->confirm($challengeId, $code, ['confirmation' => 'delete'])->assertUnprocessable()->assertJsonValidationErrors('confirmation');
        $this->confirm($challengeId, $code, ['reason' => str_repeat('x', 501)])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assertSame('active', $user->fresh()->status);
    }

    public function test_an_ongoing_call_blocks_closing_and_the_code_stays_usable(): void
    {
        $user = $this->member();
        $other = $this->member(['phone_number' => self::OTHER_PHONE]);
        CallSession::query()->create([
            'caller_id' => $user->id, 'callee_id' => $other->id, 'type' => 'audio', 'mode' => 'direct', 'status' => 'ongoing',
            'channel_name' => 'ch_'.Str::random(20), 'idempotency_key' => Str::random(20),
            'ring_expires_at' => now()->addSeconds(45), 'answered_at' => now(),
            'caller_last_seen_at' => now(), 'callee_last_seen_at' => now(),
        ]);

        $challengeId = $this->requestOtp(self::PHONE)->json('challenge_id');
        $code = $this->sentCode();
        $this->confirm($challengeId, $code)
            ->assertUnprocessable()
            ->assertJsonPath('errors.account.0', __('errors.account.close_in_call'));
        $this->assertSame('active', $user->fresh()->status);

        DB::table('call_sessions')->update(['status' => 'ended', 'ended_at' => now()]);
        $this->confirm($challengeId, $code)->assertOk()->assertJsonStructure(['closed_at']);
        $this->assertSame('suspended', $user->fresh()->status);
    }

    public function test_a_pending_withdrawal_blocks_closing(): void
    {
        $user = $this->member();
        DB::table('withdrawal_requests')->insert([
            'request_reference' => (string) Str::uuid(), 'user_id' => $user->id, 'amount_minor' => 50_000, 'currency' => 'INR',
            'status' => 'pending', 'requested_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $challengeId = $this->requestOtp(self::PHONE)->json('challenge_id');
        $this->confirm($challengeId, $this->sentCode())
            ->assertUnprocessable()
            ->assertJsonPath('errors.account.0', __('errors.account.close_withdrawal_pending'));
        $this->assertSame('active', $user->fresh()->status);
        $this->assertSame(0, UserStatusHistory::query()->count());
    }

    public function test_the_confirm_route_has_a_tight_hourly_limit(): void
    {
        $this->member();
        $challengeId = (string) Str::uuid();

        for ($i = 0; $i < 5; $i++) {
            $this->confirm($challengeId, '000000')->assertUnprocessable();
        }
        $this->confirm($challengeId, '000000')->assertStatus(429);
    }

    public function test_wrong_codes_brake_a_registered_and_an_unregistered_number_identically(): void
    {
        config(['auth.otp_phone_brake_threshold' => 3, 'auth.otp_phone_brake_interval' => 60]);
        $this->member();

        $registered = $this->requestOtp(self::PHONE)->assertOk()->json('challenge_id');
        $unregistered = $this->requestOtp(self::OTHER_PHONE)->assertOk()->json('challenge_id');
        Http::assertSentCount(1);
        $this->assertNull(WebsiteLoginOtpChallenge::query()->findOrFail($unregistered)->user_id);
        $wrong = $this->sentCode() === '000000' ? '000001' : '000000';

        $steps = [];
        foreach ([[self::PHONE, $registered, 10], [self::OTHER_PHONE, $unregistered, 20]] as [$phone, $challengeId, $ipBlock]) {
            for ($i = 1; $i <= 6; $i++) {
                // A different requester each time: only the per-phone failure counter and brake are shared.
                $response = $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$ipBlock}{$i}"])
                    ->confirm($challengeId, $wrong, ['phone' => $phone]);
                $steps[$phone][] = [$response->status(), $response->json()];
            }
        }

        $this->assertSame($steps[self::PHONE], $steps[self::OTHER_PHONE]);
        $statuses = array_column($steps[self::OTHER_PHONE], 0);
        $this->assertSame(429, end($statuses), 'The soft brake must reach the unregistered number too: '.json_encode($statuses));
        $this->assertSame(__('errors.auth.otp_brake'), $steps[self::OTHER_PHONE][5][1]['message']);
        // Nothing was sent for the unregistered number and nothing was closed.
        Http::assertSentCount(1);
        $this->assertSame('active', User::query()->where('phone_number', self::PHONE)->sole()->status);
        $this->assertSame(0, UserStatusHistory::query()->count());
    }

    public function test_a_confirm_that_loses_the_race_to_another_closing_answers_already_closed(): void
    {
        $user = $this->member();
        $challengeId = $this->requestOtp(self::PHONE)->assertOk()->json('challenge_id');
        $code = $this->sentCode();
        $this->suspendWhenTheCallsAreSettled($user);

        $this->confirm($challengeId, $code)
            ->assertOk()
            ->assertJsonPath('already_closed', true)
            ->assertJsonPath('message', __('safety.delete_account.website_already_closed'));
        $this->assertSame(0, UserStatusHistory::query()->count());
    }

    public function test_the_in_app_deletion_keeps_its_403_when_the_account_was_closed_meanwhile(): void
    {
        $user = $this->member();
        $this->suspendWhenTheCallsAreSettled($user);

        $this->actingAs($user)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])->assertForbidden();
        $this->assertSame(0, UserStatusHistory::query()->count());
    }

    public function test_the_service_throws_account_already_closed_for_an_account_that_is_not_active(): void
    {
        $user = $this->member(['status' => 'suspended']);

        $this->expectException(AccountAlreadyClosed::class);
        app(AccountDeletionService::class)->close($user, '', 'website');
    }

    /** Another closing commits between the caller's status check and the row lock: the first read of call_sessions is the hook. */
    private function suspendWhenTheCallsAreSettled(User $user): void
    {
        $done = false;
        DB::listen(function ($query) use ($user, &$done): void {
            if (! $done && str_contains($query->sql, 'call_sessions')) {
                $done = true;
                DB::table('users')->where('id', $user->id)->update(['status' => 'suspended']);
            }
        });
    }

    /** @param array<string, mixed> $override */
    private function confirm(string $challengeId, string $otp, array $override = [])
    {
        return $this->postJson('/api/v1/website/account/deletion/confirm', [
            'phone' => self::PHONE, 'challenge_id' => $challengeId, 'otp' => $otp, 'confirmation' => 'DELETE', ...$override,
        ]);
    }

    private function requestOtp(string $phone)
    {
        return $this->postJson('/api/v1/website/account/deletion/otp', ['phone' => $phone]);
    }

    private function sentCode(): string
    {
        $recorded = Http::recorded(static fn (Request $request): bool => str_contains($request->url(), 'sendOTP'));
        $this->assertNotEmpty($recorded);

        return (string) $recorded->last()[0]['otp'];
    }

    /** @param array<string, mixed> $attributes */
    private function member(array $attributes = []): User
    {
        $user = User::factory()->create();
        $user->forceFill(['phone_number' => self::PHONE, 'status' => 'active', 'is_verified' => true, ...$attributes])->save();
        $user->profile()->create(['account_type' => 'girl', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }
}
