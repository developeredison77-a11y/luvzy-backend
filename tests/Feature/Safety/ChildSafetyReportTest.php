<?php

declare(strict_types=1);

namespace Tests\Feature\Safety;

use App\Events\AdminChildSafetyReportReceived;
use App\Models\AdminAuditLog;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\User;
use App\Models\UserReport;
use App\Services\Admin\AdminMfaService;
use App\Services\Admin\UserReportReviewService;
use App\Services\Stories\StoryPurger;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

final class ChildSafetyReportTest extends TestCase
{
    use RefreshDatabase;
    use ReportTestSupport;

    private const DETAILS = 'Placeholder report narrative alpha';

    private const EVIDENCE = 'Placeholder chat evidence bravo';

    private const REFERENCE = 'REF-PLACEHOLDER-123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_a_sensitive_report_is_urgent_alerts_reviewers_minimally_and_logs_no_text(): void
    {
        Event::fake([AdminChildSafetyReportReceived::class]);
        Log::spy();
        [$boy, $girl, $conversation, $message] = $this->pair();

        $id = $this->actingAs($boy)->postJson('/api/v1/safety/reports', [
            'user_id' => $girl->id, 'category' => 'minor_involved', 'details' => self::DETAILS, 'source' => 'chat',
            'conversation_id' => $conversation->id, 'message_ids' => [$message->id],
        ])->assertCreated()->json('data.id');

        $report = UserReport::query()->findOrFail($id);
        $this->assertSame('urgent', $report->priority);
        $this->assertTrue($report->is_sensitive);
        $this->assertSame('chat', $report->source);

        Event::assertDispatched(AdminChildSafetyReportReceived::class, function (AdminChildSafetyReportReceived $event) use ($id): bool {
            $this->assertSame(['report_id', 'category', 'created_at'], array_keys($event->broadcastWith()));

            return $event->reportId === $id && $event->category === 'minor_involved';
        });
        foreach (['info', 'notice', 'warning', 'error', 'debug'] as $level) {
            Log::shouldNotHaveReceived($level, fn (...$arguments): bool => str_contains(json_encode($arguments), self::DETAILS)
                || str_contains(json_encode($arguments), self::EVIDENCE));
        }
    }

    public function test_sensitive_reports_are_absent_from_every_ordinary_admin_surface(): void
    {
        [$boy, $girl, $conversation, $message] = $this->pair();
        $this->actingAs($boy)->postJson('/api/v1/safety/reports', [
            'user_id' => $girl->id, 'category' => 'csam', 'details' => self::DETAILS,
            'conversation_id' => $conversation->id, 'message_ids' => [$message->id],
        ])->assertCreated();
        $report = UserReport::query()->sole();
        $this->actingAsAdmin($this->admin('super-admin'));

        $this->get('/admin/reports')->assertOk()->assertInertia(fn ($page) => $page
            ->where('reports.total', 0)
            ->where('analytics.summary.matchingReports', 0)
            ->where('analytics.summary.urgentReports', 0)
            ->where('analytics.statuses', [])
            ->where('navigationCounts.userReports', 0)
            ->where('navigationCounts.childSafetyReports', 1));
        $this->get('/admin/reports/'.$report->id)->assertNotFound();
        $this->patch('/admin/reports/'.$report->id.'/status', ['status' => 'under_review', 'reason' => 'x'])->assertNotFound();
        $this->get('/admin/dashboard')->assertOk()->assertInertia(fn ($page) => $page
            ->where('metrics.moderation.openUserReports', 0)
            ->where('metrics.moderation.urgentUserReports', 0));
        $detail = $this->get('/admin/chat-monitoring/'.$conversation->id)->assertOk();
        $this->assertStringNotContainsString('csam', json_encode($detail->viewData('page')['props']));
        $detail->assertInertia(fn ($page) => $page
            ->where('detail.moderation.reportSummary.reportedMessages', 0)
            ->where('detail.moderation.reportSummary.reportsBetween', 0));
    }

    public function test_sensitive_reports_are_absent_from_the_member_page_of_both_members(): void
    {
        $report = $this->sensitiveReport();
        $this->actingAsAdmin($this->admin('super-admin'));

        foreach ([$report->reported_user_id, $report->reporter_user_id] as $id) {
            $this->get('/admin/users/'.$id)->assertOk()->assertInertia(fn ($page) => $page
                ->where('details.reports.against', 0)
                ->where('details.reports.openAgainst', 0)
                ->where('details.reports.made', 0)
                ->where('details.reports.recent', []));
        }
    }

    public function test_the_restricted_queue_needs_its_permission(): void
    {
        $report = $this->sensitiveReport();
        $this->actingAsAdmin($this->admin('content-moderator'));

        $this->get('/admin/child-safety-reports')->assertForbidden();
        $this->get('/admin/child-safety-reports/'.$report->id)->assertForbidden();
        $this->patch('/admin/child-safety-reports/'.$report->id.'/legal-hold', ['legal_hold' => true])->assertForbidden();
        $this->get('/admin/reports')->assertOk()->assertInertia(fn ($page) => $page->where('navigationCounts.childSafetyReports', null));
    }

    public function test_opening_or_changing_a_report_needs_a_recent_mfa_check(): void
    {
        config(['admin.mfa.enforced' => true]);
        $report = $this->sensitiveReport();
        $admin = $this->admin('super-admin');
        $admin->forceFill(['two_factor_secret' => (new Google2FA)->generateSecretKey(32)])->save();
        app(AdminMfaService::class)->confirmEnrolment($admin);
        $admin = $admin->fresh();
        $this->actingAsAdmin($admin)->withSession([
            AdminMfaService::SESSION_VERIFIED_AT => time() - 3600,
            AdminMfaService::SESSION_EPOCH => AdminMfaService::epochOf($admin),
            AdminMfaService::SESSION_LOGIN_EPOCH => AdminMfaService::epochOf($admin),
        ]);

        $this->get('/admin/child-safety-reports')->assertOk();
        foreach (['', '/status', '/escalation', '/legal-hold'] as $suffix) {
            $response = $this->call($suffix === '' ? 'GET' : 'PATCH', '/admin/child-safety-reports/'.$report->id.$suffix);
            $this->assertStringContainsString('/admin/mfa/confirm', (string) $response->headers->get('Location'), $suffix);
        }
        $this->assertFalse($report->fresh()->legal_hold);
    }

    public function test_views_escalation_and_legal_hold_are_audited_without_content(): void
    {
        $report = $this->sensitiveReport();
        $admin = $this->admin('super-admin');
        $this->actingAsAdmin($admin);
        $url = '/admin/child-safety-reports/'.$report->id;

        $this->get('/admin/child-safety-reports')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/ChildSafetyReports/Index')->where('reports.total', 1)->missing('reports.data.0.description'));
        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/ChildSafetyReports/Show')->where('report.description', self::DETAILS));
        $this->patch($url.'/status', ['status' => 'under_review', 'reason' => 'Placeholder decision note'])->assertRedirect();
        $this->patch($url.'/escalation', ['escalation_status' => 'authority_reported', 'authority_reference' => self::REFERENCE])->assertRedirect();
        $this->patch($url.'/legal-hold', ['legal_hold' => true])->assertRedirect();

        $fresh = $report->fresh();
        $this->assertSame('under_review', $fresh->status);
        $this->assertSame('authority_reported', $fresh->escalation_status);
        $this->assertNotNull($fresh->escalated_at);
        $this->assertNotNull($fresh->authority_reported_at);
        $this->assertSame($admin->id, $fresh->escalated_by_admin_user_id);
        $this->assertSame(self::REFERENCE, $fresh->authority_reference);
        $this->assertNotSame(self::REFERENCE, DB::table('user_reports')->where('id', $report->id)->value('authority_reference'));
        $this->assertTrue($fresh->legal_hold);

        foreach (['queue_viewed', 'report_viewed', 'status_changed', 'escalation_changed', 'legal_hold_changed'] as $action) {
            $this->assertDatabaseHas('admin_audit_logs', ['action' => 'child_safety.'.$action]);
        }
        $audit = AdminAuditLog::query()->get()->toJson();
        foreach ([self::DETAILS, self::REFERENCE, 'Placeholder decision note'] as $text) {
            $this->assertStringNotContainsString($text, $audit);
        }
    }

    public function test_an_ordinary_report_is_not_reachable_through_the_restricted_queue(): void
    {
        $report = UserReport::query()->create(['category' => 'spam']);
        $this->actingAsAdmin($this->admin('super-admin'));

        $this->get('/admin/child-safety-reports/'.$report->id)->assertNotFound();
        $this->patch('/admin/child-safety-reports/'.$report->id.'/legal-hold', ['legal_hold' => true])->assertNotFound();
    }

    public function test_a_legal_hold_keeps_a_reported_story_from_being_purged(): void
    {
        $boy = $this->member('boy');
        $story = $this->liveStory($this->member('girl'));
        $this->actingAs($boy)->postJson("/api/v1/home/stories/{$story->id}/reports", ['category' => 'csam'])->assertCreated();
        $report = UserReport::query()->sole();
        $this->actingAsAdmin($this->admin('super-admin'));
        $url = '/admin/child-safety-reports/'.$report->id.'/legal-hold';

        $this->patch($url, ['legal_hold' => true])->assertRedirect();
        $this->assertDatabaseHas('story_reports', ['story_id' => $story->id, 'legal_hold' => true]);
        $this->assertFalse(app(StoryPurger::class)->purge($story, evenIfProtected: true));
        $this->delete('/admin/stories/'.$story->id, ['reason' => 'Placeholder removal reason'])->assertSessionHasErrors('reason');
        $this->assertNotNull($story->fresh());

        // Releasing the hold is not enough while the report is still open.
        $this->patch($url, ['legal_hold' => false])->assertRedirect();
        $this->assertFalse(app(StoryPurger::class)->purge($story, evenIfProtected: true));
        app(UserReportReviewService::class)->transition(Request::create('/'), $this->admin('super-admin'), $report->fresh(), 'resolved', 'Synthetic reason');
        $this->assertTrue(app(StoryPurger::class)->purge($story, evenIfProtected: true));
    }

    public function test_an_escalated_report_cannot_have_its_hold_released(): void
    {
        $boy = $this->member('boy');
        $story = $this->liveStory($this->member('girl'));
        $this->actingAs($boy)->postJson("/api/v1/home/stories/{$story->id}/reports", ['category' => 'csam'])->assertCreated();
        $report = UserReport::query()->sole();
        $this->actingAsAdmin($this->admin('super-admin'));
        $url = '/admin/child-safety-reports/'.$report->id;

        foreach (['escalated', 'authority_reported'] as $status) {
            $this->patch($url.'/escalation', ['escalation_status' => $status])->assertSessionHasNoErrors();
            $this->patchJson($url.'/legal-hold', ['legal_hold' => false])->assertUnprocessable()->assertJsonValidationErrors('legal_hold');
            $this->assertTrue($report->fresh()->legal_hold);
            $this->assertDatabaseHas('story_reports', ['story_id' => $story->id, 'legal_hold' => true]);
        }

        $this->patch($url.'/escalation', ['escalation_status' => 'closed_no_action'])->assertSessionHasNoErrors();
        $this->patch($url.'/legal-hold', ['legal_hold' => false])->assertSessionHasNoErrors();
        $this->assertFalse($report->fresh()->legal_hold);
        $this->assertDatabaseHas('story_reports', ['story_id' => $story->id, 'legal_hold' => false]);
    }

    public function test_the_story_list_says_nothing_about_a_safety_review_to_other_admins(): void
    {
        $story = $this->liveStory($this->member('girl'));
        $story->forceFill(['caption' => 'Placeholder caption'])->save();
        $this->actingAs($this->member('boy'))->postJson("/api/v1/home/stories/{$story->id}/reports", ['category' => 'csam'])->assertCreated();
        $row = fn (): array => $this->get('/admin/stories')->assertOk()->viewData('page')['props']['stories']['data'][0];

        $this->actingAsAdmin($this->admin('content-moderator'));
        $restricted = $row();
        $this->assertSame([null, null, false, false, true, 0], [$restricted['caption'], $restricted['hiddenReason'], $restricted['hiddenBySystem'], $restricted['mediaAvailable'], $restricted['hidden'], $restricted['reportsCount']]);

        $this->actingAsAdmin($this->admin('super-admin'));
        $full = $row();
        $this->assertSame('Placeholder caption', $full['caption']);
        $this->assertNotNull($full['hiddenReason']);
        $this->assertTrue($full['mediaAvailable']);
    }

    /** @return array{User, User, ChatConversation, ChatMessage} */
    private function pair(): array
    {
        $boy = $this->member('boy');
        $girl = $this->member('girl');
        $conversation = ChatConversation::query()->create(['boy_user_id' => $boy->id, 'girl_user_id' => $girl->id]);
        $message = ChatMessage::query()->create([
            'conversation_id' => $conversation->id, 'sender_id' => $girl->id, 'recipient_id' => $boy->id, 'body' => self::EVIDENCE, 'idempotency_key' => 'test-message',
        ]);

        return [$boy, $girl, $conversation, $message];
    }

    private function sensitiveReport(): UserReport
    {
        return UserReport::query()->create([
            'reporter_user_id' => $this->member('boy')->id,
            'reported_user_id' => $this->member('girl')->id,
            'category' => 'child_exploitation',
            'description' => self::DETAILS,
            'priority' => 'urgent',
            'is_sensitive' => true,
        ]);
    }
}
