<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Events\MemberPageUpdated;
use App\Models\CallHistoryClear;
use App\Models\CallSession;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\HostCallPricingService;
use App\Services\Legal\HostTermsService;
use App\Services\Legal\MemberTermsService;
use App\Services\Notifications\AutomaticNotificationDispatcher;
use App\Services\Notifications\AutomaticNotificationKeys;
use App\Services\Wallet\EarningsHoldService;
use App\Services\Wallet\MemberWalletService;
use App\Services\Wallet\RevenueShareCalculator;
use App\Support\MemberPhoto;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Call lifecycle: create (direct/random), accept, reject, cancel, heartbeat, end, token, history and the sweeper.
 *
 * Lock order is always users (ascending id) -> call rows -> wallet rows, which keeps deadlocks rare but cannot rule
 * them out (gap/next-key locks, other writers, the sweeper). MySQL may still pick a victim, so every top-level
 * transaction retries (`attempts: 3`) and its closure re-reads state under the lock, making a retry safe.
 * Failures that must keep their state change (missed, failed) are returned from the transaction and thrown after
 * commit, so they are never rolled back; notifications are written after commit, never under the call-row lock.
 */
final class CallService
{
    private const RANDOM_CANDIDATES = 20;

    /** Seconds a random-match token stays valid. */
    private const MATCH_TOKEN_TTL = 600;

    /** Top-level transactions are retried this many times when MySQL aborts them as a deadlock victim. */
    private const TRANSACTION_ATTEMPTS = 3;

    /** Agora channel-event "user left" reasons that end a call (see handleProviderLeave). */
    public const LEAVE_NORMAL = 1;

    public const LEAVE_KICKED = 3;

    public const LEAVE_TOKEN_EXPIRED = 12;

    /** end_reason of a ringing call closed because the host stopped being reachable; the app maps 'ineligible' to "not connected". */
    public const END_REASON_CALLEE_OFFLINE = 'ineligible';

    /** end_reason of a call an administrator cut from the admin Calls pages. */
    public const END_REASON_ADMIN_ENDED = 'admin_ended';

    /** end_reason of a call cut because one participant blocked the other. */
    public const END_REASON_BLOCKED = 'blocked';

    public function __construct(
        private readonly AgoraTokenService $tokens,
        private readonly CallBillingService $billing,
        private readonly HostCallPricingService $pricing,
        private readonly RevenueShareCalculator $revenue,
        private readonly MemberWalletService $wallets,
    ) {}

    /** @return array{enabled:bool,app_id:string|null,ring_timeout_seconds:int,heartbeat_interval_seconds:int} */
    public function config(): array
    {
        $enabled = $this->tokens->enabled();

        return [
            'enabled' => $enabled,
            'app_id' => $enabled ? $this->tokens->appId() : null,
            'ring_timeout_seconds' => $this->ringTimeout(),
            'heartbeat_interval_seconds' => max(1, (int) config('agora.heartbeat_interval', 15)),
        ];
    }

    /**
     * @param  array{type:string,idempotency_key:string,callee_id?:int|string|null,profile_key?:string|null,random?:bool}  $input
     * @return array{call:CallSession,created:bool}
     */
    public function create(User $caller, array $input): array
    {
        $this->assertEnabled();
        $type = (string) $input['type'];
        $key = (string) $input['idempotency_key'];
        $random = (bool) ($input['random'] ?? false);

        $existing = $this->findByKey((int) $caller->getKey(), $key);
        if ($existing) {
            if ($existing->is_billable && ! $this->tokens->paidReady()) {
                throw CallException::notConfigured();
            }
            if ($existing->type !== $type || ($existing->mode === 'random') !== $random) {
                throw ValidationException::withMessages(['idempotency_key' => __('errors.calls.idempotency_key_reused')]);
            }

            return ['call' => $this->refresh($existing), 'created' => false];
        }

        // A random call that carries the client's matched profile_key goes to that host under the random rules;
        // an undecodable key is the same generic 404 as for a direct call.
        $result = $random
            ? $this->createRandom($caller, $type, $key, ! empty($input['profile_key']) ? $this->decodeProfileKey((string) $input['profile_key']) : null)
            : $this->attempt($caller, $this->resolveCalleeId($input), $type, 'direct', $key);
        if ($result instanceof CallException) {
            throw $result;
        }
        // Her open apps must ring at once, however the call was addressed (random, member id or profile key).
        if ($result->wasRecentlyCreated) {
            $this->announceChange([(int) $result->callee_id]);
        }

        return ['call' => $result, 'created' => $result->wasRecentlyCreated];
    }

    public function incoming(User $user): ?CallSession
    {
        $ringing = CallSession::query()
            ->where('callee_id', $user->getKey())
            ->where('status', CallSession::STATUS_RINGING)
            ->orderByDesc('id')
            ->get();

        $current = null;
        foreach ($ringing as $call) {
            // A passive poll finding the ring expired still counts it (she ignored it with the app open); only answer attempts (accept, opening the call, token) skip the count.
            $call = $this->refresh($call);
            if ($current === null && $call->status === CallSession::STATUS_RINGING) {
                $current = $call;
            }
        }

        return $current;
    }

    public function show(User $user, CallSession $call): CallSession
    {
        $this->assertParticipant($user, $call);

        // When the callee herself reads it after it expired, the expiry is still applied but not counted against her.
        return $this->refresh($call, countMiss: (int) $call->callee_id !== (int) $user->getKey());
    }

    public function accept(User $user, CallSession $call): CallSession
    {
        $this->assertEnabled();
        $this->assertParticipant($user, $call);
        if ((int) $call->callee_id !== (int) $user->getKey()) {
            throw CallException::forbidden(__('errors.calls.only_callee_can_accept'));
        }

        if ($call->is_billable && ! $this->tokens->paidReady()) {
            throw CallException::notConfigured();
        }

        $ids = [(int) $call->caller_id, (int) $call->callee_id];
        sort($ids);

        $result = DB::transaction(function () use ($call, $ids): CallSession|CallException {
            User::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
            // A late accept (the ring ran out a moment ago) answers "expired" but must not count as a miss against her.
            $locked = $this->applyTimeouts((int) $call->getKey(), countMiss: false);

            if ($locked->status === CallSession::STATUS_ONGOING) {
                return $locked; // Already accepted: replay.
            }
            if ($locked->status === CallSession::STATUS_MISSED) {
                return CallException::conflict(__('errors.calls.expired'));
            }
            if ($locked->status !== CallSession::STATUS_RINGING) {
                return CallException::conflict(__('errors.calls.unavailable'));
            }

            $caller = User::query()->find($locked->caller_id);
            $callee = User::query()->find($locked->callee_id);
            // Verification is checked again here: an admin may have removed it while the call was ringing.
            if (! $caller || ! $callee || ! $this->isEligible($caller) || ! $this->isEligible($callee)) {
                $this->billing->finish($locked, CallSession::STATUS_FAILED, 'ineligible', now(), null);

                return CallException::forbidden(__('errors.calls.cannot_connect'));
            }
            if ($this->isBlocked((int) $caller->getKey(), (int) $callee->getKey())) {
                $this->billing->finish($locked, CallSession::STATUS_FAILED, 'blocked', now(), null);

                return CallException::forbidden(__('errors.calls.connection_unavailable'));
            }
            // She went offline (or signed out) while it rang: nothing is answered, nobody is billed.
            // This is a presence-only check, not a phone check. A ring-device rule that lapses mid-ring (token expiry,
            // the freshness window, a device post reporting blocked) is caught because RingDevicePresence sets her offline.
            // The SendCallPush Unregistered path is different by design: RingDevicePresence::reconcile sets her offline and
            // ends her ringing calls at once (her FCM id is dead, so the phone cannot ring); she cannot answer those.
            if (! app(CalleeReachability::class)->isPresent($callee)) {
                $this->billing->finish($locked, CallSession::STATUS_FAILED, self::END_REASON_CALLEE_OFFLINE, now(), null);

                return CallException::conflict(__('errors.calls.host_offline'));
            }

            $now = now()->toImmutable();
            $locked->forceFill([
                'status' => CallSession::STATUS_ONGOING,
                'answered_at' => $now,
                'caller_last_seen_at' => $now,
                'callee_last_seen_at' => $now,
            ]);

            if ($locked->is_billable && ! $this->billing->chargeMinute($locked, 1)) {
                $locked->forceFill(['answered_at' => null]);
                $this->billing->finish($locked, CallSession::STATUS_FAILED, 'insufficient_balance', $now, null);

                return CallException::insufficientCoins((int) $locked->rate_coins_per_minute, $this->wallets->balance((int) $locked->caller_id));
            }

            $locked->save();
            // She answered: her run of unanswered calls starts over. After commit and guarded: a streak problem
            // (e.g. code deployed before the migration) must never roll back the accept.
            $calleeId = (int) $callee->getKey();
            DB::afterCommit(fn () => rescue(
                fn () => MissedCallPresenceGuard::resetStreak($calleeId),
                report: true,
            ));

            return $locked;
        }, attempts: self::TRANSACTION_ATTEMPTS);

        if ($result instanceof CallException) {
            throw $result;
        }

        return $result;
    }

    public function reject(User $user, CallSession $call): CallSession
    {
        $this->assertEnabled();
        $this->assertParticipant($user, $call);
        if ((int) $call->callee_id !== (int) $user->getKey()) {
            throw CallException::forbidden(__('errors.calls.only_callee_can_reject'));
        }

        return $this->closeRinging($call, $user, CallSession::STATUS_REJECTED, 'rejected', __('errors.calls.cannot_reject'));
    }

    public function cancel(User $user, CallSession $call): CallSession
    {
        $this->assertEnabled();
        $this->assertParticipant($user, $call);
        if ((int) $call->caller_id !== (int) $user->getKey()) {
            throw CallException::forbidden(__('errors.calls.only_caller_can_cancel'));
        }

        return $this->closeRinging($call, $user, CallSession::STATUS_CANCELLED, 'cancelled', __('errors.calls.already_answered'));
    }

    public function heartbeat(User $user, CallSession $call): CallSession
    {
        $this->assertEnabled();
        $this->assertParticipant($user, $call);

        return DB::transaction(function () use ($user, $call): CallSession {
            // Staleness is judged on the last-seen times from before this beat, exactly as the sweeper would.
            $locked = $this->applyTimeouts((int) $call->getKey(), countMiss: (int) $call->callee_id !== (int) $user->getKey());
            // Backstop for a block whose own call-ending step did not run: the pair is never kept connected.
            if ($locked->isActive() && $this->isBlocked((int) $locked->caller_id, (int) $locked->callee_id)) {
                $this->finishActive($locked, self::END_REASON_BLOCKED);
                $this->announceChange($this->participantIds($locked));
            }
            if ($locked->isActive()) {
                $column = (int) $locked->caller_id === (int) $user->getKey() ? 'caller_last_seen_at' : 'callee_last_seen_at';
                $locked->forceFill([$column => now()])->save();
            }

            return $locked;
        }, attempts: self::TRANSACTION_ATTEMPTS);
    }

    /** End a call. A ringing call is cancelled by the caller or rejected by the callee. */
    public function end(User $user, CallSession $call, string $reason = 'hangup'): CallSession
    {
        $this->assertEnabled();
        $this->assertParticipant($user, $call);

        return DB::transaction(function () use ($user, $call, $reason): CallSession {
            $locked = $this->applyTimeouts((int) $call->getKey(), null, false);
            $isCaller = (int) $locked->caller_id === (int) $user->getKey();

            if ($locked->status === CallSession::STATUS_RINGING) {
                if ($isCaller) {
                    return $this->billing->finish($locked, CallSession::STATUS_CANCELLED, 'cancelled', now(), (int) $user->getKey());
                }

                // The callee ending a ringing call is a decline: neutral for her missed-call streak.
                return $this->billing->finish($locked, CallSession::STATUS_REJECTED, 'rejected', now(), (int) $user->getKey());
            }
            if ($locked->status === CallSession::STATUS_ONGOING) {
                return $this->billing->finish($locked, CallSession::STATUS_ENDED, $reason, now(), (int) $user->getKey());
            }

            return $locked;
        }, attempts: self::TRANSACTION_ATTEMPTS);
    }

    /**
     * An administrator cuts a ringing or ongoing call. Settles exactly like a hang-up: due minutes are billed first, so the
     * caller pays for the minutes already started and the host earns them; a ringing call fails unbilled (the CallSession
     * observer sends the call.cancel push). Deliberately not gated by assertEnabled(): an admin must be able to close a call
     * even when calling was switched off meanwhile. A call that is already over is a 422 and is never settled twice.
     *
     * @throws ValidationException when the call has already ended
     */
    public function endByAdmin(CallSession $call): CallSession
    {
        $ids = $this->participantIds($call);

        $result = DB::transaction(function () use ($call, $ids): CallSession|ValidationException {
            User::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
            $locked = $this->applyTimeouts((int) $call->getKey(), null, false);

            return match ($locked->status) {
                CallSession::STATUS_RINGING => $this->billing->finish($locked, CallSession::STATUS_FAILED, self::END_REASON_ADMIN_ENDED, now(), null),
                CallSession::STATUS_ONGOING => $this->billing->finish($locked, CallSession::STATUS_ENDED, self::END_REASON_ADMIN_ENDED, now(), null),
                default => ValidationException::withMessages(['call' => 'This call has already ended.']),
            };
        }, attempts: self::TRANSACTION_ATTEMPTS);

        if ($result instanceof ValidationException) {
            throw $result;
        }
        // Both open apps close the call at once instead of on their next poll or heartbeat.
        $this->announceChange($ids);

        return $result;
    }

    /**
     * End every ringing or ongoing call of a member who is no longer allowed to use the app (suspended or closed).
     * Due minutes are settled first, so the caller is billed exactly what was started and never more.
     */
    public function endActiveCallsFor(User $user, string $reason = 'ineligible'): void
    {
        CallSession::query()
            ->whereIn('status', CallSession::ACTIVE_STATUSES)
            ->where(fn (Builder $query) => $query->where('caller_id', $user->getKey())->orWhere('callee_id', $user->getKey()))
            ->orderBy('id')
            ->get(['id', 'caller_id', 'callee_id'])
            ->each(function (CallSession $call) use ($reason): void {
                $ids = array_values(array_unique(array_filter([(int) $call->caller_id, (int) $call->callee_id])));
                sort($ids);

                DB::transaction(function () use ($call, $ids, $reason): void {
                    User::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
                    $locked = $this->applyTimeouts((int) $call->getKey(), null, false);

                    if ($locked->status === CallSession::STATUS_RINGING) {
                        $this->billing->finish($locked, CallSession::STATUS_FAILED, $reason, now(), null);
                    } elseif ($locked->status === CallSession::STATUS_ONGOING) {
                        $this->billing->finish($locked, CallSession::STATUS_ENDED, $reason, now(), null);
                    }
                }, attempts: self::TRANSACTION_ATTEMPTS);
            });
    }

    /**
     * End every ringing or ongoing call between two members, in either direction (one of them blocked the other).
     * Settles exactly like any other end: ringing calls fail unbilled, ongoing calls bill the started minutes only.
     */
    public function endCallsBetween(int $a, int $b, string $reason = self::END_REASON_BLOCKED): void
    {
        $ids = [$a, $b];
        sort($ids);

        CallSession::query()
            ->whereIn('status', CallSession::ACTIVE_STATUSES)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $pair) => $pair->where('caller_id', $a)->where('callee_id', $b))
                ->orWhere(fn (Builder $pair) => $pair->where('caller_id', $b)->where('callee_id', $a)))
            ->orderBy('id')
            ->pluck('id')
            ->each(function (int $id) use ($ids, $reason): void {
                DB::transaction(function () use ($id, $ids, $reason): void {
                    User::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
                    $this->finishActive($this->applyTimeouts($id, null, false), $reason);
                }, attempts: self::TRANSACTION_ATTEMPTS);
                $this->announceChange($ids);
            });
    }

    /**
     * Close every call still ringing for this host (she went offline, signed out or lost access). The calls fail without
     * being answered or billed, the existing call.cancel push (CallSession observer) takes the ring off her devices, and
     * both open apps are told at once. Safe to call repeatedly.
     */
    public function endRingingCallsFor(User $callee, string $reason = self::END_REASON_CALLEE_OFFLINE): int
    {
        $closed = 0;
        CallSession::query()
            ->where('status', CallSession::STATUS_RINGING)
            ->where('callee_id', $callee->getKey())
            ->orderBy('id')
            ->get(['id', 'caller_id', 'callee_id'])
            ->each(function (CallSession $call) use ($reason, &$closed): void {
                $ids = $this->participantIds($call);

                DB::transaction(function () use ($call, $ids, $reason, &$closed): void {
                    User::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
                    $locked = $this->applyTimeouts((int) $call->getKey(), null, false);

                    if ($locked->status === CallSession::STATUS_RINGING) {
                        $this->billing->finish($locked, CallSession::STATUS_FAILED, $reason, now(), null);
                        $closed++;
                    }
                }, attempts: self::TRANSACTION_ATTEMPTS);
                $this->announceChange($ids);
            });

        return $closed;
    }

    /**
     * Apply a trusted Agora "user left" notification (webhook) to the call that owns the channel.
     *
     * Only a normal leave (1), a REST kick (3) and an expired or invalid token (12) end a call. Network reasons
     * (2, 9, 10, 99), a device switch (5), Agora internals (4) and 999 are ignored: the client may be reconnecting,
     * and the heartbeat-staleness rule already ends calls of people who do not come back.
     *
     * Billing is settled as of the moment the participant left ($at, Agora's own timestamp), never as of now, so
     * minutes started after the leave are reversed even when an earlier transition already ended the call.
     * Corrections are idempotent, and channel names are never reused.
     */
    public function handleProviderLeave(string $channel, int $uid, int $reason, CarbonInterface $at): ?CallSession
    {
        if (! in_array($reason, [self::LEAVE_NORMAL, self::LEAVE_KICKED, self::LEAVE_TOKEN_EXPIRED], true)) {
            return null;
        }

        $known = CallSession::query()->where('channel_name', $channel)->first(['id', 'caller_id', 'callee_id', 'status']);
        if ($known === null) {
            return null;
        }
        if ($uid !== (int) $known->caller_id && $uid !== (int) $known->callee_id) {
            return null;
        }

        $ids = $this->participantIds($known);

        return DB::transaction(function () use ($known, $ids, $uid, $reason, $at): CallSession {
            $result = $this->applyProviderLeave($known, $ids, $uid, $reason, $at);
            if ($result->wasChanged(['status', 'ended_at', 'billed_minutes'])) {
                $this->announceChange($ids);
            }

            return $result;
        }, attempts: self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Ask both participants' open clients to refresh (same topics the call API broadcasts). Runs after the outermost
     * commit, is dropped with a rolled-back attempt, and can never fail the request that caused it.
     *
     * @param  list<int>  $userIds
     */
    public function announceChange(array $userIds): void
    {
        DB::afterCommit(static function () use ($userIds): void {
            foreach ($userIds as $userId) {
                try {
                    event(new MemberPageUpdated($userId, ['calls', 'wallet', 'earnings', 'home', 'notifications']));
                } catch (Throwable $exception) {
                    Log::error('Call update broadcast failed.', ['user_id' => $userId, 'exception' => $exception::class]);
                }
            }
        });
    }

    /** @param list<int> $ids participant ids, ascending */
    private function applyProviderLeave(CallSession $known, array $ids, int $uid, int $reason, CarbonInterface $at): CallSession
    {
        User::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);

        // Never act on a future timestamp (clock skew); the lower bound depends on the call state below.
        $now = now()->toImmutable();
        $leftAt = CarbonImmutable::instance($at);
        if ($leftAt->gt($now)) {
            $leftAt = $now;
        }

        // Locks the call, then judges the ring timeout as of $leftAt and bills minutes started up to $leftAt. Heartbeat
        // staleness is not judged here: Agora's leave time is trusted and wins over the last heartbeat (so minutes started
        // after the leave are not billed, and minutes up to it are). It may already have ended the call. A leave never prepays a minute.
        $locked = $this->applyTimeouts((int) $known->getKey(), $leftAt, false, trustedLeave: true);

        // A trusted leave may arrive after a horizon job or terminal transition. Apply the earlier
        // event once, under the same locks used by charging, including when the call already ended.
        if ($locked->isTerminal() && $locked->answered_at !== null && $locked->ended_at !== null
            && $leftAt->gte($locked->answered_at->startOfSecond()) && $leftAt->lt($locked->ended_at)) {
            // An admin cut is the cause of the leaves that follow it (the channel kick, the apps closing after the refresh).
            // Agora reports whole seconds while ended_at has microseconds, so a leave in the second of the cut (or later) is
            // that echo and changes nothing. Only a leave at least one full second before the cut is a genuine earlier leave:
            // it may still pull ended_at and billing back, but the reason stays admin_ended and nobody is credited as the actor.
            $adminEnded = $locked->end_reason === self::END_REASON_ADMIN_ENDED;
            if ($adminEnded && $leftAt->gte($locked->ended_at->startOfSecond())) {
                return $locked;
            }
            if ($leftAt->lt($locked->answered_at)) {
                $leftAt = CarbonImmutable::instance($locked->answered_at);
            }
            $this->billing->reconcileProviderLeave($locked, $leftAt, $locked->ended_at);
            $locked->forceFill($adminEnded ? ['ended_at' => $leftAt] : [
                'ended_at' => $leftAt,
                'end_reason' => $reason === self::LEAVE_NORMAL ? 'hangup' : 'connection_lost',
                'ended_by_user_id' => $reason === self::LEAVE_NORMAL ? $uid : null,
            ])->save();

            return $locked;
        }

        if ($locked->status === CallSession::STATUS_ONGOING && $locked->answered_at !== null) {
            // A leave that happened before the call was answered (the caller rejoined while ringing and the
            // notification arrived late) says nothing about the answered call. Agora timestamps are whole seconds.
            if ($leftAt->lt($locked->answered_at->startOfSecond())) {
                return $locked;
            }
            if ($leftAt->lt($locked->answered_at)) {
                $leftAt = CarbonImmutable::instance($locked->answered_at);
            }

            $billedThrough = $leftAt->endOfSecond();

            return $reason === self::LEAVE_NORMAL
                ? $this->billing->finish($locked, CallSession::STATUS_ENDED, 'hangup', $leftAt, $uid, $billedThrough)
                : $this->billing->finish($locked, CallSession::STATUS_ENDED, 'connection_lost', $leftAt, null, $billedThrough);
        }

        if ($locked->status === CallSession::STATUS_RINGING && $reason === self::LEAVE_NORMAL && $uid === (int) $locked->caller_id) {
            $created = $locked->created_at !== null ? CarbonImmutable::instance($locked->created_at) : $leftAt;

            return $this->billing->finish($locked, CallSession::STATUS_CANCELLED, 'cancelled', $leftAt->lt($created) ? $created : $leftAt, $uid);
        }

        return $locked;
    }

    /** @return array{call:CallSession,rtc:array<string,mixed>} */
    public function renewToken(User $user, CallSession $call): array
    {
        $this->assertEnabled();
        $this->assertParticipant($user, $call);
        if ($this->isBlocked((int) $call->caller_id, (int) $call->callee_id)) {
            throw CallException::forbidden(__('errors.calls.connection_unavailable'));
        }
        // The middleware lets a Host Terms-locked host reach this route for an ongoing call only (a token renewal keeps it alive).
        if ($call->status !== CallSession::STATUS_ONGOING && app(HostTermsService::class)->requiresAcceptance($user)) {
            throw CallException::hostTermsRequired();
        }
        // Same for the age lock (member.adult leaves this route open to keep an ongoing call alive).
        if ($call->status !== CallSession::STATUS_ONGOING && ! $user->loadMissing('profile')->meetsAgeRule()) {
            throw CallException::forbidden(__('errors.calls.caller_not_eligible'));
        }
        if ($call->is_billable && ! $this->tokens->paidReady()) {
            throw CallException::notConfigured();
        }
        // Settle every due minute first (it can end the call), so the token horizon is computed from the new funded_until.
        $call = $this->refresh($call, countMiss: (int) $call->callee_id !== (int) $user->getKey());

        if (! $call->isActive()) {
            throw CallException::conflict(__('errors.calls.ended'));
        }
        // A callee must not join the channel (and see or hear the caller) before accepting and the first minute is paid.
        if ($call->status === CallSession::STATUS_RINGING && ($call->is_billable || (int) $call->callee_id === (int) $user->getKey())) {
            throw CallException::conflict(__('errors.calls.accept_before_join'));
        }

        return ['call' => $call, 'rtc' => $this->tokens->rtcFor($call, $user)];
    }

    /** @return array<string,mixed>|null RTC credentials when the call is still joinable by this participant */
    public function rtcFor(User $user, CallSession $call): ?array
    {
        $joinable = $call->status === CallSession::STATUS_ONGOING
            || ($call->status === CallSession::STATUS_RINGING && ! $call->is_billable && (int) $call->caller_id === (int) $user->getKey());

        return $joinable ? $this->tokens->rtcFor($call, $user) : null;
    }

    /**
     * Remove a finished call from this participant's history only (idempotent). The row is never deleted, so the other
     * participant's history, billing and admin reports are unaffected; the participant can still open it by id.
     */
    public function hide(User $user, CallSession $call): CallSession
    {
        $this->assertParticipant($user, $call);

        $result = DB::transaction(function () use ($user, $call): CallSession|CallException {
            // Locks the row and applies any due timeout, so a ring that has just expired is already `missed` (terminal).
            $locked = $this->applyTimeouts((int) $call->getKey());
            if (! $locked->isTerminal()) {
                return CallException::conflict(__('errors.calls.remove_after_ended'));
            }

            $column = (int) $locked->caller_id === (int) $user->getKey() ? 'caller_hidden_at' : 'callee_hidden_at';
            if ($locked->{$column} === null) {
                $locked->forceFill([$column => now()])->save();
            }

            return $locked;
        }, attempts: self::TRANSACTION_ATTEMPTS);

        if ($result instanceof CallException) {
            throw $result;
        }

        return $result;
    }

    /**
     * Hide every finished call up to `$upToId` from this member's own history by raising their watermark. The target is
     * clamped to the member's newest call and to just below their oldest unfinished call, and the watermark never goes
     * down. Writes only call_history_clears: calls, billing and the other participant are untouched.
     *
     * @return int the member's watermark after the request
     */
    public function clearHistory(User $user, int $upToId): int
    {
        $userId = (int) $user->getKey();
        $this->expireActiveFor([$userId]);

        $mine = fn (Builder $query): Builder => $query->where(fn (Builder $pair) => $pair->where('caller_id', $userId)->orWhere('callee_id', $userId));
        $max = (int) ($mine(CallSession::query())->max('id') ?? 0);
        $unfinished = $mine(CallSession::query()->whereIn('status', CallSession::ACTIVE_STATUSES))->min('id');
        $target = min($upToId, $max, $unfinished !== null ? (int) $unfinished - 1 : PHP_INT_MAX);

        return DB::transaction(function () use ($userId, $target): int {
            $now = now();
            DB::table('call_history_clears')->insertOrIgnore(['user_id' => $userId, 'cleared_through_call_id' => 0, 'created_at' => $now, 'updated_at' => $now]);
            $row = CallHistoryClear::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            if ($target > (int) $row->cleared_through_call_id) {
                $row->forceFill(['cleared_through_call_id' => $target])->save();
            }

            return (int) $row->cleared_through_call_id;
        }, attempts: self::TRANSACTION_ATTEMPTS);
    }

    public function history(User $user, int $perPage): LengthAwarePaginator
    {
        $this->expireActiveFor([(int) $user->getKey()]);

        // Two index-friendly branches joined as a derived table, instead of one OR (which made MySQL scan the primary
        // key backwards). A derived table, not `whereIn`: MySQL runs an IN (... UNION ...) once per row. A call never
        // has caller == callee, so UNION ALL cannot repeat an id.
        // Calls at or below the member's "clear history" watermark stay out of both branches.
        $floor = (int) (CallHistoryClear::query()->whereKey($user->getKey())->value('cleared_through_call_id') ?? 0);
        $asCaller = DB::table('call_sessions')->select('id')->where('caller_id', $user->getKey())->whereNull('caller_hidden_at')->where('id', '>', $floor);
        $asCallee = DB::table('call_sessions')->select('id')->where('callee_id', $user->getKey())->whereNull('callee_hidden_at')->where('id', '>', $floor);

        return CallSession::query()
            ->select('call_sessions.*')
            ->joinSub($asCaller->unionAll($asCallee), 'mine', 'mine.id', '=', 'call_sessions.id')
            ->with(['caller.profile', 'callee.profile', 'callee.hostCallPlan', 'rating'])
            ->orderByDesc('call_sessions.id')
            ->paginate($perPage);
    }

    /**
     * Which of these peers have a block with the viewer in either direction: one query for the whole list.
     *
     * @param  iterable<int>  $peerIds
     * @return list<int>
     */
    public function blockedPeerIds(User $user, iterable $peerIds): array
    {
        $ids = collect($peerIds)->map(fn ($id): int => (int) $id)->unique()->values()->all();
        if ($ids === []) {
            return [];
        }
        $userId = (int) $user->getKey();

        return DB::table('user_interactions')->where('type', 'block')
            ->where(fn ($query) => $query
                ->where(fn ($pair) => $pair->where('user_id', $userId)->whereIn('target_user_id', $ids))
                ->orWhere(fn ($pair) => $pair->where('target_user_id', $userId)->whereIn('user_id', $ids)))
            ->get(['user_id', 'target_user_id'])
            ->map(fn ($row): int => (int) $row->user_id === $userId ? (int) $row->target_user_id : (int) $row->user_id)
            ->all();
    }

    /**
     * Which call types this viewer may start with each peer right now, for the history "call again" button.
     * Boy viewers only, and only for girl peers; every other peer maps to null. Mirrors the static part of
     * pairProblem (role, eligibility, blocks, paid-host plan, per-type switch, Host Terms) and deliberately ignores
     * presence and busy state: the real start still checks them. One block query and one terms query for the whole list.
     *
     * @param  iterable<User|null>  $peers
     * @param  array<int,int>|null  $blockedPeerIds  the viewer's blocked peers (either direction), when already queried for this list
     * @return array<int, array{audio:bool,video:bool}|null> keyed by peer id
     */
    public function callOptionsFor(User $caller, iterable $peers, ?array $blockedPeerIds = null): array
    {
        $peers = collect($peers)->filter(fn ($peer): bool => $peer instanceof User)->unique(fn (User $peer): int => (int) $peer->getKey())->values();
        $options = [];
        foreach ($peers as $peer) {
            $options[(int) $peer->getKey()] = null;
        }
        if ($peers->isEmpty() || $this->callerProblem($caller) !== null) {
            return $options;
        }

        $girls = $peers->filter(fn (User $peer): bool => ! $peer->is($caller) && $this->role($peer) === 'girl')->values();
        if ($girls->isEmpty()) {
            return $options;
        }
        $ids = $girls->map(fn (User $peer): int => (int) $peer->getKey())->all();
        $callerId = (int) $caller->getKey();
        $blocked = $blockedPeerIds ?? $this->blockedPeerIds($caller, $ids);
        $locked = [...app(HostTermsService::class)->lockedAmong($ids), ...app(MemberTermsService::class)->lockedAmong($ids)];

        foreach ($girls as $girl) {
            $id = (int) $girl->getKey();
            $callable = $this->isEligible($girl)
                && ! in_array($id, $blocked, true)
                && (! $girl->is_paid_host || (bool) $girl->hostCallPlan?->is_active)
                && ! in_array($id, $locked, true);
            $options[$id] = [
                'audio' => $callable && (bool) $girl->audio_call_enabled,
                'video' => $callable && (bool) $girl->video_call_enabled,
            ];
        }

        return $options;
    }

    /** Apply ring timeouts, connection loss and due billing to every open call. @return array{missed:int,ended:int,checked:int} */
    public function sweep(): array
    {
        $totals = ['missed' => 0, 'ended' => 0, 'checked' => 0];
        $now = now()->toImmutable();

        $sweepOne = function (int $id) use (&$totals, $now): void {
            try {
                $known = CallSession::query()->find($id, ['id', 'caller_id', 'callee_id', 'status']);
                $before = $known?->status;
                $after = DB::transaction(fn (): string => $this->applyTimeouts($id, $now)->status, attempts: self::TRANSACTION_ATTEMPTS);
                $totals['checked']++;
                if ($before !== $after) {
                    $totals[$after === CallSession::STATUS_MISSED ? 'missed' : 'ended']++;
                    // Both open apps learn at once instead of on their next poll or heartbeat (markMissed announces its own).
                    if ($known !== null && $after !== CallSession::STATUS_MISSED) {
                        $this->announceChange($this->participantIds($known));
                    }
                }
            } catch (Throwable $exception) {
                Log::error('Call sweep failed for a call.', ['call_id' => $id, 'exception' => $exception::class]);
            }
        };

        CallSession::query()->where('status', CallSession::STATUS_RINGING)->where('ring_expires_at', '<=', $now)
            ->orderBy('id')->pluck('id')->each($sweepOne);
        CallSession::query()->where('status', CallSession::STATUS_ONGOING)
            ->orderBy('id')->pluck('id')->each($sweepOne);

        return $totals;
    }

    /**
     * Settle one ongoing call now (queued for the moment each paid minute runs out). When that ends the
     * call, both participants' open apps are told at once. Lock participants before the call and wallets.
     */
    public function settleNow(int $id): void
    {
        $known = CallSession::query()->find($id, ['id', 'caller_id', 'callee_id', 'status']);
        if ($known === null || $known->status !== CallSession::STATUS_ONGOING) {
            return;
        }

        $ids = $this->participantIds($known);
        DB::transaction(function () use ($id, $ids): void {
            if ($this->applyTimeouts($id)->status !== CallSession::STATUS_ONGOING) {
                $this->announceChange($ids);
            }
        }, attempts: self::TRANSACTION_ATTEMPTS);
    }

    /**
     * A member just received coins or may spend them again (top-up, refund, unpause). When they are the caller of an
     * ongoing billable call, prepay its next minute if now possible and tell both open apps to refresh, so the app
     * renews the RTC token and sees the later funded_until. Runs after the triggering transaction committed, in its
     * own transaction (participants then call, as everywhere), and never fails the caller.
     */
    public function refreshCallsAfterCoinsAvailable(int $userId): void
    {
        try {
            $ids = CallSession::query()->where('status', CallSession::STATUS_ONGOING)->where('is_billable', true)
                ->where('caller_id', $userId)->orderBy('id')->pluck('id');
            foreach ($ids as $id) {
                $known = CallSession::query()->find($id, ['id', 'caller_id', 'callee_id', 'status']);
                if ($known === null) {
                    continue;
                }
                DB::transaction(fn (): CallSession => $this->applyTimeouts((int) $id), attempts: self::TRANSACTION_ATTEMPTS);
                $this->announceChange($this->participantIds($known));
            }
        } catch (Throwable $exception) {
            Log::error('Call refresh after coins became available failed.', ['user_id' => $userId, 'exception' => $exception::class]);
        }
    }

    /**
     * Lock participants and the call, then apply timeout and due billing. Must run inside the caller's transaction;
     * used by services that must judge limits after any due minute has been settled (gifts).
     */
    public function lockAndSettle(int $id): CallSession
    {
        return $this->applyTimeouts($id);
    }

    /** Calls enabled, and the user takes part in the call (404 otherwise, so ids cannot be probed). */
    public function guardParticipant(User $user, CallSession $call): void
    {
        $this->assertEnabled();
        $this->assertParticipant($user, $call);
    }

    /** Opportunistic timeout/billing for one call. */
    public function refresh(CallSession $call, bool $countMiss = true): CallSession
    {
        if (! $call->isActive()) {
            return $call;
        }

        return DB::transaction(fn (): CallSession => $this->applyTimeouts((int) $call->getKey(), countMiss: $countMiss), attempts: self::TRANSACTION_ATTEMPTS);
    }

    // ------------------------------------------------------------------ creation

    /**
     * Find (or, with `$matchToken`, re-validate) a random-call host. Creates no call and charges nothing for the match;
     * like create() it may settle the caller's own stale calls first.
     * Pick mode applies createRandom's candidate rules to a query that skips `$excludeKeys`; confirm mode applies the
     * createForMatchedHost checks to the host bound in the token. Both also refuse billable matches while coin spending is paused.
     *
     * @param  list<string>  $excludeKeys  profile keys already shown; undecodable ones are ignored
     * @return array{match:array<string,mixed>,orbit:list<array{photo:?string}>,balance:int,type:string}
     */
    public function matchRandom(User $caller, string $type, array $excludeKeys = [], ?string $matchToken = null): array
    {
        $this->assertEnabled();
        $caller->loadMissing('profile');
        if ($problem = $this->callerProblem($caller)) {
            throw $problem;
        }
        $this->expireActiveFor([(int) $caller->getKey()]);
        if ($this->isBusy((int) $caller->getKey())) {
            throw CallException::callerBusy();
        }

        $balance = $this->wallets->balance($caller);

        $paused = app(EarningsHoldService::class)->spendingPaused($caller);

        if ($matchToken !== null && $matchToken !== '') {
            [$hostId, $tokenExpiry] = $this->decodeMatchToken($matchToken, $caller, $type);
            $host = $this->randomCandidateQuery($caller, $type)->whereKey($hostId)->first();
            if (! $host) {
                throw CallException::matchedHostUnavailable();
            }
            try {
                [$rate, $billable] = $this->quote($host, $type);
            } catch (CallException) {
                throw CallException::matchedHostUnavailable();
            }
            if ($billable) {
                if (! $this->tokens->paidReady()) {
                    throw CallException::notConfigured();
                }
                if ($paused) {
                    throw CallException::spendingPaused();
                }
                if ($balance < $rate) {
                    throw CallException::insufficientCoins($rate, $balance);
                }
            }

            return $this->matchPayload($caller, $host, $type, $rate, $billable, $balance, [], $tokenExpiry);
        }

        $ids = [];
        foreach (array_slice($excludeKeys, 0, 50) as $key) {
            try {
                $ids[] = $this->decodeProfileKey((string) $key);
            } catch (CallException) {
                // A key that does not decode excludes nothing.
            }
        }
        $ids = array_values(array_unique($ids));

        $query = $this->randomCandidateQuery($caller, $type);
        if ($ids !== []) {
            $query->whereKeyNot($ids);
        }

        $required = null;
        $paidUnavailable = false;
        $pausedSkip = false;
        $picked = null;
        foreach ($query->inRandomOrder()->limit(self::RANDOM_CANDIDATES)->get() as $candidate) {
            try {
                [$rate, $billable] = $this->quote($candidate, $type);
            } catch (CallException) {
                continue; // The host's plan was deactivated after the candidate query.
            }
            if ($billable && ! $this->tokens->paidReady()) {
                $paidUnavailable = true;

                continue;
            }
            if ($billable && $paused) {
                $pausedSkip = true;

                continue;
            }
            if ($billable && $balance < $rate) {
                $required = $required === null ? $rate : min($required, $rate);

                continue;
            }
            $picked = [$candidate, $rate, $billable];

            break;
        }

        if ($picked === null && ($paidUnavailable || $pausedSkip || $required !== null)) {
            // The sample held only paid hosts this caller cannot use; a free host outside it may still exist.
            $fallback = $this->randomCandidateQuery($caller, $type);
            if ($ids !== []) {
                $fallback->whereKeyNot($ids);
            }
            $freeHost = $fallback->where('is_paid_host', false)->inRandomOrder()->first();
            if ($freeHost) {
                try {
                    [$freeRate, $freeBillable] = $this->quote($freeHost, $type);
                    if (! $freeBillable) {
                        $picked = [$freeHost, $freeRate, false];
                    }
                } catch (CallException) {
                    // Plan deactivated: ignore this host and keep the original failure.
                }
            }
        }

        if ($picked === null) {
            if ($paidUnavailable) {
                throw CallException::notConfigured();
            }
            if ($pausedSkip) {
                throw CallException::spendingPaused();
            }
            if ($required !== null) {
                throw CallException::insufficientCoins($required, $balance);
            }

            throw CallException::noHostsAvailable($ids !== [] && $this->randomCandidateQuery($caller, $type)->exists());
        }

        [$host, $rate, $billable] = $picked;
        $orbit = $this->randomCandidateQuery($caller, $type)
            ->whereKeyNot((int) $host->getKey())
            ->inRandomOrder()
            ->limit(8)
            ->get();

        return $this->matchPayload($caller, $host, $type, $rate, $billable, $balance, $orbit->all());
    }

    /**
     * @param  list<User>  $orbit
     * @return array{match:array<string,mixed>,orbit:list<array{photo:?string}>,balance:int,type:string}
     */
    private function matchPayload(User $caller, User $host, string $type, int $rate, bool $billable, int $balance, array $orbit, ?int $expiresAt = null): array
    {
        $key = $this->encodeProfileKey((int) $host->getKey());

        return [
            'match' => [
                'profile_key' => $key,
                // For the report and block actions on the match card.
                'user_id' => (int) $host->getKey(),
                'name' => $host->name,
                'age' => $host->displayAge(),
                'photo' => MemberPhoto::route('api.website.home.random-call-profile-photo', $host, ['profileKey' => $key, 'mode' => $type]),
                'match_token' => $this->encodeMatchToken($caller, $host, $type, $expiresAt),
                'presence' => 'online',
                'is_paid_host' => (bool) $host->is_paid_host,
                'billable' => $billable,
                'coins_per_minute' => $billable ? $rate : 0,
            ],
            'orbit' => array_map(function (User $other) use ($type): array {
                $otherKey = $this->encodeProfileKey((int) $other->getKey());

                return ['photo' => MemberPhoto::route('api.website.home.random-call-profile-photo', $other, ['profileKey' => $otherKey, 'mode' => $type])];
            }, $orbit),
            'balance' => $balance,
            'type' => $type,
        ];
    }

    /** @param int|null $hostId the host the client matched (random + profile_key); null lets the server pick */
    private function createRandom(User $caller, string $type, string $key, ?int $hostId = null): CallSession|CallException
    {
        $caller->loadMissing('profile');
        if ($problem = $this->callerProblem($caller)) {
            return $problem;
        }

        // Settle the caller's own stale calls first; a caller who is genuinely busy fails fast instead of looping candidates.
        $this->expireActiveFor([(int) $caller->getKey()]);
        if ($this->isBusy((int) $caller->getKey())) {
            return CallException::callerBusy();
        }

        if ($hostId !== null) {
            return $this->createForMatchedHost($caller, $type, $key, $hostId);
        }

        $balance = $this->wallets->balance($caller);
        $required = null;
        $paidUnavailable = false;
        foreach ($this->randomCandidates($caller, $type) as $candidate) {
            try {
                [$rate, $billable] = $this->quote($candidate, $type);
            } catch (CallException) {
                continue; // The host's plan was deactivated after the candidate query.
            }
            if ($billable && ! $this->tokens->paidReady()) {
                $paidUnavailable = true;

                continue;
            }
            if ($billable && $balance < $rate) {
                $required = $required === null ? $rate : min($required, $rate);

                continue;
            }

            $result = $this->attempt($caller, (int) $candidate->getKey(), $type, 'random', $key);
            if ($result instanceof CallSession) {
                return $result;
            }
            if ($result->status === 503) {
                return $result;
            }
            if ($result->status === 422) {
                $needed = (int) ($result->extra['required_coins'] ?? $rate);
                $required = $required === null ? $needed : min($required, $needed);
            }
        }

        if ($paidUnavailable) {
            return CallException::notConfigured();
        }

        return $required !== null
            ? CallException::insufficientCoins($required, $balance)
            : CallException::conflict(__('errors.calls.no_hosts_available'));
    }

    /**
     * A random call to the host the client matched. The host must still pass exactly the random-candidate rules
     * (online, type enabled, eligible and not blocked, not busy, active plan when paid) and the caller must afford one
     * minute; anything else about the host is the single "no longer available" 409 so the client can shuffle again.
     */
    private function createForMatchedHost(User $caller, string $type, string $key, int $hostId): CallSession|CallException
    {
        $host = $this->randomCandidateQuery($caller, $type)->whereKey($hostId)->first();
        if (! $host) {
            return CallException::conflict(__('errors.calls.matched_host_unavailable'));
        }

        try {
            [$rate, $billable] = $this->quote($host, $type);
        } catch (CallException) {
            return CallException::conflict(__('errors.calls.matched_host_unavailable'));
        }
        if ($billable) {
            if (! $this->tokens->paidReady()) {
                return CallException::notConfigured();
            }
            $balance = $this->wallets->balance($caller);
            if ($balance < $rate) {
                return CallException::insufficientCoins($rate, $balance);
            }
        }

        $result = $this->attempt($caller, $hostId, $type, 'random', $key);
        // attempt() re-checks the pair under lock; a host that changed since the candidate query is "no longer available",
        // while the caller's own busy state and balance keep their specific answers.
        if ($result instanceof CallException && in_array($result->status, [404, 409], true) && $result->reason !== CallException::REASON_CALLER_BUSY) {
            return CallException::conflict(__('errors.calls.matched_host_unavailable'));
        }

        return $result;
    }

    /** @return Collection<int,User> */
    private function randomCandidates(User $caller, string $type)
    {
        return $this->randomCandidateQuery($caller, $type)
            ->inRandomOrder()
            ->limit(self::RANDOM_CANDIDATES)
            ->get();
    }

    /** The random-candidate eligibility rules, shared by server-picked and client-matched random calls. @return Builder<User> */
    private function randomCandidateQuery(User $caller, string $type): Builder
    {
        $column = $type === 'audio' ? 'audio_call_enabled' : 'video_call_enabled';
        $callerId = (int) $caller->getKey();
        $now = now();

        $query = User::query()
            ->with(['profile', 'hostCallPlan'])
            ->where('status', 'active')
            ->where('is_verified', true)
            ->where($column, true)
            // A member an admin hid from Explore gets no random calls either.
            ->where('explore_visible', true)
            ->where(fn (Builder $query) => $query->where('is_paid_host', false)->orWhereHas('hostCallPlan', fn (Builder $plan) => $plan->where('is_active', true)))
            ->whereKeyNot($callerId)
            ->whereNotNull('profile_image_path')
            ->whereHas('profile', fn (Builder $profile) => UserProfile::whereAgeAllowed($profile->where('account_type', 'girl')))
            ->whereNotExists(fn ($blocked) => $blocked->selectRaw('1')->from('user_interactions as call_blocks')
                ->where('call_blocks.type', 'block')
                ->where(fn ($pair) => $pair
                    ->where(fn ($outgoing) => $outgoing->where('call_blocks.user_id', $callerId)->whereColumn('call_blocks.target_user_id', 'users.id'))
                    ->orWhere(fn ($incoming) => $incoming->whereColumn('call_blocks.user_id', 'users.id')->where('call_blocks.target_user_id', $callerId))))
            ->whereNotExists(fn ($busy) => $busy->selectRaw('1')->from('call_sessions as busy_calls')
                ->where(fn ($participant) => $participant->whereColumn('busy_calls.caller_id', 'users.id')->orWhereColumn('busy_calls.callee_id', 'users.id'))
                ->where(fn ($open) => $open->where('busy_calls.status', CallSession::STATUS_ONGOING)
                    ->orWhere(fn ($ringing) => $ringing->where('busy_calls.status', CallSession::STATUS_RINGING)->where('busy_calls.ring_expires_at', '>', $now))));

        // Online, signed in and recently active, exactly as for a direct call.
        app(CalleeReachability::class)->scope($query);

        // One who has not accepted the current Terms and Community Guidelines cannot answer either.
        app(MemberTermsService::class)->whereAcceptedCurrent($query);

        // Every candidate is a girl: one who has not accepted the current Host Terms is locked out of the app, so she is offline.
        return app(HostTermsService::class)->whereAcceptedCurrent($query);
    }

    /**
     * Create the ringing call inside a transaction holding both user rows, so the busy rule cannot be raced.
     * Returns the call (new, or the existing one for a replayed key) or the failure to throw after commit.
     */
    private function attempt(User $callerUser, int $calleeId, string $type, string $mode, string $key): CallSession|CallException
    {
        $callerId = (int) $callerUser->getKey();
        $ids = [$callerId, $calleeId];
        sort($ids);

        // Settle stale calls before locking this pair: those calls can have additional participants.
        $this->expireActiveFor($ids);

        return DB::transaction(function () use ($callerId, $calleeId, $type, $mode, $key, $ids): CallSession|CallException {
            User::query()->whereIn('id', array_unique($ids))->orderBy('id')->lockForUpdate()->get(['id']);

            $caller = User::query()->with('profile')->findOrFail($callerId);
            $callee = User::query()->with(['profile', 'hostCallPlan'])->find($calleeId);
            if (! $callee) {
                return CallException::notFound(__('errors.calls.member_unavailable'));
            }

            if ($existing = $this->findByKey($callerId, $key)) {
                return $existing;
            }
            if ($problem = $this->pairProblem($caller, $callee, $type)) {
                return $problem;
            }
            if ($this->isBusy($calleeId)) {
                return CallException::conflict(__('errors.calls.host_busy'));
            }
            if ($this->isBusy($callerId)) {
                return CallException::callerBusy();
            }

            [$rate, $billable, $plan] = $this->quote($callee, $type);
            if ($billable) {
                if (! $this->tokens->paidReady()) {
                    return CallException::notConfigured();
                }
                if (app(EarningsHoldService::class)->spendingPaused($callerId)) {
                    return CallException::conflict(__('errors.wallet.spending_paused'));
                }
                $balance = $this->wallets->balance($caller);
                if ($balance < $rate) {
                    return CallException::insufficientCoins($rate, $balance);
                }
            }

            $now = now()->toImmutable();
            $call = CallSession::query()->create([
                'caller_id' => $callerId,
                'callee_id' => $calleeId,
                'type' => $type,
                'mode' => $mode,
                'status' => CallSession::STATUS_RINGING,
                'channel_name' => 'lvz_pending_'.Str::lower(Str::random(24)),
                'idempotency_key' => $key,
                'rate_coins_per_minute' => $billable ? $rate : 0,
                'is_billable' => $billable,
                'commission_percentage' => $billable ? $plan?->commission_percentage : null,
                'coin_value_micro_inr' => $billable ? $this->revenue->coinValueMicroInr() : null,
                'host_call_plan_id' => $billable ? $plan?->getKey() : null,
                'ring_expires_at' => $now->addSeconds($this->ringTimeout()),
                'caller_last_seen_at' => $now,
            ]);
            $call->forceFill(['channel_name' => 'lvz_'.$call->getKey().'_'.Str::lower(Str::random(12))])->save();

            return $call;
        }, attempts: self::TRANSACTION_ATTEMPTS);
    }

    private function callerProblem(User $caller): ?CallException
    {
        if ($this->role($caller) !== 'boy') {
            return CallException::forbidden(__('errors.calls.members_only'));
        }
        if (! $this->isEligible($caller)) {
            return CallException::forbidden(__('errors.calls.caller_not_eligible'));
        }

        return null;
    }

    /** Eligibility, block and availability rules shared by direct and random calls (busy/balance are checked by the caller). */
    private function pairProblem(User $caller, User $callee, string $type): ?CallException
    {
        if ($problem = $this->callerProblem($caller)) {
            return $problem;
        }
        // One generic answer for "no such member", wrong pairing, ineligible and blocked, so a raw callee id
        // cannot be used to probe account facts. Availability (409) is only revealed for an otherwise eligible pair.
        if ($callee->is($caller)
            || $this->role($callee) !== 'girl'
            || ! $this->isEligible($callee)
            || $this->isBlocked((int) $caller->getKey(), (int) $callee->getKey())) {
            return CallException::notFound(__('errors.calls.member_unavailable'));
        }
        if ($callee->is_paid_host && ! $callee->hostCallPlan?->is_active) {
            return CallException::conflict(__('errors.calls.host_unavailable'));
        }

        $enabled = $type === 'audio' ? $callee->audio_call_enabled : $callee->video_call_enabled;
        if (! $enabled) {
            return CallException::conflict($type === 'audio' ? __('errors.calls.host_not_accepting_audio') : __('errors.calls.host_not_accepting_video'));
        }
        // Server-side presence: her online switch on an active, verified account (see CalleeReachability). A registered
        // push device alone never makes her callable.
        if (! app(CalleeReachability::class)->isReachable($callee)) {
            return CallException::conflict(__('errors.calls.host_offline'));
        }
        // A host locked out until she accepts the current Host Terms cannot answer: she is treated as offline.
        if (app(HostTermsService::class)->requiresAcceptance($callee) || app(MemberTermsService::class)->requiresAcceptance($callee)) {
            return CallException::conflict(__('errors.calls.host_offline'));
        }

        return null;
    }

    /** @return array{0:int,1:bool,2:HostCallPlan|null} rate per minute, billable, plan snapshot source */
    private function quote(User $callee, string $type): array
    {
        if (! $callee->is_paid_host) {
            return [0, false, null];
        }

        $plan = $this->pricing->getHostPlan($callee);
        if (! $plan->is_active) {
            // An inactive plan is treated like a missing one for new paid calls.
            throw CallException::conflict(__('errors.calls.host_unavailable'));
        }
        $rate = $this->revenue->price($plan, $type === 'audio' ? RevenueShareCalculator::AUDIO : RevenueShareCalculator::VIDEO);

        return [$rate, $rate > 0, $plan];
    }

    private function resolveCalleeId(array $input): int
    {
        if (! empty($input['profile_key'])) {
            return $this->decodeProfileKey((string) $input['profile_key']);
        }

        return (int) ($input['callee_id'] ?? 0);
    }

    /** Binds a match to its caller, host and call type for {@see MATCH_TOKEN_TTL} seconds; confirm mode accepts nothing else.
     * A confirm re-issues the token with the original `$expiresAt`, so one match lives at most that long in total. */
    private function encodeMatchToken(User $caller, User $host, string $type, ?int $expiresAt = null): string
    {
        return Crypt::encryptString(json_encode([
            'c' => (int) $caller->getKey(),
            'h' => (int) $host->getKey(),
            't' => $type,
            'e' => $expiresAt ?? now()->getTimestamp() + self::MATCH_TOKEN_TTL,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The host id and expiry of a match token that is intact, unexpired, for this caller and type; anything else is the generic "no longer available".
     *
     * @return array{0:int,1:int}
     */
    private function decodeMatchToken(string $token, User $caller, string $type): array
    {
        try {
            $data = json_decode(Crypt::decryptString($token), true, 4, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw CallException::matchedHostUnavailable();
        }
        if (! is_array($data)
            || ($data['c'] ?? null) !== (int) $caller->getKey()
            || ($data['t'] ?? null) !== $type
            || ! is_int($data['e'] ?? null) || $data['e'] < now()->getTimestamp()
            || ! is_int($data['h'] ?? null) || $data['h'] < 1) {
            throw CallException::matchedHostUnavailable();
        }

        return [$data['h'], $data['e']];
    }

    /** Same encoding as HomeController::profileKey(): URL-safe base64 of Crypt::encryptString(user id). */
    private function encodeProfileKey(int $userId): string
    {
        return rtrim(strtr(Crypt::encryptString((string) $userId), '+/', '-_'), '=');
    }

    /** Inverse of encodeProfileKey(); see HomeController::profileKey(). */
    private function decodeProfileKey(string $profileKey): int
    {
        if (preg_match('/\A[A-Za-z0-9_-]+\z/', $profileKey) !== 1) {
            throw CallException::notFound(__('errors.calls.member_unavailable'));
        }

        try {
            $encoded = strtr($profileKey, '-_', '+/');
            $userId = Crypt::decryptString($encoded.str_repeat('=', (4 - strlen($encoded) % 4) % 4));
        } catch (DecryptException) {
            throw CallException::notFound(__('errors.calls.member_unavailable'));
        }

        if (! ctype_digit($userId) || (int) $userId < 1) {
            throw CallException::notFound(__('errors.calls.member_unavailable'));
        }

        return (int) $userId;
    }

    // ------------------------------------------------------------------ state transitions

    private function closeRinging(CallSession $call, User $user, string $status, string $reason, string $conflict): CallSession
    {
        $result = DB::transaction(function () use ($call, $user, $status, $reason, $conflict): CallSession|CallException {
            $locked = $this->applyTimeouts((int) $call->getKey());
            if ($locked->status === CallSession::STATUS_RINGING) {
                // A decline or a caller's cancel is neutral for her missed-call streak (only ring-outs count).
                return $this->billing->finish($locked, $status, $reason, now(), (int) $user->getKey());
            }
            if ($locked->status === $status) {
                return $locked; // Replay.
            }
            if ($locked->status === CallSession::STATUS_MISSED) {
                return CallException::conflict(__('errors.calls.expired'));
            }

            return CallException::conflict($conflict);
        }, attempts: self::TRANSACTION_ATTEMPTS);

        if ($result instanceof CallException) {
            throw $result;
        }

        return $result;
    }

    /** Lock participants and the call, then apply timeout and billing. Call inside a transaction. */
    private function applyTimeouts(int $id, ?CarbonInterface $now = null, bool $fundAhead = true, bool $trustedLeave = false, bool $countMiss = true): CallSession
    {
        $now = ($now ?? now())->toImmutable();
        $call = $this->billing->lockParticipantsAndCall($id);

        if ($call->status === CallSession::STATUS_RINGING && $call->ring_expires_at !== null && $call->ring_expires_at->lte($now)) {
            return $this->markMissed($call, $countMiss);
        }
        if ($call->status === CallSession::STATUS_ONGOING) {
            if ($call->is_billable && ! $this->tokens->paidReady()) {
                return $this->billing->finish($call, CallSession::STATUS_ENDED, 'connection_lost', $now, null);
            }

            return $this->billing->settle($call, $now, $fundAhead, $trustedLeave);
        }

        return $call;
    }

    private function markMissed(CallSession $call, bool $countMiss = true): CallSession
    {
        $call->forceFill([
            'status' => CallSession::STATUS_MISSED,
            'end_reason' => 'timeout',
            'ended_at' => $call->ring_expires_at,
        ])->save();

        app(AgoraChannelControlService::class)->queueBan($call);
        // Whoever applied the timeout (the caller's poll, a sweep), both open apps close the ring at once.
        $this->announceChange($this->participantIds($call));

        if ($call->callee_id !== null) {
            // Counted in this very transaction (the call only leaves "ringing" once): her run of unanswered calls, maybe offline now.
            $forcedOffline = $countMiss && app(MissedCallPresenceGuard::class)->recordRingOut($call);
            // After commit: never write notification rows while holding the call-row lock. The dedupe key keeps it once-only,
            // and a notification problem must not turn the committed (missed) state into an error.
            DB::afterCommit(function () use ($call, $forcedOffline): void {
                try {
                    $caller = User::query()->find($call->caller_id);
                    $audio = $call->type === 'audio';
                    // Dispatcher: policy, inbox row (block and opt-out rules), delivery row and the generic push. The lang keys are the
                    // fallback text; the dedupe key keeps it once-only.
                    app(AutomaticNotificationDispatcher::class)->send(
                        AutomaticNotificationKeys::MISSED_CALL,
                        (int) $call->callee_id,
                        $caller !== null ? ['caller_name' => (string) $caller->name, 'name' => (string) $caller->name] : [],
                        ['call_id' => $call->id, 'caller_id' => $call->caller_id, 'call_type' => $call->type, 'link' => '/calls'],
                        'call:'.$call->id.':missed',
                        (int) $call->caller_id,
                        false,
                        'call.missed',
                        [
                            'title' => $audio ? 'notifications.calls.missed_title_audio' : 'notifications.calls.missed_title_video',
                            'message' => match (true) {
                                $audio && $caller !== null => 'notifications.calls.missed_message_audio_from',
                                $audio => 'notifications.calls.missed_message_audio',
                                $caller !== null => 'notifications.calls.missed_message_video_from',
                                default => 'notifications.calls.missed_message_video',
                            },
                        ],
                    );
                } catch (Throwable $exception) {
                    report($exception);
                }
                if ($forcedOffline) {
                    app(MissedCallPresenceGuard::class)->afterAutoOffline($call);
                }
            });
        }

        return $call;
    }

    /**
     * Whether the user is in an ongoing (answered) call right now, as caller or callee. Stale calls are settled first,
     * so a call whose peers went silent never keeps a host locked. A ringing call does not count.
     */
    public function hasOngoingCall(User $user): bool
    {
        $id = (int) $user->getKey();
        $this->expireActiveFor([$id]);

        return CallSession::query()
            ->where('status', CallSession::STATUS_ONGOING)
            ->where(fn (Builder $query) => $query->where('caller_id', $id)->orWhere('callee_id', $id))
            ->exists();
    }

    /** @param list<int> $userIds */
    private function expireActiveFor(array $userIds): void
    {
        CallSession::query()
            ->whereIn('status', CallSession::ACTIVE_STATUSES)
            ->where(fn (Builder $query) => $query->whereIn('caller_id', $userIds)->orWhereIn('callee_id', $userIds))
            ->orderBy('id')
            ->pluck('id')
            ->each(function (int $id): void {
                DB::transaction(fn () => $this->applyTimeouts($id), attempts: self::TRANSACTION_ATTEMPTS);
            });
    }

    // ------------------------------------------------------------------ helpers

    /** @return list<int> the call's participant ids, ascending (the user-lock order) */
    private function participantIds(CallSession $call): array
    {
        $ids = array_values(array_unique(array_filter([(int) $call->caller_id, (int) $call->callee_id])));
        sort($ids);

        return $ids;
    }

    private function assertEnabled(): void
    {
        if (! $this->tokens->enabled()) {
            throw CallException::notConfigured();
        }
    }

    /** Non-participants get a 404 so call ids cannot be probed. */
    private function assertParticipant(User $user, CallSession $call): void
    {
        if (! $call->isParticipant($user)) {
            throw CallException::notFound();
        }
    }

    private function findByKey(int $callerId, string $key): ?CallSession
    {
        return CallSession::query()->where('caller_id', $callerId)->where('idempotency_key', $key)->first();
    }

    private function isBusy(int $userId): bool
    {
        return CallSession::query()
            ->where(fn (Builder $query) => $query->where('caller_id', $userId)->orWhere('callee_id', $userId))
            ->where(fn (Builder $query) => $query->where('status', CallSession::STATUS_ONGOING)
                ->orWhere(fn (Builder $ringing) => $ringing->where('status', CallSession::STATUS_RINGING)->where('ring_expires_at', '>', now())))
            ->exists();
    }

    /**
     * A full block in either direction. `$currentRead` (inside a transaction that already read before it locked the
     * participants, as gifts do) makes MySQL read the latest committed rows instead of the transaction's snapshot.
     */
    public function isBlocked(int $a, int $b, bool $currentRead = false): bool
    {
        $query = DB::table('user_interactions')->where('type', 'block')->where(fn ($query) => $query
            ->where(fn ($pair) => $pair->where('user_id', $a)->where('target_user_id', $b))
            ->orWhere(fn ($pair) => $pair->where('user_id', $b)->where('target_user_id', $a)));

        return $currentRead ? $query->sharedLock()->first(['user_id']) !== null : $query->exists();
    }

    /** Ringing fails, ongoing ends; a finished call is left alone. The call row must be locked. */
    private function finishActive(CallSession $call, string $reason): void
    {
        if ($call->status === CallSession::STATUS_RINGING) {
            $this->billing->finish($call, CallSession::STATUS_FAILED, $reason, now(), null);
        } elseif ($call->status === CallSession::STATUS_ONGOING) {
            $this->billing->finish($call, CallSession::STATUS_ENDED, $reason, now(), null);
        }
    }

    private function isEligible(User $user): bool
    {
        $user->loadMissing('profile');

        return $user->status === 'active' && $user->is_verified && $user->meetsAgeRule();
    }

    private function role(User $user): string
    {
        $user->loadMissing('profile');

        return strtolower(trim((string) $user->profile?->account_type));
    }

    private function ringTimeout(): int
    {
        return max(5, (int) config('agora.ring_timeout', 45));
    }
}
