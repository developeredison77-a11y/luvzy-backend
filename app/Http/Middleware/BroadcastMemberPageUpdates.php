<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Events\MemberPageUpdated;
use App\Models\CallSession;
use App\Models\ChatConversation;
use App\Models\Story;
use App\Models\User;
use App\Services\Realtime\PresencePayload;
use App\Support\ApiRoutes;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Broadcasts small private invalidation hints after successful member API writes. */
final class BroadcastMemberPageUpdates
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $method = strtoupper($request->method());

        if (! in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            || ! $response->isSuccessful()
            || ! $request->user()
            || ApiRoutes::routeIs($request, 'api.calls.heartbeat', 'api.calls.token', 'api.calls.random-match', 'api.calls.gifts.store', 'api.calls.gift-requests.store', 'api.calls.gift-requests.accept', 'api.calls.gift-requests.decline', 'api.calls.gift-requests.cancel', 'api.website.spotlight.quote', 'api.website.home.stories.view', 'api.website.home.stories.reports.store')
            || $this->isNoOpChatRead($request, $response)
            || $this->isNoOpCommunicationUpdate($request, $response)) {
            return $response;
        }

        $resources = $this->resourcesFor('/'.ApiRoutes::canonicalPath($request));
        if ($resources === []) {
            return $response;
        }

        $audienceRole = $this->sharedAudienceRole($request);
        $recipientIds = $this->recipientIds($request);
        if ($audienceRole !== null && $audienceRole === $request->user()->profile?->account_type) {
            // The actor already receives the same invalidation through the shared audience channel.
            $actorId = (int) $request->user()->getKey();
            $recipientIds = array_values(array_filter($recipientIds, fn (int $userId): bool => $userId !== $actorId));
        }

        foreach ($recipientIds as $userId) {
            try {
                event(new MemberPageUpdated($userId, $resources));
            } catch (Throwable $exception) {
                // A realtime transport failure must never turn a committed API write into a failed response.
                report($exception);
            }
        }

        if ($audienceRole !== null) {
            try {
                event(new MemberPageUpdated(0, $resources, $audienceRole));
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        // The shared hint above stays resource-names only. A girl's presence change is also sent to each boy who can
        // see her as `members: [{id, online}]` on his own channel, skipping blocked pairs (queued, chunked). Saving
        // the state she already had changes nothing, so it fans out to nobody.
        if ($audienceRole === 'boy' && $request->user()->wasChanged('presence_status') && str_starts_with('/'.ApiRoutes::canonicalPath($request), '/api/v1/home/presence')) {
            PresencePayload::broadcast($request->user());
        }

        return $response;
    }

    /**
     * Marking a chat read when nothing was unread changes nothing, so it must not push refresh hints: repeating it
     * would otherwise make the other member's pages refetch on every call.
     */
    private function isNoOpChatRead(Request $request, Response $response): bool
    {
        if (! ApiRoutes::routeIs($request, 'api.chat.conversations.read') || ! $response instanceof JsonResponse) {
            return false;
        }

        return (int) ($response->getData(true)['read_count'] ?? 0) === 0;
    }

    /** Saving the same call and chat switches again changes nothing, so every online boy must not be told to refetch. */
    private function isNoOpCommunicationUpdate(Request $request, Response $response): bool
    {
        if (! ApiRoutes::routeIs($request, 'api.website.home.communication.update') || ! $response instanceof JsonResponse) {
            return false;
        }

        return ($response->getData(true)['changed'] ?? true) === false;
    }

    /** @return list<string> */
    private function resourcesFor(string $path): array
    {
        return match (true) {
            // Chat writes refresh only chat (chat notifications send their own event); a pack purchase also moves the buyer's coins and the host's earnings.
            str_starts_with($path, '/api/v1/chat/') && str_ends_with($path, '/extensions') => ['chat', 'wallet', 'earnings'],
            str_starts_with($path, '/api/v1/chat/') => ['chat'],
            $path === '/api/v1/calls/history/clear' => ['calls'],
            str_starts_with($path, '/api/v1/calls/') => ['calls', 'wallet', 'earnings', 'home', 'notifications'],
            str_starts_with($path, '/api/v1/wallet/'), str_starts_with($path, '/api/v1/payments/') => ['wallet', 'home'],
            str_starts_with($path, '/api/v1/host/earnings/'), str_starts_with($path, '/api/v1/host/withdrawals'), str_starts_with($path, '/api/v1/host/payout-account') => ['earnings', 'wallet', 'home', 'notifications'],
            str_starts_with($path, '/api/v1/notifications') => ['notifications', 'home'],
            $path === '/api/v1/home/stories', str_starts_with($path, '/api/v1/home/stories/') => ['stories', 'home', 'notifications'],
            str_starts_with($path, '/api/v1/home/interactions/'), str_contains($path, '/active-profiles/'), str_contains($path, '/active-girls/') => ['profiles', 'explore', 'favorites', 'likes', 'home'],
            str_starts_with($path, '/api/v1/home/presence') => ['presence', 'explore', 'calls', 'home'],
            str_starts_with($path, '/api/v1/home/communication') => ['profile', 'explore', 'favorites', 'likes', 'chat', 'calls', 'home'],
            str_starts_with($path, '/api/v1/home/profile'), str_starts_with($path, '/api/v1/profile-images/') => ['profile', 'explore', 'favorites', 'likes', 'home'],
            str_starts_with($path, '/api/v1/spotlight/') => ['spotlight', 'wallet', 'home'],
            str_starts_with($path, '/api/v1/host/plans/') => ['profile', 'explore', 'favorites', 'likes', 'chat', 'calls', 'earnings', 'home'],
            str_starts_with($path, '/api/v1/safety/') => ['safety', 'explore', 'favorites', 'likes', 'home'],
            str_starts_with($path, '/api/v1/account/') => ['account', 'profile'],
            str_starts_with($path, '/api/v1/support/') => ['support', 'notifications'],
            default => [],
        };
    }

    private function sharedAudienceRole(Request $request): ?string
    {
        $path = '/'.ApiRoutes::canonicalPath($request);
        $isStoryWrite = $path === '/api/v1/home/stories' || str_starts_with($path, '/api/v1/home/stories/');
        $isStoryInteraction = ApiRoutes::routeIs($request,
            'api.website.home.stories.reaction',
            'api.website.home.stories.comments.store',
            'api.website.home.stories.replies.store',
            'api.website.home.stories.comments.destroy',
        );
        $request->user()->loadMissing('profile');
        $actorRole = $request->user()->profile?->account_type;

        if ($isStoryInteraction) {
            return in_array($actorRole, ['boy', 'girl'], true) ? $actorRole : null;
        }

        $sharesContent = $path === '/api/v1/home/presence'
            || $path === '/api/v1/home/profile'
            || $path === '/api/v1/home/communication'
            || $path === '/api/v1/host/plans/selection' // boys see her prices
            || str_starts_with($path, '/api/v1/profile-images/')
            // A new story waits for admin approval, so the upload tells only its owner; the audience hears when it goes live.
            || ($isStoryWrite && $path !== '/api/v1/home/stories');
        if (! $sharesContent) {
            return null;
        }

        return match ($actorRole) {
            'boy' => 'girl',
            'girl' => 'boy',
            default => null,
        };
    }

    /** @return list<int> */
    private function recipientIds(Request $request): array
    {
        $ids = [(int) $request->user()->getKey()];

        $conversation = $request->route('conversation');
        if ($conversation instanceof ChatConversation) {
            $ids[] = (int) $conversation->boy_user_id;
            $ids[] = (int) $conversation->girl_user_id;
        }

        $story = $request->route('story');
        if ($story instanceof Story) {
            $ids[] = (int) $story->user_id;
        }

        $call = $request->route('call');
        // The other participant is told only when the action changed the call. Hiding a call from one's own history
        // and replays (ending an already ended call, accepting twice) concern the actor alone, so they cannot be
        // repeated to flood the other side with refresh hints (blocks do not stop actions on an old shared call).
        if ($call instanceof CallSession && ! ApiRoutes::routeIs($request, 'api.calls.hide')
            && CallSession::query()->whereKey($call->getKey())->value('status') !== $call->status) {
            $ids[] = (int) $call->caller_id;
            $ids[] = (int) $call->callee_id;
        }

        $target = $request->route('target');
        if ($target instanceof User) {
            $ids[] = (int) $target->getKey();
        }

        $profileKey = $request->route('profileKey');
        if (! is_string($profileKey)) {
            $profileKey = $request->input('profile_key');
        }
        if (is_string($profileKey)) {
            try {
                $encoded = strtr($profileKey, '-_', '+/');
                $userId = Crypt::decryptString($encoded.str_repeat('=', (4 - strlen($encoded) % 4) % 4));
                if (ctype_digit($userId)) {
                    $ids[] = (int) $userId;
                }
            } catch (DecryptException) {
                // The action already validated the profile key; do not let an invalid key block its API response.
            }
        }

        $participantId = filter_var($request->input('participant_id'), FILTER_VALIDATE_INT);
        if (is_int($participantId) && $participantId > 0) {
            $actorId = (int) $request->user()->getKey();
            $conversationExists = ChatConversation::query()
                ->where(fn ($query) => $query
                    ->where(fn ($pair) => $pair->where('boy_user_id', $actorId)->where('girl_user_id', $participantId))
                    ->orWhere(fn ($pair) => $pair->where('girl_user_id', $actorId)->where('boy_user_id', $participantId)))
                ->exists();
            if ($conversationExists) {
                $ids[] = $participantId;
            }
        }

        return array_values(array_unique(array_filter($ids, fn (int $id): bool => $id > 0)));
    }
}
