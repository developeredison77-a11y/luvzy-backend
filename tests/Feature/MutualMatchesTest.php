<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class MutualMatchesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_like_back_is_a_match_and_both_members_are_told_once(): void
    {
        $boy = $this->member('boy', 'Arjun');
        $girl = $this->member('girl', 'Meera');

        Sanctum::actingAs($boy);
        $this->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => 'interest', 'active' => true])->assertOk();
        $this->assertSame(['New interest'], $this->titles($girl));
        $this->assertSame([], $this->titles($boy));

        // She likes him back: it is a match. Both get "You are both interested" and no plain "New like" is added.
        Sanctum::actingAs($girl);
        $this->putJson("/api/v1/home/interactions/{$boy->id}", ['type' => 'like', 'active' => true])->assertOk();
        $this->assertSame(['New interest', 'You are both interested'], $this->titles($girl));
        $this->assertSame(['You are both interested'], $this->titles($boy));
        $boyMatch = DB::table('user_notifications')->where('user_id', $boy->id)->first();
        $this->assertSame('profile.match', $boyMatch->type);
        $this->assertSame('You and Meera are both interested in each other. Say hello.', $boyMatch->message);
        $this->assertSame(['actor_id' => $girl->id], json_decode($boyMatch->data, true));

        // In the inbox the match is in the Matches tab.
        Sanctum::actingAs($boy);
        $this->getJson('/api/v1/notifications?category=matches')->assertOk()->assertJsonPath('data.0.type', 'profile.match');

        // Undoing and redoing the like while the match notification is unread does not repeat it.
        Sanctum::actingAs($girl);
        $this->putJson("/api/v1/home/interactions/{$boy->id}", ['type' => 'like', 'active' => false])->assertOk();
        $this->putJson("/api/v1/home/interactions/{$boy->id}", ['type' => 'like', 'active' => true])->assertOk();
        $this->assertSame(['You are both interested'], $this->titles($boy));
    }

    public function test_matches_list_only_people_who_like_each_other_while_favorites_list_everyone_you_liked(): void
    {
        $boy = $this->member('boy', 'Arjun');
        $mutual = $this->member('girl', 'Mutual Meera');
        $oneWay = $this->member('girl', 'One Way Tara');
        $likesMeOnly = $this->member('girl', 'Admirer Diya');
        DB::table('interests')->insert([
            ['user_id' => $boy->id, 'target_user_id' => $mutual->id, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $boy->id, 'target_user_id' => $oneWay->id, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('user_interactions')->insert([
            ['user_id' => $mutual->id, 'target_user_id' => $boy->id, 'type' => 'like', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $likesMeOnly->id, 'target_user_id' => $boy->id, 'type' => 'like', 'created_at' => now(), 'updated_at' => now()],
        ]);

        Sanctum::actingAs($boy);
        $mutualNames = collect($this->getJson('/api/v1/home/explore?mutual_only=1&per_page=24')->assertOk()->json('data'))->pluck('name')->all();
        $this->assertSame(['Mutual Meera'], $mutualNames);

        $likedNames = collect($this->getJson('/api/v1/home/explore?favorites_only=1&per_page=24')->assertOk()->json('data'))->pluck('name')->sort()->values()->all();
        $this->assertSame(['Mutual Meera', 'One Way Tara'], $likedNames);
    }

    public function test_a_block_ends_the_match_list_entry(): void
    {
        $boy = $this->member('boy', 'Arjun');
        $girl = $this->member('girl', 'Meera');
        DB::table('interests')->insert(['user_id' => $boy->id, 'target_user_id' => $girl->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_interactions')->insert([
            ['user_id' => $girl->id, 'target_user_id' => $boy->id, 'type' => 'like', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $girl->id, 'target_user_id' => $boy->id, 'type' => 'block', 'created_at' => now(), 'updated_at' => now()],
        ]);

        Sanctum::actingAs($boy);
        $this->getJson('/api/v1/home/explore?mutual_only=1')->assertOk()->assertJsonPath('meta.total', 0);
    }

    /** @return list<string> */
    private function titles(User $user): array
    {
        return DB::table('user_notifications')->where('user_id', $user->id)->orderBy('id')->pluck('title')->all();
    }

    private function member(string $type, string $name): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['name' => $name]);
        $user->forceFill(['status' => 'active', 'is_verified' => true, 'presence_status' => 'online'])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);

        return $user->refresh();
    }
}
