<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallGift;
use App\Models\CallGiftRequest;
use App\Models\CallSession;
use App\Models\Gift;
use App\Models\User;
use App\Services\Calls\GiftCallLimitService;
use App\Services\Wallet\RevenueShareCalculator;
use Tests\Feature\Concerns\FinancialMySqlHarness;
use Tests\Feature\Concerns\FinancialMySqlLedger;
use Tests\TestCase;

/**
 * In-call gift races on a real MySQL database (separate PHP processes). Run only against an explicitly provisioned,
 * migrated, synthetic local MySQL database (see FinancialMySqlHarness). Seeded video rate 40 coins/min, reserve 100 coins.
 */
final class FinancialMySqlGiftRaceTest extends TestCase
{
    use FinancialMySqlHarness;
    use FinancialMySqlLedger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinancialMySqlHarness();
    }

    // ---- 1. two sends, different keys, balance for exactly one ----------------------------------------------------------

    public function test_two_gift_sends_with_different_keys_and_balance_for_one_debit_once(): void
    {
        [$boy, $girl, $call] = $this->callOf(200); // 40 coins go to minute 1: 160 left, 100 reserved, so 60 is sendable
        $gift = $this->gift(50);
        $this->assertSame(160, $this->balanceOf($boy));
        $earningsBefore = $this->balanceOf($girl, 'earnings');

        $results = $this->race([
            ['gift-send', ['call_id' => $call->id, 'sender_id' => $boy->id, 'gift_id' => $gift->id, 'key' => $this->key()]],
            ['gift-send', ['call_id' => $call->id, 'sender_id' => $boy->id, 'gift_id' => $gift->id, 'key' => $this->key()]],
        ]);

        [$sent, $refused] = $this->splitOutcomes($results);
        $this->assertMatchesRegularExpression('/\Aok:\d+\z/', $sent, json_encode($results));
        $this->assertSame('call-exception:422:gift_not_enough_coins', $refused, json_encode($results));
        $hostPaise = $this->hostPaise(50);
        $this->assertSame(1, CallGift::query()->where('call_session_id', $call->id)->count());
        $row = CallGift::query()->where('call_session_id', $call->id)->sole();
        $this->assertSame('ok:'.$row->id, $sent);
        $this->assertSame(50, (int) $row->coins);
        $this->assertSame($hostPaise, (int) $row->host_paise);
        $this->assertNotNull($row->debit_ledger_entry_id);
        $this->assertNotNull($row->earning_ledger_entry_id);
        $callId = (string) $call->id;
        $this->assertSame(1, $this->ledgerCount($boy, ['reference_type' => 'call_gift', 'reference_id' => $callId]));
        $this->assertSame(50, $this->ledgerSum($boy, ['reference_type' => 'call_gift', 'reference_id' => $callId]));
        $this->assertSame(1, $this->ledgerCount($girl, ['reference_type' => 'call_gift_earning', 'reference_id' => $callId], 'earnings'));
        $this->assertSame($hostPaise, $this->ledgerSum($girl, ['reference_type' => 'call_gift_earning', 'reference_id' => $callId], 'earnings'));
        $this->assertSame(110, $this->balanceOf($boy));
        $this->assertGreaterThanOrEqual(100, $this->balanceOf($boy), 'The 100-coin reserve must survive.');
        $this->assertSame($earningsBefore + $hostPaise, $this->balanceOf($girl, 'earnings'));
        $fresh = $call->fresh();
        $this->assertSame(50, (int) $fresh->gift_coins);
        $this->assertSame($hostPaise, (int) $fresh->gift_host_earnings_paise);
        $this->assertSame(1, (int) $fresh->billed_minutes);
        $this->assertConserved($boy, 200);
    }

    // ---- 2. a gift racing a call minute on a nearly empty wallet ---------------------------------------------------------

    /** Minute 2 is due. Balance after minute 1 is 125: the gift (10) fits alone, but not after minute 2 is charged (85 left, 100 reserved). */
    public function test_gift_racing_a_due_call_minute_is_refused_after_the_minute_is_charged(): void
    {
        [$boy, $girl, $call] = $this->callOf(40 + 125, 70);
        $gift = $this->gift(10);
        $this->assertSame(125, $this->balanceOf($boy));

        $results = $this->race([
            ['gift-send', ['call_id' => $call->id, 'sender_id' => $boy->id, 'gift_id' => $gift->id, 'key' => $this->key()]],
            ['call-settle', ['call_id' => $call->id]],
        ]);

        $this->assertSame(['call-exception:422:gift_not_enough_coins', 'ok:ongoing:2'], $results);
        $this->assertSame(0, CallGift::query()->where('call_session_id', $call->id)->count());
        $callId = (string) $call->id;
        $this->assertSame(0, $this->ledgerCount($boy, ['reference_type' => 'call_gift']));
        $this->assertSame(2, $this->ledgerCount($boy, ['reference_type' => 'call_minute', 'reference_id' => $callId]));
        $this->assertSame(1, $this->ledgerCount($boy, ['idempotency_key' => "call:{$call->id}:minute:2"]));
        $this->assertSame(85, $this->balanceOf($boy));
        $fresh = $call->fresh();
        $this->assertSame(2, (int) $fresh->billed_minutes);
        $this->assertSame(80, (int) $fresh->coins_charged);
        $this->assertSame(0, (int) $fresh->gift_coins);
        $this->assertSame($this->expectedHostPaise() * 2, $this->balanceOf($girl, 'earnings'));
        $this->assertConserved($boy, 40 + 125);
    }

    /** The caller cannot fund minute 2: the call ends for insufficient balance and the gift is refused, never charged. */
    public function test_gift_racing_an_unfundable_call_minute_ends_the_call_and_charges_nothing(): void
    {
        [$boy, $girl, $call] = $this->callOf(40 + 30, 70);
        $gift = $this->gift(10);
        $this->assertSame(30, $this->balanceOf($boy));

        $results = $this->race([
            ['gift-send', ['call_id' => $call->id, 'sender_id' => $boy->id, 'gift_id' => $gift->id, 'key' => $this->key()]],
            ['call-settle', ['call_id' => $call->id]],
        ]);

        $this->assertSame(['call-exception:409:none', 'ok:ended:1'], $results);
        $fresh = $call->fresh();
        $this->assertSame(CallSession::STATUS_ENDED, $fresh->status);
        $this->assertSame('insufficient_balance', $fresh->end_reason);
        $this->assertSame(1, (int) $fresh->billed_minutes);
        $this->assertSame(0, CallGift::query()->where('call_session_id', $call->id)->count());
        $this->assertSame(0, $this->ledgerCount($boy, ['reference_type' => 'call_gift']));
        $this->assertSame(1, $this->ledgerCount($boy, ['reference_type' => 'call_minute', 'reference_id' => (string) $call->id]));
        $this->assertSame(30, $this->balanceOf($boy));
        $this->assertSame($this->expectedHostPaise(), $this->balanceOf($girl, 'earnings'));
        $this->assertConserved($boy, 40 + 30);
    }

    /** Plenty of coins: both succeed, and the ledger is exactly minute 1, minute 2 and the gift. */
    public function test_gift_racing_a_due_call_minute_with_enough_coins_charges_both_once(): void
    {
        [$boy, $girl, $call] = $this->callOf(40 + 300, 70);
        $gift = $this->gift(10);

        $results = $this->race([
            ['gift-send', ['call_id' => $call->id, 'sender_id' => $boy->id, 'gift_id' => $gift->id, 'key' => $this->key()]],
            ['call-settle', ['call_id' => $call->id]],
        ]);

        $this->assertMatchesRegularExpression('/\Aok:\d+\z/', $results[0], json_encode($results));
        $this->assertSame('ok:ongoing:2', $results[1]);
        $callId = (string) $call->id;
        $this->assertSame(2, $this->ledgerCount($boy, ['reference_type' => 'call_minute', 'reference_id' => $callId]));
        $this->assertSame(1, $this->ledgerCount($boy, ['idempotency_key' => "call:{$call->id}:minute:2"]));
        $this->assertSame(1, $this->ledgerCount($boy, ['reference_type' => 'call_gift', 'reference_id' => $callId]));
        $this->assertSame(10, $this->ledgerSum($boy, ['reference_type' => 'call_gift']));
        $this->assertSame(300 - 40 - 10, $this->balanceOf($boy));
        $fresh = $call->fresh();
        $this->assertSame(2, (int) $fresh->billed_minutes);
        $this->assertSame(80, (int) $fresh->coins_charged);
        $this->assertSame(10, (int) $fresh->gift_coins);
        $this->assertSame($this->expectedHostPaise() * 2 + $this->hostPaise(10), $this->balanceOf($girl, 'earnings'));
        $this->assertConserved($boy, 40 + 300);
    }

    // ---- 3. accept racing the host's cancel (and a lazily expired request) --------------------------------------------------

    public function test_gift_request_accept_racing_the_hosts_cancel_has_exactly_one_outcome(): void
    {
        [$boy, $girl, $call] = $this->callOf(200);
        $gift = $this->gift(50);
        $request = $this->giftRequest($call, $girl, $gift, expiresInSeconds: 60);

        $results = $this->race([
            ['gift-accept', ['call_id' => $call->id, 'caller_id' => $boy->id, 'request_id' => $request->id, 'key' => $this->key()]],
            ['gift-cancel', ['call_id' => $call->id, 'host_id' => $girl->id, 'request_id' => $request->id]],
        ]);

        $okCount = count(array_filter($results, static fn (string $r): bool => str_starts_with($r, 'ok:')));
        $this->assertSame(1, $okCount, 'Exactly one of accept and cancel wins: '.json_encode($results));
        $fresh = $request->fresh();
        $callId = (string) $call->id;
        if (str_starts_with($results[0], 'ok:')) {
            // Accepted first: the cancel found a closed request.
            $this->assertSame('call-exception:409:none', $results[1]);
            $this->assertSame(CallGiftRequest::STATUS_ACCEPTED, $fresh->status);
            $row = CallGift::query()->where('call_session_id', $call->id)->sole();
            $this->assertSame((int) $row->id, (int) $fresh->call_gift_id);
            $this->assertSame((int) $request->id, (int) $row->call_gift_request_id);
            $this->assertSame(1, $this->ledgerCount($boy, ['reference_type' => 'call_gift', 'reference_id' => $callId]));
            $this->assertSame(50, $this->ledgerSum($boy, ['reference_type' => 'call_gift']));
            $this->assertSame(110, $this->balanceOf($boy));
            $this->assertSame(1, $this->ledgerCount($girl, ['reference_type' => 'call_gift_earning', 'reference_id' => $callId], 'earnings'));
        } else {
            // Cancelled first: the accept found a closed request, so nothing was charged.
            $this->assertSame('ok:cancelled', $results[1]);
            $this->assertSame('call-exception:409:none', $results[0]);
            $this->assertSame(CallGiftRequest::STATUS_CANCELLED, $fresh->status);
            $this->assertNull($fresh->call_gift_id);
            $this->assertSame(0, CallGift::query()->where('call_session_id', $call->id)->count());
            $this->assertSame(0, $this->ledgerCount($boy, ['reference_type' => 'call_gift']));
            $this->assertSame(160, $this->balanceOf($boy));
            $this->assertSame(0, $this->ledgerCount($girl, ['reference_type' => 'call_gift_earning'], 'earnings'));
        }
        $this->assertConserved($boy, 200);
    }

    /** The request ran out before either action: both lazily expire it under the call lock, and neither charges. */
    public function test_gift_request_accept_racing_cancel_on_an_expired_request_expires_it_once_and_charges_nothing(): void
    {
        [$boy, $girl, $call] = $this->callOf(200);
        $gift = $this->gift(50);
        $request = $this->giftRequest($call, $girl, $gift, expiresInSeconds: -2);

        $results = $this->race([
            ['gift-accept', ['call_id' => $call->id, 'caller_id' => $boy->id, 'request_id' => $request->id, 'key' => $this->key()]],
            ['gift-cancel', ['call_id' => $call->id, 'host_id' => $girl->id, 'request_id' => $request->id]],
        ]);

        $this->assertSame(['call-exception:409:none', 'call-exception:409:none'], $results);
        $fresh = $request->fresh();
        $this->assertSame(CallGiftRequest::STATUS_EXPIRED, $fresh->status);
        $this->assertNull($fresh->call_gift_id);
        $this->assertSame(0, CallGift::query()->where('call_session_id', $call->id)->count());
        $this->assertSame(0, $this->ledgerCount($boy, ['reference_type' => 'call_gift']));
        $this->assertSame(160, $this->balanceOf($boy));
        $this->assertConserved($boy, 200);
    }

    // ---- 5. per-call gift count -------------------------------------------------------------------------------------------

    public function test_two_gifts_racing_at_49_of_50_send_only_one(): void
    {
        $price = 10;
        $opening = 40 + 2 * $price + 100 + 50;
        [$boy, $girl, $call] = $this->callOf($opening);
        $gift = $this->gift($price);
        $max = app(GiftCallLimitService::class)->perCallLimit();
        // Rows only (1 coin each, no ledger): the count is what the limit reads.
        for ($i = 1; $i < $max; $i++) {
            CallGift::query()->create([
                'call_session_id' => $call->id, 'sender_user_id' => $boy->id, 'recipient_user_id' => $girl->id,
                'coins' => 1, 'gift_name' => 'Seed', 'host_paise' => 0, 'idempotency_key' => sprintf('seed-race-%08d', $i),
            ]);
        }
        CallSession::query()->whereKey($call->id)->update(['gift_count' => $max - 1]);

        $results = $this->race([
            ['gift-send', ['call_id' => $call->id, 'sender_id' => $boy->id, 'gift_id' => $gift->id, 'key' => $this->key()]],
            ['gift-send', ['call_id' => $call->id, 'sender_id' => $boy->id, 'gift_id' => $gift->id, 'key' => $this->key()]],
        ]);

        [$sent, $refused] = $this->splitOutcomes($results);
        $this->assertMatchesRegularExpression('/\Aok:\d+\z/', $sent, json_encode($results));
        $this->assertSame('call-exception:422:gift_call_limit_reached:call_cap', $refused, json_encode($results));
        $this->assertSame($max, CallGift::query()->where('call_session_id', $call->id)->count());
        $this->assertSame(1, $this->ledgerCount($boy, ['reference_type' => 'call_gift']));
        $this->assertSame($price, $this->ledgerSum($boy, ['reference_type' => 'call_gift']));
        $this->assertSame($opening - 40 - $price, $this->balanceOf($boy));
        $this->assertSame($max, (int) $call->fresh()->gift_count);
    }

    /** The per-call count lives on the locked call row (no locking count over call_gifts), so gifts on adjacent calls cannot deadlock. */
    public function test_gifts_racing_on_two_different_calls_both_succeed_without_a_deadlock(): void
    {
        $price = 10;
        $opening = 40 + $price + 100 + 50;
        [$boyA, , $callA] = $this->callOf($opening);
        [$boyB, , $callB] = $this->callOf($opening);
        $gift = $this->gift($price);

        $results = $this->race([
            ['gift-send', ['call_id' => $callA->id, 'sender_id' => $boyA->id, 'gift_id' => $gift->id, 'key' => $this->key()]],
            ['gift-send', ['call_id' => $callB->id, 'sender_id' => $boyB->id, 'gift_id' => $gift->id, 'key' => $this->key()]],
        ]);

        $this->assertCount(2, $results);
        foreach ($results as $result) {
            $this->assertMatchesRegularExpression('/\Aok:\d+\z/', $result, json_encode($results));
        }
        foreach ([$callA, $callB] as $call) {
            $this->assertSame(1, CallGift::query()->where('call_session_id', $call->id)->count());
            $this->assertSame(1, (int) $call->fresh()->gift_count);
            $this->assertSame($price, (int) $call->fresh()->gift_coins);
        }
    }

    // ---- helpers ------------------------------------------------------------------------------------------------------------

    /** @return array{0: User, 1: User, 2: CallSession} a boy funded with $coins whose video call has minute 1 charged */
    private function callOf(int $coins, int $answeredAgoSec = 5): array
    {
        $plan = $this->plan(videoRate: 40, commission: '30.00');
        $boy = $this->boy($coins);
        $girl = $this->girl($plan->id);
        $call = $this->ongoingCall($boy, $girl, answeredAgoSec: $answeredAgoSec, chargedMinutes: 1);
        $this->assertSame($coins - 40, $this->balanceOf($boy));

        return [$boy, $girl, $call];
    }

    private function gift(int $price): Gift
    {
        return Gift::query()->create(['code' => 'fin-'.bin2hex(random_bytes(6)), 'name' => 'Race gift', 'coin_price' => $price, 'is_active' => true, 'display_order' => 999]);
    }

    private function giftRequest(CallSession $call, User $host, Gift $gift, int $expiresInSeconds): CallGiftRequest
    {
        // Old enough to pass the one-second "request must be on screen" guard.
        return CallGiftRequest::query()->forceCreate([
            'call_session_id' => $call->id, 'requested_by_user_id' => $host->id, 'status' => CallGiftRequest::STATUS_PENDING,
            'expires_at' => now()->toImmutable()->addSeconds($expiresInSeconds), 'created_at' => now()->toImmutable()->subSeconds(10),
        ] + $gift->snapshot());
    }

    private function hostPaise(int $coins): int
    {
        return app(RevenueShareCalculator::class)->split($coins, '30.00', 200000)->hostPaise;
    }

    /**
     * @param  list<string>  $results  two worker tokens of which exactly one is a sent gift
     * @return array{0: string, 1: string} [the ok:<id> token, the other token]
     */
    private function splitOutcomes(array $results): array
    {
        $this->assertCount(2, $results);
        $sent = array_values(array_filter($results, static fn (string $r): bool => str_starts_with($r, 'ok:')));
        $other = array_values(array_filter($results, static fn (string $r): bool => ! str_starts_with($r, 'ok:')));
        $this->assertCount(1, $sent, 'Exactly one send wins: '.json_encode($results));
        $this->assertCount(1, $other, 'Exactly one send is refused: '.json_encode($results));

        return [$sent[0], $other[0]];
    }

    private function key(): string
    {
        return 'fin-gift-'.bin2hex(random_bytes(8));
    }
}
