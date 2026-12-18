<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Settles what webhooks missed: asks Razorpay what happened to an unpaid order and credits, captures or closes it.
 * Crediting always goes through CoinPurchaseService::finalizePayment, so it is idempotent with verify and webhooks.
 */
final class RazorpayReconciliationService
{
    /** Payment states in which money may still arrive for the order. */
    private const LIVE_PAYMENT_STATUSES = ['created', 'authorized', 'captured'];

    public function __construct(
        private readonly RazorpayClient $razorpay,
        private readonly CoinPurchaseService $purchases,
        private readonly RefundSettlementService $refunds,
        private readonly DisputeSettlementService $disputes,
    ) {}

    /**
     * @return string `credited`, `duplicate_payment`, `mismatch`, `failed`, `processing`, `expired` or `pending`
     *
     * @throws RazorpayGatewayException
     * @throws PaymentsNotConfigured
     */
    public function reconcilePurchase(CoinPurchase $purchase): string
    {
        try {
            return $this->reconcile($purchase);
        } finally {
            // Bookkeeping only: the base builder leaves updated_at alone (other monitors read it as the last real change).
            CoinPurchase::query()->whereKey($purchase->getKey())->toBase()->update([
                'reconciled_at' => now(),
                'reconcile_attempts' => DB::raw('reconcile_attempts + 1'),
            ]);
        }
    }

    /** Refund requests that no webhook has settled yet. */
    public const OPEN_REFUND_STATUSES = [CoinPurchaseRefund::CREATING, CoinPurchaseRefund::UNKNOWN, CoinPurchaseRefund::REQUESTED];

    /**
     * Settle a refund request whose webhook never arrived by asking Razorpay for it. A processed refund is applied with
     * the same RefundSettlementService call as the `refund.processed` webhook (so it claws back once, and a late webhook
     * is a no-op), a failed one releases its reservation, and a pending one only records Razorpay's status.
     *
     * @return string `processed`-style settlement results (`refunded`, `refunded_with_shortfall`, `duplicate_refund`,
     *                `refund_failed`, ...), `pending`, `not_found`, `already_settled`, `skipped`, `mode_mismatch`
     *                or DEFERRED
     *
     * @throws RazorpayGatewayException
     * @throws PaymentsNotConfigured
     */
    public function reconcileRefund(CoinPurchaseRefund $refund): string
    {
        try {
            return $this->reconcileOneRefund($refund);
        } finally {
            // Rotation only: rows still pending go to the back of the queue (base builder, no model events).
            CoinPurchaseRefund::query()->whereKey($refund->getKey())->toBase()->update(['updated_at' => now()]);
        }
    }

    /**
     * Reconcile every open refund of one purchase (admin "Reconcile now"). A gateway problem on one refund never stops the next.
     *
     * @return array<string, int> Results by count.
     */
    public function reconcileOpenRefunds(CoinPurchase $purchase): array
    {
        $counts = [];
        $open = CoinPurchaseRefund::query()->where('coin_purchase_id', $purchase->getKey())->whereIn('status', self::OPEN_REFUND_STATUSES)->orderBy('id')->get();
        foreach ($open as $refund) {
            try {
                $result = $this->reconcileRefund($refund);
            } catch (Throwable $exception) {
                Log::warning('Razorpay refund reconciliation failed.', ['purchase_id' => $purchase->getKey(), 'refund_id' => $refund->getKey(), 'exception' => $exception::class]);
                $result = 'error';
            }
            $counts[$result] = ($counts[$result] ?? 0) + 1;
        }

        return $counts;
    }

    /** Disputes fetched per page, and the most pages one sweep reads (bounded work per run). */
    private const DISPUTE_PAGE_SIZE = 100;

    private const DISPUTE_MAX_PAGES = 20;

    /** Hours a refund request may stay unconfirmed (no Razorpay refund found) before reconciliation fails it and releases its hold. */
    public static function unconfirmedRefundHours(): int
    {
        return max(1, (int) config('services.razorpay.refund_unconfirmed_fail_hours', 24));
    }

    /** How far back the daily provider sweep looks (payment age for refunds, creation age for disputes), in days. */
    public static function sweepDays(): int
    {
        return max(1, (int) config('services.razorpay.refund_sweep_days', 180));
    }

    /**
     * Provider sweep for one credited purchase: ask Razorpay for ALL refunds of its payment (so a refund issued in the
     * Razorpay Dashboard, which has no local row, is found even when its webhook was lost) and apply every processed
     * one that was not applied yet through the same RefundSettlementService call as the webhook, so it claws back once.
     * A failed or pending refund moves no coins; it is only linked to a local row that names it (`notes.local_refund_id`
     * or its provider refund id). A gateway problem never throws: it is counted as `error`. Reads the first 100 refunds.
     *
     * @return array<string, int> Results by count (refunds that were already applied are not counted).
     */
    public function sweepRefunds(CoinPurchase $purchase): array
    {
        $counts = [];
        try {
            $paymentId = $purchase->provider_payment_id;
            if ($purchase->provider !== 'razorpay' || $paymentId === null || ! $purchase->isCredited()) {
                return [];
            }
            if ($this->purchases->modeMismatch($purchase)) {
                return [RefundSettlementService::MODE_MISMATCH => 1];
            }

            foreach ($this->razorpay->fetchPaymentRefunds($paymentId) as $remote) {
                $result = $this->sweepOneRefund($purchase, $paymentId, $remote);
                if ($result !== null) {
                    $counts[$result] = ($counts[$result] ?? 0) + 1;
                }
            }
        } catch (Throwable $exception) {
            Log::warning('Razorpay refund sweep failed.', ['purchase_id' => $purchase->getKey(), 'exception' => $exception::class]);
            $counts['error'] = ($counts['error'] ?? 0) + 1;
        } finally {
            // Rotation only (the sweep walks the least recently swept purchase first); base builder: no model events, no updated_at.
            CoinPurchase::query()->whereKey($purchase->getKey())->toBase()->update(['reconciled_at' => now()]);
        }

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $remote
     * @return string|null The settlement result, or null when there was nothing to do for this refund.
     */
    private function sweepOneRefund(CoinPurchase $purchase, string $paymentId, array $remote): ?string
    {
        $remoteId = $remote['id'] ?? null;
        $remotePayment = $remote['payment_id'] ?? null;
        $amount = $remote['amount'] ?? null;
        if (! is_string($remoteId) || $remoteId === '' || strlen($remoteId) > 64 || ! is_int($amount) || $amount < 1
            || (is_string($remotePayment) && $remotePayment !== $paymentId)) {
            return null;
        }
        $notes = is_array($remote['notes'] ?? null) ? $remote['notes'] : [];
        $noteId = $notes['local_refund_id'] ?? null;
        $localId = (is_string($noteId) || is_int($noteId)) && ctype_digit((string) $noteId) && strlen((string) $noteId) <= 18 ? (int) $noteId : null;

        if (($remote['status'] ?? null) === 'processed') {
            $applied = $purchase->fresh()?->applied_refund_ids ?? [];

            return in_array($remoteId, $applied, true) ? null : $this->refunds->applyProcessedRefund($purchase, $remoteId, $amount, $localId);
        }

        $local = CoinPurchaseRefund::query()
            ->where('coin_purchase_id', $purchase->getKey())
            ->whereIn('status', self::OPEN_REFUND_STATUSES)
            ->where(fn ($match) => $match->where('provider_refund_id', $remoteId)->when($localId !== null, fn ($query) => $query->orWhere('id', $localId)))
            ->first();
        if ($local === null) {
            return null;
        }

        return ($remote['status'] ?? null) === 'failed'
            ? $this->refunds->applyFailedRefund($local, $remoteId, $paymentId)
            : $this->recordPendingRefund($local, $remoteId, is_string($remote['status'] ?? null) ? (string) $remote['status'] : null);
    }

    /**
     * Provider sweep of chargebacks (GET /disputes over the sweep window, paginated and bounded): every dispute whose
     * payment is one of our purchases is applied through DisputeSettlementService, the webhook's own handler. Only a
     * changed state has an effect, so running the sweep again (or after the webhook) does nothing.
     *
     * @return array<string, int> Results by count.
     *
     * @throws RazorpayGatewayException
     * @throws PaymentsNotConfigured
     */
    public function sweepDisputes(?CarbonInterface $deadline = null): array
    {
        $counts = [];
        $to = now()->getTimestamp();
        $from = now()->subDays(self::sweepDays())->getTimestamp();

        for ($page = 0; $page < self::DISPUTE_MAX_PAGES; $page++) {
            if ($deadline !== null && now()->gte($deadline)) {
                $counts['budget_reached'] = 1;
                break;
            }
            $items = $this->razorpay->fetchDisputes($from, $to, self::DISPUTE_PAGE_SIZE, $page * self::DISPUTE_PAGE_SIZE);
            foreach ($items as $dispute) {
                $id = $dispute['id'] ?? null;
                $paymentId = $dispute['payment_id'] ?? null;
                $status = $dispute['status'] ?? null;
                if (! is_string($id) || $id === '' || strlen($id) > 64 || ! is_string($paymentId) || $paymentId === '' || ! is_string($status) || ! DisputeSettlementService::knownStatus($status)) {
                    $counts['skipped'] = ($counts['skipped'] ?? 0) + 1;

                    continue;
                }
                try {
                    $result = $this->disputes->apply($id, $paymentId, $status, onlyIfChanged: true);
                } catch (Throwable $exception) {
                    Log::warning('Razorpay dispute sweep failed for a dispute.', ['exception' => $exception::class]);
                    $result = 'error';
                }
                $counts[$result] = ($counts[$result] ?? 0) + 1;
            }
            if (count($items) < self::DISPUTE_PAGE_SIZE) {
                break;
            }
        }

        return $counts;
    }

    private function reconcileOneRefund(CoinPurchaseRefund $refund): string
    {
        $purchase = CoinPurchase::query()->find($refund->coin_purchase_id);
        if ($purchase === null || $purchase->provider !== 'razorpay' || $purchase->provider_payment_id === null) {
            return 'skipped';
        }
        if ($this->purchases->modeMismatch($purchase)) {
            return RefundSettlementService::MODE_MISMATCH;
        }
        $fresh = $refund->fresh();
        if ($fresh === null || ! in_array($fresh->status, self::OPEN_REFUND_STATUSES, true)) {
            return 'already_settled';
        }
        $refund = $fresh;

        $listedAll = false;
        $remote = $refund->provider_refund_id !== null
            ? $this->razorpay->fetchRefund($purchase->provider_payment_id, $refund->provider_refund_id)
            : $this->findRemoteRefund($purchase->provider_payment_id, $refund, $listedAll);
        if ($remote === null) {
            // Only a request that never got a Razorpay id, and that Razorpay's complete refund list does not contain,
            // can be proven not to exist; and only after the grace period (a slow gateway call may still land).
            if ($listedAll && $refund->provider_refund_id === null && in_array($refund->status, [CoinPurchaseRefund::CREATING, CoinPurchaseRefund::UNKNOWN], true)
                && $refund->created_at !== null && $refund->created_at->lessThanOrEqualTo(now()->subHours(self::unconfirmedRefundHours()))) {
                return $this->refunds->failUnconfirmedRefund($refund, now()->subHours(self::unconfirmedRefundHours()));
            }

            return 'not_found';
        }

        $remoteId = $remote['id'] ?? null;
        $remotePayment = $remote['payment_id'] ?? null;
        $amount = $remote['amount'] ?? null;
        if (! is_string($remoteId) || $remoteId === '' || strlen($remoteId) > 64 || ! is_int($amount) || $amount < 1
            || (is_string($remotePayment) && $remotePayment !== $purchase->provider_payment_id)) {
            return 'skipped';
        }

        return match ($remote['status'] ?? null) {
            'processed' => $this->refunds->applyProcessedRefund($purchase, $remoteId, $amount, $refund->getKey()),
            'failed' => $this->refunds->applyFailedRefund($refund, $remoteId, $purchase->provider_payment_id),
            default => $this->recordPendingRefund($refund, $remoteId, is_string($remote['status'] ?? null) ? (string) $remote['status'] : null),
        };
    }

    /**
     * A refund created while the gateway answer got lost has no provider id: find it in the payment's refund list by the
     * `notes.local_refund_id` we sent. No match is not proof by itself ($listedAll says whether the list was complete); the
     * caller decides, and only fails a request that is also older than the grace period.
     *
     * @return array<string, mixed>|null
     */
    private function findRemoteRefund(string $paymentId, CoinPurchaseRefund $refund, bool &$listedAll = false): ?array
    {
        $items = $this->razorpay->fetchPaymentRefunds($paymentId);
        // The client reads one page of 100: a full page may hide the refund, so absence is only proven below that.
        $listedAll = count($items) < 100;
        foreach ($items as $candidate) {
            $notes = is_array($candidate['notes'] ?? null) ? $candidate['notes'] : [];
            if ((string) ($notes['local_refund_id'] ?? '') === (string) $refund->getKey()) {
                return $candidate;
            }
        }

        return null;
    }

    /** Link Razorpay's refund id and remember its status; a row that settled meanwhile is left alone. */
    private function recordPendingRefund(CoinPurchaseRefund $refund, string $remoteId, ?string $status): string
    {
        DB::transaction(function () use ($refund, $remoteId, $status): void {
            $locked = CoinPurchaseRefund::query()->lockForUpdate()->findOrFail($refund->getKey());
            if (! in_array($locked->status, self::OPEN_REFUND_STATUSES, true)) {
                return;
            }
            $locked->forceFill([
                'provider_refund_id' => $locked->provider_refund_id ?? $remoteId,
                'provider_status' => $status === null ? $locked->provider_status : mb_substr($status, 0, 24),
            ])->save();
        });

        return 'pending';
    }

    private function reconcile(CoinPurchase $purchase): string
    {
        if ($purchase->provider_order_id === null) {
            return 'pending';
        }

        $payments = $this->razorpay->fetchOrderPayments($purchase->provider_order_id);
        $ours = array_values(array_filter($payments, fn (array $payment): bool => is_string($payment['id'] ?? null) && $this->purchases->paymentMatchesPurchase($purchase, $payment)));

        foreach ($ours as $payment) {
            if (($payment['status'] ?? null) === 'captured') {
                return $this->purchases->finalizePayment($purchase, $payment['id'], $payment)['outcome'];
            }
        }
        foreach ($ours as $payment) {
            if (($payment['status'] ?? null) === 'authorized') {
                return $this->purchases->finalizePayment($purchase, $payment['id'], null)['outcome'];
            }
        }

        $stillLive = array_filter($payments, fn (array $payment): bool => in_array($payment['status'] ?? null, self::LIVE_PAYMENT_STATUSES, true));
        $expiryMinutes = max(1, (int) config('services.razorpay.order_expiry_minutes', 1440));
        if ($stillLive === [] && $purchase->created_at !== null && $purchase->created_at->lte(now()->subMinutes($expiryMinutes))) {
            return $this->expire($purchase) ? 'expired' : 'pending';
        }

        return 'pending';
    }

    /** Close an unpaid order, only while it is still uncredited and still open (re-checked under the row lock). */
    private function expire(CoinPurchase $purchase): bool
    {
        return DB::transaction(function () use ($purchase): bool {
            $locked = CoinPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey());
            if ($locked->isCredited() || ! in_array($locked->status, [CoinPurchase::CREATED, CoinPurchase::PROCESSING, CoinPurchase::FAILED], true)) {
                return false;
            }

            $locked->forceFill(['status' => CoinPurchase::EXPIRED])->save();
            $this->purchases->broadcastMemberUpdate((int) $locked->user_id, ['wallet']);

            return true;
        });
    }
}
