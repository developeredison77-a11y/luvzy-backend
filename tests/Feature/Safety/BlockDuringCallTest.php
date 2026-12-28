<?php

declare(strict_types=1);

namespace Tests\Feature\Safety;

use App\Models\CallSession;
use App\Models\ChatConversation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** A block made through the API during a running call ends it and leaves no way to reconnect. */
final class BlockDuringCallTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
    }

    public function test_nothing_reconnects_a_pair_after_a_block_during_a_call(): void
    {
        [$boy, $girl] = [$this->boy(500), $this->girl()];
        $call = $this->answeredCall($boy, $girl);
        $conversation = ChatConversation::query()->create(['boy_user_id' => $boy->id, 'girl_user_id' => $girl->id]);
        $gift = $this->giftFor(50);

        $this->actingAs($girl)->postJson('/api/v1/safety/blocked', ['user_id' => $boy->id, 'scope' => 'all'])->assertOk();
        $this->assertSame(CallSession::STATUS_ENDED, $call->refresh()->status);
        $balance = $this->coinBalance($boy);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()
            ->assertJsonPath('data.call.status', CallSession::STATUS_ENDED)
            ->assertJsonPath('data.call.end_reason', 'blocked');
        $this->postJson("/api/v1/calls/{$call->id}/token")->assertForbidden();
        $this->postJson("/api/v1/calls/{$call->id}/gifts", ['gift_id' => $gift->id, 'idempotency_key' => 'gift-key-00000009'])->assertForbidden();
        $this->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000002'])->assertNotFound();
        $this->postJson('/api/v1/calls/random-match', ['type' => 'video'])->assertStatus(409);
        $this->assertGreaterThanOrEqual(400, $this->postJson("/api/v1/chat/conversations/{$conversation->id}/messages", ['body' => 'Hello', 'idempotency_key' => 'msg-key-000001'])->status());
        $this->assertDatabaseCount('chat_messages', 0);
        $this->assertSame(1, CallSession::query()->count());
        $this->assertSame($balance, $this->coinBalance($boy));
    }

    public function test_bio_with_a_phone_number_is_refused(): void
    {
        $boy = $this->boy();

        $this->actingAs($boy)->patchJson('/api/v1/home/profile', [
            'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Mysuru', 'bio' => 'call me on 98765 43210',
        ])->assertUnprocessable()->assertJsonValidationErrors('bio');
    }
}
