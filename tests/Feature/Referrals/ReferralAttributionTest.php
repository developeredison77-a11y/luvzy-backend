<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Models\Referral;
use App\Models\ReferralCode;
use App\Models\ReferralEvent;
use App\Models\User;
use App\Models\UserRiskSignal;
use App\Services\Auth\RegistrationContext;
use App\Services\Referrals\ReferralAttributionService;
use App\Services\Referrals\ReferralCodeRejected;
use App\Services\Referrals\ReferralCodeService;
use App\Services\Referrals\UserRiskSignalRecorder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Referrals\Concerns\ReferralFixtures;
use Tests\TestCase;

final class ReferralAttributionTest extends TestCase
{
    use ReferralFixtures;
    use RefreshDatabase;

    private const PHONE = '+919876543299';

    private const GENERIC = "This referral code can't be used. Check it or leave the field empty.";

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReferrals();
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    }

    /** @return array{0: string, 1: string} challenge id and registration token */
    private function verified(string $surface): array
    {
        $challengeId = $this->postJson("/api/v1/{$surface}/auth/otp/request", ['phone' => self::PHONE])->assertAccepted()->json('challenge_id');
        $handoff = $this->postJson("/api/v1/{$surface}/auth/otp/verify", ['phone' => self::PHONE, 'challenge_id' => $challengeId, 'otp' => '123456'])->assertAccepted()->json();

        return [$challengeId, $handoff['registration_token']];
    }

    /** @param array<string, mixed> $extra */
    private function register(string $surface, string $challengeId, string $token, string $type, array $extra = [])
    {
        return $this->postJson("/api/v1/{$surface}/auth/register", [
            'phone' => self::PHONE, 'challenge_id' => $challengeId, 'registration_token' => $token,
            'name' => 'New Member', 'city' => 'Pune', 'account_type' => $type, 'adult_consent' => true,
            'date_of_birth' => '1995-01-01',
        ] + $extra, ['REMOTE_ADDR' => '203.0.113.9']);
    }

    private function codeOf(User $boy): ReferralCode
    {
        return app(ReferralCodeService::class)->codeFor($boy);
    }

    public function test_app_signup_with_valid_boy_code_creates_one_pending_referral(): void
    {
        $referrer = $this->boy('Referrer');
        $code = $this->codeOf($referrer);
        [$challengeId, $token] = $this->verified('app');

        $body = $this->register('app', $challengeId, $token, 'boy', ['referral_code' => ' '.substr($code->code, 0, 4).'-'.strtolower(substr($code->code, 4)).' '])
            ->assertCreated()->json();

        self::assertStringNotContainsString('referral', json_encode($body));
        $friend = User::query()->where('phone_number', self::PHONE)->firstOrFail();
        $referral = Referral::query()->where('referred_user_id', $friend->id)->firstOrFail();
        self::assertSame($referrer->id, $referral->referrer_user_id);
        self::assertSame($code->id, $referral->referral_code_id);
        self::assertSame('app', $referral->source);
        self::assertSame('pending', $referral->status);
        self::assertSame('boy', $referral->referrer_account_type);
        self::assertSame('boy', $referral->referred_account_type);
        self::assertSame(1, ReferralEvent::query()->where('referral_id', $referral->id)->where('type', 'attributed')->count());
        self::assertDatabaseHas('user_risk_signals', [
            'user_id' => $friend->id, 'kind' => UserRiskSignal::SIGNUP_IP,
            'value_hmac' => UserRiskSignalRecorder::fingerprint(UserRiskSignal::SIGNUP_IP, '203.0.113.9'),
        ]);
    }

    public function test_website_signup_records_website_source(): void
    {
        $code = $this->codeOf($this->boy('Referrer'));
        [$challengeId, $token] = $this->verified('website');

        $this->register('website', $challengeId, $token, 'boy', ['referral_code' => $code->code])->assertCreated();

        self::assertSame('website', Referral::query()->firstOrFail()->source);
    }

    public function test_signup_without_a_code_or_with_an_empty_code_creates_no_referral_but_records_the_network(): void
    {
        [$challengeId, $token] = $this->verified('app');
        $this->register('app', $challengeId, $token, 'boy', ['referral_code' => ''])->assertCreated();

        self::assertSame(0, Referral::query()->count());
        self::assertSame(1, UserRiskSignal::query()->where('kind', UserRiskSignal::SIGNUP_IP)->count());
    }

    public function test_girl_signup_with_a_code_is_rejected_generically_and_the_token_stays_usable(): void
    {
        $code = $this->codeOf($this->boy('Referrer'));
        [$challengeId, $token] = $this->verified('app');

        $this->register('app', $challengeId, $token, 'girl', ['referral_code' => $code->code])
            ->assertStatus(422)->assertJsonPath('errors.referral_code.0', self::GENERIC);
        self::assertNull(User::query()->where('phone_number', self::PHONE)->first());
        self::assertSame(0, Referral::query()->count());

        $this->register('app', $challengeId, $token, 'girl')->assertCreated();
        self::assertSame(0, Referral::query()->count());
        // Recorded (hashed) for every account type since the fraud review F2: hosts are compared with their payers.
        self::assertSame(1, UserRiskSignal::query()->where('kind', UserRiskSignal::SIGNUP_IP)->count());
    }

    public function test_every_unusable_code_gets_the_same_answer_and_keeps_the_token(): void
    {
        $girlReferrer = $this->girl('Host');
        $girlCode = (new ReferralCode)->forceFill(['user_id' => $girlReferrer->id, 'code' => 'GGGGGGGG', 'is_active' => true]);
        $girlCode->save();
        $disabled = $this->codeOf($this->boy('Disabled'));
        $disabled->forceFill(['is_active' => false])->save();
        $suspended = $this->boy('Suspended');
        $suspendedCode = $this->codeOf($suspended);
        $suspended->forceFill(['status' => 'suspended'])->save();

        [$challengeId, $token] = $this->verified('app');
        foreach (['ZZZZZZZZ', 'not a code', $girlCode->code, $disabled->code, $suspendedCode->code] as $bad) {
            $this->register('app', $challengeId, $token, 'boy', ['referral_code' => $bad])
                ->assertStatus(422)->assertJsonPath('errors.referral_code.0', self::GENERIC);
        }
        self::assertNull(User::query()->where('phone_number', self::PHONE)->first());
    }

    public function test_sixth_failed_attempt_on_one_challenge_is_rate_limited(): void
    {
        [$challengeId, $token] = $this->verified('app');
        for ($i = 0; $i < 5; $i++) {
            $this->register('app', $challengeId, $token, 'boy', ['referral_code' => 'ZZZZZZZZ'])->assertStatus(422);
        }

        $this->register('app', $challengeId, $token, 'boy', ['referral_code' => 'ZZZZZZZZ'])
            ->assertStatus(429)->assertJsonPath('errors.referral_code.0', 'Too many referral code attempts. Leave the field empty or try again later.');
        $this->register('app', $challengeId, $token, 'boy')->assertCreated();
    }

    public function test_attribution_cannot_be_repeated_or_self_assigned(): void
    {
        $referrer = $this->boy('Referrer');
        $code = $this->codeOf($referrer);
        $friend = $this->boy('Friend');
        $service = app(ReferralAttributionService::class);
        $context = new RegistrationContext('203.0.113.9', 'challenge');

        $service->attachAtRegistration($friend, 'boy', $code->code, $context);
        try {
            $service->attachAtRegistration($friend, 'boy', $this->codeOf($this->boy('Other'))->code, $context);
            self::fail('A second attribution must fail.');
        } catch (UniqueConstraintViolationException) {
            // unique referred_user_id
        }
        self::assertSame($referrer->id, Referral::query()->where('referred_user_id', $friend->id)->sole()->referrer_user_id);

        $this->expectException(ReferralCodeRejected::class);
        $service->attachAtRegistration($referrer, 'boy', $code->code, $context);
    }

    public function test_push_device_registration_records_a_device_signal_for_every_account_type(): void
    {
        $boy = $this->boy('Boy');
        $girl = $this->girl('Girl');
        foreach ([$boy, $girl] as $user) {
            // Sanctum caches the resolved user per app instance.
            $this->app['auth']->forgetGuards();
            $token = $user->createToken('app')->plainTextToken;
            $this->withToken($token)->postJson('/api/mobile/v1/devices', ['fid' => 'device-fid-'.$user->id, 'platform' => 'android'])->assertOk();
        }

        self::assertSame(1, UserRiskSignal::query()->where('kind', UserRiskSignal::DEVICE)->where('user_id', $boy->id)->count());
        self::assertSame(1, UserRiskSignal::query()->where('kind', UserRiskSignal::DEVICE)->where('user_id', $girl->id)->count());
    }
}
