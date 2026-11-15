<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\Story;
use App\Models\StoryReport;
use App\Models\User;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class AdminStoryReportsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_report_queue_filters_metadata_and_detail_shows_reporter_description(): void
    {
        $this->loginAs('content-moderator');
        $report = $this->makeReport(['category' => 'harassment', 'description' => 'Private reporter submitted narrative.']);
        $this->makeReport(['category' => 'spam', 'description' => 'Another private narrative.']);

        $this->get('/admin/story-reports?search=harassment&status=open&sort=priority&direction=asc')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/StoryReports/Index')
                ->where('reports.total', 1)
                ->where('reports.data.0.id', $report->id)
                ->missing('reports.data.0.description')
                ->missing('reports.data.0.reporterUserId'));

        $this->get('/admin/story-reports/'.$report->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/StoryReports/Show')
                ->where('report.description', 'Private reporter submitted narrative.')
                ->where('report.reportedUserId', $report->story->user_id)
                ->where('report.reportedUserName', $report->story->user->name)
                ->where('can.viewUsers', true)
                ->where('can.viewStories', true));
    }

    public function test_report_description_is_available_to_report_reviewers_without_an_evidence_prompt(): void
    {
        $this->loginAs('operations-admin');
        $report = $this->makeReport(['description' => 'Sensitive report evidence that must remain hidden.']);

        $this->get('/admin/story-reports/'.$report->id)->assertInertia(fn ($page) => $page
            ->component('Admin/StoryReports/Show')
            ->where('report.description', 'Sensitive report evidence that must remain hidden.')
            ->where('report.reportedUserName', $report->story->user->name)
            ->where('can.viewUsers', true)
            ->where('can.viewStories', false));
        $this->get('/admin/stories/'.$report->story_id)->assertForbidden();
        $this->post('/admin/story-reports/'.$report->id.'/evidence', [])->assertNotFound();
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'story_reports.evidence_accessed')->count());
    }

    public function test_status_transitions_require_reason_and_create_history_and_audit(): void
    {
        $admin = $this->loginAs('content-moderator');
        $report = $this->makeReport();
        $this->patch('/admin/story-reports/'.$report->id.'/status', ['status' => 'resolved', 'reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame('open', $report->fresh()->status);

        $this->patch('/admin/story-reports/'.$report->id.'/status', [
            'status' => 'under_review',
            'reason' => 'Moderator started a review of this report.',
        ])->assertRedirect();
        $this->assertDatabaseHas('story_report_status_histories', [
            'story_report_id' => $report->id,
            'admin_user_id' => $admin->id,
            'from_status' => 'open',
            'to_status' => 'under_review',
        ]);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $admin->id,
            'action' => 'story_reports.status_changed',
            'subject_id' => (string) $report->id,
        ]);
        $this->patch('/admin/story-reports/'.$report->id.'/status', [
            'status' => 'open',
            'reason' => 'Returning this case to the open queue for follow-up.',
        ])->assertRedirect();
        $this->assertSame('open', $report->fresh()->status);
    }

    public function test_report_route_permission_and_filters_are_enforced(): void
    {
        $this->loginAs('analytics-viewer');
        $this->get('/admin/story-reports')->assertForbidden();
        $report = $this->makeReport(['description' => 'Restricted report details.']);
        $this->get('/admin/story-reports/'.$report->id)->assertForbidden();

        $this->post('/admin/logout');
        $this->loginAs('content-moderator');
        $this->get('/admin/story-reports?sort=description')->assertSessionHasErrors('sort');
        $this->get('/admin/story-reports?from='.now()->subDays(400)->toDateString().'&to='.now()->toDateString())->assertSessionHasErrors('to');
    }

    private function makeReport(array $attributes = []): StoryReport
    {
        $story = Story::query()->create(['user_id' => User::factory()->create()->id, 'media_type' => 'image']);

        return StoryReport::query()->create(array_merge([
            'story_id' => $story->id,
            'reporter_user_id' => User::factory()->create()->id,
            'category' => 'safety_concern',
            'description' => null,
            'status' => 'open',
            'priority' => 'normal',
        ], $attributes));
    }

    private function loginAs(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Story Report Reviewer',
            'email' => $roleSlug.'@story-reports.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
