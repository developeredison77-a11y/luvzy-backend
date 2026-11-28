<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Models\PaymentWebhookEvent;
use App\Services\Wallet\EarningsHoldService;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Applies verified Razorpay webhook events. Each event id is processed once; credits and clawbacks
 * are additionally idempotent on their own ledger keys, so replays and verify/webhook races are safe.
 */
final class RazorpayWebhookProcessor
{
    private const PROVIDER = 'razorpay';

    /**
     * Result of an event that cannot be applied yet (a refund that arrived before its payment was credited).
     * The event stays unprocessed and the controller answers non-2xx so Razorpay delivers it again later.
     */
    public const DEFERRED = 'deferred_not_credited';

    private const ENTITY_FIELDS = [
        'payment' => ['id', 'order_id', 'amount', 'currency', 'status', 'captured', 'error_code', 'error_description', 'error_reason', 'error_source', 'error_step'],
        'refund' => ['id', 'payment_id', 'amount', 'currency', 'status'],
        'dispute' => ['id', 'payment_id', 'amount', 'currency', 'status', 'phase', 'reason_code'],
        'order' => ['id', 'amount', 'amount_paid', 'currency', 'status', 'receipt'],
    ];

    public function __construct(
        private readonly CoinPurchaseService $purchases,
        private readonly MemberWalletService $wallets,
        private readonly EarningsHoldService $holds,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return string The processing result (`duplicate` when the event id was already handled, DEFERRED when it must be retried).
     */
    public function process(string $eventId, array $payload): string
    {
        $type = mb_substr((string) ($payload['event'] ?? ''), 0, 80);
        $event = $this->recordEvent($eventId, $type, $payload);

        return DB::transaction(function () use ($event, $type, $payload): string {
            $locked = PaymentWebhookEvent::query()->lockForUpdate()->findOrFail($event->getKey());
            if ($locked->processed_at !== null) {
                return 'duplicate';
            }

            $result = match ($type) {
                'payment.captured' => $this->paymentCaptured($payload),
                'order.paid' => $this->paymentCaptured($payload),
                'payment.failed' => $this->paymentFailed($payload),
                'refund.processed' => $this->refundProcessed($payload),
                'refund.failed' => $this->refundFailed($payload),
                'payment.dispute.created', 'payment.dispute.lost', 'payment.dispute.won' => $this->disputeEvent($type, $payload),
                default => 'ignored',
            };

            if ($result === self::DEFERRED) {
                $locked->forceFill(['result' => $result])->save();

                return $result;
            }

            $locked->forceFill(['processed_at' => now(), 'result' => $result])->save();

            return $result;
        });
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
        if (! $this->purchases->paymentMatchesPurchase($purchase, $payment)) {
            Log::warning('Razorpay webhook payment did not match the purchase.', ['purchase_id' => $purchase->getKey()]);

            return 'mismatch';
        }

        // `credited`, `duplicate_payment` (purchase already credited by another payment) or `mismatch` (payment id taken).
        return $this->purchases->settleWithOutcome($purchase, $paymentId)['outcome'];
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
            if (! $byOrder->isCredited()) {
                // The refund outran the payment.captured event: retry later instead of dropping it for good.
                return self::DEFERRED;
            }

            // A different payment (failed, late-authorized or duplicate) was refunded; the credited one is untouched.
            Log::warning('Razorpay refund referenced a payment other than the one that credited the purchase.', ['purchase_id' => $byOrder->getKey()]);

            return 'refund_of_other_payment';
        }

        $localRefundId = $this->localRefundId($refund);

        $result = DB::transaction(function () use ($purchase, $refundId, $refundAmount, $localRefundId): string {
            $locked = CoinPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey());
            if (! $locked->isCredited()) {
                return self::DEFERRED;
            }

            // Settle the admin's refund request so its reserved amount is not counted on top of this refund.
            $local = $this->resolveLocalRefund($locked, $refundId, $localRefundId);
            $local?->forceFill([
                'status' => CoinPurchaseRefund::PROCESSED,
                'provider_refund_id' => $local->provider_refund_id ?? $refundId,
                'provider_status' => 'processed',
                'failure_message' => null,
            ])->save();

            $applied = $locked->applied_refund_ids ?? [];
            if (in_array($refundId, $applied, true)) {
                return 'duplicate_refund';
            }

            $refunded = min($locked->amount_minor, $locked->refunded_minor + $refundAmount);
            // Cumulative floor so a full refund claws back exactly the purchased coins.
            $owedTotal = intdiv($locked->total_coins * $refunded, max(1, $locked->amount_minor));
            $owedNow = max(0, $owedTotal - $locked->coins_clawed_back - $locked->clawback_shortfall);

            $debit = 0;
            if ($owedNow > 0 && $locked->user_id !== null) {
                $wallet = $this->wallets->coinWallet($locked->user_id, lock: true);
                $debit = min($owedNow, (int) $wallet->balance_units);
                if ($debit > 0) {
                    $this->wallets->debit(
                        $wallet,
                        $debit,
                        'coin-purchase:'.$locked->getKey().':refund:'.$refundId,
                        'coin_purchase_refund',
                        (string) $locked->getKey(),
                        'Refund clawback · '.$locked->package_name,
                    );
                }
            }

            $locked->forceFill([
                'refunded_minor' => $refunded,
                'coins_clawed_back' => $locked->coins_clawed_back + $debit,
                'clawback_shortfall' => $locked->clawback_shortfall + ($owedNow - $debit),
                'applied_refund_ids' => [...$applied, $refundId],
                'status' => $refunded >= $locked->amount_minor ? CoinPurchase::REFUNDED : CoinPurchase::PARTIALLY_REFUNDED,
            ])->save();

            return $owedNow > $debit ? 'refunded_with_shortfall' : 'refunded';
        });

        // Coins from this purchase were already spent: hosts paid with them cannot withdraw until reviewed.
        if ($result === 'refunded_with_shortfall') {
            $this->holds->holdHostsPaidBy($purchase->fresh() ?? $purchase, 'A coin purchase that paid you was refunded after the coins were spent.');
        }

        return $result;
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

        return DB::transaction(function () use ($candidate, $refund, $refundId): string {
            $purchase = CoinPurchase::query()->lockForUpdate()->findOrFail($candidate->coin_purchase_id);
            $local = CoinPurchaseRefund::query()->lockForUpdate()->findOrFail($candidate->getKey());

            $paymentId = $refund['payment_id'] ?? null;
            if (is_string($paymentId) && $purchase->provider_payment_id !== $paymentId) {
                return 'refund_of_other_payment';
            }
            if ($local->status === CoinPurchaseRefund::PROCESSED || $local->isApplied($purchase)) {
                return 'ignored_refund_already_applied';
            }

            $local->forceFill([
                'status' => CoinPurchaseRefund::FAILED,
                'provider_refund_id' => $local->provider_refund_id ?? $refundId,
                'provider_status' => 'failed',
                'failure_message' => 'Razorpay reported that the refund failed.',
            ])->save();

            return 'refund_failed';
        });
    }

    /**
     * Record a chargeback state against the purchase for admins. Informational only: no coin or earnings movement.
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

        $purchase = CoinPurchase::query()->where('provider_payment_id', $paymentId)->first()
            ?? CoinPurchase::query()->whereJsonContains('duplicate_payment_ids', $paymentId)->first();
        if (! $purchase) {
            return 'unknown_payment';
        }

        $status = match ($type) {
            'payment.dispute.lost' => 'lost',
            'payment.dispute.won' => 'won',
            default => 'open',
        };

        DB::transaction(function () use ($purchase, $disputeId, $status): void {
            $locked = CoinPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey());
            // Events can arrive out of order: a final outcome is never reopened by a late `created`.
            $final = in_array($locked->dispute_status, ['lost', 'won'], true) && $locked->dispute_id === $disputeId;
            $locked->forceFill([
                'dispute_id' => $disputeId,
                'dispute_status' => $final && $status === 'open' ? $locked->dispute_status : $status,
                'disputed_at' => $locked->disputed_at ?? now(),
            ])->save();
        });
        Log::warning('Razorpay payment dispute recorded.', ['purchase_id' => $purchase->getKey(), 'dispute_status' => $status]);
        // A chargeback: the buyer cannot spend further, and hosts paid with his coins cannot withdraw until reviewed.
        // A dispute matched only as a duplicate charge never credited coins, so nothing was spent from it.
        $creditingPayment = $purchase->provider_payment_id === $paymentId;
        if ($status !== 'won' && $creditingPayment) {
            $this->holds->pauseBuyerSpending($purchase);
            $this->holds->holdHostsPaidBy($purchase, 'A payment that funded your earnings is under a chargeback.');
        } elseif ($status === 'won') {
            $this->holds->resumeBuyerSpendingIfClear($purchase->fresh() ?? $purchase);
        }

        return 'dispute_recorded';
    }

    /**
     * The local refund row: matched by Razorpay's refund id first, then by the id we sent in `notes.local_refund_id`.
     * Must run inside a transaction holding the purchase lock.
     */
    private function resolveLocalRefund(CoinPurchase $purchase, string $refundId, ?int $localRefundId): ?CoinPurchaseRefund
    {
        $local = CoinPurchaseRefund::query()->lockForUpdate()->where('provider_refund_id', $refundId)->first()
            ?? ($localRefundId !== null ? CoinPurchaseRefund::query()->lockForUpdate()->find($localRefundId) : null);

        if ($local !== null && (int) $local->coin_purchase_id !== (int) $purchase->getKey()) {
            Log::warning('Razorpay refund matched a local refund of another purchase.', ['purchase_id' => $purchase->getKey()]);

            return null;
        }

        return $local;
    }

    /** @param array<string, mixed> $refund */
    private function localRefundId(array $refund): ?int
    {
        $value = is_array($refund['notes'] ?? null) ? ($refund['notes']['local_refund_id'] ?? null) : null;

        return (is_string($value) || is_int($value)) && ctype_digit((string) $value) && strlen((string) $value) <= 18 ? (int) $value : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function entity(array $payload, string $name): array
    {
        $entity = data_get($payload, "payload.{$name}.entity");

        return is_array($entity) ? $entity : [];
    }

    /** @param array<string, mixed> $payload */
    private function recordEvent(string $eventId, string $type, array $payload): PaymentWebhookEvent
    {
        $attributes = ['provider' => self::PROVIDER, 'event_id' => $eventId];

        try {
            return PaymentWebhookEvent::query()->firstOrCreate($attributes, [
                'event_type' => $type,
                'payload' => $this->minimalPayload($type, $payload),
            ]);
        } catch (QueryException $exception) {
            return PaymentWebhookEvent::query()->where($attributes)->firstOr(fn () => throw $exception);
        }
    }

    /**
     * Keep only identifiers, amounts and statuses; never notes, card, bank, wallet or contact data.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function minimalPayload(string $type, array $payload): array
    {
        $minimal = ['event' => $type];
        foreach (self::ENTITY_FIELDS as $name => $fields) {
            $entity = $this->entity($payload, $name);
            if ($entity !== []) {
                $minimal[$name] = Arr::only($entity, $fields);
                if ($name === 'refund' && ($localRefundId = $this->localRefundId($entity)) !== null) {
                    $minimal[$name]['local_refund_id'] = $localRefundId;
                }
            }
        }

        return $minimal;
    }
}
