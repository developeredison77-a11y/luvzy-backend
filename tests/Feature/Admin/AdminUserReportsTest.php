<?php

namespace Tests\Feature\Admin;

use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\UserReport;
use App\Models\UserReportMessage;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminUserReportsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_report_queue_is_paginated_and_details_are_available_to_report_moderators(): void
    {
        $this->loginAs('content-moderator');
        $target = User::factory()->create(['name' => 'Private Target']);
        $report = UserReport::query()->create([
            'reported_user_id' => $target->id,
            'category' => 'harassment',
            'description' => 'Private report narrative',
            'priority' => 'high',
        ]);
        UserReport::query()->create(['category' => 'spam', 'status' => 'resolved', 'priority' => 'low']);

        $this->get('/admin/reports?status=open&priority=high&search=harassment&per_page=10')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Reports/Index')
                ->where('reports.total', 1)
                ->where('reports.data.0.id', $report->id)
                ->missing('reports.data.0.description')
                ->where('analytics.summary.matchingReports', 1));

        $this->get('/admin/reports/'.$report->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Reports/Show')
                ->where('report.description', 'Private report narrative')
                ->where('report.reportedUserName', 'Private Target')
                ->where('can.viewUsers', true)
                ->where('report.reportedUserId', $target->id));
        $this->post('/admin/reports/'.$report->id.'/identity', [])->assertNotFound();
    }

    public function test_report_description_and_target_name_are_visible_without_a_purpose_prompt(): void
    {
        $this->loginAs('super-admin');
        $target = User::factory()->create(['name' => 'Evidence Target']);
        $report = UserReport::query()->create([
            'reported_user_id' => $target->id,
            'category' => 'safety',
            'description' => '<script>alert(1)</script> report text',
        ]);

        $this->get('/admin/reports/'.$report->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('report.description', '<script>alert(1)</script> report text')
                ->where('report.reportedUserName', 'Evidence Target')
                ->where('can.viewUsers', true));

        $this->post('/admin/reports/'.$report->id.'/evidence', [])->assertNotFound();
    }

    public function test_report_reviewer_without_user_access_sees_name_without_a_user_detail_link_permission(): void
    {
        $role = AdminRole::query()->create(['name' => 'Report Reviewer', 'slug' => 'report-review-only']);
        $role->permissions()->attach(AdminPermission::query()->whereIn('slug', ['dashboard.view', 'reports.review'])->pluck('id'));
        $admin = AdminUser::query()->create([
            'name' => 'Limited Reviewer',
            'email' => 'limited-reviewer@example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
            'is_active' => true,
        ]);
        $admin->roles()->attach($role->id);
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        $target = User::factory()->create(['name' => 'Visible Target']);
        $report = UserReport::query()->create(['reported_user_id' => $target->id, 'category' => 'harassment']);

        $this->get('/admin/reports/'.$report->id)->assertOk()->assertInertia(fn ($page) => $page
            ->where('report.reportedUserName', 'Visible Target')
            ->where('can.viewUsers', false));
    }

    public function test_report_transition_requires_reason_and_records_immutable_history_and_audit(): void
    {
        $admin = $this->loginAs('content-moderator');
        $report = UserReport::query()->create(['category' => 'spam']);

        $this->patch('/admin/reports/'.$report->id.'/status', ['status' => 'under_review', 'reason' => 'short'])
            ->assertSessionHasErrors('reason');
        $this->assertSame('open', $report->fresh()->status);

        $this->patch('/admin/reports/'.$report->id.'/status', [
            'status' => 'under_review',
            'reason' => 'Assigned for review after initial policy triage.',
        ])->assertRedirect();

        $this->assertSame('under_review', $report->fresh()->status);
        $this->assertDatabaseHas('user_report_status_histories', [
            'user_report_id' => $report->id,
            'admin_user_id' => $admin->id,
            'from_status' => 'open',
            'to_status' => 'under_review',
        ]);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_user_id' => $admin->id,
            'action' => 'reports.status_changed',
            'subject_id' => (string) $report->id,
        ]);

        $this->patch('/admin/reports/'.$report->id.'/status', [
            'status' => 'resolved',
            'reason' => 'Review confirmed the report outcome and closed the case.',
        ])->assertRedirect();

        $this->patch('/admin/reports/'.$report->id.'/status', [
            'status' => 'open',
            'reason' => 'Attempt to reopen a closed report without an appeal.',
        ])->assertSessionHasErrors('status');
    }

    public function test_reported_chat_messages_are_listed_on_show_and_counted_on_index(): void
    {
        $this->loginAs('content-moderator');
        $sender = User::factory()->create(['name' => 'Chat Sender']);
        $withMessages = UserReport::query()->create(['reported_user_id' => $sender->id, 'category' => 'harassment', 'priority' => 'high']);
        $plain = UserReport::query()->create(['reported_user_id' => $sender->id, 'category' => 'spam']);
        foreach ([[1, '<b>first</b> message'], [2, 'second message']] as [$n, $body]) {
            UserReportMessage::query()->create([
                'user_report_id' => $withMessages->id, 'conversation_id' => 42, 'sender_id' => $sender->id,
                'body_snapshot' => $body, 'sent_at' => now()->subMinutes(10 - $n),
            ]);
        }

        $this->get('/admin/reports')->assertOk()->assertInertia(fn ($page) => $page
            ->where('reports.data', fn ($rows) => collect($rows)->pluck('messageCount', 'id')->sortKeys()->all() === [$withMessages->id => 2, $plain->id => 0]));

        $this->get('/admin/reports/'.$withMessages->id)->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/Reports/Show')
            ->has('report.messages', 2)
            ->where('report.messages.0.senderName', 'Chat Sender')
            ->where('report.messages.0.conversationId', 42)
            ->where('report.messages.0.body', '<b>first</b> message')
            ->where('report.messages.1.body', 'second message'));
        $this->get('/admin/reports/'.$plain->id)->assertOk()->assertInertia(fn ($page) => $page->has('report.messages', 0));
    }

    public function test_reported_messages_require_the_reports_review_permission(): void
    {
        $this->loginAs('analytics-viewer');
        $report = UserReport::query()->create(['category' => 'spam']);
        UserReportMessage::query()->create(['user_report_id' => $report->id, 'conversation_id' => 1, 'sender_id' => 1, 'body_snapshot' => 'secret text']);

        $this->get('/admin/reports')->assertForbidden();
        $this->get('/admin/reports/'.$report->id)->assertForbidden();
    }

    public function test_report_permissions_and_filter_allowlists_are_enforced(): void
    {
        $this->loginAs('analytics-viewer');
        $this->get('/admin/reports')->assertForbidden();
        $report = UserReport::query()->create(['category' => 'spam', 'description' => 'Restricted report details.']);
        $this->get('/admin/reports/'.$report->id)->assertForbidden();

        $this->loginAs('content-moderator');
        $this->get('/admin/reports?sort=description')->assertSessionHasErrors('sort');
    }

    public function test_report_analytics_date_range_is_bounded_to_366_days(): void
    {
        $this->loginAs('content-moderator');

        $this->get('/admin/reports?from='.now()->subYears(2)->toDateString())
            ->assertSessionHasErrors('from');
        $this->get('/admin/reports?from='.now()->subDays(366)->toDateString().'&to='.now()->toDateString())
            ->assertOk();
    }

    private function loginAs(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Review Admin',
            'email' => $roleSlug.'@reports.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
