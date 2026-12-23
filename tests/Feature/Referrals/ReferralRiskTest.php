<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Models\CoinPurchase;
use App\Models\Referral;
use App\Models\ReferralCode;
use App\Models\ReferralEvent;
use App\Models\ReferralReward;
use App\Models\User;
use App\Models\UserRiskSignal;
use App\Services\Referrals\PaymentRiskSignalCollector;
use App\Services\Referrals\ReferralRewardService;
use App\Services\Referrals\ReferralRiskAssessor;
use App\Services\Referrals\UserRiskSignalRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Referrals\Concerns\ReferralFixtures;
use Tests\TestCase;

final class ReferralRiskTest extends TestCase
{
    use ReferralFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReferrals();
    }

    private function signal(User $user, string $kind, string $raw): void
    {
        app(UserRiskSignalRecorder::class)->record($user->id, $kind, $raw);
    }

    private function assess(Referral $referral): array
    {
        return app(ReferralRiskAssessor::class)->assess($referral);
    }

    public function test_a_shared_device_is_a_strong_signal_that_holds_the_reward(): void
    {
        $referral = $this->referral();
        $this->signal($referral->referrer, UserRiskSignal::DEVICE, 'fid-1');
        $this->signal($referral->referred, UserRiskSignal::DEVICE, 'fid-1');
        $this->paid($referral->referred, 50000);

        $this->assertSame(ReferralRewardService::HELD, $this->evaluate($referral));

        $reward = $this->reward($referral);
        $this->assertSame(ReferralReward::PENDING_REVIEW, $reward->status);
        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL, ReferralReward::HOLD_STRONG_RISK], $reward->hold_reasons);
        $this->assertSame(0, $this->coins($referral->referrer));
        $fresh = $referral->fresh();
        $this->assertSame(Referral::RISK_STRONG, $fresh->risk_level);
        $this->assertSame([ReferralRiskAssessor::SHARED_DEVICE], $fresh->risk_flags);
        $this->assertTrue($fresh->suspicious);
        $this->assertContains(ReferralEvent::RISK_FLAGGED, ReferralEvent::query()->where('referral_id', $referral->id)->pluck('type')->all());
    }

    public function test_every_strong_flag_is_detected(): void
    {
        foreach ([
            [UserRiskSignal::PAY_VPA, 'asha@upi', ReferralRiskAssessor::SHARED_UPI],
            [UserRiskSignal::PAY_CONTACT, '+919812345678', ReferralRiskAssessor::SHARED_PAYMENT_CONTACT],
            [UserRiskSignal::PAY_EMAIL, 'Same@Example.com', ReferralRiskAssessor::SHARED_PAYMENT_EMAIL],
        ] as [$kind, $raw, $flag]) {
            $referral = $this->referral();
            $this->signal($referral->referrer, $kind, $raw);
            $this->signal($referral->referred, $kind, strtolower($raw));

            $assessment = $this->assess($referral);
            $this->assertSame(Referral::RISK_STRONG, $assessment['level'], $flag);
            $this->assertSame([$flag], $assessment['flags']);
        }
    }

    public function test_a_payer_contact_equal_to_the_referrers_phone_is_strong(): void
    {
        $referrer = $this->boy('Referrer');
        $referrer->forceFill(['phone_number' => '+919811122233'])->save();
        $referral = $this->referral($referrer);
        $this->signal($referral->referred, UserRiskSignal::PAY_CONTACT, '9811122233');

        $this->assertSame(
            ['level' => Referral::RISK_STRONG, 'flags' => [ReferralRiskAssessor::PAYER_CONTACT_IS_REFERRER_PHONE]],
            $this->assess($referral),
        );
    }

    public function test_a_shared_signup_network_is_only_a_weak_flag_and_adds_no_hold_reason(): void
    {
        $referral = $this->referral();
        $this->signal($referral->referrer, UserRiskSignal::SIGNUP_IP, '203.0.113.10');
        $this->signal($referral->referred, UserRiskSignal::SIGNUP_IP, '203.0.113.99');
        $this->paid($referral->referred, 50000);

        $this->assertSame(ReferralRewardService::HELD, $this->evaluate($referral));
        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL], $this->reward($referral)->hold_reasons);
        $this->approveReward($referral);

        $fresh = $referral->fresh();
        $this->assertSame(Referral::RISK_WEAK, $fresh->risk_level);
        $this->assertSame([ReferralRiskAssessor::SHARED_SIGNUP_NETWORK], $fresh->risk_flags);
        $this->assertTrue($fresh->suspicious);
        $this->assertSame(500, $this->coins($referral->referrer));
    }

    public function test_three_friends_sharing_a_signal_form_a_weak_cluster(): void
    {
        $referrer = $this->boy('Referrer');
        $referrals = [];
        foreach (range(1, 3) as $i) {
            $referrals[$i] = $this->referral($referrer, $this->boy('Friend '.$i));
            $this->signal($referrals[$i]->referred, UserRiskSignal::DEVICE, 'shared-farm-device');
        }

        $this->assertSame(Referral::RISK_WEAK, $this->assess($referrals[1])['level']);
        $this->assertSame([ReferralRiskAssessor::REFERRAL_CLUSTER], $this->assess($referrals[3])['flags']);

        // Two friends are not a cluster.
        $other = $this->boy('Other');
        $pair = [$this->referral($other, $this->boy('A')), $this->referral($other, $this->boy('B'))];
        foreach ($pair as $referral) {
            $this->signal($referral->referred, UserRiskSignal::DEVICE, 'pair-device');
        }
        $this->assertSame(Referral::RISK_NONE, $this->assess($pair[0])['level']);
    }

    public function test_unrelated_members_raise_no_flag(): void
    {
        $referral = $this->referral();
        $this->signal($referral->referrer, UserRiskSignal::DEVICE, 'fid-a');
        $this->signal($referral->referred, UserRiskSignal::DEVICE, 'fid-b');

        $this->assertSame(['level' => Referral::RISK_NONE, 'flags' => []], $this->assess($referral));
    }

    public function test_the_strong_hold_can_be_switched_off(): void
    {
        $this->settings(['hold_on_strong_risk' => false]);
        $referral = $this->referral();
        $this->signal($referral->referrer, UserRiskSignal::DEVICE, 'fid-1');
        $this->signal($referral->referred, UserRiskSignal::DEVICE, 'fid-1');
        $this->paid($referral->referred, 50000);

        $this->assertSame(ReferralRewardService::HELD, $this->evaluate($referral));
        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL], $this->reward($referral)->hold_reasons);
        $this->assertSame(Referral::RISK_STRONG, $referral->fresh()->risk_level);
    }

    public function test_a_flag_after_the_credit_is_recorded_but_never_takes_the_reward_back(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 50000);
        $this->evaluateAndApprove($referral);

        $this->signal($referral->referrer, UserRiskSignal::PAY_VPA, 'x@upi');
        $this->signal($referral->referred, UserRiskSignal::PAY_VPA, 'x@upi');
        $this->assertSame(ReferralRewardService::UNCHANGED, $this->evaluate($referral));

        $this->assertSame(Referral::RISK_STRONG, $referral->fresh()->risk_level);
        $this->assertSame(500, $this->coins($referral->referrer));
    }

    public function test_review_clears_suspicion_until_a_new_flag_appears(): void
    {
        $referral = $this->referral();
        $this->signal($referral->referrer, UserRiskSignal::SIGNUP_IP, '203.0.113.10');
        $this->signal($referral->referred, UserRiskSignal::SIGNUP_IP, '203.0.113.11');
        $this->evaluate($referral);
        $this->assertTrue($referral->fresh()->suspicious);
        $admin = $this->admin();

        app(ReferralRewardService::class)->markReviewed($referral->fresh(), $admin, 'Same office wifi.');

        $reviewed = $referral->fresh();
        $this->assertFalse($reviewed->suspicious);
        $this->assertSame($admin->id, $reviewed->reviewed_by_admin_id);
        $this->assertNotNull($reviewed->reviewed_at);
        $event = ReferralEvent::query()->where('type', ReferralEvent::REVIEWED)->sole();
        $this->assertSame('Same office wifi.', $event->note);

        $this->evaluate($referral);
        $this->assertFalse($referral->fresh()->suspicious, 'the same flag does not re-raise it');

        $this->signal($referral->referrer, UserRiskSignal::DEVICE, 'fid-new');
        $this->signal($referral->referred, UserRiskSignal::DEVICE, 'fid-new');
        $this->evaluate($referral);
        $this->assertTrue($referral->fresh()->suspicious, 'a new flag does');
    }

    public function test_notes_and_code_switches_leave_an_event_trail(): void
    {
        $referral = $this->referral();
        $admin = $this->admin();
        $service = app(ReferralRewardService::class);

        $service->addNote($referral, $admin, 'Called the member.');
        $code = $service->setCodeActive($referral->code, $admin, false, 'Abuse.');

        $this->assertFalse($code->is_active);
        $this->assertSame('Abuse.', $code->disabled_reason);
        $this->assertSame(Referral::PENDING, $referral->fresh()->status, 'the referral itself stays');
        $types = ReferralEvent::query()->where('referral_id', $referral->id)->orderBy('id')->pluck('type')->all();
        $this->assertSame([ReferralEvent::NOTE, ReferralEvent::CODE_DISABLED], $types);

        $service->setCodeActive($referral->code, $admin, true);
        $this->assertTrue(ReferralCode::query()->findOrFail($referral->referral_code_id)->is_active);
        $this->assertNull(ReferralCode::query()->findOrFail($referral->referral_code_id)->disabled_reason);
        $this->assertContains(ReferralEvent::CODE_ENABLED, ReferralEvent::query()->where('referral_id', $referral->id)->pluck('type')->all());
    }

    public function test_payment_signals_are_hashed_and_raw_values_are_never_stored_or_logged(): void
    {
        $friend = $this->boy('Friend');
        $purchase = $this->paid($friend, 50000, ['provider_payment_id' => 'pay_SIG1']);
        $this->fakeGateway(['api.razorpay.com/v1/payments/pay_SIG1' => Http::response([
            'id' => 'pay_SIG1', 'vpa' => 'secret.payer@okaxis', 'contact' => '+919123456789', 'email' => 'Payer.Secret@Example.com',
        ])]);
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.json_encode($event->context);
        });

        app(PaymentRiskSignalCollector::class)->collect($purchase);

        $this->assertSame(
            [UserRiskSignal::PAY_CONTACT, UserRiskSignal::PAY_EMAIL, UserRiskSignal::PAY_VPA],
            UserRiskSignal::query()->orderBy('kind')->pluck('kind')->all(),
        );
        $this->assertSame([$purchase->id], UserRiskSignal::query()->pluck('coin_purchase_id')->unique()->values()->all());
        $stored = json_encode(DB::table('user_risk_signals')->get()->all(), JSON_THROW_ON_ERROR);
        foreach (['secret.payer', 'okaxis', '9123456789', 'Payer.Secret', 'payer.secret', 'example.com'] as $raw) {
            $this->assertStringNotContainsString($raw, $stored);
            $this->assertStringNotContainsString($raw, strtolower(implode('', $logged)));
        }
        $this->assertSame(
            UserRiskSignalRecorder::fingerprint(UserRiskSignal::PAY_EMAIL, 'payer.secret@example.com'),
            UserRiskSignal::query()->where('kind', UserRiskSignal::PAY_EMAIL)->value('value_hmac'),
        );

        // A payment is fetched once.
        app(PaymentRiskSignalCollector::class)->collect($purchase);
        Http::assertSentCount(1);
    }

    public function test_the_collector_skips_what_it_must_not_fetch(): void
    {
        $friend = $this->boy('Friend');
        $collector = app(PaymentRiskSignalCollector::class);

        $collector->collect($this->paid($friend, 1000, ['provider' => 'demo', 'mode' => null]));
        $collector->collect($this->paid($friend, 1000, ['mode' => 'live']));
        $collector->collect($this->paid($friend, 1000, ['status' => CoinPurchase::CREATED, 'provider_payment_id' => null, 'paid_at' => null]));
        $collector->collect($this->paid($friend, 1000, ['status' => CoinPurchase::FAILED]));
        config(['services.razorpay.key_secret' => '']);
        $collector->collect($this->paid($friend, 1000));

        Http::assertNothingSent();
        $this->assertSame(0, UserRiskSignal::query()->count());
    }

    public function test_a_gateway_failure_or_a_foreign_payment_is_swallowed(): void
    {
        $friend = $this->boy('Friend');
        $failing = $this->paid($friend, 1000, ['provider_payment_id' => 'pay_ERR1']);
        $foreign = $this->paid($friend, 1000, ['provider_payment_id' => 'pay_ERR2']);
        $this->fakeGateway([
            'api.razorpay.com/v1/payments/pay_ERR1' => Http::response('Bad gateway', 502),
            'api.razorpay.com/v1/payments/pay_ERR2' => Http::response(['id' => 'pay_OTHER', 'vpa' => 'a@upi']),
        ]);

        app(PaymentRiskSignalCollector::class)->collect($failing);
        app(PaymentRiskSignalCollector::class)->collect($foreign);

        $this->assertSame(0, UserRiskSignal::query()->count());
    }

    public function test_the_evaluation_collects_the_friends_payment_signals_before_assessing(): void
    {
        $referrer = $this->boy('Referrer');
        $referrer->forceFill(['phone_number' => '+919700000001'])->save();
        $referral = $this->referral($referrer);
        $this->paid($referral->referred, 50000, ['provider_payment_id' => 'pay_SELF1']);
        $this->fakeGateway(['api.razorpay.com/v1/payments/pay_SELF1' => Http::response(['id' => 'pay_SELF1', 'contact' => '+919700000001'])]);

        $this->assertSame(ReferralRewardService::HELD, $this->evaluate($referral));

        $this->assertSame([ReferralRiskAssessor::PAYER_CONTACT_IS_REFERRER_PHONE], $referral->fresh()->risk_flags);
        $this->assertSame([ReferralReward::HOLD_ADMIN_APPROVAL, ReferralReward::HOLD_STRONG_RISK], $this->reward($referral)->hold_reasons);
    }
}
