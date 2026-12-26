<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Events\MemberPageUpdated;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\PaymentAlert;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\Notifications\AutomaticNotificationDispatcher;
use App\Services\Notifications\AutomaticNotificationKeys;
use App\Services\Payments\GooglePlay\GooglePlayIdentity;
use App\Services\Referrals\ReferralHooks;
use App\Services\Wallet\MemberWalletService;
use App\Support\ClientPlatform;
use App\Support\CoinPackageImage;
use App\Support\PaymentSecurityLog;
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
        private readonly PaymentAnomalyService $monitor,
        private readonly PaymentRestrictionService $restrictions,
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

    /** Packages this member may see: first-purchase-only (Welcome plan) packages disappear after his first paid purchase. @return Builder<CoinPackage> */
    public function availablePackagesFor(User $user): Builder
    {
        $query = $this->availablePackagesQuery();

        return $this->hasCreditedPurchase($user) ? $query->where('is_first_purchase_only', false) : $query;
    }

    /** Whether money was ever captured for this member (paid, partially refunded or refunded purchases). */
    public function hasCreditedPurchase(User $user, ?int $exceptPurchaseId = null): bool
    {
        return CoinPurchase::query()->where('user_id', $user->getKey())
            ->whereIn('status', CoinPurchase::CREDITED_STATUSES)
            ->when($exceptPurchaseId !== null, fn (Builder $q) => $q->whereKeyNot($exceptPurchaseId))
            ->exists();
    }

    /**
     * The one eligibility rule for a first-purchase-only (Welcome plan) package, run by every order-creation path inside its
     * transaction after the package (shared) and member (exclusive) rows are locked: refused when the member has any captured
     * purchase, or a fresh PROCESSING welcome order (payment in flight). Otherwise the member's other uncredited welcome
     * orders (CREATED, FAILED) are closed so only one can ever be paid. Crediting an already captured payment is never
     * refused (the money is taken); isWelcomeRepeat() keeps an authorized one from being captured.
     *
     * @throws ValidationException
     */
    private function assertFirstPurchaseEligible(User $user): void
    {
        $locked = User::query()->lockForUpdate()->find($user->getKey());
        if ($locked === null || $this->hasCreditedPurchase($locked)) {
            throw ValidationException::withMessages(['package_id' => __('errors.payments.first_purchase_only')]);
        }

        $welcomeOrders = fn (): Builder => CoinPurchase::query()->where('user_id', $locked->getKey())
            ->whereIn('coin_package_id', CoinPackage::query()->where('is_first_purchase_only', true)->select('id'));

        // A payment is in flight on a welcome order: wait for its outcome instead of opening a second one.
        $expiryMinutes = max(1, (int) config('services.razorpay.order_expiry_minutes', 1440));
        if ($welcomeOrders()->where('status', CoinPurchase::PROCESSING)->where('created_at', '>', now()->subMinutes($expiryMinutes))->exists()) {
            throw ValidationException::withMessages(['package_id' => __('errors.payments.first_purchase_pending')]);
        }

        // Every other uncredited welcome order (dismissed checkout, failed attempt) is closed now: the member starts over
        // with this new order. Same semantics as an admin package change: an authorized payment on a closed order is never
        // captured (Razorpay refunds it), and an already captured one still credits (with a captured_after_expiry alert).
        // Ids are read plainly, then locked by primary key (ascending) and re-checked.
        $ids = $welcomeOrders()->whereIn('status', [CoinPurchase::CREATED, CoinPurchase::FAILED])->orderBy('id')->pluck('id');
        if ($ids->isNotEmpty()) {
            foreach (CoinPurchase::query()->whereKey($ids->all())->orderBy('id')->lockForUpdate()->get() as $order) {
                if ($order->isCredited()) {
                    // Credited between the snapshot read and the lock (a capture committed meanwhile): no longer a first purchase.
                    throw ValidationException::withMessages(['package_id' => __('errors.payments.first_purchase_only')]);
                }
                if ($order->status === CoinPurchase::PROCESSING) {
                    // A payment started between the read and the lock: same as above.
                    throw ValidationException::withMessages(['package_id' => __('errors.payments.first_purchase_pending')]);
                }
                $this->expireLocked($order);
            }
        }
    }

    /** Whether this uncredited purchase is for a first-purchase-only package although the member already has another captured purchase. */
    public function isWelcomeRepeat(CoinPurchase $purchase, bool $lock = false): bool
    {
        if ($purchase->user_id === null
            || ! CoinPackage::query()->whereKey($purchase->coin_package_id)->where('is_first_purchase_only', true)->exists()) {
            return false;
        }

        $others = CoinPurchase::query()->where('user_id', $purchase->user_id)->whereKeyNot($purchase->getKey())
            ->whereIn('status', CoinPurchase::CREDITED_STATUSES);

        // A locking read always sees the latest committed rows (a plain read may use an older InnoDB snapshot).
        return $lock ? $others->lockForUpdate()->first(['id']) !== null : $others->exists();
    }

    /**
     * Create (or replay) a purchase and its Razorpay order.
     *
     * @throws PaymentsNotConfigured
     * @throws RazorpayGatewayException
     * @throws ValidationException
     * @throws OrderExpired A replayed order that expired, aged out or lost its package: start a new purchase.
     * @throws PaymentsRestricted New orders are temporarily paused for this member (a replay of an existing order is not a new order).
     */
    public function createOrder(User $user, int $packageId, string $idempotencyKey, string $platform = ClientPlatform::WEBSITE, ?string $externalTransactionToken = null): CoinPurchase
    {
        if (! $this->razorpay->acceptsNewPayments($platform)) {
            throw new PaymentsNotConfigured;
        }

        $token = trim((string) $externalTransactionToken);
        // Debug-APK Razorpay test checkout (server switch, test mode and test key only, never production): no Play token.
        $sideloadTest = $platform !== ClientPlatform::WEBSITE && $this->razorpay->sideloadTestCheckoutActive();
        if ($sideloadTest) {
            $token = '';
        }
        if ($platform === ClientPlatform::WEBSITE && $token !== '') {
            throw ValidationException::withMessages(['external_transaction_token' => __('validation.prohibited', ['attribute' => 'external transaction token'])]);
        }
        if ($platform !== ClientPlatform::WEBSITE && ! $sideloadTest && $token === '') {
            throw ValidationException::withMessages(['external_transaction_token' => __('validation.required', ['attribute' => 'external transaction token'])]);
        }

        // Fraud pause: only for a genuinely new order. Verify, webhooks and reconciliation never come through here.
        $isReplay = CoinPurchase::query()->where('user_id', $user->getKey())->where('idempotency_key', $idempotencyKey)->exists();
        if (! $isReplay) {
            $this->restrictions->assertCanCreateOrder($user);
        }

        $purchase = $this->findOrCreatePurchase($user, $packageId, $idempotencyKey, 'razorpay', [
            'mode' => $this->razorpay->mode(),
            'platform' => $platform,
            'play_external_transaction_token' => $platform !== ClientPlatform::WEBSITE && ! $sideloadTest ? $token : null,
            'play_report_status' => $sideloadTest ? CoinPurchase::PLAY_REPORT_SIDELOAD_TEST : null,
        ], $this->razorpay->currency(), guardReplay: true);

        $purchase = $purchase->provider_order_id === null ? $this->attachGatewayOrder($purchase) : $purchase;
        // Expired while the gateway order was being created (e.g. the package was changed): no checkout for it.
        if ($purchase->status === CoinPurchase::EXPIRED) {
            throw new OrderExpired;
        }

        return $purchase;
    }

    /**
     * Create (or replay) a Google Play order: the local row a Play purchase is later attached to. Same replay, fraud-pause and
     * welcome-pack rules as a Razorpay order, but no gateway order: the row stays CREATED until a purchase token is verified.
     *
     * @throws ValidationException
     * @throws OrderExpired A replayed order that already has a purchase token, was credited, expired or aged out.
     * @throws PaymentsRestricted New orders are temporarily paused for this member (a replay is not a new order).
     */
    public function createPlayOrder(User $user, int $packageId, string $idempotencyKey): CoinPurchase
    {
        $replay = CoinPurchase::query()->where('user_id', $user->getKey())->where('idempotency_key', $idempotencyKey)->first();
        if ($replay === null) {
            $this->restrictions->assertCanCreateOrder($user);
        } elseif ($replay->provider === CoinPurchase::PROVIDER_GOOGLE_PLAY && ($replay->play_purchase_token_hash !== null || $replay->isCredited())) {
            // A purchase is already attached: the member must not launch a second billing flow for it.
            throw new OrderExpired;
        }

        $purchase = $this->findOrCreatePurchase($user, $packageId, $idempotencyKey, CoinPurchase::PROVIDER_GOOGLE_PLAY, [
            'mode' => null,
            'platform' => ClientPlatform::ANDROID,
        ], guardReplay: true);

        if ($purchase->status === CoinPurchase::EXPIRED) {
            throw new OrderExpired;
        }

        return $purchase;
    }

    /** Expire an uncredited purchase under its row lock. Returns whether it is expired afterwards. */
    public function expireIfUncredited(CoinPurchase $purchase): bool
    {
        return DB::transaction(function () use ($purchase): bool {
            $locked = CoinPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey());
            $this->expireLocked($locked);

            return $locked->status === CoinPurchase::EXPIRED;
        });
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
            $this->monitor->signatureFailed($purchase);

            throw ValidationException::withMessages(['razorpay_signature' => __('errors.payments.signature_invalid')]);
        }
        if ($purchase->provider_order_id === null || ! hash_equals($purchase->provider_order_id, $orderId)) {
            PaymentSecurityLog::warning('Checkout order id did not match the coin purchase.', ['user_id' => $purchase->user_id, 'purchase_id' => $purchase->getKey()]);

            throw ValidationException::withMessages(['razorpay_order_id' => __('errors.payments.order_mismatch')]);
        }

        try {
            return $this->finalize($purchase, $paymentId, null, true)['purchase'];
        } catch (RazorpayGatewayException) {
            // The webhook can still settle it; the client polls the order.
            return $this->markProcessingIfOpen($purchase);
        }
    }

    /**
     * The one finalization path once a payment id is trusted (verified checkout signature, signed webhook or our own
     * server-side fetch). Fetches the payment unless a trusted copy is given, captures an authorized one while the
     * purchase is uncredited, then credits, records the failure or marks the order processing.
     *
     * `outcome`: `credited`, `duplicate_payment`, `expired_not_captured` (an authorized payment on an expired order is
     * left uncaptured, so Razorpay refunds it), `mismatch` (payment does not belong to the order, or its id is attached
     * elsewhere), `mode_mismatch`, `failed` or `processing`.
     *
     * @param  array<string, mixed>|null  $knownPayment  A payment entity from a signed webhook or a gateway list call.
     * @return array{purchase: CoinPurchase, outcome: string}
     *
     * @throws PaymentsNotConfigured
     * @throws RazorpayGatewayException
     */
    public function finalizePayment(CoinPurchase $purchase, string $paymentId, ?array $knownPayment = null): array
    {
        return $this->finalize($purchase, $paymentId, $knownPayment, false);
    }

    /**
     * Whether the purchase was created under another Razorpay account mode than the one this server uses now.
     * While the keys are unusable the current mode is unknown, so nothing can be said: that is a retryable
     * configuration problem, never a mismatch (the event must not be finalized as one).
     *
     * @throws PaymentsNotConfigured
     */
    public function modeMismatch(CoinPurchase $purchase): bool
    {
        if ($purchase->mode === null) {
            return false;
        }
        $current = $this->razorpay->mode();
        if ($current === null) {
            throw new PaymentsNotConfigured;
        }

        return $purchase->mode !== $current;
    }

    /**
     * @param  array<string, mixed>|null  $knownPayment
     * @return array{purchase: CoinPurchase, outcome: string}
     *
     * @throws ValidationException When $strict and the payment does not match the order (the member's verify call).
     */
    private function finalize(CoinPurchase $purchase, string $paymentId, ?array $knownPayment, bool $strict): array
    {
        if (! $this->razorpay->isConfigured()) {
            throw new PaymentsNotConfigured;
        }
        if ($this->modeMismatch($purchase)) {
            return ['purchase' => $purchase, 'outcome' => 'mode_mismatch'];
        }
        if ($purchase->isCredited()) {
            return $this->creditedResult($purchase, $paymentId);
        }

        $payment = $knownPayment ?? $this->razorpay->fetchPayment($paymentId);
        if (! $this->paymentIsFor($purchase, $payment, $paymentId)) {
            return $this->mismatch($purchase, $strict);
        }

        if (($payment['status'] ?? null) === 'authorized') {
            // A lost capture answer is re-checked inside captureWhileUncredited, under the purchase lock.
            $capture = $this->captureWhileUncredited($purchase, $paymentId);
            if ($capture === null) {
                // Credited by another payment (or the webhook) while we were checking: never capture a second payment.
                return $this->creditedResult($purchase->fresh() ?? $purchase, $paymentId);
            }
            if ($capture['expired']) {
                return $this->expiredNotCaptured($purchase, $capture['newly_expired']);
            }
            ['payment' => $payment, 'credited' => $credited] = $capture;
            if (! $this->paymentIsFor($purchase, $payment, $paymentId)) {
                return $this->mismatch($purchase, $strict);
            }
            if ($credited !== null) {
                return $credited;
            }
        }

        return match ($payment['status'] ?? null) {
            'captured' => $this->settleWithOutcome($purchase, $paymentId, $this->paymentCreatedAt($payment)),
            'failed' => [
                'purchase' => $this->recordFailure($purchase, (string) ($payment['error_code'] ?? 'payment_failed'), (string) ($payment['error_description'] ?? 'The payment failed.')),
                'outcome' => 'failed',
            ],
            default => ['purchase' => $this->markProcessingIfOpen($purchase), 'outcome' => 'processing'],
        };
    }

    /** @return array{purchase: CoinPurchase, outcome: string} */
    private function creditedResult(CoinPurchase $purchase, string $paymentId): array
    {
        $noted = $this->noteDuplicatePayment($purchase, $paymentId);
        $other = $noted->provider_payment_id !== null && $noted->provider_payment_id !== $paymentId;

        return ['purchase' => $noted, 'outcome' => $other ? 'duplicate_payment' : 'credited'];
    }

    /** @return array{purchase: CoinPurchase, outcome: string} */
    private function mismatch(CoinPurchase $purchase, bool $strict): array
    {
        if ($strict) {
            PaymentSecurityLog::warning('Checkout payment did not match the coin purchase.', ['user_id' => $purchase->user_id, 'purchase_id' => $purchase->getKey()]);

            throw ValidationException::withMessages(['razorpay_payment_id' => __('errors.payments.payment_mismatch')]);
        }
        Log::warning('A Razorpay payment did not match its coin purchase.', ['purchase_id' => $purchase->getKey()]);
        PaymentSecurityLog::warning('A Razorpay payment did not match its coin purchase.', ['user_id' => $purchase->user_id, 'purchase_id' => $purchase->getKey()]);

        return ['purchase' => $purchase, 'outcome' => 'mismatch'];
    }

    /** @param array<string, mixed> $payment */
    private function paymentIsFor(CoinPurchase $purchase, array $payment, string $paymentId): bool
    {
        return ($payment['id'] ?? null) === $paymentId && $this->paymentMatchesPurchase($purchase, $payment);
    }

    /**
     * Capture an authorized payment only while the purchase is still uncredited, re-checked under the row lock so a
     * concurrent credit (webhook or another payment) can never be followed by a second capture. A successful capture
     * is credited inside the same locked transaction, so a second payment waiting on the lock finds the purchase credited.
     *
     * @return array{payment: array<string, mixed>, credited: array{purchase: CoinPurchase, outcome: string}|null, expired: bool}|null
     *                                                                                                                                 Null when the purchase is already credited; `credited` is null when the captured payment does not belong to the order; `expired` when the order expired and nothing was captured.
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
            // Never capture money for an order that can no longer be paid.
            if ($this->isStale($locked)) {
                $newlyExpired = $locked->status !== CoinPurchase::EXPIRED;
                $this->expireLocked($locked);

                return ['payment' => [], 'credited' => null, 'expired' => true, 'newly_expired' => $newlyExpired];
            }
            // A welcome order for a member who already has another captured purchase: never capture it (Razorpay refunds the
            // authorization). Plain reads only, under the purchase lock already held: no new lock-order edge.
            if ($this->isWelcomeRepeat($locked)) {
                $newlyExpired = $locked->status !== CoinPurchase::EXPIRED;
                $this->expireLocked($locked);

                return ['payment' => [], 'credited' => null, 'expired' => true, 'newly_expired' => $newlyExpired];
            }

            try {
                $payment = $this->razorpay->capturePayment($paymentId, $locked->amount_minor, $locked->currency);
            } catch (RazorpayGatewayException $exception) {
                // The capture may have gone through while the answer got lost. Look again while still holding the lock,
                // so no other authorized payment of this order can be captured in the gap.
                $payment = $this->razorpay->fetchPayment($paymentId);
                if (($payment['status'] ?? null) !== 'captured') {
                    throw $exception;
                }
            }
            $credited = ($payment['status'] ?? null) === 'captured' && $this->paymentIsFor($locked, $payment, $paymentId)
                ? $this->settleWithOutcome($locked, $paymentId, $this->paymentCreatedAt($payment))
                : null;

            return ['payment' => $payment, 'credited' => $credited, 'expired' => false, 'newly_expired' => false];
        });
    }

    /** Past the order expiry age (or already EXPIRED) while uncredited. Razorpay orders carry no expiry of their own. */
    private function isStale(CoinPurchase $purchase): bool
    {
        if ($purchase->isCredited()) {
            return false;
        }
        if ($purchase->status === CoinPurchase::EXPIRED) {
            return true;
        }
        $expiryMinutes = max(1, (int) config('services.razorpay.order_expiry_minutes', 1440));

        return $purchase->created_at !== null && $purchase->created_at->lte(now()->subMinutes($expiryMinutes));
    }

    /** Must run inside a transaction holding the purchase lock. */
    private function expireLocked(CoinPurchase $locked): void
    {
        if (! $locked->isCredited() && in_array($locked->status, [CoinPurchase::CREATED, CoinPurchase::PROCESSING, CoinPurchase::FAILED], true)) {
            $locked->forceFill(['status' => CoinPurchase::EXPIRED])->save();
            $this->broadcastMemberUpdate((int) $locked->user_id, ['wallet']);
        }
    }

    /** @return array{purchase: CoinPurchase, outcome: string} */
    private function expiredNotCaptured(CoinPurchase $purchase, bool $log): array
    {
        // Logged once, on the pass that expires the order: the 5-minute reconcile revisits it until Razorpay refunds.
        if ($log) {
            Log::warning('An authorized payment on an expired coin purchase was left uncaptured.', ['purchase_id' => $purchase->getKey()]);
            PaymentSecurityLog::warning('An authorized payment on an expired coin purchase was left uncaptured.', ['user_id' => $purchase->user_id, 'purchase_id' => $purchase->getKey(), 'rule' => 'expired_not_captured']);
        }

        return ['purchase' => $purchase->fresh() ?? $purchase, 'outcome' => 'expired_not_captured'];
    }

    /** The Razorpay payment entity's `created_at` (unix seconds), when present and sane. @param array<string, mixed> $payment */
    private function paymentCreatedAt(array $payment): ?int
    {
        $at = $payment['created_at'] ?? null;

        return is_numeric($at) && (int) $at > 0 ? (int) $at : null;
    }

    /**
     * Whether money arrived for an order that could no longer be paid: the payment was created after the order's expiry
     * age (the payment entity's own timestamp; now() only when Razorpay gave none), or after the order was closed early
     * (for example by an admin package change). A payment created while the order was open and only settled late is normal.
     */
    private function paidAfterExpiry(CoinPurchase $locked, ?int $paymentCreatedAt): bool
    {
        if ($locked->created_at === null) {
            return false;
        }
        $at = $paymentCreatedAt ?? now()->getTimestamp();
        $expiryMinutes = max(1, (int) config('services.razorpay.order_expiry_minutes', 1440));
        if ($at > $locked->created_at->copy()->addMinutes($expiryMinutes)->getTimestamp()) {
            return true;
        }

        return $locked->status === CoinPurchase::EXPIRED && $locked->updated_at !== null && $at >= $locked->updated_at->getTimestamp();
    }

    /** Admin review signal: money was received for an order that had already expired. Coins are still credited, nothing is refunded. Runs after commit; failures are only reported. */
    private function flagAlert(int $userId, int $purchaseId, string $rule, string $message): void
    {
        try {
            PaymentAlert::query()->create([
                'user_id' => $userId, 'coin_purchase_id' => $purchaseId, 'rule' => $rule, 'count' => 1,
                'window_minutes' => max(1, (int) config('services.razorpay.order_expiry_minutes', 1440)),
                'first_seen_at' => now(), 'last_seen_at' => now(),
            ]);
            Log::warning($message, ['purchase_id' => $purchaseId]);
            PaymentSecurityLog::warning($message, ['user_id' => $userId, 'purchase_id' => $purchaseId, 'rule' => $rule]);
        } catch (Throwable $exception) {
            report($exception);
        }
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
     * already attached to another purchase, nothing changed). A Google Play row that is a repeat welcome pack is not
     * credited and reports `welcome_repeat_refused`.
     *
     * @return array{purchase: CoinPurchase, outcome: string}
     */
    public function settleWithOutcome(CoinPurchase $purchase, string $paymentId, ?int $paymentCreatedAt = null): array
    {
        $outcome = 'credited';

        try {
            $settled = DB::transaction(function () use ($purchase, $paymentId, $paymentCreatedAt, &$outcome): CoinPurchase {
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
                // Google Play only: take the wallet lock right after the purchase row lock and before any plain read, so the
                // reads below see every credit that committed while holding this wallet lock (lock order: purchase row, then wallet).
                if ($locked->provider === CoinPurchase::PROVIDER_GOOGLE_PLAY) {
                    $this->wallets->coinWallet($locked->user_id, lock: true);
                }
                if ($this->paymentIdTaken($locked, $paymentId)) {
                    $outcome = 'mismatch';
                    Log::warning('A payment id is already attached to another coin purchase.', ['purchase_id' => $locked->getKey()]);

                    return $locked;
                }

                // Google Play only: nothing is charged to the member until the purchase is consumed, so a repeat welcome pack is
                // refused here (never credited). The wallet lock serialises two welcome rows of one member and every credit
                // commits while holding it, so this plain read sees whichever credit committed first (no row-scan lock).
                // Razorpay keeps its alert-and-credit below (the money is taken).
                if ($locked->provider === CoinPurchase::PROVIDER_GOOGLE_PLAY && $this->isWelcomeRepeat($locked)) {
                    $outcome = 'welcome_repeat_refused';

                    return $locked;
                }

                $afterExpiry = $locked->provider === 'razorpay' && $this->paidAfterExpiry($locked, $paymentCreatedAt);
                // Money is already taken, so the credit stands; a repeat welcome payment is only flagged for review.
                if ($this->isWelcomeRepeat($locked)) {
                    $repeatUserId = (int) $locked->user_id;
                    $repeatPurchaseId = (int) $locked->getKey();
                    DB::afterCommit(fn () => $this->flagAlert($repeatUserId, $repeatPurchaseId, 'welcome_repeat', 'A welcome-plan payment was credited for a member who already had a paid purchase.'));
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

                if ($afterExpiry) {
                    // After commit and never fatal: an alert problem must not roll back or delay a credit.
                    $userId = (int) $locked->user_id;
                    $purchaseId = (int) $locked->getKey();
                    DB::afterCommit(fn () => $this->flagAlert($userId, $purchaseId, 'captured_after_expiry', 'A payment was captured for an expired coin purchase.'));
                }

                // Android purchases must be reported to Google Play (dormant reporter); queue it with the credit.
                // Raw column check: decrypting the token here could throw and must never block a credit.
                // Test-mode orders are never reported; google_play rows are never reported either.
                if ($locked->provider === 'razorpay' && $locked->platform !== ClientPlatform::WEBSITE && $locked->play_report_status !== CoinPurchase::PLAY_REPORT_SIDELOAD_TEST
                    && $locked->getRawOriginal('play_external_transaction_token') !== null) {
                    $locked->forceFill([
                        'play_external_transaction_id' => 'lvz_cp_'.$locked->getKey(),
                        'play_report_status' => $locked->mode === 'test' ? CoinPurchase::PLAY_REPORT_TEST_MODE : 'pending',
                    ])->save();
                }

                // After commit (and after any outer webhook transaction): a notification problem must never undo or
                // delay a credit, and a rolled-back credit must never notify. The dedupe key keeps it once-only.
                DB::afterCommit(fn () => $this->notifyCredited($locked));
                $this->broadcastMemberUpdate((int) $locked->user_id, ['wallet', 'notifications']);
                app(ReferralHooks::class)->purchaseChanged((int) $locked->user_id, (int) $locked->getKey(), 'settled');

                return $locked;
                // A deadlock rolls the transaction back before anything is written, so a retry is safe. When this runs nested
                // inside captureWhileUncredited (which calls Razorpay) Laravel rethrows instead of retrying.
            }, 3);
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

    /**
     * Admin repair of a purchase that is marked credited but has NO ledger credit: post the credit with the very key and
     * parameters settleWithOutcome() uses (`coin-purchase:{id}`), so it can only ever exist once. A ledger entry that
     * exists but differs (units, direction, wallet) is never touched: that needs a human.
     *
     * @return string `restored`, `already_consistent`, `manual_review` (entry differs, or the purchase has refund/dispute history), `not_credited` or `no_purchaser`
     */
    public function restoreMissingLedgerCredit(CoinPurchase $purchase): string
    {
        return DB::transaction(function () use ($purchase): string {
            $locked = CoinPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey());
            if (! $locked->isCredited()) {
                return 'not_credited';
            }
            if ($locked->user_id === null) {
                return 'no_purchaser';
            }

            $key = 'coin-purchase:'.$locked->getKey();
            $existing = WalletLedgerEntry::query()->where('idempotency_key', $key)->first();
            if ($existing === null && $this->hasRefundOrDisputeHistory($locked)) {
                // A refund, clawback (or its shortfall) or dispute touched this purchase while its credit is missing: the true
                // balance history is unknown, so posting the original credit could hand back coins already clawed back. Only a
                // person, through the audited wallet adjustment, can settle that.
                return 'manual_review';
            }
            if ($existing !== null) {
                $wallet = $this->wallets->coinWallet($locked->user_id);
                $same = $existing->direction === 'credit' && (int) $existing->units === (int) $locked->total_coins
                    && (int) $existing->wallet_account_id === (int) $wallet->getKey() && $existing->reference_type === 'coin_purchase';
                if (! $same) {
                    return 'manual_review';
                }
                if ($locked->wallet_ledger_entry_id === null) {
                    $locked->forceFill(['wallet_ledger_entry_id' => $existing->getKey()])->save();
                }

                return 'already_consistent';
            }

            $wallet = $this->wallets->coinWallet($locked->user_id, lock: true);
            // A wallet whose balance already differs from its ledger has an unknown history (the coins may already be in the
            // balance): crediting again could double-count them, so a person decides through the audited wallet adjustment.
            $net = (int) WalletLedgerEntry::query()->where('wallet_account_id', $wallet->getKey())->where('direction', 'credit')->sum('units')
                - (int) WalletLedgerEntry::query()->where('wallet_account_id', $wallet->getKey())->where('direction', 'debit')->sum('units');
            if ((int) $wallet->balance_units !== $net) {
                return 'manual_review';
            }

            $entry = $this->wallets->credit(
                $wallet,
                $locked->total_coins,
                $key,
                'coin_purchase',
                (string) $locked->getKey(),
                'Coin purchase · '.$locked->package_name,
            );
            $locked->forceFill(['wallet_ledger_entry_id' => $entry->getKey()])->save();
            $this->broadcastMemberUpdate((int) $locked->user_id, ['wallet']);

            return 'restored';
        }, 3);
    }

    /** Whether anything beyond a plain paid purchase happened to it (refund, clawback, shortfall, dispute). */
    private function hasRefundOrDisputeHistory(CoinPurchase $purchase): bool
    {
        return $purchase->status !== CoinPurchase::PAID
            || (int) $purchase->refunded_minor !== 0
            || (int) $purchase->clawback_shortfall !== 0
            || (int) $purchase->coins_clawed_back !== 0
            || ! empty($purchase->applied_refund_ids)
            || $purchase->dispute_status !== null
            || $purchase->disputed_at !== null;
    }

    /**
     * Tell the member's open pages to refresh, once the surrounding transaction has committed. A broadcast problem
     * must never affect money, so it is only reported.
     *
     * @param  list<string>  $resources
     */
    public function broadcastMemberUpdate(int $userId, array $resources): void
    {
        if ($userId < 1) {
            return;
        }

        DB::afterCommit(function () use ($userId, $resources): void {
            try {
                event(new MemberPageUpdated($userId, $resources));
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    private function notifyCredited(CoinPurchase $purchase): void
    {
        try {
            app(AutomaticNotificationDispatcher::class)->send(
                AutomaticNotificationKeys::PURCHASE_SUCCESS,
                (int) $purchase->user_id,
                ['coins' => (int) $purchase->total_coins],
                ['purchase_id' => $purchase->getKey(), 'coins' => $purchase->total_coins],
                'coin-purchase:'.$purchase->getKey().':paid',
                null,
                false,
                null,
                ['title' => 'notifications.coins_added.title', 'message' => 'notifications.coins_added.message'],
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
            // An expired order stays expired: a late capture must still be able to credit it.
            if ($locked->isCredited() || $locked->status === CoinPurchase::EXPIRED) {
                return $locked;
            }

            $locked->forceFill([
                'status' => CoinPurchase::FAILED,
                'failure_code' => $this->clean($code, 80),
                'failure_reason' => $this->clean($description, 500) ?? 'The payment failed.',
                'failure_source' => 'gateway',
            ])->save();
            $this->broadcastMemberUpdate((int) $locked->user_id, ['wallet']);

            return $locked;
        }, 3);
    }

    /** Record the client-side failure or dismissal. The order stays retryable unless already credited. */
    public function recordClientFailure(CoinPurchase $purchase, string $reason, ?string $code, ?string $description): CoinPurchase
    {
        return DB::transaction(function () use ($purchase, $reason, $code, $description): CoinPurchase {
            $locked = CoinPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey());
            if ($locked->isCredited() || $locked->status === CoinPurchase::EXPIRED) {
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
            'refunded_minor' => (int) $purchase->refunded_minor,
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
        if ($purchase->provider_order_id === null || $purchase->isCredited() || $this->isStale($purchase)) {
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
            'image_url' => CoinPackageImage::url($package->image_path),
            'play_product_id' => GooglePlayIdentity::productIdFor((string) $package->code),
        ];
    }

    public function formatPrice(int $minor): string
    {
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<string, mixed>  $attributes  Extra columns for a new purchase (mode, platform, Play token).
     * @param  string|null  $requiredCurrency  When set, a package in another currency is unavailable.
     */
    private function findOrCreatePurchase(User $user, int $packageId, string $idempotencyKey, string $provider, array $attributes = [], ?string $requiredCurrency = null, bool $guardReplay = false): CoinPurchase
    {
        $existing = fn (): ?CoinPurchase => CoinPurchase::query()
            ->where('user_id', $user->getKey())->where('idempotency_key', $idempotencyKey)->first();

        if ($replay = $existing()) {
            return $this->assertReplay($replay, $packageId, $provider, $guardReplay);
        }

        try {
            return DB::transaction(function () use ($user, $packageId, $idempotencyKey, $provider, $attributes, $requiredCurrency): CoinPurchase {
                $package = $this->availablePackagesQuery()->whereKey($packageId)->sharedLock()->first();
                if (! $package || $package->price_minor < 1 || ($package->coin_amount + $package->bonus_coins) < 1
                    || ($requiredCurrency !== null && strtoupper($package->currency_code) !== $requiredCurrency)) {
                    throw ValidationException::withMessages(['package_id' => __('errors.payments.package_unavailable')]);
                }
                if ($package->is_first_purchase_only) {
                    $this->assertFirstPurchaseEligible($user);
                }

                return CoinPurchase::query()->create([
                    ...$attributes,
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

            return $this->assertReplay($replay, $packageId, $provider, $guardReplay);
        }
    }

    private function assertReplay(CoinPurchase $purchase, int $packageId, string $provider, bool $guard): CoinPurchase
    {
        if ((int) $purchase->coin_package_id !== $packageId || $purchase->provider !== $provider) {
            throw ValidationException::withMessages(['idempotency_key' => __('errors.payments.idempotency_key_reused')]);
        }
        // A welcome order replayed after the member's first purchase was captured elsewhere must not open a second checkout.
        if ($guard && ! $purchase->isCredited() && $purchase->user_id !== null
            && CoinPackage::query()->whereKey($packageId)->where('is_first_purchase_only', true)->exists()
            && CoinPurchase::query()->where('user_id', $purchase->user_id)->whereIn('status', CoinPurchase::CREDITED_STATUSES)->exists()) {
            DB::transaction(function () use ($purchase): void {
                $this->expireLocked(CoinPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey()));
            });

            throw ValidationException::withMessages(['package_id' => __('errors.payments.first_purchase_only')]);
        }
        if ($guard && ! $purchase->isCredited()
            && ($this->isStale($purchase) || ! $this->availablePackagesQuery()->whereKey($packageId)->exists())) {
            DB::transaction(function () use ($purchase): void {
                $this->expireLocked(CoinPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey()));
            });

            throw new OrderExpired;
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
                $attributes = ['provider_order_id' => $orderId];
                // Only an open row goes back to CREATED; one that expired meanwhile keeps EXPIRED.
                if (in_array($locked->status, [CoinPurchase::CREATED, CoinPurchase::FAILED], true)) {
                    $attributes += ['status' => CoinPurchase::CREATED, 'failure_code' => null, 'failure_reason' => null, 'failure_source' => null];
                }
                $locked->forceFill($attributes)->save();
            }

            return $locked;
        });
    }

    public function markProcessingIfOpen(CoinPurchase $purchase): CoinPurchase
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
