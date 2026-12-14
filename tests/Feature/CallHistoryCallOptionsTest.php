<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

final class CallHistoryCallOptionsTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
    }

    public function test_a_boy_sees_the_types_his_past_host_currently_accepts(): void
    {
        $boy = $this->boy(200);
        $girl = $this->girl();
        $this->startVideoCall($boy, $girl);

        $this->actingAs($boy)->getJson('/api/v1/calls')->assertOk()
            ->assertJsonPath('data.0.peer.id', $girl->id)
            ->assertJsonPath('data.0.peer.call_options', ['audio' => true, 'video' => true]);
    }

    public function test_each_switch_turns_only_its_own_type_off_and_ignores_presence(): void
    {
        $boy = $this->boy(200);
        $girl = $this->girl();
        $this->startVideoCall($boy, $girl);

        $girl->forceFill(['video_call_enabled' => false, 'presence_status' => 'offline'])->save();
        $this->actingAs($boy)->getJson('/api/v1/calls')->assertJsonPath('data.0.peer.call_options', ['audio' => true, 'video' => false]);

        $girl->forceFill(['video_call_enabled' => true, 'audio_call_enabled' => false])->save();
        $this->getJson('/api/v1/calls')->assertJsonPath('data.0.peer.call_options', ['audio' => false, 'video' => true]);

        $girl->forceFill(['video_call_enabled' => false])->save();
        $this->getJson('/api/v1/calls')->assertJsonPath('data.0.peer.call_options', ['audio' => false, 'video' => false]);
    }

    public function test_a_girl_viewer_and_non_history_payloads_carry_no_call_options(): void
    {
        $boy = $this->boy(200);
        $girl = $this->girl();
        $call = $this->startVideoCall($boy, $girl)['call'];

        $this->actingAs($girl)->getJson('/api/v1/calls')->assertOk()
            ->assertJsonPath('data.0.peer.id', $boy->id)
            ->assertJsonPath('data.0.peer.call_options', null);
        $this->assertArrayNotHasKey('call_options', $this->actingAs($boy)->getJson('/api/v1/calls/'.$call['id'])->json('data.call.peer'));
        $this->assertArrayNotHasKey('call_options', $call['peer']);
    }

    public function test_a_block_in_either_direction_removes_both_types(): void
    {
        $boy = $this->boy(200);
        $girl = $this->girl();
        $other = $this->girl();
        $this->pastCall($boy, $girl, 'call-key-000001');
        $this->pastCall($boy, $other, 'call-key-000002');
        $this->block($girl, $boy);

        $rows = collect($this->actingAs($boy)->getJson('/api/v1/calls')->assertOk()->json('data'))->keyBy('peer.id');
        $this->assertSame(['audio' => false, 'video' => false], $rows[$girl->id]['peer']['call_options']);
        $this->assertSame(['audio' => true, 'video' => true], $rows[$other->id]['peer']['call_options']);

        $this->block($boy, $other);
        $rows = collect($this->getJson('/api/v1/calls')->json('data'))->keyBy('peer.id');
        $this->assertSame(['audio' => false, 'video' => false], $rows[$other->id]['peer']['call_options']);
    }

    public function test_a_paid_host_without_an_active_plan_offers_nothing_but_a_free_host_does(): void
    {
        $boy = $this->boy(200);
        $paid = $this->girl();
        $free = $this->girl(false);
        $this->pastCall($boy, $paid, 'call-key-000001');
        $this->pastCall($boy, $free, 'call-key-000002');
        $paid->hostCallPlan->forceFill(['is_active' => false])->save();

        $rows = collect($this->actingAs($boy)->getJson('/api/v1/calls')->assertOk()->json('data'))->keyBy('peer.id');
        $this->assertSame(['audio' => false, 'video' => false], $rows[$paid->id]['peer']['call_options']);
        $this->assertSame(['audio' => true, 'video' => true], $rows[$free->id]['peer']['call_options']);
    }

    public function test_a_host_who_must_accept_terms_or_is_ineligible_offers_nothing(): void
    {
        $boy = $this->boy(200);
        $locked = $this->girl(false);
        $banned = $this->girl(false);
        $this->pastCall($boy, $locked, 'call-key-000001');
        $this->pastCall($boy, $banned, 'call-key-000002');
        DB::table('user_agreement_acceptances')->where('user_id', $locked->id)->delete();
        $banned->forceFill(['status' => 'suspended'])->save();

        $rows = collect($this->actingAs($boy)->getJson('/api/v1/calls')->assertOk()->json('data'))->keyBy('peer.id');
        $this->assertSame(['audio' => false, 'video' => false], $rows[$locked->id]['peer']['call_options']);
        $this->assertSame(['audio' => false, 'video' => false], $rows[$banned->id]['peer']['call_options']);
    }

    public function test_history_runs_one_block_query_for_the_whole_page(): void
    {
        $boy = $this->boy(2000);
        foreach (range(1, 6) as $i) {
            $this->pastCall($boy, $this->girl(), 'call-key-1000'.$i);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($boy)->getJson('/api/v1/calls')->assertOk()->assertJsonCount(6, 'data');
        $blockQueries = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'user_interactions'))->count();
        $this->assertSame(1, $blockQueries);
    }

    public function test_mobile_route_returns_the_same_shape(): void
    {
        $boy = $this->boy(200);
        $this->startVideoCall($boy, $this->girl());

        $this->actingAs($boy)->getJson('/api/mobile/v1/calls')->assertOk()
            ->assertJsonPath('data.0.peer.call_options', ['audio' => true, 'video' => true]);
    }

    /** A finished (cancelled) call, so one boy can have several rows in his history. */
    private function pastCall(User $boy, User $girl, string $key): void
    {
        $id = $this->startVideoCall($boy, $girl, $key)['call']['id'];
        $this->actingAs($boy)->postJson('/api/v1/calls/'.$id.'/cancel')->assertOk();
    }
}
