<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\StoryReacted;
use App\Services\Notifications\MemberNotificationService;

final class NotifyStoryOwnerOfReaction
{
    public function __construct(private readonly MemberNotificationService $notifications) {}

    public function handle(StoryReacted $event): void
    {
        // A removed reaction is not news.
        if ($event->reaction === null) {
            return;
        }

        $this->notifications->notifyKey(
            (int) $event->story->user_id,
            'notifications.story_reaction.title',
            'notifications.story_reaction.message',
            ['name' => $event->user->name],
            'story.reaction',
            ['story_id' => $event->story->id, 'actor_id' => $event->user->getKey()],
            'story-reaction:'.$event->story->id.':'.$event->user->getKey(),
            $event->user,
            coalesceWhileUnread: true,
        );
    }
}
