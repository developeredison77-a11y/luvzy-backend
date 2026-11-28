<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\Story;
use App\Models\User;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class AdminStoryModerationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_moderator_can_filter_metadata_and_privately_preview_story_media(): void
    {
        Storage::fake('local');
        $this->loginAs('content-moderator');
        Storage::disk('local')->put('website/stories/moderation-preview.jpg', 'private media bytes');
        $story = Story::query()->create([
            'user_id' => User::factory()->create()->id,
            'media_type' => 'image',
            'media_size_bytes' => 1200,
            'media_path' => 'website/stories/moderation-preview.jpg',
            'status' => 'active',
            'expires_at' => now()->addDay(),
        ]);
        Story::query()->create([
            'user_id' => User::factory()->create()->id,
            'media_type' => 'video',
            'status' => 'removed',
        ]);
        Story::query()->create([
            'user_id' => User::factory()->create()->id,
            'media_type' => 'image',
            'status' => 'active',
            'expires_at' => now()->subDay(),
        ]);

        $this->get('/admin/stories?status=active')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Stories/Index')
                ->where('stories.total', 1)
                ->where('stories.data.0.id', $story->id)
                ->missing('stories.data.0.media_url'));

        $this->get('/admin/stories/'.$story->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Stories/Show')
                ->where('timezone', config('app.timezone'))
                ->where('story.mediaType', 'image')
                ->where('story.mediaUrl', route('admin.stories.media', ['story' => $story->id]))
                ->missing('story.content'));
        $this->get(route('admin.stories.media', ['story' => $story->id]))->assertOk();

        $this->get('/admin/stories?sort=media_type&direction=desc&per_page=10')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.sort', 'media_type')
                ->where('filters.direction', 'desc')
                ->where('stories.data.0.mediaType', 'video'));

        $this->get('/admin/stories?sort=media_type&direction=asc&per_page=10')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.direction', 'asc')
                ->where('stories.data.0.mediaType', 'image'));

        $this->get('/admin/stories?sort=status&direction=asc&per_page=10')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('stories.data.0.status', 'approved')
                ->where('stories.data.1.status', 'expired')
                ->where('stories.data.2.status', 'removed'));
    }

    public function test_story_analytics_aggregate_real_status_and_media_type_records(): void
    {
        $this->loginAs('content-moderator');
        $userId = User::factory()->create()->id;
        $now = now();

        Story::query()->forceCreate(['user_id' => $userId, 'media_type' => 'image', 'status' => 'active', 'expires_at' => $now->copy()->addDay(), 'created_at' => $now->copy()->subDays(2), 'updated_at' => $now]);
        Story::query()->forceCreate(['user_id' => $userId, 'media_type' => 'video', 'status' => 'removed', 'created_at' => $now->copy()->subDay(), 'updated_at' => $now]);
        Story::query()->forceCreate(['user_id' => $userId, 'media_type' => 'image', 'status' => 'active', 'expires_at' => $now->copy()->subHour(), 'created_at' => $now->copy()->subDay(), 'updated_at' => $now]);
        Story::query()->forceCreate(['user_id' => $userId, 'media_type' => 'gif', 'status' => 'removed', 'created_at' => $now->copy()->subDays(40), 'updated_at' => $now]);

        $this->get('/admin/stories?from='.$now->copy()->subDays(13)->toDateString().'&to='.$now->toDateString())
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('analytics.summary.activeStories', 1)
                ->where('analytics.summary.expiredStories', 1)
                ->where('analytics.summary.removedStories', 1)
                ->where('analytics.statusDistribution.0.status', 'pending')
                ->where('analytics.statusDistribution.0.count', 0)
                ->where('analytics.statusDistribution.1.status', 'approved')
                ->where('analytics.statusDistribution.1.count', 1)
                ->where('analytics.statusDistribution.2.status', 'rejected')
                ->where('analytics.statusDistribution.2.count', 0)
                ->where('analytics.mediaTypes.0.mediaType', 'image')
                ->where('analytics.mediaTypes.0.count', 2)
                ->where('analytics.mediaTypes.1.mediaType', 'video')
                ->where('analytics.mediaTypes.1.count', 1)
                ->where('analytics.mediaTypes', fn ($segments): bool => $segments->pluck('mediaType')->all() === ['image', 'video'])
                ->where('analytics.trend', function ($trend) use ($now): bool {
                    $counts = $trend->pluck('stories', 'date');

                    return $counts->get($now->copy()->subDays(2)->toDateString()) === 1
                        && $counts->get($now->copy()->subDay()->toDateString()) === 2
                        && $counts->sum() === 3;
                }));
    }

    public function test_story_removal_requires_reason_and_records_immutable_history_and_audit(): void
    {
        Storage::fake('local');
        $admin = $this->loginAs('content-moderator');
        Storage::disk('local')->put('website/stories/remove-this.jpg', 'private media');
        $story = Story::query()->create(['user_id' => User::factory()->create()->id, 'media_type' => 'image', 'media_path' => 'website/stories/remove-this.jpg']);

        $this->patch('/admin/stories/'.$story->id.'/status', ['status' => 'removed', 'reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame('active', $story->fresh()->status);

        $this->patch('/admin/stories/'.$story->id.'/status', [
            'status' => 'removed',
            'reason' => 'Story violates the approved content policy for public posts.',
        ])->assertRedirect();

        $this->assertSame('removed', $story->fresh()->status);
        $this->assertNull($story->fresh()->media_path);
        Storage::disk('local')->assertMissing('website/stories/remove-this.jpg');
        $this->assertDatabaseHas('story_status_histories', [
            'story_id' => $story->id,
            'admin_user_id' => $admin->id,
            'from_status' => 'active',
            'to_status' => 'removed',
        ]);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $admin->id,
            'action' => 'stories.removed',
            'subject_id' => (string) $story->id,
        ]);
        $this->patch('/admin/stories/'.$story->id.'/status', [
            'status' => 'removed',
            'reason' => 'Duplicate request must not create another transition.',
        ])->assertSessionHasErrors('status');
        $this->assertDatabaseCount('story_status_histories', 1);
    }

    public function test_story_moderation_route_requires_permission_and_filters_are_allowlisted(): void
    {
        $this->loginAs('analytics-viewer');
        $this->get('/admin/stories')->assertForbidden();

        $this->post('/admin/logout');
        $this->loginAs('content-moderator');
        $this->get('/admin/stories?search='.str_repeat('x', 121))->assertSessionHasErrors('search');
        $this->get('/admin/stories?sort=media_url')->assertSessionHasErrors('sort');
        $this->get('/admin/stories?from='.now()->subDays(400)->toDateString().'&to='.now()->toDateString())->assertSessionHasErrors('to');
    }

    private function loginAs(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Story Moderator',
            'email' => $roleSlug.'@stories.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
