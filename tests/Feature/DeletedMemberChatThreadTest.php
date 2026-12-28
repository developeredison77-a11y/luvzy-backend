<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\HostCallPlan;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\DeletionFixtures;
use Tests\TestCase;

final class DeletedMemberChatThreadTest extends TestCase
{
    use DeletionFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(HostCallPlanSeeder::class);
    }

    public static function who(): array
    {
        return ['the girl deletes' => ['girl'], 'the boy deletes' => ['boy']];
    }

    #[DataProvider('who')]
    public function test_the_thread_stays_listed_and_read_only_with_removed_messages(string $leaver): void
    {
        $plan = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $boy = $this->member('boy');
        $girl = $this->member('girl', ['host_call_plan_id' => $plan->id]);
        $conversation = ChatConversation::query()->create(['boy_user_id' => $boy->id, 'girl_user_id' => $girl->id]);
        [$gone, $stays] = $leaver === 'girl' ? [$girl, $boy] : [$boy, $girl];
        $theirs = ChatMessage::query()->create(['conversation_id' => $conversation->id, 'sender_id' => $gone->id, 'recipient_id' => $stays->id, 'body' => 'Hello from leaver', 'idempotency_key' => (string) Str::uuid()]);
        $mine = ChatMessage::query()->create(['conversation_id' => $conversation->id, 'sender_id' => $stays->id, 'recipient_id' => $gone->id, 'body' => 'Hello back', 'idempotency_key' => (string) Str::uuid()]);

        $this->deleteAccount($gone);
        Sanctum::actingAs($stays, ['*']);

        $this->getJson('/api/v1/chat/conversations')->assertOk()
            ->assertJsonPath('data.0.id', $conversation->id)
            ->assertJsonPath('data.0.participant.deleted', true)
            ->assertJsonPath('data.0.participant.name', 'Deleted member')
            ->assertJsonPath('data.0.participant.handle', null)
            ->assertJsonPath('data.0.participant.photo', null)
            ->assertJsonPath('data.0.messaging.can_send', false)
            ->assertJsonPath('data.0.messaging.extension', null);
        $this->getJson("/api/v1/chat/conversations/{$conversation->id}")->assertOk()->assertJsonPath('data.participant.deleted', true);

        $messages = collect($this->getJson("/api/v1/chat/conversations/{$conversation->id}/messages")->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($messages[$theirs->id]['removed']);
        $this->assertSame('', $messages[$theirs->id]['body']);
        $this->assertFalse($messages[$mine->id]['removed']);
        $this->assertSame('Hello back', $messages[$mine->id]['body']);
        $this->patchJson("/api/v1/chat/conversations/{$conversation->id}/read")->assertSuccessful();

        $this->postJson("/api/v1/chat/conversations/{$conversation->id}/messages", ['body' => 'Anyone there', 'idempotency_key' => (string) Str::uuid()])->assertForbidden()
            ->assertJsonPath('message', __('errors.chat.member_unavailable'));
        $this->postJson('/api/v1/chat/conversations', ['participant_id' => $gone->id])->assertForbidden()
            ->assertJsonPath('message', __('errors.chat.member_unavailable'));
        if ($leaver === 'girl') {
            $this->postJson("/api/v1/chat/conversations/{$conversation->id}/extensions", ['idempotency_key' => (string) Str::uuid()])->assertForbidden();
        }
        $this->assertSame(2, ChatMessage::query()->count());
    }

    public function test_solicitation_is_refused_and_contact_details_keep_their_message(): void
    {
        $plan = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $boy = $this->member('boy');
        $girl = $this->member('girl', ['host_call_plan_id' => $plan->id]);
        $conversation = ChatConversation::query()->create(['boy_user_id' => $boy->id, 'girl_user_id' => $girl->id]);
        Sanctum::actingAs($girl, ['*']);
        $url = "/api/v1/chat/conversations/{$conversation->id}/messages";

        $this->postJson($url, ['body' => 'paid meetup tonight', 'idempotency_key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonPath('errors.body.0', __('ugc.solicitation'));
        $this->postJson($url, ['body' => 'call me 9876543210', 'idempotency_key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonPath('errors.body.0', __('errors.chat.contact_details_blocked'));
        $this->assertSame(0, ChatMessage::query()->count());
    }
}
