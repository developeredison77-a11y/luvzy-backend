<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ChildSafetyLegalHoldRequest;
use App\Http\Requests\Admin\ChildSafetyReportIndexRequest;
use App\Http\Requests\Admin\EscalateChildSafetyReportRequest;
use App\Http\Requests\Admin\UpdateChildSafetyReportRequest;
use App\Models\StoryComment;
use App\Models\UserReport;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\UserReportReviewService;
use App\Services\Safety\ChildSafetyEscalationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The restricted queue of child safety reports. Routes require `reports.child_safety.review` (and a recent MFA check to
 * open or change a report); every view and action is audited with ids and statuses only. No story media is served here.
 */
final class ChildSafetyReportController extends Controller
{
    public function index(ChildSafetyReportIndexRequest $request, AdminAuditService $audit): Response
    {
        $status = $request->validated('status');
        $reports = UserReport::query()->sensitive()
            ->select(['id', 'category', 'source', 'status', 'priority', 'escalation_status', 'legal_hold', 'created_at'])
            ->when($status, fn ($query, string $value) => $query->where('status', $value))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(25)
            ->withQueryString()
            ->through(static fn (UserReport $report): array => [
                'id' => $report->id,
                'category' => $report->category,
                'source' => $report->source,
                'status' => $report->status,
                'priority' => $report->priority,
                'escalationStatus' => $report->escalation_status,
                'legalHold' => $report->legal_hold,
                'createdAt' => $report->created_at?->toISOString(),
            ]);
        $audit->record($request, 'child_safety.queue_viewed', 'succeeded', $request->user('admin'), UserReport::class);

        return Inertia::render('Admin/ChildSafetyReports/Index', [
            'reports' => $reports,
            'filters' => ['status' => (string) $status],
        ]);
    }

    public function show(Request $request, UserReport $report, AdminAuditService $audit): Response
    {
        abort_unless($report->is_sensitive, 404);
        $admin = $request->user('admin');
        $report->load([
            'reporter:id,name',
            'reportedUser:id,name',
            'escalatedBy:id,name',
            'messages.sender:id,name',
            'statusHistories' => fn ($query) => $query->with('actor:id,name')->limit(20),
        ]);
        $storyId = match ($report->source) {
            UserReport::SOURCE_STORY => $report->source_reference_id,
            UserReport::SOURCE_STORY_COMMENT => StoryComment::withTrashed()->whereKey($report->source_reference_id)->value('story_id'),
            default => null,
        };
        $audit->record($request, 'child_safety.report_viewed', 'succeeded', $admin, UserReport::class, $report->id, null, null, ['status' => $report->status]);

        return Inertia::render('Admin/ChildSafetyReports/Show', [
            'report' => [
                'id' => $report->id,
                'category' => $report->category,
                'source' => $report->source,
                'status' => $report->status,
                'priority' => $report->priority,
                'createdAt' => $report->created_at?->toISOString(),
                'reporterId' => $report->reporter_user_id,
                'reporterName' => $report->reporter?->name,
                'reportedUserId' => $report->reported_user_id,
                'reportedUserName' => $report->reportedUser?->name,
                'description' => $report->description,
                'contentSnapshot' => $report->content_snapshot,
                'callId' => $report->call_session_id,
                'storyId' => $storyId === null ? null : (int) $storyId,
                'commentId' => $report->source === UserReport::SOURCE_STORY_COMMENT ? $report->source_reference_id : null,
                'escalationStatus' => $report->escalation_status,
                'escalatedAt' => $report->escalated_at?->toISOString(),
                'escalatedBy' => $report->escalatedBy?->name,
                'authorityReportedAt' => $report->authority_reported_at?->toISOString(),
                'authorityReference' => $report->authority_reference,
                'legalHold' => $report->legal_hold,
                'messages' => $report->messages->map(static fn ($message): array => [
                    'id' => $message->id,
                    'conversationId' => $message->conversation_id,
                    'senderId' => $message->sender_id,
                    'senderName' => $message->sender?->name,
                    'body' => $message->body_snapshot,
                    'sentAt' => $message->sent_at?->toISOString(),
                ])->values(),
                'history' => $report->statusHistories->map(static fn ($history): array => [
                    'from' => $history->from_status,
                    'to' => $history->to_status,
                    'reason' => $history->reason,
                    'actor' => $history->actor?->name ?? 'Administrator removed',
                    'createdAt' => $history->created_at?->toISOString(),
                ])->values(),
            ],
            'can' => [
                'viewUsers' => $admin->hasPermission('users.view'),
                'viewStories' => $admin->hasPermission('stories.view'),
                'viewCalls' => $admin->hasPermission('calls.view'),
            ],
        ]);
    }

    public function updateStatus(UpdateChildSafetyReportRequest $request, UserReport $report, UserReportReviewService $service): RedirectResponse
    {
        abort_unless($report->is_sensitive, 404);
        $service->transition(
            $request,
            $request->user('admin'),
            $report,
            $request->string('status')->toString(),
            $request->string('reason')->trim()->toString(),
        );

        return back()->with('success', 'Report review status updated and recorded.');
    }

    public function escalate(EscalateChildSafetyReportRequest $request, UserReport $report, ChildSafetyEscalationService $service): RedirectResponse
    {
        abort_unless($report->is_sensitive, 404);
        $service->escalate(
            $request,
            $request->user('admin'),
            $report,
            (string) $request->validated('escalation_status'),
            $request->validated('authority_reference'),
        );

        return back()->with('success', 'Escalation recorded.');
    }

    public function legalHold(ChildSafetyLegalHoldRequest $request, UserReport $report, ChildSafetyEscalationService $service): RedirectResponse
    {
        abort_unless($report->is_sensitive, 404);
        $service->setLegalHold($request, $request->user('admin'), $report, $request->boolean('legal_hold'));

        return back()->with('success', $request->boolean('legal_hold') ? 'Legal hold applied.' : 'Legal hold released.');
    }
}
