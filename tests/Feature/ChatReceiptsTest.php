<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\HostCallPlan;
use App\Models\User;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Chat ticks: one tick sent, two grey ticks delivered (the other member's app received it), two blue ticks read. */
final class ChatReceiptsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_message_goes_from_sent_to_delivered_to_read_and_the_sender_is_refreshed_each_time(): void
    {
        [$girl, $boy, $conversation] = $this->pair();
        Sanctum::actingAs($girl);
        $sent = $this->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => 'Hi Arjun', 'idempotency_key' => 'receipt-test-0001'])->assertCreated();
        $sent->assertJsonPath('data.delivered_at', null)->assertJsonPath('data.read_at', null);
        $messageId = (int) $sent->json('data.id');
        $this->getJson("/api/v1/chat/conversations/{$conversation}")->assertOk()->assertJsonPath('data.delivered_through_id', null);

        // Arjun's site checks his unread count (any page does): the message has reached him.
        Event::fake([MemberPageUpdated::class]);
        Sanctum::actingAs($boy);
        $this->getJson('/api/v1/chat/unread-count')->assertOk()->assertJsonPath('unread_count', 1);
        $this->assertNotNull(DB::table('chat_messages')->where('id', $messageId)->value('delivered_at'));
        $this->assertNull(DB::table('chat_messages')->where('id', $messageId)->value('read_at'));
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $girl->id && $event->resources === ['chat']);
        // Checking again sends nothing new.
        $this->getJson('/api/v1/chat/unread-count')->assertOk();
        $this->assertCount(1, Event::dispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $girl->id));

        Sanctum::actingAs($girl);
        $this->getJson("/api/v1/chat/conversations/{$conversation}")->assertOk()
            ->assertJsonPath('data.delivered_through_id', $messageId)->assertJsonPath('data.read_through_id', null);
        $this->getJson("/api/v1/chat/conversations/{$conversation}/messages")->assertOk()->assertJsonPath('data.0.read_at', null)
            ->assertJsonPath('data.0.delivered_at', fn ($value): bool => is_string($value));

        // He opens the chat: read, and his unread count drops to 0.
        Sanctum::actingAs($boy);
        $this->patchJson("/api/v1/chat/conversations/{$conversation}/read", ['through_id' => $messageId])->assertOk()->assertJsonPath('read_count', 1);
        $this->getJson('/api/v1/chat/unread-count')->assertOk()->assertJsonPath('unread_count', 0);
        Sanctum::actingAs($girl);
        $this->getJson("/api/v1/chat/conversations/{$conversation}")->assertOk()->assertJsonPath('data.read_through_id', $messageId);
    }

    public function test_reading_a_message_that_was_never_marked_delivered_counts_it_delivered_too(): void
    {
        [$girl, $boy, $conversation] = $this->pair();
        Sanctum::actingAs($girl);
        $messageId = (int) $this->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => 'Hello', 'idempotency_key' => 'receipt-test-0002'])->assertCreated()->json('data.id');
        DB::table('chat_messages')->where('id', $messageId)->update(['delivered_at' => null]);

        Sanctum::actingAs($boy);
        $this->patchJson("/api/v1/chat/conversations/{$conversation}/read", ['through_id' => $messageId])->assertOk();

        $row = DB::table('chat_messages')->where('id', $messageId)->first();
        $this->assertNotNull($row->read_at);
        $this->assertNotNull($row->delivered_at);
    }

    public function test_reading_a_conversation_marks_its_inbox_notification_read_and_the_next_message_notifies_again(): void
    {
        [$girl, $boy, $conversation] = $this->pair();
        $dedupeKey = 'chat:'.$conversation;

        Sanctum::actingAs($boy);
        $firstId = (int) $this->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => 'Hi Meera', 'idempotency_key' => 'receipt-notify-0001'])->assertCreated()->json('data.id');
        $notification = DB::table('user_notifications')->where('user_id', $girl->id)->where('dedupe_key', $dedupeKey)->sole();
        $this->assertNull($notification->read_at);

        Sanctum::actingAs($girl);
        $this->patchJson("/api/v1/chat/conversations/{$conversation}/read", ['through_id' => $firstId])->assertOk()->assertJsonPath('read_count', 1);
        $this->assertNotNull(DB::table('user_notifications')->where('id', $notification->id)->value('read_at'));

        Sanctum::actingAs($boy);
        $this->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => 'Still there?', 'idempotency_key' => 'receipt-notify-0002'])->assertCreated();
        $rows = DB::table('user_notifications')->where('user_id', $girl->id)->where('dedupe_key', $dedupeKey)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertNotNull($rows[0]->read_at);
        $this->assertNull($rows[1]->read_at);
    }

    public function test_marking_read_only_through_an_earlier_message_keeps_the_inbox_notification_unread(): void
    {
        [$girl, $boy, $conversation] = $this->pair();

        Sanctum::actingAs($boy);
        $firstId = (int) $this->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => 'First', 'idempotency_key' => 'receipt-notify-0003'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => 'Second', 'idempotency_key' => 'receipt-notify-0004'])->assertCreated();

        Sanctum::actingAs($girl);
        $this->patchJson("/api/v1/chat/conversations/{$conversation}/read", ['through_id' => $firstId])->assertOk()->assertJsonPath('read_count', 1);
        $notification = DB::table('user_notifications')->where('user_id', $girl->id)->where('dedupe_key', 'chat:'.$conversation)->sole();
        $this->assertNull($notification->read_at);
    }

    public function test_clearing_the_chat_inbox_notification_refreshes_the_reader_pages_and_a_repeat_read_does_not(): void
    {
        [$girl, $boy, $conversation] = $this->pair();

        Sanctum::actingAs($boy);
        $messageId = (int) $this->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => 'Hi Meera', 'idempotency_key' => 'receipt-notify-0005'])->assertCreated()->json('data.id');

        Event::fake([MemberPageUpdated::class]);
        Sanctum::actingAs($girl);
        $this->patchJson("/api/v1/chat/conversations/{$conversation}/read", ['through_id' => $messageId])->assertOk()->assertJsonPath('read_count', 1);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $girl->id && in_array('notifications', $event->resources, true));

        // Repeating the read clears nothing, so it must not refresh the notification pages again.
        $this->patchJson("/api/v1/chat/conversations/{$conversation}/read", ['through_id' => $messageId])->assertOk()->assertJsonPath('read_count', 0);
        $this->assertCount(1, Event::dispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $girl->id && in_array('notifications', $event->resources, true)));
    }

    public function test_the_sender_fetching_their_own_chat_does_not_mark_their_message_delivered(): void
    {
        [$girl, , $conversation] = $this->pair();
        Sanctum::actingAs($girl);
        $messageId = (int) $this->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => 'Hello', 'idempotency_key' => 'receipt-test-0003'])->assertCreated()->json('data.id');

        $this->getJson('/api/v1/chat/unread-count')->assertOk();
        $this->getJson('/api/v1/chat/conversations')->assertOk();
        $this->getJson("/api/v1/chat/conversations/{$conversation}/messages")->assertOk();

        $this->assertNull(DB::table('chat_messages')->where('id', $messageId)->value('delivered_at'));
    }

    public function test_chat_writes_refresh_only_chat_for_both_participants(): void
    {
        [$girl, $boy, $conversation] = $this->pair();
        // Chat notifications send their own ['notifications', 'home'] event; switch them off so this test
        // sees only the middleware's chat refresh hints.
        DB::table('user_profiles')->where('user_id', $boy->id)->update(['notifications_enabled' => false]);
        Event::fake([MemberPageUpdated::class]);

        Sanctum::actingAs($girl);
        $messageId = (int) $this->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => 'Hi Arjun', 'idempotency_key' => 'receipt-test-0004'])->assertCreated()->json('data.id');

        Sanctum::actingAs($boy);
        $this->patchJson("/api/v1/chat/conversations/{$conversation}/read", ['through_id' => $messageId])->assertOk();

        $events = Event::dispatched(MemberPageUpdated::class)->map(static fn (array $arguments): MemberPageUpdated => $arguments[0]);
        $this->assertNotEmpty($events);
        foreach ($events as $event) {
            $this->assertSame(['chat'], $event->resources);
        }
        $this->assertTrue($events->contains(static fn (MemberPageUpdated $event): bool => $event->userId === $girl->id));
        $this->assertTrue($events->contains(static fn (MemberPageUpdated $event): bool => $event->userId === $boy->id));
    }

    public function test_chat_polling_does_not_use_up_the_api_limiter(): void
    {
        [, $boy] = $this->pair();
        Sanctum::actingAs($boy);

        // The api limiter allows 120 a minute; chat reads have their own 600 a minute budget.
        for ($i = 0; $i < 121; $i++) {
            $response = $this->getJson('/api/v1/chat/unread-count');
            $this->assertNotSame(429, $response->getStatusCode(), "Request {$i} was throttled.");
            $response->assertOk();
        }
        $this->assertSame('600', $response->headers->get('X-RateLimit-Limit'));

        $notifications = $this->getJson('/api/v1/notifications');
        $notifications->assertOk();
        $this->assertSame('120', $notifications->headers->get('X-RateLimit-Limit'));
        $this->assertSame('119', $notifications->headers->get('X-RateLimit-Remaining'));
    }

    public function test_marking_a_chat_read_with_nothing_unread_sends_no_refresh_hints(): void
    {
        [$girl, $boy, $conversation] = $this->pair();
        Event::fake([MemberPageUpdated::class]);

        // Repeating a read with nothing unread must not make the other member's pages refetch.
        Sanctum::actingAs($boy);
        $this->patchJson("/api/v1/chat/conversations/{$conversation}/read")->assertOk()->assertJsonPath('read_count', 0);
        $this->patchJson("/api/v1/chat/conversations/{$conversation}/read")->assertOk()->assertJsonPath('read_count', 0);

        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    /** @return array{0: User, 1: User, 2: int} */
    private function pair(): array
    {
        $this->seed(HostCallPlanSeeder::class);
        $boy = $this->member('boy', 'Arjun');
        $girl = $this->member('girl', 'Meera', ['host_call_plan_id' => HostCallPlan::query()->where('slug', 'friendly')->value('id')]);
        Sanctum::actingAs($girl);
        $conversation = (int) $this->postJson('/api/v1/chat/conversations', ['participant_id' => $boy->id])->assertOk()->json('data.id');

        return [$girl, $boy, $conversation];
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
