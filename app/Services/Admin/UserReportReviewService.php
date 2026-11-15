<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\UserReport;
use App\Models\UserReportStatusHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UserReportReviewService
{
    private const TRANSITIONS = [
        'open' => ['under_review', 'resolved', 'dismissed'],
        'under_review' => ['open', 'resolved', 'dismissed'],
        'resolved' => ['under_review'],
        'dismissed' => ['under_review'],
    ];

    public function transition(Request $request, AdminUser $actor, UserReport $report, string $status, string $reason): UserReport
    {
        return DB::transaction(function () use ($request, $actor, $report, $status, $reason): UserReport {
            $locked = UserReport::query()->lockForUpdate()->findOrFail($report->getKey());
            $before = $locked->status;

            if (! in_array($status, self::TRANSITIONS[$before] ?? [], true)) {
                throw ValidationException::withMessages(['status' => 'This report cannot move from its current status to the selected status.']);
            }

            $locked->forceFill(['status' => $status])->save();
            UserReportStatusHistory::query()->create([
                'user_report_id' => $locked->getKey(),
                'admin_user_id' => $actor->getKey(),
                'from_status' => $before,
                'to_status' => $status,
                'reason' => $reason,
            ]);

            app(AdminAuditService::class)->record(
                $request,
                'reports.status_changed',
                'succeeded',
                $actor,
                UserReport::class,
                $locked->getKey(),
                $reason,
                ['status' => $before],
                ['status' => $status],
            );

            return $locked;
        });
    }
}
