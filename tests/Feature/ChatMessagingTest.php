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
        $secondHost = $this->host(3);
        $secondConversation = $this->open($boy, $secondHost);

        $this->send($boy, $firstConversation, 'scope-check-000001', 'One')->assertCreated();
        $this->send($boy, $firstConversation, 'scope-check-000002', 'Two')->assertConflict();
        $this->send($boy, $secondConversation, 'scope-check-000003', 'Independent allowance')->assertCreated();

        $otherBoy = $this->member('boy');
        $this->actingAs($otherBoy)->getJson("/api/v1/chat/conversations/{$firstConversation}")->assertForbidden();
    }

    public function test_extension_purchase_debits_existing_wallet_once_and_preserves_plan_snapshot(): void
    {
        $boy = $this->member('boy');
        $girl = $this->host(2, 15);
        $conversation = $this->open($boy, $girl);
        $this->wallet($boy, 40);

        $this->send($boy, $conversation, 'consume-allowance-0001', 'One')->assertCreated();
        $this->send($boy, $conversation, 'consume-allowance-0002', 'Two')->assertCreated();
        $this->actingAs($boy)->postJson("/api/v1/chat/conversations/{$conversation}/extensions", [
            'idempotency_key' => 'extension-key-000001',
        ])->assertOk()->assertJsonPath('data.messaging.remaining', 2);
        $this->postJson("/api/v1/chat/conversations/{$conversation}/extensions", [
            'idempotency_key' => 'extension-key-000001',
        ])->assertOk();

        $this->assertDatabaseCount('chat_message_allowance_grants', 2);
        $this->assertDatabaseCount('wallet_ledger_entries', 1);
        $this->assertSame(25, (int) WalletAccount::query()->where('user_id', $boy->id)->value('balance_units'));

        $girl->hostCallPlan->update(['chat_message_limit' => 7, 'chat_coins_per_package' => 5]);
        $this->send($boy, $conversation, 'consume-extension-0001', 'Three')->assertCreated();
        $this->send($boy, $conversation, 'consume-extension-0002', 'Four')->assertCreated();
        $this->send($boy, $conversation, 'consume-extension-0003', 'Five')->assertConflict();
        $this->actingAs($boy)->postJson("/api/v1/chat/conversations/{$conversation}/extensions", [
            'idempotency_key' => 'extension-key-000002',
        ])->assertOk()->assertJsonPath('data.messaging.remaining', 7);
        $this->assertSame(20, (int) WalletAccount::query()->where('user_id', $boy->id)->value('balance_units'));
    }

    public function test_failed_extension_and_blocked_conversations_do_not_change_wallet_or_allowance(): void
    {
        $boy = $this->member('boy');
        $girl = $this->host(1, 10);
        $conversation = $this->open($boy, $girl);
        $this->wallet($boy, 9);
        $this->send($boy, $conversation, 'consume-one-allowance', 'One')->assertCreated();
        $this->actingAs($boy)->postJson("/api/v1/chat/conversations/{$conversation}/extensions", [
            'idempotency_key' => 'insufficient-key-0001',
        ])->assertUnprocessable()->assertJsonValidationErrors('coins');
        $this->assertSame(9, (int) WalletAccount::query()->where('user_id', $boy->id)->value('balance_units'));
        $this->assertDatabaseCount('wallet_ledger_entries', 0);

        UserInteraction::query()->create(['user_id' => $girl->id, 'target_user_id' => $boy->id, 'type' => 'block']);
        $this->actingAs($boy)->getJson("/api/v1/chat/conversations/{$conversation}")->assertForbidden();
        $this->send($boy, $conversation, 'blocked-message-0001', 'Blocked')->assertForbidden();
    }

    public function test_open_is_authenticated_and_reuses_one_conversation_and_included_grant(): void
    {
        $boy = $this->member('boy');
        $girl = $this->host(5);

        $this->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])->assertUnauthorized();
        $this->actingAs($boy)->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])->assertOk()
            ->assertJsonPath('data.messaging.remaining', 5);
        $this->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])->assertOk();

        $this->assertDatabaseCount('chat_conversations', 1);
        $this->assertDatabaseCount('chat_message_allowance_grants', 1);
        $this->assertSame('included', ChatConversation::query()->firstOrFail()->allowanceGrants()->value('grant_type'));
    }

    public function test_a_girl_can_start_a_chat_with_a_boy_and_his_unread_count_goes_up(): void
    {
        $boy = $this->member('boy');
        $girl = $this->host(5);

        $conversation = (int) $this->actingAs($girl)->postJson('/api/v1/chat/conversations', ['participant_id' => $boy->id])
            ->assertOk()->json('data.id');
        $this->assertDatabaseCount('chat_conversations', 1);
        $this->assertDatabaseCount('chat_message_allowance_grants', 1);

        $this->send($girl, $conversation, 'girl-first-message', 'Hi there')->assertCreated();
        $this->actingAs($boy)->getJson('/api/v1/chat/unread-count')->assertOk()->assertJsonPath('unread_count', 1);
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
