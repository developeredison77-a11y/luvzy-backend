<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use App\Models\CoinRevenueSettingRevision;
use App\Models\HostCallPlan;
use App\Models\UserNotification;
use App\Models\WalletLedgerEntry;
use App\Services\Calls\CallBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** Seeded economics: one video minute = 40 coins -> 240 paise to the host; one audio minute = 20 coins -> 120 paise. */
final class CallBillingTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->bootCallFixtures();
    }

    public function test_heartbeat_bills_minute_two_after_sixty_seconds_and_credits_the_host_exactly(): void
    {
        $boy = $this->boy(200);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->assertSame(160, $this->coinBalance($boy));
        $this->assertSame(240, $this->earningsBalance($girl));

        $this->travel(14)->seconds();
        $this->beat($boy, $girl, $call);
        $this->assertSame(1, $call->fresh()->billed_minutes, 'Minute 2 is not prepaid before the 40s lookahead window opens.');

        $this->travel(46)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()
            ->assertJsonPath('data.call.billed_minutes', 2)
            ->assertJsonPath('data.call.coins_charged', 80)
            ->assertJsonPath('data.call.billing.balance', 120)
            ->assertJsonPath('data.call.billing.seconds_remaining', 60)
            ->assertJsonPath('data.call.earnings', null);
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()
            ->assertJsonPath('data.call.earnings.paise', 240)->assertJsonPath('data.call.earnings.amount', '2.40'); // at exactly +60 s only minute 1 has started; minute 2 is prepaid

        $this->assertSame(120, $this->coinBalance($boy));
        $this->assertSame(480, $this->earningsBalance($girl));
        $row = $call->fresh();
        $this->assertSame(480, $row->host_earnings_paise);
        $this->assertSame(now()->addMinute()->timestamp, $row->funded_until->timestamp);

        $debit = WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:2")->firstOrFail();
        $this->assertSame('call_minute', $debit->reference_type);
        $this->assertSame((string) $call->id, $debit->reference_id);
        $this->assertSame('debit', $debit->direction);
        $this->assertSame(40, $debit->units);
        $credit = WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:2:earning")->firstOrFail();
        $this->assertSame('call_minute_earning', $credit->reference_type);
        $this->assertSame('credit', $credit->direction);
        $this->assertSame(240, $credit->units);
        $this->assertSame(480, $credit->balance_after);
    }

    public function test_audio_calls_use_the_audio_rate(): void
    {
        $boy = $this->boy(100);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl, 'audio');

        $this->assertSame(80, $this->coinBalance($boy));
        $this->assertSame(120, $this->earningsBalance($girl));
        $this->travel(60)->seconds();
        $this->beat($boy, $girl, $call);
        $this->assertSame(60, $this->coinBalance($boy));
        $this->assertSame(240, $this->earningsBalance($girl));
    }

    public function test_repeated_heartbeats_settles_and_ends_never_double_charge(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->elapse($boy, $girl, $call, 61);
        foreach (range(1, 3) as $repeat) {
            $this->beat($boy, $girl, $call);
            app(CallBillingService::class)->settle($call->fresh());
        }
        $this->assertSame(2, $call->fresh()->billed_minutes);
        $this->assertSame(420, $this->coinBalance($boy));

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $this->artisan('calls:sweep')->assertSuccessful();
        $this->assertSame(2, WalletLedgerEntry::query()->where('reference_type', 'call_minute')->count());
        $this->assertSame(2, WalletLedgerEntry::query()->where('reference_type', 'call_minute_earning')->count());
        $this->assertSame(420, $this->coinBalance($boy));
        $this->assertSame(480, $this->earningsBalance($girl));
    }

    public function test_ending_bills_every_started_minute_but_never_beyond_the_funded_time(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();

        $short = $this->answeredCall($boy, $girl, 'video', 'call-key-000001');
        $this->travel(30)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$short->id}/end")->assertOk()
            ->assertJsonPath('data.call.billed_minutes', 1)->assertJsonPath('data.call.duration_seconds', 30);

        $long = $this->answeredCall($boy, $girl, 'video', 'call-key-000002');
        foreach (range(1, 4) as $beat) {
            $this->travel(15)->seconds();
            $this->beat($boy, $girl, $long);
        }
        $this->travel(1)->seconds();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$long->id}/end")->assertOk()
            ->assertJsonPath('data.call.billed_minutes', 2)
            ->assertJsonPath('data.call.coins_charged', 80)
            ->assertJsonPath('data.call.duration_seconds', 61)
            ->assertJsonPath('data.call.earnings.paise', 480);

        $this->assertSame(500 - 40 - 80, $this->coinBalance($boy));
    }

    public function test_insufficient_balance_mid_call_ends_the_call_at_the_funded_time(): void
    {
        $boy = $this->boy(40);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $answeredAt = $call->answered_at->timestamp;
        $this->assertSame(0, $this->coinBalance($boy));

        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data.call.billing.low_balance', true);

        $this->elapse($boy, $girl, $call, 59);
        $this->assertSame('ongoing', $call->fresh()->status);
        $this->travel(16)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()
            ->assertJsonPath('data.call.status', 'ended')
            ->assertJsonPath('data.call.end_reason', 'insufficient_balance')
            ->assertJsonPath('data.call.billed_minutes', 1)
            ->assertJsonPath('data.call.duration_seconds', 60)
            ->assertJsonPath('data.call.billing.low_balance', false)
            ->assertJsonPath('data.call.billing.seconds_remaining', null);

        $row = $call->fresh();
        $this->assertSame($answeredAt + 60, $row->ended_at->timestamp);
        $this->assertSame(0, $this->coinBalance($boy), 'A failed charge must not partially debit.');
        $this->assertSame(240, $this->earningsBalance($girl), 'The host is paid only for funded minutes.');
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'call_minute')->count());

        // The peer sees the same terminal state, and the busy rule is released.
        $this->actingAs($girl)->getJson("/api/v1/calls/{$call->id}")->assertOk()->assertJsonPath('data.call.status', 'ended');
        $this->fund($boy, 100);
        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000009'])->assertCreated();
    }

    public function test_low_balance_flag_and_seconds_remaining_track_the_next_minute(): void
    {
        $boy = $this->boy(70);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        // 30 coins left cannot fund another 40-coin minute.
        $this->travel(20)->seconds();
        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data.call.billing.balance', 30)
            ->assertJsonPath('data.call.billing.low_balance', true)
            ->assertJsonPath('data.call.billing.seconds_remaining', 40);

        // 110 coins: minute 2 is prepaid at once (inside the window) and 70 coins still cover another minute.
        $this->fund($boy, 80);
        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data.call.billing.low_balance', false);
        $this->actingAs($girl)->getJson("/api/v1/calls/{$call->id}")->assertOk()->assertJsonPath('data.call.billing', null);
    }

    public function test_when_one_participant_stops_sending_heartbeats_the_call_ends_at_the_latest_sign_of_life_of_either(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $answeredAt = $call->answered_at->timestamp;

        // Both are alive at +70s (minute 2 has started), then the host's connection drops.
        $this->elapse($boy, $girl, $call, 70);
        $this->assertSame(2, $call->fresh()->billed_minutes);

        foreach (range(1, 3) as $beat) {
            $this->travel(15)->seconds();
            $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()->assertJsonPath('data.call.status', 'ongoing');
        }
        $this->travel(16)->seconds();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()
            ->assertJsonPath('data.call.status', 'ended')
            ->assertJsonPath('data.call.end_reason', 'connection_lost')
            ->assertJsonPath('data.call.duration_seconds', 115);

        $row = $call->fresh();
        // The caller kept beating until +115 s, so that is the last proof the call was alive (and ended_at). Its +85 s beat
        // prepaid minute 3, which starts at +120 s, after it: reversed, so billing agrees with ended_at.
        $this->assertSame($answeredAt + 115, $row->ended_at->timestamp);
        $this->assertSame(2, $row->billed_minutes);
        $this->assertSame(500 - 80, $this->coinBalance($boy));
        $this->assertSame(480, $this->earningsBalance($girl));
        $this->assertSame(1, DB::table('call_minute_reversals')->where('call_session_id', $call->id)->count());
    }

    public function test_a_silent_call_bills_only_minutes_started_before_the_last_seen_time(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        $this->travel(20)->seconds();
        $this->beat($boy, $girl, $call);
        $this->travel(600)->seconds();
        $this->artisan('calls:sweep')->assertSuccessful();

        $row = $call->fresh();
        $this->assertSame('ended', $row->status);
        $this->assertSame('connection_lost', $row->end_reason);
        $this->assertSame($call->answered_at->timestamp + 20, $row->ended_at->timestamp);
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(460, $this->coinBalance($boy), 'Already charged minute 1 is not refunded and no later minute is charged.');
    }

    public function test_the_sweeper_bills_live_calls_ends_dead_ones_and_expires_ringing_calls(): void
    {
        $liveGirl = $this->girl();
        $deadGirl = $this->girl();
        $ringingGirl = $this->girl();
        $live = $this->boy(500);
        $dead = $this->boy(500);
        $ringing = $this->boy(500);

        $liveCall = $this->answeredCall($live, $liveGirl, 'video', 'live-key-000001');
        $deadCall = $this->answeredCall($dead, $deadGirl, 'video', 'dead-key-000001');
        $ringingCall = $this->startVideoCall($ringing, $ringingGirl, 'ring-key-000001')['call']['id'];

        foreach (range(1, 8) as $beat) {
            $this->travel(15)->seconds();
            $this->beat($live, $liveGirl, $liveCall);
        }

        $this->artisan('calls:sweep')->expectsOutputToContain('3 open calls: 1 missed, 1 ended')->assertSuccessful();

        $liveCall->refresh();
        $this->assertSame('ongoing', $liveCall->status);
        $this->assertSame(3, $liveCall->billed_minutes, '120s elapsed means three minutes have started.');
        $this->assertSame('ended', $deadCall->fresh()->status);
        $this->assertSame('connection_lost', $deadCall->fresh()->end_reason);
        $this->assertSame('missed', CallSession::query()->findOrFail($ringingCall)->status);
        $this->assertSame(1, UserNotification::query()->where('user_id', $ringingGirl->id)->count());
        $this->assertSame(500, $this->coinBalance($ringing));

        $this->artisan('calls:sweep')->assertSuccessful();
        $this->assertSame(1, UserNotification::query()->count(), 'A second sweep must not notify again.');
        $this->assertSame(3, $liveCall->fresh()->billed_minutes);
    }

    public function test_the_sweeper_ends_a_funded_out_call_without_any_participant_request(): void
    {
        $boy = $this->boy(80);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        foreach (range(1, 8) as $beat) {
            $this->travel(15)->seconds();
            $this->beat($boy, $girl, $call);
        }
        $this->assertSame(2, $call->fresh()->billed_minutes);
        $this->assertSame(0, $this->coinBalance($boy));

        $this->travel(15)->seconds();
        $this->beat($boy, $girl, $call);
        $this->travel(15)->seconds();
        $this->beat($boy, $girl, $call);
        $this->travel(15)->seconds();
        $this->beat($boy, $girl, $call);
        $this->travel(15)->seconds();
        $this->artisan('calls:sweep')->assertSuccessful();

        $row = $call->fresh();
        $this->assertSame('ended', $row->status);
        $this->assertSame('insufficient_balance', $row->end_reason);
        $this->assertSame($call->answered_at->timestamp + 120, $row->ended_at->timestamp);
        $this->assertSame(2, $row->billed_minutes);
    }

    public function test_commission_and_coin_value_are_snapshotted_when_the_call_is_created(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);

        HostCallPlan::query()->where('slug', 'friendly')->update(['commission_percentage' => '50.00', 'video_coins_per_minute' => 100]);
        CoinRevenueSettingRevision::query()->create([
            'setting_key' => 'coin.inr_per_coin', 'category' => 'coin_economy', 'setting_value' => '1.000000', 'data_type' => 'decimal',
            'effective_from' => now()->addSecond(), 'is_active' => true, 'change_reason' => 'Test revision',
        ]);

        $this->elapse($boy, $girl, $call, 61);

        $this->assertSame(2, $call->fresh()->billed_minutes);
        $this->assertSame(500 - 80, $this->coinBalance($boy), 'The rate snapshot (40) still applies.');
        $this->assertSame(480, $this->earningsBalance($girl), 'The 30% commission and 0.2 INR coin value snapshots still apply.');
    }

    public function test_a_call_created_after_a_pricing_change_uses_the_new_snapshot(): void
    {
        HostCallPlan::query()->where('slug', 'friendly')->update(['commission_percentage' => '50.00', 'video_coins_per_minute' => 100]);
        $boy = $this->boy(500);
        $girl = $this->girl();

        $call = $this->answeredCall($boy, $girl);

        $this->assertSame(400, $this->coinBalance($boy));
        $this->assertSame(1000, $this->earningsBalance($girl), '100 coins x 0.2 INR x 50% = 10.00 INR.');
        $this->assertSame('50.00', $call->commission_percentage);
    }

    public function test_without_a_saved_coin_value_the_host_is_paid_at_the_coin_economy_default(): void
    {
        // Admin → Coin economy shows INR 0.20 per coin when nothing is saved; earnings use that same value, so a host
        // is never left unpaid by a missing setting.
        CoinRevenueSettingRevision::query()->where('setting_key', 'coin.inr_per_coin')->delete();
        $boy = $this->boy(100);
        $girl = $this->girl();

        $call = $this->answeredCall($boy, $girl);

        $this->assertSame(200_000, $call->coin_value_micro_inr);
        $this->assertSame(60, $this->coinBalance($boy));
        // 40 coins x INR 0.20 x 30% = INR 2.40.
        $this->assertSame(240, $this->earningsBalance($girl));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'call_minute_earning')->count());
        $this->actingAs($girl)->getJson("/api/v1/calls/{$call->id}")->assertOk()->assertJsonPath('data.call.earnings.paise', 240);
    }

    public function test_a_host_removed_from_paid_hosting_mid_call_is_still_paid_for_the_snapshotted_call(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $girl->forceFill(['is_paid_host' => false])->save();

        $this->elapse($boy, $girl, $call, 61);

        $this->assertSame(480, $this->earningsBalance($girl));
    }

    public function test_host_earnings_api_reports_real_totals_after_a_billed_call(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl, 'video');
        $this->elapse($boy, $girl, $call, 61);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $audio = $this->answeredCall($this->boy(100), $girl, 'audio', 'call-key-000002');
        $this->assertNotNull($audio);

        $this->actingAs($girl);
        $this->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.earnings_data_available', true)
            ->assertJsonPath('data.lifetime_earnings', '6.00')
            ->assertJsonPath('data.pending_earnings', '0.00')
            ->assertJsonPath('data.available_balance', '6.00');
        $this->getJson('/api/v1/host/earnings/statistics')->assertOk()
            ->assertJsonPath('data.earnings_data_available', true)
            ->assertJsonPath('data.today.amount', '6.00')
            ->assertJsonPath('data.today.status', 'available')
            ->assertJsonPath('data.today.previous_period_amount', '0.00')
            ->assertJsonPath('data.today.growth_percentage', null)
            ->assertJsonPath('data.this_month.amount', '6.00');
        $chart = $this->getJson('/api/v1/host/earnings/chart?period=7d')->assertOk()
            ->assertJsonPath('data.earnings_data_available', true)
            ->assertJsonPath('data.total_earnings', '6.00')
            ->assertJsonCount(7, 'data.points');
        $this->assertSame('6.00', $chart->json('data.points.6.earnings_amount'));
        $this->assertSame('0.00', $chart->json('data.points.0.earnings_amount'));

        $all = $this->getJson('/api/v1/host/earnings/transactions')->assertOk()->assertJsonPath('data.total', 3);
        $latest = $all->json('data.data.0');
        $this->assertSame('call_minute_earning', WalletLedgerEntry::query()->findOrFail($latest['transaction_id'])->reference_type);
        $this->assertSame(120, $latest['host_earnings']);
        $this->assertSame('audio', $latest['type']);
        $this->assertSame(20, $latest['coins_consumed']);
        $this->assertSame('30.00', $latest['commission_percentage']);
        $this->assertSame('call:'.$audio->id.':minute:1', $latest['interaction_reference']);
        $this->assertSame('finalized', $latest['status']);

        $this->getJson('/api/v1/host/earnings/transactions?type=video')->assertOk()->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.data.0.type', 'video')->assertJsonPath('data.data.0.coins_consumed', 40)
            ->assertJsonPath('data.data.0.host_earnings', 240);
        $this->getJson('/api/v1/host/earnings/transactions?type=audio')->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson('/api/v1/host/earnings/transactions?type=call')->assertOk()->assertJsonPath('data.total', 3);
        $this->getJson('/api/v1/host/earnings/transactions?type=chat')->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson('/api/v1/host/earnings/transactions?type=adjustment')->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson('/api/v1/host/earnings/transactions?status=pending')->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson('/api/v1/host/earnings/transactions?type=call&per_page=2')->assertOk()
            ->assertJsonCount(2, 'data.data')->assertJsonPath('data.per_page', 2)->assertJsonPath('data.last_page', 2);

        // Another host sees none of it.
        $this->actingAs($this->girl())->getJson('/api/v1/host/earnings/overview')->assertOk()
            ->assertJsonPath('data.lifetime_earnings', '0.00');
        $this->getJson('/api/v1/host/earnings/transactions')->assertOk()->assertJsonPath('data.total', 0);
    }

    /** Advance time in 15s steps with a heartbeat from both participants after each step, like live clients. */
    private function elapse($boy, $girl, CallSession $call, int $seconds): void
    {
        while ($seconds > 0) {
            $step = min(15, $seconds);
            $this->travel($step)->seconds();
            $seconds -= $step;
            $this->beat($boy, $girl, $call);
        }
    }

    public function test_a_buyer_whose_spending_is_paused_cannot_start_a_paid_call_and_an_ongoing_call_stops_charging(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->assertSame(460, $this->coinBalance($boy));

        // A chargeback pauses his spending mid-call: minute 2 is not charged and the call ends.
        $this->travel(11)->seconds(); // Past the 10 s short-call grace, so minute 1 stays charged.
        $this->beat($boy, $girl, $call); // Fresh heartbeats: the call must end through the pause, not as stale.
        $boy->forceFill(['coin_spending_paused_at' => now(), 'coin_spending_pause_reason' => 'Chargeback'])->save();
        $this->travel(50)->seconds();
        $this->beat($boy, $girl, $call);
        $this->assertSame(460, $this->coinBalance($boy));
        $this->assertSame(1, $call->fresh()->billed_minutes);
        $this->assertNotSame(CallSession::STATUS_ONGOING, $call->fresh()->status);

        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-paused-01'])
            ->assertStatus(409)->assertJsonPath('message', 'Coin spending is paused on your account while a payment is reviewed. Please contact support.');
        $this->assertSame(460, $this->coinBalance($boy));
    }

    private function beat($boy, $girl, CallSession $call): void
    {
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
    }
}
