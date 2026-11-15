<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\StoryReport;
use App\Models\StoryReportStatusHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class StoryReportReviewService
{
    private const TRANSITIONS = [
        'open' => ['under_review', 'resolved', 'dismissed'],
        'under_review' => ['open', 'resolved', 'dismissed'],
        'resolved' => ['under_review'],
        'dismissed' => ['under_review'],
    ];

    public function transition(Request $request, AdminUser $actor, StoryReport $report, string $status, string $reason): StoryReport
    {
        return DB::transaction(function () use ($request, $actor, $report, $status, $reason): StoryReport {
            $locked = StoryReport::query()->lockForUpdate()->findOrFail($report->getKey());
            $before = $locked->status;
            if (! in_array($status, self::TRANSITIONS[$before] ?? [], true)) {
                throw ValidationException::withMessages(['status' => 'This report cannot move from its current status to the selected status.']);
            }

            $locked->forceFill(['status' => $status])->save();
            StoryReportStatusHistory::query()->create([
                'story_report_id' => $locked->getKey(),
                'admin_user_id' => $actor->getKey(),
                'from_status' => $before,
                'to_status' => $status,
                'reason' => $reason,
            ]);
            app(AdminAuditService::class)->record(
                $request,
                'story_reports.status_changed',
                'succeeded',
                $actor,
                StoryReport::class,
                $locked->getKey(),
                $reason,
                ['status' => $before],
                ['status' => $status],
            );

            return $locked;
        });
    }
}
