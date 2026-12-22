<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\Story;
use App\Models\StoryComment;
use App\Models\StorySetting;
use App\Models\User;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Admin story moderation tells open member pages to refresh (owner + the opposite profile type), right after it commits. */
final class AdminStoryRealtimeUpdatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_hiding_and_showing_a_story_notifies_its_owner_and_its_audience(): void
    {
        [$owner, $story] = $this->girlStory();
        $this->loginAdmin('content-moderator');
        Event::fake([MemberPageUpdated::class]);

        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => true])->assertRedirect();
        $this->assertStoryUpdateSent($owner);

        Event::fake([MemberPageUpdated::class]);
        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => false])->assertRedirect();
        $this->assertStoryUpdateSent($owner);
    }

    public function test_repeating_the_current_visibility_sends_nothing(): void
    {
        [, $story] = $this->girlStory();
        $this->loginAdmin('content-moderator');
        Event::fake([MemberPageUpdated::class]);

        $this->patch("/admin/stories/{$story->id}/visibility", ['hidden' => false])->assertRedirect();

        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    public function test_deleting_a_story_and_removing_a_comment_notify_members(): void
    {
        [$owner, $story] = $this->girlStory();
        $comment = StoryComment::query()->create(['story_id' => $story->id, 'user_id' => $this->member('boy')->id, 'body' => 'Hello there']);
        $this->loginAdmin('content-moderator');

        Event::fake([MemberPageUpdated::class]);
        $this->delete("/admin/stories/{$story->id}/comments/{$comment->id}", ['reason' => 'Breaks the community rules'])->assertRedirect();
        $this->assertStoryUpdateSent($owner);

        Event::fake([MemberPageUpdated::class]);
        $this->delete("/admin/stories/{$story->id}", ['reason' => 'Breaks the community rules'])->assertRedirect();
        $this->assertStoryUpdateSent($owner);
    }

    public function test_moderation_decisions_on_a_pending_story_notify_members(): void
    {
        [$owner, $story] = $this->girlStory(['status' => 'pending', 'approved_at' => null, 'published_at' => null]);
        $this->loginAdmin('content-moderator');
        Event::fake([MemberPageUpdated::class]);

        $this->patch("/admin/stories/{$story->id}/status", ['status' => 'approved', 'reason' => 'Looks fine to publish'])->assertRedirect();

        $this->assertStoryUpdateSent($owner);
    }

    public function test_a_failed_moderation_action_sends_nothing(): void
    {
        [, $story] = $this->girlStory();
        $this->loginAdmin('content-moderator');
        Event::fake([MemberPageUpdated::class]);

        // An approved story cannot be approved again.
        $this->patch("/admin/stories/{$story->id}/status", ['status' => 'approved', 'reason' => 'Looks fine to publish'])->assertSessionHasErrors('status');

        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    public function test_saving_story_settings_tells_every_member_page_to_refresh(): void
    {
        $this->loginAdmin('super-admin');
        Event::fake([MemberPageUpdated::class]);
        $settings = StorySetting::current()->only([
            'enabled', 'media_review_required', 'expiration_days', 'max_image_size_kb', 'max_video_size_kb',
            'max_video_duration_seconds', 'daily_submission_limit', 'comments_enabled', 'reactions_enabled',
        ]);

        $this->put('/admin/stories/settings', [...$settings, 'comments_enabled' => false, 'reactions_enabled' => false])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertFalse(StorySetting::current()->comments_enabled);
        foreach (['boy', 'girl'] as $audience) {
            Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === 0
                && $event->audienceRole === $audience
                && in_array('stories', $event->resources, true));
        }
    }

    public function test_invalid_story_settings_send_nothing(): void
    {
        $this->loginAdmin('super-admin');
        Event::fake([MemberPageUpdated::class]);

        $this->put('/admin/stories/settings', ['expiration_days' => 0])->assertSessionHasErrors();

        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    public function test_the_settings_event_is_broadcast_immediately_not_queued(): void
    {
        $this->assertTrue((new MemberPageUpdated(0, ['stories'], 'boy', true))->shouldBroadcastNow());
        $this->assertFalse((new MemberPageUpdated(0, ['stories'], 'boy'))->shouldBroadcastNow());

        $this->loginAdmin('super-admin');
        Queue::fake();
        $settings = StorySetting::current()->only([
            'enabled', 'media_review_required', 'expiration_days', 'max_image_size_kb', 'max_video_size_kb',
            'max_video_duration_seconds', 'daily_submission_limit', 'comments_enabled', 'reactions_enabled',
        ]);

        $this->put('/admin/stories/settings', [...$settings, 'reactions_enabled' => false])->assertRedirect()->assertSessionHasNoErrors();

        Queue::assertNotPushed(BroadcastEvent::class);
    }

    public function test_a_stale_mfa_check_leaves_the_settings_unchanged_and_sends_nothing(): void
    {
        $this->loginAdmin('super-admin');
        config(['admin.mfa.enforced' => true]);
        Event::fake([MemberPageUpdated::class]);
        $settings = StorySetting::current()->only([
            'enabled', 'media_review_required', 'expiration_days', 'max_image_size_kb', 'max_video_size_kb',
            'max_video_duration_seconds', 'daily_submission_limit', 'comments_enabled', 'reactions_enabled',
        ]);

        $response = $this->put('/admin/stories/settings', [...$settings, 'enabled' => false]);

        $this->assertContains($response->getStatusCode(), [302, 303, 423]);
        $this->assertSame($settings, StorySetting::current()->only(array_keys($settings)));
        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    private function assertStoryUpdateSent(User $owner): void
    {
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $owner->id
            && $event->audienceRole === null
            && in_array('stories', $event->resources, true));
        // The owner is a girl, so boys are the story's audience.
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === 0
            && $event->audienceRole === 'boy'
            && in_array('stories', $event->resources, true));
        Event::assertNotDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->audienceRole === 'girl');
    }

    /** @return array{User, Story} */
    private function girlStory(array $overrides = []): array
    {
        $owner = $this->member('girl');
        $story = Story::query()->create(array_merge([
            'user_id' => $owner->id,
            'media_type' => 'image',
            'media_path' => UploadedFile::fake()->image('story.jpg')->store('website/stories', 'local'),
            'status' => 'approved',
            'approved_at' => now()->subHour(),
            'published_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
        ], $overrides));

        return [$owner, $story];
    }

    private function member(string $type): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['status' => 'active', 'is_verified' => true]);
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    private function loginAdmin(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Story Admin',
            'email' => $roleSlug.'@story-realtime.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
