<?php

declare(strict_types=1);

namespace App\Services\Safety;

use App\Models\AdminUser;
use App\Models\StoryReport;
use App\Models\UserReport;
use App\Services\Admin\AdminAuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Escalation and legal hold of child safety reports. Each change is audited with ids, statuses and flags only: never the
 * description, a snapshot or the authority reference.
 */
final class ChildSafetyEscalationService
{
    /** While a report is in one of these states its evidence stays held (the retention purge relies on it). */
    private const HELD_STATUSES = [UserReport::ESCALATION_ESCALATED, UserReport::ESCALATION_AUTHORITY_REPORTED];

    public function __construct(private readonly AdminAuditService $audit) {}

    public function escalate(Request $request, AdminUser $actor, UserReport $report, string $status, ?string $authorityReference): void
    {
        DB::transaction(function () use ($request, $actor, $report, $status, $authorityReference): void {
            $locked = UserReport::query()->sensitive()->lockForUpdate()->findOrFail($report->getKey());
            $before = $locked->escalation_status;
            $changes = ['escalation_status' => $status];
            // The first escalation is the one that counts; closing without action is not an escalation.
            if ($status !== UserReport::ESCALATION_CLOSED_NO_ACTION && $locked->escalated_at === null) {
                $changes['escalated_at'] = now();
                $changes['escalated_by_admin_user_id'] = $actor->getKey();
            }
            if ($status === UserReport::ESCALATION_AUTHORITY_REPORTED && $locked->authority_reported_at === null) {
                $changes['authority_reported_at'] = now();
            }
            if ($authorityReference !== null && $authorityReference !== '') {
                $changes['authority_reference'] = $authorityReference;
            }
            // An escalated report keeps its evidence until a reviewer releases the hold.
            $hold = in_array($status, self::HELD_STATUSES, true);
            if ($hold) {
                $changes['legal_hold'] = true;
            }
            $locked->update($changes);
            if ($hold) {
                $this->holdStoryReport($locked, true);
            }

            $this->audit->record($request, 'child_safety.escalation_changed', 'succeeded', $actor, UserReport::class, $locked->getKey(), null,
                ['escalation_status' => $before],
                ['escalation_status' => $status, 'authority_reference_recorded' => isset($changes['authority_reference']), 'legal_hold' => $locked->legal_hold],
            );
        });
    }

    public function setLegalHold(Request $request, AdminUser $actor, UserReport $report, bool $hold): void
    {
        DB::transaction(function () use ($request, $actor, $report, $hold): void {
            $locked = UserReport::query()->sensitive()->lockForUpdate()->findOrFail($report->getKey());
            if (! $hold && in_array($locked->escalation_status, self::HELD_STATUSES, true)) {
                throw ValidationException::withMessages(['legal_hold' => 'An escalated report keeps its legal hold. Close the escalation before releasing it.']);
            }
            $before = $locked->legal_hold;
            $locked->update(['legal_hold' => $hold]);
            $this->holdStoryReport($locked, $hold);

            $this->audit->record($request, 'child_safety.legal_hold_changed', 'succeeded', $actor, UserReport::class, $locked->getKey(), null,
                ['legal_hold' => $before],
                ['legal_hold' => $hold],
            );
        });
    }

    /**
     * The linked story report is what stops the story and its media from being purged. Only this reporter's row, so
     * releasing one report never releases another report's hold on the same story. It stays held while the same
     * reporter has an escalated report about that story.
     */
    private function holdStoryReport(UserReport $report, bool $hold): void
    {
        if ($report->source !== UserReport::SOURCE_STORY || $report->source_reference_id === null) {
            return;
        }
        if (! $hold && UserReport::query()->sensitive()
            ->where('source', UserReport::SOURCE_STORY)
            ->where('source_reference_id', $report->source_reference_id)
            ->where('reporter_user_id', $report->reporter_user_id)
            ->whereIn('escalation_status', self::HELD_STATUSES)
            ->exists()) {
            return;
        }
        StoryReport::query()
            ->where('story_id', $report->source_reference_id)
            ->where('reporter_user_id', $report->reporter_user_id)
            ->update(['legal_hold' => $hold]);
    }
}
