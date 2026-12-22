<?php

declare(strict_types=1);

namespace App\Services\Stories;

use App\Events\MemberPageUpdated;
use App\Models\Story;
use App\Models\User;
use Throwable;

/**
 * Tells member pages that a story changed outside the member API (e.g. an administrator hid, showed, removed or
 * deleted it, or removed a comment), so open Home pages and story viewers refresh without a reload.
 */
final class StoryPageUpdates
{
    private const RESOURCES = ['stories', 'home'];

    public function storyChanged(Story $story): void
    {
        $owner = User::query()->with('profile')->find($story->user_id);
        // The owner sees their own story (and its hidden state); members of the other profile type are its audience.
        $this->send((int) $story->user_id, null);
        $audience = match ($owner?->profile?->account_type) {
            'boy' => 'girl',
            'girl' => 'boy',
            default => null,
        };
        if ($audience !== null) {
            $this->send(0, $audience);
        }
    }

    /** Story settings (enabled, comments, reactions, limits) changed: every member's story strip and viewer re-reads them. */
    public function settingsChanged(): void
    {
        $this->send(0, 'boy', true);
        $this->send(0, 'girl', true);
    }

    private function send(int $userId, ?string $audience, bool $immediate = false): void
    {
        try {
            event(new MemberPageUpdated($userId, self::RESOURCES, $audience, $immediate));
        } catch (Throwable $exception) {
            // A realtime transport failure must never undo or fail a committed moderation action.
            report($exception);
        }
    }
}
