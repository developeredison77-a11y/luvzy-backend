<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Events\MemberPageUpdated;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

use function Illuminate\Support\defer;

/**
 * "<Girl> is online now" for boys. Sent only when a girl goes from not-online to online (by herself on the website
 * or by an admin); going offline never notifies, and girls never receive these alerts.
 *
 * Every time she comes online, every eligible boy gets a new inbox row (so his unread count goes up each time) and a
 * single realtime hint on the boys' channel refreshes their bells at once. Staying online (saving "online" again)
 * is not a new arrival and sends nothing. Boys and girls who blocked each other (either way) are skipped. Delivery runs after the HTTP response, so it
 * never slows the girl's request and does not depend on a queue worker; the realtime hint goes straight to Reverb.
 */
final class GirlOnlineAlerts
{
    public const TYPE = 'member_online';

    private const CHUNK = 500;

    /** Call after a successful presence change; does nothing unless a girl just came online. */
    public function presenceChanged(User $user, ?string $before, string $after): void
    {
        if ($after !== 'online' || $before === 'online') {
            return;
        }
        $user->loadMissing('profile');
        if ($user->profile?->account_type !== 'girl') {
            return;
        }
        $girlId = (int) $user->getKey();
        // Runs after the response is sent (and is cleared afterwards), so her request is not slowed down.
        defer(fn () => app(self::class)->deliver($girlId), 'girl-online-alert:'.$girlId);
    }

    /** @return int number of boys notified */
    public function deliver(int $girlId): int
    {
        try {
            $girl = User::query()->with('profile')->find($girlId);
            // She may have gone offline, been suspended or unverified in the meantime; she must also be listable.
            if ($girl === null || ! $this->isListedOnlineGirl($girl)) {
                return 0;
            }

            // Tags her alerts (for clean-up and reporting); it does not suppress repeats.
            $dedupeKey = 'member-online:'.$girlId;
            $params = ['name' => Str::limit($girl->name ?: 'Someone', 60, '')];
            $title = MemberNotificationService::english('notifications.member_online.title', $params);
            $message = MemberNotificationService::english('notifications.member_online.message');
            $data = json_encode(['member_id' => $girlId]);
            $sent = 0;

            $recipients = DB::table('users')
                ->join('user_profiles', 'user_profiles.user_id', '=', 'users.id')
                ->where('users.status', 'active')
                ->where('user_profiles.account_type', 'boy')
                // Boys who switched in-app notifications off in Settings get nothing.
                ->where('user_profiles.notifications_enabled', true)
                ->where(fn ($age) => $age->whereNull('user_profiles.date_of_birth')
                    ->orWhereDate('user_profiles.date_of_birth', '<=', now()->subYears(18)->toDateString()))
                ->whereNotExists(fn ($block) => $block->from('user_interactions')
                    ->where('type', 'block')
                    ->where(fn ($pair) => $pair
                        ->where(fn ($q) => $q->whereColumn('user_interactions.user_id', 'users.id')->where('user_interactions.target_user_id', $girlId))
                        ->orWhere(fn ($q) => $q->where('user_interactions.user_id', $girlId)->whereColumn('user_interactions.target_user_id', 'users.id'))));
            // Boys whose verification an admin removed sit on the lock page and get no girl alerts.
            User::whereNotVerificationRemoved($recipients)
                ->select('users.id')
                // Paged by id (keyset), so a batch never skips or repeats boys.
                ->chunkById(self::CHUNK, function ($boys) use ($title, $message, $data, $dedupeKey, &$sent): void {
                    $now = Carbon::now();
                    DB::table('user_notifications')->insert($boys->map(fn ($boy): array => [
                        'campaign_run_id' => null,
                        'user_id' => (int) $boy->id,
                        'title' => $title,
                        'message' => $message,
                        'type' => self::TYPE,
                        'data' => $data,
                        'dedupe_key' => $dedupeKey,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all());
                    $sent += $boys->count();
                }, 'users.id', 'id');

            if ($sent > 0) {
                $this->tellBoys();
            }

            return $sent;
        } catch (Throwable $exception) {
            // An alert must never break the presence change that triggered it.
            report($exception);

            return 0;
        }
    }

    /**
     * One hint on the boys' channel instead of one per boy: every boy's bell and inbox refresh at once. Sent straight
     * to the broadcaster (this already runs after the response), so it does not wait for a queue worker to pick it up.
     */
    private function tellBoys(): void
    {
        $event = new MemberPageUpdated(0, ['notifications'], 'boy');
        try {
            Broadcast::connection()->broadcast($event->broadcastOn(), $event->broadcastAs(), $event->broadcastWith());
        } catch (Throwable $exception) {
            // The notifications are saved; boys see them on their next page load if realtime is down.
            report($exception);
        }
    }

    private function isListedOnlineGirl(User $girl): bool
    {
        return $girl->profile?->account_type === 'girl'
            && $girl->status === 'active'
            && $girl->is_verified
            && $girl->explore_visible
            && $girl->presence_status === 'online'
            && (! $girl->is_paid_host || $girl->hostCallPlan()->exists())
            && $girl->meetsAgeRule();
    }
}
