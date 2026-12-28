<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\StoryReported;
use App\Models\Story;
use App\Models\StoryStatusHistory;
use App\Services\Stories\StoryPageUpdates;
use Illuminate\Support\Facades\DB;

/**
 * Safety net for instant publishing: once a story has reports from enough distinct members it is hidden from members
 * (never deleted, never shown again automatically) until an administrator reviews it. The system is the actor, so
 * hidden_by stays null and the history row has no admin. An administrator who has shown the story again has reviewed
 * it: it is never auto-hidden after that.
 */
final class AutoHideReportedStory
{
    public const HISTORY_TO_STATUS = StoryStatusHistory::HIDDEN;

    public function handle(StoryReported $event): void
    {
        $threshold = (int) config('stories.auto_hide_report_threshold', 3);
        if ($threshold < 1) {
            return;
        }

        DB::transaction(function () use ($event, $threshold): void {
            $story = Story::query()->lockForUpdate()->find($event->story->getKey());
            // Hidden already (by an admin or an earlier run), removed, deleted or gone: nothing to do.
            if ($story === null || $story->hidden_at !== null || $story->status === 'removed') {
                return;
            }
            // An administrator showed it again (hidden -> visible): their decision stands for good.
            $shownByAdmin = StoryStatusHistory::query()
                ->where('story_id', $story->getKey())
                ->whereNotNull('admin_user_id')
                ->where('from_status', self::HISTORY_TO_STATUS)
                ->exists();
            if ($shownByAdmin) {
                return;
            }
            // Once per story, in case the admin row is missing (e.g. an older record).
            $alreadyAutoHidden = StoryStatusHistory::query()
                ->where('story_id', $story->getKey())
                ->whereNull('admin_user_id')
                ->where('to_status', self::HISTORY_TO_STATUS)
                ->exists();
            if ($alreadyAutoHidden) {
                return;
            }

            $reporters = $story->reports()
                ->where('status', '!=', 'dismissed')
                ->whereHas('reporter', fn ($reporter) => $reporter->where('status', 'active'))
                ->distinct()
                ->count('reporter_user_id');
            if ($reporters < $threshold) {
                return;
            }

            $reason = "Hidden automatically after reports from {$reporters} different members. An administrator should review it.";
            $this->hide($story, $reason);
        });
    }

    /** Hides the story from members as the system. A story already hidden or removed is left as it is. */
    public function hide(Story $story, string $reason): void
    {
        DB::transaction(function () use ($story, $reason): void {
            $locked = Story::query()->lockForUpdate()->find($story->getKey());
            if ($locked === null || $locked->hidden_at !== null || $locked->status === 'removed') {
                return;
            }
            $locked->forceFill(['hidden_at' => now('UTC'), 'hidden_by' => null, 'hidden_reason' => $reason])->save();
            StoryStatusHistory::query()->create([
                'story_id' => $locked->getKey(),
                'admin_user_id' => null,
                'from_status' => $locked->status,
                'to_status' => self::HISTORY_TO_STATUS,
                'reason' => $reason,
            ]);
            // Open member pages drop the story right away (sent after the transaction commits).
            app(StoryPageUpdates::class)->storyChanged($locked);
        });
    }
}
