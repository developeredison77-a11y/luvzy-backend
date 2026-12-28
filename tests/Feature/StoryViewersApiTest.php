<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Story;
use App\Models\StoryComment;
use App\Models\StoryView;
use App\Models\User;
use App\Models\UserInteraction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** GET /stories/{story}/viewers: the owner's list of who viewed a story, on the website and mobile surfaces. */
final class StoryViewersApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_owner_sees_viewers_newest_first_with_reaction_or_null(): void
    {
        $owner = $this->member('girl');
        $story = $this->story($owner);
        [$first, $second, $third] = [$this->member('boy'), $this->member('boy'), $this->member('boy')];
        $this->recordView($story, $first, now()->subMinutes(30));
        $this->recordView($story, $second, now()->subMinutes(20));
        $this->recordView($story, $third, now()->subMinutes(10));
        DB::table('story_reactions')->insert(['story_id' => $story->id, 'user_id' => $second->id, 'reaction' => '❤️', 'created_at' => now(), 'updated_at' => now()]);
        // A reaction on someone else's story must not leak in.
        $other = $this->story($owner);
        DB::table('story_reactions')->insert(['story_id' => $other->id, 'user_id' => $third->id, 'reaction' => '🔥', 'created_at' => now(), 'updated_at' => now()]);

        $response = $this->asMember($owner)->getJson("/api/v1/home/stories/{$story->id}/viewers")->assertOk();

        $response->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.data.0.viewer.id', $third->id)
            ->assertJsonPath('data.data.0.reaction', null)
            ->assertJsonPath('data.data.1.viewer.id', $second->id)
            ->assertJsonPath('data.data.1.reaction', '❤️')
            ->assertJsonPath('data.data.1.viewer.name', $second->name)
            ->assertJsonPath('data.data.2.viewer.id', $first->id);
        $this->assertNotNull($response->json('data.data.0.viewed_at'));
        $this->assertSame(['id', 'viewer', 'viewed_at', 'reaction'], array_keys($response->json('data.data.0')));
        $this->assertSame(['id', 'name', 'photo'], array_keys($response->json('data.data.0.viewer')));
        $this->assertStringContainsString('/profiles/'.$third->id.'/photo?v=', (string) $response->json('data.data.0.viewer.photo'));
    }

    public function test_equal_view_times_fall_back_to_newest_row_first_and_pages_hold_twenty(): void
    {
        $owner = $this->member('girl');
        $story = $this->story($owner);
        $at = now()->subHour();
        foreach (range(1, 22) as $i) {
            $this->recordView($story, $this->member('boy'), $at);
        }

        $page1 = $this->asMember($owner)->getJson("/api/v1/home/stories/{$story->id}/viewers")->assertOk();
        $page2 = $this->asMember($owner)->getJson("/api/v1/home/stories/{$story->id}/viewers?page=2")->assertOk();

        $page1->assertJsonPath('data.total', 22)->assertJsonPath('data.per_page', 20)->assertJsonCount(20, 'data.data');
        $page2->assertJsonCount(2, 'data.data');
        $ids = array_merge(array_column($page1->json('data.data'), 'id'), array_column($page2->json('data.data'), 'id'));
        $sorted = $ids;
        rsort($sorted);
        $this->assertSame($sorted, $ids);
    }

    public function test_other_members_get_a_404_and_guests_a_401(): void
    {
        $owner = $this->member('girl');
        $story = $this->story($owner);
        $viewer = $this->member('boy');
        $this->recordView($story, $viewer, now());

        $this->asMember($viewer)->getJson("/api/v1/home/stories/{$story->id}/viewers")->assertNotFound();
        $this->asMember($this->member('girl'))->getJson("/api/v1/home/stories/{$story->id}/viewers")->assertNotFound();
        Auth::forgetGuards();
        $this->getJson("/api/v1/home/stories/{$story->id}/viewers")->assertUnauthorized();
        $this->asMember($owner)->getJson('/api/v1/home/stories/999999/viewers')->assertNotFound();
    }

    public function test_the_owner_blocked_members_and_their_own_view_are_excluded(): void
    {
        $owner = $this->member('girl');
        $story = $this->story($owner);
        [$visible, $blockedByOwner, $blockedOwner] = [$this->member('boy'), $this->member('boy'), $this->member('boy')];
        foreach ([$visible, $blockedByOwner, $blockedOwner, $owner] as $user) {
            $this->recordView($story, $user, now());
        }
        UserInteraction::query()->create(['user_id' => $owner->id, 'target_user_id' => $blockedByOwner->id, 'type' => 'block']);
        UserInteraction::query()->create(['user_id' => $blockedOwner->id, 'target_user_id' => $owner->id, 'type' => 'block']);

        $response = $this->asMember($owner)->getJson("/api/v1/home/stories/{$story->id}/viewers")->assertOk();

        $response->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.viewer.id', $visible->id);
    }

    public function test_viewers_whose_account_is_not_active_are_excluded_from_rows_and_total(): void
    {
        $owner = $this->member('girl');
        $story = $this->story($owner);
        [$active, $suspended, $deactivated, $deleted] = [$this->member('boy'), $this->member('boy'), $this->member('boy'), $this->member('boy')];
        foreach ([$active, $suspended, $deactivated, $deleted] as $user) {
            $this->recordView($story, $user, now());
        }
        $suspended->forceFill(['status' => 'suspended'])->save();
        $deactivated->forceFill(['status' => 'deactivated'])->save();
        // Account deletion suspends the account; the row may later be removed with its views.
        $deleted->forceFill(['status' => 'suspended'])->save();

        $this->asMember($owner)->getJson("/api/v1/home/stories/{$story->id}/viewers")->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.viewer.id', $active->id);
    }

    public function test_an_author_under_18_or_without_a_birth_date_is_refused(): void
    {
        $owner = $this->member('girl');
        $story = $this->story($owner);
        $this->recordView($story, $this->member('boy'), now());

        $owner->profile()->update(['date_of_birth' => now()->subYears(17)->toDateString()]);
        $this->asMember($owner->fresh())->getJson("/api/v1/home/stories/{$story->id}/viewers")->assertForbidden()->assertJsonPath('code', 'age_restricted');

        $owner->profile()->update(['date_of_birth' => null]);
        $this->asMember($owner->fresh())->getJson("/api/v1/home/stories/{$story->id}/viewers")->assertForbidden()->assertJsonPath('code', 'date_of_birth_required');
    }

    public function test_viewers_under_18_or_without_a_birth_date_are_excluded(): void
    {
        $owner = $this->member('girl');
        $story = $this->story($owner);
        [$adult, $blank, $minor] = [$this->member('boy'), $this->member('boy'), $this->member('boy')];
        foreach ([$adult, $blank, $minor] as $user) {
            $this->recordView($story, $user, now());
        }
        $blank->profile()->update(['date_of_birth' => null]);
        $minor->profile()->update(['date_of_birth' => now()->subYears(17)->toDateString()]);

        $response = $this->asMember($owner)->getJson("/api/v1/home/stories/{$story->id}/viewers")->assertOk();

        $response->assertJsonPath('data.total', 1)->assertJsonCount(1, 'data.data');
        $this->assertSame([$adult->id], array_column(array_column($response->json('data.data'), 'viewer'), 'id'));
    }

    public function test_comment_and_reply_authors_carry_a_photo_url_or_null_without_a_query_per_comment(): void
    {
        $owner = $this->member('girl');
        $story = $this->story($owner);
        $viewer = $this->member('boy');
        $noPhoto = $this->member('boy');
        $noPhoto->forceFill(['profile_image_path' => null])->save();
        $parent = $this->comment($story, $viewer, null);
        $this->comment($story, $noPhoto, null);
        $this->comment($story, $noPhoto, $parent);

        $list = $this->asMember($viewer)->getJson("/api/v1/home/stories/{$story->id}/comments")->assertOk();
        $byAuthor = collect($list->json('data.data'))->keyBy('author.id');
        $this->assertStringContainsString('/profiles/'.$viewer->id.'/photo?v=', (string) $byAuthor[$viewer->id]['author']['photo']);
        $this->assertNull($byAuthor[$noPhoto->id]['author']['photo']);
        $replies = $this->asMember($viewer)->getJson("/api/v1/home/stories/{$story->id}/comments/{$parent->id}/replies")->assertOk();
        $this->assertNull($replies->json('data.data.0.author.photo'));
        $created = $this->asMember($viewer)->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => 'Hello'])->assertCreated();
        $this->assertStringContainsString('/profiles/'.$viewer->id.'/photo?v=', (string) $created->json('data.author.photo'));
        $reply = $this->asMember($viewer)->postJson("/api/v1/home/stories/{$story->id}/comments/{$parent->id}/replies", ['body' => 'Hi'])->assertCreated();
        $this->assertStringContainsString('/profiles/'.$viewer->id.'/photo?v=', (string) $reply->json('data.author.photo'));

        $countQueries = function () use ($viewer, $story): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->asMember($viewer)->getJson("/api/v1/home/stories/{$story->id}/comments")->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };
        $few = $countQueries();
        foreach (range(1, 6) as $i) {
            $this->comment($story, $this->member('boy'), null);
        }
        $this->assertSame($few, $countQueries());
    }

    public function test_a_removed_story_answers_404_and_an_unapproved_story_lists_empty(): void
    {
        $owner = $this->member('girl');
        $removed = $this->story($owner, 'removed');
        $pending = $this->story($owner, 'pending');

        $this->asMember($owner)->getJson("/api/v1/home/stories/{$removed->id}/viewers")->assertNotFound();
        $this->asMember($owner)->getJson("/api/v1/home/stories/{$pending->id}/viewers")->assertOk()->assertJsonPath('data.total', 0);
    }

    public function test_the_mobile_surface_serves_the_same_route(): void
    {
        $owner = $this->member('girl');
        $story = $this->story($owner);
        $viewer = $this->member('boy');
        $this->recordView($story, $viewer, now());

        $this->asMember($owner)->getJson("/api/mobile/v1/home/stories/{$story->id}/viewers")
            ->assertOk()->assertJsonPath('data.data.0.viewer.id', $viewer->id);
        $this->asMember($viewer)->getJson("/api/mobile/v1/home/stories/{$story->id}/viewers")->assertNotFound();
    }

    public function test_viewer_rows_load_without_a_query_per_viewer(): void
    {
        $owner = $this->member('girl');
        $story = $this->story($owner);
        $this->recordView($story, $this->member('boy'), now());
        $countQueries = function () use ($owner, $story): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->asMember($owner)->getJson("/api/v1/home/stories/{$story->id}/viewers")->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };
        $countQueries(); // warm-up: per-request caches (story settings) fill on the first call
        $few = $countQueries();

        foreach (range(1, 6) as $i) {
            $this->recordView($story, $this->member('boy'), now());
        }

        $this->assertSame($few, $countQueries());
    }

    public function test_the_row_id_is_the_story_view_id_even_when_the_reaction_row_has_another_id(): void
    {
        $owner = $this->member('girl');
        $story = $this->story($owner);
        $viewer = $this->member('boy');
        // Shift the story_reactions id sequence away from the story_views one.
        $filler = $this->story($owner);
        foreach (range(1, 5) as $i) {
            DB::table('story_reactions')->insert(['story_id' => $filler->id, 'user_id' => $this->member('boy')->id, 'reaction' => '👍', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->recordView($story, $viewer, now());
        DB::table('story_reactions')->insert(['story_id' => $story->id, 'user_id' => $viewer->id, 'reaction' => '❤️', 'created_at' => now(), 'updated_at' => now()]);
        $viewId = (int) StoryView::query()->where('story_id', $story->id)->where('user_id', $viewer->id)->value('id');
        $reactionId = (int) DB::table('story_reactions')->where('story_id', $story->id)->where('user_id', $viewer->id)->value('id');
        $this->assertNotSame($viewId, $reactionId);

        $this->asMember($owner)->getJson("/api/v1/home/stories/{$story->id}/viewers")->assertOk()
            ->assertJsonPath('data.data.0.id', $viewId)->assertJsonPath('data.data.0.reaction', '❤️');
    }

    private function comment(Story $story, User $author, ?StoryComment $parent): StoryComment
    {
        $comment = new StoryComment(['story_id' => $story->id, 'user_id' => $author->id, 'body' => 'Nice']);
        $comment->parent_id = $parent?->id;
        $comment->save();

        return $comment;
    }

    private function story(User $owner, string $status = 'approved'): Story
    {
        return Story::query()->create([
            'user_id' => $owner->id,
            'media_type' => 'image',
            'media_path' => 'website/stories/x.jpg',
            'status' => $status,
            'approved_at' => now()->subHour(),
            'published_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
        ]);
    }

    private function recordView(Story $story, User $user, $at): void
    {
        StoryView::query()->create(['story_id' => $story->id, 'user_id' => $user->id, 'viewed_at' => $at]);
    }

    private function member(string $type): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['status' => 'active', 'is_verified' => true, 'profile_image_path' => 'profiles/x.jpg']);
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    private function asMember(User $user): static
    {
        Auth::forgetGuards();

        return $this->actingAs($user, 'web');
    }
}
