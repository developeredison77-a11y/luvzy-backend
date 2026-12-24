<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallRating;
use App\Models\CallSession;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Calls\CallBillingService;
use App\Services\Calls\CallService;
use App\Services\Wallet\MemberWalletService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/**
 * Short paid call refund: a billable call that ends within agora.call_grace_seconds (10, inclusive, microsecond precision)
 * of being answered while only minute 1 is billed gets minute 1 refunded and the host's earning for it reversed, at most
 * agora.call_grace_daily_limit (3) times per caller per Asia/Kolkata day. Video: 40 coins and 240 paise per minute.
 */
final class CallShortCallRefundTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private int $keys = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->bootCallFixtures();
        // Staleness has its own tests below; the rest advance time without a heartbeat from both sides.
        config(['agora.heartbeat_stale' => 100000]);
    }

    // ---------------------------------------------------------------- helpers

    /** @return array{0:User,1:User,2:CallSession,3:CarbonImmutable} */
    private function ongoing(int $coins = 1000, string $type = 'video', bool $paid = true): array
    {
        $boy = $this->boy($coins);
        $girl = $this->girl($paid);
        $call = $this->answeredCall($boy, $girl, $type, $this->key());

        return [$boy, $girl, $call, CarbonImmutable::instance($call->answered_at)];
    }

    private function key(): string
    {
        return 'grace-key-'.str_pad((string) ++$this->keys, 6, '0', STR_PAD_LEFT);
    }

    private function at(CarbonInterface $answered, int $seconds, int $micro = 0): void
    {
        $this->travelTo($answered->copy()->addSeconds($seconds)->addMicroseconds($micro));
    }

    private function hangUp(User $user, CallSession $call): void
    {
        $this->actingAs($user)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
    }

    private function entries(CallSession $call, string $type): int
    {
        return WalletLedgerEntry::query()->where('reference_type', $type)->where('reference_id', (string) $call->id)->count();
    }

    private function reversals(CallSession $call): int
    {
        return DB::table('call_minute_reversals')->where('call_session_id', $call->id)->count();
    }

    private function assertRefunded(CallSession $call, User $boy, User $girl, int $coinsBefore = 1000): void
    {
        $row = $call->fresh();
        $this->assertSame(0, $row->billed_minutes);
        $this->assertSame(0, $row->coins_charged);
        $this->assertSame(0, $row->host_earnings_paise);
        // Left as is (answered_at + 60 s), so the reported talk time stays real.
        $this->assertTrue($row->funded_until->equalTo($row->answered_at->copy()->addSeconds(60)));
        $this->assertSame($coinsBefore, $this->coinBalance($boy));
        $this->assertSame(0, $this->earningsBalance($girl));
        $this->assertSame(1, $this->entries($call, CallBillingService::GRACE_REFUND));
        $this->assertSame(1, $this->entries($call, CallBillingService::GRACE_EARNING_RECOVERY));
        $this->assertSame(1, $this->reversals($call));
        $this->assertSame(1, (int) DB::table('call_minute_reversals')->where('call_session_id', $call->id)->value('minute'));
    }

    private function assertNotRefunded(CallSession $call, User $boy, User $girl): void
    {
        $row = $call->fresh();
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(40, $row->coins_charged);
        $this->assertSame(240, $row->host_earnings_paise);
        $this->assertSame(960, $this->coinBalance($boy));
        $this->assertSame(240, $this->earningsBalance($girl));
        $this->assertSame(0, $this->entries($call, CallBillingService::GRACE_REFUND));
        $this->assertSame(0, $this->entries($call, CallBillingService::GRACE_EARNING_RECOVERY));
        $this->assertSame(0, $this->reversals($call));
    }

    // ---------------------------------------------------------------- the rule

    public function test_a_caller_hang_up_after_five_seconds_refunds_minute_one_and_reverses_the_host_earning(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->assertSame(960, $this->coinBalance($boy));
        $this->assertSame(240, $this->earningsBalance($girl));

        $this->at($answered, 5);
        $this->hangUp($boy, $call);

        $this->assertRefunded($call, $boy, $girl);
        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ENDED, $row->status);
        $this->assertSame('hangup', $row->end_reason);
        $this->assertSame($boy->id, $row->ended_by_user_id);
        $this->assertTrue($row->ended_at->equalTo($answered->copy()->addSeconds(5)));

        $credit = WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:1:reversal")->sole();
        $this->assertSame('call_grace_refund', $credit->reference_type);
        $this->assertSame('credit', $credit->direction);
        $this->assertSame(40, $credit->units);
        $this->assertSame('Refund of call minute 1: call ended within 10 seconds.', $credit->reason);
        $debit = WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:1:earning:reversal")->sole();
        $this->assertSame('call_grace_earning_recovery', $debit->reference_type);
        $this->assertSame('debit', $debit->direction);
        $this->assertSame(240, $debit->units);
        $this->assertSame('Recovery of call minute 1: call ended within 10 seconds.', $debit->reason);
        $reversal = DB::table('call_minute_reversals')->where('call_session_id', $call->id)->first();
        $this->assertSame(40, (int) $reversal->coins);
        $this->assertSame(240, (int) $reversal->host_paise);
        $this->assertSame(0, (int) $reversal->receivable_paise);
        $this->assertSame($girl->id, (int) $reversal->host_user_id);
        // The old unstarted-minute types are not used for minute 1.
        $this->assertSame(0, $this->entries($call, 'call_minute_reversal'));
        $this->assertSame(0, $this->entries($call, 'call_earning_recovery'));
    }

    public function test_a_host_hang_up_after_five_seconds_refunds_too(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();

        $this->at($answered, 5);
        $this->hangUp($girl, $call);

        $this->assertRefunded($call, $boy, $girl);
        $this->assertSame($girl->id, $call->fresh()->ended_by_user_id);
    }

    /** @return array<string, array{0:int, 1:int, 2:bool}> */
    public static function boundaries(): array
    {
        return [
            'exactly 10.000000 s is inside the grace' => [10, 0, true],
            '10.000001 s is outside' => [10, 1, false],
            '11 s is outside' => [11, 0, false],
            '9.999999 s is inside' => [9, 999_999, true],
        ];
    }

    #[DataProvider('boundaries')]
    public function test_the_grace_boundary_is_ten_seconds_inclusive_to_the_microsecond(int $seconds, int $micro, bool $refunded): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();

        $this->at($answered, $seconds, $micro);
        $this->hangUp($boy, $call);

        $refunded ? $this->assertRefunded($call, $boy, $girl) : $this->assertNotRefunded($call, $boy, $girl);
    }

    public function test_a_prepaid_minute_two_and_minute_one_are_both_refunded_without_duplicates(): void
    {
        config(['agora.billing_lookahead' => 55]);
        [$boy, $girl, $call, $answered] = $this->ongoing();

        $this->at($answered, 6);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->assertSame(2, $call->fresh()->billed_minutes, 'minute 2 is prepaid at 6 s with a 55 s lookahead');
        $this->assertSame(920, $this->coinBalance($boy));

        $this->at($answered, 8);
        $this->hangUp($boy, $call);

        $row = $call->fresh();
        $this->assertSame(0, $row->billed_minutes);
        $this->assertSame(0, $row->coins_charged);
        $this->assertSame(0, $row->host_earnings_paise);
        $this->assertSame(1000, $this->coinBalance($boy), 'both minutes are back');
        $this->assertSame(0, $this->earningsBalance($girl));
        $this->assertSame(1, $this->entries($call, CallBillingService::GRACE_REFUND));
        $this->assertSame(1, $this->entries($call, CallBillingService::GRACE_EARNING_RECOVERY));
        $this->assertSame(2, $this->reversals($call));
        $this->assertSame(1, $this->entries($call, 'call_minute_reversal'));
        $this->assertSame(1, $this->entries($call, 'call_earning_recovery'));
        $this->assertSame(0, DB::table('call_minute_reversals')->where('call_session_id', $call->id)->where('minute', 2)->value('receivable_paise'));
        $this->assertSame(1, (int) DB::table('call_minute_reversals')->where('call_session_id', $call->id)->where('minute', 1)->count());
    }

    public function test_replays_and_late_leaves_after_a_refund_add_nothing(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 5);
        $this->hangUp($boy, $call);
        $this->assertRefunded($call, $boy, $girl);

        $this->hangUp($boy, $call);
        $service = app(CallService::class);
        $service->handleProviderLeave($call->channel_name, $boy->id, CallService::LEAVE_NORMAL, $answered->copy()->addSeconds(3));
        $service->handleProviderLeave($call->channel_name, $girl->id, CallService::LEAVE_NORMAL, $answered->copy()->addSeconds(3));
        $this->artisan('calls:sweep')->assertSuccessful();

        $this->assertRefunded($call, $boy, $girl);
        $this->assertSame(CallSession::STATUS_ENDED, $call->fresh()->status);
    }

    // ---------------------------------------------------------------- every end path

    /** @return array<string, array{0:int}> */
    public static function leaveReasons(): array
    {
        return [
            'normal leave (1)' => [CallService::LEAVE_NORMAL],
            'token expired (12)' => [CallService::LEAVE_TOKEN_EXPIRED],
        ];
    }

    #[DataProvider('leaveReasons')]
    public function test_a_provider_leave_after_four_seconds_refunds(int $reason): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();

        $this->at($answered, 5);
        app(CallService::class)->handleProviderLeave($call->channel_name, $boy->id, $reason, $answered->copy()->addSeconds(4));

        $this->assertRefunded($call, $boy, $girl);
        $this->assertSame(CallSession::STATUS_ENDED, $call->fresh()->status);
    }

    public function test_a_refunded_call_reports_its_real_talk_time_through_the_api(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 5);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")
            ->assertOk()
            ->assertJsonPath('data.call.duration_seconds', 5);

        $this->assertRefunded($call, $boy, $girl);
    }

    public function test_a_late_leave_six_seconds_in_after_a_hang_up_at_eighteen_refunds_and_pulls_ended_at_back(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 18);
        $this->hangUp($boy, $call);
        $this->assertNotRefunded($call, $boy, $girl);

        app(CallService::class)->handleProviderLeave($call->channel_name, $boy->id, CallService::LEAVE_NORMAL, $answered->copy()->addSeconds(6));
        app(CallService::class)->handleProviderLeave($call->channel_name, $boy->id, CallService::LEAVE_NORMAL, $answered->copy()->addSeconds(6));

        $this->assertRefunded($call, $boy, $girl);
        $row = $call->fresh();
        $this->assertTrue($row->ended_at->equalTo($answered->copy()->addSeconds(6)));
        $this->assertSame('hangup', $row->end_reason);
    }

    public function test_a_late_leave_never_refunds_a_call_the_caller_already_rated(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 18);
        $this->hangUp($boy, $call);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 1])->assertCreated();

        app(CallService::class)->handleProviderLeave($call->channel_name, $boy->id, CallService::LEAVE_NORMAL, $answered->copy()->addSeconds(6));

        // A refunded call never carries a rating: this one keeps minute 1, while ended_at is still pulled back.
        $this->assertNotRefunded($call, $boy, $girl);
        $this->assertTrue($call->fresh()->ended_at->equalTo($answered->copy()->addSeconds(6)));
        $this->assertSame(1, (int) CallRating::query()->where('call_session_id', $call->id)->value('stars'));
    }

    public function test_a_late_leave_still_refunds_a_call_the_caller_only_skipped_rating(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 18);
        $this->hangUp($boy, $call);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating/skip")->assertCreated();

        app(CallService::class)->handleProviderLeave($call->channel_name, $boy->id, CallService::LEAVE_NORMAL, $answered->copy()->addSeconds(6));

        $this->assertRefunded($call, $boy, $girl);
    }

    public function test_a_short_free_call_is_never_refunded_and_stays_rateable(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing(0, 'video', false);
        $this->at($answered, 5);
        $this->hangUp($boy, $call);

        $this->assertSame(0, $this->entries($call, CallBillingService::GRACE_REFUND));
        $this->actingAs($boy)->getJson("/api/v1/calls/{$call->id}")->assertOk()->assertJsonPath('data.call.rating', ['can_rate' => true]);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/rating", ['stars' => 5])->assertCreated();
    }

    public function test_a_late_leave_after_an_admin_end_keeps_admin_ended_and_still_refunds(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 18);
        app(CallService::class)->endByAdmin($call->fresh());
        $this->assertNotRefunded($call, $boy, $girl);

        app(CallService::class)->handleProviderLeave($call->channel_name, $boy->id, CallService::LEAVE_NORMAL, $answered->copy()->addSeconds(6));

        $this->assertRefunded($call, $boy, $girl);
        $row = $call->fresh();
        $this->assertSame(CallService::END_REASON_ADMIN_ENDED, $row->end_reason);
        $this->assertNull($row->ended_by_user_id);
        $this->assertTrue($row->ended_at->equalTo($answered->copy()->addSeconds(6)));
    }

    public function test_a_late_leave_after_a_hang_up_at_thirty_pulls_ended_at_back_but_keeps_minute_one_billed(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 30);
        $this->hangUp($boy, $call);

        app(CallService::class)->handleProviderLeave($call->channel_name, $boy->id, CallService::LEAVE_NORMAL, $answered->copy()->addSeconds(6));

        $this->assertNotRefunded($call, $boy, $girl);
        $row = $call->fresh();
        $this->assertTrue($row->ended_at->equalTo($answered->copy()->addSeconds(6)));
        $this->assertSame('hangup', $row->end_reason);
    }

    public function test_a_late_leave_refund_limit_is_grace_plus_ten_seconds_inclusive(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $this->at($answered, 20);
        $this->hangUp($boy, $call);
        app(CallService::class)->handleProviderLeave($call->channel_name, $boy->id, CallService::LEAVE_NORMAL, $answered->copy()->addSeconds(6));
        $this->assertRefunded($call, $boy, $girl);

        [$boy2, $girl2, $call2, $answered2] = $this->ongoing();
        $this->at($answered2, 20, 1);
        $this->hangUp($boy2, $call2);
        app(CallService::class)->handleProviderLeave($call2->channel_name, $boy2->id, CallService::LEAVE_NORMAL, $answered2->copy()->addSeconds(6));
        $this->assertNotRefunded($call2, $boy2, $girl2);
    }

    public function test_an_admin_end_after_five_seconds_refunds(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();

        $this->at($answered, 5);
        app(CallService::class)->endByAdmin($call->fresh());

        $this->assertRefunded($call, $boy, $girl);
        $this->assertSame(CallService::END_REASON_ADMIN_ENDED, $call->fresh()->end_reason);
    }

    public function test_ending_the_active_calls_of_a_suspended_member_refunds(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();

        $this->at($answered, 5);
        app(CallService::class)->endActiveCallsFor($girl);

        $this->assertRefunded($call, $boy, $girl);
        $this->assertSame('ineligible', $call->fresh()->end_reason);
    }

    public function test_a_call_where_both_sides_went_silent_within_ten_seconds_refunds(): void
    {
        config(['agora.heartbeat_stale' => 60]);
        [$boy, $girl, $call, $answered] = $this->ongoing();

        $this->at($answered, 200);
        $this->artisan('calls:sweep')->assertSuccessful();

        $this->assertRefunded($call, $boy, $girl);
        $row = $call->fresh();
        $this->assertSame('connection_lost', $row->end_reason);
        $this->assertTrue($row->ended_at->equalTo($answered));
    }

    public function test_one_side_still_heartbeating_past_ten_seconds_keeps_the_minute(): void
    {
        config(['agora.heartbeat_stale' => 60]);
        [$boy, $girl, $call, $answered] = $this->ongoing();

        $this->at($answered, 20);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk();
        $this->at($answered, 200);
        $this->artisan('calls:sweep')->assertSuccessful();

        $this->assertNotRefunded($call, $boy, $girl);
        $row = $call->fresh();
        $this->assertSame('connection_lost', $row->end_reason);
        $this->assertTrue($row->ended_at->equalTo($answered->copy()->addSeconds(20)));
    }

    public function test_paid_calling_switched_off_mid_call_ends_it_and_refunds_a_short_call(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();

        $this->at($answered, 5);
        config(['agora.paid_enforcement_verified' => false]);
        $this->artisan('calls:sweep')->assertSuccessful();

        $this->assertRefunded($call, $boy, $girl);
        $this->assertSame('connection_lost', $call->fresh()->end_reason);
    }

    // ---------------------------------------------------------------- daily cap

    private function shortCall(User $boy, User $girl, ?CarbonInterface $answerAt = null, int $lengthSeconds = 3): CallSession
    {
        if ($answerAt !== null) {
            $this->travelTo($answerAt);
        }
        $call = $this->answeredCall($boy, $girl, 'video', $this->key());
        $this->travel($lengthSeconds)->seconds();
        $this->hangUp($boy, $call);

        return $call->fresh();
    }

    public function test_three_refunds_per_caller_per_day_and_the_fourth_keeps_minute_one(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $other = $this->boy(1000);

        foreach (range(1, 3) as $n) {
            $call = $this->shortCall($boy, $girl);
            $this->assertSame(0, $call->billed_minutes, "refund {$n}");
            $this->travel(2)->seconds();
        }
        $this->assertSame(1000, $this->coinBalance($boy));

        $fourth = $this->shortCall($boy, $girl);
        $this->assertSame(1, $fourth->billed_minutes);
        $this->assertSame(40, $fourth->coins_charged);
        $this->assertSame(240, $fourth->host_earnings_paise);
        $this->assertSame(960, $this->coinBalance($boy));
        $this->assertSame(0, $this->entries($fourth, CallBillingService::GRACE_REFUND));
        $this->assertSame(0, $this->reversals($fourth));
        $this->assertSame(240, $this->earningsBalance($girl));

        // The cap is per caller: another caller is refunded.
        $this->travel(2)->seconds();
        $this->assertSame(0, $this->shortCall($other, $girl)->billed_minutes);
        $this->assertSame(1000, $this->coinBalance($other));
    }

    public function test_the_cap_resets_at_midnight_in_india_by_posting_time(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        foreach (range(1, 3) as $ignored) {
            $this->assertSame(0, $this->shortCall($boy, $girl)->billed_minutes);
            $this->travel(2)->seconds();
        }

        // Answered 23:59:58 IST and hung up 23:59:59 IST (18:29:59 UTC): still the same India day, so capped.
        $capped = $this->shortCall($boy, $girl, Carbon::parse('2026-11-19 18:29:58', 'UTC'), 1);
        $this->assertSame('2026-11-19 18:29:59', now()->toDateTimeString());
        $this->assertSame(1, $capped->billed_minutes);
        $this->assertSame(0, $this->entries($capped, CallBillingService::GRACE_REFUND));

        // Answered 23:59:59 IST, hung up 00:00:00 IST the next day (18:30:00 UTC): a new day, so refunded.
        $refunded = $this->shortCall($boy, $girl, Carbon::parse('2026-11-19 18:29:59', 'UTC'), 1);
        $this->assertSame('2026-11-19 18:30:00', now()->toDateTimeString());
        $this->assertSame(0, $refunded->billed_minutes);
        $this->assertSame(1, $this->entries($refunded, CallBillingService::GRACE_REFUND));
    }

    public function test_refunds_of_the_previous_india_day_do_not_count(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        foreach (range(1, 3) as $ignored) {
            $this->shortCall($boy, $girl);
            $this->travel(2)->seconds();
        }

        $next = $this->shortCall($boy, $girl, Carbon::parse('2026-11-20 06:30:00', 'UTC'));
        $this->assertSame(0, $next->billed_minutes);
    }

    public function test_the_cap_count_is_a_locking_read(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl, 'video', $this->key());
        $this->travel(2)->seconds();

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $this->hangUp($boy, $call);

        // SQLite has no row locks and omits "for update"; the query must still be the count over call_grace_refund entries.
        $count = array_values(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'count(*)') && str_contains($sql, 'wallet_ledger_entries')));
        $this->assertCount(1, $count);
        $this->assertSame(0, $call->fresh()->billed_minutes);
    }

    // ---------------------------------------------------------------- switches and defaults

    public function test_grace_seconds_zero_disables_the_refund(): void
    {
        config(['agora.call_grace_seconds' => 0]);
        [$boy, $girl, $call, $answered] = $this->ongoing();

        $this->at($answered, 0);
        $this->hangUp($boy, $call);

        $this->assertNotRefunded($call, $boy, $girl);
    }

    public function test_daily_limit_zero_disables_the_refund(): void
    {
        config(['agora.call_grace_daily_limit' => 0]);
        [$boy, $girl, $call, $answered] = $this->ongoing();

        $this->at($answered, 3);
        $this->hangUp($boy, $call);

        $this->assertNotRefunded($call, $boy, $girl);
    }

    public function test_a_longer_configured_grace_applies(): void
    {
        config(['agora.call_grace_seconds' => 20]);
        [$boy, $girl, $call, $answered] = $this->ongoing();

        $this->at($answered, 20);
        $this->hangUp($boy, $call);

        $this->assertRefunded($call, $boy, $girl);
    }

    /** @return array<string, array{0:?string, 1:int, 2:int}> */
    public static function envValues(): array
    {
        return [
            'unset' => [null, 10, 3],
            'empty' => ['', 10, 3],
            'not numeric' => ['abc', 10, 3],
            'custom' => ['7', 7, 7],
            'clamped to 30 seconds' => ['99', 30, 99],
            'negative is zero' => ['-4', 0, 0],
            'zero' => ['0', 0, 0],
        ];
    }

    #[DataProvider('envValues')]
    public function test_the_shipped_config_defaults_and_clamps(?string $env, int $seconds, int $limit): void
    {
        $names = ['CALL_GRACE_SECONDS', 'CALL_GRACE_DAILY_LIMIT'];
        $before = [];
        foreach ($names as $name) {
            $before[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
            $this->setEnv($name, $env);
        }

        try {
            $config = require base_path('config/agora.php');
        } finally {
            foreach ($before as $name => [$process, $envValue, $serverValue]) {
                $process === false ? putenv($name) : putenv("{$name}={$process}");
                $envValue === null ? $this->forget($_ENV, $name) : $_ENV[$name] = $envValue;
                $serverValue === null ? $this->forget($_SERVER, $name) : $_SERVER[$name] = $serverValue;
            }
        }

        $this->assertSame($seconds, $config['call_grace_seconds']);
        $this->assertSame($limit, $config['call_grace_daily_limit']);
    }

    private function setEnv(string $name, ?string $value): void
    {
        if ($value === null) {
            putenv($name);
            $this->forget($_ENV, $name);
            $this->forget($_SERVER, $name);

            return;
        }
        putenv("{$name}={$value}");
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }

    /** @param array<string, mixed> $bag */
    private function forget(array &$bag, string $name): void
    {
        unset($bag[$name]);
    }

    // ---------------------------------------------------------------- what is never refunded

    public function test_a_non_billable_call_is_untouched(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing(0, 'video', false);
        $this->assertFalse((bool) $call->is_billable);

        $this->at($answered, 3);
        $this->hangUp($boy, $call);

        $row = $call->fresh();
        $this->assertSame(0, $row->billed_minutes);
        $this->assertSame(0, $this->entries($call, CallBillingService::GRACE_REFUND));
        $this->assertSame(0, $this->reversals($call));
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_id', (string) $call->id)->count());
    }

    public function test_gifts_sent_during_the_call_are_never_refunded(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing(1000);
        $this->at($answered, 3);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gifts", ['gift_id' => $this->giftFor(150)->id, 'idempotency_key' => 'grace-gift-key-0001'])->assertSuccessful();
        $giftEarning = $this->earningsBalance($girl) - 240;
        $this->assertGreaterThan(0, $giftEarning);
        $this->assertSame(810, $this->coinBalance($boy));

        $this->at($answered, 5);
        $this->hangUp($boy, $call);

        $this->assertSame(850, $this->coinBalance($boy), 'only the 40 coin minute is refunded, not the 150 coin gift');
        $this->assertSame($giftEarning, $this->earningsBalance($girl), 'the host keeps the gift share');
        $this->assertSame(1, $this->entries($call, CallBillingService::GRACE_REFUND));
        $this->assertSame(1, $this->entries($call, 'call_gift'));
        $this->assertSame(1, $this->entries($call, 'call_gift_earning'));
    }

    // ---------------------------------------------------------------- host side

    public function test_a_host_who_already_withdrew_the_earning_leaves_a_receivable_and_the_caller_is_still_refunded(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        $wallets = app(MemberWalletService::class);
        $wallets->debit($wallets->earningsWallet($girl), 240, 'test:withdrawn', 'test', '1', 'Synthetic withdrawal');
        $this->assertSame(0, $this->earningsBalance($girl));

        $this->at($answered, 5);
        $this->hangUp($boy, $call);

        $row = $call->fresh();
        $this->assertSame(0, $row->billed_minutes);
        $this->assertSame(1000, $this->coinBalance($boy));
        $this->assertSame(0, $this->earningsBalance($girl), 'the balance never goes negative');
        $this->assertSame(1, $this->entries($call, CallBillingService::GRACE_REFUND));
        $this->assertSame(0, $this->entries($call, CallBillingService::GRACE_EARNING_RECOVERY));
        $this->assertSame(240, (int) DB::table('call_minute_reversals')->where('call_session_id', $call->id)->value('receivable_paise'));
    }

    public function test_a_deleted_host_does_not_block_the_caller_refund(): void
    {
        [$boy, $girl, $call, $answered] = $this->ongoing();
        DB::table('call_sessions')->where('id', $call->id)->update(['callee_id' => null]);

        $this->at($answered, 5);
        $this->hangUp($boy, $call);

        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ENDED, $row->status);
        $this->assertSame(0, $row->billed_minutes);
        $this->assertSame(1000, $this->coinBalance($boy));
        $this->assertSame(240, $this->earningsBalance($girl), 'no host to recover from');
        $this->assertSame(1, $this->entries($call, CallBillingService::GRACE_REFUND));
        $reversal = DB::table('call_minute_reversals')->where('call_session_id', $call->id)->first();
        $this->assertNull($reversal->host_user_id);
        $this->assertSame(0, (int) $reversal->receivable_paise);
    }

    public function test_an_inactive_caller_wallet_skips_the_grace_refund_but_never_blocks_the_end(): void
    {
        Log::spy();
        [$boy, $girl, $call, $answered] = $this->ongoing();
        WalletAccount::query()->where('user_id', $boy->id)->where('asset_type', 'coins')->update(['is_active' => false]);

        $this->at($answered, 5);
        $this->hangUp($boy, $call);

        $this->assertSame(CallSession::STATUS_ENDED, $call->fresh()->status);
        $this->assertSame(1, $call->fresh()->billed_minutes);
        $this->assertSame(0, $this->entries($call, CallBillingService::GRACE_REFUND));
        $this->assertSame(0, $this->reversals($call));
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'caller coin wallet is inactive'))->once();
    }

    public function test_an_inactive_host_earnings_wallet_skips_the_grace_refund_but_never_blocks_the_end(): void
    {
        Log::spy();
        [$boy, $girl, $call, $answered] = $this->ongoing();
        WalletAccount::query()->where('user_id', $girl->id)->where('asset_type', 'earnings')->update(['is_active' => false]);

        $this->at($answered, 5);
        $this->hangUp($boy, $call);

        $this->assertSame(CallSession::STATUS_ENDED, $call->fresh()->status);
        $this->assertSame(1, $call->fresh()->billed_minutes);
        $this->assertSame(960, $this->coinBalance($boy));
        $this->assertSame(0, $this->entries($call, CallBillingService::GRACE_REFUND));
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'host earnings wallet is inactive'))->once();
    }

    public function test_a_missing_minute_one_charge_row_keeps_the_minute_and_still_ends_the_call(): void
    {
        [$boy, , $call, $answered] = $this->ongoing();
        DB::table('wallet_ledger_entries')->where('idempotency_key', "call:{$call->id}:minute:1")->delete();

        $this->at($answered, 5);
        $this->hangUp($boy, $call);

        $row = $call->fresh();
        $this->assertSame(CallSession::STATUS_ENDED, $row->status);
        $this->assertSame(1, $row->billed_minutes);
        $this->assertSame(0, $this->entries($call, CallBillingService::GRACE_REFUND));
        $this->assertSame(0, $this->reversals($call));
    }
}
