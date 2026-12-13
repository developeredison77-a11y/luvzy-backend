<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\StoryApproved;
use App\Events\StoryRejected;
use App\Services\Notifications\MemberNotificationService;
use Illuminate\Support\Str;

final class NotifyStoryOwnerOfModerationOutcome
{
    public function __construct(private readonly MemberNotificationService $notifications) {}

    public function handleApproved(StoryApproved $event): void
    {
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
            // The inbox cuts messages at 500 characters; shorten the reason so the whole sentence fits (the full reason stays on the story).
            ['reason' => Str::limit((string) ($event->story->rejection_reason ?? ''), 440, '…')],
            'story.rejected',
            ['story_id' => $event->story->id],
            'story:'.$event->story->id.':rejected',
        );
    }
}
