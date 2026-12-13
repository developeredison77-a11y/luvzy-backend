<?php

declare(strict_types=1);

namespace App\Observers;

use App\Jobs\SendCallPush;
use App\Models\CallSession;
use App\Models\NotificationDelivery;
use App\Services\Notifications\AutomaticNotificationKeys;
use App\Services\Notifications\AutomaticNotificationPolicy;
use App\Services\Notifications\NotificationDeliveryRecorder;
use App\Services\Notifications\PolicyDecision;
use Throwable;

/**
 * Turns call state changes into pushes for the callee. Both hooks only dispatch (after commit, on the `push` queue); the
 * job re-reads the call, so a rolled-back or already-changed call never rings a phone. Nothing happens while FCM is off.
 *
 * The admin's Incoming Call switches (AutomaticNotificationPolicy) gate ONLY the incoming push: a denied push is recorded as
 * skipped and nothing is sent. The cancel push, call creation, the in-app ring, accept and billing never consult the policy.
 * An incoming call writes no inbox row (its delivery row is push-only, in_app_status `none`); the row is moved to accepted/failed by SendCallPush.
 */
final class CallSessionPushObserver
{
    public function created(CallSession $call): void
    {
        if ($call->status === CallSession::STATUS_RINGING && $call->callee_id !== null) {
            $this->dispatch($call, SendCallPush::KIND_INCOMING);
        }
    }

    public function updated(CallSession $call): void
    {
        // The original value is still the pre-save one inside `updated`.
        if ($call->wasChanged('status') && $call->getOriginal('status') === CallSession::STATUS_RINGING && $call->callee_id !== null) {
            $this->dispatch($call, SendCallPush::KIND_CANCEL);
        }
    }

    private function dispatch(CallSession $call, string $kind): void
    {
        if (! (bool) config('services.fcm.enabled')) {
            return;
        }

        $deliveryId = $kind === SendCallPush::KIND_INCOMING ? $this->incomingDelivery($call) : null;
        if ($kind === SendCallPush::KIND_INCOMING && $deliveryId === false) {
            return; // The policy said no: no incoming push (a skipped delivery row was recorded).
        }

        SendCallPush::dispatch((int) $call->getKey(), $kind, [], 1, $deliveryId ?: null)->afterCommit();
    }

    /**
     * The policy decides first. Only an exception while evaluating it fails open (the call still rings); a denial is final
     * whatever happens to the statistics row.
     *
     * @return int|false|null the queued delivery row id, null when none could be recorded (the push still goes out), false when denied
     */
    private function incomingDelivery(CallSession $call): int|false|null
    {
        $calleeId = (int) $call->callee_id;
        $callId = (int) $call->getKey();
        try {
            $decision = app(AutomaticNotificationPolicy::class)->decide($calleeId, AutomaticNotificationKeys::INCOMING_CALL);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        // The member's own in-app notifications switch only governs inbox rows; it must never stop her phone from ringing.
        if (! $decision->allowed && $decision->reason !== PolicyDecision::USER_OPTED_OUT) {
            try {
                app(NotificationDeliveryRecorder::class)->skipped(
                    $calleeId, NotificationDelivery::SOURCE_AUTOMATIC, AutomaticNotificationKeys::INCOMING_CALL, (string) $decision->reason,
                    callSessionId: $callId,
                );
            } catch (Throwable $exception) {
                report($exception);
            }

            return false;
        }

        try {
            return (int) app(NotificationDeliveryRecorder::class)
                ->pushOnly($calleeId, NotificationDelivery::SOURCE_AUTOMATIC, AutomaticNotificationKeys::INCOMING_CALL, $callId)->getKey();
        } catch (Throwable $exception) {
            report($exception); // Statistics only: the call still rings.

            return null;
        }
    }
}
