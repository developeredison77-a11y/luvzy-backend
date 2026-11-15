<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Website\Home;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Website\Home\CreateCommunityPostRequest;
use App\Http\Requests\Api\Website\Home\CreateStoryCommentRequest;
use App\Http\Requests\Api\Website\Home\UpdateInteractionRequest;
use App\Http\Requests\Api\Website\Home\UpdatePresenceRequest;
use App\Http\Requests\Api\Website\Home\UpdateProfileRequest;
use App\Http\Requests\Api\Website\Home\UpdateStoryReactionRequest;
use App\Http\Requests\Api\Website\Home\UploadStoryRequest;
use App\Models\City;
use App\Models\CommunityPost;
use App\Models\Story;
use App\Models\StoryComment;
use App\Models\StoryReaction;
use App\Models\User;
use App\Models\UserInteraction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class HomeController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing('profile.cityRecord');
        $profile = $user->profile;
        abort_unless($user->status === 'active', 403);
        abort_unless(in_array($profile?->account_type, ['boy', 'girl'], true), 422);
        $viewerEligible = $this->isDiscoverableProfile($user);
        $counterpart = $profile?->account_type === 'boy' ? 'girl' : 'boy';
        $eligibleUsers = User::query()
            ->with('profile.cityRecord')
            ->where('status', 'active')
            ->whereKeyNot($user->id)
            ->whereHas('profile', function ($query) use ($counterpart): void {
                $query->where('account_type', $counterpart)
                    ->whereNotNull('date_of_birth')
                    ->whereDate('date_of_birth', '<=', now()->subYears(18)->toDateString());
                $this->whereProfileHasCity($query);
            });
        if (! $viewerEligible) {
            $eligibleUsers->whereRaw('1 = 0');
        }
        $peopleCount = (clone $eligibleUsers)->count();
        $onlineCount = (clone $eligibleUsers)->where('presence_status', 'online')->count();
        $people = $eligibleUsers->orderByDesc('presence_status')->orderByDesc('users.created_at')->limit(90)->get()
            ->filter(fn (User $person): bool => $this->hasUsableCity($this->profileCity($person)))
            ->take(30)
            ->values();
        $eligibleIds = $people->modelKeys();
        $myInteractions = UserInteraction::query()->where('user_id', $user->id)->get(['target_user_id', 'type']);
        $receivedInterestsQuery = UserInteraction::query()
            ->where('target_user_id', $user->id)
            ->where('type', 'interest')
            ->whereHas('user', fn ($query) => $query->where('status', 'active'))
            ->whereHas('user.profile', function ($query) use ($counterpart): void {
                $query->where('account_type', $counterpart)
                    ->whereNotNull('date_of_birth')
                    ->whereDate('date_of_birth', '<=', now()->subYears(18)->toDateString());
                $this->whereProfileHasCity($query);
            });
        if (! $viewerEligible) {
            $receivedInterestsQuery->whereRaw('1 = 0');
        }
        $interestCount = (clone $receivedInterestsQuery)->count();
        $receivedInterests = $receivedInterestsQuery
            ->with('user.profile.cityRecord')
            ->latest()
            ->limit(36)
            ->get()
            ->filter(fn (UserInteraction $interaction): bool => $this->hasUsableCity($this->profileCity($interaction->user)))
            ->take(12)
            ->pluck('user')
            ->filter();
        $followingIds = $myInteractions->pluck('target_user_id')->unique()->values();
        $storyRows = Story::query()
            ->whereIn('user_id', $viewerEligible ? [...$eligibleIds, $user->id] : [])
            ->where('status', 'active')
            ->whereNotNull('media_path')
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', now())
            ->whereHas('user', fn ($query) => $query->where('status', 'active'))
            ->with([
                'user.profile',
                'reactions' => fn ($query) => $query->where('user_id', $user->id),
                'comments' => fn ($query) => $query->with('user:id,name')->latest()->limit(20),
            ])
            ->withCount('reactions')
            ->latest()
            ->limit(40)
            ->get();
        $posts = CommunityPost::query()
            ->whereHas('user', fn ($query) => $query->where('status', 'active'))
            ->whereHas('user.profile', fn ($query) => $query
                ->whereNotNull('date_of_birth')
                ->whereDate('date_of_birth', '<=', now()->subYears(18)->toDateString()))
            ->when(! $viewerEligible, fn ($query) => $query->whereRaw('1 = 0'))
            ->with('user.profile')
            ->latest()
            ->limit(20)
            ->get();
        $walletCoins = (int) DB::table('wallet_accounts')
            ->where('user_id', $user->id)
            ->where('asset_type', 'coins')
            ->where('is_active', true)
            ->sum('balance_units');

        return response()->json([
            'profile' => $this->profilePayload($user),
            'profile_complete' => $viewerEligible,
            'people' => $people->map(fn (User $person): array => $this->profilePayload($person)),
            'people_count' => $peopleCount,
            'online_count' => $onlineCount,
            'interest_count' => $interestCount,
            'liked_ids' => $myInteractions->where('type', 'like')->pluck('target_user_id')->values(),
            'interests_sent' => $myInteractions->where('type', 'interest')->pluck('target_user_id')->values(),
            'interested_people' => $receivedInterests->map(fn (User $person): array => $this->profilePayload($person)),
            'following_ids' => $followingIds,
            'stories' => $storyRows->map(fn (Story $story): array => $this->storyPayload($story, $user->id)),
            'posts' => $posts->map(fn (CommunityPost $post): array => [
                'id' => $post->id,
                'body' => $post->body,
                'created_at' => $post->created_at?->toISOString(),
                // Community updates are visible to signed-in adults; profile
                // details remain limited to the owner's eligible matches.
                'author' => [
                    'id' => $post->user->id,
                    'name' => $post->user->name,
                ],
            ]),
            'wallet_coins' => $walletCoins,
        ]);
    }

    public function profile(Request $request, User $user): JsonResponse
    {
        $viewer = $request->user()->loadMissing('profile.cityRecord');
        abort_unless($viewer->status === 'active' && $this->isDiscoverableProfile($viewer), 403);
        $user->loadMissing('profile.cityRecord');
        abort_unless($user->status === 'active' && $this->isEligibleCounterpart($viewer, $user), 404);

        $interactions = UserInteraction::query()
            ->where('user_id', $viewer->id)
            ->where('target_user_id', $user->id)
            ->pluck('type');

        return response()->json([
            'data' => $this->profilePayload($user),
            'liked' => $interactions->contains('like'),
            'interest_sent' => $interactions->contains('interest'),
        ]);
    }

    public function interaction(UpdateInteractionRequest $request, User $target): JsonResponse
    {
        $current = $request->user();
        abort_unless($this->isDiscoverableProfile($current), 403);
        abort_unless($target->status === 'active' && $target->id !== $current->id, 404);
        abort_unless($this->isEligibleCounterpart($current, $target), 404);
        $data = $request->validated();

        if ($data['active']) {
            DB::table('user_interactions')->insertOrIgnore([
                'user_id' => $current->id,
                'target_user_id' => $target->id,
                'type' => $data['type'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } else {
            UserInteraction::query()->where([
                'user_id' => $current->id,
                'target_user_id' => $target->id,
                'type' => $data['type'],
            ])->delete();
        }

        return response()->json(['active' => $data['active']]);
    }

    public function presence(UpdatePresenceRequest $request): JsonResponse
    {
        abort_unless($this->isDiscoverableProfile($request->user()), 403);
        $online = $request->validated('online');
        $request->user()->forceFill(['presence_status' => $online ? 'online' : 'offline'])->save();

        return response()->json(['online' => $online]);
    }

    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        $data = $request->validated();
        $profile = $request->user()->profile()->firstOrCreate([], ['account_type' => null]);
        $cityName = trim($data['city']);
        $canonicalCity = City::query()->active()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($cityName)])
            ->first(['id', 'name']);
        $profile->fill([
            'date_of_birth' => $data['date_of_birth'],
            'city' => $canonicalCity?->name ?? $cityName,
            'city_id' => $canonicalCity?->id,
            'bio' => isset($data['bio']) ? trim($data['bio']) : null,
            'occupation' => isset($data['occupation']) ? trim($data['occupation']) : null,
            'interests' => $data['interests'] ?? $profile->interests,
        ])->save();

        return response()->json(['message' => 'Profile updated.']);
    }

    public function createPost(CreateCommunityPostRequest $request): JsonResponse
    {
        abort_unless($this->isDiscoverableProfile($request->user()), 403);
        $post = $request->user()->communityPosts()->create(['body' => trim($request->validated('body'))]);
        $post->load('user.profile');

        return response()->json(['data' => [
            'id' => $post->id,
            'body' => $post->body,
            'created_at' => $post->created_at?->toISOString(),
            'author' => ['id' => $post->user->id, 'name' => $post->user->name],
        ]], 201);
    }

    public function createStory(UploadStoryRequest $request): JsonResponse
    {
        abort_unless($this->isDiscoverableProfile($request->user()), 403);
        $file = $request->file('media');
        abort_unless($file instanceof UploadedFile, 422);
        $storedPath = null;
        try {
            $story = DB::transaction(function () use ($file, $request, &$storedPath): Story {
                $owner = User::query()->lockForUpdate()->findOrFail($request->user()->id);
                $recentBytes = (int) $owner->stories()
                    ->where('created_at', '>=', now()->subDay())
                    ->sum('media_size_bytes');
                abort_if($recentBytes + (int) $file->getSize() > 50 * 1024 * 1024, 429, 'Daily story upload limit reached.');

                $storedPath = $file->store('website/stories', 'local');
                if (! is_string($storedPath)) {
                    throw new \RuntimeException('Unable to store story media.');
                }

                return $owner->stories()->create([
                    'media_type' => str_starts_with((string) $file->getMimeType(), 'video/') ? 'video' : 'image',
                    'media_size_bytes' => $file->getSize(),
                    'media_path' => $storedPath,
                    'caption' => $request->validated('caption'),
                    'status' => 'active',
                    'expires_at' => now()->addHours(24),
                ]);
            });
        } catch (Throwable $exception) {
            if ($storedPath !== null) {
                try {
                    $disk = Storage::disk('local');
                    $cleanupFailed = ! $disk->delete($storedPath) && $disk->exists($storedPath);
                } catch (Throwable $cleanupException) {
                    $cleanupFailed = true;
                }
                if ($cleanupFailed) {
                    Log::error('A failed story transaction left an unreferenced media file for scheduled cleanup.', [
                        'path' => $storedPath,
                    ]);
                }
            }
            throw $exception;
        }

        $story->load('user.profile', 'reactions', 'comments.user')->loadCount('reactions');

        return response()->json(['data' => $this->storyPayload($story, $request->user()->id)], 201);
    }

    public function storyReaction(UpdateStoryReactionRequest $request, Story $story): JsonResponse
    {
        $viewer = $request->user();
        $this->authorizeStoryVisibility($viewer, $story);
        $data = $request->validated();

        if ($data['active']) {
            DB::table('story_reactions')->updateOrInsert(
                ['story_id' => $story->id, 'user_id' => $viewer->id],
                ['reaction' => $data['reaction'], 'created_at' => now(), 'updated_at' => now()],
            );
        } else {
            StoryReaction::query()->where('story_id', $story->id)->where('user_id', $viewer->id)->delete();
        }

        return response()->json(['active' => $data['active'], 'reaction' => $data['active'] ? $data['reaction'] : null]);
    }

    public function createStoryComment(CreateStoryCommentRequest $request, Story $story): JsonResponse
    {
        $this->authorizeStoryVisibility($request->user(), $story);
        $comment = StoryComment::query()->create([
            'story_id' => $story->id,
            'user_id' => $request->user()->id,
            'body' => trim($request->validated('body')),
        ])->load('user');

        return response()->json(['data' => [
            'id' => $comment->id,
            'body' => $comment->body,
            'created_at' => $comment->created_at?->toISOString(),
            'author' => ['id' => $comment->user->id, 'name' => $comment->user->name],
        ]], 201);
    }

    public function storyMedia(Request $request, Story $story): StreamedResponse
    {
        abort_unless($request->user()->status === 'active', 403);
        $this->authorizeStoryVisibility($request->user(), $story);

        return Storage::disk('local')->response($story->media_path, null, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }

    public function profilePhoto(Request $request, User $user): StreamedResponse
    {
        abort_unless($request->user()->status === 'active', 403);
        abort_unless($this->isDiscoverableProfile($request->user()), 403);
        abort_unless($user->status === 'active' && $user->profile_image_path !== null, 404);
        abort_unless($this->isEligibleCounterpart($request->user(), $user) || $request->user()->is($user), 404);

        return Storage::disk('local')->response($user->profile_image_path, null, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }

    private function profilePayload(User $user): array
    {
        $profile = $user->profile;
        $dateOfBirth = $profile?->date_of_birth;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'age' => $dateOfBirth?->age,
            'city' => $this->profileCity($user) ?? '',
            'bio' => $profile?->bio ?? '',
            'work' => $profile?->occupation ?? '',
            'interests' => $profile?->interests ?? [],
            'photo' => $user->profile_image_path ? route('api.website.home.profile-photo', ['user' => $user->id]) : null,
            'role' => $profile?->account_type,
            'online' => $user->presence_status === 'online',
            'verified' => $user->phone_verified_at !== null,
        ];
    }

    private function storyPayload(Story $story, int $viewerId): array
    {
        $story->loadMissing('user.profile');
        $reaction = $story->relationLoaded('reactions')
            ? $story->reactions->first()?->reaction
            : $story->reactions()->where('user_id', $viewerId)->value('reaction');
        $reactionCount = array_key_exists('reactions_count', $story->getAttributes())
            ? (int) $story->reactions_count
            : $story->reactions()->count();
        $comments = $story->relationLoaded('comments')
            ? $story->comments->reverse()->values()
            : $story->comments()->with('user:id,name')->latest()->limit(20)->get()->reverse()->values();

        return [
            'id' => $story->id,
            'user_id' => $story->user_id,
            'author' => $this->profilePayload($story->user),
            'caption' => $story->caption,
            'media_type' => $story->media_type,
            'media_url' => route('api.website.home.story-media', ['story' => $story->id]),
            'expires_at' => $story->expires_at?->toISOString(),
            'is_mine' => $story->user_id === $viewerId,
            'reaction' => $reaction,
            'reaction_count' => $reactionCount,
            'comments' => $comments->map(fn (StoryComment $comment): array => [
                'id' => $comment->id,
                'body' => $comment->body,
                'created_at' => $comment->created_at?->toISOString(),
                'author' => ['id' => $comment->user->id, 'name' => $comment->user->name],
            ]),
        ];
    }

    private function authorizeStoryVisibility(User $viewer, Story $story): void
    {
        abort_unless($viewer->status === 'active' && $this->isDiscoverableProfile($viewer), 403);
        abort_unless($story->status === 'active' && $story->media_path !== null, 404);
        abort_unless($story->expires_at !== null && $story->expires_at->isFuture(), 404);
        $author = $story->user()->where('status', 'active')->with('profile')->first();
        abort_unless($author && ($author->is($viewer) || $this->isEligibleCounterpart($viewer, $author)), 404);
    }

    private function isEligibleCounterpart(User $viewer, User $target): bool
    {
        $viewerType = $viewer->profile?->account_type;
        $targetProfile = $target->profile;

        return $this->isDiscoverableProfile($viewer)
            && in_array($viewerType, ['boy', 'girl'], true)
            && $targetProfile?->account_type === ($viewerType === 'boy' ? 'girl' : 'boy')
            && $this->hasUsableCity($this->profileCity($target))
            && $targetProfile?->date_of_birth?->age >= 18;
    }

    private function isDiscoverableProfile(User $user): bool
    {
        $profile = $user->profile;

        return in_array($profile?->account_type, ['boy', 'girl'], true)
            && $this->hasUsableCity($this->profileCity($user))
            && $profile?->date_of_birth?->age >= 18;
    }

    private function whereProfileHasCity(Builder $query): void
    {
        $query->where(function (Builder $query): void {
            $query->where(function (Builder $query): void {
                $query->whereNotNull('city')->whereRaw("TRIM(city) <> ''");
            })->orWhereHas('cityRecord', fn (Builder $cityQuery) => $cityQuery->where('is_active', true)->whereRaw("TRIM(name) <> ''"));
        });
    }

    private function hasUsableCity(?string $city): bool
    {
        if ($city === null) {
            return false;
        }

        $normalized = preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $city);

        return $normalized !== null && $normalized !== '';
    }

    private function profileCity(User $user): ?string
    {
        $user->loadMissing('profile.cityRecord');
        $profile = $user->profile;

        return $profile?->cityRecord?->is_active
            ? $profile->cityRecord->name
            : $profile?->city;
    }
}
