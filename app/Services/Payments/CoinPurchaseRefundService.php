<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\AdminUser;
use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Services\Admin\AdminAuditService;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Admin-initiated Razorpay refunds.
 *
 * Double-refund protection, in order of strength:
 *  1. The refund request is written (`creating`) under a row lock on the purchase BEFORE the gateway call, and
 *     every reserved (unsettled) refund reduces what can still be refunded, so concurrent or repeated requests
 *     cannot refund more than the purchase amount.
 *  2. The same idempotency key replays the stored request and never calls Razorpay again.
 *  3. The same key is forwarded as Razorpay's `X-Refund-Idempotency` header.
 *
 * Coins are held (taken out of the buyer's wallet) when the refund is requested so they cannot be spent meanwhile; the
 * `refund.processed` webhook (RazorpayWebhookProcessor) applies the refund to the purchase and settles the clawback exactly
 * once, and `refund.failed` credits the held coins back. The local row id is sent as `notes.local_refund_id`
 * so `refund.processed` / `refund.failed` settle this row (processed, or failed with its reservation released)
 * even for rows still `creating` or `unknown` because the gateway response was lost.
 */
final class CoinPurchaseRefundService
{
    public function __construct(
        private readonly RazorpayClient $razorpay,
        private readonly AdminAuditService $audit,
        private readonly RefundSettlementService $settlement,
        private readonly MemberWalletService $wallets,
    ) {}

    public function isConfigured(): bool
    {
        return $this->razorpay->isConfigured();
    }

    /** @return Collection<int, CoinPurchaseRefund> */
    public function refundsFor(CoinPurchase $purchase): Collection
    {
        return CoinPurchaseRefund::query()->with('admin:id,name')->where('coin_purchase_id', $purchase->getKey())->orderBy('id')->get();
    }

    public function isRefundable(CoinPurchase $purchase): bool
    {
        return $purchase->provider === 'razorpay'
            && in_array($purchase->status, [CoinPurchase::PAID, CoinPurchase::PARTIALLY_REFUNDED], true)
            && $purchase->provider_payment_id !== null;
    }

    /** Amount (minor units) still refundable after settled refunds and reserved, unsettled admin refunds. */
    public function refundableMinor(CoinPurchase $purchase, Collection $refunds): int
    {
        if (! $this->isRefundable($purchase)) {
            return 0;
        }

        $reserved = (int) $refunds->filter(static fn (CoinPurchaseRefund $refund): bool => $refund->isReserved($purchase))->sum('amount_minor');

        return max(0, $purchase->amount_minor - $purchase->refunded_minor - $reserved);
    }

    /**
     * @return array{refund: CoinPurchaseRefund, replayed: bool}
     *
     * @throws PaymentsNotConfigured
     * @throws ValidationException
     * @throws RazorpayGatewayException When Razorpay rejected the refund (nothing was refunded).
     * @throws RazorpayRefundOutcomeUnknown When the gateway outcome could not be determined.
     */
    public function request(Request $request, AdminUser $admin, CoinPurchase $purchase, int $amountMinor, string $reason, string $idempotencyKey): array
    {
        if (! $this->razorpay->isConfigured()) {
            throw new PaymentsNotConfigured;
        }

        [$refund, $locked, $replayed] = $this->reserve($admin, $purchase, $amountMinor, $reason, $idempotencyKey);
        if ($replayed) {
            return ['refund' => $refund, 'replayed' => true];
        }

        $before = ['refunded_minor' => $locked->refunded_minor, 'amount_minor' => $locked->amount_minor];

        try {
            $response = $this->razorpay->createRefund(
                (string) $locked->provider_payment_id,
                $amountMinor,
                // `local_refund_id` lets the refund webhooks resolve this row even when the response below is lost.
                ['purchase_id' => (string) $locked->getKey(), 'admin_id' => (string) $admin->getKey(), 'local_refund_id' => (string) $refund->getKey()],
                'lvz-refund-'.$refund->getKey(),
            );
            $providerId = $response['id'] ?? null;
            if (! is_string($providerId) || $providerId === '' || strlen($providerId) > 64 || (int) ($response['amount'] ?? 0) !== $amountMinor) {
                throw new RazorpayRefundOutcomeUnknown('Razorpay returned an unexpected refund.');
            }
        } catch (RazorpayGatewayException $exception) {
            DB::transaction(function () use ($refund, $locked, $exception): void {
                $purchaseRow = CoinPurchase::query()->lockForUpdate()->findOrFail($locked->getKey());
                $row = CoinPurchaseRefund::query()->lockForUpdate()->findOrFail($refund->getKey());
                $row->forceFill(['status' => CoinPurchaseRefund::FAILED, 'failure_message' => $exception->getMessage()])->save();
                // The gateway refused it: the coins held at request time are spendable again.
                $this->settlement->releaseHold($purchaseRow, $row);
                $refund->setRawAttributes($row->getAttributes(), true);
            });
            $this->audit->record($request, 'payments.refund_failed', 'failed', $admin, CoinPurchase::class, $locked->getKey(), $reason, $before, ['refund_amount_minor' => $amountMinor]);

            throw $exception;
        } catch (RazorpayRefundOutcomeUnknown $exception) {
            $refund->forceFill(['status' => CoinPurchaseRefund::UNKNOWN, 'failure_message' => 'Gateway outcome unknown. Verify in the Razorpay dashboard before retrying.'])->save();
            $this->audit->record($request, 'payments.refund_outcome_unknown', 'failed', $admin, CoinPurchase::class, $locked->getKey(), $reason, $before, ['refund_amount_minor' => $amountMinor]);

            throw $exception;
        }

        $this->recordAccepted($refund, $providerId, is_string($response['status'] ?? null) ? mb_substr($response['status'], 0, 24) : null);
        $this->audit->record($request, 'payments.refund_requested', 'succeeded', $admin, CoinPurchase::class, $locked->getKey(), $reason, $before, [
            'refund_amount_minor' => $amountMinor,
            'provider_refund_id' => $providerId,
            'provider_status' => $refund->provider_status,
        ]);

        return ['refund' => $refund, 'replayed' => false];
    }

    /**
     * Store Razorpay's refund id and mark the request accepted, unless a webhook already settled or failed this
     * row while the gateway response was in flight (a webhook outcome is never overwritten by the slower response).
     */
    private function recordAccepted(CoinPurchaseRefund $refund, string $providerId, ?string $providerStatus): void
    {
        DB::transaction(function () use ($refund, $providerId, $providerStatus): void {
            $locked = CoinPurchaseRefund::query()->lockForUpdate()->findOrFail($refund->getKey());
            $pending = in_array($locked->status, [CoinPurchaseRefund::CREATING, CoinPurchaseRefund::UNKNOWN], true);

            $locked->forceFill([
                'status' => $pending ? CoinPurchaseRefund::REQUESTED : $locked->status,
                'provider_refund_id' => $locked->provider_refund_id ?? $providerId,
                'provider_status' => $pending ? $providerStatus : $locked->provider_status,
                'failure_message' => $pending ? null : $locked->failure_message,
            ])->save();
            $refund->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * Validate and reserve the amount under a row lock, before any gateway call.
     *
     * @return array{0: CoinPurchaseRefund, 1: CoinPurchase, 2: bool}
     */
    private function reserve(AdminUser $admin, CoinPurchase $purchase, int $amountMinor, string $reason, string $idempotencyKey): array
    {
        return DB::transaction(function () use ($admin, $purchase, $amountMinor, $reason, $idempotencyKey): array {
            $locked = CoinPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey());

            $existing = CoinPurchaseRefund::query()->where('coin_purchase_id', $locked->getKey())->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return [$existing, $locked, true];
            }

            if (! $this->isRefundable($locked)) {
                throw ValidationException::withMessages(['amount' => 'Only paid or partially refunded purchases can be refunded.']);
            }

            $refundable = $this->refundableMinor($locked, $this->refundsFor($locked));
            if ($amountMinor < 1 || $amountMinor > $refundable) {
                throw ValidationException::withMessages(['amount' => 'The refund amount must be between 1 paisa and the remaining refundable amount ('.$refundable.' paise).']);
            }

            $refund = CoinPurchaseRefund::query()->create([
                'coin_purchase_id' => $locked->getKey(),
                'admin_user_id' => $admin->getKey(),
                'idempotency_key' => $idempotencyKey,
                'amount_minor' => $amountMinor,
                'reason' => $reason,
                'status' => CoinPurchaseRefund::CREATING,
            ]);
            $this->holdCoins($locked, $refund);

            return [$refund, $locked, false];
        });
    }

    /**
     * Take the coins this refund will claw back out of the buyer's wallet now, so they cannot be spent while Razorpay
     * processes it (capped at the balance; any rest is clawed back or recorded as shortfall when the refund settles).
     * Runs under the purchase lock. Released on refund.failed, or settled into the clawback on refund.processed.
     */
    private function holdCoins(CoinPurchase $locked, CoinPurchaseRefund $refund): void
    {
        if ($locked->user_id === null || $locked->amount_minor < 1) {
            return;
        }
        $owed = intdiv((int) $locked->total_coins * (int) $refund->amount_minor, (int) $locked->amount_minor);
        $left = max(0, (int) $locked->total_coins - (int) $locked->coins_clawed_back - (int) $locked->clawback_shortfall);
        $wallet = $this->wallets->coinWallet($locked->user_id, lock: true);
        $hold = min($owed, $left, (int) $wallet->balance_units);
        if ($hold < 1) {
            return;
        }
        $this->wallets->debit(
            $wallet,
            $hold,
            'coin-purchase:'.$locked->getKey().':refund-hold:'.$refund->getKey(),
            'coin_purchase_refund',
            (string) $locked->getKey(),
            'Coins held for a refund · '.$locked->package_name,
        );
        $refund->forceFill(['coins_held' => $hold])->save();
    }
}
