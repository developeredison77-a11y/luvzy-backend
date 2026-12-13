<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\UserReport;
use App\Models\UserReportStatusHistory;
use App\Services\Notifications\MemberNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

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
        $updated = DB::transaction(function () use ($request, $actor, $report, $status, $reason): UserReport {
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

        // Only a member-visible outcome tells the reporter; internal moves (open, under review) stay quiet.
        if (in_array($status, ['resolved', 'dismissed'], true)) {
            try {
                app(MemberNotificationService::class)->notifyKey(
                    (int) $updated->reporter_user_id,
                    'notifications.report.title',
                    'notifications.report.'.$status.'_message',
                    [],
                    'report.'.$status,
                    ['path' => '/safety', 'report_id' => (int) $updated->getKey()],
                    'report:'.$updated->getKey(),
                    null,
                    true,
                );
            } catch (Throwable $exception) {
                // The status change is saved; a notification problem must not fail the review.
                report($exception);
            }
        }

        return $updated;
    }
}
