<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\StoryCommented;
use App\Events\StoryReplied;
use App\Models\StoryComment;
use App\Services\Notifications\MemberNotificationService;
use Illuminate\Support\Str;

final class NotifyOfStoryComment
{
    public function __construct(private readonly MemberNotificationService $notifications) {}

    /** A top-level comment notifies the story owner. */
    public function handleCommented(StoryCommented $event): void
    {
        $comment = $event->comment;
        $this->notifications->notifyKey(
            (int) $event->story->user_id,
            'notifications.story_comment.title',
            'notifications.story_comment.message',
            ['name' => $this->authorName($comment), 'excerpt' => $this->excerpt($comment)],
            'story.comment',
            ['story_id' => $event->story->id, 'comment_id' => $comment->id],
            'story-comment:'.$comment->id,
            (int) $comment->user_id,
        );
    }

    /** A reply notifies the author of the comment it answers, and the story owner when that is someone else. */
    public function handleReplied(StoryReplied $event): void
    {
        $reply = $event->reply;
        $parent = $reply->parent_id === null ? null : StoryComment::query()->find($reply->parent_id);
        $parentAuthorId = $parent?->user_id === null ? null : (int) $parent->user_id;
        $data = ['story_id' => $event->story->id, 'comment_id' => $reply->parent_id, 'reply_id' => $reply->id];

        if ($parentAuthorId !== null) {
            $this->notifications->notifyKey(
                $parentAuthorId,
                'notifications.story_reply.title',
                'notifications.story_reply.to_comment',
                ['name' => $this->authorName($reply), 'excerpt' => $this->excerpt($reply)],
                'story.reply',
                $data,
                'story-reply:'.$reply->id.':comment-author',
                (int) $reply->user_id,
            );
        }

        $ownerId = (int) $event->story->user_id;
        if ($ownerId !== $parentAuthorId) {
            $this->notifications->notifyKey(
                $ownerId,
                'notifications.story_reply.title',
                'notifications.story_reply.to_story',
                ['name' => $this->authorName($reply), 'excerpt' => $this->excerpt($reply)],
                'story.reply',
                $data,
                'story-reply:'.$reply->id.':story-owner',
                (int) $reply->user_id,
            );
        }
    }

    private function authorName(StoryComment $comment): string
    {
        return $comment->user?->name ?? 'Someone';
    }

    private function excerpt(StoryComment $comment): string
    {
        return '"'.Str::limit(trim(strip_tags($comment->body)), 80).'"';
    }
}
