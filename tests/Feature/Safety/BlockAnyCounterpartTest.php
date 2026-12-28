<?php

declare(strict_types=1);

namespace Tests\Feature\Safety;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

final class BlockAnyCounterpartTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
    }

    public function test_a_member_with_contact_can_be_blocked_whatever_their_state(): void
    {
        $boy = $this->boy();
        $targets = [
            $this->girl(attributes: ['status' => 'suspended']),
            $this->girl(attributes: ['is_verified' => false]),
            $this->girl(attributes: ['explore_visible' => false, 'presence_status' => 'offline']),
        ];

        foreach ($targets as $target) {
            DB::table('chat_conversations')->insert(['boy_user_id' => $boy->id, 'girl_user_id' => $target->id, 'created_at' => now(), 'updated_at' => now()]);
            $this->actingAs($boy)->postJson('/api/v1/safety/blocked', ['user_id' => $target->id, 'scope' => 'all'])
                ->assertOk()->assertJsonPath('blocked', 'all')->assertJsonPath('user_id', $target->id)->assertJsonMissingPath('name');
            $this->assertDatabaseHas('user_interactions', ['user_id' => $boy->id, 'target_user_id' => $target->id, 'type' => 'block']);
        }
    }

    public function test_missing_self_and_same_role_answer_alike_and_write_nothing(): void
    {
        $boy = $this->boy();

        foreach ([999999, $boy->id, $this->boy()->id] as $id) {
            $this->actingAs($boy)->postJson('/api/v1/safety/blocked', ['user_id' => $id, 'scope' => 'all'])
                ->assertOk()->assertJsonPath('blocked', 'all')->assertJsonPath('user_id', $id);
        }
        $this->assertDatabaseCount('user_interactions', 0);
    }

    public function test_a_member_never_met_answers_and_lists_like_a_missing_id(): void
    {
        $boy = $this->boy();
        $unseen = $this->girl(attributes: ['status' => 'suspended']);
        $this->actingAs($boy);

        $bodies = [];
        $lists = [];
        foreach ([999999, $unseen->id] as $id) {
            $body = $this->postJson('/api/v1/safety/blocked', ['user_id' => $id, 'scope' => 'all'])->assertOk()->json();
            $bodies[] = array_diff_key($body, ['user_id' => true]);
            $lists[] = $this->getJson('/api/v1/safety/blocked?include=chat')->assertOk()->json();
        }

        $this->assertSame($bodies[0], $bodies[1]);
        $this->assertSame($lists[0], $lists[1]);
        $this->assertDatabaseCount('user_interactions', 0);
    }

    #[DataProvider('contacts')]
    public function test_each_kind_of_contact_allows_the_block(string $contact): void
    {
        $boy = $this->boy();
        $girl = $this->girl(attributes: ['status' => 'suspended']);
        $stamps = ['created_at' => now(), 'updated_at' => now()];
        if ($contact === 'call') {
            DB::table('call_sessions')->insert(['caller_id' => $girl->id, 'callee_id' => $boy->id, 'type' => 'audio', 'channel_name' => 'test-channel', 'idempotency_key' => 'test-key'] + $stamps);
        } else {
            [$owner, $other] = $contact === 'view' ? [$girl, $boy] : [$boy, $girl];
            $story = DB::table('stories')->insertGetId(['user_id' => $owner->id, 'media_type' => 'image', 'media_path' => 'test.jpg'] + $stamps);
            if ($contact === 'view') {
                DB::table('story_views')->insert(['story_id' => $story, 'user_id' => $other->id]);
            } else {
                DB::table('story_comments')->insert(['story_id' => $story, 'user_id' => $other->id, 'body' => 'Placeholder'] + $stamps);
            }
        }

        $this->actingAs($boy)->postJson('/api/v1/safety/blocked', ['user_id' => $girl->id, 'scope' => 'all'])->assertOk();

        $this->assertDatabaseHas('user_interactions', ['user_id' => $boy->id, 'target_user_id' => $girl->id, 'type' => 'block']);
    }

    public static function contacts(): array
    {
        return ['call' => ['call'], 'viewed her story' => ['view'], 'she commented on mine' => ['comment']];
    }

    public function test_a_member_who_blocked_the_viewer_is_listed_without_details(): void
    {
        $boy = $this->boy();
        $girl = $this->girl();
        DB::table('user_interactions')->insert(['user_id' => $girl->id, 'target_user_id' => $boy->id, 'type' => 'block', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('chat_conversations')->insert(['boy_user_id' => $boy->id, 'girl_user_id' => $girl->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($boy)->postJson('/api/v1/safety/blocked', ['user_id' => $girl->id, 'scope' => 'all'])->assertOk();

        $this->getJson('/api/v1/safety/blocked')->assertOk()
            ->assertJsonPath('data.0.name', 'Member')->assertJsonPath('data.0.age', null)->assertJsonPath('data.0.photo', null);
    }

    public function test_a_host_without_a_city_offered_by_random_match_can_be_blocked_from_the_match_screen(): void
    {
        $boy = $this->boy();
        $first = $this->girl();
        $second = $this->girl();
        DB::table('user_profiles')->whereIn('user_id', [$first->id, $second->id])->update(['city' => null]);

        $this->actingAs($boy)->postJson('/api/v1/safety/blocked', ['user_id' => $first->id, 'scope' => 'all'])->assertOk();
        $this->postJson('/api/v1/safety/blocked', ['user_id' => $second->id, 'scope' => 'chat'])->assertOk();

        $this->assertDatabaseHas('user_interactions', ['user_id' => $boy->id, 'target_user_id' => $first->id, 'type' => 'block']);
        $this->assertDatabaseHas('user_interactions', ['user_id' => $boy->id, 'target_user_id' => $second->id, 'type' => 'chat_block']);
    }

    public function test_a_member_can_block_back_and_the_answer_does_not_reveal_their_block(): void
    {
        $boy = $this->boy();
        $blocked = $this->girl();
        $open = $this->girl();
        DB::table('user_interactions')->insert(['user_id' => $blocked->id, 'target_user_id' => $boy->id, 'type' => 'block', 'created_at' => now(), 'updated_at' => now()]);

        $bodies = [];
        foreach ([$blocked, $open] as $girl) {
            $bodies[] = $this->actingAs($boy)->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => 'block', 'active' => true])
                ->assertOk()->assertJsonPath('active', true)->json();
            $this->assertDatabaseHas('user_interactions', ['user_id' => $boy->id, 'target_user_id' => $girl->id, 'type' => 'block']);
        }
        $this->assertSame($bodies[0], $bodies[1]);
    }

    public function test_a_pending_girl_never_met_answers_404_on_the_interaction_path_like_a_missing_id(): void
    {
        $boy = $this->boy();
        $pending = $this->girl(attributes: ['is_verified' => false]);

        foreach ([999999, $pending->id] as $id) {
            $this->actingAs($boy)->putJson("/api/v1/home/interactions/{$id}", ['type' => 'block', 'active' => true])->assertNotFound();
        }
        $this->assertDatabaseCount('user_interactions', 0);
    }
}
