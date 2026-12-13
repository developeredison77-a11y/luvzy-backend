<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\CommunityPost;
use App\Models\Interest;
use App\Models\Story;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A suspended or unverified member disappears from every listing the opposite role can reach, boys and girls alike. */
final class RemovedMemberVisibilityTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, string}> */
    public static function removals(): array
    {
        return [
            'boy suspended' => ['boy', 'suspended'],
            'boy unverified' => ['boy', 'unverified'],
            'girl suspended' => ['girl', 'suspended'],
            'girl unverified' => ['girl', 'unverified'],
        ];
    }

    #[DataProvider('removals')]
    public function test_a_removed_member_vanishes_from_every_listing_of_the_opposite_role(string $targetType, string $removal): void
    {
        Storage::fake('local');
        $viewerType = $targetType === 'boy' ? 'girl' : 'boy';
        $viewer = $this->member($viewerType);
        $target = $this->member($targetType);
        $control = $this->member($targetType);
        $target->forceFill(['profile_image_path' => UploadedFile::fake()->image('p.jpg')->store('website/profile-photos', 'local')])->save();

        DB::table('user_interactions')->insert(['user_id' => $viewer->id, 'target_user_id' => $target->id, 'type' => 'like', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_interactions')->insert(['user_id' => $target->id, 'target_user_id' => $viewer->id, 'type' => 'like', 'created_at' => now(), 'updated_at' => now()]);
        $conversation = ChatConversation::query()->create([
            'boy_user_id' => $targetType === 'boy' ? $target->id : $viewer->id,
            'girl_user_id' => $targetType === 'girl' ? $target->id : $viewer->id,
        ]);
        ChatMessage::query()->create(['conversation_id' => $conversation->id, 'sender_id' => $target->id, 'recipient_id' => $viewer->id, 'body' => 'hello', 'idempotency_key' => 'removed-member-0001']);
        $story = Story::query()->create([
            'user_id' => $target->id, 'media_type' => 'image', 'media_path' => UploadedFile::fake()->image('s.jpg')->store('website/stories', 'local'),
            'status' => 'approved', 'approved_at' => now()->subHour(), 'published_at' => now()->subHour(), 'expires_at' => now()->addDay(),
        ]);

        // The target expressed interest in the viewer (listed to the viewer as an interested person) and posted to the community.
        Interest::query()->create(['user_id' => $target->id, 'target_user_id' => $viewer->id]);
        $post = CommunityPost::query()->create(['user_id' => $target->id, 'body' => 'Hello community']);

        // Conversations and stories carry their own row ids, so they get dedicated checks below instead of the member-id loop.
        $lists = [
            '/api/v1/home' => ['people', 'interested_people'],
            '/api/v1/home/explore?per_page=50' => ['data'],
            '/api/v1/home/active-profiles' => ['data'],
            '/api/v1/home/favorites' => ['data'],
            '/api/v1/home/likes-received' => ['data'],
        ];

        // Fixture sanity: before removal the target is reachable through the endpoints that carry a member id.
        $this->actingAsMember($viewer);
        foreach (['/api/v1/home/explore?per_page=50', '/api/v1/home/active-profiles', '/api/v1/home/favorites', '/api/v1/home/likes-received'] as $uri) {
            $this->assertContains($target->id, $this->memberIds($this->getJson($uri)->assertOk()->json('data')), "before removal: {$uri}");
        }
        $home = $this->getJson('/api/v1/home')->assertOk()->json();
        $this->assertContains($target->id, $this->memberIds($home['people']));
        $this->assertContains($target->id, $this->memberIds($home['interested_people']), 'before removal: interested_people');
        $this->assertContains($post->id, array_column($home['posts'], 'id'), 'before removal: posts');
        $this->assertContains($target->id, array_column(array_column($this->getJson('/api/v1/chat/conversations')->assertOk()->json('data'), 'participant'), 'id'));
        $this->assertContains($story->id, array_column($this->getJson('/api/v1/home/stories')->assertOk()->json('data'), 'id'));
        $this->getJson('/api/v1/home/profiles/'.$target->id)->assertOk();
        $this->get('/api/v1/home/profiles/'.$target->id.'/photo')->assertOk();

        if ($removal === 'suspended') {
            $target->forceFill(['status' => 'suspended'])->save();
        } else {
            $target->forceFill(['is_verified' => false])->save();
        }

        $this->actingAsMember($viewer);
        foreach ($lists as $uri => $keys) {
            $json = $this->getJson($uri)->assertOk()->json();
            foreach ($keys as $key) {
                $this->assertNotContains($target->id, $this->memberIds($json[$key] ?? []), "{$uri} [{$key}] still lists the removed member");
            }
        }
        $this->assertNotContains($post->id, array_column($this->getJson('/api/v1/home')->json('posts'), 'id'), 'posts still lists the removed member');
        $conversations = $this->getJson('/api/v1/chat/conversations')->json('data');
        $this->assertNotContains($target->id, array_column(array_column($conversations, 'participant'), 'id'));
        $this->assertNotContains($story->id, array_column($this->getJson('/api/v1/home/stories')->json('data'), 'id'));

        // A member who was not removed stays listed.
        $this->assertContains($control->id, $this->memberIds($this->getJson('/api/v1/home/explore?per_page=50')->assertOk()->json('data')));

        $this->getJson('/api/v1/home/profiles/'.$target->id)->assertNotFound();
        $this->get('/api/v1/home/profiles/'.$target->id.'/photo')->assertNotFound();
    }

    /** @param array<int, mixed> $rows @return list<int> */
    private function memberIds(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['id'])) {
                $ids[] = (int) $row['id'];
            }
        }

        return $ids;
    }

    private function actingAsMember(User $user): static
    {
        Auth::forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function member(string $type): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create([
            'status' => 'active', 'is_verified' => true, 'presence_status' => 'online', 'last_seen_at' => now(), 'chat_enabled' => true,
        ]);
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }
}
