<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Jobs\ProcessRazorpayWebhookEvent;
use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Models\PaymentWebhookEvent;
use Illuminate\Bus\UniqueLock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Stores verified Razorpay webhook events (`record`) and applies them from a queued job (`apply`). Each event id is
 * applied once; credits and clawbacks are additionally idempotent on their own ledger keys, so redeliveries, replays
 * and verify/webhook/reconciliation races are safe. Handlers read the STORED minimal payload, never the raw request.
 */
final class RazorpayWebhookProcessor
{
    private const PROVIDER = 'razorpay';

    /**
     * Result of an event that cannot be applied yet (a refund that arrived before its payment was credited).
     * The event stays unprocessed and the job releases itself to try again later.
     */
    public const DEFERRED = RefundSettlementService::DEFERRED;

    /**
     * Result of an event for a purchase made under the other Razorpay mode. Like DEFERRED it leaves the event
     * unprocessed so an admin can replay it after fixing the configuration, but nothing retries it automatically.
     */
    public const MODE_MISMATCH = RefundSettlementService::MODE_MISMATCH;

    private const ENTITY_FIELDS = [
        'payment' => ['id', 'order_id', 'amount', 'currency', 'status', 'captured', 'created_at', 'error_code', 'error_description', 'error_reason', 'error_source', 'error_step'],
        'refund' => ['id', 'payment_id', 'amount', 'currency', 'status', 'created_at'],
        'dispute' => ['id', 'payment_id', 'amount', 'currency', 'status', 'phase', 'reason_code', 'created_at'],
        'order' => ['id', 'amount', 'amount_paid', 'currency', 'status', 'receipt'],
    ];

    public function __construct(
        private readonly CoinPurchaseService $purchases,
        private readonly RefundSettlementService $settlement,
        private readonly DisputeSettlementService $disputes,
    ) {}

    /**
     * Persist the event (once per event id) with its minimal payload and lookup columns. Nothing is applied here.
     *
     * An event whose signed body (`$bodySha256`) was already stored under another event id is the same delivery with a
     * fresh id header: the stored event is returned instead of a second row.
     *
     * @param  array<string, mixed>  $payload
     */
    public function record(string $eventId, array $payload, ?string $bodySha256 = null): PaymentWebhookEvent
    {
        if ($bodySha256 !== null) {
            $same = $this->byBody($bodySha256);
            if ($same !== null) {
                return $same;
            }
        }
        $type = mb_substr((string) ($payload['event'] ?? ''), 0, 80);
        $minimal = $this->minimalPayload($type, $payload);
        $attributes = ['provider' => self::PROVIDER, 'event_id' => $eventId];

        $payment = $this->entity($minimal, 'payment');
        $refund = $this->entity($minimal, 'refund');
        $dispute = $this->entity($minimal, 'dispute');
        $order = $this->entity($minimal, 'order');
        $orderId = $this->idOrNull($payment['order_id'] ?? ($order['id'] ?? null));
        $paymentId = $this->idOrNull($payment['id'] ?? ($refund['payment_id'] ?? ($dispute['payment_id'] ?? null)));

        $purchase = $orderId !== null ? CoinPurchase::query()->where('provider_order_id', $orderId)->first() : null;
        if ($purchase === null && $paymentId !== null) {
            $purchase = CoinPurchase::query()->where('provider_payment_id', $paymentId)->first();
        }

        try {
            return PaymentWebhookEvent::query()->firstOrCreate($attributes, [
                'event_type' => $type,
                'body_sha256' => $bodySha256,
                'payload' => $minimal,
                'coin_purchase_id' => $purchase?->getKey(),
                'order_id' => $orderId,
                'payment_id' => $paymentId,
                'refund_id' => $this->idOrNull($refund['id'] ?? null),
            ]);
        } catch (QueryException $exception) {
            // Lost a race on the event id or on the unique body hash: return the row that won.
            return PaymentWebhookEvent::query()->where($attributes)->first()
                ?? ($bodySha256 !== null ? $this->byBody($bodySha256) : null)
                ?? throw $exception;
        }
    }

    private function byBody(string $bodySha256): ?PaymentWebhookEvent
    {
        return PaymentWebhookEvent::query()->where('provider', self::PROVIDER)->where('body_sha256', $bodySha256)->orderBy('id')->first();
    }

    /**
     * Record and apply in one synchronous step (no queue): for scripts and tests. The webhook controller uses
     * record() + the queued job instead.
     *
     * @param  array<string, mixed>  $payload
     * @return string The result (`duplicate` when the event id was already handled, DEFERRED when it must be retried).
     */
    public function process(string $eventId, array $payload): string
    {
        $event = $this->record($eventId, $payload);

        return $event->processed_at !== null ? 'duplicate' : ($this->apply($event->getKey()) ?? 'duplicate');
    }

    /** Queue the stored event for processing. */
    public function dispatch(PaymentWebhookEvent $event): void
    {
        ProcessRazorpayWebhookEvent::dispatch($event->getKey());
    }

    /**
     * Admin replay of an event that failed or got stuck. An event that already applied successfully is never applied
     * again (the replay is then a harmless no-op), so a replay can never credit or claw back twice.
     */
    public function replay(PaymentWebhookEvent $event): void
    {
        DB::transaction(function () use ($event): void {
            $locked = PaymentWebhookEvent::query()->lockForUpdate()->findOrFail($event->getKey());
            // processed_at is left alone: an event that never applied is still null, a processed one stays processed.
            $locked->forceFill(['failed_at' => null, 'attempts' => 0, 'last_error' => null])->save();
        });

        // The job is unique per event and its lock outlives the retry backoff: release it so this replay is queued
        // instead of silently dropped. A stale job may still run alongside it: that is harmless because apply() and
        // every handler are idempotent (purchase row lock, ledger keys, applied refund ids, processed_at), not exclusive.
        $this->redispatch($event);
    }

    /**
     * Queue the event even if its unique job lock is still held: the lock outlives the retry backoff (8 h), so a lock left
     * behind by a lost job would otherwise swallow every re-queue. Only call it for an event no live job can still own
     * (replay, or idle for longer than the longest backoff plus the job timeout); a stale job running alongside is
     * harmless because apply() and every handler are idempotent.
     */
    public function redispatch(PaymentWebhookEvent $event): void
    {
        (new UniqueLock(Cache::driver()))->release(new ProcessRazorpayWebhookEvent($event->getKey()));
        // Mark the event as recently handled so the 5-minute re-queue does not dispatch it again on every run while
        // the worker is down (the idle > 2 h rule keys on updated_at). Base builder: no model events, attempts unchanged.
        PaymentWebhookEvent::query()->whereKey($event->getKey())->toBase()->update(['updated_at' => now()]);
        $this->dispatch($event);
    }

    /**
     * Apply a stored event. Returns the result, or null when the event is gone or was already processed.
     * A DEFERRED result is saved but leaves the event unprocessed. Exceptions are recorded on the event and rethrown so
     * the queue retries.
     */
    public function apply(int $eventId): ?string
    {
        $claimed = DB::transaction(function () use ($eventId): ?PaymentWebhookEvent {
            $locked = PaymentWebhookEvent::query()->lockForUpdate()->find($eventId);
            if ($locked === null || $locked->processed_at !== null) {
                return null;
            }
            $locked->forceFill(['attempts' => (int) $locked->attempts + 1])->save();

            return $locked;
        });
        if ($claimed === null) {
            return null;
        }

        $payload = is_array($claimed->payload) ? $claimed->payload : [];
        $type = (string) $claimed->event_type;

        try {
            $result = match ($type) {
                'payment.authorized' => $this->paymentAuthorized($payload),
                'payment.captured', 'order.paid' => $this->paymentCaptured($payload),
                'payment.failed' => $this->paymentFailed($payload),
                'refund.created' => $this->refundCreated($payload),
                'refund.processed' => $this->refundProcessed($payload),
                'refund.failed' => $this->refundFailed($payload),
                'payment.dispute.created', 'payment.dispute.under_review', 'payment.dispute.action_required',
                'payment.dispute.won', 'payment.dispute.lost', 'payment.dispute.closed' => $this->disputeEvent($type, $payload),
                default => 'ignored',
            };
        } catch (Throwable $exception) {
            PaymentWebhookEvent::query()->whereKey($eventId)->update([
                'last_error' => Str::limit($exception::class.': '.$exception->getMessage(), 200, ''),
            ]);

            throw $exception;
        }

        DB::transaction(function () use ($eventId, $result): void {
            $locked = PaymentWebhookEvent::query()->lockForUpdate()->findOrFail($eventId);
            if ($locked->processed_at !== null) {
                return;
            }
            // Deferred and mode-mismatch events stay unprocessed (replayable); only DEFERRED is retried automatically.
            $attributes = in_array($result, [self::DEFERRED, self::MODE_MISMATCH], true)
                ? ['result' => $result]
                : ['processed_at' => now(), 'result' => $result, 'last_error' => null, 'failed_at' => null];
            $locked->forceFill($attributes)->save();
        });

        return $result;
    }

    /** @param array<string, mixed> $payload */
    private function paymentAuthorized(array $payload): string
    {
        $payment = $this->entity($payload, 'payment');
        $paymentId = $payment['id'] ?? null;
        $orderId = $payment['order_id'] ?? null;
        if (! is_string($paymentId) || ! is_string($orderId)) {
            return 'ignored_missing_payment';
        }

        $purchase = CoinPurchase::query()->where('provider_order_id', $orderId)->first();
        if (! $purchase) {
            return 'unknown_order';
        }
        if ($this->purchases->modeMismatch($purchase)) {
            return self::MODE_MISMATCH;
        }

        // The fetch runs outside the event claim; the capture and its credit run together under the purchase row lock,
        // so a credited purchase is never captured again.
        return $this->purchases->finalizePayment($purchase, $paymentId, null)['outcome'];
    }

    /** @param array<string, mixed> $payload */
    private function paymentCaptured(array $payload): string
    {
        $payment = $this->entity($payload, 'payment');
        $paymentId = $payment['id'] ?? null;
        $orderId = $payment['order_id'] ?? null;
        if (! is_string($paymentId) || ! is_string($orderId)) {
            return 'ignored_missing_payment';
        }

        $purchase = CoinPurchase::query()->where('provider_order_id', $orderId)->first();
        if (! $purchase) {
            return 'unknown_order';
        }
        if ($this->purchases->modeMismatch($purchase)) {
            return self::MODE_MISMATCH;
        }

        // The signed entity is trusted, so no extra fetch; the event type says the payment was captured when it was sent.
        $payment['status'] = 'captured';

        // `credited`, `duplicate_payment` (purchase already credited by another payment) or `mismatch`.
        return $this->purchases->finalizePayment($purchase, $paymentId, $payment)['outcome'];
    }

    /** @param array<string, mixed> $payload */
    private function paymentFailed(array $payload): string
    {
        $payment = $this->entity($payload, 'payment');
        $orderId = $payment['order_id'] ?? null;
        $purchase = is_string($orderId) ? CoinPurchase::query()->where('provider_order_id', $orderId)->first() : null;
        if (! $purchase) {
            return 'unknown_order';
        }
        if ($this->purchases->modeMismatch($purchase)) {
            return self::MODE_MISMATCH;
        }
        if ($purchase->isCredited()) {
            return 'ignored_already_paid';
        }

        $this->purchases->recordFailure(
            $purchase,
            isset($payment['error_code']) ? (string) $payment['error_code'] : 'payment_failed',
            isset($payment['error_description']) ? (string) $payment['error_description'] : 'The payment failed.',
        );

        return 'failure_recorded';
    }

    /**
     * Link our local refund row to Razorpay's refund id as soon as Razorpay confirms the refund exists. No coin
     * movement (that is `refund.processed`), and a row that already moved on is never regressed.
     *
     * @param  array<string, mixed>  $payload
     */
    private function refundCreated(array $payload): string
    {
        $refund = $this->entity($payload, 'refund');
        $payment = $this->entity($payload, 'payment');
        $refundId = $refund['id'] ?? null;
        $paymentId = $refund['payment_id'] ?? ($payment['id'] ?? null);
        if (! is_string($refundId) || $refundId === '' || ! is_string($paymentId)) {
            return 'ignored_invalid_refund';
        }

        $purchase = CoinPurchase::query()->where('provider_payment_id', $paymentId)->first();
        if (! $purchase) {
            return 'unknown_payment';
        }
        if ($this->purchases->modeMismatch($purchase)) {
            return self::MODE_MISMATCH;
        }

        $localRefundId = $this->localRefundId($refund);

        return DB::transaction(function () use ($purchase, $refundId, $localRefundId): string {
            $locked = CoinPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey());
            $local = $this->settlement->resolveLocalRefund($locked, $refundId, $localRefundId);
            if ($local === null) {
                return 'unknown_refund';
            }
            if (! in_array($local->status, [CoinPurchaseRefund::CREATING, CoinPurchaseRefund::UNKNOWN, CoinPurchaseRefund::REQUESTED], true)) {
                return 'ignored_refund_already_final';
            }

            $local->forceFill([
                'provider_refund_id' => $local->provider_refund_id ?? $refundId,
                'provider_status' => 'created',
            ])->save();

            return 'refund_linked';
        });
    }

    /** @param array<string, mixed> $payload */
    private function refundProcessed(array $payload): string
    {
        $refund = $this->entity($payload, 'refund');
        $payment = $this->entity($payload, 'payment');
        $refundId = $refund['id'] ?? null;
        $refundAmount = $refund['amount'] ?? null;
        $paymentId = $refund['payment_id'] ?? ($payment['id'] ?? null);
        if (! is_string($refundId) || $refundId === '' || ! is_int($refundAmount) || $refundAmount < 1 || ! is_string($paymentId)) {
            return 'ignored_invalid_refund';
        }

        // A refund only ever applies to the payment that credited the purchase.
        $purchase = CoinPurchase::query()->where('provider_payment_id', $paymentId)->first();
        if (! $purchase) {
            $orderId = $payment['order_id'] ?? null;
            $byOrder = is_string($orderId) ? CoinPurchase::query()->where('provider_order_id', $orderId)->first() : null;
            if (! $byOrder) {
                return 'unknown_payment';
            }
            if ($this->purchases->modeMismatch($byOrder)) {
                return self::MODE_MISMATCH;
            }
            if (! $byOrder->isCredited()) {
                // The refund outran the payment.captured event: retry later instead of dropping it for good.
                return self::DEFERRED;
            }

            // A different payment (failed, late-authorized or duplicate) was refunded; the credited one is untouched.
            Log::warning('Razorpay refund referenced a payment other than the one that credited the purchase.', ['purchase_id' => $byOrder->getKey()]);

            return 'refund_of_other_payment';
        }
        if ($this->purchases->modeMismatch($purchase)) {
            return self::MODE_MISMATCH;
        }

        return $this->settlement->applyProcessedRefund($purchase, $refundId, $refundAmount, $this->localRefundId($refund));
    }

    /**
     * A refund Razorpay could not complete: fail the admin's local refund request and release its reservation.
     * Coins were never clawed back for it, so the purchase and wallet are untouched.
     *
     * @param  array<string, mixed>  $payload
     */
    private function refundFailed(array $payload): string
    {
        $refund = $this->entity($payload, 'refund');
        $refundId = $refund['id'] ?? null;
        if (! is_string($refundId) || $refundId === '') {
            return 'ignored_invalid_refund';
        }

        $localRefundId = $this->localRefundId($refund);
        $candidate = CoinPurchaseRefund::query()->where('provider_refund_id', $refundId)->first()
            ?? ($localRefundId !== null ? CoinPurchaseRefund::query()->find($localRefundId) : null);
        if (! $candidate) {
            return 'unknown_refund';
        }

        $paymentId = $refund['payment_id'] ?? null;

        return $this->settlement->applyFailedRefund($candidate, $refundId, is_string($paymentId) ? $paymentId : null);
    }

    /**
     * Record a chargeback state against the purchase for admins. Open states pause the buyer's spending and hold the
     * hosts he paid; `won` resumes; `lost` keeps the holds; `closed` changes nothing automatically (admin review).
     *
     * @param  array<string, mixed>  $payload
     */
    private function disputeEvent(string $type, array $payload): string
    {
        $dispute = $this->entity($payload, 'dispute');
        $payment = $this->entity($payload, 'payment');
        $disputeId = $dispute['id'] ?? null;
        $paymentId = $dispute['payment_id'] ?? ($payment['id'] ?? null);
        if (! is_string($disputeId) || $disputeId === '' || ! is_string($paymentId) || $paymentId === '') {
            return 'ignored_invalid_dispute';
        }

        $status = match ($type) {
            'payment.dispute.lost' => 'lost',
            'payment.dispute.won' => 'won',
            'payment.dispute.closed' => 'closed',
            'payment.dispute.under_review' => 'under_review',
            'payment.dispute.action_required' => 'action_required',
            default => 'open',
        };

        return $this->disputes->apply($disputeId, $paymentId, $status);
    }

    /** The local refund id: stored as `local_refund_id`, or still in `notes.local_refund_id` on a raw entity. */
    private function localRefundId(array $refund): ?int
    {
        $value = $refund['local_refund_id'] ?? (is_array($refund['notes'] ?? null) ? ($refund['notes']['local_refund_id'] ?? null) : null);

        return (is_string($value) || is_int($value)) && ctype_digit((string) $value) && strlen((string) $value) <= 18 ? (int) $value : null;
    }

    /**
     * Reads the nested `payload.{name}.entity` shape (a raw webhook body and every stored row since queued processing)
     * and the flat `{name}` shape of older stored rows.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function entity(array $payload, string $name): array
    {
        $entity = data_get($payload, "payload.{$name}.entity") ?? ($payload[$name] ?? null);

        return is_array($entity) ? $entity : [];
    }

    private function idOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? Str::limit($value, 64, '') : null;
    }

    /**
     * Keep only identifiers, amounts and statuses; never notes, card, bank, wallet or contact data. The result has the
     * same nested shape as the webhook body, so a stored row can be replayed through the same handlers.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function minimalPayload(string $type, array $payload): array
    {
        $minimal = ['event' => $type, 'payload' => []];
        foreach (self::ENTITY_FIELDS as $name => $fields) {
            $entity = $this->entity($payload, $name);
            if ($entity !== []) {
                $kept = Arr::only($entity, $fields);
                if ($name === 'refund' && ($localRefundId = $this->localRefundId($entity)) !== null) {
                    $kept['local_refund_id'] = $localRefundId;
                }
                $minimal['payload'][$name] = ['entity' => $kept];
            }
        }

        return $minimal;
    }
}
