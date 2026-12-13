<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Models\UserInteraction;
use App\Models\WalletAccount;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ChatMessagingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(HostCallPlanSeeder::class);
    }

    public function test_messages_persist_and_idempotent_retry_consumes_only_one_boy_message(): void
    {
        $boy = $this->member('boy');
        $girl = $this->host(12, 25);
        $conversation = $this->open($boy, $girl);
        $this->wallet($boy, 100);

        $this->actingAs($boy)->postJson("/api/v1/chat/conversations/{$conversation}/messages", [
            'body' => '   ', 'idempotency_key' => 'failed-message-00001',
        ])->assertUnprocessable();
        $sent = $this->actingAs($boy)->postJson("/api/v1/chat/conversations/{$conversation}/messages", [
            'body' => 'Hello there', 'idempotency_key' => 'message-key-000001', 'sender_id' => $girl->id,
        ])->assertCreated()->assertJsonPath('data.body', 'Hello there');
        $this->postJson("/api/v1/chat/conversations/{$conversation}/messages", [
            'body' => 'Hello there', 'idempotency_key' => 'message-key-000001',
        ])->assertCreated();

        $this->assertDatabaseCount('chat_messages', 1);
        $this->assertDatabaseHas('chat_message_allowance_grants', [
            'conversation_id' => $conversation, 'messages_granted' => 12, 'messages_used' => 1,
        ]);
        // The 12-message pack is paid when its last message is sent, not by the first.
        $this->assertDatabaseCount('wallet_ledger_entries', 0);
        $this->assertSame(100, (int) WalletAccount::query()->where('user_id', $boy->id)->value('balance_units'));
        $this->assertDatabaseHas('chat_messages', ['id' => $sent->json('data.id'), 'sender_id' => $boy->id]);

        $this->actingAs($girl)->postJson("/api/v1/chat/conversations/{$conversation}/messages", [
            'body' => 'Hello back', 'idempotency_key' => 'message-key-000002',
        ])->assertCreated();
        $this->assertDatabaseHas('chat_message_allowance_grants', ['conversation_id' => $conversation, 'messages_used' => 1]);

        $this->actingAs($boy)->getJson("/api/v1/chat/conversations/{$conversation}/messages")->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.body', 'Hello there');
        $this->actingAs($girl)->patchJson("/api/v1/chat/conversations/{$conversation}/read", [])->assertOk()->assertJsonPath('read_count', 1);
        $this->actingAs($boy)->getJson("/api/v1/chat/conversations/{$conversation}")->assertOk()
            ->assertJsonPath('data.read_through_id', $sent->json('data.id'));
        $this->assertDatabaseHas('chat_messages', ['conversation_id' => $conversation, 'body' => 'Hello there']);
    }

    public function test_unread_count_endpoint_tracks_messages_and_read_state(): void
    {
        $boy = $this->member('boy');
        $girl = $this->host(12, 25);
        $conversation = $this->open($boy, $girl);

        $this->actingAs($boy)->getJson('/api/v1/chat/unread-count')->assertOk()->assertJsonPath('unread_count', 0);
        $this->send($girl, $conversation, 'unread-count-key-0001', 'A new message')->assertCreated();
        $this->actingAs($boy)->getJson('/api/v1/chat/unread-count')->assertOk()->assertJsonPath('unread_count', 1);
        $this->actingAs($boy)->patchJson("/api/v1/chat/conversations/{$conversation}/read", [])->assertOk();
        $this->actingAs($boy)->getJson('/api/v1/chat/unread-count')->assertOk()->assertJsonPath('unread_count', 0);
    }

    public function test_allowance_is_scoped_to_each_host_and_direct_sends_cannot_exceed_it(): void
    {
        $boy = $this->member('boy');
        $firstHost = $this->host(1);
        $firstConversation = $this->open($boy, $firstHost);
        $secondHost = $this->host(1);
        $secondConversation = $this->open($boy, $secondHost);
        $this->wallet($boy, 25);

        // Each message here is its own 1-message package at 10 coins.
        $this->send($boy, $firstConversation, 'scope-check-000001', 'One')->assertCreated();
        $this->send($boy, $firstConversation, 'scope-check-000002', 'Two')->assertCreated();
        $this->send($boy, $firstConversation, 'scope-check-000003', 'Three')->assertConflict();
        $this->send($boy, $secondConversation, 'scope-check-000004', 'Independent allowance')->assertConflict();
        $this->assertSame(5, (int) WalletAccount::query()->where('user_id', $boy->id)->value('balance_units'));
        $this->assertSame(2, DB::table('chat_message_allowance_grants')->where('conversation_id', $firstConversation)->count());
        $this->assertSame(0, DB::table('chat_message_allowance_grants')->where('conversation_id', $secondConversation)->count());
        $this->assertSame(0, DB::table('chat_message_allowance_grants')->whereColumn('messages_used', '>', 'messages_granted')->count());

        WalletAccount::query()->where('user_id', $boy->id)->update(['balance_units' => 15]);
        $this->send($boy, $secondConversation, 'scope-check-000005', 'Independent allowance')->assertCreated();
        $this->assertSame(1, DB::table('chat_message_allowance_grants')->where('conversation_id', $secondConversation)->count());
        $this->assertSame(2, DB::table('chat_message_allowance_grants')->where('conversation_id', $firstConversation)->count());

        $otherBoy = $this->member('boy');
        $this->actingAs($otherBoy)->getJson("/api/v1/chat/conversations/{$firstConversation}")->assertForbidden();
    }

    public function test_extension_purchase_debits_existing_wallet_once_and_preserves_plan_snapshot(): void
    {
        $boy = $this->member('boy');
        $girl = $this->host(2, 15);
        $conversation = $this->open($boy, $girl);
        $this->wallet($boy, 40);

        // The 2-message package (15 coins) is paid automatically by its second message.
        $this->send($boy, $conversation, 'consume-allowance-0001', 'One')->assertCreated();
        $this->assertDatabaseCount('wallet_ledger_entries', 0);
        $this->send($boy, $conversation, 'consume-allowance-0002', 'Two')->assertCreated();
        $this->assertDatabaseCount('wallet_ledger_entries', 1);
        // A manual purchase is still allowed once nothing is left.
        $this->actingAs($boy)->postJson("/api/v1/chat/conversations/{$conversation}/extensions", [
            'idempotency_key' => 'extension-key-000001',
        ])->assertOk()->assertJsonPath('data.messaging.remaining', 3); // 2 prepaid + all but the completing message of the next pack (10 < 15 coins)
        $this->postJson("/api/v1/chat/conversations/{$conversation}/extensions", [
            'idempotency_key' => 'extension-key-000001',
        ])->assertOk();

        $this->assertDatabaseCount('chat_message_allowance_grants', 2);
        $this->assertDatabaseCount('wallet_ledger_entries', 2);
        $this->assertSame(10, (int) WalletAccount::query()->where('user_id', $boy->id)->value('balance_units'));

        $girl->hostCallPlan->update(['chat_message_limit' => 7, 'chat_coins_per_package' => 5]);
        $this->send($boy, $conversation, 'consume-extension-0001', 'Three')->assertCreated();
        $this->send($boy, $conversation, 'consume-extension-0002', 'Four')->assertCreated();
        // The bought package keeps the price it was bought at; the new price only applies to the next one.
        $this->assertSame(15, (int) DB::table('chat_message_allowance_grants')->where('idempotency_key', 'extension-key-000001')->value('coins_charged'));
        $this->actingAs($boy)->postJson("/api/v1/chat/conversations/{$conversation}/extensions", [
            'idempotency_key' => 'extension-key-000002',
        ])->assertOk()->assertJsonPath('data.messaging.remaining', 14); // 7 granted + 5 coins buy another 7
        $this->assertSame(5, (int) WalletAccount::query()->where('user_id', $boy->id)->value('balance_units'));
    }

    public function test_failed_extension_and_blocked_conversations_do_not_change_wallet_or_allowance(): void
    {
        $boy = $this->member('boy');
        $girl = $this->host(1, 10);
        $conversation = $this->open($boy, $girl);
        $this->wallet($boy, 9);
        // 9 coins cannot pay the 10-coin package: the send is refused and nothing is stored or charged.
        $this->send($boy, $conversation, 'consume-one-allowance', 'One')->assertConflict();
        $this->assertDatabaseCount('chat_messages', 0);
        $this->assertDatabaseCount('chat_message_allowance_grants', 0);
        $this->actingAs($boy)->postJson("/api/v1/chat/conversations/{$conversation}/extensions", [
            'idempotency_key' => 'insufficient-key-0001',
        ])->assertUnprocessable()->assertJsonValidationErrors('coins');
        $this->assertSame(9, (int) WalletAccount::query()->where('user_id', $boy->id)->value('balance_units'));
        $this->assertDatabaseCount('wallet_ledger_entries', 0);

        UserInteraction::query()->create(['user_id' => $girl->id, 'target_user_id' => $boy->id, 'type' => 'block']);
        $this->actingAs($boy)->getJson("/api/v1/chat/conversations/{$conversation}")->assertForbidden();
        $this->send($boy, $conversation, 'blocked-message-0001', 'Blocked')->assertForbidden();
    }

    public function test_open_is_authenticated_and_reuses_one_conversation_and_grants_no_free_messages(): void
    {
        $boy = $this->member('boy');
        $girl = $this->host(5);

        $this->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])->assertUnauthorized();
        // No coins: a 5-message pack can still be started, all but its completing message.
        $this->actingAs($boy)->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])->assertOk()
            ->assertJsonPath('data.messaging.remaining', 4);
        $this->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])->assertOk();

        $this->assertDatabaseCount('chat_conversations', 1);
        $this->assertDatabaseCount('chat_message_allowance_grants', 0);
        $this->assertSame(0, ChatConversation::query()->firstOrFail()->allowanceGrants()->count());
    }

    public function test_a_girl_can_start_a_chat_with_a_boy_and_his_unread_count_goes_up(): void
    {
        $boy = $this->member('boy');
        $girl = $this->host(5);

        $conversation = (int) $this->actingAs($girl)->postJson('/api/v1/chat/conversations', ['participant_id' => $boy->id])
            ->assertOk()->json('data.id');
        $this->assertDatabaseCount('chat_conversations', 1);
        $this->assertDatabaseCount('chat_message_allowance_grants', 0);

        $this->send($girl, $conversation, 'girl-first-message', 'Hi there')->assertCreated();
        $this->actingAs($boy)->getJson('/api/v1/chat/unread-count')->assertOk()->assertJsonPath('unread_count', 1);
    }

    public function test_the_chat_list_shows_only_conversations_with_a_message(): void
    {
        $boy = $this->member('boy');
        $girl = $this->host(5);

        // Opening a chat creates the conversation but does not list it for either side.
        $conversation = (int) $this->actingAs($girl)->postJson('/api/v1/chat/conversations', ['participant_id' => $boy->id])
            ->assertOk()->json('data.id');
        $this->actingAs($girl)->getJson('/api/v1/chat/conversations')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($boy)->getJson('/api/v1/chat/conversations')->assertOk()->assertJsonCount(0, 'data');

        // The first message, from either side, lists it for both.
        $this->send($girl, $conversation, 'girl-first-listed', 'Hi there')->assertCreated();
        $this->actingAs($girl)->getJson('/api/v1/chat/conversations')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $conversation);
        $this->actingAs($boy)->getJson('/api/v1/chat/conversations')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $conversation);

        // A block still hides it.
        UserInteraction::query()->create(['user_id' => $boy->id, 'target_user_id' => $girl->id, 'type' => 'block']);
        $this->actingAs($boy)->getJson('/api/v1/chat/conversations')->assertOk()->assertJsonCount(0, 'data');
    }

    private function open(User $boy, User $girl): int
    {
        return (int) $this->actingAs($boy)->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])
            ->assertOk()->json('data.id');
    }

    private function send(User $sender, int $conversation, string $key, string $body)
    {
        return $this->actingAs($sender)->postJson("/api/v1/chat/conversations/{$conversation}/messages", [
            'body' => $body, 'idempotency_key' => $key,
        ]);
    }

    private function member(string $type): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['status' => 'active', 'is_verified' => true, 'chat_enabled' => true]);
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    private function host(int $messages, int $coins = 10): User
    {
        $girl = $this->member('girl');
        $plan = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $plan->update(['chat_message_limit' => $messages, 'chat_coins_per_package' => $coins]);
        $girl->forceFill(['host_call_plan_id' => $plan->id])->save();

        return $girl->fresh(['hostCallPlan']);
    }

    private function wallet(User $user, int $balance): WalletAccount
    {
        return WalletAccount::query()->forceCreate([
            'user_id' => $user->id, 'asset_type' => 'coins', 'unit_code' => 'COIN',
            'balance_units' => $balance, 'is_active' => true,
        ]);
    }
}
