<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CallSession;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** Independent QA for hiding calls from history and for random calls to a client-matched host. HTTP/admin surface only. */
final class QaCallHistoryHideTest extends TestCase
{
    use AdminFinanceFixtures;
    use CallFixtures;
    use RefreshDatabase;

    private const GONE = 'This member is no longer available. Shuffle again to find someone else.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
    }

    private function randomTo(User $caller, User $host, string $key = 'qa-random-000001', string $type = 'video'): TestResponse
    {
        return $this->actingAs($caller)->postJson('/api/v1/calls', ['type' => $type, 'random' => true, 'profile_key' => $this->profileKey($host), 'idempotency_key' => $key]);
    }

    public function test_hiding_on_both_sides_leaves_admin_reports_billing_and_ledger_untouched(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $ledger = WalletLedgerEntry::query()->count();
        $coins = $this->coinBalance($boy);
        $earnings = $this->earningsBalance($girl);
        $this->assertGreaterThan(0, $ledger);

        $this->actingAs($boy)->deleteJson("/api/v1/calls/{$call->id}")->assertOk();
        $this->actingAs($girl)->deleteJson("/api/v1/calls/{$call->id}")->assertOk();
        $this->actingAs($boy)->getJson('/api/v1/calls')->assertJsonCount(0, 'data');
        $this->actingAs($girl)->getJson('/api/v1/calls')->assertJsonCount(0, 'data');

        $this->assertSame($ledger, WalletLedgerEntry::query()->count());
        $this->assertSame($coins, $this->coinBalance($boy));
        $this->assertSame($earnings, $this->earningsBalance($girl));

        $this->loginAs('operations-admin');
        $this->get('/admin/calls')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('calls.data', 1)
            ->where('calls.data.0.id', $call->id)
            ->where('summary.statuses.ended', 1));
        $this->get('/admin/calls/'.$call->id)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Admin/Calls/Show'));
    }

    public function test_hiding_one_of_many_calls_keeps_pagination_totals_consistent(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $ids = [];
        foreach (range(1, 25) as $index) {
            $ids[] = CallSession::query()->create([
                'caller_id' => $boy->id, 'callee_id' => $girl->id, 'type' => 'video', 'status' => 'ended',
                'channel_name' => 'lvz_qa_'.$index, 'idempotency_key' => 'qa-page-'.str_pad((string) $index, 6, '0', STR_PAD_LEFT),
            ])->id;
        }
        $this->actingAs($boy);
        foreach (array_slice($ids, 0, 5) as $id) {
            $this->deleteJson("/api/v1/calls/{$id}")->assertOk();
        }

        $this->getJson('/api/v1/calls?per_page=10&page=1')->assertOk()->assertJsonCount(10, 'data')->assertJsonPath('meta.total', 20)->assertJsonPath('meta.last_page', 2);
        $this->getJson('/api/v1/calls?per_page=10&page=2')->assertOk()->assertJsonCount(10, 'data');
        $this->actingAs($girl)->getJson('/api/v1/calls?per_page=10')->assertOk()->assertJsonPath('meta.total', 25);
    }

    public function test_a_ringing_call_that_timed_out_can_be_hidden_by_either_participant_but_not_before(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl)['call']['id'];

        $this->actingAs($girl)->deleteJson("/api/v1/calls/{$id}")->assertConflict();
        $this->travel(46)->seconds();
        $this->actingAs($girl)->deleteJson("/api/v1/calls/{$id}")->assertOk()->assertJsonPath('data.hidden', true);
        $this->actingAs($boy)->deleteJson("/api/v1/calls/{$id}")->assertOk();

        $row = CallSession::query()->findOrFail($id);
        $this->assertSame('missed', $row->status);
        $this->assertNotNull($row->caller_hidden_at);
        $this->assertNotNull($row->callee_hidden_at);
    }

    public function test_hide_edge_inputs_unauthenticated_unknown_and_non_numeric_ids(): void
    {
        $boy = $this->boy(100);
        $girl = $this->girl();
        $outsider = $this->boy(10);
        $call = CallSession::query()->create(['caller_id' => $boy->id, 'callee_id' => $girl->id, 'type' => 'audio', 'status' => 'ended', 'channel_name' => 'lvz_qa_edge', 'idempotency_key' => 'qa-edge-000001']);

        $this->deleteJson("/api/v1/calls/{$call->id}")->assertUnauthorized();
        $this->actingAs($boy)->deleteJson('/api/v1/calls/999999')->assertNotFound();
        $this->deleteJson('/api/v1/calls/abc')->assertNotFound();
        $this->actingAs($outsider)->deleteJson("/api/v1/calls/{$call->id}")->assertNotFound();
        $this->assertNull($call->fresh()->caller_hidden_at);
        $this->assertNull($call->fresh()->callee_hidden_at);
    }

    public function test_replaying_a_create_key_after_hiding_does_not_create_a_second_call_or_unhide(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $id = $this->startVideoCall($boy, $girl, 'qa-replay-000001')['call']['id'];
        $this->actingAs($boy)->postJson("/api/v1/calls/{$id}/cancel")->assertOk();
        $this->actingAs($boy)->deleteJson("/api/v1/calls/{$id}")->assertOk();

        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'qa-replay-000001']);

        $this->assertSame(1, CallSession::query()->count());
        $this->assertNotNull(CallSession::query()->findOrFail($id)->caller_hidden_at);
        $this->actingAs($boy)->getJson('/api/v1/calls')->assertJsonCount(0, 'data');
    }

    public function test_random_call_to_a_host_blocked_in_either_direction_is_the_shuffle_conflict_and_leaves_no_trace(): void
    {
        $boy = $this->boy(500);
        $blockedByBoy = $this->girl();
        $blockingBoy = $this->girl();
        $this->block($boy, $blockedByBoy);
        $this->block($blockingBoy, $boy);

        $this->randomTo($boy, $blockedByBoy, 'qa-random-000001')->assertConflict()->assertJsonPath('message', self::GONE);
        $this->randomTo($boy, $blockingBoy, 'qa-random-000002')->assertConflict()->assertJsonPath('message', self::GONE);

        $this->assertSame(0, CallSession::query()->count());
        $this->assertSame(500, $this->coinBalance($boy));
    }

    public function test_random_call_to_a_busy_or_offline_or_planless_host_is_the_shuffle_conflict(): void
    {
        $boy = $this->boy(500);
        $otherBoy = $this->boy(500);
        $busy = $this->girl();
        $offline = $this->girl(true, ['presence_status' => 'offline']);
        $answered = $this->answeredCall($otherBoy, $busy);
        $this->assertSame('ongoing', $answered->status);
        $deactivated = $this->girl();
        $ownPlan = HostCallPlan::query()->findOrFail($deactivated->host_call_plan_id)->replicate();
        $ownPlan->forceFill(['slug' => 'qa-deactivated', 'is_active' => false])->save();
        $deactivated->forceFill(['host_call_plan_id' => $ownPlan->id])->save();

        $this->randomTo($boy, $busy, 'qa-random-000001')->assertConflict()->assertJsonPath('message', self::GONE);
        $this->randomTo($boy, $offline, 'qa-random-000002')->assertConflict()->assertJsonPath('message', self::GONE);
        $this->randomTo($boy, $deactivated, 'qa-random-000003')->assertConflict()->assertJsonPath('message', self::GONE);
        $this->assertSame(1, CallSession::query()->count());
    }

    public function test_random_call_when_the_caller_is_already_in_a_call_keeps_the_busy_message_not_the_shuffle_one(): void
    {
        $boy = $this->boy(500);
        $first = $this->girl();
        $second = $this->girl();
        $this->answeredCall($boy, $first, 'video', 'qa-busy-000001');

        $this->randomTo($boy, $second, 'qa-random-000009')->assertConflict()->assertJsonPath('message', 'You are already in a call.');
    }

    public function test_random_call_with_a_valid_key_of_a_minor_or_underage_host_is_never_matched(): void
    {
        $boy = $this->boy(500);
        $minor = $this->girl();
        $minor->profile()->update(['date_of_birth' => now()->subYears(17)->toDateString()]);

        $this->randomTo($boy, $minor)->assertConflict()->assertJsonPath('message', self::GONE);
        $this->assertSame(0, CallSession::query()->count());
    }
}
