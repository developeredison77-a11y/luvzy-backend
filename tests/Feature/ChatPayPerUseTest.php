<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\ChatConversation;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Wallet\MemberWalletService;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Pay-per-use chat: no free messages. When a boy has no message left, sending pays one package of the host's current
 * plan from his coins (plan here: 20 messages for 10 coins; coin value INR 0.20; host share 30% = 60 paise a package).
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

    public function test_opening_a_chat_grants_nothing_and_a_boy_with_no_coins_cannot_send(): void
    {
        [$boy, $girl, $c] = $this->chat(0);

        $this->assertSame(0, DB::table('chat_message_allowance_grants')->count());
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()
            ->assertJsonPath('data.messaging.remaining', 0)->assertJsonPath('data.messaging.limit_reached', true)
            ->assertJsonPath('data.messaging.extension.coins', 10);

        $this->send($boy, $c, 'zero-coins-0000001')->assertStatus(409)
            ->assertJsonPath('message', 'You need 10 coins to send more messages to this host. Your balance is 0 coins.');
        $this->assertSame(0, DB::table('chat_messages')->count());
        $this->assertSame(0, DB::table('chat_message_allowance_grants')->count());
        $this->assertSame(0, DB::table('wallet_ledger_entries')->count());
        $this->assertSame([0, 0], $this->balances($boy, $girl));
    }

    public function test_the_first_message_pays_a_package_and_the_next_nineteen_are_free(): void
    {
        [$boy, $girl, $c] = $this->chat(100);

        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()->assertJsonPath('data.messaging.remaining', 200);

        $this->send($boy, $c, 'paid-first-0000001')->assertCreated();
        $this->assertSame([90, 60], $this->balances($boy, $girl));
        $this->assertSame(1, DB::table('wallet_ledger_entries')->where('reference_type', 'chat_message_allowance')->where('direction', 'debit')->where('units', 10)->count());
        $this->assertSame(1, DB::table('wallet_ledger_entries')->where('reference_type', 'chat_extension_earning')->where('direction', 'credit')->where('units', 60)->count());
        $grant = DB::table('chat_message_allowance_grants')->first();
        $this->assertSame('extension', $grant->grant_type);
        $this->assertSame(20, (int) $grant->messages_granted);
        $this->assertSame(10, (int) $grant->coins_charged);
        $this->assertStringStartsWith('auto-', $grant->idempotency_key);
        $this->assertNotNull($grant->wallet_ledger_entry_id);
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()->assertJsonPath('data.messaging.remaining', 199)->assertJsonPath('data.messaging.limit_reached', false);

        foreach (range(2, 20) as $i) {
            $this->send($boy, $c, 'paid-more-'.str_pad((string) $i, 7, '0', STR_PAD_LEFT))->assertCreated();
        }
        $this->assertSame([90, 60], $this->balances($boy, $girl));
        $this->assertSame(1, DB::table('wallet_ledger_entries')->where('reference_type', 'chat_message_allowance')->count());

        $this->send($boy, $c, 'paid-21st-00000001')->assertCreated();
        $this->assertSame([80, 120], $this->balances($boy, $girl));
        $this->assertSame(2, DB::table('wallet_ledger_entries')->where('reference_type', 'chat_message_allowance')->count());
        $this->assertSame(2, DB::table('chat_message_allowance_grants')->where('grant_type', 'extension')->count());
        $this->assertSame(21, DB::table('chat_messages')->count());
    }

    public function test_resending_the_same_key_charges_once(): void
    {
        [$boy, $girl, $c] = $this->chat(100);

        $first = $this->send($boy, $c, 'retry-key-0000001')->assertCreated()->json('data.id');
        $this->send($boy, $c, 'retry-key-0000001')->assertCreated()->assertJsonPath('data.id', $first);
        $this->send($boy, $c, 'retry-key-0000001')->assertCreated()->assertJsonPath('data.id', $first);

        $this->assertSame([90, 60], $this->balances($boy, $girl));
        $this->assertSame(1, DB::table('wallet_ledger_entries')->where('reference_type', 'chat_message_allowance')->count());
        $this->assertSame(1, DB::table('chat_message_allowance_grants')->count());
        $this->assertSame(1, DB::table('chat_messages')->count());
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
            'coins_charged' => 0, 'idempotency_key' => 'included-'.$c, 'created_at' => now(),
        ]);

        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()->assertJsonPath('data.messaging.remaining', 202);
        $this->send($boy, $c, 'leftover-0000000001')->assertCreated();
        $this->send($boy, $c, 'leftover-0000000002')->assertCreated();
        $this->assertSame([100, 0], $this->balances($boy, $girl));
        $this->assertSame(0, DB::table('wallet_ledger_entries')->count());

        $this->send($boy, $c, 'leftover-0000000003')->assertCreated();
        $this->assertSame([90, 60], $this->balances($boy, $girl));
        $this->assertSame(['included', 'extension'], DB::table('chat_message_allowance_grants')->orderBy('id')->pluck('grant_type')->all());
    }

    public function test_paused_spending_shows_no_messages_and_refuses_the_send_without_a_debit(): void
    {
        [$boy, $girl, $c] = $this->chat(100);
        $boy->forceFill(['coin_spending_paused_at' => now()])->save();

        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()
            ->assertJsonPath('data.messaging.remaining', 0)->assertJsonPath('data.messaging.limit_reached', true);
        $this->send($boy, $c, 'paused-0000000001')->assertUnprocessable()->assertJsonValidationErrors('coins');

        $this->assertSame([100, 0], $this->balances($boy, $girl));
        $this->assertSame(0, DB::table('chat_messages')->count());
        $this->assertSame(0, DB::table('wallet_ledger_entries')->count());
        $this->assertSame(0, DB::table('chat_message_allowance_grants')->count());
    }

    public function test_paused_buyer_can_use_an_already_purchased_allowance_and_replay_a_sent_message(): void
    {
        [$boy, $girl, $conversation] = $this->chat(100);
        DB::table('chat_message_allowance_grants')->insert([
            'conversation_id' => $conversation, 'host_user_id' => $girl->id, 'host_call_plan_id' => $this->plan->id,
            'grant_type' => 'extension', 'plan_name_snapshot' => $this->plan->name,
            'plan_snapshot' => json_encode(['id' => $this->plan->id]), 'messages_granted' => 2,
            'messages_used' => 0, 'coins_charged' => 10, 'idempotency_key' => 'paid-before-pause-'.$conversation,
            'created_at' => now(),
        ]);
        $boy->forceFill(['coin_spending_paused_at' => now()])->save();

        $first = $this->send($boy, $conversation, 'covered-00000001')->assertCreated()->json('data.id');
        $this->send($boy, $conversation, 'covered-00000001')->assertCreated()->assertJsonPath('data.id', $first);
        $this->send($boy, $conversation, 'covered-00000002')->assertCreated();
        $this->send($boy, $conversation, 'unfunded-00000003')->assertUnprocessable()->assertJsonValidationErrors('coins');

        $this->assertSame(2, (int) DB::table('chat_message_allowance_grants')->where('conversation_id', $conversation)->value('messages_used'));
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
        [$boy, , $c] = $this->chat(35);
        Sanctum::actingAs($boy);

        // 35 coins pay 3 packages of 20 messages.
        $this->getJson('/api/v1/chat/conversations')->assertOk()
            ->assertJsonPath('data.0.id', $c)->assertJsonPath('data.0.messaging.remaining', 60);
    }

    public function test_a_charging_send_refreshes_the_boys_wallet_and_the_hosts_earnings_only_when_it_charges(): void
    {
        [$boy, $girl, $c] = $this->chat(100);

        Event::fake([MemberPageUpdated::class]);
        $this->send($boy, $c, 'events-0000000001')->assertCreated();
        $events = Event::dispatched(MemberPageUpdated::class)->map(static fn (array $arguments): MemberPageUpdated => $arguments[0]);
        $this->assertTrue($events->contains(static fn (MemberPageUpdated $e): bool => $e->userId === $boy->id && $e->resources === ['wallet']));
        $this->assertTrue($events->contains(static fn (MemberPageUpdated $e): bool => $e->userId === $girl->id && $e->resources === ['earnings']));

        Event::fake([MemberPageUpdated::class]);
        $this->send($boy, $c, 'events-0000000002')->assertCreated();
        $events = Event::dispatched(MemberPageUpdated::class)->map(static fn (array $arguments): MemberPageUpdated => $arguments[0]);
        $this->assertFalse($events->contains(static fn (MemberPageUpdated $e): bool => in_array('wallet', $e->resources, true) || in_array('earnings', $e->resources, true)));
    }

    public function test_a_price_change_between_two_charges_applies_only_to_the_second(): void
    {
        [$boy, $girl, $c] = $this->chat(100);
        $this->send($boy, $c, 'price-first-000001')->assertCreated();
        $this->assertSame([90, 60], $this->balances($boy, $girl));
        DB::table('chat_message_allowance_grants')->update(['messages_used' => 20]);

        $this->plan->forceFill(['chat_message_limit' => 5, 'chat_coins_per_package' => 25])->save();
        // 90 coins at 25 per 5 messages = 3 packages.
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()->assertJsonPath('data.messaging.remaining', 15);

        $this->send($boy, $c, 'price-second-00001')->assertCreated();
        // 25 coins x 0.20 x 30% = INR 1.50 = 150 paise more.
        $this->assertSame([65, 210], $this->balances($boy, $girl));
        $grants = DB::table('chat_message_allowance_grants')->orderBy('id')->get();
        $this->assertSame([10, 25], $grants->map(fn ($g) => (int) $g->coins_charged)->all());
        $this->assertSame([20, 5], $grants->map(fn ($g) => (int) $g->messages_granted)->all());
        $this->assertSame(2, DB::table('wallet_ledger_entries')->where('reference_type', 'chat_message_allowance')->count());
    }

    public function test_a_blank_or_contact_detail_message_never_charges(): void
    {
        [$boy, $girl, $c] = $this->chat(100);

        $this->send($boy, $c, 'blank-00000000001')->assertCreated();
        Sanctum::actingAs($boy);
        $this->postJson("/api/v1/chat/conversations/{$c}/messages", ['body' => '   ', 'idempotency_key' => 'blank-00000000002'])->assertUnprocessable();
        $this->postJson("/api/v1/chat/conversations/{$c}/messages", ['body' => 'call 9876543210', 'idempotency_key' => 'blank-00000000003'])->assertUnprocessable();

        $this->assertSame([90, 60], $this->balances($boy, $girl));
        $this->assertSame(1, DB::table('chat_messages')->count());
        $this->assertSame(1, DB::table('wallet_ledger_entries')->where('reference_type', 'chat_message_allowance')->count());
    }

    public function test_a_balance_just_under_one_package_cannot_send_and_exactly_one_package_can(): void
    {
        [$boy, $girl, $c] = $this->chat(9);
        $this->send($boy, $c, 'edge-000000000001')->assertStatus(409);
        $this->assertSame([9, 0], $this->balances($boy, $girl));

        WalletAccount::query()->where('user_id', $boy->id)->where('asset_type', 'coins')->update(['balance_units' => 10]);
        $this->send($boy, $c, 'edge-000000000002')->assertCreated();
        $this->assertSame([0, 60], $this->balances($boy, $girl));
        $this->getJson("/api/v1/chat/conversations/{$c}")->assertOk()->assertJsonPath('data.messaging.remaining', 19);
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

    public function test_a_matching_or_omitted_expected_package_price_charges_at_the_current_price(): void
    {
        [$boy, $girl, $c] = $this->chat(100);

        $this->send($boy, $c, 'match-000000000001', ['expected_package_coins' => 10])->assertCreated();
        $this->assertSame([90, 60], $this->balances($boy, $girl));

        DB::table('chat_message_allowance_grants')->update(['messages_used' => 20]);
        $this->send($boy, $c, 'omitted-00000000001')->assertCreated();
        $this->assertSame([80, 120], $this->balances($boy, $girl));
        $this->assertSame(2, DB::table('chat_message_allowance_grants')->count());
    }

    public function test_a_wrong_expected_package_price_is_ignored_when_the_send_does_not_charge_or_is_a_retry(): void
    {
        [$boy, $girl, $c] = $this->chat(100);

        $first = $this->send($boy, $c, 'ignored-0000000001', ['expected_package_coins' => 10])->assertCreated()->json('data.id');
        // A prepaid message is left, so nothing is charged and the stale value is irrelevant.
        $this->send($boy, $c, 'ignored-0000000002', ['expected_package_coins' => 999])->assertCreated();
        // A retry of an already sent message returns the original.
        $this->send($boy, $c, 'ignored-0000000001', ['expected_package_coins' => 999])->assertCreated()->assertJsonPath('data.id', $first);

        $this->assertSame([90, 60], $this->balances($boy, $girl));
        $this->assertSame(2, DB::table('chat_messages')->count());
        $this->assertSame(1, DB::table('wallet_ledger_entries')->where('reference_type', 'chat_message_allowance')->count());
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
