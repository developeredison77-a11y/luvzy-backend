<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Website\Home;

use App\Events\MemberPresenceChanged;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Website\Home\RandomCallModeRequest;
use App\Http\Requests\Api\Website\Home\UpdateCommunicationSettingsRequest;
use App\Http\Requests\Api\Website\Home\UpdateInteractionRequest;
use App\Http\Requests\Api\Website\Home\UpdatePresenceRequest;
use App\Http\Requests\Api\Website\Home\UpdateProfileRequest;
use App\Models\Interest;
use App\Models\Story;
use App\Models\StoryComment;
use App\Models\StorySetting;
use App\Models\User;
use App\Models\UserInteraction;
use App\Models\UserProfile;
use App\Services\Calls\CalleeReachability;
use App\Services\Calls\CallService;
use App\Services\Calls\MissedCallPresenceGuard;
use App\Services\HostCallPricingService;
use App\Services\Legal\HostTermsService;
use App\Services\Notifications\GirlOnlineAlerts;
use App\Services\Notifications\MemberNotificationService;
use App\Services\Presence\PresenceRecorder;
use App\Services\Realtime\PresencePayload;
use App\Services\Safety\UserBlockService;
use App\Services\Stories\StoryAccessService;
use App\Support\MemberPhoto;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class HomeController extends Controller
{
    public function activeProfiles(Request $request, HostCallPricingService $pricing): JsonResponse
    {
        $viewer = $request->user();
        abort_unless($this->mayBrowseActiveProfiles($viewer), 403);
        $viewer->loadMissing('profile');
        $targetType = $viewer->profile?->account_type === 'girl' ? 'boy' : 'girl';

        $onlineProfiles = User::query()
            ->with(['profile', 'hostCallPlan'])
            ->where('status', 'active')
            ->where('explore_visible', true)
            ->when($targetType !== 'boy', function (Builder $query): void {
                $query->where(fn (Builder $eligible) => $eligible->where('is_paid_host', false)->orWhereHas('hostCallPlan'));
                // Online means reachable now: switched online on an active, verified account (one rule with call creation).
                app(CalleeReachability::class)->scope($query);
                // A host who has not accepted the current Host Terms is locked out of the app: she is offline.
                app(HostTermsService::class)->whereAcceptedCurrent($query);
            })
            ->where('is_verified', true)
            ->whereKeyNot($viewer->id)
            ->whereHas('profile', function (Builder $query) use ($targetType): void {
                $query->where('account_type', $targetType);
                UserProfile::whereAgeAllowed($query);
                $this->whereProfileHasCity($query);
            });
        $this->excludeBlocked($onlineProfiles, $viewer);

        $onlineCount = (clone $onlineProfiles)->count();
        // `limit`: Home's carousel asks for the first few only; the full list is the /online page. Without it
        // (the mobile app) everyone is returned as before. online_count is always the full number.
        $limit = $request->validate(['limit' => ['sometimes', 'integer', 'min:1', 'max:100']])['limit'] ?? null;
        $profiles = $onlineProfiles->orderBy('users.order_number')->orderBy('users.id')->when($limit !== null, fn (Builder $query) => $query->limit((int) $limit))->get();
        $likedIds = UserInteraction::query()
            ->where('user_id', $viewer->id)
            ->where('type', 'like')
            ->whereIn('target_user_id', $profiles->modelKeys())
            ->pluck('target_user_id')
            ->all();
        $interestedIds = Interest::query()
            ->where('user_id', $viewer->id)
            ->whereIn('target_user_id', $profiles->modelKeys())
            ->pluck('target_user_id')
            ->all();
        // A like (Home's heart) and an interest (profile page) are one "interested" state for every profile type.
        $likedIds = array_values(array_unique([...$likedIds, ...$interestedIds]));

        return response()->json([
            'data' => $profiles->map(function (User $person) use ($likedIds, $interestedIds, $pricing): array {
                $profileKey = $this->profileKey($person);
                $plan = $person->is_paid_host ? $pricing->getHostPlan($person) : null;

                return [
                    // The member reference GET /home/profiles/{member} accepts, as Explore and Favorites already return it.
                    'id' => $person->id,
                    'handle' => $person->handle(),
                    'profile_key' => $profileKey,
                    'name' => $person->name,
                    'age' => $person->displayAge(),
                    'photo' => MemberPhoto::route('api.website.home.active-profiles.photo', $person, ['profileKey' => $profileKey]),
                    'online' => true,
                    'verified' => $person->profile?->account_type === 'boy' ? true : $person->is_verified,
                    'is_paid_host' => $person->is_paid_host,
                    'liked' => in_array($person->id, $likedIds, true),
                    'interested' => in_array($person->id, $interestedIds, true),
                    'video_call_enabled' => $person->video_call_enabled,
                    'audio_call_enabled' => $person->audio_call_enabled,
                    // Only offer Chat when it can open (e.g. not for a boy who has not saved his date of birth).
                    'chat_enabled' => $person->canChat(),
                    'coins_per_minute_video' => $plan ? $pricing->getVideoRate($person) : null,
                    'coins_per_minute_audio' => $plan ? $pricing->getAudioRate($person) : null,
                    'host_call_plan' => $plan ? $pricing->toPublicSnapshot($plan) : null,
                    'chat_coins_per_package' => $plan ? (int) $plan->chat_coins_per_package : null,
                    'chat_message_limit' => $plan ? (int) $plan->chat_message_limit : null,
                ];
            })->all(),
            'online_count' => $onlineCount,
        ]);
    }

    public function favorites(Request $request): JsonResponse
    {
        $viewer = $request->user();
        abort_unless($this->mayBrowseActiveProfiles($viewer), 403);
        $viewer->loadMissing('profile');
        $targetType = $viewer->profile?->account_type === 'girl' ? 'boy' : 'girl';
        $favoriteIds = UserInteraction::query()
            ->where('user_id', $viewer->id)
            ->where('type', 'like')
            ->pluck('target_user_id');
        $favoriteIds = $favoriteIds->merge(Interest::query()
            ->where('user_id', $viewer->id)
            ->pluck('target_user_id'))
            ->unique()
            ->values();

        $profiles = User::query()
            ->with(['profile', 'hostCallPlan'])
            ->whereIn('users.id', $favoriteIds)
            ->where('users.status', 'active')
            ->where('users.is_verified', true)
            ->whereKeyNot($viewer->id)
            ->when($targetType !== 'boy', function (Builder $query): void {
                $query->where(fn (Builder $eligible) => $eligible->where('is_paid_host', false)->orWhereHas('hostCallPlan'));
                // Online means reachable now: switched online on an active, verified account (one rule with call creation).
                app(CalleeReachability::class)->scope($query);
                // A host who has not accepted the current Host Terms is locked out of the app: she is offline.
                app(HostTermsService::class)->whereAcceptedCurrent($query);
            })
            ->whereHas('profile', function (Builder $query) use ($targetType): void {
                $query->where('account_type', $targetType);
                UserProfile::whereAgeAllowed($query);
            })
            ->tap(fn (Builder $query) => $this->excludeBlocked($query, $viewer))
            ->orderBy('users.order_number')
            ->orderBy('users.id')
            ->get();

        // The list keeps every favorite the member saved; `id` (and can_open) only say whether the profile can
        // actually be opened right now, i.e. whether GET /home/profiles/{id} would answer 200 for this viewer.
        $this->preloadReachable($profiles);

        return response()->json(['data' => $profiles->map(function (User $person) use ($viewer): array {
            $profileKey = $this->profileKey($person);
            // Also false for every favorite when the viewer's own profile is incomplete (the endpoint answers 403).
            $canOpen = $this->isEligibleCounterpart($viewer, $person);

            return [
                'id' => $canOpen ? $person->id : null,
                'handle' => $canOpen ? $person->handle() : null,
                'can_open' => $canOpen,
                'profile_key' => $profileKey,
                'name' => $person->name,
                'age' => $person->displayAge(),
                'city' => $this->profileCity($person) ?? '',
                'photo' => MemberPhoto::route('api.website.home.active-profiles.photo', $person, ['profileKey' => $profileKey]),
                'online' => $person->profile?->account_type === 'boy' || $this->girlReachable($person),
                'verified' => $person->is_verified,
                'role' => $person->profile?->account_type,
            ];
        })->all()]);
    }

    /**
     * Members who liked the viewer or showed interest in them, newest first. Only members the viewer may see and open
     * are listed (the same rules as Explore and GET /home/profiles/{id}): active, verified, the opposite profile type,
     * adults, paid hosts with a call plan, and nobody blocked in either direction.
     */
    public function likesReceived(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $viewer = $request->user()->loadMissing('profile');
        abort_unless($this->mayBrowseActiveProfiles($viewer), 403);
        $targetType = $viewer->profile?->account_type === 'girl' ? 'boy' : 'girl';

        $likes = DB::table('user_interactions')
            ->select('user_id', 'created_at', DB::raw('1 as is_like'), DB::raw('0 as is_interest'))
            ->where('target_user_id', $viewer->id)
            ->where('type', 'like');
        $interests = DB::table('interests')
            ->select('user_id', 'created_at', DB::raw('0 as is_like'), DB::raw('1 as is_interest'))
            ->where('target_user_id', $viewer->id);
        $received = DB::query()
            ->fromSub($likes->unionAll($interests), 'received_rows')
            ->select('user_id', DB::raw('MAX(created_at) as received_at'), DB::raw('MAX(is_like) as liked_you'), DB::raw('MAX(is_interest) as interested_in_you'))
            ->groupBy('user_id');

        $query = User::query()
            ->with(['profile', 'hostCallPlan'])
            ->joinSub($received, 'received', 'received.user_id', '=', 'users.id')
            ->select('users.*', 'received.received_at', 'received.liked_you', 'received.interested_in_you')
            ->where('users.status', 'active')
            ->where('users.is_verified', true)
            ->whereKeyNot($viewer->id)
            ->where(fn (Builder $eligible) => $eligible->where('users.is_paid_host', false)->orWhereHas('hostCallPlan'))
            ->whereHas('profile', function (Builder $profile) use ($targetType): void {
                $profile->where('account_type', $targetType);
                UserProfile::whereAgeAllowed($profile);
            })
            ->tap(fn (Builder $members) => $this->excludeBlocked($members, $viewer));

        if (isset($filters['q']) && trim($filters['q']) !== '') {
            $term = addcslashes(trim($filters['q']), '\\%_');
            $query->where(function (Builder $search) use ($term): void {
                $search->where('users.name', 'like', '%'.$term.'%')
                    ->orWhereHas('profile', fn (Builder $profile) => $profile
                        ->where('city', 'like', '%'.$term.'%')
                        ->orWhere('occupation', 'like', '%'.$term.'%'));
            });
        }

        $profiles = $query->orderByDesc('received.received_at')->orderByDesc('users.id')->paginate($filters['per_page'] ?? 24);
        $pageIds = $profiles->getCollection()->modelKeys();
        $likedBackIds = UserInteraction::query()->where('user_id', $viewer->id)->where('type', 'like')
            ->whereIn('target_user_id', $pageIds)->pluck('target_user_id')
            ->merge(Interest::query()->where('user_id', $viewer->id)->whereIn('target_user_id', $pageIds)->pluck('target_user_id'))
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->all();

        $this->preloadReachable($profiles->getCollection());
        $data = $profiles->getCollection()->map(function (User $person) use ($likedBackIds): array {
            $receivedAt = $person->getAttribute('received_at');

            return array_merge($this->profilePayload($person), [
                // Only verified members reach this list (see the query above).
                'verified' => true,
                'liked_you' => (bool) $person->getAttribute('liked_you'),
                'interested_in_you' => (bool) $person->getAttribute('interested_in_you'),
                'received_at' => $receivedAt ? Carbon::parse($receivedAt)->toISOString() : null,
                'liked_back' => in_array((int) $person->id, $likedBackIds, true),
            ]);
        })->values()->all();

        return response()->json([
            'data' => $data,
            'meta' => ['current_page' => $profiles->currentPage(), 'last_page' => $profiles->lastPage(), 'total' => $profiles->total()],
        ]);
    }

    public function randomCallProfiles(RandomCallModeRequest $request, HostCallPricingService $pricing): JsonResponse
    {
        $mode = $request->validated('mode', 'video');
        $availabilityColumn = $mode === 'audio' ? 'audio_call_enabled' : 'video_call_enabled';
        $viewer = $request->user();
        abort_unless($this->mayBrowseActiveProfiles($viewer), 403);

        $onlineGirls = User::query()
            ->with(['profile', 'hostCallPlan'])
            ->where('status', 'active')
            ->where('explore_visible', true)
            ->where(fn (Builder $query) => $query->where('is_paid_host', false)->orWhereHas('hostCallPlan'))
            ->where('is_verified', true)
            ->where($availabilityColumn, true)
            ->tap(fn (Builder $query) => app(CalleeReachability::class)->scope($query))
            ->whereKeyNot($viewer->id)
            ->whereNotNull('profile_image_path')
            ->whereHas('profile', function (Builder $query): void {
                $query->where('account_type', 'girl')
                    ->where(fn ($age) => UserProfile::whereAgeAllowed($age));
            });
        // Every candidate is a girl: one who has not accepted the current Host Terms is locked out, so she is offline.
        app(HostTermsService::class)->whereAcceptedCurrent($onlineGirls);
        $this->excludeBlocked($onlineGirls, $viewer);

        $girls = (clone $onlineGirls)
            ->orderBy('users.order_number')
            ->orderBy('users.id')
            ->get();
        // Every paid-host candidate has a plan (see the query above): the minimum rates come from SQL, not PHP.
        $rates = DB::table('host_call_plans')
            ->whereIn('id', (clone $onlineGirls)->where('users.is_paid_host', true)->select('users.host_call_plan_id'))
            ->selectRaw('MIN(video_coins_per_minute) as min_video, MIN(audio_coins_per_minute) as min_audio')
            ->first();
        $minimumVideoRate = $rates?->min_video === null ? null : (int) $rates->min_video;
        $minimumAudioRate = $rates?->min_audio === null ? null : (int) $rates->min_audio;
        $minimumCoinsPerMinute = $mode === 'audio' ? $minimumAudioRate : $minimumVideoRate;

        return response()->json([
            'data' => $girls->map(function (User $girl) use ($pricing, $mode): array {
                $profileKey = $this->profileKey($girl);
                $plan = $girl->is_paid_host ? $pricing->getHostPlan($girl) : null;

                return [
                    'profile_key' => $profileKey,
                    'name' => $girl->name,
                    'age' => $girl->displayAge(),
                    'photo' => MemberPhoto::route('api.website.home.random-call-profile-photo', $girl, ['profileKey' => $profileKey, 'mode' => $mode]),
                    'is_paid_host' => $girl->is_paid_host,
                    'coins_per_minute_video' => $plan ? $pricing->getVideoRate($girl) : null,
                    'coins_per_minute_audio' => $plan ? $pricing->getAudioRate($girl) : null,
                    'host_call_plan' => $plan ? $pricing->toPublicSnapshot($plan) : null,
                ];
            })->all(),
            'mode' => $mode,
            'minimum_coins_per_minute' => $minimumCoinsPerMinute === null ? null : (int) $minimumCoinsPerMinute,
            'minimum_coins_per_minute_video' => $minimumVideoRate === null ? null : (int) $minimumVideoRate,
            'minimum_coins_per_minute_audio' => $minimumAudioRate === null ? null : (int) $minimumAudioRate,
        ]);
    }

    public function randomCallProfilePhoto(RandomCallModeRequest $request, string $profileKey): Response
    {
        $mode = $request->validated('mode', 'video');
        $availabilityColumn = $mode === 'audio' ? 'audio_call_enabled' : 'video_call_enabled';
        $viewer = $request->user();
        abort_unless($this->mayBrowseActiveProfiles($viewer), 403);

        $girl = $this->resolveProfileKey($profileKey);
        $girl->loadMissing(['profile', 'hostCallPlan']);
        abort_unless(
            $girl->status === 'active'
            && $girl->is_verified
            && (! $girl->is_paid_host || $girl->hostCallPlan !== null)
            && $girl->{$availabilityColumn}
            && $girl->presence_status === 'online'
            && $girl->profile?->account_type === 'girl'
            && $girl->meetsAgeRule()
            && $girl->profile_image_path !== null,
            404,
        );
        abort_if($this->isBlockedEitherWay($viewer, $girl), 404);

        return MemberPhoto::response($request, $girl->profile_image_path);
    }

    public function activeProfileLike(Request $request, string $profileKey): JsonResponse
    {
        $viewer = $request->user();
        abort_unless($this->mayBrowseActiveProfiles($viewer), 403);
        $viewer->loadMissing('profile');
        $targetType = $viewer->profile?->account_type === 'girl' ? 'boy' : 'girl';

        $person = $this->resolveProfileKey($profileKey);
        $person->loadMissing(['profile', 'hostCallPlan']);
        abort_unless(
            $person->status === 'active'
            && $person->is_verified
            && $person->profile?->account_type === $targetType
            && $person->meetsAgeRule()
            && ($targetType === 'boy' || (
                $person->is_verified
                && (! $person->is_paid_host || $person->hostCallPlan !== null)
                && $person->presence_status === 'online'
            )),
            404,
        );
        $data = $request->validate(['active' => ['required', 'boolean']]);
        // A block hides each member from the other, and a host who has not accepted the current Host Terms takes no new like (undoing an old like still works).
        abort_if($data['active'] && ($this->isBlockedEitherWay($viewer, $person) || app(HostTermsService::class)->requiresAcceptance($person)), 404);

        if ($data['active']) {
            $created = DB::table('user_interactions')->insertOrIgnore([
                'user_id' => $viewer->id,
                'target_user_id' => $person->id,
                'type' => 'like',
                'created_at' => now(),
                'updated_at' => now(),
            ]) > 0;
            if ($created) {
                $this->notifyProfileInteraction($viewer, $person, 'like');
            }
        } else {
            UserInteraction::query()->where([
                'user_id' => $viewer->id,
                'target_user_id' => $person->id,
                'type' => 'like',
            ])->delete();
        }
        // The heart replaces any interest sent from the profile page, so turning it off withdraws both.
        Interest::query()->where('user_id', $viewer->id)
            ->where('target_user_id', $person->id)
            ->delete();

        return response()->json(['active' => $data['active']]);
    }

    public function activeProfileInterest(Request $request, string $profileKey): JsonResponse
    {
        $viewer = $request->user();
        abort_unless($this->mayBrowseActiveProfiles($viewer), 403);
        $viewer->loadMissing('profile');
        $targetType = $viewer->profile?->account_type === 'girl' ? 'boy' : 'girl';
        $person = $this->resolveProfileKey($profileKey);
        $person->loadMissing(['profile', 'hostCallPlan']);
        abort_unless(
            $person->status === 'active'
            && $person->id !== $viewer->id
            && $person->profile?->account_type === $targetType
            && $person->meetsAgeRule()
            && $person->is_verified
            && ($targetType === 'boy' || (
                (! $person->is_paid_host || $person->hostCallPlan !== null)
                && $person->presence_status === 'online'
            )),
            404,
        );
        $data = $request->validate(['active' => ['required', 'boolean']]);
        abort_if($data['active'] && ($this->isBlockedEitherWay($viewer, $person) || app(HostTermsService::class)->requiresAcceptance($person)), 404);

        if ($data['active']) {
            $created = Interest::query()->firstOrCreate([
                'user_id' => $viewer->id,
                'target_user_id' => $person->id,
            ])->wasRecentlyCreated;
            if ($created) {
                $this->notifyProfileInteraction($viewer, $person, 'interest');
            }
        } else {
            Interest::query()->where('user_id', $viewer->id)
                ->where('target_user_id', $person->id)
                ->delete();
        }

        return response()->json(['active' => $data['active']]);
    }

    public function activeProfilePhoto(Request $request, string $profileKey): Response
    {
        $viewer = $request->user();
        abort_unless($this->mayBrowseActiveProfiles($viewer), 403);
        $viewer->loadMissing('profile');
        $targetType = $viewer->profile?->account_type === 'girl' ? 'boy' : 'girl';
        $person = $this->resolveProfileKey($profileKey);
        $person->loadMissing(['profile', 'hostCallPlan']);
        abort_unless(
            $person->status === 'active'
            && $person->is_verified
            && $person->profile?->account_type === $targetType
            && $person->meetsAgeRule()
            && ($targetType === 'boy' || (
                $person->is_verified
                && (! $person->is_paid_host || $person->hostCallPlan !== null)
                && $person->presence_status === 'online'
            ))
            && $person->profile_image_path !== null,
            404,
        );
        abort_if($this->isBlockedEitherWay($viewer, $person), 404);

        return MemberPhoto::response($request, $person->profile_image_path);
    }

    public function show(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing('profile');
        $profile = $user->profile;
        abort_unless($user->status === 'active', 403);
        abort_unless(in_array($profile?->account_type, ['boy', 'girl'], true), 422);
        $viewerEligible = $this->isDiscoverableProfile($user);
        $counterpart = $profile?->account_type === 'boy' ? 'girl' : 'boy';
        // Same visibility as Explore: verified, and a paid host only with a call plan (new sign-ups wait for review).
        $eligibleUsers = User::query()
            ->with('profile')
            ->where('status', 'active')
            ->where('is_verified', true)
            ->where(fn (Builder $eligible) => $eligible->where('is_paid_host', false)->orWhereHas('hostCallPlan'))
            ->where('explore_visible', true)
            ->whereKeyNot($user->id)
            ->whereHas('profile', function ($query) use ($counterpart): void {
                $query->where('account_type', $counterpart)
                    ->where(fn ($age) => UserProfile::whereAgeAllowed($age));
                $this->whereProfileHasCity($query);
            });
        if (! $viewerEligible) {
            $eligibleUsers->whereRaw('1 = 0');
        }
        $this->excludeBlocked($eligibleUsers, $user);
        $peopleCount = (clone $eligibleUsers)->count();
        // For a girl viewer (counterpart boy) both counts use the identical query: reuse the number.
        $onlineCount = $counterpart === 'boy'
            ? $peopleCount
            : app(CalleeReachability::class)->scope(clone $eligibleUsers)->count();
        $people = $eligibleUsers->orderByDesc('presence_status')->orderByDesc('users.created_at')->limit(90)->get()
            ->filter(fn (User $person): bool => $this->hasUsableCity($this->profileCity($person)))
            ->take(30)
            ->values();
        $eligibleIds = $people->modelKeys();
        $myInteractions = UserInteraction::query()->where('user_id', $user->id)->where('type', 'like')->get(['target_user_id', 'type']);
        $myInterests = Interest::query()->where('user_id', $user->id)->get(['target_user_id']);
        $receivedInterestsQuery = Interest::query()
            ->where('target_user_id', $user->id)
            ->whereHas('user', fn ($query) => $query->where('status', 'active')->where('is_verified', true))
            ->whereHas('user.profile', function ($query) use ($counterpart): void {
                $query->where('account_type', $counterpart)
                    ->where(fn ($age) => UserProfile::whereAgeAllowed($age));
                $this->whereProfileHasCity($query);
            });
        if (! $viewerEligible) {
            $receivedInterestsQuery->whereRaw('1 = 0');
        }
        $this->excludeBlocked($receivedInterestsQuery, $user, 'interests.user_id');
        $interestCount = (clone $receivedInterestsQuery)->count();
        $receivedInterests = $receivedInterestsQuery
            ->with('user.profile')
            ->latest()
            ->limit(36)
            ->get()
            ->filter(fn (Interest $interest): bool => $this->hasUsableCity($this->profileCity($interest->user)))
            ->take(12)
            ->pluck('user')
            ->filter();
        $followingIds = UserInteraction::query()->where('user_id', $user->id)->where('type', 'follow')->pluck('target_user_id')->values();
        $storyRows = Story::query()
            ->whereIn('user_id', $viewerEligible ? [...$eligibleIds, $user->id] : [])
            ->whereIn('status', ['approved', 'active'])
            ->whereNull('hidden_at')
            ->whereNotNull('media_path')
            ->where('expires_at', '>', now())
            ->whereNotNull('published_at')
            ->whereHas('user', fn ($query) => $query->where('status', 'active')->where('is_verified', true)
                ->where(fn ($host) => $host->where('is_paid_host', false)->orWhereHas('hostCallPlan')))
            ->when(! StorySetting::current()->enabled, fn ($query) => $query->whereRaw('1 = 0'))
            ->whereNotExists(function ($blocked) use ($user): void {
                $blocked->selectRaw('1')->from('user_interactions as story_blocks')
                    ->where('story_blocks.type', 'block')
                    ->where(function ($pair) use ($user): void {
                        $pair->whereColumn('story_blocks.user_id', 'stories.user_id')->where('story_blocks.target_user_id', $user->id)
                            ->orWhere('story_blocks.user_id', $user->id)->whereColumn('story_blocks.target_user_id', 'stories.user_id');
                    });
            })
            ->with([
                'user.profile',
                'reactions' => fn ($query) => $query->where('user_id', $user->id),
                'comments' => fn ($query) => $query->with('user:id,name')->tap(fn ($comments) => $this->excludeBlocked($comments, $user, 'story_comments.user_id'))->latest()->limit(20),
            ])
            ->withCount('reactions')
            // Stories go live at approval, so newest means most recently published, not most recently uploaded.
            ->orderByDesc('published_at')->orderByDesc('id')
            ->limit(40)
            ->get();
        $walletCoins = (int) DB::table('wallet_accounts')
            ->where('user_id', $user->id)
            ->where('asset_type', 'coins')
            ->where('is_active', true)
            ->sum('balance_units');

        $this->preloadReachable($people->concat($receivedInterests));

        return response()->json([
            'profile' => $this->profilePayload($user) + ['call_readiness' => $user->profile?->account_type === 'girl' ? app(CalleeReachability::class)->ringReadiness($user) : null],
            'profile_complete' => $viewerEligible,
            'people' => $people->map(fn (User $person): array => $this->profilePayload($person)),
            'people_count' => $peopleCount,
            'online_count' => $onlineCount,
            'interest_count' => $interestCount,
            'liked_ids' => $myInteractions->where('type', 'like')->pluck('target_user_id')->values(),
            'interests_sent' => $myInterests->pluck('target_user_id')->values(),
            'interested_people' => $receivedInterests->map(fn (User $person): array => $this->profilePayload($person)),
            'following_ids' => $followingIds,
            'stories' => $storyRows->map(fn (Story $story): array => $this->storyPayload($story, $user->id)),
            // Community posts were removed; the key stays for installed clients.
            'posts' => [],
            'wallet_coins' => $walletCoins,
        ]);
    }

    public function explore(Request $request, HostCallPricingService $pricing): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:160'],
            'interest' => ['nullable', 'string', 'max:100'],
            'age_range' => ['nullable', 'in:any,18-24,25-29,30+'],
            'actions' => ['sometimes', 'array', 'max:3'],
            'actions.*' => ['string', 'in:video,audio,chat'],
            'favorites_only' => ['sometimes', 'boolean'],
            'mutual_only' => ['sometimes', 'boolean'],
            'online_only' => ['sometimes', 'boolean'],
            // `recommended` (default) is the admin display order (`order_number`); `recent` is newest members first.
            'sort' => ['nullable', 'in:recommended,recent'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $viewer = $request->user()->loadMissing('profile');
        abort_unless($this->mayBrowseActiveProfiles($viewer), 403);
        $targetType = $viewer->profile->account_type === 'girl' ? 'boy' : 'girl';

        $eligible = User::query()
            ->select([
                'users.id', 'users.public_id', 'users.name', 'users.status', 'users.profile_image_path', 'users.is_verified',
                'users.is_paid_host', 'users.host_call_plan_id', 'users.presence_status', 'users.video_call_enabled',
                'users.audio_call_enabled', 'users.chat_enabled', 'users.order_number',
            ])
            ->where('users.status', 'active')
            ->where('users.is_verified', true)
            ->where('users.explore_visible', true)
            ->whereKeyNot($viewer->id)
            ->where(fn (Builder $query) => $query->where('users.is_paid_host', false)->orWhereHas('hostCallPlan'))
            ->whereHas('profile', function (Builder $query) use ($targetType): void {
                $query->where('account_type', $targetType);
                UserProfile::whereAgeAllowed($query);
            })
            ->whereNotExists(function ($blocked) use ($viewer): void {
                $blocked->selectRaw('1')->from('user_interactions as explore_blocks')
                    ->where('explore_blocks.type', 'block')
                    ->where(function ($pair) use ($viewer): void {
                        $pair->whereColumn('explore_blocks.user_id', 'users.id')->where('explore_blocks.target_user_id', $viewer->id)
                            ->orWhere('explore_blocks.user_id', $viewer->id)->whereColumn('explore_blocks.target_user_id', 'users.id');
                    });
            });

        $favoritesOnly = $request->boolean('favorites_only');
        if ($favoritesOnly) {
            $eligible->where(function (Builder $favorites) use ($viewer): void {
                $favorites->whereExists(function ($likes) use ($viewer): void {
                    $likes->selectRaw('1')->from('user_interactions as explore_likes')
                        ->where('explore_likes.user_id', $viewer->id)
                        ->whereColumn('explore_likes.target_user_id', 'users.id')
                        ->where('explore_likes.type', 'like');
                });
                $favorites->orWhereExists(function ($interests) use ($viewer): void {
                    $interests->selectRaw('1')->from('interests as explore_interests')
                        ->where('explore_interests.user_id', $viewer->id)
                        ->whereColumn('explore_interests.target_user_id', 'users.id');
                });
            });
        }

        // Online now (the website's /online page): girls who switched themselves Online. Boys have no
        // Online/Offline switch and always count as online, so for a girl this is the whole list.
        // A host who has not accepted the current Host Terms keeps a stored 'online' presence but is not offered.
        if ($request->boolean('online_only') && $targetType === 'girl') {
            app(CalleeReachability::class)->scope($eligible);
            app(HostTermsService::class)->whereAcceptedCurrent($eligible);
        }

        // Matches: both members liked (or showed interest in) each other.
        if ($request->boolean('mutual_only')) {
            $eligible->where(fn (Builder $mine) => $this->whereLikedBy($mine, (int) $viewer->id, 'users.id', 'mine'))
                ->where(fn (Builder $theirs) => $this->whereLikes($theirs, 'users.id', (int) $viewer->id, 'theirs'));
        }

        // City and Interest choices for the app's Explore filters: shared per counterpart role and cached,
        // so a page load never reads every profile.
        ['cities' => $cities, 'interests' => $interests] = $this->exploreFilterOptions($targetType);

        $query = (clone $eligible)->with(['profile', 'hostCallPlan']);
        if (isset($filters['q']) && trim($filters['q']) !== '') {
            $term = addcslashes(trim($filters['q']), '\\\\%_');
            $query->where(function (Builder $search) use ($term): void {
                $search->where('users.name', 'like', '%'.$term.'%')
                    ->orWhereHas('profile', fn (Builder $profile) => $profile
                        ->where('city', 'like', '%'.$term.'%')
                        ->orWhere('occupation', 'like', '%'.$term.'%')
                        ->orWhereRaw('CAST(interests AS CHAR) LIKE ?', ['%'.$term.'%']));
            });
        }
        if (isset($filters['city']) && $filters['city'] !== '') {
            $query->whereHas('profile', fn (Builder $profile) => $profile->where('city', $filters['city']));
        }
        if (isset($filters['interest']) && $filters['interest'] !== '') {
            $query->whereHas('profile', fn (Builder $profile) => $profile->whereJsonContains('interests', $filters['interest']));
        }
        match ($filters['age_range'] ?? 'any') {
            '18-24' => $query->whereHas('profile', fn (Builder $profile) => $profile
                ->whereDate('date_of_birth', '>', now()->subYears(25)->toDateString())
                ->whereDate('date_of_birth', '<=', now()->subYears(18)->toDateString())),
            '25-29' => $query->whereHas('profile', fn (Builder $profile) => $profile
                ->whereDate('date_of_birth', '>', now()->subYears(30)->toDateString())
                ->whereDate('date_of_birth', '<=', now()->subYears(25)->toDateString())),
            '30+' => $query->whereHas('profile', fn (Builder $profile) => $profile->whereDate('date_of_birth', '<=', now()->subYears(30)->toDateString())),
            default => null,
        };
        if (! empty($filters['actions'])) {
            $query->where(function (Builder $availability) use ($filters): void {
                foreach ($filters['actions'] as $action) {
                    $availability->orWhere('users.'.match ($action) {
                        'video' => 'video_call_enabled',
                        'audio' => 'audio_call_enabled',
                        default => 'chat_enabled',
                    }, true);
                }
            });
        }

        if (($filters['sort'] ?? 'recommended') === 'recent') {
            $query->orderByDesc('users.created_at')->orderByDesc('users.id');
        } else {
            $query->orderBy('users.order_number')->orderBy('users.id');
        }
        $profiles = $query->paginate($filters['per_page'] ?? 8);
        // The viewer's own like / interest per card, so Explore shows the same heart and Interest state as Home.
        $pageIds = $profiles->getCollection()->modelKeys();
        // Hosts on this page who have not accepted the current Host Terms (one query): no chat or calls on their card.
        $lockedHostIds = $targetType === 'girl' ? app(HostTermsService::class)->lockedAmong($pageIds) : [];
        $likedIds = UserInteraction::query()->where('user_id', $viewer->id)->where('type', 'like')
            ->whereIn('target_user_id', $pageIds)->pluck('target_user_id')->map(fn ($id): int => (int) $id)->all();
        $interestIds = Interest::query()->where('user_id', $viewer->id)
            ->whereIn('target_user_id', $pageIds)->pluck('target_user_id')->map(fn ($id): int => (int) $id)->all();
        $this->preloadReachable($profiles->getCollection());
        $profiles->getCollection()->transform(fn (User $person): array => array_merge(
            $this->profilePayload($person, in_array((int) $person->id, $lockedHostIds, true)),
            ['verified' => true],
            $this->contactPayload($person, $pricing, in_array((int) $person->id, $lockedHostIds, true)),
            [
                'liked' => in_array((int) $person->id, $likedIds, true),
                'interest_sent' => in_array((int) $person->id, $interestIds, true),
            ],
        ));

        return response()->json([
            'data' => $profiles->items(),
            'meta' => ['current_page' => $profiles->currentPage(), 'last_page' => $profiles->lastPage(), 'total' => $profiles->total()],
            'filters' => ['cities' => $cities, 'interests' => $interests],
        ]);
    }

    /** One member's profile. {member} is a handle ("meera-nair-k7x9q2mb"), a public code, or a numeric id. */
    public function profile(Request $request, string $member, HostCallPricingService $pricing): JsonResponse
    {
        $user = User::findByHandle($member) ?? abort(404);
        $viewer = $request->user()->loadMissing('profile');
        abort_unless($this->mayBrowseActiveProfiles($viewer), 403);
        $user->loadMissing('profile');
        abort_unless($user->status === 'active' && $user->is_verified && $this->isEligibleCounterpart($viewer, $user), 404);
        abort_if($this->isBlockedEitherWay($viewer, $user), 404);

        $interactions = UserInteraction::query()
            ->where('user_id', $viewer->id)
            ->where('target_user_id', $user->id)
            ->where('type', 'like')
            ->exists();
        $interestSent = Interest::query()->where('user_id', $viewer->id)->where('target_user_id', $user->id)->exists();
        $following = UserInteraction::query()
            ->where('user_id', $viewer->id)
            ->where('target_user_id', $user->id)
            ->where('type', 'follow')
            ->exists();

        $hostTermsLocked = app(HostTermsService::class)->requiresAcceptance($user);

        return response()->json([
            'data' => array_merge($this->profilePayload($user, $hostTermsLocked), $this->contactPayload($user, $pricing, $hostTermsLocked)),
            'liked' => $interactions,
            'interest_sent' => $interestSent,
            'following' => $following,
        ]);
    }

    /**
     * How a member can be reached (Explore cards and the profile page): the call types and chat they allow, and what a
     * paid host charges per minute (0 when the member is not a paid host). A paid host without a usable calling plan
     * cannot be called, so her call types are left out instead of failing the request.
     *
     * @return array{available_actions: list<string>, video_coins_per_minute: int, audio_coins_per_minute: int, host_call_plan: array<string, mixed>|null}
     */
    private function contactPayload(User $person, HostCallPricingService $pricing, bool $hostTermsLocked = false): array
    {
        $plan = null;
        // A host who has not accepted the current Host Terms is locked out of the app: no call or chat is offered.
        $callable = ! $hostTermsLocked;
        if ($person->is_paid_host) {
            try {
                $plan = $pricing->getHostPlan($person);
            } catch (ValidationException) {
                $callable = false;
            }
        }

        return [
            'available_actions' => array_values(array_filter([
                $callable && $person->video_call_enabled ? 'video' : null,
                $callable && $person->audio_call_enabled ? 'audio' : null,
                ! $hostTermsLocked && $person->canChat() ? 'chat' : null,
            ])),
            'video_coins_per_minute' => $plan ? (int) $plan->video_coins_per_minute : 0,
            'audio_coins_per_minute' => $plan ? (int) $plan->audio_coins_per_minute : 0,
            'host_call_plan' => $plan ? $pricing->toPublicSnapshot($plan) : null,
        ];
    }

    /**
     * Blocks a member, where there may be no conversation yet: messages only (`chat`) or everywhere (`all`). Any member
     * of the other role the blocker can open, or has really been in contact with whatever their status now (someone met
     * on a call or a story must stay blockable). Every id gets the same answer and only the id is echoed back, and no row
     * is written for anyone else, so neither this answer nor the blocked list reveals whether a member exists.
     */
    public function blockMember(Request $request, UserBlockService $blocks): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'min:1'],
            'scope' => ['required', 'string', 'in:chat,all'],
        ]);
        $current = $request->user()->loadMissing('profile');
        $target = User::query()->with('profile')->find((int) $data['user_id']);
        $otherRole = ['boy' => 'girl', 'girl' => 'boy'][$current->profile?->account_type] ?? null;
        if ($target !== null && $target->id !== $current->id && $otherRole !== null && $target->profile?->account_type === $otherRole
            && ($blocks->couldSee($current, $target, forBlocking: true) || $blocks->hasHadContact((int) $current->id, (int) $target->id))) {
            $blocks->add((int) $current->id, (int) $target->id, $data['scope'] === 'chat' ? UserBlockService::CHAT : UserBlockService::FULL);
        }

        return response()->json(['blocked' => $data['scope'], 'user_id' => (int) $data['user_id']]);
    }

    public function interaction(UpdateInteractionRequest $request, User $target, UserBlockService $blocks): JsonResponse
    {
        $current = $request->user();
        $data = $request->validated();
        abort_if($target->id === $current->id, 404);
        // Turning an interaction off (unblock, unfollow, unlike, withdraw interest) must always work, even when
        // the other member has since been suspended or stopped being an eligible counterpart.
        if ($data['active']) {
            abort_unless($this->mayBrowseActiveProfiles($current), 403);
            abort_unless($target->status === 'active', 404);
            abort_unless($this->isEligibleCounterpart($current, $target), 404);
            // Blocking follows POST /home/block: only a member the blocker could open or has met, so a block answer
            // never reveals an account (such as a girl awaiting verification) that every other path hides.
            abort_if($data['type'] === 'block' && ! $blocks->couldSee($current, $target, forBlocking: true)
                && ! $blocks->hasHadContact((int) $current->id, (int) $target->id), 404);
            // A member the LUVZY team has not verified (a girl waiting for verification) cannot be liked, followed or
            // sent interest, as on every other path to a member; blocking her stays possible.
            abort_if($data['type'] !== 'block' && ! $target->is_verified, 404);
            // Blocking is the one interaction that is allowed across (and toward) a blocked member.
            abort_if($data['type'] !== 'block' && $this->isBlockedEitherWay($current, $target), 404);
            // A host who has not accepted the current Host Terms takes no NEW like, follow or interest (undoing one still works).
            abort_if($data['type'] !== 'block' && app(HostTermsService::class)->requiresAcceptance($target), 404);
        }

        $created = false;
        if ($data['type'] === 'interest') {
            if ($data['active']) {
                $created = Interest::query()->firstOrCreate(['user_id' => $current->id, 'target_user_id' => $target->id])->wasRecentlyCreated;
            } else {
                Interest::query()->where('user_id', $current->id)->where('target_user_id', $target->id)->delete();
            }
        } elseif ($data['active'] && $data['type'] === 'block') {
            $blocks->add((int) $current->id, (int) $target->id);
        } elseif ($data['active']) {
            $created = DB::table('user_interactions')->insertOrIgnore([
                'user_id' => $current->id,
                'target_user_id' => $target->id,
                'type' => $data['type'],
                'created_at' => now(),
                'updated_at' => now(),
            ]) > 0;
        } else {
            UserInteraction::query()->where([
                'user_id' => $current->id,
                'target_user_id' => $target->id,
                'type' => $data['type'],
            ])->delete();
        }

        if ($created && in_array($data['type'], ['like', 'interest'], true)) {
            $this->notifyProfileInteraction($current, $target, $data['type']);
        }

        return response()->json(['active' => $data['active']]);
    }

    private function notifyProfileInteraction(User $actor, User $recipient, string $type): void
    {
        // A like or interest back makes it a match: both members hear about the match instead of a plain "New like".
        if ($this->likesOrInterested((int) $recipient->getKey(), (int) $actor->getKey())) {
            $pair = [(int) $actor->getKey(), (int) $recipient->getKey()];
            sort($pair);
            foreach ([[$recipient, $actor], [$actor, $recipient]] as [$member, $other]) {
                app(MemberNotificationService::class)->notifyKey(
                    $member,
                    'notifications.match.title',
                    'notifications.match.message',
                    ['name' => $other->name],
                    'profile.match',
                    ['actor_id' => (int) $other->getKey()],
                    'match:'.$pair[0].':'.$pair[1],
                    $other,
                    coalesceWhileUnread: true,
                );
            }

            return;
        }

        $isInterest = $type === 'interest';
        app(MemberNotificationService::class)->notifyKey(
            $recipient,
            $isInterest ? 'notifications.interest.title' : 'notifications.like.title',
            $isInterest ? 'notifications.interest.message' : 'notifications.like.message',
            ['name' => $actor->name],
            $isInterest ? 'profile.interest' : 'profile.like',
            ['actor_id' => (int) $actor->getKey()],
            'profile-'.$type.':'.$actor->getKey(),
            $actor,
            coalesceWhileUnread: true,
        );
    }

    public function presence(UpdatePresenceRequest $request): JsonResponse
    {
        abort_unless($this->isDiscoverableProfile($request->user()), 403);
        $request->user()->loadMissing('profile');
        $online = $request->user()->profile?->account_type === 'boy' || $request->validated('online');
        // A host in an ongoing call keeps her call-related status until it ends (stale calls are settled first).
        if ($request->user()->profile?->account_type === 'girl' && app(CallService::class)->hasOngoingCall($request->user())) {
            return response()->json([
                'message' => __('errors.presence.in_call'),
                'code' => 'presence_locked_in_call',
                'online' => $request->user()->presence_status === 'online',
            ], 409);
        }
        // A girl can only switch herself online while she owns a phone that can ring (going offline is always allowed).
        if ($online && $request->user()->profile?->account_type === 'girl') {
            $readiness = app(CalleeReachability::class)->ringReadiness($request->user());
            if (! $readiness['ready']) {
                return response()->json([
                    'message' => __('errors.presence.ring_device_required.'.$readiness['reason']),
                    'code' => 'ring_device_required',
                    'reason' => $readiness['reason'],
                ], 409);
            }
        }
        $before = $request->user()->presence_status;
        // Heartbeat first, then the status: the recorder leaves `wasChanged('presence_status')` set for the realtime middleware.
        $request->user()->forceFill(['last_seen_at' => now()])->save();
        app(PresenceRecorder::class)->change($request->user(), $online ? 'online' : 'offline', MemberPresenceChanged::SOURCE_MEMBER);
        // Switching herself online starts her run of unanswered calls over. Separate and guarded: it must never
        // fail the presence change (e.g. code deployed before the migration).
        if ($online) {
            $userId = (int) $request->user()->getKey();
            rescue(fn () => MissedCallPresenceGuard::resetStreak($userId), report: true);
        }
        app(GirlOnlineAlerts::class)->presenceChanged($request->user(), $before, $online ? 'online' : 'offline');
        // A host who goes offline stops every ring that is still waiting for her (the caller and her devices are told).
        if (! $online) {
            app(CallService::class)->endRingingCallsFor($request->user());
        }

        return response()->json(['online' => $online]);
    }

    public function updateCommunication(UpdateCommunicationSettingsRequest $request): JsonResponse
    {
        $data = $request->validated();
        $expected = is_array($data['expected'] ?? null) ? $data['expected'] : [];

        // The row is locked so a stale client cannot overwrite settings changed elsewhere (another device, an admin).
        $stale = false;
        $user = DB::transaction(function () use ($request, $data, $expected, &$stale): User {
            $locked = User::query()->lockForUpdate()->findOrFail($request->user()->getKey());
            foreach ($expected as $key => $value) {
                if ((bool) $locked->getAttribute($key) !== (bool) $value) {
                    $stale = true;

                    return $locked;
                }
            }
            $locked->forceFill([
                'video_call_enabled' => (bool) $data['video_call_enabled'],
                'audio_call_enabled' => (bool) $data['audio_call_enabled'],
                'chat_enabled' => (bool) $data['chat_enabled'],
            ])->save();

            return $locked;
        });
        if ($stale) {
            return response()->json([
                'message' => __('errors.communication.stale_settings'),
                'code' => 'stale_settings',
                'communication' => $user->communicationSettings(),
                'changed' => false,
            ], 409);
        }

        return response()->json([
            'communication' => $user->communicationSettings(),
            // False when nothing changed: BroadcastMemberPageUpdates then sends boys no refresh hint.
            'changed' => $user->wasChanged(['video_call_enabled', 'audio_call_enabled', 'chat_enabled']),
            'message' => 'Your call and chat settings were saved.',
        ]);
    }

    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        $data = $request->validated();
        DB::transaction(function () use ($request, $data): void {
            // Same lock as the admin edit, so a date an admin is changing is not overwritten.
            $user = User::query()->whereKey($request->user()->getKey())->lockForUpdate()->firstOrFail();
            $profile = $user->profile()->firstOrCreate([], ['account_type' => null]);
            $profile->fill([
                'date_of_birth' => $data['date_of_birth'],
                'city' => trim($data['city']),
                'bio' => isset($data['bio']) ? trim($data['bio']) : null,
                'occupation' => isset($data['occupation']) ? trim($data['occupation']) : null,
                'interests' => $data['interests'] ?? $profile->interests,
            ]);
            if ($profile->isDirty('date_of_birth')) {
                if ($profile->birthDateIsAdminSet()) {
                    throw ValidationException::withMessages(['date_of_birth' => __('profile.dob.admin_locked')]);
                }
                $profile->confirmBirthDate(UserProfile::DOB_SOURCE_MEMBER);
            }
            $profile->save();
            $request->user()->setRelation('profile', $profile);
        });

        return response()->json(['message' => __('profile.edit.updated')]);
    }

    public function profilePhoto(Request $request, User $user): Response
    {
        $viewer = $request->user();
        abort_unless($viewer->status === 'active', 403);
        abort_unless($user->status === 'active' && $user->profile_image_path !== null, 404);
        if (! $viewer->is($user)) {
            abort_unless($this->mayBrowseActiveProfiles($viewer), 403);
            abort_unless($user->is_verified && $this->isEligibleCounterpart($viewer, $user), 404);
            abort_if($this->isBlockedEitherWay($viewer, $user), 404);
        }
        // A photo file removed from disk is a 404, not a 500.
        abort_unless(Storage::disk('local')->exists($user->profile_image_path), 404);

        return MemberPhoto::response($request, $user->profile_image_path);
    }

    /** True when $fromId has liked $toId or shown interest in them (both count as "interested"). */
    private function likesOrInterested(int $fromId, int $toId): bool
    {
        return DB::table('user_interactions')->where('user_id', $fromId)->where('target_user_id', $toId)->where('type', 'like')->exists()
            || DB::table('interests')->where('user_id', $fromId)->where('target_user_id', $toId)->exists();
    }

    /** Limit to members (column $memberColumn) that $viewerId liked or showed interest in. */
    private function whereLikedBy(Builder $query, int $viewerId, string $memberColumn, string $alias): void
    {
        $query->whereExists(fn ($likes) => $likes->selectRaw('1')->from('user_interactions as '.$alias.'_likes')
            ->where($alias.'_likes.user_id', $viewerId)->whereColumn($alias.'_likes.target_user_id', $memberColumn)->where($alias.'_likes.type', 'like'))
            ->orWhereExists(fn ($interests) => $interests->selectRaw('1')->from('interests as '.$alias.'_interests')
                ->where($alias.'_interests.user_id', $viewerId)->whereColumn($alias.'_interests.target_user_id', $memberColumn));
    }

    /** Limit to members (column $memberColumn) who liked or showed interest in $viewerId. */
    private function whereLikes(Builder $query, string $memberColumn, int $viewerId, string $alias): void
    {
        $query->whereExists(fn ($likes) => $likes->selectRaw('1')->from('user_interactions as '.$alias.'_likes')
            ->whereColumn($alias.'_likes.user_id', $memberColumn)->where($alias.'_likes.target_user_id', $viewerId)->where($alias.'_likes.type', 'like'))
            ->orWhereExists(fn ($interests) => $interests->selectRaw('1')->from('interests as '.$alias.'_interests')
                ->whereColumn($alias.'_interests.user_id', $memberColumn)->where($alias.'_interests.target_user_id', $viewerId));
    }

    /** A host who has not accepted the current Host Terms is reported offline whatever her stored presence says. */
    /** @var array<int,bool> reachable-now answers for the members of this request's lists */
    private array $reachableCache = [];

    /** One server rule for "online": see CalleeReachability. Looked up once per member and request. */
    private function girlReachable(User $user): bool
    {
        return $this->reachableCache[(int) $user->getKey()] ??= app(CalleeReachability::class)->isReachable($user);
    }

    /** @param iterable<User> $users answers for a whole list in one query */
    private function preloadReachable(iterable $users): void
    {
        $girls = collect($users)->filter(fn (User $user): bool => $user->profile?->account_type !== 'boy');
        $reachable = app(CalleeReachability::class)->reachableIds($girls);
        foreach ($girls as $girl) {
            $this->reachableCache[(int) $girl->getKey()] = isset($reachable[(int) $girl->getKey()]);
        }
    }

    private function profilePayload(User $user, bool $hostTermsLocked = false): array
    {
        $profile = $user->profile;

        return [
            'id' => $user->id,
            'handle' => $user->handle(),
            'name' => $user->name,
            'age' => $user->displayAge(),
            'city' => $this->profileCity($user) ?? '',
            'bio' => $profile?->bio ?? '',
            'work' => $profile?->occupation ?? '',
            'interests' => $profile?->interests ?? [],
            'photo' => MemberPhoto::url($user),
            'role' => $profile?->account_type,
            'online' => $user->profile?->account_type === 'boy' || (! $hostTermsLocked && $this->girlReachable($user)),
            'verified' => $user->profile?->account_type === 'boy' ? $user->is_verified : $user->phone_verified_at !== null,
            'is_paid_host' => $user->is_paid_host,
        ];
    }

    private function profileKey(User $user): string
    {
        return rtrim(strtr(Crypt::encryptString((string) $user->getKey()), '+/', '-_'), '=');
    }

    private function resolveProfileKey(string $profileKey): User
    {
        abort_unless(preg_match('/\A[A-Za-z0-9_-]+\z/', $profileKey) === 1, 404);

        try {
            $encoded = strtr($profileKey, '-_', '+/');
            $encrypted = $encoded.str_repeat('=', (4 - strlen($encoded) % 4) % 4);
            $userId = Crypt::decryptString($encrypted);
        } catch (DecryptException) {
            abort(404);
        }

        abort_unless(ctype_digit($userId) && (int) $userId > 0, 404);

        return User::query()->findOrFail((int) $userId);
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
            : $story->comments()->with('user:id,name')->tap(fn ($query) => $this->excludeBlocked($query, $viewerId, 'story_comments.user_id'))->latest()->limit(20)->get()->reverse()->values();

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

    /** Same block table the story feed and favorites use: a block hides each member from the other. */
    private function isBlockedEitherWay(User $viewer, User $other): bool
    {
        return app(StoryAccessService::class)->isBlockedEitherWay($viewer, $other);
    }

    /** Hide members blocked in either direction from a query over users (or over rows owned by a user column). */
    private function excludeBlocked($query, User|int $viewer, string $memberColumn = 'users.id'): void
    {
        app(StoryAccessService::class)->excludeBlocked($query, $viewer, $memberColumn);
    }

    private function isEligibleCounterpart(User $viewer, User $target): bool
    {
        $viewer->loadMissing('profile');
        $viewerType = $viewer->profile?->account_type;
        $target->loadMissing('profile');
        $targetProfile = $target->profile;
        $targetAgeIsEligible = $target->meetsAgeRule();

        return $this->mayBrowseActiveProfiles($viewer)
            && in_array($viewerType, ['boy', 'girl'], true)
            && (! $target->is_paid_host || ($target->relationLoaded('hostCallPlan') ? $target->hostCallPlan !== null : $target->hostCallPlan()->exists()))
            && $targetProfile?->account_type === ($viewerType === 'boy' ? 'girl' : 'boy')
            && $this->hasUsableCity($this->profileCity($target))
            && $targetAgeIsEligible;
    }

    private function isDiscoverableProfile(User $user): bool
    {
        $profile = $user->profile;

        return in_array($profile?->account_type, ['boy', 'girl'], true)
            && $this->hasUsableCity($this->profileCity($user))
            && $user->meetsAgeRule();
    }

    private function mayBrowseActiveProfiles(User $viewer): bool
    {
        $viewer->loadMissing('profile');

        return $viewer->status === 'active'
            && in_array($viewer->profile?->account_type, ['boy', 'girl'], true)
            && $viewer->meetsAgeRule();
    }

    private function whereProfileHasCity(Builder $query): void
    {
        $query->whereNotNull('city')->whereRaw("TRIM(city) <> ''");
    }

    /**
     * The City and Interest choices Explore offers for one counterpart role, among members of that role who can
     * appear in Explore (active, verified, visible, allowed age): the 500 cities with the most members, and the 100
     * most common interests that at least two members share (interests are free text, so one member's own entry is
     * never shown to everyone). Viewer-specific rules (blocks, scopes) are left out on purpose: a choice that yields
     * no rows for one viewer only shows an empty list. Fresh for ten minutes per role, then served stale for up to
     * thirty while one request rebuilds it in the background, so an expiry never makes every request rescan.
     *
     * @return array{cities: list<string>, interests: list<string>}
     */
    private function exploreFilterOptions(string $targetType): array
    {
        return Cache::flexible('explore:filter-options:'.$targetType, [600, 1800], function () use ($targetType): array {
            $profiles = UserProfile::query()
                ->where('account_type', $targetType)
                ->whereHas('user', fn (Builder $user) => $user
                    ->where('status', 'active')
                    ->where('is_verified', true)
                    ->where('explore_visible', true)
                    ->where(fn (Builder $query) => $query->where('is_paid_host', false)->orWhereHas('hostCallPlan')));
            UserProfile::whereAgeAllowed($profiles);

            $cities = (clone $profiles)->whereNotNull('city')
                ->select('city')->selectRaw('count(*) as members')->groupBy('city')
                ->orderByDesc('members')->orderBy('city')->limit(500)->pluck('city')
                ->map(fn ($city): string => trim((string) $city))
                ->filter(fn (string $city): bool => $this->hasUsableCity($city))
                ->unique()->sort(fn (string $a, string $b): int => strnatcasecmp($a, $b))->values()->all();

            $counts = [];
            foreach ((clone $profiles)->whereNotNull('interests')->select(['id', 'interests'])->lazyById(500) as $profile) {
                foreach ((array) $profile->interests as $interest) {
                    $name = is_string($interest) ? trim($interest) : '';
                    if ($name !== '' && mb_strlen($name) <= 100) {
                        $counts[$name] = ($counts[$name] ?? 0) + 1;
                    }
                }
            }
            $counts = array_filter($counts, fn (int $members): bool => $members >= 2);
            arsort($counts);
            $interests = array_map('strval', array_keys(array_slice($counts, 0, 100, true)));
            sort($interests, SORT_NATURAL | SORT_FLAG_CASE);

            return ['cities' => $cities, 'interests' => $interests];
        });
    }

    private function hasUsableCity(?string $city): bool
    {
        return PresencePayload::hasUsableCity($city);
    }

    private function profileCity(User $user): ?string
    {
        $user->loadMissing('profile');
        $profile = $user->profile;

        return $profile?->city;
    }
}
