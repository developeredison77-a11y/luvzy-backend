<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\UserReport;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Urgent alert for child safety reviewers. Carries the report id, category and time only: never names or report text.
 */
final class AdminChildSafetyReportReceived implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;
    use InteractsWithSockets;

    public const CHANNEL = 'Admin.ChildSafetyReports';

    public bool $afterCommit = true;

    public function __construct(
        public readonly int $reportId,
        public readonly string $category,
        public readonly ?string $createdAt,
    ) {}

    /** The report is saved already, so a realtime problem must never fail the member's request. */
    public static function announce(UserReport $report): void
    {
        rescue(static fn () => self::dispatch((int) $report->id, $report->category, $report->created_at?->toISOString()));
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel(self::CHANNEL)];
    }

    public function broadcastAs(): string
    {
        return 'child-safety-report.received';
    }

    public function broadcastWith(): array
    {
        return ['report_id' => $this->reportId, 'category' => $this->category, 'created_at' => $this->createdAt];
    }
}
