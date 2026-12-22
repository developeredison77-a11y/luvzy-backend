<?php

declare(strict_types=1);

namespace App\Services\Stories;

use App\Models\Interest;
use App\Models\Story;
use App\Models\StorySetting;
use App\Models\User;
use App\Models\UserInteraction;
use App\Services\Legal\HostTermsService;
use App\Support\MemberPhoto;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class StoryFeedService
{
    public function __construct(
        private readonly StoryAccessService $access,
        private readonly HostTermsService $hostTerms,
    ) {}

    public function feed(User $viewer, string $filter, ?string $cursor = null): CursorPaginator
    {
        $this->access->assertMayDiscover($viewer);
        if (! StorySetting::current()->enabled) {
            // The code lets clients tell "stories are turned off" from any other 404.
            throw new HttpResponseException(response()->json(['message' => __('errors.stories.unavailable'), 'code' => 'stories_disabled'], 404));
        }

        $query = Story::query()->select('stories.*')
            ->whereIn('status', ['approved', 'active'])
            ->whereNull('stories.hidden_at')
            ->whereNotNull('published_at')
            ->where('expires_at', '>', now())
            ->whereNotNull('media_path')
            // Same owner rules as StoryAccessService::mayView, including "a paid host needs a call plan".
            ->whereHas('user', fn ($builder) => $builder->where('status', 'active')->where('is_verified', true)
                ->where(fn ($host) => $host->where('is_paid_host', false)->orWhereHas('hostCallPlan')))
            ->where(function ($builder) use ($viewer): void {
                $builder->where('user_id', $viewer->id)
                    ->orWhereHas('user.profile', function ($profile) use ($viewer): void {
                        $profile->where('account_type', $viewer->profile->account_type === 'boy' ? 'girl' : 'boy')
                            // A blank date of birth is allowed (18+ confirmed at registration); a saved one must be 18+.
                            ->where(fn ($age) => $age->whereNull('date_of_birth')
                                ->orWhereDate('date_of_birth', '<=', now()->subYears(18)->toDateString()));
                    });
            })
            ->whereNotExists(function ($blocked) use ($viewer): void {
                $blocked->selectRaw('1')->from('user_interactions as story_blocks')
                    ->where('story_blocks.type', 'block')
                    ->where(function ($pair) use ($viewer): void {
                        $pair->whereColumn('story_blocks.user_id', 'stories.user_id')->where('story_blocks.target_user_id', $viewer->id)
                            ->orWhere('story_blocks.user_id', $viewer->id)->whereColumn('story_blocks.target_user_id', 'stories.user_id');
                    });
            })
            ->with(['user.profile', 'user.hostCallPlan', 'reactions' => fn ($reaction) => $reaction->where('user_id', $viewer->id)])
            ->withCount(['reactions', 'views', 'comments' => fn ($comments) => $this->excludeBlockedAuthors($comments, $viewer)])
            ->withExists(['views as viewed' => fn ($view) => $view->where('user_id', $viewer->id)])
            // "Following" means the viewer's favourites (2026-12-09 owner decision): members they liked (a boy's heart)
            // or sent interest to (a girl's Interest), the same rule as the "You liked" list. The field name stays for clients.
            ->addSelect(['is_following' => DB::table('user_interactions as favourite_likes')
                ->selectRaw('1')->whereColumn('favourite_likes.target_user_id', 'stories.user_id')
                ->where('favourite_likes.user_id', $viewer->id)->where('favourite_likes.type', 'like')
                ->union(DB::table('interests as favourite_interests')->selectRaw('1')
                    ->whereColumn('favourite_interests.target_user_id', 'stories.user_id')
                    ->where('favourite_interests.user_id', $viewer->id))
                ->limit(1)])
            // Interested = an interest (profile page) or a like (Home's heart) for the story's owner.
            ->addSelect(['interest_sent' => DB::table('interests')
                ->selectRaw('1')->whereColumn('interests.target_user_id', 'stories.user_id')
                ->where('interests.user_id', $viewer->id)->limit(1)])
            ->addSelect(['owner_liked' => DB::table('user_interactions as owner_likes')
                ->selectRaw('1')->whereColumn('owner_likes.target_user_id', 'stories.user_id')
                ->where('owner_likes.user_id', $viewer->id)->where('owner_likes.type', 'like')->limit(1)])
            ->orderByRaw('CASE WHEN EXISTS (SELECT 1 FROM story_views WHERE story_views.story_id = stories.id AND story_views.user_id = ?) THEN 1 ELSE 0 END', [$viewer->id])
            ->orderBy('published_at')
            ->orderBy('id');

        if ($filter === 'following') {
            // The viewer's favourites: members they liked or sent interest to.
            $favouriteIds = DB::table('user_interactions')->where('user_id', $viewer->id)->where('type', 'like')->select('target_user_id')
                ->union(DB::table('interests')->where('user_id', $viewer->id)->select('target_user_id'));
            $query->whereIn('user_id', $favouriteIds)->where('user_id', '!=', $viewer->id);
        }

        $page = $query->cursorPaginate(40, ['*'], 'cursor', $cursor);
        $this->markLockedHosts(collect($page->items()));

        return $page;
    }

    /**
     * Flags stories whose author is a host who has not accepted the current Host Terms (one query for the page), so
     * payload() reports her offline without a lookup per story.
     *
     * @param  Collection<int, Story>  $stories
     */
    private function markLockedHosts(Collection $stories): void
    {
        $girlIds = $stories->filter(fn (Story $story): bool => $story->user?->profile?->account_type === 'girl')->pluck('user_id')->all();
        $locked = $this->hostTerms->lockedAmong($girlIds);
        foreach ($stories as $story) {
            $story->setAttribute('author_host_locked', in_array((int) $story->user_id, $locked, true));
        }
    }

    public function mine(User $viewer): array
    {
        return Story::query()->select('stories.*')->where('user_id', $viewer->id)
            // When the story was rejected (latest "rejected" history row), so payload() needs no query per story.
            ->addSelect(['rejected_at' => DB::table('story_status_histories')->selectRaw('MAX(created_at)')
                ->whereColumn('story_status_histories.story_id', 'stories.id')->where('to_status', 'rejected')])
            ->with(['user.profile', 'user.hostCallPlan', 'reactions' => fn ($query) => $query->where('user_id', $viewer->id)])
            ->withCount(['reactions', 'views', 'comments' => fn ($comments) => $this->excludeBlockedAuthors($comments, $viewer)])
            ->withExists(['views as viewed' => fn ($view) => $view->where('user_id', $viewer->id)])
            ->latest('id')->limit(30)->get()->all();
    }

    private function authorHostLocked(Story $story, User $viewer): bool
    {
        if (array_key_exists('author_host_locked', $story->getAttributes())) {
            return (bool) $story->getAttributes()['author_host_locked'];
        }

        // Single-story callers (not the feed page): one lookup; a member's own story needs none.
        return $story->user_id !== $viewer->id && $this->hostTerms->requiresAcceptance($story->user);
    }

    public function payload(Story $story, User $viewer): array
    {
        $story->loadMissing(['user.profile', 'reactions' => fn ($query) => $query->where('user_id', $viewer->id)]);
        $status = in_array($story->status, ['approved', 'active'], true) ? 'approved' : $story->status;
        if ($status === 'approved' && $story->expires_at?->isPast()) {
            $status = 'expired';
        } elseif ($status === 'approved' && $story->hidden_at !== null) {
            // Hidden by an admin: still listed for its owner, never shown to other members.
            $status = 'hidden';
        }

        return [
            'id' => $story->id,
            'user_id' => $story->user_id,
            'author' => [
                'id' => $story->user->id,
                'handle' => $story->user->handle(),
                'name' => $story->user->name,
                'age' => $story->user->displayAge(),
                'city' => $story->user->profile?->city,
                'role' => $story->user->profile?->account_type,
                // A host who has not accepted the current Host Terms is reported offline.
                'online' => $story->user->presence_status === 'online' && ! $this->authorHostLocked($story, $viewer),
                'photo' => MemberPhoto::url($story->user),
                // Whether GET /home/profiles/{id} and "Send interest" accept this member for the viewer (stories also
                // show girls without a saved birth date, whose profile Explore and the profile page do not open).
                'can_open' => $this->ownerProfileOpens($story->user),
            ],
            'caption' => $story->caption,
            'media_type' => $story->media_type,
            'media_url' => route('api.website.home.story-media', ['story' => $story->id]),
            'status' => $status,
            'created_at' => $story->created_at?->toISOString(),
            // Set when an admin approves the story; the expiry countdown starts here, not at upload.
            'approved_at' => $story->approved_at?->toISOString(),
            'published_at' => $story->published_at?->toISOString(),
            'expires_at' => $story->expires_at?->toISOString(),
            // The admin's reason is shown to the owner only, and only while the story is rejected.
            'rejection_reason' => $story->user_id === $viewer->id && $story->status === 'rejected' && $this->rejectionReasonVisible($story) ? $story->rejection_reason : null,
            'is_mine' => $story->user_id === $viewer->id,
            'is_following' => (bool) ($story->is_following ?? false),
            // Whether the viewer has sent interest to the story's owner (the same interest as the profile page button).
            'interest_sent' => $story->user_id !== $viewer->id && (array_key_exists('interest_sent', $story->getAttributes())
                ? (bool) $story->interest_sent || (bool) ($story->owner_liked ?? false)
                : Interest::query()->where('user_id', $viewer->id)->where('target_user_id', $story->user_id)->exists()
                    || UserInteraction::query()->where('user_id', $viewer->id)->where('target_user_id', $story->user_id)->where('type', 'like')->exists()),
            'viewed' => (bool) ($story->viewed ?? false),
            'view_count' => (int) ($story->views_count ?? 0),
            'reaction' => $story->reactions->first()?->reaction,
            'reaction_count' => (int) ($story->reactions_count ?? $story->reactions()->count()),
            'comment_count' => (int) ($story->comments_count ?? tap($story->comments(), fn ($comments) => $this->excludeBlockedAuthors($comments, $viewer))->count()),
        ];
    }

    /**
     * A rejection reason is shown to the owner only when the story was rejected on or after
     * stories.rejection_reason_visible_from: earlier reasons were written as internal notes. The rejection time is the
     * latest "rejected" history row (preloaded as `rejected_at` by mine()), falling back to the last update.
     */
    private function rejectionReasonVisible(Story $story): bool
    {
        $rejectedAt = array_key_exists('rejected_at', $story->getAttributes())
            ? $story->getAttributes()['rejected_at']
            : $story->statusHistories()->where('to_status', 'rejected')->max('created_at');
        $rejectedAt = $rejectedAt !== null ? Carbon::parse($rejectedAt, 'UTC') : $story->updated_at;

        return $rejectedAt !== null && $rejectedAt->gte(Carbon::parse((string) config('stories.rejection_reason_visible_from'), 'UTC'));
    }

    /** Mirrors HomeController::isEligibleCounterpart for a story owner the viewer can already see (same rules as GET /home/profiles/{id}). */
    private function ownerProfileOpens(User $owner): bool
    {
        $owner->loadMissing('profile');
        $type = $owner->profile?->account_type;
        $adult = $owner->meetsAgeRule();

        return $owner->status === 'active'
            && $owner->is_verified
            && in_array($type, ['boy', 'girl'], true)
            && $adult
            && (! $owner->is_paid_host || ($owner->relationLoaded('hostCallPlan') ? $owner->hostCallPlan !== null : $owner->hostCallPlan()->exists()));
    }

    /** Comment counts shown to a viewer leave out comments by members blocked either way (they cannot see them). */
    private function excludeBlockedAuthors($comments, User $viewer): void
    {
        app(StoryAccessService::class)->excludeBlocked($comments, $viewer, 'story_comments.user_id');
    }
}
