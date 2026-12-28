<?php

declare(strict_types=1);

namespace Tests\Feature\Safety;

use App\Models\CallSession;
use App\Services\Safety\UserBlockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** Both orders of a block against call create and accept. Real row locking is MySQL-only; this checks the outcomes. */
final class BlockCallRaceTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
    }

    public function test_block_then_create_is_refused(): void
    {
        [$boy, $girl] = [$this->boy(200), $this->girl()];
        app(UserBlockService::class)->add($girl->id, $boy->id);

        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000001'])
            ->assertNotFound();
        $this->assertSame(0, CallSession::query()->count());
    }

    public function test_create_then_block_ends_the_call_and_accept_is_refused(): void
    {
        [$boy, $girl] = [$this->boy(200), $this->girl()];
        $id = $this->startVideoCall($boy, $girl)['call']['id'];

        app(UserBlockService::class)->add($girl->id, $boy->id);

        $this->assertSame(CallSession::STATUS_FAILED, CallSession::query()->findOrFail($id)->status);
        $this->actingAs($girl)->postJson("/api/v1/calls/{$id}/accept")->assertStatus(409);
        $this->assertSame(200, $this->coinBalance($boy));
    }

    public function test_a_block_inside_an_outer_transaction_ends_the_call_after_commit(): void
    {
        [$boy, $girl] = [$this->boy(200), $this->girl()];
        $call = $this->answeredCall($boy, $girl);

        DB::transaction(function () use ($boy, $girl, $call): void {
            DB::table('users')->whereIn('id', [$boy->id, $girl->id])->orderBy('id')->lockForUpdate()->get(['id']);
            app(UserBlockService::class)->add($boy->id, $girl->id);
            $this->assertSame(CallSession::STATUS_ONGOING, $call->fresh()->status);
        });

        $this->assertSame(CallSession::STATUS_ENDED, $call->fresh()->status);
    }
}
