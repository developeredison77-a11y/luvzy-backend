<?php

declare(strict_types=1);

namespace Tests\Feature\Safety;

use App\Models\StoryComment;
use App\Models\UserInteraction;
use App\Models\UserReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class StoryCommentReportTest extends TestCase
{
    use RefreshDatabase;
    use ReportTestSupport;

    public function test_a_comment_report_keeps_a_snapshot_and_each_comment_is_its_own_report(): void
    {
        $girl = $this->member('girl');
        $boy = $this->member('boy');
        $story = $this->liveStory($girl);
        $first = StoryComment::query()->create(['story_id' => $story->id, 'user_id' => $boy->id, 'body' => 'Placeholder comment one']);
        $second = StoryComment::query()->create(['story_id' => $story->id, 'user_id' => $boy->id, 'body' => 'Placeholder comment two']);
        $report = fn (int $comment) => $this->actingAs($girl)->postJson('/api/v1/safety/reports', [
            'user_id' => $boy->id, 'category' => 'harassment', 'story_comment_id' => $comment,
        ]);

        $report($first->id)->assertCreated();
        $report($first->id)->assertOk()->assertJsonPath('duplicate', true);
        $report($second->id)->assertCreated();

        $first->delete();
        $saved = UserReport::query()->where('source_reference_id', $first->id)->sole();
        $this->assertSame('story_comment', $saved->source);
        $this->assertSame('Placeholder comment one', $saved->content_snapshot);
        $this->assertSame('normal', $saved->priority);
    }

    public function test_the_comment_must_be_by_the_reported_member_on_a_story_the_reporter_can_see(): void
    {
        $girl = $this->member('girl');
        $boy = $this->member('boy');
        $other = $this->member('boy');
        $story = $this->liveStory($girl);
        $comment = StoryComment::query()->create(['story_id' => $story->id, 'user_id' => $boy->id, 'body' => 'Placeholder comment']);

        $this->actingAs($girl)->postJson('/api/v1/safety/reports', ['user_id' => $other->id, 'category' => 'spam', 'story_comment_id' => $comment->id])
            ->assertUnprocessable()->assertJsonValidationErrors('story_comment_id');

        $viewer = $this->member('boy');
        UserInteraction::query()->create(['user_id' => $girl->id, 'target_user_id' => $viewer->id, 'type' => 'block']);
        $this->actingAs($viewer)->postJson('/api/v1/safety/reports', ['user_id' => $boy->id, 'category' => 'spam', 'story_comment_id' => $comment->id])
            ->assertUnprocessable()->assertJsonValidationErrors('story_comment_id');
        $this->assertDatabaseCount('user_reports', 0);
    }
}
