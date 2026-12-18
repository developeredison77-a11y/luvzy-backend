<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatMessageAllowanceGrant;
use App\Models\CoinPurchase;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Wallet\EarningsHoldService;
use App\Services\Wallet\MemberWalletService;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Pay-on-completion chat: a pack is the host's plan (here: 20 messages for 10 coins; coin value INR 0.20; host share 30%
 * = 60 paise a pack). The coins are debited when the boy sends the message that COMPLETES the pack, not before. Only
 * that message needs the balance; the earlier ones of an open pack are never blocked by it.
 */
final class ChatPayPerUseTest extends TestCase
{
    use RefreshDatabase;

    private HostCallPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(HostCallPlanSeeder::class);
        $this->plan = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $this->plan->forceFill(['chat_message_limit' => 20, 'chat_coins_per_package' => 10, 'commission_percentage' => '30.00', 'is_active' => true])->save();
        DB::table('coin_revenue_setting_revisions')->insert([
            'setting_key' => 'coin.inr_per_coin', 'category' => 'coin_economy', 'setting_value' => '0.200000', 'data_type' => 'decimal',
            'effective_from' => now()->subMinute(), 'is_active' => true, 'updated_by_admin_id' => null, 'change_reason' => 'Test coin value.', 'created_at' => now(),
        ]);
    }

    public function test_opening_a_chat_grants_nothing_and_a_boy_with_no_coins_can_send_all_but_the_completing_message(): void
    {
        [$boy, $girl, $c] = $this->chat(0);

        $this->assertSame(0, DB::table('chat_message_allowance_grants')->count());
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()
            ->assertJsonPath('data.messaging.remaining', 19)->assertJsonPath('data.messaging.limit_reached', false)
            ->assertJsonPath('data.messaging.messages_until_charge', 19)->assertJsonPath('data.messaging.next_charge_coins', 10)
            ->assertJsonPath('data.messaging.can_afford_next_charge', false)->assertJsonPath('data.messaging.extension', null);

        foreach (range(1, 19) as $i) {
            $this->send($boy, $c, 'zero-coins-'.str_pad((string) $i, 7, '0', STR_PAD_LEFT))->assertCreated();
        }
        $this->assertSame([0, 0], $this->balances($boy, $girl));
        $this->assertSame(0, DB::table('wallet_ledger_entries')->count());
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()->assertJsonPath('data.messaging.remaining', 0)->assertJsonPath('data.messaging.limit_reached', true);

        $this->send($boy, $c, 'zero-coins-0000020')->assertStatus(409)
            ->assertJsonPath('message', 'You need 10 coins to send more messages to this host. Your balance is 0 coins.');
        $this->assertSame(19, DB::table('chat_messages')->count());
        $this->assertSame(19, (int) DB::table('chat_message_allowance_grants')->value('messages_used'));
        $this->assertNull(DB::table('chat_message_allowance_grants')->value('paid_at'));
        $this->assertSame(0, DB::table('wallet_ledger_entries')->count());
        $this->assertSame([0, 0], $this->balances($boy, $girl));

        // After a top-up the same message goes through and completes the pack.
        WalletAccount::query()->where('user_id', $boy->id)->where('asset_type', 'coins')->update(['balance_units' => 10]);
        $this->send($boy, $c, 'zero-coins-0000020')->assertCreated();
        $this->assertSame([0, 60], $this->balances($boy, $girl));
    }

    public function test_the_pack_is_paid_by_its_last_message_and_the_next_message_opens_a_new_unpaid_pack(): void
    {
        [$boy, $girl, $c] = $this->chat(100);

        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()->assertJsonPath('data.messaging.remaining', 200);

        $this->send($boy, $c, 'paid-first-0000001')->assertCreated();
        $this->assertSame([100, 0], $this->balances($boy, $girl));
        $grant = DB::table('chat_message_allowance_grants')->first();
        $this->assertSame('extension', $grant->grant_type);
        $this->assertSame(20, (int) $grant->messages_granted);
        $this->assertSame(10, (int) $grant->price_coins);
        $this->assertSame(0, (int) $grant->coins_charged);
        $this->assertNull($grant->paid_at);
        $this->assertNull($grant->wallet_ledger_entry_id);
        $this->assertStringStartsWith('auto-', $grant->idempotency_key);
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()->assertJsonPath('data.messaging.remaining', 199)->assertJsonPath('data.messaging.limit_reached', false)
            ->assertJsonPath('data.messaging.messages_until_charge', 18)->assertJsonPath('data.messaging.next_charge_coins', 10)->assertJsonPath('data.messaging.can_afford_next_charge', true);

        foreach (range(2, 19) as $i) {
            $this->send($boy, $c, 'paid-more-'.str_pad((string) $i, 7, '0', STR_PAD_LEFT))->assertCreated();
        }
        $this->assertSame([100, 0], $this->balances($boy, $girl));
        $this->assertSame(0, DB::table('wallet_ledger_entries')->count());

        $this->send($boy, $c, 'paid-more-0000000020')->assertCreated();
        $this->assertSame([90, 60], $this->balances($boy, $girl));
        $this->assertSame(1, DB::table('wallet_ledger_entries')->where('reference_type', 'chat_message_allowance')->where('direction', 'debit')->where('units', 10)->count());
        $this->assertSame(1, DB::table('wallet_ledger_entries')->where('reference_type', 'chat_extension_earning')->where('direction', 'credit')->where('units', 60)->count());
        $grant = DB::table('chat_message_allowance_grants')->first();
        $this->assertSame(10, (int) $grant->coins_charged);
        $this->assertNotNull($grant->paid_at);
        $this->assertNotNull($grant->wallet_ledger_entry_id);
        $this->assertSame(hash('sha256', 'chat-pack:'.$grant->id.':payment'), DB::table('wallet_ledger_entries')->where('id', $grant->wallet_ledger_entry_id)->value('idempotency_key'));

        // The 21st message opens the next pack: no debit.
        $this->send($boy, $c, 'paid-21st-00000001')->assertCreated();
        $this->assertSame([90, 60], $this->balances($boy, $girl));
        $this->assertSame(1, DB::table('wallet_ledger_entries')->where('reference_type', 'chat_message_allowance')->count());
        $this->assertSame(2, DB::table('chat_message_allowance_grants')->where('grant_type', 'extension')->count());
        $this->assertSame(21, DB::table('chat_messages')->count());
    }

    public function test_resending_the_completing_message_charges_once(): void
    {
        [$boy, $girl, $c] = $this->chat(100);
        $this->plan->forceFill(['chat_message_limit' => 2])->save();

        $this->send($boy, $c, 'retry-key-0000000')->assertCreated();
        $first = $this->send($boy, $c, 'retry-key-0000001')->assertCreated()->json('data.id');
        $this->assertSame([90, 60], $this->balances($boy, $girl));
        $this->send($boy, $c, 'retry-key-0000001')->assertCreated()->assertJsonPath('data.id', $first);
        $this->send($boy, $c, 'retry-key-0000001')->assertCreated()->assertJsonPath('data.id', $first);

        $this->assertSame([90, 60], $this->balances($boy, $girl));
        $this->assertSame(1, DB::table('wallet_ledger_entries')->where('reference_type', 'chat_message_allowance')->count());
        $this->assertSame(1, DB::table('wallet_ledger_entries')->where('reference_type', 'chat_extension_earning')->count());
        $this->assertSame(1, DB::table('chat_message_allowance_grants')->count());
        $this->assertSame(2, DB::table('chat_messages')->count());
    }

    public function test_girl_replies_are_free(): void
    {
        [$boy, $girl, $c] = $this->chat(100);

        $this->send($girl, $c, 'girl-reply-0000001')->assertCreated();
        $this->send($girl, $c, 'girl-reply-0000002')->assertCreated();

        $this->assertSame([100, 0], $this->balances($boy, $girl));
        $this->assertSame(0, DB::table('wallet_ledger_entries')->count());
        $this->assertSame(0, DB::table('chat_message_allowance_grants')->count());
    }

    public function test_a_leftover_included_grant_is_used_before_any_charge(): void
    {
        [$boy, $girl, $c] = $this->chat(100);
        DB::table('chat_message_allowance_grants')->insert([
            'conversation_id' => $c, 'host_user_id' => $girl->id, 'host_call_plan_id' => $this->plan->id, 'grant_type' => 'included',
            'plan_name_snapshot' => $this->plan->name, 'plan_snapshot' => json_encode(['id' => $this->plan->id]), 'messages_granted' => 2, 'messages_used' => 0,
            'coins_charged' => 0, 'price_coins' => 0, 'paid_at' => now(), 'idempotency_key' => 'included-'.$c, 'created_at' => now(),
        ]);

        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()->assertJsonPath('data.messaging.remaining', 202);
        $this->send($boy, $c, 'leftover-0000000001')->assertCreated();
        $this->send($boy, $c, 'leftover-0000000002')->assertCreated();
        $this->assertSame([100, 0], $this->balances($boy, $girl));
        $this->assertSame(0, DB::table('wallet_ledger_entries')->count());

        // The third message opens a pack, which is charged only when its last message is sent.
        $this->send($boy, $c, 'leftover-0000000003')->assertCreated();
        $this->assertSame([100, 0], $this->balances($boy, $girl));
        $this->assertSame(['included', 'extension'], DB::table('chat_message_allowance_grants')->orderBy('id')->pluck('grant_type')->all());
    }

    public function test_paused_spending_blocks_only_the_completing_message_of_an_open_pack_without_a_debit(): void
    {
        [$boy, $girl, $c] = $this->chat(100);
        $this->plan->forceFill(['chat_message_limit' => 3])->save();
        // The pack is opened before the pause (a dispute arrives mid-pack).
        $this->send($boy, $c, 'paused-0000000001')->assertCreated();
        $boy->forceFill(['coin_spending_paused_at' => now()])->save();

        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()
            ->assertJsonPath('data.messaging.remaining', 1)->assertJsonPath('data.messaging.can_afford_next_charge', false)
            ->assertJsonPath('data.messaging.pack_start_blocked', false);
        $this->send($boy, $c, 'paused-0000000002')->assertCreated();
        $this->send($boy, $c, 'paused-0000000003')->assertUnprocessable()->assertJsonValidationErrors('coins');

        $this->assertSame([100, 0], $this->balances($boy, $girl));
        $this->assertSame(2, DB::table('chat_messages')->count());
        $this->assertSame(0, DB::table('wallet_ledger_entries')->count());
    }

    public function test_paused_spending_blocks_starting_a_new_pack_and_the_payload_says_so(): void
    {
        [$boy, $girl, $c] = $this->chat(100);
        $boy->forceFill(['coin_spending_paused_at' => now()])->save();

        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()
            ->assertJsonPath('data.messaging.spending_paused', true)->assertJsonPath('data.messaging.pack_start_blocked', true)
            ->assertJsonPath('data.messaging.remaining', 0)->assertJsonPath('data.messaging.can_afford_next_charge', false);
        $this->send($boy, $c, 'paused-start-0000001')->assertUnprocessable()->assertJsonValidationErrors('coins');

        $this->assertSame(0, DB::table('chat_message_allowance_grants')->count());
        $this->assertSame(0, DB::table('chat_messages')->count());
        $this->assertSame([100, 0], $this->balances($boy, $girl));

        // A zero-balance member who is not paused still starts a pack (pay on completion).
        $boy->forceFill(['coin_spending_paused_at' => null])->save();
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()->assertJsonPath('data.messaging.pack_start_blocked', false);
        $this->send($boy, $c, 'unpaused-start-000001')->assertCreated();
    }

    public function test_paused_buyer_can_use_an_already_purchased_allowance_and_replay_a_sent_message(): void
    {
        [$boy, $girl, $conversation] = $this->chat(100);
        DB::table('chat_message_allowance_grants')->insert([
            'conversation_id' => $conversation, 'host_user_id' => $girl->id, 'host_call_plan_id' => $this->plan->id,
            'grant_type' => 'extension', 'plan_name_snapshot' => $this->plan->name,
            'plan_snapshot' => json_encode(['id' => $this->plan->id]), 'messages_granted' => 2,
            'messages_used' => 0, 'coins_charged' => 10, 'price_coins' => 10, 'paid_at' => now(), 'idempotency_key' => 'paid-before-pause-'.$conversation,
            'created_at' => now(),
        ]);
        $boy->forceFill(['coin_spending_paused_at' => now()])->save();
        // Prepaid messages are still usable while paused, so the next message does not start a pack.
        $this->getJson("/api/v1/chat/conversations/{$conversation}")->assertOk()
            ->assertJsonPath('data.messaging.spending_paused', true)->assertJsonPath('data.messaging.pack_start_blocked', false)->assertJsonPath('data.messaging.remaining', 21);

        $first = $this->send($boy, $conversation, 'covered-00000001')->assertCreated()->json('data.id');
        $this->send($boy, $conversation, 'covered-00000001')->assertCreated()->assertJsonPath('data.id', $first);
        $this->send($boy, $conversation, 'covered-00000002')->assertCreated();
        // Prepaid messages are used up: a paused member cannot open a new pack.
        $this->send($boy, $conversation, 'unfunded-00000003')->assertUnprocessable()->assertJsonValidationErrors('coins');

        $this->assertSame(2, (int) DB::table('chat_message_allowance_grants')->where('conversation_id', $conversation)->orderBy('id')->value('messages_used'));
        $this->assertSame(2, DB::table('chat_messages')->where('conversation_id', $conversation)->count());
        $this->assertSame([100, 0], $this->balances($boy, $girl));
        $this->assertSame(0, DB::table('wallet_ledger_entries')->count());
    }

    public function test_an_inactive_plan_shows_no_messages_and_refuses_the_send(): void
    {
        [$boy, $girl, $c] = $this->chat(100);
        $this->plan->forceFill(['is_active' => false])->save();

        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()
            ->assertJsonPath('data.messaging.remaining', 0)->assertJsonPath('data.messaging.extension', null);
        $this->send($boy, $c, 'inactive-0000000001')->assertUnprocessable()->assertJsonValidationErrors('host_call_plan');

        $this->assertSame([100, 0], $this->balances($boy, $girl));
        $this->assertSame(0, DB::table('chat_messages')->count());
        $this->assertSame(0, DB::table('wallet_ledger_entries')->count());
    }

    public function test_the_conversation_list_shows_what_the_boy_can_afford(): void
    {
        [$boy, $girl, $c] = $this->chat(35);
        $this->girlSays($girl, $boy, $c);
        Sanctum::actingAs($boy);

        // 35 coins pay 3 packages of 20 messages.
        $this->getJson('/api/v1/chat/conversations')->assertOk()
            ->assertJsonPath('data.0.id', $c)->assertJsonPath('data.0.messaging.remaining', 60);
    }

    public function test_only_the_completing_send_refreshes_the_boys_wallet_and_the_hosts_earnings(): void
    {
        [$boy, $girl, $c] = $this->chat(100);
        $this->plan->forceFill(['chat_message_limit' => 2])->save();

        Event::fake([MemberPageUpdated::class]);
        $this->send($boy, $c, 'events-0000000001')->assertCreated();
        $events = Event::dispatched(MemberPageUpdated::class)->map(static fn (array $arguments): MemberPageUpdated => $arguments[0]);
        $this->assertFalse($events->contains(static fn (MemberPageUpdated $e): bool => in_array('wallet', $e->resources, true) || in_array('earnings', $e->resources, true)));

        Event::fake([MemberPageUpdated::class]);
        $this->send($boy, $c, 'events-0000000002')->assertCreated();
        $events = Event::dispatched(MemberPageUpdated::class)->map(static fn (array $arguments): MemberPageUpdated => $arguments[0]);
        $this->assertTrue($events->contains(static fn (MemberPageUpdated $e): bool => $e->userId === $boy->id && $e->resources === ['wallet']));
        $this->assertTrue($events->contains(static fn (MemberPageUpdated $e): bool => $e->userId === $girl->id && $e->resources === ['earnings']));
    }

    public function test_a_price_change_between_two_packs_applies_only_to_the_second_and_never_to_an_open_pack(): void
    {
        [$boy, $girl, $c] = $this->chat(100);
        $this->plan->forceFill(['chat_message_limit' => 2])->save();
        $this->send($boy, $c, 'price-first-000001')->assertCreated();

        // Mid-pack plan change: the open pack keeps its snapshot (2 messages for 10 coins).
        $this->plan->forceFill(['chat_message_limit' => 5, 'chat_coins_per_package' => 25])->save();
        $this->send($boy, $c, 'price-first-000002')->assertCreated();
        $this->assertSame([90, 60], $this->balances($boy, $girl));

        // New pack at 25 coins for 5 messages: 90 coins cover 3 packs = 15 messages, minus the completing message of the first... all 15 sendable.
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()->assertJsonPath('data.messaging.remaining', 15);

        foreach (range(1, 5) as $i) {
            $this->send($boy, $c, 'price-second-0000'.$i)->assertCreated();
        }
        // 25 coins x 0.20 x 30% = INR 1.50 = 150 paise more.
        $this->assertSame([65, 210], $this->balances($boy, $girl));
        $grants = DB::table('chat_message_allowance_grants')->orderBy('id')->get();
        $this->assertSame([10, 25], $grants->map(fn ($g) => (int) $g->coins_charged)->all());
        $this->assertSame([2, 5], $grants->map(fn ($g) => (int) $g->messages_granted)->all());
        $this->assertSame(2, DB::table('wallet_ledger_entries')->where('reference_type', 'chat_message_allowance')->count());
    }

    public function test_a_coin_value_change_between_pack_open_and_completion_keeps_the_host_share_at_the_open_time_value(): void
    {
        [$boy, $girl, $c] = $this->chat(100);
        $this->plan->forceFill(['chat_message_limit' => 2])->save();
        $this->send($boy, $c, 'coinvalue-00000001')->assertCreated();
        $grant = DB::table('chat_message_allowance_grants')->first();
        $this->assertSame(200000, json_decode((string) $grant->plan_snapshot, true)['coin_value_micro_inr']);

        // The admin raises the coin value from INR 0.20 to 0.50 while the pack is open.
        $this->setCoinValue('0.500000');
        $this->send($boy, $c, 'coinvalue-00000002')->assertCreated();

        // 10 coins x INR 0.20 x 30% = 60 paise (at 0.50 it would be 150).
        $this->assertSame([90, 60], $this->balances($boy, $girl));
    }

    public function test_a_grant_without_a_coin_value_snapshot_uses_the_current_value(): void
    {
        [$boy, $girl, $c] = $this->chat(100);
        $this->plan->forceFill(['chat_message_limit' => 2])->save();
        $this->send($boy, $c, 'legacyvalue-0000001')->assertCreated();
        $grant = DB::table('chat_message_allowance_grants')->first();
        $snapshot = json_decode((string) $grant->plan_snapshot, true);
        unset($snapshot['coin_value_micro_inr']);
        DB::table('chat_message_allowance_grants')->where('id', $grant->id)->update(['plan_snapshot' => json_encode($snapshot)]);

        $this->setCoinValue('0.500000');
        $this->send($boy, $c, 'legacyvalue-0000002')->assertCreated();

        // Older grants keep the previous behaviour: 10 coins x INR 0.50 x 30% = 150 paise.
        $this->assertSame([90, 150], $this->balances($boy, $girl));
    }

    private function setCoinValue(string $inrPerCoin): void
    {
        DB::table('coin_revenue_setting_revisions')->insert([
            'setting_key' => 'coin.inr_per_coin', 'category' => 'coin_economy', 'setting_value' => $inrPerCoin, 'data_type' => 'decimal',
            'effective_from' => now()->subSecond(), 'is_active' => true, 'updated_by_admin_id' => null, 'change_reason' => 'Test coin value change.', 'created_at' => now(),
        ]);
    }

    public function test_a_chargeback_hold_covers_a_pack_opened_before_the_purchase_and_completed_after_it(): void
    {
        [$boy, $girl, $c] = $this->chat(100);
        $this->plan->forceFill(['chat_message_limit' => 2])->save();
        $this->send($boy, $c, 'hold-000000000001')->assertCreated();

        $this->travel(2)->hours();
        $purchase = CoinPurchase::query()->forceCreate([
            'user_id' => $boy->id, 'package_name' => 'Starter', 'package_code' => 'STARTER', 'coin_amount' => 100, 'bonus_coins' => 0,
            'total_coins' => 100, 'amount_minor' => 2000, 'currency' => 'INR', 'idempotency_key' => 'purchase-key-hold-1',
            'provider' => 'razorpay', 'status' => CoinPurchase::PAID, 'provider_order_id' => 'order_H1',
            'provider_payment_id' => 'pay_H1', 'paid_at' => now()->subHour(),
        ]);
        // The pack is open (nothing charged yet) when the purchase was paid: no host is exposed.
        $this->assertSame([], app(EarningsHoldService::class)->hostsPaidBy($purchase));

        $this->send($boy, $c, 'hold-000000000002')->assertCreated();
        $this->assertSame([90, 60], $this->balances($boy, $girl));
        // The completing message spent coins after the purchase, so the host is covered although the pack opened earlier.
        $this->assertSame([$girl->id], app(EarningsHoldService::class)->hostsPaidBy($purchase));
    }

    public function test_a_grant_the_previous_release_already_charged_is_never_debited_again(): void
    {
        [$boy, $girl, $c] = $this->chat(100);
        // Written by the old code during deploy: coins taken, ledger entry set, but the new columns left at their defaults.
        $entry = DB::table('wallet_ledger_entries')->insertGetId([
            'wallet_account_id' => WalletAccount::query()->where('user_id', $boy->id)->where('asset_type', 'coins')->value('id'),
            'direction' => 'debit', 'units' => 10, 'balance_after' => 90, 'idempotency_key' => 'old-code-entry-'.$c,
            'reference_type' => 'chat_message_allowance', 'reference_id' => '1', 'reason' => 'Purchased additional chat messages.',
            'created_at' => now(),
        ]);
        DB::table('chat_message_allowance_grants')->insert([
            'conversation_id' => $c, 'host_user_id' => $girl->id, 'host_call_plan_id' => $this->plan->id, 'wallet_ledger_entry_id' => $entry,
            'grant_type' => 'extension', 'plan_name_snapshot' => $this->plan->name, 'plan_snapshot' => json_encode(['id' => $this->plan->id]),
            'messages_granted' => 2, 'messages_used' => 1, 'coins_charged' => 10, 'price_coins' => 0, 'paid_at' => null,
            'idempotency_key' => 'auto-old-code-'.$c, 'created_at' => now(),
        ]);
        WalletAccount::query()->where('user_id', $boy->id)->where('asset_type', 'coins')->update(['balance_units' => 90]);

        $this->send($boy, $c, 'oldcode-00000000001')->assertCreated();

        $grant = DB::table('chat_message_allowance_grants')->first();
        $this->assertSame(2, (int) $grant->messages_used);
        $this->assertNotNull($grant->paid_at);
        $this->assertSame(10, (int) $grant->coins_charged);
        $this->assertSame($entry, (int) $grant->wallet_ledger_entry_id);
        $this->assertSame(1, DB::table('chat_message_allowance_grants')->count());
        $this->assertSame([90, 0], $this->balances($boy, $girl));
        $this->assertSame(1, DB::table('wallet_ledger_entries')->where('reference_type', 'chat_message_allowance')->count());
    }

    public function test_a_free_price_snapshot_completes_without_a_ledger_entry(): void
    {
        [$boy, $girl, $c] = $this->chat(0);
        $this->plan->forceFill(['chat_message_limit' => 2, 'chat_coins_per_package' => 0])->save();

        $this->send($boy, $c, 'free-0000000000001')->assertCreated();
        $this->send($boy, $c, 'free-0000000000002')->assertCreated();

        $this->assertNotNull(DB::table('chat_message_allowance_grants')->value('paid_at'));
        $this->assertSame(0, DB::table('wallet_ledger_entries')->count());
        $this->assertSame([0, 0], $this->balances($boy, $girl));
    }

    public function test_the_payload_exposes_a_spending_pause(): void
    {
        [$boy, $girl, $c] = $this->chat(100);
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()->assertJsonPath('data.messaging.spending_paused', false);

        $boy->forceFill(['coin_spending_paused_at' => now()])->save();
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()
            ->assertJsonPath('data.messaging.spending_paused', true)->assertJsonPath('data.messaging.can_afford_next_charge', false);

        Sanctum::actingAs($girl);
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()->assertJsonPath('data.messaging.spending_paused', null);
    }

    public function test_the_admin_extension_purchase_count_ignores_open_packs(): void
    {
        [$boy, , $c] = $this->chat(100);
        $this->send($boy, $c, 'admin-000000000001')->assertCreated();

        $this->assertSame(0, ChatMessageAllowanceGrant::query()->where('grant_type', 'extension')->whereNotNull('paid_at')->count());
        $this->assertSame(1, ChatMessageAllowanceGrant::query()->where('grant_type', 'extension')->count());
    }

    public function test_a_blank_or_contact_detail_message_never_counts(): void
    {
        [$boy, $girl, $c] = $this->chat(100);

        $this->send($boy, $c, 'blank-00000000001')->assertCreated();
        Sanctum::actingAs($boy);
        $this->postJson("/api/v1/chat/conversations/{$c}/messages", ['body' => '   ', 'idempotency_key' => 'blank-00000000002'])->assertUnprocessable();
        $this->postJson("/api/v1/chat/conversations/{$c}/messages", ['body' => 'call 9876543210', 'idempotency_key' => 'blank-00000000003'])->assertUnprocessable();

        $this->assertSame([100, 0], $this->balances($boy, $girl));
        $this->assertSame(1, DB::table('chat_messages')->count());
        $this->assertSame(1, (int) DB::table('chat_message_allowance_grants')->value('messages_used'));
        $this->assertSame(0, DB::table('wallet_ledger_entries')->count());
    }

    public function test_balance_below_the_price_blocks_only_the_completing_message_and_exactly_the_price_pays_it(): void
    {
        [$boy, $girl, $c] = $this->chat(9);
        $this->plan->forceFill(['chat_message_limit' => 3])->save();
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()->assertJsonPath('data.messaging.remaining', 2);
        $this->send($boy, $c, 'edge-000000000001')->assertCreated();
        $this->send($boy, $c, 'edge-000000000002')->assertCreated();
        $this->assertSame([9, 0], $this->balances($boy, $girl));
        $this->send($boy, $c, 'edge-000000000003')->assertStatus(409);
        $this->assertSame([9, 0], $this->balances($boy, $girl));
        $this->assertSame(2, DB::table('chat_messages')->count());

        WalletAccount::query()->where('user_id', $boy->id)->where('asset_type', 'coins')->update(['balance_units' => 10]);
        $this->send($boy, $c, 'edge-000000000003')->assertCreated();
        $this->assertSame([0, 60], $this->balances($boy, $girl));
        // Balance 0: a fresh pack of 3 allows 2 messages.
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()->assertJsonPath('data.messaging.remaining', 2);
    }

    public function test_balance_spent_elsewhere_mid_pack_blocks_the_completing_message(): void
    {
        [$boy, $girl, $c] = $this->chat(150);
        $this->plan->forceFill(['chat_message_limit' => 10, 'chat_coins_per_package' => 150])->save();
        $this->send($boy, $c, 'spent-000000000000')->assertCreated();
        WalletAccount::query()->where('user_id', $boy->id)->where('asset_type', 'coins')->update(['balance_units' => 100]);

        // Balance 100 < 150: messages 2-9 still go through, the 10th is blocked.
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()
            ->assertJsonPath('data.messaging.remaining', 8)->assertJsonPath('data.messaging.messages_until_charge', 8)
            ->assertJsonPath('data.messaging.next_charge_coins', 150)->assertJsonPath('data.messaging.can_afford_next_charge', false);
        foreach (range(2, 9) as $i) {
            $this->send($boy, $c, 'spent-00000000000'.$i)->assertCreated();
        }
        $this->send($boy, $c, 'spent-000000000010')->assertStatus(409);
        $this->assertSame(9, DB::table('chat_messages')->count());
        $this->assertSame([100, 0], $this->balances($boy, $girl));
        $this->assertSame(0, DB::table('wallet_ledger_entries')->count());
    }

    public function test_remaining_formula_for_a_new_pack_an_open_pack_and_a_prepaid_grant(): void
    {
        [$boy, $girl, $c] = $this->chat(100);
        $this->plan->forceFill(['chat_message_limit' => 10, 'chat_coins_per_package' => 30])->save();
        $remaining = fn (): int => (int) $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()->json('data.messaging.remaining');
        $setBalance = fn (int $coins) => WalletAccount::query()->where('user_id', $boy->id)->where('asset_type', 'coins')->update(['balance_units' => $coins]);

        // No open pack: 100 coins cover floor(100 / 30) = 3 packs of 10.
        $this->assertSame(30, $remaining());
        // Below the price: all but the completing message.
        $setBalance(29);
        $this->assertSame(9, $remaining());
        $setBalance(30);
        $this->assertSame(10, $remaining());
        $setBalance(100);

        $this->send($boy, $c, 'formula-00000000001')->assertCreated();
        // Open pack with 9 left at 30; 100 - 30 = 70 -> 2 more packs.
        $this->assertSame(9 + 20, $remaining());
        $setBalance(29);
        $this->assertSame(8, $remaining());

        // A prepaid grant counts fully and needs no balance.
        DB::table('chat_message_allowance_grants')->insert([
            'conversation_id' => $c, 'host_user_id' => $girl->id, 'host_call_plan_id' => $this->plan->id, 'grant_type' => 'extension',
            'plan_name_snapshot' => $this->plan->name, 'plan_snapshot' => json_encode(['id' => $this->plan->id]), 'messages_granted' => 4, 'messages_used' => 1,
            'coins_charged' => 30, 'price_coins' => 30, 'paid_at' => now(), 'idempotency_key' => 'legacy-'.$c, 'created_at' => now(),
        ]);
        $this->assertSame(3 + 8, $remaining());
        $setBalance(0);
        $this->assertSame(3 + 8, $remaining());
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()->assertJsonPath('data.messaging.messages_until_charge', 3 + 8)->assertJsonPath('data.messaging.next_charge_coins', 30);

        // On an inactive plan the open pack still counts (all but its completing message).
        $this->plan->forceFill(['is_active' => false])->save();
        $this->assertSame(3 + 8, $remaining());
    }

    public function test_prepaid_messages_are_used_before_the_open_pack_and_cost_nothing(): void
    {
        [$boy, $girl, $c] = $this->chat(0);
        $this->plan->forceFill(['chat_message_limit' => 2])->save();
        $this->send($boy, $c, 'order-000000000001')->assertCreated();
        DB::table('chat_message_allowance_grants')->insert([
            'conversation_id' => $c, 'host_user_id' => $girl->id, 'host_call_plan_id' => $this->plan->id, 'grant_type' => 'extension',
            'plan_name_snapshot' => $this->plan->name, 'plan_snapshot' => json_encode(['id' => $this->plan->id]), 'messages_granted' => 1, 'messages_used' => 0,
            'coins_charged' => 10, 'price_coins' => 10, 'paid_at' => now(), 'idempotency_key' => 'prepaid-'.$c, 'created_at' => now(),
        ]);

        $this->send($boy, $c, 'order-000000000002')->assertCreated();
        $this->assertSame(1, (int) DB::table('chat_message_allowance_grants')->where('idempotency_key', 'prepaid-'.$c)->value('messages_used'));
        $this->assertSame(1, (int) DB::table('chat_message_allowance_grants')->where('idempotency_key', '<>', 'prepaid-'.$c)->value('messages_used'));
        $this->send($boy, $c, 'order-000000000003')->assertStatus(409);
    }

    public function test_a_stale_expected_package_price_refuses_the_charging_send_before_any_debit(): void
    {
        [$boy, $girl, $c] = $this->chat(100);

        $this->send($boy, $c, 'stale-000000000001', ['expected_package_coins' => 7])->assertStatus(409)
            ->assertJsonPath('message', __('errors.chat.package_price_changed', ['coins' => 10]));

        $this->assertSame([100, 0], $this->balances($boy, $girl));
        $this->assertSame(0, DB::table('chat_messages')->count());
        $this->assertSame(0, DB::table('chat_message_allowance_grants')->count());
        $this->assertSame(0, DB::table('wallet_ledger_entries')->count());
    }

    public function test_a_matching_or_omitted_expected_package_price_opens_the_pack_at_the_current_price(): void
    {
        [$boy, $girl, $c] = $this->chat(100);

        $this->send($boy, $c, 'match-000000000001', ['expected_package_coins' => 10])->assertCreated();
        $this->assertSame([100, 0], $this->balances($boy, $girl));

        DB::table('chat_message_allowance_grants')->update(['messages_used' => 19]);
        $this->send($boy, $c, 'omitted-00000000001')->assertCreated();
        $this->assertSame([90, 60], $this->balances($boy, $girl));

        $this->send($boy, $c, 'omitted-00000000002')->assertCreated();
        $this->assertSame([90, 60], $this->balances($boy, $girl));
        $this->assertSame(2, DB::table('chat_message_allowance_grants')->count());
    }

    public function test_a_wrong_expected_package_price_is_ignored_when_the_send_does_not_open_a_pack_or_is_a_retry(): void
    {
        [$boy, $girl, $c] = $this->chat(100);

        $first = $this->send($boy, $c, 'ignored-0000000001', ['expected_package_coins' => 10])->assertCreated()->json('data.id');
        // The pack is open, so this message does not fix a price and the stale value is irrelevant.
        $this->send($boy, $c, 'ignored-0000000002', ['expected_package_coins' => 999])->assertCreated();
        // A retry of an already sent message returns the original.
        $this->send($boy, $c, 'ignored-0000000001', ['expected_package_coins' => 999])->assertCreated()->assertJsonPath('data.id', $first);

        $this->assertSame([100, 0], $this->balances($boy, $girl));
        $this->assertSame(2, DB::table('chat_messages')->count());
        $this->assertSame(0, DB::table('wallet_ledger_entries')->where('reference_type', 'chat_message_allowance')->count());
    }

    public function test_expected_package_price_must_be_a_positive_integer(): void
    {
        [$boy, , $c] = $this->chat(100);

        $this->send($boy, $c, 'invalid-0000000001', ['expected_package_coins' => 0])->assertUnprocessable()->assertJsonValidationErrors('expected_package_coins');
        $this->send($boy, $c, 'invalid-0000000002', ['expected_package_coins' => 'ten'])->assertUnprocessable()->assertJsonValidationErrors('expected_package_coins');
        $this->assertSame(0, DB::table('chat_messages')->count());
    }

    public function test_the_payload_shows_the_package_price_to_a_boy_and_null_when_the_plan_is_inactive(): void
    {
        [$boy, $girl, $c] = $this->chat(100);
        $this->girlSays($girl, $boy, $c);

        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()
            ->assertJsonPath('data.messaging.package', ['messages' => 20, 'coins' => 10]);
        $this->getJson('/api/v1/chat/conversations')->assertOk()
            ->assertJsonPath('data.0.messaging.package', ['messages' => 20, 'coins' => 10]);

        Sanctum::actingAs($girl);
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()->assertJsonPath('data.messaging.package', null);

        Sanctum::actingAs($boy);
        $this->plan->forceFill(['is_active' => false])->save();
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()->assertJsonPath('data.messaging.package', null);
    }

    public function test_manual_purchase_rejects_the_reserved_auto_key_prefix(): void
    {
        [$boy, $girl, $c] = $this->chat(100);

        $this->postJson("/api/v1/chat/conversations/{$c}/extensions", ['idempotency_key' => 'auto-0000000000000001'])
            ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');

        $this->assertSame([100, 0], $this->balances($boy, $girl));
        $this->assertSame(0, DB::table('chat_message_allowance_grants')->count());
    }

    /** @return array{0: User, 1: User, 2: int} */
    private function chat(int $boyCoins): array
    {
        $boy = $this->member('boy', 'Arjun');
        $girl = $this->member('girl', 'Meera', ['host_call_plan_id' => $this->plan->id, 'is_paid_host' => true]);
        app(MemberWalletService::class)->coinWallet($boy)->forceFill(['balance_units' => $boyCoins])->save();
        Sanctum::actingAs($boy);
        $c = (int) $this->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])->assertOk()->json('data.id');
        $this->assertNotNull(ChatConversation::query()->find($c));

        return [$boy, $girl, $c];
    }

    /** A free message from the host, so the chat is listed (chats without a message are not). */
    private function girlSays(User $girl, User $boy, int $c): void
    {
        ChatMessage::query()->create(['conversation_id' => $c, 'sender_id' => $girl->id, 'recipient_id' => $boy->id, 'body' => 'Hi', 'idempotency_key' => 'girl-says-'.$c.'-0001']);
    }

    /** @param array<string, mixed> $extra */
    private function send(User $from, int $c, string $key, array $extra = [])
    {
        Sanctum::actingAs($from);

        return $this->postJson("/api/v1/chat/conversations/{$c}/messages", ['body' => 'Hello there', 'idempotency_key' => $key] + $extra);
    }

    /** @return array{0: int, 1: int} boy's coins, girl's earnings in paise */
    private function balances(User $boy, User $girl): array
    {
        return [
            (int) WalletAccount::query()->where('user_id', $boy->id)->where('asset_type', 'coins')->value('balance_units'),
            (int) (WalletAccount::query()->where('user_id', $girl->id)->where('asset_type', 'earnings')->value('balance_units') ?? 0),
        ];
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
