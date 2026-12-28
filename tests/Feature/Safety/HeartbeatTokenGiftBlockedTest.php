<?php

declare(strict_types=1);

namespace Tests\Feature\Safety;

use App\Models\CallGift;
use App\Models\CallGiftRequest;
use App\Models\CallSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** A block row written without the call-ending step (the backstop) is still honoured by the in-call routes. */
final class HeartbeatTokenGiftBlockedTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
    }

    public function test_heartbeat_on_a_blocked_pair_returns_the_ended_call(): void
    {
        [$boy, $girl] = [$this->boy(200), $this->girl()];
        $call = $this->answeredCall($boy, $girl);
        $this->block($girl, $boy);

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/heartbeat")->assertOk()
            ->assertJsonPath('data.call.status', CallSession::STATUS_ENDED)
            ->assertJsonPath('data.call.end_reason', 'blocked');
    }

    public function test_token_and_gift_routes_refuse_a_blocked_pair(): void
    {
        [$boy, $girl] = [$this->boy(500), $this->girl()];
        $call = $this->answeredCall($boy, $girl);
        $gift = $this->giftFor(50);
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/gift-requests", ['gift_id' => $gift->id])
            ->assertSuccessful();
        $requestId = CallGiftRequest::query()->value('id');
        $this->travel(2)->seconds();
        $this->block($boy, $girl);
        $balance = $this->coinBalance($boy);
        $message = __('errors.calls.connection_unavailable');

        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/token")->assertForbidden()->assertJsonPath('message', $message);
        $this->postJson("/api/v1/calls/{$call->id}/gifts", ['gift_id' => $gift->id, 'idempotency_key' => 'gift-key-00000001'])
            ->assertForbidden()->assertJsonPath('message', $message);
        $this->postJson("/api/v1/calls/{$call->id}/gift-requests/{$requestId}/accept", ['idempotency_key' => 'gift-key-00000002'])
            ->assertForbidden()->assertJsonPath('message', $message);
        $this->actingAs($girl)->postJson("/api/v1/calls/{$call->id}/gift-requests", ['gift_id' => $gift->id])
            ->assertForbidden()->assertJsonPath('message', $message);

        $this->assertSame($balance, $this->coinBalance($boy));
        $this->assertSame(0, CallGift::query()->count());
    }
}
