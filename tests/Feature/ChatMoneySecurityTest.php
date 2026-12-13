<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\HostCallPlan;
use App\Models\User;
use App\Models\UserInteraction;
use App\Models\WalletAccount;
use App\Services\Wallet\MemberWalletService;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Adversarial checks that chat coin deduction and host earnings are decided by the server only.
 * Setup: friendly plan = 2 messages per pack, a pack costs 10 coins, host share 30%, coin value INR 0.20
 * => one pack debits 10 coins from the boy and credits 60 paise to the girl.
 */
final class ChatMoneySecurityTest extends TestCase
{
    use RefreshDatabase;

    private HostCallPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HostCallPlanSeeder::class);
        $this->plan = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $this->plan->forceFill(['chat_message_limit' => 2, 'chat_coins_per_package' => 10, 'commission_percentage' => '30.00', 'is_active' => true])->save();
        $this->coinValue('0.200000');
    }

    // ---- 1. Tampered payloads ------------------------------------------------------------------------------------

    public function test_pack_purchase_rejects_client_supplied_price_fields_and_charges_nothing(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        [$boy, $girl, $c] = $this->chat(50);
        $this->exhaust($boy, $c);

        foreach ([['coins' => 0], ['coins' => 1], ['coins' => -10], ['price' => 0], ['messages' => 9999]] as $i => $tamper) {
            $this->buy($boy, $c, 'tamper-prohibited-'.$i.'-0000', $tamper)->assertUnprocessable();
        }
        $this->assertSame([50, 0], $this->balances($boy, $girl));
        $this->assertSame(0, $this->rows('chat_message_allowance_grants', ['grant_type' => 'extension']));
        $this->assertSame(0, DB::table('wallet_ledger_entries')->count());
    }

    public function test_pack_purchase_ignores_unknown_tampered_fields_and_uses_server_plan_and_host(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        [$boy, $girl, $c] = $this->chat(50);
        $otherGirl = $this->member('girl', 'Other', ['host_call_plan_id' => $this->plan->id, 'is_paid_host' => true]);
        $cheap = HostCallPlan::query()->where('id', '<>', $this->plan->id)->first();
        $cheap?->forceFill(['chat_coins_per_package' => 1, 'chat_message_limit' => 500])->save();
        $this->exhaust($boy, $c);

        $this->buy($boy, $c, 'tamper-ignored-0000000', [
            'plan_id' => $cheap?->id ?? 999, 'host_call_plan_id' => $cheap?->id ?? 999, 'host_user_id' => $otherGirl->id,
            'girl_user_id' => $otherGirl->id, 'wallet_account_id' => 1, 'commission_percentage' => 0,
        ])->assertOk()->assertJsonPath('data.messaging.remaining', 2 + 8); // the pack + 40 coins at 10 coins per 2 messages

        $this->assertSame([40, 60], $this->balances($boy, $girl));
        $this->assertSame([0, 0], [$this->earnings($otherGirl), $this->rows('chat_message_allowance_grants', ['host_user_id' => $otherGirl->id])]);
        $grant = DB::table('chat_message_allowance_grants')->where('grant_type', 'extension')->first();
        $this->assertSame($girl->id, (int) $grant->host_user_id);
        $this->assertSame($this->plan->id, (int) $grant->host_call_plan_id);
        $this->assertSame(2, (int) $grant->messages_granted);
        $this->assertSame(10, (int) $grant->coins_charged);
    }

    public function test_send_ignores_client_supplied_sender_and_recipient(): void
    {
        [$boy, $girl, $c] = $this->chat(50);
        $other = $this->member('girl', 'Other');
        $other2 = $this->member('boy', 'Other2');
        Sanctum::actingAs($boy);

        $this->postJson("/api/v1/chat/conversations/{$c}/messages", [
            'body' => 'Hello there', 'idempotency_key' => 'send-tamper-00000001', 'sender_id' => $other2->id, 'recipient_id' => $other->id,
        ])->assertCreated()->assertJsonPath('data.sender_id', $boy->id);

        $row = DB::table('chat_messages')->first();
        $this->assertSame([$boy->id, $girl->id], [(int) $row->sender_id, (int) $row->recipient_id]);
        $this->assertSame(1, (int) DB::table('chat_message_allowance_grants')->value('messages_used'));
    }

    // ---- 2. IDOR -------------------------------------------------------------------------------------------------

    public function test_outsiders_cannot_read_send_buy_or_mark_read_and_no_money_moves(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        [$boy, $girl, $c] = $this->chat(50);
        $this->exhaust($boy, $c);
        $otherBoy = $this->member('boy', 'Otherboy');
        $this->fund($otherBoy, 50);
        $otherGirl = $this->member('girl', 'Othergirl', ['host_call_plan_id' => $this->plan->id, 'is_paid_host' => true]);
        $before = [$this->balances($boy, $girl), $this->rows('wallet_ledger_entries'), $this->rows('chat_message_allowance_grants'), $this->rows('chat_messages')];

        foreach ([$otherBoy, $otherGirl] as $n => $intruder) {
            Sanctum::actingAs($intruder);
            $this->getJson("/api/v1/chat/conversations/{$c}")->assertForbidden();
            $this->getJson("/api/v1/chat/conversations/{$c}/messages")->assertForbidden();
            $this->postJson("/api/v1/chat/conversations/{$c}/messages", ['body' => 'Hi', 'idempotency_key' => "intruder-send-00000{$n}"])->assertForbidden();
            $this->postJson("/api/v1/chat/conversations/{$c}/extensions", ['idempotency_key' => "intruder-buy-000000{$n}"])->assertForbidden();
            $this->patchJson("/api/v1/chat/conversations/{$c}/read")->assertForbidden();
        }

        $this->assertSame($before, [$this->balances($boy, $girl), $this->rows('wallet_ledger_entries'), $this->rows('chat_message_allowance_grants'), $this->rows('chat_messages')]);
        $this->assertSame(50, $this->coins($otherBoy));
        $this->assertSame(0, $this->earnings($otherGirl));
    }

    public function test_an_outsider_cannot_mark_someone_elses_messages_read(): void
    {
        [$boy, $girl, $c] = $this->chat(50);
        $this->send($boy, $c, 'read-me-0000000001')->assertCreated();
        $otherGirl = $this->member('girl', 'Othergirl', ['host_call_plan_id' => $this->plan->id, 'is_paid_host' => true]);
        Sanctum::actingAs($otherGirl);
        $this->patchJson("/api/v1/chat/conversations/{$c}/read", ['through_id' => 1])->assertForbidden();
        $this->assertNull(DB::table('chat_messages')->value('read_at'));
    }

    // ---- 3. Who may buy ------------------------------------------------------------------------------------------

    public function test_a_girl_cannot_buy_a_pack_and_nothing_is_charged_or_credited(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        [$boy, $girl, $c] = $this->chat(50);
        $this->fund($girl, 50); // even if she somehow had coins
        $this->exhaust($boy, $c);

        $this->buy($girl, $c, 'girl-buy-000000000001')->assertForbidden();
        $this->assertSame([50, 0], $this->balances($boy, $girl));
        $this->assertSame(50, $this->coins($girl));
        $this->assertSame(0, $this->rows('chat_message_allowance_grants', ['grant_type' => 'extension']));
        $this->assertSame(0, $this->rows('wallet_ledger_entries'));
    }

    public function test_a_boy_cannot_buy_while_messages_remain(): void
    {
        [$boy, $girl, $c] = $this->chat(50);
        $this->buy($boy, $c, 'first-buy-0000000001')->assertOk();
        $this->assertSame([40, 60], $this->balances($boy, $girl));
        $before = $this->rows('wallet_ledger_entries');
        $this->buy($boy, $c, 'early-buy-0000000001')->assertUnprocessable()->assertJsonValidationErrors('messages');
        $this->assertSame([40, 60], $this->balances($boy, $girl));
        $this->assertSame($before, $this->rows('wallet_ledger_entries'));
    }

    // ---- 4. Idempotency ------------------------------------------------------------------------------------------

    public function test_replaying_a_purchase_key_many_times_charges_once(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        [$boy, $girl, $c] = $this->chat(50);
        $this->exhaust($boy, $c);
        for ($i = 0; $i < 5; $i++) {
            $this->buy($boy, $c, 'replay-key-000000001')->assertOk()->assertJsonPath('data.messaging.remaining', 2 + 8);
        }
        $this->assertSame([40, 60], $this->balances($boy, $girl));
        $this->assertSame(1, $this->rows('chat_message_allowance_grants', ['grant_type' => 'extension']));
        $this->assertSame(2, $this->rows('wallet_ledger_entries')); // one debit, one credit
    }

    public function test_same_purchase_key_used_by_another_boy_or_conversation_charges_correctly_and_never_reuses_the_first_grant(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        [$boyA, $girl, $cA] = $this->chat(50);
        $boyB = $this->member('boy', 'Boyb');
        $this->fund($boyB, 50);
        $girl2 = $this->member('girl', 'Girl2', ['host_call_plan_id' => $this->plan->id, 'is_paid_host' => true]);
        $cB = $this->open($boyB, $girl);       // other boy, same girl
        $cC = $this->open($boyA, $girl2);      // same boy, other girl
        foreach ([[$boyA, $cA], [$boyB, $cB], [$boyA, $cC]] as [$b, $cid]) {
            $this->exhaust($b, $cid);
        }

        $key = 'shared-key-0000000001';
        $this->buy($boyA, $cA, $key)->assertOk();
        $this->buy($boyB, $cB, $key)->assertOk()->assertJsonPath('data.messaging.remaining', 2 + 8);
        $this->buy($boyA, $cC, $key)->assertOk()->assertJsonPath('data.messaging.remaining', 2 + 6);

        $this->assertSame(30, $this->coins($boyA));
        $this->assertSame(40, $this->coins($boyB));
        $this->assertSame(120, $this->earnings($girl));
        $this->assertSame(60, $this->earnings($girl2));
        $this->assertSame(3, $this->rows('chat_message_allowance_grants', ['grant_type' => 'extension']));
        foreach ([$cA, $cB, $cC] as $cid) {
            $this->assertSame(1, $this->rows('chat_message_allowance_grants', ['grant_type' => 'extension', 'conversation_id' => $cid]));
        }
    }

    public function test_a_boy_cannot_replay_a_key_against_a_conversation_he_is_not_in_to_steal_its_grant(): void
    {
        [$boyA, $girl, $cA] = $this->chat(50);
        $boyB = $this->member('boy', 'Boyb');
        $this->fund($boyB, 50);
        $this->exhaust($boyA, $cA);
        $this->buy($boyA, $cA, 'steal-key-0000000001')->assertOk();

        $this->buy($boyB, $cA, 'steal-key-0000000001')->assertForbidden();
        $this->assertSame(50, $this->coins($boyB));
        $this->assertSame(40, $this->coins($boyA));
        $this->assertSame(60, $this->earnings($girl));
    }

    public function test_same_message_key_with_different_text_conflicts_and_uses_no_extra_allowance(): void
    {
        [$boy, , $c] = $this->chat(50);
        $this->send($boy, $c, 'msg-key-0000000001', 'First text')->assertCreated();
        $this->send($boy, $c, 'msg-key-0000000001', 'Different text')->assertStatus(409);
        $this->send($boy, $c, 'msg-key-0000000001', 'First text')->assertCreated(); // true retry: same message, no charge
        $this->assertSame(1, (int) DB::table('chat_message_allowance_grants')->value('messages_used'));
        $this->assertSame(1, $this->rows('chat_messages'));
    }

    // ---- 5. Balance never negative -------------------------------------------------------------------------------

    public function test_exact_balance_purchase_leaves_zero_and_next_purchase_is_refused(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        [$boy, $girl, $c] = $this->chat(10);
        $this->exhaust($boy, $c);
        $this->buy($boy, $c, 'exact-buy-000000001')->assertOk();
        $this->assertSame([0, 60], $this->balances($boy, $girl));
        $this->send($boy, $c, 'exact-m1-0000000001')->assertCreated();
        $this->send($boy, $c, 'exact-m2-0000000001')->assertCreated();

        $this->buy($boy, $c, 'exact-buy-000000002')->assertUnprocessable()->assertJsonValidationErrors('coins');
        $this->assertSame([0, 60], $this->balances($boy, $girl));
        $this->assertSame(1, $this->rows('chat_message_allowance_grants', ['grant_type' => 'extension']));
        $this->assertSame(2, $this->rows('wallet_ledger_entries'));
    }

    public function test_insufficient_balance_refused_with_no_grant_ledger_or_earning(): void
    {
        [$boy, $girl, $c] = $this->chat(9);
        $this->exhaust($boy, $c);
        $this->buy($boy, $c, 'poor-buy-0000000001')->assertUnprocessable()->assertJsonValidationErrors('coins');
        $this->assertSame([9, 0], $this->balances($boy, $girl));
        $this->assertSame(0, $this->rows('chat_message_allowance_grants', ['grant_type' => 'extension']));
        $this->assertSame(0, $this->rows('wallet_ledger_entries'));
        $this->assertSame(0, (int) DB::table('wallet_accounts')->where('balance_units', '<', 0)->count());
    }

    // ---- 6. Ledger integrity -------------------------------------------------------------------------------------

    public function test_ledger_reconciles_after_a_long_mixed_sequence(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->coinValue('0.350000'); // newest revision wins
        [$boy, $girl, $c] = $this->chat(100);
        $boy2 = $this->member('boy', 'Boy2');
        $this->fund($boy2, 35);
        $girl2 = $this->member('girl', 'Girl2', ['host_call_plan_id' => $this->plan->id, 'is_paid_host' => true]);
        $c2 = $this->open($boy2, $girl2);
        $startingCoins = [$boy->id => 100, $boy2->id => 35];

        for ($round = 0; $round < 4; $round++) {
            $this->exhaust($boy, $c, 'r'.$round);
            $this->buy($boy, $c, 'mix-a-'.$round.'-00000000')->assertOk();
            $this->buy($boy, $c, 'mix-a-'.$round.'-00000000')->assertOk();              // replay
            $this->buy($boy, $c, 'mix-a-early-'.$round.'-0000')->assertUnprocessable(); // still has messages
            $this->send($girl, $c, 'girl-'.$round.'-00000000001')->assertCreated();
        }
        $this->exhaust($boy2, $c2, 'x');
        $this->buy($boy2, $c2, 'mix-b-00000000000001')->assertOk();
        $this->exhaust($boy2, $c2, 'y');
        $this->buy($boy2, $c2, 'mix-b-00000000000002')->assertOk();
        $this->assertSame(15, $this->coins($boy2));
        $this->assertSame(60, $this->coins($boy));

        // Reconcile every wallet.
        foreach (WalletAccount::all() as $wallet) {
            $credits = (int) DB::table('wallet_ledger_entries')->where('wallet_account_id', $wallet->id)->where('direction', 'credit')->sum('units');
            $debits = (int) DB::table('wallet_ledger_entries')->where('wallet_account_id', $wallet->id)->where('direction', 'debit')->sum('units');
            $this->assertGreaterThanOrEqual(0, (int) $wallet->balance_units);
            $opening = $wallet->asset_type === 'coins' ? ($startingCoins[$wallet->user_id] ?? 0) : 0;
            $this->assertSame((int) $wallet->balance_units, $opening + $credits - $debits, "wallet {$wallet->id} does not reconcile");
        }

        // Every earning has a matching debit (same reference id) and equals round(coins x value x 30%).
        $micro = 350000;
        $earnings = DB::table('wallet_ledger_entries')->where('reference_type', 'chat_extension_earning')->get();
        $debits = DB::table('wallet_ledger_entries')->where('reference_type', 'chat_message_allowance')->get()->keyBy('reference_id');
        $this->assertGreaterThan(0, $earnings->count());
        $this->assertCount($earnings->count(), $debits);
        foreach ($earnings as $e) {
            $debit = $debits->get($e->reference_id);
            $this->assertNotNull($debit, "earning {$e->id} has no matching debit");
            $gross = intdiv($debit->units * $micro + 5_000, 10_000);
            $host = intdiv($debit->units * $micro * 3_000 + 50_000_000, 100_000_000);
            $this->assertSame($host, (int) $e->units);
            $this->assertSame($gross - $host, $gross - (int) $e->units); // company share implicit
            $this->assertSame($e->reference_id, (string) DB::table('chat_message_allowance_grants')->where('id', $e->reference_id)->value('id'));
            $this->assertSame((int) $debit->units, (int) DB::table('chat_message_allowance_grants')->where('id', $e->reference_id)->value('coins_charged'));
        }
        // 10 coins x 0.35 x 30% = 1.05 INR = 105 paise.
        $this->assertSame(105, (int) $earnings->first()->units);
        $this->assertSame(4 * 105, $this->earnings($girl));
        $this->assertSame(2 * 105, $this->earnings($girl2));
    }

    // ---- 7. Plan change mid-conversation ------------------------------------------------------------------------

    public function test_plan_switch_applies_new_price_and_commission_to_the_next_pack_only(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        [$boy, $girl, $c] = $this->chat(100);
        $this->exhaust($boy, $c);
        $this->buy($boy, $c, 'plan-old-00000000001')->assertOk();
        $this->assertSame([90, 60], $this->balances($boy, $girl));

        $this->plan->forceFill(['chat_message_limit' => 3, 'chat_coins_per_package' => 25, 'commission_percentage' => '40.00'])->save();
        // Grants already made keep their snapshot: still 2 messages from the old pack.
        $this->assertSame(2, (int) DB::table('chat_message_allowance_grants')->where('grant_type', 'extension')->value('messages_granted'));
        $this->exhaust($boy, $c, 'p');
        $this->buy($boy, $c, 'plan-new-00000000001')->assertOk()->assertJsonPath('data.messaging.remaining', 3 + 6); // the pack + 65 coins at 25 coins per 3 messages

        // 25 coins x 0.20 x 40% = INR 2.00 = 200 paise.
        $this->assertSame([65, 260], $this->balances($boy, $girl));
        $grants = DB::table('chat_message_allowance_grants')->where('grant_type', 'extension')->orderBy('id')->get();
        $this->assertSame([2, 3], [(int) $grants[0]->messages_granted, (int) $grants[1]->messages_granted]);
        $this->assertSame([10, 25], [(int) $grants[0]->coins_charged, (int) $grants[1]->coins_charged]);
    }

    // ---- 8. Ineligible pairs -------------------------------------------------------------------------------------

    public function test_blocked_pair_cannot_buy_or_send_and_no_money_moves(): void
    {
        [$boy, $girl, $c] = $this->chat(50);
        $this->exhaust($boy, $c);
        UserInteraction::query()->create(['user_id' => $girl->id, 'target_user_id' => $boy->id, 'type' => 'block']);
        $this->assertNoMoneyMoves($boy, $girl, $c, 50);
    }

    public function test_a_boy_block_on_the_girl_also_stops_money(): void
    {
        [$boy, $girl, $c] = $this->chat(50);
        $this->exhaust($boy, $c);
        UserInteraction::query()->create(['user_id' => $boy->id, 'target_user_id' => $girl->id, 'type' => 'block']);
        $this->assertNoMoneyMoves($boy, $girl, $c, 50);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function unavailableGirl(): array
    {
        return ['suspended' => [['status' => 'suspended']], 'unverified' => [['is_verified' => false]], 'chat disabled' => [['chat_enabled' => false]]];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('unavailableGirl')]
    public function test_suspended_unverified_or_chat_disabled_girl_stops_money(array $change): void
    {
        [$boy, $girl, $c] = $this->chat(50);
        $this->exhaust($boy, $c);
        $girl->forceFill($change)->save();
        $this->assertNoMoneyMoves($boy, $girl, $c, 50);
    }

    public function test_suspended_boy_cannot_buy_or_send(): void
    {
        [$boy, $girl, $c] = $this->chat(50);
        $this->exhaust($boy, $c);
        $boy->forceFill(['status' => 'suspended'])->save();
        $this->assertNoMoneyMoves($boy, $girl, $c, 50, 401);
    }

    public function test_an_inactive_host_plan_refuses_the_pack(): void
    {
        [$boy, $girl, $c] = $this->chat(50);
        $this->exhaust($boy, $c);
        $this->plan->forceFill(['is_active' => false])->save();
        $this->buy($boy, $c, 'inactive-plan-0000001')->assertUnprocessable();
        $this->assertSame([50, 0], $this->balances($boy, $girl));
        $this->assertSame(0, $this->rows('wallet_ledger_entries'));
    }

    // ---- 9. Unauthenticated --------------------------------------------------------------------------------------

    public function test_every_chat_money_endpoint_requires_authentication(): void
    {
        [, , $c] = $this->chat(50);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/chat/conversations', ['participant_id' => 1])->assertUnauthorized();
        $this->postJson("/api/v1/chat/conversations/{$c}/messages", ['body' => 'Hi', 'idempotency_key' => 'anon-send-0000000001'])->assertUnauthorized();
        $this->postJson("/api/v1/chat/conversations/{$c}/extensions", ['idempotency_key' => 'anon-buy-00000000001'])->assertUnauthorized();
        $this->patchJson("/api/v1/chat/conversations/{$c}/read")->assertUnauthorized();
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertUnauthorized();
        $this->getJson("/api/v1/chat/conversations/{$c}/messages")->assertUnauthorized();
        $this->assertSame(0, $this->rows('wallet_ledger_entries'));
    }

    // ---- 10. Allowance accounting --------------------------------------------------------------------------------

    public function test_messages_used_never_exceeds_granted_and_guard_rejections_consume_nothing(): void
    {
        [$boy, , $c] = $this->chat(10); // exactly one 2-message package
        $this->send($boy, $c, 'allow-0000000000001', 'Call me on 9876543210')->assertUnprocessable();
        $this->send($boy, $c, 'allow-0000000000002', 'mail me a@b.com')->assertUnprocessable();
        $this->assertSame(0, $this->rows('chat_message_allowance_grants'));
        $this->assertSame(10, $this->coins($boy));
        $this->send($boy, $c, 'allow-0000000000003', 'Hello')->assertCreated();
        $this->send($boy, $c, 'allow-0000000000004', 'Hello again')->assertCreated();
        // The paid pack is used up: the next message opens a new, unpaid pack; its completing message needs coins he no longer has.
        $this->send($boy, $c, 'allow-0000000000005', 'Next pack')->assertCreated();
        foreach (range(6, 9) as $i) {
            $this->send($boy, $c, 'allow-000000000000'.$i, 'Still here')->assertStatus(409);
        }
        $this->assertSame(2, $this->rows('chat_message_allowance_grants'));
        $this->assertSame([2, 1], DB::table('chat_message_allowance_grants')->orderBy('id')->pluck('messages_used')->map(fn ($v): int => (int) $v)->all());
        $this->assertSame(0, (int) DB::table('chat_message_allowance_grants')->whereColumn('messages_used', '>', 'messages_granted')->count());
        $this->assertSame(3, $this->rows('chat_messages'));
        $this->assertSame(0, $this->coins($boy)); // charged for one pack only; the completing message of the next is refused for lack of coins
    }

    public function test_the_extensions_route_is_throttled_to_six_a_minute(): void
    {
        [$boy, , $c] = $this->chat(50);
        Sanctum::actingAs($boy);
        $statuses = [];
        for ($i = 0; $i < 8; $i++) {
            $statuses[] = $this->postJson("/api/v1/chat/conversations/{$c}/extensions", ['idempotency_key' => 'throttle-key-0000'.$i])->status();
        }
        $this->assertContains(429, $statuses);
        // Unnamed throttles share one per-user bucket, so the conversation-open call in setup may already count: at most 6 get through.
        $this->assertLessThanOrEqual(6, count(array_filter($statuses, fn (int $s): bool => $s !== 429)));
    }

    // ---- helpers -------------------------------------------------------------------------------------------------

    /** @param int $expected 403 for chat-level refusals, 401 when the suspended member's token is revoked by the active-member middleware */
    private function assertNoMoneyMoves(User $boy, User $girl, int $c, int $startCoins, int $expected = 403): void
    {
        $this->buy($boy, $c, 'blocked-buy-'.uniqid())->assertStatus($expected);
        $this->send($boy, $c, 'blocked-msg-'.uniqid())->assertStatus($expected);
        $this->assertSame($startCoins, $this->coins($boy));
        $this->assertSame(0, $this->earnings($girl));
        $this->assertSame(0, $this->rows('wallet_ledger_entries'));
        $this->assertSame(0, $this->rows('chat_message_allowance_grants', ['grant_type' => 'extension']));
    }

    /** @return array{0: User, 1: User, 2: int} */
    private function chat(int $boyCoins): array
    {
        $boy = $this->member('boy', 'Arjun');
        $girl = $this->member('girl', 'Meera', ['host_call_plan_id' => $this->plan->id, 'is_paid_host' => true]);
        $this->fund($boy, $boyCoins);

        return [$boy, $girl, $this->open($boy, $girl)];
    }

    private function open(User $boy, User $girl): int
    {
        Sanctum::actingAs($boy);

        return (int) $this->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])->assertOk()->json('data.id');
    }

    private function fund(User $user, int $coins): void
    {
        app(MemberWalletService::class)->coinWallet($user)->forceFill(['balance_units' => $coins])->save();
    }

    /** Use up every remaining message the boy has in this conversation. */
    private function exhaust(User $boy, int $c, string $tag = 'ex'): void
    {
        $remaining = (int) DB::table('chat_message_allowance_grants')->where('conversation_id', $c)->selectRaw('COALESCE(SUM(messages_granted - messages_used),0) as r')->value('r');
        for ($i = 0; $i < $remaining; $i++) {
            $this->send($boy, $c, $tag.'-'.$c.'-'.$i.'-'.uniqid())->assertCreated();
        }
    }

    private function send(User $from, int $c, string $key, string $body = 'Hello there')
    {
        Sanctum::actingAs($from);
        // keys must be 16..64 chars of [A-Za-z0-9_-]
        $key = str_pad($key, 16, '0');

        return $this->postJson("/api/v1/chat/conversations/{$c}/messages", ['body' => $body, 'idempotency_key' => $key]);
    }

    /** @param array<string, mixed> $extra */
    private function buy(User $who, int $c, string $key, array $extra = [])
    {
        Sanctum::actingAs($who);

        return $this->postJson("/api/v1/chat/conversations/{$c}/extensions", ['idempotency_key' => str_pad($key, 16, '0')] + $extra);
    }

    /** @return array{0:int,1:int} */
    private function balances(User $boy, User $girl): array
    {
        return [$this->coins($boy), $this->earnings($girl)];
    }

    private function coins(User $u): int
    {
        return (int) WalletAccount::query()->where('user_id', $u->id)->where('asset_type', 'coins')->value('balance_units');
    }

    private function earnings(User $u): int
    {
        return (int) (WalletAccount::query()->where('user_id', $u->id)->where('asset_type', 'earnings')->value('balance_units') ?? 0);
    }

    /** @param array<string, mixed> $where */
    private function rows(string $table, array $where = []): int
    {
        return DB::table($table)->where($where)->count();
    }

    private function coinValue(string $inrPerCoin): void
    {
        DB::table('coin_revenue_setting_revisions')->insert([
            'setting_key' => 'coin.inr_per_coin', 'category' => 'coin_economy', 'setting_value' => $inrPerCoin, 'data_type' => 'decimal',
            'effective_from' => now()->subMinute(), 'is_active' => true, 'updated_by_admin_id' => null, 'change_reason' => 'Test coin value.', 'created_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $extra */
    private function member(string $type, string $name, array $extra = []): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['name' => $name]);
        $user->forceFill(['status' => 'active', 'is_verified' => true, 'presence_status' => 'online', 'chat_enabled' => true, ...$extra])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);

        return $user->refresh();
    }
}
