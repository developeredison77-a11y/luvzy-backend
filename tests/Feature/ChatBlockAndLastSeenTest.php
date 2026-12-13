<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Models\UserInteraction;
use App\Services\Legal\HostTermsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

final class ChatBlockAndLastSeenTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private User $boy;

    private User $girl;

    private int $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->bootCallFixtures();
        $this->boy = $this->boy(500, ['chat_enabled' => true, 'presence_status' => 'online']);
        // This test file is about last_seen_at itself: she starts never seen, not with the fixture's recent activity.
        $this->girl = $this->girl(true, ['chat_enabled' => true, 'last_seen_at' => null]);
        $this->conversation = (int) $this->actingAs($this->boy)->postJson('/api/v1/chat/conversations', ['participant_id' => $this->girl->id])
            ->assertOk()->json('data.id');
    }

    public function test_last_seen_is_touched_at_most_once_per_minute_and_shown_to_the_counterpart(): void
    {
        $this->assertNull($this->girl->fresh()->last_seen_at);

        $this->actingAs($this->girl)->getJson('/api/v1/chat/unread-count')->assertOk();
        $first = $this->girl->fresh()->last_seen_at;
        $this->assertNotNull($first);

        $this->travel(30)->seconds();
        $this->actingAs($this->girl)->getJson('/api/v1/chat/unread-count')->assertOk();
        $this->assertTrue($first->equalTo($this->girl->fresh()->last_seen_at), 'a fresh value is not rewritten');

        $this->travel(31)->seconds();
        $this->actingAs($this->girl)->getJson('/api/v1/chat/unread-count')->assertOk();
        $this->assertTrue($this->girl->fresh()->last_seen_at->greaterThan($first));

        $this->girlMessages(1);
        $stamp = $this->girl->fresh()->last_seen_at->toISOString();
        $this->actingAs($this->boy)->getJson("/api/v1/chat/conversations/{$this->conversation}")->assertOk()
            ->assertJsonPath('data.participant.online', true)
            ->assertJsonPath('data.participant.last_seen_at', $stamp);
        $this->getJson('/api/v1/chat/conversations')->assertOk()
            ->assertJsonPath('data.0.participant.online', true)
            ->assertJsonPath('data.0.participant.last_seen_at', $stamp);

        DB::table('users')->where('id', $this->girl->id)->update(['presence_status' => 'offline']);
        $this->getJson("/api/v1/chat/conversations/{$this->conversation}")->assertJsonPath('data.participant.online', false);
    }

    public function test_a_host_is_online_on_her_switch_not_activity_and_must_also_have_accepted_terms(): void
    {
        $this->girlMessages(1);
        $url = "/api/v1/chat/conversations/{$this->conversation}";
        $this->girl->forceFill(['last_seen_at' => now()->subMinutes(4)])->save();
        $this->actingAs($this->boy)->getJson($url)->assertJsonPath('data.participant.online', true);

        // Stale activity does not make a host offline, and the time is still shown.
        $this->girl->forceFill(['last_seen_at' => now()->subMinutes(6)])->save();
        $this->getJson($url)->assertJsonPath('data.participant.online', true)
            ->assertJsonPath('data.participant.last_seen_at', $this->girl->fresh()->last_seen_at->toISOString());

        // Recent activity but her availability switch is off: offline.
        $this->girl->forceFill(['last_seen_at' => now()->subMinute(), 'presence_status' => 'offline'])->save();
        $this->getJson($url)->assertJsonPath('data.participant.online', false);

        // A host who must accept new Host Terms is shown offline.
        $this->girl->forceFill(['presence_status' => 'online'])->save();
        $this->getJson($url)->assertJsonPath('data.participant.online', true);
        DB::table('user_agreement_acceptances')->where('user_id', $this->girl->id)->delete();
        $this->assertTrue(app(HostTermsService::class)->requiresAcceptance($this->girl->fresh()));
        $this->getJson('/api/v1/chat/conversations')->assertOk()->assertJsonPath('data.0.participant.online', false);
    }

    public function test_a_host_shows_online_only_when_she_is_callable_like_calls_and_explore(): void
    {
        $this->girlMessages(1);
        $url = "/api/v1/chat/conversations/{$this->conversation}";
        $this->actingAs($this->boy);

        // Never seen (the setUp fixture) but switched online: online.
        $this->getJson($url)->assertJsonPath('data.participant.online', true);

        $this->girl->forceFill(['last_seen_at' => now()->subMinute(), 'presence_status' => 'online'])->save();
        $this->getJson($url)->assertJsonPath('data.participant.online', true);
        $this->getJson('/api/v1/chat/conversations')->assertOk()->assertJsonPath('data.0.participant.online', true);

        // Online means switched online on an active, verified account, like calls and Explore: no token, no web session
        // and old activity do not make her offline.
        config(['session.driver' => 'database']);
        $this->girl->forceFill(['last_seen_at' => now()->subDays(3)])->save();
        $this->getJson($url)->assertJsonPath('data.participant.online', true);
        $this->getJson('/api/v1/chat/conversations')->assertOk()->assertJsonPath('data.0.participant.online', true);

        $this->girl->forceFill(['presence_status' => 'offline'])->save();
        $this->getJson($url)->assertJsonPath('data.participant.online', false);
    }

    public function test_a_boy_is_online_on_activity_alone(): void
    {
        $this->girlMessages(1);
        DB::table('users')->where('id', $this->boy->id)->update(['presence_status' => 'offline', 'last_seen_at' => now()->subMinute()]);
        $this->actingAs($this->girl)->getJson("/api/v1/chat/conversations/{$this->conversation}")
            ->assertOk()->assertJsonPath('data.participant.online', true);
    }

    public function test_a_host_who_is_offline_is_not_touched_but_a_boy_always_is(): void
    {
        DB::table('users')->where('id', $this->girl->id)->update(['presence_status' => 'offline']);
        $this->actingAs($this->girl->fresh())->getJson('/api/v1/chat/unread-count')->assertOk();
        $this->assertNull($this->girl->fresh()->last_seen_at);

        DB::table('users')->where('id', $this->boy->id)->update(['presence_status' => 'offline']);
        $this->actingAs($this->boy)->getJson('/api/v1/chat/unread-count')->assertOk();
        $this->assertNotNull($this->boy->fresh()->last_seen_at);
    }

    public function test_presence_is_hidden_when_blocked_either_way_and_for_conversations_without_messages(): void
    {
        $this->girl->forceFill(['last_seen_at' => now()->subMinute()])->save();
        $this->boy->forceFill(['last_seen_at' => now()->subMinute()])->save();
        $url = "/api/v1/chat/conversations/{$this->conversation}";

        // No messages yet: the detail hides presence; the list does not show the chat at all.
        $this->actingAs($this->boy)->getJson($url)
            ->assertJsonPath('data.participant.online', false)->assertJsonPath('data.participant.last_seen_at', null);
        $this->getJson('/api/v1/chat/conversations')->assertOk()->assertJsonCount(0, 'data');

        $this->girlMessages(1);
        $this->getJson($url)->assertJsonPath('data.participant.online', true);

        // A chat block in either direction hides it in both payloads.
        $this->postJson("{$url}/block", ['scope' => 'chat'])->assertOk()
            ->assertJsonPath('data.participant.online', false)->assertJsonPath('data.participant.last_seen_at', null);
        $this->getJson('/api/v1/chat/conversations')
            ->assertJsonPath('data.0.participant.online', false)->assertJsonPath('data.0.participant.last_seen_at', null);
        $this->actingAs($this->girl)->getJson($url)
            ->assertJsonPath('data.participant.online', false)->assertJsonPath('data.participant.last_seen_at', null);
    }

    public function test_a_chat_blocked_boy_cannot_buy_a_package_and_the_extension_offer_is_hidden(): void
    {
        $url = "/api/v1/chat/conversations/{$this->conversation}";
        $buy = fn (string $key) => $this->postJson("{$url}/extensions", ['idempotency_key' => $key]);

        // With no coins and a one-message pack (pay on completion: the only message is the charged one) the offer is shown; a block removes it.
        HostCallPlan::query()->update(['chat_message_limit' => 1]);
        $this->fund($this->boy, 0);
        $this->actingAs($this->boy)->getJson($url)->assertJsonPath('data.messaging.extension.messages', fn ($messages) => $messages > 0);
        $this->postJson("{$url}/block", ['scope' => 'chat'])->assertOk()->assertJsonPath('data.messaging.extension', null);

        $this->fund($this->boy, 500);
        $before = $this->coinBalance($this->boy);
        $ledger = DB::table('wallet_ledger_entries')->count();

        $buy('buy-key-blocked-by-me')->assertForbidden()
            ->assertJsonPath('message', 'You blocked messages from this member. Unblock to send a message.');

        // Blocked by the host instead.
        $this->deleteJson("{$url}/block")->assertOk();
        $this->actingAs($this->girl)->postJson("{$url}/block", ['scope' => 'chat'])->assertOk();
        $this->actingAs($this->boy);
        $buy('buy-key-blocked-by-her')->assertForbidden()->assertJsonPath('message', "You can't send messages in this chat.");

        $this->assertSame($before, $this->coinBalance($this->boy));
        $this->assertSame($ledger, DB::table('wallet_ledger_entries')->count());
        $this->assertDatabaseCount('chat_message_allowance_grants', 0);
    }

    public function test_going_online_records_last_seen_at_once(): void
    {
        DB::table('users')->where('id', $this->girl->id)->update(['presence_status' => 'offline', 'last_seen_at' => now()->subHour()]);
        $this->travel(5)->minutes();
        $this->actingAs($this->girl->fresh())->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();

        $this->assertSame('online', $this->girl->fresh()->presence_status);
        $this->assertTrue($this->girl->fresh()->last_seen_at->greaterThan(now()->subSeconds(5)));
    }

    public function test_the_conversation_list_query_count_does_not_grow_with_online_hosts(): void
    {
        $this->girlMessages(1);
        $this->girl->forceFill(['last_seen_at' => now()])->save();
        $list = function (): array {
            $this->actingAs($this->boy->fresh())->getJson('/api/v1/chat/conversations')->assertOk(); // warm-up: marks messages delivered
            DB::flushQueryLog();
            DB::enableQueryLog();
            $data = $this->actingAs($this->boy->fresh())->getJson('/api/v1/chat/conversations')->assertOk()->json('data');
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return [$queries, $data];
        };
        [$one] = $list();

        $counts = [$one];
        foreach ([1, 2] as $n) {
            $host = $this->girl(true, ['chat_enabled' => true, 'last_seen_at' => now()]);
            $id = (int) $this->actingAs($this->boy)->postJson('/api/v1/chat/conversations', ['participant_id' => $host->id])->assertOk()->json('data.id');
            ChatMessage::query()->create(['conversation_id' => $id, 'sender_id' => $host->id, 'recipient_id' => $this->boy->id, 'body' => 'hi', 'idempotency_key' => 'extra-host-key-00000'.$n]);
            [$counts[], $data] = $list();
        }

        $this->assertCount(3, $data);
        $this->assertSame([true, true, true], array_column(array_column($data, 'participant'), 'online'));
        $this->assertSame([$one, $one, $one], $counts);
    }

    public function test_profile_block_requires_authentication(): void
    {
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/safety/blocked', ['user_id' => $this->girl->id, 'scope' => 'chat'])->assertUnauthorized();
    }

    public function test_profile_block_creates_the_right_row_for_each_scope_and_is_idempotent(): void
    {
        $other = $this->girl(true, ['chat_enabled' => true]);

        foreach ([1, 2] as $_) {
            $this->actingAs($this->boy)->postJson('/api/v1/safety/blocked', ['user_id' => $this->girl->id, 'scope' => 'chat'])
                ->assertOk()->assertJsonPath('blocked', 'chat')->assertJsonPath('user_id', $this->girl->id);
            $this->postJson('/api/v1/safety/blocked', ['user_id' => $other->id, 'scope' => 'all'])->assertOk()
                ->assertJsonPath('blocked', 'all')->assertJsonPath('user_id', $other->id);
        }

        $this->assertDatabaseCount('user_interactions', 2);
        $this->assertDatabaseHas('user_interactions', ['user_id' => $this->boy->id, 'target_user_id' => $this->girl->id, 'type' => 'chat_block']);
        $this->assertDatabaseHas('user_interactions', ['user_id' => $this->boy->id, 'target_user_id' => $other->id, 'type' => 'block']);
        $this->postJson('/api/v1/safety/blocked', ['user_id' => $other->id, 'scope' => 'nope'])->assertUnprocessable();
        $this->postJson('/api/v1/safety/blocked', ['user_id' => $other->id])->assertUnprocessable();
    }

    public function test_profile_block_rejects_the_same_targets_as_the_interaction_path(): void
    {
        $post = fn (int $id) => $this->actingAs($this->boy)->postJson('/api/v1/safety/blocked', ['user_id' => $id, 'scope' => 'all']);
        $suspended = $this->girl(true, ['chat_enabled' => true, 'status' => 'suspended']);
        $sameType = $this->boy(0, ['chat_enabled' => true]);

        $post($this->boy->id)->assertNotFound();
        $post(9999999)->assertNotFound();
        $post($suspended->id)->assertNotFound();
        $post($sameType->id)->assertNotFound();
        $this->assertDatabaseCount('user_interactions', 0);

        // Same answer as turning block on through the existing endpoint.
        $this->putJson("/api/v1/home/interactions/{$sameType->id}", ['type' => 'block', 'active' => true])->assertNotFound();
    }

    public function test_profile_block_all_hides_the_profile_both_ways(): void
    {
        $this->actingAs($this->boy)->getJson('/api/v1/home/profiles/'.$this->girl->handle())->assertOk();
        $this->actingAs($this->girl)->getJson('/api/v1/home/profiles/'.$this->boy->handle())->assertOk();

        $this->actingAs($this->boy)->postJson('/api/v1/safety/blocked', ['user_id' => $this->girl->id, 'scope' => 'all'])->assertOk();

        $this->getJson('/api/v1/home/profiles/'.$this->girl->handle())->assertNotFound();
        $this->actingAs($this->girl)->getJson('/api/v1/home/profiles/'.$this->boy->handle())->assertNotFound();
        $this->getJson("/api/v1/chat/conversations/{$this->conversation}")->assertForbidden();
    }

    public function test_profile_chat_block_keeps_the_profile_and_stops_sending_in_a_later_opened_conversation(): void
    {
        $boy = $this->boy(500, ['chat_enabled' => true]);
        $girl = $this->girl(true, ['chat_enabled' => true]);

        $this->actingAs($boy)->postJson('/api/v1/safety/blocked', ['user_id' => $girl->id, 'scope' => 'chat'])->assertOk();

        $this->getJson('/api/v1/home/profiles/'.$girl->handle())->assertOk();
        $this->actingAs($girl)->getJson('/api/v1/home/profiles/'.$boy->handle())->assertOk();

        $id = (int) $this->actingAs($boy)->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])
            ->assertOk()->assertJsonPath('data.messaging.blocked', 'by_me')->json('data.id');
        $send = fn (User $who) => $this->actingAs($who)->postJson("/api/v1/chat/conversations/{$id}/messages", ['body' => 'Hello', 'idempotency_key' => 'later-open-key-00001']);
        $send($boy)->assertForbidden()->assertJsonPath('message', 'You blocked messages from this member. Unblock to send a message.');
        $send($girl)->assertForbidden()->assertJsonPath('message', "You can't send messages in this chat.");
        $this->actingAs($boy)->postJson("/api/v1/chat/conversations/{$id}/extensions", ['idempotency_key' => 'later-open-buy-00001'])->assertForbidden();
    }

    public function test_going_offline_records_last_seen(): void
    {
        $this->girl->forceFill(['last_seen_at' => now()->subHour()])->save();
        $this->actingAs($this->girl)->patchJson('/api/v1/home/presence', ['online' => false])->assertOk();

        $this->assertTrue($this->girl->fresh()->last_seen_at->greaterThan(now()->subMinute()));
    }

    public function test_chat_block_stops_sending_for_both_sides_with_the_right_message_but_keeps_the_conversation(): void
    {
        // A chat with a message: chats without one are not listed.
        $this->girlMessages(1);
        $this->actingAs($this->boy)->postJson("/api/v1/chat/conversations/{$this->conversation}/block", ['scope' => 'chat'])
            ->assertOk()
            ->assertJsonPath('data.messaging.can_send', false)
            ->assertJsonPath('data.messaging.blocked', 'by_me')
            ->assertJsonPath('data.messaging.block_scope', 'chat');
        $this->assertDatabaseHas('user_interactions', ['user_id' => $this->boy->id, 'target_user_id' => $this->girl->id, 'type' => 'chat_block']);
        $this->assertDatabaseMissing('user_interactions', ['type' => 'block']);

        $this->send($this->boy, 'k-boy-0000000001')->assertForbidden()
            ->assertJsonPath('message', 'You blocked messages from this member. Unblock to send a message.');
        $this->send($this->girl, 'k-girl-000000001')->assertForbidden()
            ->assertJsonPath('message', "You can't send messages in this chat.");
        $this->assertDatabaseCount('chat_messages', 1);

        // Still listed and readable for both.
        $this->actingAs($this->boy)->getJson('/api/v1/chat/conversations')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.messaging.blocked', 'by_me');
        $this->getJson("/api/v1/chat/conversations/{$this->conversation}/messages")->assertOk();
        $this->actingAs($this->girl)->getJson('/api/v1/chat/conversations')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.messaging.can_send', false)
            ->assertJsonPath('data.0.messaging.blocked', 'by_them')
            ->assertJsonPath('data.0.messaging.block_scope', null);
        $this->getJson("/api/v1/chat/conversations/{$this->conversation}")->assertOk()
            ->assertJsonPath('data.messaging.blocked', 'by_them');
        $this->getJson("/api/v1/chat/conversations/{$this->conversation}/messages")->assertOk();
    }

    public function test_unblocking_chat_restores_sending(): void
    {
        $this->actingAs($this->boy)->postJson("/api/v1/chat/conversations/{$this->conversation}/block", ['scope' => 'chat'])->assertOk();
        $this->send($this->boy, 'k-boy-0000000001')->assertForbidden();

        $this->deleteJson("/api/v1/chat/conversations/{$this->conversation}/block")->assertOk()
            ->assertJsonPath('data.messaging.can_send', true)
            ->assertJsonPath('data.messaging.blocked', null)
            ->assertJsonPath('data.messaging.block_scope', null);
        $this->send($this->boy, 'k-boy-0000000002')->assertCreated();
        $this->send($this->girl, 'k-girl-000000002')->assertCreated();
    }

    public function test_the_blocked_member_cannot_remove_the_chat_block(): void
    {
        $this->actingAs($this->boy)->postJson("/api/v1/chat/conversations/{$this->conversation}/block", ['scope' => 'chat'])->assertOk();

        $this->actingAs($this->girl)->deleteJson("/api/v1/chat/conversations/{$this->conversation}/block")->assertOk();
        $this->assertDatabaseHas('user_interactions', ['user_id' => $this->boy->id, 'type' => 'chat_block']);
        $this->send($this->girl, 'k-girl-000000001')->assertForbidden();
    }

    public function test_only_a_participant_can_block_and_the_scope_is_validated(): void
    {
        $stranger = $this->boy(0, ['chat_enabled' => true]);
        $this->actingAs($stranger)->postJson("/api/v1/chat/conversations/{$this->conversation}/block", ['scope' => 'chat'])->assertForbidden();
        $this->actingAs($stranger)->deleteJson("/api/v1/chat/conversations/{$this->conversation}/block")->assertForbidden();
        $this->actingAs($this->boy)->postJson("/api/v1/chat/conversations/{$this->conversation}/block", ['scope' => 'nope'])->assertUnprocessable();
        $this->postJson("/api/v1/chat/conversations/{$this->conversation}/block")->assertUnprocessable();
        $this->assertDatabaseCount('user_interactions', 0);
    }

    public function test_a_chat_block_does_not_affect_calls(): void
    {
        // Callable: online, verified and recently active (the setUp host has never been seen).
        $this->girl->forceFill(['last_seen_at' => now()])->save();
        $this->actingAs($this->boy)->postJson("/api/v1/chat/conversations/{$this->conversation}/block", ['scope' => 'chat'])->assertOk();

        $this->startVideoCall($this->boy, $this->girl);
        $this->assertDatabaseCount('call_sessions', 1);
    }

    public function test_scope_all_creates_the_ordinary_block_and_the_conversation_becomes_unavailable(): void
    {
        $this->actingAs($this->boy)->postJson("/api/v1/chat/conversations/{$this->conversation}/block", ['scope' => 'all'])
            ->assertOk()->assertJsonPath('blocked', 'all');

        $this->assertDatabaseHas('user_interactions', ['user_id' => $this->boy->id, 'target_user_id' => $this->girl->id, 'type' => 'block']);
        $this->assertDatabaseMissing('user_interactions', ['type' => 'chat_block']);
        $this->getJson("/api/v1/chat/conversations/{$this->conversation}")->assertForbidden();
        $this->getJson('/api/v1/chat/conversations')->assertOk()->assertJsonCount(0, 'data');
        $this->send($this->boy, 'k-boy-0000000001')->assertForbidden();
        $this->actingAs($this->girl)->getJson("/api/v1/chat/conversations/{$this->conversation}")->assertForbidden();

        // A full block is removed through the safety route.
        $this->actingAs($this->boy)->deleteJson("/api/v1/safety/blocked/{$this->girl->id}")->assertOk();
        $this->getJson("/api/v1/chat/conversations/{$this->conversation}")->assertOk();
    }

    public function test_safety_blocked_lists_both_scopes_and_delete_with_scope_chat_removes_only_the_chat_block(): void
    {
        $other = $this->girl(true, ['chat_enabled' => true]);
        UserInteraction::query()->create(['user_id' => $this->boy->id, 'target_user_id' => $this->girl->id, 'type' => 'chat_block']);
        UserInteraction::query()->create(['user_id' => $this->boy->id, 'target_user_id' => $other->id, 'type' => 'block']);

        // Default list: full blocks only, as before (older clients unblock without a scope).
        $default = $this->actingAs($this->boy)->getJson('/api/v1/safety/blocked')->assertOk()->assertJsonPath('meta.total', 1)->json('data');
        $this->assertSame([$other->id], array_column($default, 'id'));
        $this->assertSame('all', $default[0]['scope']);

        $scopes = collect($this->getJson('/api/v1/safety/blocked?include=chat')->assertOk()->assertJsonPath('meta.total', 2)->json('data'))
            ->pluck('scope', 'id');
        $this->assertSame('chat', $scopes[$this->girl->id]);
        $this->assertSame('all', $scopes[$other->id]);
        $this->getJson('/api/v1/safety/blocked?include=other')->assertUnprocessable();

        // A member with both rows is listed once, as a full block.
        UserInteraction::query()->create(['user_id' => $this->boy->id, 'target_user_id' => $other->id, 'type' => 'chat_block']);
        $both = $this->getJson('/api/v1/safety/blocked?include=chat')->assertOk()->assertJsonPath('meta.total', 2)->json('data');
        $this->assertSame(2, count(array_unique(array_column($both, 'id'))));
        $this->assertSame('all', collect($both)->firstWhere('id', $other->id)['scope']);

        // scope=chat on a member with only a full block removes nothing.
        $this->deleteJson("/api/v1/safety/blocked/{$other->id}?scope=chat")->assertOk()->assertJsonPath('active', false);
        $this->assertDatabaseHas('user_interactions', ['user_id' => $this->boy->id, 'target_user_id' => $other->id, 'type' => 'block']);

        $this->deleteJson("/api/v1/safety/blocked/{$this->girl->id}?scope=chat")->assertOk();
        $this->assertDatabaseMissing('user_interactions', ['target_user_id' => $this->girl->id, 'type' => 'chat_block']);
        $this->deleteJson("/api/v1/safety/blocked/{$other->id}")->assertOk();
        $this->assertDatabaseMissing('user_interactions', ['target_user_id' => $other->id, 'type' => 'block']);
        $this->deleteJson("/api/v1/safety/blocked/{$other->id}?scope=bad")->assertUnprocessable();
    }

    public function test_report_with_messages_stores_snapshots_and_block_scope_chat_creates_a_chat_block(): void
    {
        $ids = $this->girlMessages(3);

        $response = $this->actingAs($this->boy)->postJson('/api/v1/safety/reports', [
            'user_id' => $this->girl->id, 'category' => 'harassment',
            'conversation_id' => $this->conversation, 'message_ids' => [$ids[0], $ids[1]],
            'block' => true, 'block_scope' => 'chat',
        ])->assertCreated()->assertJsonPath('blocked', true)->assertJsonPath('block_scope', 'chat');
        $reportId = $response->json('data.id');

        $this->assertDatabaseCount('user_report_messages', 2);
        $this->assertDatabaseHas('user_report_messages', [
            'user_report_id' => $reportId, 'chat_message_id' => $ids[0], 'conversation_id' => $this->conversation,
            'sender_id' => $this->girl->id, 'body_snapshot' => 'girl message 0',
        ]);
        $this->assertNotNull(DB::table('user_report_messages')->where('chat_message_id', $ids[0])->value('sent_at'));
        $this->assertDatabaseHas('user_interactions', ['user_id' => $this->boy->id, 'target_user_id' => $this->girl->id, 'type' => 'chat_block']);
        $this->assertDatabaseMissing('user_interactions', ['type' => 'block']);

        // The snapshot survives later message changes.
        ChatMessage::query()->whereKey($ids[0])->update(['body' => 'edited']);
        $this->assertDatabaseHas('user_report_messages', ['chat_message_id' => $ids[0], 'body_snapshot' => 'girl message 0']);

        // A duplicate report appends only the new message.
        $this->postJson('/api/v1/safety/reports', [
            'user_id' => $this->girl->id, 'category' => 'harassment',
            'conversation_id' => $this->conversation, 'message_ids' => [$ids[1], $ids[2]],
        ])->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('data.id', $reportId);
        $this->assertDatabaseCount('user_reports', 1);
        $this->assertDatabaseCount('user_report_messages', 3);
    }

    public function test_report_block_defaults_to_the_full_block(): void
    {
        $this->actingAs($this->boy)->postJson('/api/v1/safety/reports', ['user_id' => $this->girl->id, 'category' => 'spam', 'block' => true])
            ->assertCreated()->assertJsonPath('block_scope', 'all');
        $this->assertDatabaseHas('user_interactions', ['user_id' => $this->boy->id, 'target_user_id' => $this->girl->id, 'type' => 'block']);
    }

    public function test_report_rejects_foreign_conversations_wrong_senders_and_too_many_messages(): void
    {
        $ids = $this->girlMessages(1);
        $this->actingAs($this->boy);
        $boyMessage = (int) $this->send($this->boy, 'k-boy-0000000009')->assertCreated()->json('data.id');

        $otherGirl = $this->girl(true, ['chat_enabled' => true]);
        $otherConversation = (int) $this->postJson('/api/v1/chat/conversations', ['participant_id' => $otherGirl->id])->assertOk()->json('data.id');
        $foreign = ChatMessage::query()->create(['conversation_id' => $otherConversation, 'sender_id' => $otherGirl->id, 'recipient_id' => $this->boy->id, 'body' => 'x', 'idempotency_key' => 'foreign-key-0000001']);

        $report = fn (array $extra) => $this->postJson('/api/v1/safety/reports', ['user_id' => $this->girl->id, 'category' => 'spam', ...$extra]);

        // A message from another conversation.
        $report(['conversation_id' => $this->conversation, 'message_ids' => [$foreign->id]])->assertUnprocessable()->assertJsonValidationErrors('message_ids');
        // A conversation that is not between the reporter and the reported member.
        $report(['conversation_id' => $otherConversation, 'message_ids' => [$foreign->id]])->assertUnprocessable()->assertJsonValidationErrors('conversation_id');
        // A message sent by the reporter.
        $report(['conversation_id' => $this->conversation, 'message_ids' => [$boyMessage]])->assertUnprocessable()->assertJsonValidationErrors('message_ids');
        // A missing id, duplicates and more than 20.
        $report(['conversation_id' => $this->conversation, 'message_ids' => [9999999]])->assertUnprocessable()->assertJsonValidationErrors('message_ids');
        $report(['conversation_id' => $this->conversation, 'message_ids' => [$ids[0], $ids[0]]])->assertUnprocessable()->assertJsonValidationErrors('message_ids.1');
        $report(['conversation_id' => $this->conversation, 'message_ids' => range(1, 21)])->assertUnprocessable()->assertJsonValidationErrors('message_ids');
        // One without the other.
        $report(['message_ids' => [$ids[0]]])->assertUnprocessable()->assertJsonValidationErrors('conversation_id');

        $this->assertDatabaseCount('user_reports', 0);
        $this->assertDatabaseCount('user_report_messages', 0);

        // A conversation alone (no messages) is a valid report, but the conversation must still be the pair's own.
        $report(['conversation_id' => $otherConversation])->assertUnprocessable()->assertJsonValidationErrors('conversation_id');
        $report(['conversation_id' => $this->conversation])->assertCreated();
        $report(['conversation_id' => $this->conversation, 'message_ids' => []])->assertOk()->assertJsonPath('duplicate', true);
        $this->assertDatabaseCount('user_reports', 1);
        $this->assertDatabaseCount('user_report_messages', 0);
    }

    public function test_report_rejects_a_conversation_the_reporter_is_not_part_of(): void
    {
        $strangerBoy = $this->boy(500, ['chat_enabled' => true]);
        $strangerGirl = $this->girl(true, ['chat_enabled' => true]);
        $theirs = (int) $this->actingAs($strangerBoy)->postJson('/api/v1/chat/conversations', ['participant_id' => $strangerGirl->id])->assertOk()->json('data.id');
        $message = ChatMessage::query()->create(['conversation_id' => $theirs, 'sender_id' => $strangerGirl->id, 'recipient_id' => $strangerBoy->id, 'body' => 'x', 'idempotency_key' => 'stranger-key-000001']);

        // Reporter (boy) names the stranger girl, but the conversation is not his.
        $this->actingAs($this->boy)->postJson('/api/v1/safety/reports', [
            'user_id' => $strangerGirl->id, 'category' => 'spam', 'conversation_id' => $theirs, 'message_ids' => [$message->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('conversation_id');
        // Reporter names his own counterpart but borrows the stranger conversation and message.
        $this->postJson('/api/v1/safety/reports', [
            'user_id' => $this->girl->id, 'category' => 'spam', 'conversation_id' => $theirs, 'message_ids' => [$message->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('conversation_id');
        $this->assertDatabaseCount('user_reports', 0);
        $this->assertDatabaseCount('user_report_messages', 0);
    }

    public function test_last_seen_at_is_only_exposed_in_chat_payloads_not_to_other_members(): void
    {
        $this->girl->forceFill(['last_seen_at' => now()->subMinutes(5), 'presence_status' => 'online'])->save();
        $stranger = $this->boy(500, ['chat_enabled' => true]);

        $this->actingAs($stranger);
        foreach (['/api/v1/home', '/api/v1/home/explore', '/api/v1/home/active-profiles', '/api/v1/home/favorites', '/api/v1/home/likes-received', '/api/v1/safety/blocked', '/api/v1/chat/conversations'] as $uri) {
            $response = $this->getJson($uri);
            $this->assertLessThan(500, $response->getStatusCode(), $uri);
            $this->assertStringNotContainsString('last_seen_at', $response->getContent(), $uri);
        }
        // A non-participant cannot open the conversation that does carry it.
        $this->getJson("/api/v1/chat/conversations/{$this->conversation}")->assertForbidden();
        $this->getJson("/api/v1/chat/conversations/{$this->conversation}/messages")->assertForbidden()->assertJsonMissingPath('data');
    }

    /** @return list<int> */
    private function girlMessages(int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = ChatMessage::query()->create([
                'conversation_id' => $this->conversation, 'sender_id' => $this->girl->id, 'recipient_id' => $this->boy->id,
                'body' => 'girl message '.$i, 'idempotency_key' => 'girl-seed-key-00000'.$i,
            ])->id;
        }

        return $ids;
    }

    private function send(User $sender, string $key)
    {
        return $this->actingAs($sender)->postJson("/api/v1/chat/conversations/{$this->conversation}/messages", ['body' => 'Hello', 'idempotency_key' => $key]);
    }
}
