<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Events\MemberPageUpdated;
use App\Events\MemberPresenceChanged;
use App\Http\Middleware\TouchMemberLastSeen;
use App\Models\CallSession;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Services\Admin\AdminMemberPageUpdates;
use App\Services\Notifications\AutomaticNotificationDispatcher;
use App\Services\Notifications\AutomaticNotificationKeys;
use App\Services\Notifications\GirlOnlineAlerts;
use App\Services\Notifications\MemberNotificationService;
use App\Services\Notifications\PolicyDecision;
use App\Services\Presence\PresenceRecorder;
use App\Services\Realtime\PresencePayload;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sets a girl offline when this many incoming calls in a row ring out unanswered (config
 * `agora.host_auto_offline_after_missed`, default 3, 0 = off), so boys stop calling someone who is not there.
 *
 * Only ring-outs count, and every one counts, the same caller included (owner decision 2026-12-24, which replaced the
 * "each caller counts once per streak" rule): `users.missed_call_streak` is the length of the run and
 * `users.missed_call_streak_callers` is an audit list of the callers of that run (duplicates allowed). A decline or a caller's cancel is neutral (neither counts
 * nor resets). The run is bumped by {@see self::recordRingOut()} inside the very transaction that moves the call to missed
 * (participants and call already locked, and a call leaves "ringing" only once, so a double expiry cannot double-count).
 * It is reset when she answers a call and when she goes online (herself or by an admin). A technical failure never reaches
 * this class. Reaching the threshold flips her presence to offline in that same transaction and clears the run; the side
 * effects (end other rings, the one notification that states the reason, realtime) follow after commit in
 * {@see self::afterAutoOffline()}. The generic "you are offline" alert is not sent for this change.
 * Presence stays a manual setting: she switches back online herself.
 */
final class MissedCallPresenceGuard
{
    public const NOTIFICATION_TYPE = 'call.auto_offline';

    /** Why her presence changed, for logs and the notice's data. */
    public const REASON = 'auto_offline_missed_calls';

    public static function threshold(): int
    {
        return max(0, (int) config('agora.host_auto_offline_after_missed', 3));
    }

    /**
     * Count one rung-out call for its callee. Call inside the transaction of the call's terminal
     * transition. Returns true when she was just set offline (run on after commit).
     */
    public function recordRingOut(CallSession $call): bool
    {
        // The streak is a side rule: a problem here must never undo the call's own transition.
        try {
            return $this->count($call);
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    private function count(CallSession $call): bool
    {
        $threshold = self::threshold();
        $girlId = (int) $call->callee_id;
        $callerId = (int) $call->caller_id;
        if ($threshold < 1 || $girlId < 1 || $callerId < 1) {
            return false;
        }
        $girl = User::query()->with('profile')->lockForUpdate()->find($girlId);
        if ($girl === null || $girl->presence_status !== 'online' || $girl->profile?->account_type !== 'girl') {
            return false;
        }
        // Only rows written before the incoming-call push became essential can carry a policy denial (it is never denied now).
        // Such a ring-out still rang in her open app, so it counts when she was active around the ring (member activity is
        // recorded at most once a minute); with no such sign she was never offered it and it says nothing about her presence.
        if ($this->policyDenied($call->getKey()) !== [] && ! $this->wasActiveDuringRing($girl, $call)) {
            return false;
        }

        $callers = array_map('intval', (array) ($girl->missed_call_streak_callers ?? []));
        $callers[] = $callerId; // Every ring-out counts, the same caller again included.
        if (count($callers) < $threshold) {
            $girl->forceFill(['missed_call_streak' => count($callers), 'missed_call_streak_callers' => $callers])->save();

            return false;
        }

        $girl->forceFill(['missed_call_streak' => 0, 'missed_call_streak_callers' => null])->save();
        app(PresenceRecorder::class)->change($girl, 'offline', MemberPresenceChanged::SOURCE_MISSED_CALLS);

        return true;
    }

    /** Start her run over (she answered or went online). Clears the count and the audit list of callers together. */
    public static function resetStreak(int $userId): void
    {
        User::query()->whereKey($userId)
            ->where(fn ($query) => $query->where('missed_call_streak', '>', 0)->orWhereNotNull('missed_call_streak_callers'))
            ->update(['missed_call_streak' => 0, 'missed_call_streak_callers' => null]);
    }

    private function wasActiveDuringRing(User $girl, CallSession $call): bool
    {
        $from = ($call->created_at ?? now())->copy()->subSeconds(TouchMemberLastSeen::INTERVAL_SECONDS);

        return $girl->last_seen_at !== null && $girl->last_seen_at->gte($from);
    }

    /** After commit of the transaction in which recordRingOut() returned true. Failures never undo the change. */
    public function afterAutoOffline(CallSession $call): void
    {
        try {
            $this->applyAfterAutoOffline($call);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function applyAfterAutoOffline(CallSession $call): void
    {
        $girlId = (int) $call->callee_id;
        Log::info('Girl set offline after consecutive missed calls.', ['user_id' => $girlId, 'call_id' => $call->getKey(), 'reason' => self::REASON]);
        // She is offline now: nothing else may keep ringing for her (same step as her manual switch).
        try {
            $girl = User::query()->with('profile')->find($girlId);
            if ($girl !== null) {
                app(GirlOnlineAlerts::class)->presenceChanged($girl, 'online', 'offline');
                app(CallService::class)->endRingingCallsFor($girl);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
        $this->tell($girlId, (int) $call->getKey());
    }

    /**
     * Calls (of these ids) whose incoming push was denied by the automatic-notification policy (switches, audience or a
     * per-member override). The member's own notifications switch never stops a ring, so it is not a policy denial here.
     *
     * @return list<int>
     */
    private function policyDenied(int|string ...$callIds): array
    {
        if ($callIds === []) {
            return [];
        }

        return NotificationDelivery::query()
            ->where('template_key', AutomaticNotificationKeys::INCOMING_CALL)
            ->whereIn('call_session_id', array_map('intval', $callIds))
            ->where('push_status', NotificationDelivery::PUSH_SKIPPED)
            ->whereIn('skip_reason', [PolicyDecision::MASTER_OFF, PolicyDecision::TYPE_OFF, PolicyDecision::AUDIENCE_OFF, PolicyDecision::USER_OVERRIDE])
            ->pluck('call_session_id')->map(fn ($id): int => (int) $id)->all();
    }

    /** Her own open apps refresh the switch and inbox; boys' lists drop her. Failures never undo the change. */
    private function tell(int $girlId, int $callId): void
    {
        $this->notifyHost($girlId, $callId);

        try {
            event(new MemberPageUpdated($girlId, ['presence', 'account', 'home', 'notifications', 'host_auto_offline']));
            app(AdminMemberPageUpdates::class)->broadcastForAccountTypes('girl', 'girl');
            $girl = User::query()->with('profile')->find($girlId);
            if ($girl !== null) {
                PresencePayload::broadcast($girl);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Exactly one notification to her, and its text says why. It always lands in her inbox. The phone push goes with it only
     * when her "offline alerts" switch is on (then the admin policy and FCM settings decide, as for every automatic type);
     * with the switch off the same row is stored with the push recorded as skipped. When the policy refuses the automatic
     * path, the same text is written straight to the inbox. Never throttled: each auto-offline is a new fact for her.
     */
    private function notifyHost(int $girlId, int $callId): void
    {
        $count = self::threshold();
        $vars = ['count' => $count, 'calls' => $count.($count === 1 ? ' call' : ' calls')];
        $dedupeKey = 'call:'.$callId.':auto-offline';
        $fallback = ['title' => 'notifications.calls.auto_offline_title', 'message' => 'notifications.calls.auto_offline_message'];
        $data = ['call_id' => $callId, 'reason' => self::REASON];

        try {
            $girl = User::query()->with('profile')->find($girlId);
            $alertsOn = (bool) ($girl?->profile?->offline_alerts_enabled ?? true);
            $delivery = $girl === null ? null : app(AutomaticNotificationDispatcher::class)->send(
                AutomaticNotificationKeys::HOST_AUTO_OFFLINE, $girl, $vars, $data + ['link' => '/home'], $dedupeKey,
                fallback: $fallback, pushSkipReason: $alertsOn ? null : 'offline_alerts_off',
            );
            if ($delivery !== null && $delivery->in_app_status === NotificationDelivery::IN_APP_STORED) {
                return;
            }
            if ($delivery !== null && $delivery->skip_reason === 'duplicate') {
                return; // The same miss was already announced.
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        try {
            app(MemberNotificationService::class)->notifyKey(
                $girlId, $fallback['title'], $fallback['message'], $vars, self::NOTIFICATION_TYPE, $data, $dedupeKey,
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
