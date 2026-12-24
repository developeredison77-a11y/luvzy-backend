<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Jobs\SettleCallAtFundedHorizon;
use App\Models\AdminUser;
use App\Models\CallSession;
use App\Models\CoinPurchase;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Admin\WalletLedgerService;
use App\Services\Calls\CallBillingService;
use App\Services\Calls\CallService;
use App\Services\Wallet\EarningsHoldService;
use App\Services\Wallet\MemberWalletService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/**
 * Billing lookahead (default 40 s): the next paid minute is funded before it starts so the RTC token horizon moves
 * before Agora's token-will-expire renewal. A prepaid minute that never started is refunded exactly once.
 * Video: 40 coins and 240 paise (host share) per minute; minute n+1 starts only after n x 60 s.
 */
final class CallBillingLookaheadTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->bootCallFixtures();
        // Staleness is covered on its own; the rest advance time without a heartbeat from both sides.
        config(['agora.heartbeat_stale' => 100000]);
    }

    // ---------------------------------------------------------------- helpers

    /** @return array{0:User,1:User,2:CallSession,3:CarbonImmutable} */
    private function ongoing(int $coins = 1000, string $type = 'video'): array
    {
        $boy = $this->boy($coins);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl, $type);

        return [$boy, $girl, $call, CarbonImmutable::instance($call->answered_at)];
    }

    private function at(CarbonInterface $answered, int $seconds, int $micro = 0): void
    {
        $this->travelTo($answered->copy()->addSeconds($seconds)->addMicroseconds($micro));
    }

    private function beat(User $user, CallSession $call): void
    {
        $this->actingAs($user)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
    }

    private function rtcExpiry(User $user, CallSession $call): int
    {
        $rtc = $this->actingAs($user)->postJson("/api/v1/calls/{$call->id}/token")->assertOk()->json('data.rtc');

        return Carbon::parse($rtc['expires_at'])->timestamp;
    }

    private function reversals(CallSession $call): int
    {
        return DB::table('call_minute_reversals')->where('call_session_id', $call->id)->count();
    }

    /** @return list<int> */
    private function settleDelays(): array
    {
        return Queue::pushed(SettleCallAtFundedHorizon::class)
            ->map(fn (SettleCallAtFundedHorizon $job): int => $job->delay->getTimestamp())
            ->sort()->values()->all();
    }

    // ---------------------------------------------------------------- token renewal

    public function test_a_renewal_thirty_seconds_into_a_minute_extends_the_token_by_the_next_minute(): void
    {
        [$boy, , $call, $answered] = $this->ongoing();

        $this->at($answered, 30);
        $this->assertSame($answered->copy()->addSeconds(120)->timestamp, $this->rtcExpiry($boy, $call));
        $this->assertSame(2, $call->fresh()->billed_minutes);
        $this->assertSame(920, $this->coinBalance($boy));
    }

    public function test_the_same_renewal_at_a_later_minute_extends_to_the_following_minute(): void
    {
        [$boy, , $call, $answered] = $this->ongoing();

        $this->at($answered, 30);
        $this->beat($boy, $call);
        $this->at($answered, 90); // 30 s into minute 2, like Agora's renewal 30 s before its expiry
        $this->assertSame($answered->copy()->addSeconds(180)->timestamp, $this->rtcExpiry($boy, $call));
        $row = $call->fresh();
        $this->assertSame(3, $row->billed_minutes);
        $this->assertSame($answered->copy()->addSeconds(180)->timestamp, $row->funded_until->timestamp);
        $this->assertSame(880, $this->coinBalance($boy));
    }

    public function test_no_token_ever_outlives_the_funded_horizon(): void
    {
        [$boy, , $call, $answered] = $this->ongoing();

        foreach ([5, 14, 16, 59, 61, 100, 119] as $seconds) {
            $this->at($answered, $seconds);
            $expiry = $this->rtcExpiry($boy, $call);
            $this->assertSame($call->fresh()->funded_until->timestamp, $expiry, "token at +{$seconds}s must expire at funded_until");
        }
    }

    // ---------------------------------------------------------------- not enough coins to look ahead

    public function test_with_balance_for_one_minute_only_nothing_extends_and_the_call_runs_to_the_end_of_it(): void
    {
        [$boy, , $call, $answered] = $this->ongoing(40); // exactly minute one

        $this->at($answered, 30);
        $this->assertSame($answered->copy()->addSeconds(60)->timestamp, $this->rtcExpiry($boy, $call));
        $this->beat($boy, $call);
        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ONGOING, $row->status);
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(0, $this->coinBalance($boy));

        // Exactly 60.000000 s is still minute 1: the call is still ongoing.
        $this->at($answered, 60);
        $this->beat($boy, $call);
        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);

        $this->at($answered, 60, 1);
        $this->beat($boy, $call);
        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ENDED, $row->status);
        $this->assertSame('insufficient_balance', $row->end_reason);
        $this->assertTrue($row->ended_at->equalTo($answered->copy()->addSeconds(60)), 'no paid time is lost or invented');
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(0, $this->reversals($call));
    }

    public function test_paused_spending_blocks_the_extension_and_the_call_ends_at_the_horizon(): void
    {
        [$boy, , $call, $answered] = $this->ongoing();
        User::query()->whereKey($boy->id)->update(['coin_spending_paused_at' => now()]);

        $this->at($answered, 30);
        $this->assertSame($answered->copy()->addSeconds(60)->timestamp, $this->rtcExpiry($boy, $call));
        $this->beat($boy, $call);
        $this->assertSame(1, $call->fresh()->billed_minutes);
        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
        $this->assertSame(960, $this->coinBalance($boy));

        $this->at($answered, 60, 1);
        $this->beat($boy, $call);
        $row = $call->fresh();
        $this->assertSame('insufficient_balance', $row->end_reason);
        $this->assertTrue($row->ended_at->equalTo($answered->copy()->addSeconds(60)));
        $this->assertSame(960, $this->coinBalance($boy));
    }

    // ---------------------------------------------------------------- refund of an unstarted prepaid minute

    public function test_a_hang_up_at_thirty_seconds_after_the_prepay_refunds_exactly_minute_two(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();

        $this->at($answered, 30);
        $this->beat($boy, $call);
        $this->assertSame(2, $call->fresh()->billed_minutes);
        $this->assertSame(920, $this->coinBalance($boy));
        $this->assertSame(480, $this->earningsBalance($girl));

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk()->assertJsonPath('data.call.status', 'ended');

        $row = $call->fresh();
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(40, $row->coins_charged);
        $this->assertSame(240, $row->host_earnings_paise);
        $this->assertTrue($row->funded_until->equalTo($answered->copy()->addSeconds(60)));
        $this->assertTrue($row->ended_at->equalTo($answered->copy()->addSeconds(30)));
        $this->assertSame(960, $this->coinBalance($boy));
        $this->assertSame(240, $this->earningsBalance($girl));
        $reversal = DB::table('call_minute_reversals')->where('call_session_id', $call->id)->get();
        $this->assertCount(1, $reversal);
        $this->assertSame(2, (int) $reversal[0]->minute);
        $this->assertSame(40, (int) $reversal[0]->coins);
        $this->assertSame(240, (int) $reversal[0]->host_paise);
        $this->assertSame(0, (int) $reversal[0]->receivable_paise);
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'call_minute_reversal')->count());
    }

    public function test_a_hang_up_before_any_prepay_has_nothing_to_refund(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();

        $this->at($answered, 15); // Past the 10 s grace, before the prepay of minute 2 (20 s).
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();

        $this->assertSame(1, $call->fresh()->billed_minutes);
        $this->assertSame(960, $this->coinBalance($boy));
        $this->assertSame(240, $this->earningsBalance($girl));
        $this->assertSame(0, $this->reversals($call));
    }

    public function test_a_hang_up_at_exactly_sixty_seconds_refunds_minute_two_and_one_microsecond_later_keeps_it(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 30);
        $this->beat($boy, $call);
        $this->assertSame(2, $call->fresh()->billed_minutes);

        $this->at($answered, 60);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $row = $call->fresh();
        $this->assertSame(1, $row->billed_minutes, 'exactly 60.000000 s is still minute 1');
        $this->assertSame(960, $this->coinBalance($boy));
        $this->assertSame(240, $this->earningsBalance($girl));
        $this->assertSame(1, $this->reversals($call));
        $this->assertTrue($row->ended_at->equalTo($answered->copy()->addSeconds(60)));

        // A second call: the same hang-up 1 microsecond after the boundary has started minute 2.
        $boy2 = $this->boy(1000);
        $girl2 = $this->girl();
        $call2 = $this->answeredCall($boy2, $girl2, 'video', 'call-key-000002');
        $answered2 = CarbonImmutable::instance($call2->answered_at);
        $this->at($answered2, 30);
        $this->beat($boy2, $call2);
        $this->at($answered2, 60, 1);
        $this->actingAs($boy2)->postJson("/api/v1/calls/{$call2->id}/end")->assertOk();
        $row2 = $call2->fresh();
        $this->assertSame(2, $row2->billed_minutes, '60.000001 s has started minute 2');
        $this->assertSame(920, $this->coinBalance($boy2));
        $this->assertSame(480, $this->earningsBalance($girl2));
        $this->assertSame(0, $this->reversals($call2));
        $this->assertTrue($row2->ended_at->equalTo($answered2->copy()->addSeconds(60)->addMicrosecond()));
    }

    public function test_when_the_host_already_withdrew_the_refund_becomes_a_receivable(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 30);
        $this->beat($boy, $call);
        $this->assertSame(480, $this->earningsBalance($girl));

        $wallets = app(MemberWalletService::class);
        $wallets->debit($wallets->earningsWallet($girl), 480, 'test:withdrawn', 'test', '1', 'Synthetic spent earnings');
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();

        $this->assertSame(960, $this->coinBalance($boy), 'the caller is refunded in full');
        $this->assertSame(0, $this->earningsBalance($girl));
        $row = DB::table('call_minute_reversals')->where('call_session_id', $call->id)->first();
        $this->assertNotNull($row);
        $this->assertSame(240, (int) $row->host_paise);
        $this->assertSame(240, (int) $row->receivable_paise);
        $this->assertSame(0, (int) $row->recovered_paise);
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'call_earning_recovery')->count());
    }

    public function test_a_replayed_end_or_leave_reverses_nothing_twice(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 30);
        $this->beat($boy, $call);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $service = app(CallService::class);
        $service->handleProviderLeave($call->channel_name, $girl->id, CallService::LEAVE_NORMAL, $answered->copy()->addSeconds(30));
        $service->handleProviderLeave($call->channel_name, $girl->id, CallService::LEAVE_NORMAL, $answered->copy()->addSeconds(30));
        $service->handleProviderLeave($call->channel_name, $boy->id, CallService::LEAVE_TOKEN_EXPIRED, $answered->copy()->addSeconds(30));

        $this->assertSame(1, $call->fresh()->billed_minutes);
        $this->assertSame(960, $this->coinBalance($boy));
        $this->assertSame(240, $this->earningsBalance($girl));
        $this->assertSame(1, $this->reversals($call));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'call_minute_reversal')->count());
    }

    // ---------------------------------------------------------------- provider leave

    /** @return array<string,array{0:int,1:string}> */
    public static function leaveReasons(): array
    {
        return [
            'normal leave (1)' => [CallService::LEAVE_NORMAL, 'hangup'],
            'token expired (12)' => [CallService::LEAVE_TOKEN_EXPIRED, 'connection_lost'],
        ];
    }

    #[DataProvider('leaveReasons')]
    public function test_a_provider_leave_after_the_prepay_refunds_the_unstarted_minute_once(int $reason, string $endReason): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 30);
        $this->beat($boy, $call);
        $this->assertSame(2, $call->fresh()->billed_minutes);

        $service = app(CallService::class);
        $service->handleProviderLeave($call->channel_name, $girl->id, $reason, $answered->copy()->addSeconds(30));
        $service->handleProviderLeave($call->channel_name, $girl->id, $reason, $answered->copy()->addSeconds(30));

        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ENDED, $row->status);
        $this->assertSame($endReason, $row->end_reason);
        $this->assertSame(1, $row->billed_minutes);
        $this->assertTrue($row->funded_until->equalTo($answered->copy()->addSeconds(60)));
        $this->assertSame(960, $this->coinBalance($boy));
        $this->assertSame(240, $this->earningsBalance($girl));
        $this->assertSame(1, $this->reversals($call));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'call_minute_reversal')->count());
    }

    #[DataProvider('leaveReasons')]
    public function test_a_provider_leave_inside_the_window_never_prepays_then_reverses(int $reason, string $endReason): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();

        // 20 s: inside the 45 s window, but nobody beat since answering, so only the leave reaches the server.
        $this->at($answered, 20);
        app(CallService::class)->handleProviderLeave($call->channel_name, $girl->id, $reason, $answered->copy()->addSeconds(20));

        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ENDED, $row->status);
        $this->assertSame($endReason, $row->end_reason);
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(960, $this->coinBalance($boy));
        $this->assertSame(240, $this->earningsBalance($girl));
        $this->assertSame(0, $this->reversals($call));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'call_minute')->count(), 'minute 2 was never charged');
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'call_minute_reversal')->count());
    }

    public function test_a_provider_leave_reported_inside_minute_two_keeps_minute_two(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 30);
        $this->beat($boy, $call);
        $this->at($answered, 90);

        app(CallService::class)->handleProviderLeave($call->channel_name, $girl->id, CallService::LEAVE_NORMAL, $answered->copy()->addSeconds(61));

        $row = $call->fresh();
        $this->assertSame(2, $row->billed_minutes);
        $this->assertSame(0, $this->reversals($call));
        $this->assertSame(920, $this->coinBalance($boy));
    }

    // ---------------------------------------------------------------- stale

    public function test_a_stale_end_keeps_a_minute_when_only_the_caller_is_silent_and_the_host_keeps_beating(): void
    {
        config(['agora.heartbeat_stale' => 60]);
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 30);
        $this->beat($boy, $call);
        $this->beat($girl, $call);
        $this->assertSame(2, $call->fresh()->billed_minutes);

        // The caller goes silent on purpose; the host keeps beating. Detected at +100 s, after minute 2 started at +60 s.
        $this->at($answered, 70);
        $this->beat($girl, $call);
        $this->at($answered, 100);
        $this->beat($girl, $call);

        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ENDED, $row->status);
        $this->assertSame('connection_lost', $row->end_reason);
        // ended_at is the latest sign of life of either side: the host's beat at +70 s (staleness is judged before the +100 s beat).
        $this->assertTrue($row->ended_at->equalTo($answered->copy()->addSeconds(70)), 'ended_at is the latest sign of life');
        // The host kept beating, so a caller who mutes heartbeats while media runs gets no refund (anti-abuse).
        $this->assertSame(2, $row->billed_minutes, 'minute 2 started before the last sign of life of the host');
        $this->assertSame(920, $this->coinBalance($boy));
        $this->assertSame(480, $this->earningsBalance($girl));
        $this->assertSame(0, $this->reversals($call));
    }

    public function test_a_stale_end_after_many_minutes_bills_exactly_the_minutes_started_by_the_last_heartbeat_and_is_idempotent(): void
    {
        config(['agora.heartbeat_stale' => 60]);
        [$boy, $girl, $call, $answered] = $this->ongoing(1000);

        // Keep both alive to +440 s, then one last heartbeat pair at +445.8 s: minute 9 is prepaid (lookahead) but starts at +480 s.
        foreach ([20, 50, 80, 110, 140, 170, 200, 230, 260, 290, 320, 350, 380, 410, 440] as $seconds) {
            $this->at($answered, $seconds);
            $this->beat($boy, $call);
            $this->beat($girl, $call);
        }
        $this->at($answered, 445, 800_000);
        $this->beat($boy, $call);
        $this->beat($girl, $call);
        $this->assertSame(9, $call->fresh()->billed_minutes, 'minute 9 was prepaid by the lookahead');
        $this->assertSame(1000 - 9 * 40, $this->coinBalance($boy));
        $this->assertSame(9 * 240, $this->earningsBalance($girl));

        // Both go silent; the sweeper detects it at +600 s.
        $this->at($answered, 600);
        $this->artisan('calls:sweep')->assertSuccessful();

        $row = $call->fresh();
        $this->assertSame('connection_lost', $row->end_reason);
        $this->assertSame(445, $row->ended_at->timestamp - $answered->timestamp);
        $this->assertSame((int) ceil(445.8 / 60), $row->billed_minutes, 'exactly the minutes started by the last heartbeat');
        $this->assertSame(8, $row->billed_minutes);
        $this->assertSame(1000 - 8 * 40, $this->coinBalance($boy));
        $this->assertSame(8 * 240, $this->earningsBalance($girl), 'host earning of the reversed minute is clawed back');
        $this->assertSame(320, $row->coins_charged);
        $this->assertSame(1, $this->reversals($call));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:9:reversal")->count());
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:9:earning:reversal")->count());

        // Repeated settles change nothing.
        $this->at($answered, 700);
        $this->artisan('calls:sweep')->assertSuccessful();
        app(CallBillingService::class)->settle($call->fresh());
        app(CallBillingService::class)->reverseUnstartedMinutes(DB::transaction(fn () => app(CallBillingService::class)->lockParticipantsAndCall($call->id)), $answered->copy()->addSeconds(445));
        $this->assertSame(1, $this->reversals($call));
        $this->assertSame(1000 - 8 * 40, $this->coinBalance($boy));
        $this->assertSame(8 * 240, $this->earningsBalance($girl));
        $this->assertSame(8, $call->fresh()->billed_minutes);
    }

    public function test_a_stale_end_keeps_a_minute_when_only_the_host_is_silent_and_the_caller_keeps_beating(): void
    {
        config(['agora.heartbeat_stale' => 60]);
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 30);
        $this->beat($boy, $call);
        $this->beat($girl, $call);
        $this->assertSame(2, $call->fresh()->billed_minutes);

        // The host's app goes silent (e.g. backgrounded); the caller keeps beating. Detected at +100 s.
        $this->at($answered, 70);
        $this->beat($boy, $call);
        $this->at($answered, 100);
        $this->beat($boy, $call);

        $row = $call->fresh();
        $this->assertSame('connection_lost', $row->end_reason);
        $this->assertTrue($row->ended_at->equalTo($answered->copy()->addSeconds(70)));
        $this->assertSame(2, $row->billed_minutes);
        $this->assertSame(0, $this->reversals($call));
        $this->assertSame(920, $this->coinBalance($boy));
        $this->assertSame(480, $this->earningsBalance($girl), 'No clawback from the host');
    }

    public function test_a_trusted_leave_after_both_went_silent_bills_through_the_leave_time_not_the_last_heartbeat(): void
    {
        config(['agora.heartbeat_stale' => 60]);
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 10);
        $this->beat($boy, $call);
        $this->beat($girl, $call);
        $this->assertSame(1, $call->fresh()->billed_minutes);

        // Silent for 90 s (stale), yet Agora says the caller left only at +100 s: minute 2 (from +60 s) was delivered.
        $this->at($answered, 100);
        app(CallService::class)->handleProviderLeave($call->channel_name, $boy->id, CallService::LEAVE_NORMAL, $answered->copy()->addSeconds(100));

        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ENDED, $row->status);
        $this->assertSame('hangup', $row->end_reason);
        $this->assertSame(100, $row->ended_at->timestamp - $answered->timestamp);
        $this->assertSame(2, $row->billed_minutes);
        $this->assertSame(920, $this->coinBalance($boy));
        $this->assertSame(480, $this->earningsBalance($girl));
        $this->assertSame(0, $this->reversals($call));
    }

    public function test_a_stale_end_keeps_a_minute_that_had_started_and_never_prepays_for_a_silent_call(): void
    {
        config(['agora.heartbeat_stale' => 60]);
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 30);
        $this->beat($boy, $call);
        $this->beat($girl, $call);
        $this->at($answered, 70);
        $this->beat($boy, $call);
        $this->beat($girl, $call);
        $this->assertSame(2, $call->fresh()->billed_minutes);

        // Silent from +70 s: at +140 s minute 3 would be prepaid by a live call (window opens at +135 s), but not here.
        $this->at($answered, 140);
        $this->beat($boy, $call);

        $row = $call->fresh();
        $this->assertSame('connection_lost', $row->end_reason);
        $this->assertTrue($row->ended_at->equalTo($answered->copy()->addSeconds(70)));
        $this->assertSame(2, $row->billed_minutes);
        $this->assertSame(0, $this->reversals($call));
        $this->assertSame(920, $this->coinBalance($boy));
    }

    // ---------------------------------------------------------------- payload

    public function test_the_payload_stays_inside_the_paid_window_and_disconnect_at_does_not_move_on_a_prepay(): void
    {
        [$boy, , $call, $answered] = $this->ongoing();

        $this->at($answered, 10);
        $before = $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertOk()->json('data.call.billing');
        $this->assertSame(1, $call->fresh()->billed_minutes);
        $this->assertSame(50, $before['seconds_remaining']);

        foreach ([20, 21, 30, 59] as $seconds) {
            $this->at($answered, $seconds, $seconds === 20 ? 1 : 0);
            $billing = $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertOk()->json('data.call.billing');
            $this->assertSame(2, $call->fresh()->billed_minutes);
            $this->assertGreaterThanOrEqual(61, $billing['seconds_remaining'], "+{$seconds}s");
            $this->assertLessThanOrEqual(105, $billing['seconds_remaining'], "+{$seconds}s");
            $this->assertSame($before['disconnect_at'], $billing['disconnect_at'], "disconnect_at moved at +{$seconds}s");
        }
    }

    // ---------------------------------------------------------------- jobs

    public function test_every_charge_queues_two_settle_jobs_one_lookahead_before_the_horizon_and_one_at_it(): void
    {
        Queue::fake();
        [$boy, , $call, $answered] = $this->ongoing();

        $this->assertSame([
            $answered->copy()->addSeconds(20)->timestamp,
            $answered->copy()->addSeconds(60)->timestamp,
        ], $this->settleDelays());

        $this->at($answered, 25);
        $this->beat($boy, $call);
        $this->assertSame([
            $answered->copy()->addSeconds(20)->timestamp,
            $answered->copy()->addSeconds(60)->timestamp,
            $answered->copy()->addSeconds(80)->timestamp,
            $answered->copy()->addSeconds(120)->timestamp,
        ], $this->settleDelays());
    }

    public function test_the_early_job_prepays_inside_the_window_and_does_nothing_before_it(): void
    {
        Queue::fake();
        [$boy, , $call, $answered] = $this->ongoing();
        $job = new SettleCallAtFundedHorizon($call->id);

        $this->at($answered, 19);
        $job->handle(app(CallService::class));
        $this->assertSame(1, $call->fresh()->billed_minutes);

        $this->at($answered, 20, 1);
        $job->handle(app(CallService::class));
        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ONGOING, $row->status);
        $this->assertSame(2, $row->billed_minutes);
        $this->assertSame(920, $this->coinBalance($boy));
        $this->assertTrue($row->funded_until->equalTo($answered->copy()->addSeconds(120)));
    }

    public function test_the_lookahead_is_always_clamped_to_thirty_five_through_fifty_five_seconds(): void
    {
        config(['agora.billing_lookahead' => 100]); // clamped to 55 s: the window opens 5 s in
        [$boy, , $call, $answered] = $this->ongoing();
        $this->at($answered, 5);
        $this->beat($boy, $call);
        $this->assertSame(1, $call->fresh()->billed_minutes);
        $this->at($answered, 6);
        $this->beat($boy, $call);
        $this->assertSame(2, $call->fresh()->billed_minutes);

        config(['agora.billing_lookahead' => 0]); // cannot be disabled: clamped up to 35 s, the window opens at +25 s
        $boy2 = $this->boy(1000);
        $call2 = $this->answeredCall($boy2, $this->girl(), 'video', 'call-key-000002');
        $answered2 = CarbonImmutable::instance($call2->answered_at);
        $this->at($answered2, 25);
        $this->beat($boy2, $call2);
        $this->assertSame(1, $call2->fresh()->billed_minutes);
        $this->at($answered2, 25, 1);
        $this->beat($boy2, $call2);
        $this->assertSame(2, $call2->fresh()->billed_minutes);

        // 10 s would bring back the drop (the app renews 30 s before expiry): clamped up to 35 s, the window opens at +25 s.
        config(['agora.billing_lookahead' => 10]);
        $boy3 = $this->boy(1000);
        $call3 = $this->answeredCall($boy3, $this->girl(), 'video', 'call-key-000003');
        $answered3 = CarbonImmutable::instance($call3->answered_at);
        $this->at($answered3, 25);
        $this->beat($boy3, $call3);
        $this->assertSame(1, $call3->fresh()->billed_minutes);
        $this->at($answered3, 25, 1);
        $this->beat($boy3, $call3);
        $this->assertSame(2, $call3->fresh()->billed_minutes);
    }

    // ---------------------------------------------------------------- coins arriving mid-call

    private function coinCredit(User $user, int $coins, string $key): void
    {
        app(MemberWalletService::class)->credit(app(MemberWalletService::class)->coinWallet($user), $coins, $key, 'coin_purchase', 'test-'.$key, 'Top-up');
    }

    /** @param  list<int>  $userIds */
    private function assertCallsAnnounced(array $userIds): void
    {
        foreach ($userIds as $userId) {
            Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $userId && in_array('calls', $event->resources, true));
        }
    }

    public function test_a_top_up_inside_the_window_after_a_failed_prepay_charges_the_minute_and_tells_both_apps(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing(50); // 10 left: the prepay of minute 2 fails
        $this->at($answered, 30);
        $this->beat($boy, $call);
        $this->assertSame(1, $call->fresh()->billed_minutes);

        Event::fake([MemberPageUpdated::class]);
        $this->coinCredit($boy, 70, 'topup-key-0001');

        $row = $call->fresh();
        $this->assertSame(2, $row->billed_minutes);
        $this->assertTrue($row->funded_until->equalTo($answered->copy()->addSeconds(120)));
        $this->assertSame(40, $this->coinBalance($boy));
        $this->assertCallsAnnounced([$boy->id, $girl->id]);
        $this->assertSame($answered->copy()->addSeconds(120)->timestamp, $this->rtcExpiry($boy, $call));
    }

    public function test_lifting_a_chargeback_pause_inside_the_window_prepays_the_minute_and_tells_both_apps(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $boy->forceFill(['coin_spending_paused_at' => now(), 'coin_spending_pause_reason' => EarningsHoldService::CHARGEBACK_PAUSE_REASON])->save();
        $this->at($answered, 30);
        $this->beat($boy, $call);
        $this->assertSame(1, $call->fresh()->billed_minutes);

        Event::fake([MemberPageUpdated::class]);
        app(EarningsHoldService::class)->resumeBuyerSpendingIfClear((new CoinPurchase)->forceFill(['user_id' => $boy->id]));

        $this->assertSame(2, $call->fresh()->billed_minutes);
        $this->assertCallsAnnounced([$boy->id, $girl->id]);
    }

    public function test_an_admin_coin_credit_inside_the_window_after_a_failed_prepay_charges_the_minute_and_tells_both_apps(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing(50); // 10 left: the prepay of minute 2 fails
        $this->at($answered, 30);
        $this->beat($boy, $call);
        $this->assertSame(1, $call->fresh()->billed_minutes);

        Event::fake([MemberPageUpdated::class]);
        $admin = AdminUser::query()->create(['name' => 'Finance Admin', 'email' => 'finance-call-credit@example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
        $wallet = WalletAccount::query()->where('user_id', $boy->id)->where('asset_type', 'coins')->firstOrFail();
        app(WalletLedgerService::class)->adjust(request(), $admin, $wallet, 'credit', 70, 'admin-credit-key-0001', 'Goodwill credit during a call');

        $row = $call->fresh();
        $this->assertSame(2, $row->billed_minutes);
        $this->assertTrue($row->funded_until->equalTo($answered->copy()->addSeconds(120)));
        $this->assertSame(40, $this->coinBalance($boy));
        $this->assertCallsAnnounced([$boy->id, $girl->id]);
    }

    public function test_a_top_up_with_no_ongoing_call_does_nothing_extra(): void
    {
        $boy = $this->boy(100);
        Event::fake([MemberPageUpdated::class]);

        $this->coinCredit($boy, 50, 'topup-key-0002');

        $this->assertSame(150, $this->coinBalance($boy));
        Event::assertNotDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => in_array('calls', $event->resources, true));
    }

    public function test_coins_credited_to_the_callee_never_settle_the_call(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 30); // inside the window, but nobody beat: only a settle would prepay
        Event::fake([MemberPageUpdated::class]);

        $this->coinCredit($girl, 50, 'topup-key-0003');

        $this->assertSame(1, $call->fresh()->billed_minutes);
        $this->assertSame(960, $this->coinBalance($boy));
        Event::assertNotDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => in_array('calls', $event->resources, true));
    }

    // ---------------------------------------------------------------- gifts

    public function test_the_gift_limit_inside_the_window_excludes_the_prepaid_minute(): void
    {
        [$boy, , $call, $answered] = $this->ongoing(300);

        $this->at($answered, 10);
        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data.call.gift_options.max_sendable', 160); // 260 - reserve 100

        $this->at($answered, 25);
        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data.call.gift_options.max_sendable', 120); // 220 after the prepay - reserve 100
        $this->assertSame(220, $this->coinBalance($boy));
    }

    public function test_a_gift_that_takes_the_coins_of_the_next_minute_ends_the_call_at_the_horizon_without_losing_paid_time(): void
    {
        config(['call_gifts.reserve_coins' => 0]);
        [$boy, , $call, $answered] = $this->ongoing(200); // 160 after minute one

        $this->at($answered, 10);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gifts", ['gift_id' => $this->giftFor(150)->id, 'idempotency_key' => 'gift-key-0000001'])->assertSuccessful();
        $this->assertSame(10, $this->coinBalance($boy));

        $this->at($answered, 30);
        $this->beat($boy, $call);
        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
        $this->assertSame(1, $call->fresh()->billed_minutes);

        $this->at($answered, 60);
        $this->beat($boy, $call);
        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status, 'the paid minute is not cut short');

        $this->at($answered, 60, 1);
        $this->beat($boy, $call);
        $row = $call->fresh();
        $this->assertSame('insufficient_balance', $row->end_reason);
        $this->assertTrue($row->ended_at->equalTo($answered->copy()->addSeconds(60)));
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(40, $row->coins_charged);
        $this->assertSame(150, $row->gift_coins);
        $this->assertSame(10, $this->coinBalance($boy));
        $this->assertSame(0, $this->reversals($call));
    }

    // ---------------------------------------------------------------- ledger row edge case

    public function test_a_missing_minute_charge_row_still_ends_the_call_and_reverses_nothing_for_that_minute(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 30);
        $this->beat($boy, $call);
        $this->assertSame(2, $call->fresh()->billed_minutes);

        DB::table('wallet_ledger_entries')->where('idempotency_key', "call:{$call->id}:minute:2")->delete();

        // The terminal transition must commit: the minute without a charge row is kept, not reversed.
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();

        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ENDED, $row->status);
        $this->assertSame(2, $row->billed_minutes);
        $this->assertSame(0, $this->reversals($call));
        $this->assertSame(920, $this->coinBalance($boy));
        $this->assertSame(480, $this->earningsBalance($girl));
    }

    public function test_a_hang_up_inside_the_window_without_a_prior_heartbeat_writes_no_charge_or_reversal_for_the_next_minute(): void
    {
        [$boy, , $call, $answered] = $this->ongoing();
        $this->at($answered, 25);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk()->assertJsonPath('data.call.status', 'ended');

        $this->assertSame(1, $call->fresh()->billed_minutes);
        $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', 'like', "call:{$call->id}:minute:2%")->count());
        $this->assertSame(0, $this->reversals($call));
        $this->assertSame(960, $this->coinBalance($boy));
    }

    public function test_the_caller_is_still_refunded_when_the_host_row_was_deleted_mid_call(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 30);
        $this->beat($boy, $call);
        $this->assertSame(920, $this->coinBalance($boy));

        DB::table('call_sessions')->where('id', $call->id)->update(['callee_id' => null]);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();

        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ENDED, $row->status);
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(960, $this->coinBalance($boy));
        $this->assertSame(480, $this->earningsBalance($girl), 'no host to recover from');
        $reversal = DB::table('call_minute_reversals')->where('call_session_id', $call->id)->first();
        $this->assertNotNull($reversal);
        $this->assertNull($reversal->host_user_id);
        $this->assertSame(0, (int) $reversal->receivable_paise);
    }

    public function test_a_late_leave_after_the_call_ended_refunds_the_caller_even_when_the_host_row_is_gone(): void
    {
        [$boy, , $call, $answered] = $this->ongoing();
        $this->at($answered, 30);
        $this->beat($boy, $call);
        $this->at($answered, 90);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $this->assertSame(2, $call->fresh()->billed_minutes);
        $this->assertSame(920, $this->coinBalance($boy));

        DB::table('call_sessions')->where('id', $call->id)->update(['callee_id' => null]);
        app(CallService::class)->handleProviderLeave($call->channel_name, $boy->id, CallService::LEAVE_NORMAL, $answered->copy()->addSeconds(30));

        $row = $call->fresh();
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(960, $this->coinBalance($boy), 'the minute after the leave is refunded');
        $this->assertTrue($row->ended_at->equalTo($answered->copy()->addSeconds(30)));
        $this->assertSame(1, $this->reversals($call));
    }

    public function test_a_missing_earning_row_refunds_the_caller_with_zero_host_paise(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 30);
        $this->beat($boy, $call);

        DB::table('wallet_ledger_entries')->where('idempotency_key', "call:{$call->id}:minute:2:earning")->delete();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();

        $this->assertSame(1, $call->fresh()->billed_minutes);
        $this->assertSame(960, $this->coinBalance($boy));
        $this->assertSame(480, $this->earningsBalance($girl), 'the host balance is untouched when no earning row exists');
        $this->assertSame(0, (int) DB::table('call_minute_reversals')->where('call_session_id', $call->id)->value('host_paise'));
    }
}
