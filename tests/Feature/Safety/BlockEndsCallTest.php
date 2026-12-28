<?php

declare(strict_types=1);

namespace Tests\Feature\Safety;

use App\Models\CallSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

final class BlockEndsCallTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
    }

    /** @return array<string, array{bool}> */
    public static function blockers(): array
    {
        return ['caller blocks' => [true], 'host blocks' => [false]];
    }

    #[DataProvider('blockers')]
    public function test_a_full_block_fails_a_ringing_call(bool $callerBlocks): void
    {
        [$boy, $girl] = [$this->boy(200), $this->girl()];
        $id = $this->startVideoCall($boy, $girl)['call']['id'];

        $this->blockViaApi($callerBlocks ? $boy : $girl, $callerBlocks ? $girl : $boy, 'all');

        $call = CallSession::query()->findOrFail($id);
        $this->assertSame(CallSession::STATUS_FAILED, $call->status);
        $this->assertSame('blocked', $call->end_reason);
        $this->assertSame(200, $this->coinBalance($boy));
    }

    #[DataProvider('blockers')]
    public function test_a_full_block_ends_an_ongoing_call_and_settles_it_like_any_end(bool $callerBlocks): void
    {
        [$boy, $girl] = [$this->boy(200), $this->girl()];
        $call = $this->answeredCall($boy, $girl);
        $this->travel(10)->seconds();

        $this->blockViaApi($callerBlocks ? $boy : $girl, $callerBlocks ? $girl : $boy, 'all');

        $call->refresh();
        $this->assertSame(CallSession::STATUS_ENDED, $call->status);
        $this->assertSame('blocked', $call->end_reason);
        $this->assertNotNull($call->ended_at);
        // Cut within the short-call window: refunded, exactly as a hang-up would be.
        $this->assertSame(200, $this->coinBalance($boy));
    }

    public function test_the_interaction_route_block_ends_the_call_too(): void
    {
        [$boy, $girl] = [$this->boy(200), $this->girl()];
        $call = $this->answeredCall($boy, $girl);

        $this->actingAs($boy)->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => 'block', 'active' => true])->assertOk();

        $this->assertSame(CallSession::STATUS_ENDED, $call->refresh()->status);
    }

    public function test_a_messages_only_block_leaves_the_call_alone(): void
    {
        [$boy, $girl] = [$this->boy(200), $this->girl()];
        $call = $this->answeredCall($boy, $girl);

        $this->blockViaApi($girl, $boy, 'chat');

        $this->assertSame(CallSession::STATUS_ONGOING, $call->refresh()->status);
    }

    public function test_a_block_leaves_other_calls_alone(): void
    {
        [$boy, $girl, $bystander] = [$this->boy(200), $this->girl(), $this->boy()];
        $call = $this->answeredCall($boy, $girl);

        $this->blockViaApi($bystander, $girl, 'all');

        $this->assertSame(CallSession::STATUS_ONGOING, $call->refresh()->status);
    }

    private function blockViaApi(User $blocker, User $target, string $scope): void
    {
        $this->actingAs($blocker)->postJson('/api/v1/safety/blocked', ['user_id' => $target->id, 'scope' => $scope])->assertOk();
    }
}
