<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\StoryApproved;
use App\Events\StoryRejected;
use App\Services\Notifications\MemberNotificationService;

final class NotifyStoryOwnerOfModerationOutcome
{
    public function __construct(private readonly MemberNotificationService $notifications) {}

    public function handleApproved(StoryApproved $event): void
    {
        // Stories are published instantly by the system (no reviewer): nothing to announce.
        if ($event->story->approved_by === null) {
            return;
        }

        $this->notifications->notifyKey(
            (int) $event->story->user_id,
            'notifications.story_approved.title',
            'notifications.story_approved.message',
            [],
            'story.approved',
            ['story_id' => $event->story->id],
            'story:'.$event->story->id.':approved',
        );
    }

    public function handleRejected(StoryRejected $event): void
    {
        $this->notifications->notifyKey(
            (int) $event->story->user_id,
            'notifications.story_rejected.title',
            'notifications.story_rejected.message',
            [],
            'story.rejected',
            ['story_id' => $event->story->id],
            'story:'.$event->story->id.':rejected',
        );
    }
}
