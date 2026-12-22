<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\CallHistoryClear;
use App\Models\CallSession;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

/** "Clear call history": a per-member watermark that hides finished calls from the member's own list only. */
final class CallHistoryClearTest extends TestCase
{
    use AdminFinanceFixtures;
    use CallFixtures;
    use RefreshDatabase;

    private const URL = '/api/v1/calls/history/clear';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
    }

    /** @return list<int> ids of finished calls, oldest first */
    private function endedCalls(User $boy, User $girl, int $count): array
    {
        $ids = [];
        foreach (range(1, $count) as $index) {
            $ids[] = $this->callSession($boy, $girl, ['idempotency_key' => 'clear-key-'.$boy->id.'-'.$girl->id.'-'.str_pad((string) $index, 4, '0', STR_PAD_LEFT)])->id;
        }

        return $ids;
    }

    public function test_it_hides_only_finished_calls_up_to_the_watermark_and_keeps_active_ones(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $other = $this->girl();
        [$old1, $old2] = $this->endedCalls($boy, $girl, 2);
        $ringing = $this->startVideoCall($boy, $other, 'ringing-key-000001')['call']['id'];
        $newer = $this->callSession($boy, $girl)->id;

        $response = $this->actingAs($boy)->postJson(self::URL, ['up_to_id' => $newer])->assertOk()
            ->assertJsonPath('data.cleared', true)
            ->assertJsonPath('data.cleared_through_id', $ringing - 1)
            ->assertJsonStructure(['data' => ['cleared_through_id', 'cleared'], 'toast' => ['title', 'message']]);
        $this->assertSame('Call history cleared', $response->json('toast.title'));

        $ids = collect($this->getJson('/api/v1/calls')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$ringing, $newer], $ids);
        $this->assertNotContains($old1, $ids);
        $this->assertNotContains($old2, $ids);
    }

    public function test_a_huge_up_to_id_is_clamped_so_a_later_call_is_visible(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $this->endedCalls($boy, $girl, 2);

        $max = CallSession::query()->max('id');
        $this->actingAs($boy)->postJson(self::URL, ['up_to_id' => 2_000_000_000])->assertOk()->assertJsonPath('data.cleared_through_id', $max);
        $this->getJson('/api/v1/calls')->assertOk()->assertJsonCount(0, 'data');

        $later = $this->callSession($boy, $girl);
        $this->getJson('/api/v1/calls')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $later->id);
    }

    public function test_the_other_participant_is_unaffected(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $this->endedCalls($boy, $girl, 3);

        $this->actingAs($boy)->postJson(self::URL, ['up_to_id' => 999999])->assertOk();

        $this->getJson('/api/v1/calls')->assertJsonCount(0, 'data');
        $this->actingAs($girl)->getJson('/api/v1/calls')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('meta.total', 3);
        $this->assertDatabaseMissing('call_history_clears', ['user_id' => $girl->id]);
    }

    public function test_a_lower_up_to_id_never_lowers_the_watermark_and_repeats_are_idempotent(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $ids = $this->endedCalls($boy, $girl, 4);

        $this->actingAs($boy)->postJson(self::URL, ['up_to_id' => $ids[3]])->assertOk()->assertJsonPath('data.cleared_through_id', $ids[3]);
        $this->postJson(self::URL, ['up_to_id' => $ids[0]])->assertOk()->assertJsonPath('data.cleared_through_id', $ids[3]);
        $this->postJson(self::URL, ['up_to_id' => $ids[3]])->assertOk()->assertJsonPath('data.cleared_through_id', $ids[3]);

        $this->assertSame(1, CallHistoryClear::query()->count());
        $this->assertSame($ids[3], (int) CallHistoryClear::query()->whereKey($boy->id)->value('cleared_through_call_id'));
    }

    public function test_a_member_without_calls_gets_zero_and_the_first_clear_can_be_partial(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();

        $this->actingAs($boy)->postJson(self::URL, ['up_to_id' => 50])->assertOk()->assertJsonPath('data.cleared_through_id', 0);

        $ids = $this->endedCalls($boy, $girl, 3);
        $this->postJson(self::URL, ['up_to_id' => $ids[1]])->assertOk()->assertJsonPath('data.cleared_through_id', $ids[1]);
        $this->getJson('/api/v1/calls')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ids[2]);
    }

    public function test_pagination_totals_follow_the_watermark(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $ids = $this->endedCalls($boy, $girl, 25);

        $this->actingAs($boy)->postJson(self::URL, ['up_to_id' => $ids[4]])->assertOk();

        $this->getJson('/api/v1/calls?per_page=10&page=1')->assertOk()->assertJsonCount(10, 'data')->assertJsonPath('meta.total', 20)->assertJsonPath('meta.last_page', 2);
        $this->getJson('/api/v1/calls?per_page=10&page=2')->assertOk()->assertJsonCount(10, 'data');
    }

    public function test_a_cleared_call_can_still_be_opened_by_id(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        [$id] = $this->endedCalls($boy, $girl, 1);

        $this->actingAs($boy)->postJson(self::URL, ['up_to_id' => $id])->assertOk();

        $this->getJson('/api/v1/calls')->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/calls/{$id}")->assertOk()->assertJsonPath('data.call.id', $id);
    }

    public function test_money_call_rows_and_admin_pages_are_untouched(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $boy = $this->boy(500);
        $girl = $this->girl();
        $call = $this->answeredCall($boy, $girl);
        $this->actingAs($boy)->postJson("/api/v1/calls/{$call->id}/end")->assertOk();
        $ledger = WalletLedgerEntry::query()->count();
        $coins = $this->coinBalance($boy);
        $earnings = $this->earningsBalance($girl);
        $before = DB::table('call_sessions')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
        $this->assertGreaterThan(0, $ledger);

        $this->postJson(self::URL, ['up_to_id' => $call->id])->assertOk()->assertJsonPath('data.cleared_through_id', $call->id);

        $this->assertSame($ledger, WalletLedgerEntry::query()->count());
        $this->assertSame($coins, $this->coinBalance($boy));
        $this->assertSame($earnings, $this->earningsBalance($girl));
        $this->assertSame($before, DB::table('call_sessions')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all());

        $this->loginAs('operations-admin');
        $this->get('/admin/calls')->assertOk()->assertInertia(fn (Assert $page) => $page->has('calls.data', 1)->where('calls.data.0.id', $call->id));
    }

    public function test_the_route_is_throttled_to_five_a_minute(): void
    {
        $boy = $this->boy(10);
        $this->actingAs($boy);

        foreach (range(1, 5) as $ignored) {
            $this->postJson(self::URL, ['up_to_id' => 1])->assertOk();
        }
        $this->postJson(self::URL, ['up_to_id' => 1])->assertStatus(429);
    }

    public function test_up_to_id_is_validated_and_the_route_needs_a_login(): void
    {
        $this->postJson(self::URL, ['up_to_id' => 1])->assertUnauthorized();

        $this->actingAs($this->boy(10));
        $this->postJson(self::URL, [])->assertStatus(422)->assertJsonValidationErrors(['up_to_id']);
        $this->postJson(self::URL, ['up_to_id' => 0])->assertStatus(422)->assertJsonValidationErrors(['up_to_id']);
        $this->postJson(self::URL, ['up_to_id' => 'abc'])->assertStatus(422)->assertJsonValidationErrors(['up_to_id']);
    }

    public function test_the_mobile_twin_works(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        $ids = $this->endedCalls($boy, $girl, 2);

        $this->actingAs($boy)->postJson('/api/mobile/v1/calls/history/clear', ['up_to_id' => $ids[1]])->assertOk()
            ->assertJsonPath('data.cleared_through_id', $ids[1])->assertJsonPath('data.cleared', true);
        $this->getJson('/api/mobile/v1/calls')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_only_the_actor_gets_a_calls_refresh_hint(): void
    {
        $boy = $this->boy(500);
        $girl = $this->girl();
        [$id] = $this->endedCalls($boy, $girl, 1);
        Event::fake([MemberPageUpdated::class]);

        $this->actingAs($boy)->postJson(self::URL, ['up_to_id' => $id])->assertOk();

        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $boy->id && $event->resources === ['calls']);
        Event::assertNotDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $girl->id);
        Event::assertDispatchedTimes(MemberPageUpdated::class, 1);
    }
}
