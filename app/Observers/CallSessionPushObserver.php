<?php

declare(strict_types=1);

namespace App\Observers;

use App\Jobs\SendCallPush;
use App\Models\CallSession;
use App\Models\NotificationDelivery;
use App\Services\Notifications\AutomaticNotificationKeys;
use App\Services\Notifications\NotificationDeliveryRecorder;
use Throwable;

/**
 * Turns call state changes into pushes for the callee. Both hooks only dispatch (after commit, on the `push` queue); the
 * job re-reads the call, so a rolled-back or already-changed call never rings a phone. Nothing happens while FCM is off.
 *
 * The incoming-call push is an essential alert (AutomaticNotificationKeys::ESSENTIAL): the master, type, audience, per-member
 * override and member opt-out switches never stop it, so the policy is not consulted. Its push-only delivery row is still recorded.
 * The cancel push, call creation, the in-app ring, accept and billing never consult the policy either.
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

        SendCallPush::dispatch((int) $call->getKey(), $kind, [], 1, $deliveryId ?: null)->afterCommit();
    }

    /**
     * Records the push-only statistics row. A failure here never stops the ring: the push still goes out without a row.
     *
     * @return int|null the queued delivery row id, null when none could be recorded
     */
    private function incomingDelivery(CallSession $call): ?int
    {
        try {
            return (int) app(NotificationDeliveryRecorder::class)
                ->pushOnly((int) $call->callee_id, NotificationDelivery::SOURCE_AUTOMATIC, AutomaticNotificationKeys::INCOMING_CALL, (int) $call->getKey())->getKey();
        } catch (Throwable $exception) {
            report($exception); // Statistics only: the call still rings.

            return null;
        }
    }
}
