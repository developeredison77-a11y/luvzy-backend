<?php

declare(strict_types=1);

namespace Tests\Feature\Safety;

use App\Models\StoryReport;
use App\Models\UserReport;
use App\Services\Stories\StoryPurger;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class SensitiveStoryReportTest extends TestCase
{
    use RefreshDatabase;
    use ReportTestSupport;

    public function test_a_sensitive_story_report_is_restricted_and_creates_one_linked_report(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $girl = $this->member('girl');
        $boy = $this->member('boy');
        $story = $this->liveStory($girl);
        $send = fn () => $this->actingAs($boy)->postJson("/api/v1/home/stories/{$story->id}/reports", ['category' => 'child_exploitation']);

        $send()->assertCreated();
        $send()->assertOk()->assertJsonPath('duplicate', true);

        $storyReport = StoryReport::query()->sole();
        $this->assertTrue($storyReport->is_sensitive);
        $this->assertSame('urgent', $storyReport->priority);
        // Protected by being open, not by a legal hold.
        $this->assertFalse($storyReport->legal_hold);
        $this->assertFalse(UserReport::query()->sole()->legal_hold);
        $this->assertNotNull($story->fresh()->hidden_at);
        $this->assertFalse(app(StoryPurger::class)->purge($story, evenIfProtected: true));
        $linked = UserReport::query()->sole();
        $this->assertTrue($linked->is_sensitive);
        $this->assertSame(['story', $story->id, $girl->id, $boy->id], [$linked->source, $linked->source_reference_id, $linked->reported_user_id, $linked->reporter_user_id]);

        $this->actingAsAdmin($this->admin('super-admin'));
        $this->get('/admin/story-reports')->assertOk()->assertInertia(fn ($page) => $page
            ->where('reports.total', 0)
            ->where('analytics.summary.openReports', 0)
            ->where('navigationCounts.storyReports', 0));
        $this->get('/admin/story-reports/'.$storyReport->id)->assertNotFound();
        $this->get('/admin/stories/'.$story->id)->assertOk()->assertInertia(fn ($page) => $page->where('story.reportsCount', 0));
    }

    public function test_an_ordinary_story_report_creates_no_member_report(): void
    {
        $story = $this->liveStory($this->member('girl'));

        $this->actingAs($this->member('boy'))->postJson("/api/v1/home/stories/{$story->id}/reports", ['category' => 'serious_safety'])->assertCreated();

        $this->assertSame('urgent', StoryReport::query()->sole()->priority);
        $this->assertFalse(StoryReport::query()->sole()->legal_hold);
        $this->assertDatabaseCount('user_reports', 0);
    }

    public function test_user_details_never_show_or_count_sensitive_reports_even_to_a_super_admin(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $girl = $this->member('girl');
        $boy = $this->member('boy');
        $this->actingAs($boy)->postJson("/api/v1/home/stories/{$this->liveStory($girl)->id}/reports", ['category' => 'csam'])->assertCreated();
        $this->actingAs($boy)->postJson("/api/v1/home/stories/{$this->liveStory($girl)->id}/reports", ['category' => 'spam'])->assertCreated();
        $this->actingAsAdmin($this->admin('super-admin'));

        $this->get('/admin/users/'.$girl->id)->assertOk()->assertInertia(fn ($page) => $page
            ->where('details.reports.against', 0)
            ->where('details.reports.openAgainst', 0)
            ->has('details.reports.recent', 0));
        $this->get('/admin/users/'.$boy->id)->assertOk()->assertInertia(fn ($page) => $page
            ->where('details.reports.made', 0)
            ->where('details.reports.storyReportsMade', 1)
            ->has('details.reports.recent', 0));
        $this->getJson('/admin/users/'.$girl->id.'/listings/reports')->assertOk()->assertJsonPath('data', []);
    }
}
