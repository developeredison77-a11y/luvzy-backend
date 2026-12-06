<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\CallGift;
use App\Models\CallGiftRequest;
use App\Models\CallSession;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\Calls\CallException;
use App\Services\Calls\CallGiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/**
 * Boundary and ordering cases for in-call gifts. Seeded video rate 40 coins/min, 30% host share: 440 coins funded gives
 * 400 after minute 1, so the caller may send at most 300 and talk time is 60 s of the paid minute plus 60 s per whole
 * 40 coins left (time is frozen by travelTo, so these numbers are exact).
 */
final class CallGiftBoundaryTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private const KEY = 'gift-key-0000001';

    private const KEY_2 = 'gift-key-0000002';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
    }

    /** @return array{0:User,1:User,2:CallSession} */
    private function ongoing(int $coins = 440): array
    {
        $boy = $this->boy($coins);
        $girl = $this->girl();

        return [$boy, $girl, $this->answeredCall($boy, $girl)];
    }

    private function send(User $as, CallSession $call, int $coins, string $key = self::KEY)
    {
        return $this->actingAs($as)->postJson("/api/v1/calls/{$call->id}/gifts", ['coins' => $coins, 'idempotency_key' => $key]);
    }

    private function ask(User $as, CallSession $call, int $coins)
    {
        return $this->actingAs($as)->postJson("/api/v1/calls/{$call->id}/gift-requests", ['coins' => $coins]);
    }

    private function accept(User $as, CallSession $call, int $id, ?int $coins = null, string $key = self::KEY)
    {
        return $this->actingAs($as)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$id}/accept", array_filter(['coins' => $coins, 'idempotency_key' => $key], fn ($v) => $v !== null));
    }

    private function seen(CallSession $call): void
    {
        CallSession::query()->whereKey($call->id)->update(['caller_last_seen_at' => now(), 'callee_last_seen_at' => now()]);
    }

    private function talk(User $as, CallSession $call): int
    {
        return (int) $this->actingAs($as)->getJson("/api/v1/calls/{$call->id}")->assertOk()->json('data.call.billing.talk_seconds_remaining');
    }

    public function test_the_minimum_of_fifty_works_and_talk_time_drops_by_whole_minutes(): void
    {
        [$boy, , $call] = $this->ongoing();
        $this->assertSame(660, $this->talk($boy, $call));

        $this->send($boy, $call, 49)->assertStatus(422);
        $this->assertSame(660, $this->talk($boy, $call));

        $this->send($boy, $call, 50)->assertOk()
            ->assertJsonPath('data.call.billing.balance', 350)
            ->assertJsonPath('data.call.billing.talk_seconds_remaining', 540);
        $this->assertSame(350, $this->coinBalance($boy));

        // 350 -> 250 loses 100 coins = 2.5 minutes of 40 coins: only 2 whole minutes fewer are funded (8 -> 6).
        $this->send($boy, $call, 100, self::KEY_2)->assertOk()->assertJsonPath('data.call.billing.talk_seconds_remaining', 420);
    }

    public function test_exactly_one_hundred_left_works_and_one_more_coin_fails(): void
    {
        [$boy, , $call] = $this->ongoing();

        $this->send($boy, $call, 301)->assertStatus(422)->assertJsonPath('max_sendable', 300);
        $this->assertSame(400, $this->coinBalance($boy));
        $this->send($boy, $call, 300)->assertOk()->assertJsonPath('data.call.billing.talk_seconds_remaining', 180);
        $this->assertSame(100, $this->coinBalance($boy));
        // Nothing more can be sent: the reserve of 100 is kept.
        $this->send($boy, $call, 50, self::KEY_2)->assertStatus(422)->assertJsonPath('max_sendable', 0);
        $this->assertSame(100, $this->coinBalance($boy));
    }

    public function test_accepting_above_the_limit_fails_but_the_limit_itself_and_a_lower_amount_work(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $id = $this->ask($girl, $call, 5000)->assertOk()->json('data.gift_request.id');
        $this->travel(2)->seconds();
        $this->seen($call);

        $this->accept($boy, $call, $id)->assertStatus(422)->assertJsonPath('max_sendable', 300);
        $this->accept($boy, $call, $id, 301)->assertStatus(422)->assertJsonPath('max_sendable', 300);
        $this->accept($boy, $call, $id, 49)->assertStatus(422);
        $this->assertSame(CallGiftRequest::STATUS_PENDING, CallGiftRequest::query()->findOrFail($id)->status);
        $this->assertSame(0, CallGift::query()->count());
        $this->assertSame(400, $this->coinBalance($boy));

        $this->accept($boy, $call, $id, 300)->assertOk()->assertJsonPath('data.gift.coins', 300);
        $this->assertSame(100, $this->coinBalance($boy));
        $this->assertSame(CallGiftRequest::STATUS_ACCEPTED, CallGiftRequest::query()->findOrFail($id)->status);
    }

    public function test_accept_just_before_expiry_works_and_just_after_is_409(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $first = $this->ask($girl, $call, 100)->assertOk()->json('data.gift_request.id');
        $this->travel(59)->seconds();
        $this->seen($call);
        $this->accept($boy, $call, $first)->assertOk();

        $second = $this->ask($girl, $call, 100)->assertOk()->json('data.gift_request.id');
        $this->travel(61)->seconds();
        $this->seen($call);
        $this->accept($boy, $call, $second, null, self::KEY_2)->assertStatus(409);
        $this->assertSame(CallGiftRequest::STATUS_EXPIRED, CallGiftRequest::query()->findOrFail($second)->status);
        $this->assertSame(1, CallGift::query()->count());
    }

    public function test_a_request_after_expiry_waits_for_the_cooldown_from_the_expiry(): void
    {
        [, $girl, $call] = $this->ongoing();
        $this->ask($girl, $call, 100)->assertOk();

        $this->travel(65)->seconds();
        $this->seen($call);
        // Expired 5 s ago, so 15 s of the 20 s cooldown remain.
        $this->ask($girl, $call, 100)->assertStatus(429)->assertJsonPath('retry_after_seconds', 15);

        $this->travel(16)->seconds();
        $this->seen($call);
        $this->ask($girl, $call, 100)->assertOk();
    }

    public function test_a_second_request_is_409_unless_it_is_the_same_coins(): void
    {
        [, $girl, $call] = $this->ongoing();
        $first = $this->ask($girl, $call, 100)->assertOk()->json('data.gift_request.id');

        $this->ask($girl, $call, 100)->assertOk()->assertJsonPath('data.gift_request.id', $first);
        $this->ask($girl, $call, 300)->assertStatus(409);
        $this->assertSame(1, CallGiftRequest::query()->count());
    }

    public function test_accept_after_the_call_ended_is_409_and_nothing_is_debited(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $id = $this->ask($girl, $call, 100)->assertOk()->json('data.gift_request.id');
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $balance = $this->coinBalance($boy);

        $this->accept($boy, $call, $id)->assertStatus(409);
        $this->send($boy, $call, 100, self::KEY_2)->assertStatus(409);
        $this->assertSame(0, CallGift::query()->count());
        $this->assertSame($balance, $this->coinBalance($boy));
    }

    public function test_a_gift_when_a_minute_is_due_charges_the_minute_first_then_checks_the_limits(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $this->travel(61)->seconds();
        $this->seen($call);

        // Minute 2 is due: 400 - 40 = 360, so the limit is 260, not the 300 of the stale balance.
        $this->send($boy, $call, 300)->assertStatus(422)
            ->assertJsonPath('balance', 360)
            ->assertJsonPath('max_sendable', 260);
        $fresh = $call->fresh();
        $this->assertSame(2, $fresh->billed_minutes);
        $this->assertSame(80, $fresh->coins_charged);
        $this->assertSame(360, $this->coinBalance($boy));

        $this->send($boy, $call, 260)->assertOk();
        $this->assertSame(100, $this->coinBalance($boy));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:2")->count());
        $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:minute:3")->count());
        $this->assertSame(2, $call->fresh()->billed_minutes);
        $this->assertSame(260, $call->fresh()->gift_coins);
    }

    public function test_a_gift_when_the_due_minute_cannot_be_paid_ends_the_call_and_is_refused(): void
    {
        $boy = $this->boy(60);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->assertSame(20, $this->coinBalance($boy));
        $this->travel(61)->seconds();
        $this->seen($call);

        $this->send($boy, $call, 50)->assertStatus(409);
        $this->assertSame(CallSession::STATUS_ENDED, $call->fresh()->status);
        $this->assertSame(20, $this->coinBalance($boy));
        $this->assertSame(0, CallGift::query()->count());
    }

    public function test_the_ledger_balances_for_several_gifts(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $girlBefore = $this->earningsBalance($girl);
        $this->send($boy, $call, 100)->assertOk();
        $id = $this->ask($girl, $call, 150)->assertOk()->json('data.gift_request.id');
        $this->travel(2)->seconds();
        $this->seen($call);
        $this->accept($boy, $call, $id, 75, self::KEY_2)->assertOk();

        $coins = CallGift::query()->sum('coins');
        $paise = CallGift::query()->sum('host_paise');
        $this->assertSame(175, (int) $coins);
        $this->assertSame(175 * 6, (int) $paise);

        $debits = WalletLedgerEntry::query()->where('reference_type', 'call_gift')->where('reference_id', (string) $call->id);
        $this->assertSame(2, $debits->count());
        $this->assertSame(175, (int) $debits->sum('units'));
        $credits = WalletLedgerEntry::query()->where('reference_type', 'call_gift_earning')->where('reference_id', (string) $call->id);
        $this->assertSame(2, $credits->count());
        $this->assertSame((int) $paise, (int) $credits->sum('units'));

        $this->assertSame(440 - 40 - 175, $this->coinBalance($boy));
        $this->assertSame($girlBefore + (int) $paise, $this->earningsBalance($girl));
        $fresh = $call->fresh();
        $this->assertSame(175, $fresh->gift_coins);
        $this->assertSame((int) $paise, $fresh->gift_host_earnings_paise);
    }

    public function test_paused_spending_blocks_accepting_a_request(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $id = $this->ask($girl, $call, 100)->assertOk()->json('data.gift_request.id');
        $boy->forceFill(['coin_spending_paused_at' => now()])->save();

        $this->accept($boy, $call, $id)->assertStatus(409);
        $this->assertSame(CallGiftRequest::STATUS_PENDING, CallGiftRequest::query()->findOrFail($id)->status);
        $this->assertSame(400, $this->coinBalance($boy));
    }

    public function test_every_gift_action_notifies_both_participants(): void
    {
        [$boy, $girl, $call] = $this->ongoing();

        $assertBoth = function (string $label) use ($boy, $girl): void {
            foreach ([$boy->id, $girl->id] as $userId) {
                Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === $userId && in_array('calls', $e->resources, true), "$label: user $userId");
            }
        };

        Event::fake([MemberPageUpdated::class]);
        $id = $this->ask($girl, $call, 100)->assertOk()->json('data.gift_request.id');
        $assertBoth('request');
        $this->travel(2)->seconds();
        $this->seen($call);

        Event::fake([MemberPageUpdated::class]);
        $this->accept($boy, $call, $id)->assertOk();
        $assertBoth('accept');

        Event::fake([MemberPageUpdated::class]);
        $this->send($boy, $call, 50, self::KEY_2)->assertOk();
        $assertBoth('send');

        $this->travel(21)->seconds();
        $this->seen($call);
        $second = $this->ask($girl, $call, 100)->assertOk()->json('data.gift_request.id');
        Event::fake([MemberPageUpdated::class]);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/gift-requests/{$second}/decline")->assertOk();
        $assertBoth('decline');
    }

    public function test_the_service_throws_a_call_exception_for_a_girl_accepting(): void
    {
        [, $girl, $call] = $this->ongoing();
        $request = app(CallGiftService::class)->request($girl, $call, 100);

        try {
            app(CallGiftService::class)->accept($girl, $call, $request, null, self::KEY);
            $this->fail('Expected a 403.');
        } catch (CallException $exception) {
            $this->assertSame(403, $exception->status);
        }
        $this->assertSame(CallGiftRequest::STATUS_PENDING, $request->fresh()->status);
    }
}
