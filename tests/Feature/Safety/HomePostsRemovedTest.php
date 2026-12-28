<?php

declare(strict_types=1);

namespace Tests\Feature\Safety;

use App\Models\CommunityPost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

final class HomePostsRemovedTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
    }

    public function test_posting_is_gone_and_home_keeps_an_empty_posts_key(): void
    {
        [$boy, $girl] = [$this->boy(), $this->girl()];
        CommunityPost::query()->create(['user_id' => $girl->id, 'body' => 'Old post']);

        $this->actingAs($boy)->postJson('/api/v1/home/posts', ['body' => 'New'])->assertNotFound();
        $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('posts', []);
        $this->assertDatabaseCount('community_posts', 1);
    }
}
