<?php

declare(strict_types=1);

namespace App\Services\Realtime;

use App\Jobs\BroadcastMemberPresence;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Calls\CalleeReachability;
use App\Services\Legal\HostTermsService;
use App\Services\Stories\StoryAccessService;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * The presence patch the apps apply to loaded listing rows: `[{id, online}]` for one member, sent per recipient.
 *
 * The member is described only when the opposite role can see her in listings today (the same predicate Explore and
 * Online now use), and only as an id plus effective online state: no name, photo or plan.
 */
final class PresencePayload
{
    /** Recipients per broadcast. Pusher-protocol servers (Reverb) accept at most 100 channels per event. */
    public const CHUNK = 100;

    /** Only members seen this recently get the patch; anyone else refetches over REST when they next open the app. */
    public const RECIPIENT_WINDOW_HOURS = 24;

    /** @return list<array{id: int, online: bool}> empty when the member is not listable to the opposite role */
    public static function for(User $member): array
    {
        $member->loadMissing('profile');
        $type = $member->profile?->account_type;
        if (! in_array($type, ['boy', 'girl'], true)
            || $member->status !== 'active'
            || ! $member->is_verified
            || ! $member->explore_visible
            || ! $member->meetsAgeRule()
            || ! self::hasUsableCity($member->profile?->city)
            || ($member->is_paid_host && ! $member->hostCallPlan()->exists())) {
            return [];
        }
        // A girl who has not accepted the current Host Terms is locked out of the app: she is not offered.
        if ($type === 'girl' && ! app(HostTermsService::class)->hasAcceptedCurrent($member)) {
            return [];
        }

        // Boys have no Online/Offline switch and always count as online.
        // A girl counts as online only while she is reachable for a call (the rule call creation uses).
        $online = $type === 'boy' || app(CalleeReachability::class)->isReachable($member);

        return [['id' => (int) $member->getKey(), 'online' => $online]];
    }

    /** Active opposite-role members recently seen, not blocked with the member in either direction. */
    public static function recipients(User $member): Builder
    {
        $member->loadMissing('profile');
        $audience = $member->profile?->account_type === 'boy' ? 'girl' : 'boy';
        $query = User::query()
            ->where('users.status', 'active')
            ->where('users.last_seen_at', '>=', now()->subHours(self::RECIPIENT_WINDOW_HOURS))
            ->whereKeyNot($member->getKey())
            ->whereHas('profile', function (Builder $profile) use ($audience): void {
                $profile->where('account_type', $audience);
                UserProfile::whereAgeAllowed($profile);
            });
        // Girls hold the App.Members.girl gate only when verified and on the current Host Terms (routes/channels.php).
        if ($audience === 'girl') {
            $query->where('users.is_verified', true);
            app(HostTermsService::class)->whereAcceptedCurrent($query);
        } else {
            // A boy whose verification an admin removed sits on the lock page and gets no girl presence.
            $query->notVerificationRemoved();
        }
        app(StoryAccessService::class)->excludeBlocked($query, $member);

        return $query;
    }

    /** Queues the per-recipient presence patch for this member. Failures never undo the change that triggered it. */
    public static function broadcast(User $member): void
    {
        try {
            if (self::for($member) !== []) {
                BroadcastMemberPresence::dispatch((int) $member->getKey());
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** One rule for "has a usable city" (Unicode whitespace trimmed); HomeController uses this too. */
    public static function hasUsableCity(?string $city): bool
    {
        if ($city === null) {
            return false;
        }
        $normalized = preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $city);

        return $normalized !== null && $normalized !== '';
    }
}
