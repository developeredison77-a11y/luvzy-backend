<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Events\MemberPageUpdated;
use App\Models\CallSession;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Services\Admin\AdminMemberPageUpdates;
use App\Services\Notifications\AutomaticNotificationKeys;
use App\Services\Notifications\MemberNotificationService;
use App\Services\Notifications\PolicyDecision;
use App\Services\Realtime\PresencePayload;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sets a girl offline when she leaves calls unanswered three times in a row, so boys stop calling someone who is not there.
 *
 * Her calls are read newest first: an answered or declined call breaks the run, a missed (rang out) call extends it,
 * and calls she never had to decide on (cancelled by the caller, failed) are skipped. She is set offline on every third
 * consecutive miss (3, 6, 9, ...), counted up to and including the missed call that triggered the check, so the result
 * does not depend on when this runs; after she goes online again it takes three new misses to set her offline again.
 * Presence stays a manual setting: she switches back online herself.
 */
final class MissedCallPresenceGuard
{
    public const STREAK = 3;

    /** How many of her latest decided calls are read; a longer run of misses counts as a multiple of three. */
    private const LOOKBACK = 60;

    public const NOTIFICATION_TYPE = 'call.auto_offline';

    /** Run after a call was marked missed and committed. Returns true when it set her offline. */
    public function afterMissed(CallSession $call): bool
    {
        $girlId = (int) $call->callee_id;
        if ($girlId < 1 || $call->status !== CallSession::STATUS_MISSED) {
            return false;
        }

        // A miss whose incoming push the admin's policy denied was never offered to her: it says nothing about her presence.
        $denied = $this->policyDenied($call->getKey());
        if ($denied !== []) {
            return false;
        }

        $forced = DB::transaction(function () use ($call, $girlId): bool {
            // Her row lock serialises this with her own presence switch and with a concurrent check for another call.
            $girl = User::query()->with('profile')->lockForUpdate()->find($girlId);
            if ($girl === null || $girl->presence_status !== 'online' || $girl->profile?->account_type !== 'girl') {
                return false;
            }

            $decided = fn (Builder $query): Builder => $query->where('callee_id', $girlId)
                ->where(fn (Builder $outcome) => $outcome
                    ->whereIn('status', [CallSession::STATUS_MISSED, CallSession::STATUS_REJECTED])
                    ->orWhereNotNull('answered_at'));

            // She answered or declined a later call meanwhile: she is there, whatever happened before.
            if ($decided(CallSession::query())->where('id', '>', $call->getKey())
                ->where('status', '!=', CallSession::STATUS_MISSED)->exists()) {
                return false;
            }

            $streak = 0;
            $recent = $decided(CallSession::query())->where('id', '<=', $call->getKey())
                ->orderByDesc('id')->limit(self::LOOKBACK)->get(['id', 'status', 'answered_at']);
            $ignored = array_flip($this->policyDenied(...$recent->pluck('id')->map(fn ($id): int => (int) $id)->all()));
            foreach ($recent as $row) {
                if ($row->status !== CallSession::STATUS_MISSED || $row->answered_at !== null) {
                    break;
                }
                if (isset($ignored[(int) $row->id])) {
                    continue; // Policy-denied miss: neither extends nor breaks the run.
                }
                $streak++;
            }

            if ($streak === 0 || ($streak % self::STREAK !== 0 && $streak < self::LOOKBACK)) {
                return false;
            }

            $girl->forceFill(['presence_status' => 'offline'])->save();

            return true;
        }, attempts: 3);

        if (! $forced) {
            return false;
        }

        Log::info('Girl set offline after consecutive missed calls.', ['user_id' => $girlId, 'call_id' => $call->getKey()]);
        // She is offline now: nothing else may keep ringing for her.
        try {
            $girl = User::query()->find($girlId);
            if ($girl !== null) {
                app(CallService::class)->endRingingCallsFor($girl);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
        $this->tell($girlId, (int) $call->getKey());

        return true;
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
        try {
            app(MemberNotificationService::class)->notifyKey(
                $girlId,
                'notifications.calls.auto_offline_title',
                'notifications.calls.auto_offline_message',
                ['count' => self::STREAK],
                self::NOTIFICATION_TYPE,
                ['call_id' => $callId],
                'call:'.$callId.':auto-offline',
            );
        } catch (Throwable $exception) {
            report($exception);
        }

        try {
            event(new MemberPageUpdated($girlId, ['presence', 'account', 'home', 'notifications']));
            app(AdminMemberPageUpdates::class)->broadcastForAccountTypes('girl', 'girl');
            $girl = User::query()->with('profile')->find($girlId);
            if ($girl !== null) {
                PresencePayload::broadcast($girl);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
