<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use App\Services\Calls\CallService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** Call-flow defects: the streak reset is a guarded side rule, late reads and accepts are not misses, the accept reply survives gift-data problems. */
final class CallFlowDefectsTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    private int $keys = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->bootCallFixtures();
    }

    public function test_a_failing_streak_reset_does_not_undo_the_accept(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $girl->forceFill(['missed_call_streak' => 2, 'missed_call_streak_callers' => [901, 902]])->save();
        $id = $this->startVideoCall($boy, $girl, $this->key())['call']['id'];
        $this->failQueriesMatching('/^update .*missed_call_streak/is');

        $this->actingAs($girl->fresh())->postJson("/api/v1/calls/{$id}/accept")->assertOk()->assertJsonPath('data.call.status', 'ongoing');

        $this->assertSame(CallSession::STATUS_ONGOING, CallSession::query()->findOrFail($id)->status);
    }

    public function test_a_failing_streak_reset_does_not_undo_going_online(): void
    {
        $girl = $this->girl();
        $girl->forceFill(['presence_status' => 'offline', 'missed_call_streak' => 2, 'missed_call_streak_callers' => [901, 902]])->save();
        $this->failQueriesMatching('/^update .*missed_call_streak/is');

        $this->actingAs($girl->fresh())->patchJson('/api/v1/home/presence', ['online' => true])->assertOk()->assertJsonPath('online', true);

        $this->assertSame('online', $girl->fresh()->presence_status);
    }

    public function test_a_late_accept_is_refused_but_does_not_count_as_a_miss(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $girl->forceFill(['missed_call_streak' => 2, 'missed_call_streak_callers' => [901, 902]])->save();
        $id = $this->startVideoCall($boy, $girl, $this->key())['call']['id'];
        $this->travel(46)->seconds();

        $this->actingAs($girl->fresh())->postJson("/api/v1/calls/{$id}/accept")->assertStatus(409);

        $this->assertSame(CallSession::STATUS_MISSED, CallSession::query()->findOrFail($id)->status);
        $girl = $girl->fresh();
        $this->assertSame('online', $girl->presence_status);
        $this->assertSame(2, $girl->missed_call_streak);
    }

    public function test_the_callee_reading_an_expired_call_does_not_count_it(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $girl->forceFill(['missed_call_streak' => 2, 'missed_call_streak_callers' => [901, 902]])->save();
        $id = $this->startVideoCall($boy, $girl, $this->key())['call']['id'];
        $this->travel(46)->seconds();

        $this->actingAs($girl->fresh())->getJson("/api/v1/calls/{$id}")->assertOk()->assertJsonPath('data.call.status', 'missed');

        $girl = $girl->fresh();
        $this->assertSame('online', $girl->presence_status);
        $this->assertSame(2, $girl->missed_call_streak);
    }

    public function test_the_callees_passive_incoming_poll_still_counts_an_ignored_ring(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $girl->forceFill(['missed_call_streak' => 2, 'missed_call_streak_callers' => [901, 902]])->save();
        $id = $this->startVideoCall($boy, $girl, $this->key())['call']['id'];
        $this->travel(46)->seconds();

        $this->actingAs($girl->fresh())->getJson('/api/v1/calls/incoming')->assertOk()->assertJsonPath('data', null);

        $this->assertSame(CallSession::STATUS_MISSED, CallSession::query()->findOrFail($id)->status);
        // She ignored it with the app open: the 3rd ignored ring sets her offline.
        $this->assertSame(0, $girl->fresh()->missed_call_streak);
        $this->assertSame('offline', $girl->fresh()->presence_status);
    }

    public function test_the_sweeper_and_the_callers_poll_still_count_a_ring_out(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $girl->forceFill(['missed_call_streak' => 1, 'missed_call_streak_callers' => [901]])->save();
        $id = $this->startVideoCall($boy, $girl, $this->key())['call']['id'];
        $this->travel(46)->seconds();
        $this->actingAs($boy)->getJson("/api/v1/calls/{$id}")->assertOk()->assertJsonPath('data.call.status', 'missed');
        $this->assertSame(2, $girl->fresh()->missed_call_streak);

        $this->startVideoCall($this->boy(1000), $girl, $this->key());
        $this->travel(46)->seconds();
        app(CallService::class)->sweep();

        $this->assertSame('offline', $girl->fresh()->presence_status);
    }

    public function test_a_gift_data_failure_does_not_turn_a_committed_accept_into_a_500(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl, $this->key())['call']['id'];
        $this->failQueriesMatching('/call_gift_requests/i');

        $response = $this->actingAs($girl->fresh())->postJson("/api/v1/calls/{$id}/accept")->assertOk();

        $response->assertJsonPath('data.call.status', 'ongoing')->assertJsonPath('data.call.gift_options', null)->assertJsonPath('data.call.gift_request', null);
        $this->assertSame(CallSession::STATUS_ONGOING, CallSession::query()->findOrFail($id)->status);
    }

    public function test_a_repeat_accept_returns_the_ongoing_call_again(): void
    {
        $boy = $this->boy(1000);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl, $this->key())['call']['id'];

        $this->actingAs($girl->fresh())->postJson("/api/v1/calls/{$id}/accept")->assertOk();
        $this->actingAs($girl->fresh())->postJson("/api/v1/calls/{$id}/accept")->assertOk()->assertJsonPath('data.call.status', 'ongoing');
        $this->assertSame(1, (int) CallSession::query()->findOrFail($id)->billed_minutes);
    }

    /** Makes every matching SQL statement throw before it runs. */
    private function failQueriesMatching(string $pattern): void
    {
        DB::beforeExecuting(function (string $sql) use ($pattern): void {
            if (preg_match($pattern, $sql) === 1) {
                throw new RuntimeException('simulated failure');
            }
        });
    }

    private function key(): string
    {
        return 'call-flow-'.str_pad((string) ++$this->keys, 6, '0', STR_PAD_LEFT);
    }
}
