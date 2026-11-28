<?php

declare(strict_types=1);

namespace App\Services\Stories;

use App\Models\Story;
use App\Models\StorySetting;
use App\Models\User;
use App\Models\UserInteraction;
use Illuminate\Database\Eloquent\Builder;

final class StoryAccessService
{
    /**
     * English text of the 18+ refusal, kept for callers that still pass it to abort(). It cannot be localized as a
     * constant: new code uses assertMayDiscover() / StoryAgeRestrictedException, which translate it and carry the
     * `stories_age_restricted` code.
     *
     * @deprecated
     */
    public const NOT_ELIGIBLE_MESSAGE = 'Stories are only available to members aged 18 or over.';

    /**
     * Same age rule as Active Profiles and favorites: registration records the member's 18+ confirmation and leaves the
     * date of birth blank, so a blank date of birth is allowed; only a saved date of birth under 18 is refused. A city
     * is not needed for stories.
     */
    public function mayDiscover(User $viewer): bool
    {
        $viewer->loadMissing('profile');

        return $viewer->status === 'active'
            && in_array($viewer->profile?->account_type, ['boy', 'girl'], true)
            && $this->isAdultOrBirthDateBlank($viewer);
    }

    /** Refuses a member who may not use stories (a saved date of birth under 18, or not an active member) with a 403 and the `stories_age_restricted` code. */
    public function assertMayDiscover(User $viewer): void
    {
        if (! $this->mayDiscover($viewer)) {
            throw new StoryAgeRestrictedException;
        }
    }

    public function isAdultOrBirthDateBlank(User $user): bool
    {
        $dob = $user->profile?->date_of_birth;

        return $dob === null || $dob->age >= 18;
    }

    public function mayView(User $viewer, Story $story, bool $allowOwnerPending = true): bool
    {
        if ($viewer->status !== 'active' || $story->media_path === null || $story->trashed()) {
            return false;
        }

        $owner = $story->user()->with('profile')->first();
        if (! $owner || $owner->status !== 'active') {
            return false;
        }

        if ($viewer->is($owner)) {
            // The owner may always see and delete their own stories, but the interaction routes (view, reaction,
            // comments, replies, report) also follow the age rule, so an under-18 owner cannot reach adults through them.
            return $allowOwnerPending
                ? $story->status !== 'removed'
                : $this->isPublic($story) && $this->isAdultOrBirthDateBlank($owner);
        }

        if (! $this->mayDiscover($viewer) || ! $this->isPublic($story) || $this->isBlockedEitherWay($viewer, $owner)) {
            return false;
        }

        $viewerType = $viewer->profile?->account_type;
        $ownerType = $owner->profile?->account_type;

        return $this->isAdultOrBirthDateBlank($owner)
            && $owner->is_verified
            && $ownerType === ($viewerType === 'boy' ? 'girl' : 'boy')
            && (! $owner->is_paid_host || $owner->hostCallPlan()->exists());
    }

    public function isPublic(Story $story): bool
    {
        // Hidden stories (admin moderation) and soft-deleted stories are never public.
        return StorySetting::current()->enabled
            && ! $story->trashed()
            && $story->hidden_at === null
            && in_array($story->status, ['approved', 'active'], true)
            && $story->published_at !== null
            && $story->expires_at !== null
            && $story->expires_at->isFuture();
    }

    /**
     * Hide rows owned by members blocked in either direction with the viewer. $memberColumn is the (qualified) column
     * holding the owning member's id, e.g. 'users.id' or 'story_comments.user_id'.
     *
     * @param  Builder|\Illuminate\Database\Query\Builder  $query
     */
    public function excludeBlocked($query, User|int $viewer, string $memberColumn = 'users.id'): void
    {
        $viewerId = $viewer instanceof User ? $viewer->id : $viewer;
        $query->whereNotExists(function ($blocked) use ($viewerId, $memberColumn): void {
            $blocked->selectRaw('1')->from('user_interactions as member_blocks')
                ->where('member_blocks.type', 'block')
                ->where(function ($pair) use ($viewerId, $memberColumn): void {
                    $pair->where(fn ($theirs) => $theirs->whereColumn('member_blocks.user_id', $memberColumn)->where('member_blocks.target_user_id', $viewerId))
                        ->orWhere(fn ($mine) => $mine->where('member_blocks.user_id', $viewerId)->whereColumn('member_blocks.target_user_id', $memberColumn));
                });
        });
    }

    public function isBlockedEitherWay(User $first, User $second): bool
    {
        return UserInteraction::query()->where('type', 'block')->where(function ($query) use ($first, $second): void {
            // Nested closures: orWhere([...]) would OR the two columns together and match unrelated blocks.
            $query->where(fn ($pair) => $pair->where('user_id', $first->id)->where('target_user_id', $second->id))
                ->orWhere(fn ($pair) => $pair->where('user_id', $second->id)->where('target_user_id', $first->id));
        })->exists();
    }
}
