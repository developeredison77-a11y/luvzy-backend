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
use App\Services\Wallet\RevenueShareCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/**
 * Service-level smoke test for in-call gifts. Seeded video rate 40 coins/min, so a boy funded with 440 coins has
 * 400 left once minute 1 is charged: with the 100-coin reserve he can send at most 300 coins.
 */
final class CallGiftServiceSmokeTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private const KEY = 'gift-key-0000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
    }

    private function service(): CallGiftService
    {
        return app(CallGiftService::class);
    }

    /** @return array{0:User,1:User,2:CallSession} */
    private function ongoing(int $coins = 440): array
    {
        $boy = $this->boy($coins);
        $girl = $this->girl();

        return [$boy, $girl, $this->answeredCall($boy, $girl)];
    }

    private function statusOf(callable $action): int
    {
        try {
            $action();
        } catch (CallException $exception) {
            return $exception->status;
        }

        return 0;
    }

    /** Both apps are alive, so a time travel inside a test does not end the call as stale. */
    private function seen(CallSession $call): void
    {
        CallSession::query()->whereKey($call->id)->update(['caller_last_seen_at' => now(), 'callee_last_seen_at' => now()]);
    }

    public function test_send_respects_the_reserve(): void
    {
        [$boy, , $call] = $this->ongoing();
        $this->assertSame(400, $this->coinBalance($boy));

        $this->assertSame(422, $this->statusOf(fn () => $this->service()->send($boy, $call, $this->giftFor(301)->id, self::KEY)));
        $this->assertSame(400, $this->coinBalance($boy));

        try {
            $this->service()->send($boy, $call, $this->giftFor(301)->id, self::KEY);
        } catch (CallException $exception) {
            $this->assertSame(100, $exception->extra['reserve_coins']);
            $this->assertSame(300, $exception->extra['max_sendable']);
            $this->assertSame(400, $exception->extra['balance']);
        }

        $gift = $this->service()->send($boy, $call, $this->giftFor(300)->id, self::KEY);
        $this->assertSame(300, $gift->coins);
        $this->assertSame(100, $this->coinBalance($boy));
        $this->assertSame(300, $call->fresh()->gift_coins);
    }

    public function test_the_host_earns_her_snapshot_share_and_the_ledger_is_keyed_by_the_gift(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $gift = $this->service()->send($boy, $call, $this->giftFor(300)->id, self::KEY);

        $row = $call->fresh();
        $expected = app(RevenueShareCalculator::class)->split(300, (string) $row->commission_percentage, (int) $row->coin_value_micro_inr)->hostPaise;
        $this->assertSame(1800, $expected);
        $this->assertSame($expected, $gift->host_paise);
        $this->assertSame($expected, $row->gift_host_earnings_paise);
        $this->assertSame(240 + $expected, $this->earningsBalance($girl));

        $debit = WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:gift:{$gift->id}")->firstOrFail();
        $this->assertSame('call_gift', $debit->reference_type);
        $this->assertSame((string) $call->id, $debit->reference_id);
        $this->assertSame('debit', $debit->direction);
        $this->assertSame(300, (int) $debit->units);
        $credit = WalletLedgerEntry::query()->where('idempotency_key', "call:{$call->id}:gift:{$gift->id}:earning")->firstOrFail();
        $this->assertSame('call_gift_earning', $credit->reference_type);
        $this->assertSame((string) $call->id, $credit->reference_id);
        $this->assertSame($expected, (int) $credit->units);
        $this->assertSame($debit->id, $gift->fresh()->debit_ledger_entry_id);
        $this->assertSame($credit->id, $gift->fresh()->earning_ledger_entry_id);
    }

    public function test_the_same_key_replays_without_a_second_debit_and_a_reused_key_is_refused(): void
    {
        [$boy, , $call] = $this->ongoing();
        $first = $this->service()->send($boy, $call, $this->giftFor(100)->id, self::KEY);
        $again = $this->service()->send($boy, $call, $this->giftFor(100)->id, self::KEY);

        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, CallGift::query()->count());
        $this->assertSame(300, $this->coinBalance($boy));

        $this->expectException(ValidationException::class);
        $this->service()->send($boy, $call, $this->giftFor(150)->id, self::KEY);
    }

    public function test_the_girl_cannot_send_and_the_caller_cannot_request(): void
    {
        [$boy, $girl, $call] = $this->ongoing();

        $this->assertSame(403, $this->statusOf(fn () => $this->service()->send($girl, $call, 100, self::KEY)));
        $this->assertSame(403, $this->statusOf(fn () => $this->service()->request($boy, $call, $this->giftFor(100)->id)));
        $this->assertSame(0, CallGift::query()->count());
    }

    public function test_a_request_is_accepted_at_its_frozen_price_and_a_second_accept_is_closed(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $request = $this->service()->request($girl, $call, $this->giftFor(150)->id);
        $this->assertSame('pending', $request->status);
        $this->assertSame($request->id, $this->service()->request($girl, $call, $this->giftFor(150)->id)->id);
        $this->assertSame(409, $this->statusOf(fn () => $this->service()->request($girl, $call, $this->giftFor(250)->id)));

        $this->travel(2)->seconds();
        $this->seen($call);
        $gift = $this->service()->accept($boy, $call, $request, self::KEY);
        $this->assertSame(150, $gift->coins);
        $this->assertSame($request->id, $gift->call_gift_request_id);
        $row = $request->fresh();
        $this->assertSame(CallGiftRequest::STATUS_ACCEPTED, $row->status);
        $this->assertSame($gift->id, $row->call_gift_id);
        $this->assertSame(250, $this->coinBalance($boy));

        $this->assertSame($gift->id, $this->service()->accept($boy, $call, $request, self::KEY)->id);
        $this->assertSame(409, $this->statusOf(fn () => $this->service()->accept($boy, $call, $request, 'gift-key-0000002')));
        $this->assertSame(1, CallGift::query()->count());
        $this->assertSame(250, $this->coinBalance($boy));
    }

    public function test_a_request_may_exceed_the_balance_and_is_refused_while_he_cannot_afford_it(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $request = $this->service()->request($girl, $call, $this->giftFor(5000)->id);
        $this->travel(2)->seconds();
        $this->seen($call);

        $this->assertSame(422, $this->statusOf(fn () => $this->service()->accept($boy, $call, $request, self::KEY)));
        $this->assertSame(CallGiftRequest::STATUS_PENDING, $request->fresh()->status);
    }

    public function test_a_request_expires_after_sixty_seconds(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $request = $this->service()->request($girl, $call, $this->giftFor(100)->id);

        $this->travel(61)->seconds();
        $this->seen($call);

        $this->assertSame(409, $this->statusOf(fn () => $this->service()->accept($boy, $call, $request, self::KEY)));
        $this->assertSame(CallGiftRequest::STATUS_EXPIRED, $request->fresh()->status);
        $this->assertSame(0, CallGift::query()->count());
        $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
    }

    public function test_a_declined_request_starts_a_cooldown(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $request = $this->service()->request($girl, $call, $this->giftFor(100)->id);
        $this->service()->decline($boy, $call, $request);
        $this->assertSame(CallGiftRequest::STATUS_DECLINED, $request->fresh()->status);

        try {
            $this->service()->request($girl, $call, $this->giftFor(100)->id);
            $this->fail('Expected a cooldown.');
        } catch (CallException $exception) {
            $this->assertSame(429, $exception->status);
            $this->assertSame(20, $exception->extra['retry_after_seconds']);
        }

        $this->travel(21)->seconds();
        $this->seen($call);
        $this->assertSame('pending', $this->service()->request($girl, $call, $this->giftFor(100)->id)->status);
    }

    public function test_the_host_can_cancel_her_own_request(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $request = $this->service()->request($girl, $call, $this->giftFor(100)->id);

        $this->assertSame(403, $this->statusOf(fn () => $this->service()->cancel($boy, $call, $request)));
        $this->assertSame(403, $this->statusOf(fn () => $this->service()->decline($girl, $call, $request)));
        $this->service()->cancel($girl, $call, $request);
        $this->assertSame(CallGiftRequest::STATUS_CANCELLED, $request->fresh()->status);
        $this->assertSame(409, $this->statusOf(fn () => $this->service()->decline($boy, $call, $request)));
    }

    public function test_a_non_billable_call_refuses_gifts(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl(false);
        $call = $this->answeredCall($boy, $girl);
        $this->assertFalse((bool) $call->is_billable);

        $this->assertSame(409, $this->statusOf(fn () => $this->service()->send($boy, $call, $this->giftFor(100)->id, self::KEY)));
        $this->assertSame(409, $this->statusOf(fn () => $this->service()->request($girl, $call, $this->giftFor(100)->id)));
        $this->assertSame(500, $this->coinBalance($boy));
    }

    public function test_paused_spending_refuses_a_gift(): void
    {
        [$boy, , $call] = $this->ongoing();
        $boy->forceFill(['coin_spending_paused_at' => now()])->save();

        $this->assertSame(409, $this->statusOf(fn () => $this->service()->send($boy, $call, $this->giftFor(100)->id, self::KEY)));
        $this->assertSame(0, CallGift::query()->count());
    }

    public function test_both_participants_are_told_about_a_gift(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        Event::fake([MemberPageUpdated::class]);

        $this->service()->send($boy, $call, $this->giftFor(100)->id, self::KEY);

        foreach ([$boy->id, $girl->id] as $userId) {
            Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $userId && in_array('calls', $event->resources, true));
        }
    }

    public function test_a_gift_after_the_call_ended_is_refused(): void
    {
        [$boy, , $call] = $this->ongoing();
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end", ['reason' => 'hangup'])->assertOk();

        $this->assertSame(409, $this->statusOf(fn () => $this->service()->send($boy, $call, $this->giftFor(100)->id, self::KEY)));
        $this->assertSame(0, CallGift::query()->count());
    }

    /** Simulates a concurrent retry committing the same (sender, key) between the replay check and the insert. */
    private function commitRivalGiftOnCreate(User $boy, CallSession $call, int $coins, ?int $requestId): void
    {
        $done = false;
        CallGift::creating(function (CallGift $gift) use (&$done, $boy, $call, $coins, $requestId): void {
            if ($done) {
                return;
            }
            $done = true;
            DB::table('call_gifts')->insert([
                'call_session_id' => $call->id, 'sender_user_id' => $boy->id, 'recipient_user_id' => $call->callee_id,
                'call_gift_request_id' => $requestId, 'coins' => $coins, 'gift_id' => $this->giftFor($coins)->id, 'gift_name' => 'Test gift '.$coins, 'host_paise' => 0,
                'idempotency_key' => self::KEY, 'created_at' => now(),
            ]);
        });
    }

    public function test_a_duplicate_key_violation_on_a_direct_send_returns_the_committed_gift(): void
    {
        [$boy, , $call] = $this->ongoing();
        $this->commitRivalGiftOnCreate($boy, $call, 100, null);

        $gift = $this->service()->send($boy, $call, $this->giftFor(100)->id, self::KEY);

        $this->assertSame(1, CallGift::query()->count());
        $this->assertSame($gift->id, CallGift::query()->firstOrFail()->id);
        $this->assertSame(400, $this->coinBalance($boy), 'The replay does not debit again.');
        CallGift::flushEventListeners();
    }

    public function test_a_duplicate_key_violation_on_an_accept_returns_the_committed_gift(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $request = $this->service()->request($girl, $call, $this->giftFor(100)->id);
        $this->travel(2)->seconds();
        $this->seen($call);
        $this->commitRivalGiftOnCreate($boy, $call, 100, $request->id);

        $gift = $this->service()->accept($boy, $call, $request, self::KEY);

        $this->assertSame(1, CallGift::query()->count());
        $this->assertSame($request->id, $gift->call_gift_request_id);
        $this->assertSame(400, $this->coinBalance($boy));
        CallGift::flushEventListeners();
    }

    public function test_cancelling_starts_the_cooldown_too(): void
    {
        [, $girl, $call] = $this->ongoing();
        $request = $this->service()->request($girl, $call, $this->giftFor(100)->id);
        $this->service()->cancel($girl, $call, $request);

        try {
            $this->service()->request($girl, $call, $this->giftFor(5000)->id);
            $this->fail('Expected a cooldown.');
        } catch (CallException $exception) {
            $this->assertSame(429, $exception->status);
            $this->assertSame(20, $exception->extra['retry_after_seconds']);
        }
    }

    public function test_a_request_cannot_be_accepted_in_its_first_second(): void
    {
        [$boy, $girl, $call] = $this->ongoing();
        $request = $this->service()->request($girl, $call, $this->giftFor(100)->id);

        $this->travel(500)->milliseconds();
        $this->assertSame(409, $this->statusOf(fn () => $this->service()->accept($boy, $call, $request, self::KEY)));
        $this->assertSame(CallGiftRequest::STATUS_PENDING, $request->fresh()->status);
        $this->assertSame(0, CallGift::query()->count());

        $this->travel(600)->milliseconds();
        $this->assertSame(100, $this->service()->accept($boy, $call, $request, self::KEY)->coins);
    }
}
