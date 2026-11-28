<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\User;
use App\Services\Notifications\MemberNotificationService;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Razorpay coin purchases. The local row is the source of truth: coins are credited exactly once
 * (ledger key `coin-purchase:{id}`) whether the member's verify call or the webhook gets there first.
 */
final class CoinPurchaseService
{
    public function __construct(
        private readonly RazorpayClient $razorpay,
        private readonly RazorpaySignature $signature,
        private readonly MemberWalletService $wallets,
    ) {}

    /** @return Builder<CoinPackage> */
    public function availablePackagesQuery(): Builder
    {
        $today = now()->toDateString();

        return CoinPackage::query()
            ->where('is_active', true)
            ->where(fn (Builder $window) => $window->whereNull('available_from')->orWhereDate('available_from', '<=', $today))
            ->where(fn (Builder $window) => $window->whereNull('available_until')->orWhereDate('available_until', '>=', $today))
            ->orderBy('display_order')
            ->orderBy('id');
    }

    /**
     * Create (or replay) a purchase and its Razorpay order.
     *
     * @throws PaymentsNotConfigured
     * @throws RazorpayGatewayException
     * @throws ValidationException
     */
    public function createOrder(User $user, int $packageId, string $idempotencyKey): CoinPurchase
    {
        if (! $this->razorpay->isConfigured()) {
            throw new PaymentsNotConfigured;
        }

        $purchase = $this->findOrCreatePurchase($user, $packageId, $idempotencyKey, 'razorpay');

        return $purchase->provider_order_id === null ? $this->attachGatewayOrder($purchase) : $purchase;
    }

    /**
     * Free demo checkout: only ever on a local or test machine. The COIN_PURCHASES_DUMMY_ENABLED flag can switch it
     * off there, but no setting can switch it on anywhere else (free coins would turn into withdrawable earnings).
     */
    public static function demoPurchasesEnabled(): bool
    {
        return app()->environment(['local', 'testing']) && (bool) config('services.coin_purchases.dummy_enabled');
    }

    /** Create a clearly labelled local demo purchase and credit it through the normal wallet ledger. */
    public function createDemoPurchase(User $user, int $packageId, string $idempotencyKey): CoinPurchase
    {
        if (! self::demoPurchasesEnabled()) {
            throw new PaymentsNotConfigured;
        }

        $purchase = $this->findOrCreatePurchase($user, $packageId, $idempotencyKey, 'demo');

        return $this->settle($purchase, 'demo-'.$purchase->getKey());
    }

    /**
     * Verify the Checkout handler result and credit the coins when Razorpay confirms the capture.
     * Returns the purchase; when it is not credited the payment is still pending (or failed).
     *
     * @throws PaymentsNotConfigured
     * @throws ValidationException
     */
    public function verify(CoinPurchase $purchase, string $orderId, string $paymentId, string $signature): CoinPurchase
    {
        if (! $this->razorpay->isConfigured()) {
            throw new PaymentsNotConfigured;
        }
        if (! $this->signature->verifyPayment($orderId, $paymentId, $signature, $this->razorpay->keySecret())) {
            throw ValidationException::withMessages(['razorpay_signature' => __('errors.payments.signature_invalid')]);
        }
        if ($purchase->provider_order_id === null || ! hash_equals($purchase->provider_order_id, $orderId)) {
            throw ValidationException::withMessages(['razorpay_order_id' => __('errors.payments.order_mismatch')]);
        }
        if ($purchase->isCredited()) {
            return $this->noteDuplicatePayment($purchase, $paymentId);
        }

        try {
            $payment = $this->razorpay->fetchPayment($paymentId);
            $this->assertPaymentMatches($purchase, $payment, $paymentId);

            if (($payment['status'] ?? null) === 'authorized') {
                $payment = $this->captureWhileUncredited($purchase, $paymentId);
                if ($payment === null) {
                    // Credited by another payment (or the webhook) while we were checking: never capture a second payment.
                    return $this->noteDuplicatePayment($purchase->fresh() ?? $purchase, $paymentId);
                }
                $this->assertPaymentMatches($purchase, $payment, $paymentId);
            }
        } catch (RazorpayGatewayException) {
            // The webhook can still settle it; the client polls the order.
            return $this->markProcessing($purchase);
        }

        return match ($payment['status'] ?? null) {
            'captured' => $this->settle($purchase, $paymentId),
            'failed' => $this->recordFailure($purchase, (string) ($payment['error_code'] ?? 'payment_failed'), (string) ($payment['error_description'] ?? 'The payment failed.')),
            default => $this->markProcessing($purchase),
        };
    }

    /**
     * Capture an authorized payment only while the purchase is still uncredited, re-checked under the row lock so a
     * concurrent credit (webhook or another payment) can never be followed by a second capture.
     *
     * @return array<string, mixed>|null The captured payment, or null when the purchase is already credited.
     *
     * @throws RazorpayGatewayException
     */
    private function captureWhileUncredited(CoinPurchase $purchase, string $paymentId): ?array
    {
        return DB::transaction(function () use ($purchase, $paymentId): ?array {
            $locked = CoinPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey());
            if ($locked->isCredited()) {
                return null;
            }

            return $this->razorpay->capturePayment($paymentId, $locked->amount_minor, $locked->currency);
        });
    }

    /** The purchase is already credited: remember a different incoming payment id for admins, never credit again. */
    private function noteDuplicatePayment(CoinPurchase $purchase, string $paymentId): CoinPurchase
    {
        if ($purchase->provider_payment_id === $paymentId) {
            return $purchase;
        }

        return DB::transaction(function () use ($purchase, $paymentId): CoinPurchase {
            $locked = CoinPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey());
            if ($locked->isCredited() && $locked->provider_payment_id !== null && $locked->provider_payment_id !== $paymentId) {
                $this->appendDuplicatePayment($locked, $paymentId);
            }

            return $locked;
        });
    }

    /** Must run inside a transaction holding the purchase lock. */
    private function appendDuplicatePayment(CoinPurchase $locked, string $paymentId): void
    {
        $paymentId = Str::limit($paymentId, 64, '');
        $known = $locked->duplicate_payment_ids ?? [];
        if (in_array($paymentId, $known, true) || count($known) >= 20) {
            return;
        }

        $locked->forceFill(['duplicate_payment_ids' => [...$known, $paymentId]])->save();
        Log::warning('A second payment arrived for an already credited coin purchase.', ['purchase_id' => $locked->getKey()]);
    }

    private function paymentIdTaken(CoinPurchase $purchase, string $paymentId): bool
    {
        return CoinPurchase::query()->where('provider_payment_id', $paymentId)->whereKeyNot($purchase->getKey())->exists();
    }

    /** Credit the purchased coins exactly once and mark the purchase paid, in one transaction. */
    public function settle(CoinPurchase $purchase, string $paymentId): CoinPurchase
    {
        return $this->settleWithOutcome($purchase, $paymentId)['purchase'];
    }

    /**
     * Like settle(), but also reports what happened to this payment id:
     * `credited` (credited now, or already credited by this very payment), `duplicate_payment` (the purchase was
     * credited by a different payment; the extra id is recorded for admins) or `mismatch` (the payment id is
     * already attached to another purchase, nothing changed).
     *
     * @return array{purchase: CoinPurchase, outcome: string}
     */
    public function settleWithOutcome(CoinPurchase $purchase, string $paymentId): array
    {
        $outcome = 'credited';

        try {
            $settled = DB::transaction(function () use ($purchase, $paymentId, &$outcome): CoinPurchase {
                $outcome = 'credited';
                $locked = CoinPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey());
                if ($locked->isCredited()) {
                    if ($locked->provider_payment_id !== null && $locked->provider_payment_id !== $paymentId) {
                        $outcome = 'duplicate_payment';
                        $this->appendDuplicatePayment($locked, $paymentId);
                    }

                    return $locked;
                }
                if ($locked->user_id === null) {
                    throw ValidationException::withMessages(['order' => __('errors.payments.purchaser_missing')]);
                }
                if ($this->paymentIdTaken($locked, $paymentId)) {
                    $outcome = 'mismatch';
                    Log::warning('A payment id is already attached to another coin purchase.', ['purchase_id' => $locked->getKey()]);

                    return $locked;
                }

                $entry = $this->wallets->credit(
                    $this->wallets->coinWallet($locked->user_id, lock: true),
                    $locked->total_coins,
                    'coin-purchase:'.$locked->getKey(),
                    'coin_purchase',
                    (string) $locked->getKey(),
                    'Coin purchase · '.$locked->package_name,
                );

                $locked->forceFill([
                    'status' => CoinPurchase::PAID,
                    'provider_payment_id' => $paymentId,
                    'paid_at' => now(),
                    'wallet_ledger_entry_id' => $entry->getKey(),
                    'failure_code' => null,
                    'failure_reason' => null,
                    'failure_source' => null,
                ])->save();

                // After commit (and after any outer webhook transaction): a notification problem must never undo or
                // delay a credit, and a rolled-back credit must never notify. The dedupe key keeps it once-only.
                DB::afterCommit(fn () => $this->notifyCredited($locked));

                return $locked;
            });
        } catch (QueryException $exception) {
            // Lost a race on the unique provider_payment_id index: the payment belongs to another purchase.
            if (! $this->paymentIdTaken($purchase, $paymentId)) {
                throw $exception;
            }
            Log::warning('A payment id is already attached to another coin purchase.', ['purchase_id' => $purchase->getKey()]);

            return ['purchase' => CoinPurchase::query()->findOrFail($purchase->getKey()), 'outcome' => 'mismatch'];
        }

        return ['purchase' => $settled, 'outcome' => $outcome];
    }

    private function notifyCredited(CoinPurchase $purchase): void
    {
        try {
            app(MemberNotificationService::class)->notifyKey(
                (int) $purchase->user_id,
                'notifications.coins_added.title',
                'notifications.coins_added.message',
                ['coins' => (int) $purchase->total_coins],
                'wallet.coins_added',
                ['purchase_id' => $purchase->getKey(), 'coins' => $purchase->total_coins],
                'coin-purchase:'.$purchase->getKey().':paid',
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** Record a gateway-confirmed failure. Never touches a credited purchase. */
    public function recordFailure(CoinPurchase $purchase, ?string $code, ?string $description): CoinPurchase
    {
        return DB::transaction(function () use ($purchase, $code, $description): CoinPurchase {
            $locked = CoinPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey());
            if ($locked->isCredited()) {
                return $locked;
            }

            $locked->forceFill([
                'status' => CoinPurchase::FAILED,
                'failure_code' => $this->clean($code, 80),
                'failure_reason' => $this->clean($description, 500) ?? 'The payment failed.',
                'failure_source' => 'gateway',
            ])->save();

            return $locked;
        });
    }

    /** Record the client-side failure or dismissal. The order stays retryable unless already credited. */
    public function recordClientFailure(CoinPurchase $purchase, string $reason, ?string $code, ?string $description): CoinPurchase
    {
        return DB::transaction(function () use ($purchase, $reason, $code, $description): CoinPurchase {
            $locked = CoinPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey());
            if ($locked->isCredited()) {
                return $locked;
            }

            $locked->forceFill([
                'failure_code' => $this->clean($code, 80) ?? $reason,
                'failure_reason' => $this->clean($description, 500) ?? ($reason === 'cancelled' ? 'Payment was cancelled.' : 'The payment failed.'),
                'failure_source' => 'member',
            ])->save();

            return $locked;
        });
    }

    /** @param array<string, mixed> $payment */
    public function paymentMatchesPurchase(CoinPurchase $purchase, array $payment): bool
    {
        return isset($payment['order_id'], $payment['amount'], $payment['currency'])
            && is_string($payment['order_id'])
            && $purchase->provider_order_id !== null
            && hash_equals($purchase->provider_order_id, $payment['order_id'])
            && is_int($payment['amount']) && $payment['amount'] === $purchase->amount_minor
            && is_string($payment['currency']) && strtoupper($payment['currency']) === strtoupper($purchase->currency);
    }

    /** @return array<string, mixed> */
    public function orderPayload(CoinPurchase $purchase): array
    {
        return [
            'id' => $purchase->getKey(),
            'status' => $purchase->status,
            'package_name' => $purchase->package_name,
            'coins' => $purchase->total_coins,
            'amount_minor' => $purchase->amount_minor,
            'price' => $this->formatPrice($purchase->amount_minor),
            'currency' => $purchase->currency,
            'created_at' => $purchase->created_at?->toIso8601String(),
            'paid_at' => $purchase->paid_at?->toIso8601String(),
            'failure_reason' => $purchase->failure_reason,
        ];
    }

    /** @return array<string, mixed>|null Null when the order can no longer be paid. */
    public function checkoutPayload(CoinPurchase $purchase, User $user): ?array
    {
        if ($purchase->provider_order_id === null || $purchase->isCredited()) {
            return null;
        }

        $prefill = ['name' => (string) $user->name];
        $phone = trim((string) $user->phone_number);
        if ($phone !== '') {
            $prefill['contact'] = $phone;
        }

        return [
            'key' => $this->razorpay->keyId(),
            'order_id' => $purchase->provider_order_id,
            'amount' => $purchase->amount_minor,
            'currency' => $purchase->currency,
            'name' => $this->razorpay->businessName(),
            'description' => $purchase->package_name.' · '.$purchase->total_coins.' coins',
            'prefill' => $prefill,
            'notes' => ['purchase_id' => (string) $purchase->getKey()],
        ];
    }

    /** @return array<string, mixed> */
    public function packagePayload(CoinPackage $package): array
    {
        return [
            'id' => $package->getKey(),
            'code' => $package->code,
            'name' => $package->name,
            'coins' => $package->coin_amount,
            'bonus_coins' => $package->bonus_coins,
            'total_coins' => $package->coin_amount + $package->bonus_coins,
            'price_minor' => $package->price_minor,
            'price' => $this->formatPrice($package->price_minor),
            'currency' => strtoupper($package->currency_code),
            'label' => $package->promotional_label,
        ];
    }

    public function formatPrice(int $minor): string
    {
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    private function findOrCreatePurchase(User $user, int $packageId, string $idempotencyKey, string $provider): CoinPurchase
    {
        $existing = fn (): ?CoinPurchase => CoinPurchase::query()
            ->where('user_id', $user->getKey())->where('idempotency_key', $idempotencyKey)->first();

        if ($replay = $existing()) {
            return $this->assertReplay($replay, $packageId, $provider);
        }

        try {
            return DB::transaction(function () use ($user, $packageId, $idempotencyKey, $provider): CoinPurchase {
                $package = $this->availablePackagesQuery()->whereKey($packageId)->first();
                if (! $package || $package->price_minor < 1 || ($package->coin_amount + $package->bonus_coins) < 1) {
                    throw ValidationException::withMessages(['package_id' => __('errors.payments.package_unavailable')]);
                }

                return CoinPurchase::query()->create([
                    'user_id' => $user->getKey(),
                    'coin_package_id' => $package->getKey(),
                    'package_name' => $package->name,
                    'package_code' => $package->code,
                    'coin_amount' => $package->coin_amount,
                    'bonus_coins' => $package->bonus_coins,
                    'total_coins' => $package->coin_amount + $package->bonus_coins,
                    'amount_minor' => $package->price_minor,
                    'currency' => strtoupper($package->currency_code),
                    'idempotency_key' => $idempotencyKey,
                    'provider' => $provider,
                    'status' => CoinPurchase::CREATED,
                ]);
            });
        } catch (QueryException $exception) {
            $replay = $existing();
            if (! $replay) {
                throw $exception;
            }

            return $this->assertReplay($replay, $packageId, $provider);
        }
    }

    private function assertReplay(CoinPurchase $purchase, int $packageId, string $provider): CoinPurchase
    {
        if ((int) $purchase->coin_package_id !== $packageId || $purchase->provider !== $provider) {
            throw ValidationException::withMessages(['idempotency_key' => __('errors.payments.idempotency_key_reused')]);
        }

        return $purchase;
    }

    private function attachGatewayOrder(CoinPurchase $purchase): CoinPurchase
    {
        try {
            $order = $this->razorpay->createOrder(
                $purchase->amount_minor,
                $purchase->currency,
                'lvz_cp_'.$purchase->getKey(),
                ['purchase_id' => (string) $purchase->getKey(), 'user_id' => (string) $purchase->user_id],
            );
            $orderId = $order['id'] ?? null;
            if (! is_string($orderId) || $orderId === '' || strlen($orderId) > 64 || (int) ($order['amount'] ?? 0) !== $purchase->amount_minor) {
                throw new RazorpayGatewayException('Razorpay returned an unexpected order.');
            }
        } catch (RazorpayGatewayException $exception) {
            // Under the row lock, and only while nothing was attached or credited: a concurrent replay may have won.
            DB::transaction(function () use ($purchase): void {
                $locked = CoinPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey());
                if ($locked->provider_order_id === null && ! $locked->isCredited()) {
                    $locked->forceFill([
                        'status' => CoinPurchase::FAILED,
                        'failure_code' => 'gateway_error',
                        'failure_reason' => 'The payment gateway could not create the order.',
                        'failure_source' => 'gateway',
                    ])->save();
                }
            });

            throw $exception;
        }

        return DB::transaction(function () use ($purchase, $orderId): CoinPurchase {
            $locked = CoinPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey());
            // A concurrent replay may already have attached an order; keep the first one.
            if ($locked->provider_order_id === null) {
                $locked->forceFill([
                    'provider_order_id' => $orderId,
                    'status' => CoinPurchase::CREATED,
                    'failure_code' => null,
                    'failure_reason' => null,
                    'failure_source' => null,
                ])->save();
            }

            return $locked;
        });
    }

    /** @param array<string, mixed> $payment */
    private function assertPaymentMatches(CoinPurchase $purchase, array $payment, string $paymentId): void
    {
        if (($payment['id'] ?? null) !== $paymentId || ! $this->paymentMatchesPurchase($purchase, $payment)) {
            throw ValidationException::withMessages(['razorpay_payment_id' => __('errors.payments.payment_mismatch')]);
        }
    }

    private function markProcessing(CoinPurchase $purchase): CoinPurchase
    {
        return DB::transaction(function () use ($purchase): CoinPurchase {
            $locked = CoinPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey());
            if (in_array($locked->status, [CoinPurchase::CREATED, CoinPurchase::FAILED], true)) {
                $locked->forceFill(['status' => CoinPurchase::PROCESSING])->save();
            }

            return $locked;
        });
    }

    private function clean(?string $value, int $max): ?string
    {
        $value = trim(strip_tags((string) $value));

        return $value === '' ? null : Str::limit($value, $max, '');
    }
}
