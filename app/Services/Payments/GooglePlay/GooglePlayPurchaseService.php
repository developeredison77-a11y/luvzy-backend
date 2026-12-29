<?php

declare(strict_types=1);

namespace App\Services\Payments\GooglePlay;

use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\User;
use App\Services\Payments\CoinPurchaseService;
use App\Support\PaymentSecurityLog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Verifies a Google Play in-app purchase, credits the coins exactly once through CoinPurchaseService::settleWithOutcome()
 * and only then consumes the purchase at Google. Order of work: Google read (no DB lock) -> identity/product checks ->
 * short locked transaction attaching the token -> credit -> consume. A purchase token is never logged or put in an exception.
 *
 * Outcomes: credited, pending, cancelled, mismatch, quantity_unsupported, test_purchase_refused, live_purchase_refused,
 * order_closed, unavailable.
 */
final class GooglePlayPurchaseService
{
    /** The only APP_ENV values that may accept Play test (license tester) purchases. Everything else, production included, refuses them. */
    private const TEST_PURCHASE_ENVIRONMENTS = ['local', 'testing', 'staging'];

    /** The only APP_ENV values that may accept live (real money) purchases; 'testing' is the automated tests. Everything else refuses them. */
    private const LIVE_PURCHASE_ENVIRONMENTS = ['production', 'testing'];

    public function __construct(
        private readonly GooglePlayClient $client,
        private readonly CoinPurchaseService $purchases,
    ) {}

    /**
     * @return array{purchase: ?CoinPurchase, outcome: string, consumed: bool}
     */
    public function verify(User $user, #[\SensitiveParameter] string $purchaseToken, string $productId): array
    {
        // Quota guard: Google is only called for a member who has an order this token could belong to (log only, no alert).
        if (! $this->memberCanVerify($user, hash('sha256', $purchaseToken))) {
            Log::warning('A Google Play purchase was submitted by a member without an open Play order.', ['user_id' => (int) $user->getKey()]);

            return $this->result(null, 'mismatch', false, $user, null);
        }

        // One global budget across all members protects the Google API quota; spent only here, after the quota guard passed.
        if (! RateLimiter::attempt('play-verify-global', 600, static fn (): bool => true, 60)) {
            Log::warning('The global Google Play verify budget is exhausted.', ['user_id' => (int) $user->getKey()]);

            return $this->result(null, 'unavailable', false, $user, null);
        }

        $data = $this->fetch($purchaseToken);
        if (is_string($data)) {
            if ($data === 'not_found') {
                // Google has no such purchase: a log line only (never the token), no alert and no security-log row.
                Log::warning('A Google Play purchase token was not found at Google.', ['user_id' => (int) $user->getKey()]);
            }

            return $this->result(null, $data === 'not_found' ? 'mismatch' : 'unavailable', false, $user, null);
        }

        return $this->process($user, $purchaseToken, $productId, $data, null);
    }

    /**
     * Re-run the verification for a stored row from its saved token (used by the reconcile command). A credited row only
     * gets its consume retried.
     *
     * @return array{purchase: ?CoinPurchase, outcome: string, consumed: bool}
     */
    public function reconcile(CoinPurchase $row): array
    {
        $row = CoinPurchase::query()->find($row->getKey());
        if ($row === null || $row->provider !== CoinPurchase::PROVIDER_GOOGLE_PLAY || $row->user_id === null) {
            return ['purchase' => $row, 'outcome' => 'mismatch', 'consumed' => false];
        }
        if ($row->isCredited()) {
            return ['purchase' => $row, 'outcome' => 'credited', 'consumed' => $this->consumeIfNeeded($row)];
        }

        try {
            $token = $row->play_purchase_token;
        } catch (Throwable) {
            $token = null; // Undecryptable (rotated key): nothing to verify with.
        }
        $user = $row->user;
        if (! is_string($token) || $token === '' || $user === null) {
            return ['purchase' => $row, 'outcome' => 'mismatch', 'consumed' => false];
        }

        $data = $this->fetch($token);
        if (is_string($data)) {
            return ['purchase' => $row, 'outcome' => $data === 'not_found' ? 'mismatch' : 'unavailable', 'consumed' => false];
        }

        return $this->process($user, $token, GooglePlayIdentity::productIdFor((string) $row->package_code), $data, $row);
    }

    /**
     * Consume the purchase at Google once the credit is committed. Returns whether play_consumed_at is set afterwards.
     * Never throws: a failure is logged (id and exception class only) and the reconcile command retries.
     *
     * @param  array<string,mixed>|null  $google  The productsv2 answer already fetched by the caller, if any.
     */
    public function consumeIfNeeded(CoinPurchase $row, ?array $google = null): bool
    {
        $row = CoinPurchase::query()->find($row->getKey());
        if ($row === null || ! $row->isCredited() || $row->provider !== CoinPurchase::PROVIDER_GOOGLE_PLAY) {
            return false;
        }
        if ($row->play_consumed_at !== null) {
            return true;
        }

        try {
            $token = $row->play_purchase_token;
            if (! is_string($token) || $token === '') {
                return false;
            }
            $productId = GooglePlayIdentity::productIdFor((string) $row->package_code);
            $google ??= $this->client->getProductPurchase($token);
            if ($this->consumptionState($google) !== 'CONSUMPTION_STATE_CONSUMED') {
                $this->client->consumeProduct($productId, $token);
            }
            $row->forceFill(['play_consumed_at' => now()])->save();

            return true;
        } catch (Throwable $exception) {
            Log::warning('A Google Play purchase could not be consumed yet.', [
                'purchase_id' => $row->getKey(),
                'exception' => $exception::class,
            ]);

            return false;
        }
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array{purchase: ?CoinPurchase, outcome: string, consumed: bool}
     */
    private function process(User $user, #[\SensitiveParameter] string $token, string $productId, array $data, ?CoinPurchase $expected): array
    {
        $hash = hash('sha256', $token);

        // 1. Identity: the purchase must belong to this member and to one of their Play order rows.
        $account = $data['obfuscatedExternalAccountId'] ?? null;
        if (! is_string($account) || ! hash_equals(GooglePlayIdentity::accountId($user), $account)) {
            return $this->result(null, 'mismatch', false, $user, null, true);
        }
        $rowId = GooglePlayIdentity::purchaseIdFromProfile(is_string($data['obfuscatedExternalProfileId'] ?? null) ? $data['obfuscatedExternalProfileId'] : null);
        $row = $rowId === null ? null : CoinPurchase::query()->find($rowId);
        if ($row === null || (int) $row->user_id !== (int) $user->getKey() || $row->provider !== CoinPurchase::PROVIDER_GOOGLE_PLAY
            || ($expected !== null && $row->getKey() !== $expected->getKey())) {
            return $this->result(null, 'mismatch', false, $user, null, true);
        }

        // 2. Product: exactly one line item, equal to the submitted id and to the one mapped from the order's package.
        $items = $data['productLineItem'] ?? null;
        if (! is_array($items) || count($items) !== 1 || ! is_array($items[0] ?? null)) {
            return $this->result($row, 'mismatch', false, $user, $row, true);
        }
        $item = $items[0];
        if (($item['productId'] ?? null) !== $productId || $productId !== GooglePlayIdentity::productIdFor((string) $row->package_code)) {
            return $this->result($row, 'mismatch', false, $user, $row, true);
        }

        // 3. Token must not belong to another row, nor may this row already carry a different token.
        if (CoinPurchase::query()->where('play_purchase_token_hash', $hash)->whereKeyNot($row->getKey())->exists()
            || ($row->play_purchase_token_hash !== null && ! hash_equals((string) $row->play_purchase_token_hash, $hash))) {
            return $this->result($row, 'mismatch', false, $user, $row, true);
        }

        // 4. Quantity: only single packs are supported (absent means 1). Never consumed.
        $quantity = $item['productOfferDetails']['quantity'] ?? 1;
        if (! is_numeric($quantity) || (int) $quantity !== 1) {
            return $this->result($row, 'quantity_unsupported', false, $user, $row);
        }

        // 5. Test (license tester) purchases. Allowlist: only local, testing and staging may accept them, and only while the flag
        // is on. Production and any unknown or misspelled APP_ENV refuse every test purchase.
        $isTest = ($data['testPurchaseContext']['fopType'] ?? null) === 'TEST';
        if ($isTest && ! (app()->environment(self::TEST_PURCHASE_ENVIRONMENTS) && (bool) config('services.google_play.accept_test_purchases', true))) {
            return $this->refuseClosing($row, 'test_purchase_refused', $user);
        }
        // 5b. Live purchases: a staging, local or unknown APP_ENV takes license-tester purchases only. Refused before anything is
        // attached, credited or consumed, so Google refunds the unacknowledged purchase.
        if (! $isTest && ! app()->environment(self::LIVE_PURCHASE_ENVIRONMENTS)) {
            PaymentSecurityLog::warning('A live Google Play purchase was refused outside production.', [
                'user_id' => (int) $user->getKey(), 'purchase_id' => $row->getKey(), 'rule' => 'play_live_refused',
            ]);

            return $this->refuseClosing($row, 'live_purchase_refused', $user);
        }
        $mode = $isTest ? 'test' : 'live';

        // 6. Purchase state.
        $state = $data['purchaseStateContext']['purchaseState'] ?? null;
        if ($state === 'CANCELLED') {
            $fresh = $this->purchases->recordFailure($row, 'play_cancelled', 'The Google Play purchase was cancelled.');

            return $this->result($fresh, 'cancelled', false, $user, $fresh);
        }

        // 6b. Closed or stale rows are never attached, credited or consumed (Google refunds an unacknowledged purchase).
        if ($this->isClosed($row, $hash)) {
            return $this->refuseClosed($row, $user);
        }

        if ($state === 'PENDING') {
            return $this->attachOnly($row, $token, $hash, $user, 'pending');
        }
        if ($state !== 'PURCHASED') {
            return $this->result($row, 'mismatch', false, $user, $row, true);
        }

        // 7. PURCHASED. Without an order id nothing can be credited yet: keep the token and let reconcile come back.
        $orderId = $data['orderId'] ?? null;
        if (! is_string($orderId) || $orderId === '' || strlen($orderId) > 64) {
            return $this->attachOnly($row, $token, $hash, $user, 'pending');
        }

        // Attach the token first, so a failing Orders call is retried by reconcile and play_grant_delayed can fire.
        $attached = $this->attach($row, $token, $hash, $mode, null);
        if ($attached === 'ok') {
            $amount = null;
            try {
                $amount = $this->orderAmount($this->client->getOrder($orderId));
            } catch (GooglePlayApiException $exception) {
                // License-tester purchases may have no order: the package price snapshot of the row stands.
                if (! ($exception->isNotFound() && $isTest)) {
                    return $this->result($row, 'unavailable', false, $user, $row);
                }
            }
            if ($amount === null && ! $isTest) {
                return $this->result($row, 'unavailable', false, $user, $row); // Live purchase without a usable total: retry later.
            }

            // 8. Short locked transaction: store the real amount while the row is uncredited.
            $attached = $this->attach($row, $token, $hash, $mode, $amount);
        }
        if ($attached === 'mismatch') {
            return $this->result($row, 'mismatch', false, $user, $row, true);
        }
        if ($attached === 'credited') {
            $fresh = CoinPurchase::query()->findOrFail($row->getKey());

            return $this->result($fresh, 'credited', $this->consumeIfNeeded($fresh, $data), $user, $fresh);
        }

        // 9. Credit (relocks, idempotent), then consume only after that committed.
        $settled = $this->purchases->settleWithOutcome(CoinPurchase::query()->findOrFail($row->getKey()), $orderId);
        $fresh = $settled['purchase'];
        if ($settled['outcome'] === 'welcome_repeat_refused') {
            // Lost the race against another welcome row of this member that credited first: closed, never credited, not consumed.
            return $this->refuseClosed($fresh, $user);
        }
        $credited = match ($settled['outcome']) {
            'credited' => true,
            'duplicate_payment' => $fresh->play_purchase_token_hash !== null && hash_equals((string) $fresh->play_purchase_token_hash, $hash),
            default => false, // mismatch: the order id sits on another row.
        };
        if (! $credited) {
            return $this->result($fresh, 'mismatch', false, $user, $fresh, true);
        }

        return $this->result($fresh, 'credited', $this->consumeIfNeeded($fresh, $data), $user, $fresh);
    }

    /**
     * Short locked transaction: attach token, hash, mode and (when known) the real amount while the row is uncredited, and
     * reopen a created, failed or expired row as processing. Returns `ok`, `credited` (this very token already credited it)
     * or `mismatch` (the row carries another token, or the hash is taken by another row).
     *
     * @param  array{minor: int, currency: string}|null  $amount
     */
    private function attach(CoinPurchase $row, #[\SensitiveParameter] string $token, string $hash, string $mode, ?array $amount): string
    {
        try {
            return DB::transaction(function () use ($row, $token, $hash, $amount, $mode): string {
                $locked = CoinPurchase::query()->lockForUpdate()->findOrFail($row->getKey());
                if ($locked->isCredited()) {
                    return $locked->play_purchase_token_hash !== null && hash_equals((string) $locked->play_purchase_token_hash, $hash) ? 'credited' : 'mismatch';
                }
                if ($locked->play_purchase_token_hash !== null && ! hash_equals((string) $locked->play_purchase_token_hash, $hash)) {
                    return 'mismatch';
                }
                $attributes = ['play_purchase_token' => $token, 'play_purchase_token_hash' => $hash, 'mode' => $mode];
                if ($amount !== null) {
                    $attributes['amount_minor'] = $amount['minor'];
                    $attributes['currency'] = $amount['currency'];
                }
                if (in_array($locked->status, [CoinPurchase::CREATED, CoinPurchase::FAILED, CoinPurchase::EXPIRED], true)) {
                    $attributes['status'] = CoinPurchase::PROCESSING;
                }
                if ($mode === 'test') {
                    $attributes['play_report_status'] = CoinPurchase::PLAY_REPORT_TEST_MODE;
                }
                $locked->forceFill($attributes)->save();

                return 'ok';
            });
        } catch (QueryException $exception) {
            if (! CoinPurchase::query()->where('play_purchase_token_hash', $hash)->whereKeyNot($row->getKey())->exists()) {
                throw $exception;
            }

            return 'mismatch';
        }
    }

    /**
     * A row Play must not credit any more: a repeat welcome pack (the member already has another credited purchase), or a
     * snapshot older than 3 days that never had this token attached (hoarded or stale). Young expired rows stay creditable.
     */
    private function isClosed(CoinPurchase $row, string $hash): bool
    {
        if ($row->isCredited()) {
            return false; // Already credited: a repeat call only retries the consume.
        }
        if ($this->purchases->isWelcomeRepeat($row)) {
            return true;
        }
        if ($row->play_purchase_token_hash !== null) {
            return false; // Already carries a token (this one, or another: attach() decides). Only untouched rows can be hoarded.
        }

        return ($row->created_at !== null && $row->created_at->lte(now()->subDays(3))) || $this->snapshotOutdated($row);
    }

    /**
     * Promo hoarding guard: an untouched order whose package was switched off or deleted, or whose coins or price no longer
     * match the package, must not be paid for later at the old promotional terms.
     */
    private function snapshotOutdated(CoinPurchase $row): bool
    {
        $package = $row->coin_package_id === null ? null : CoinPackage::query()->find($row->coin_package_id);
        if ($package === null || ! $package->is_active) {
            return true;
        }

        return (int) $row->total_coins !== (int) $package->coin_amount + (int) $package->bonus_coins
            || (int) $row->amount_minor !== (int) $package->price_minor
            || strtoupper((string) $row->currency) !== strtoupper((string) $package->currency_code);
    }

    /**
     * Whether Google may be asked about this token for this member: they hold an order that can still take a token (created,
     * processing, or expired for less than 3 days, none carrying a token yet) or an order that already holds this very token.
     */
    private function memberCanVerify(User $user, string $hash): bool
    {
        $mine = fn () => CoinPurchase::query()->where('user_id', $user->getKey())->where('provider', CoinPurchase::PROVIDER_GOOGLE_PLAY);

        return $mine()->where('play_purchase_token_hash', $hash)->exists()
            || $mine()->whereNull('play_purchase_token_hash')->where(function ($q): void {
                $q->whereIn('status', [CoinPurchase::CREATED, CoinPurchase::PROCESSING])
                    ->orWhere(fn ($expired) => $expired->where('status', CoinPurchase::EXPIRED)->where('created_at', '>', now()->subDays(3)));
            })->exists();
    }

    /** Order closed (repeat welcome pack, stale or outdated snapshot): alert once, and close a row that already carries a token. */
    private function refuseClosed(CoinPurchase $row, User $user): array
    {
        PlayAlerts::raiseOnce(PlayAlerts::ORDER_CLOSED, (int) $user->getKey(), (int) $row->getKey());

        return $this->refuseClosing($row, 'order_closed', $user);
    }

    /**
     * A refusal for good (order_closed, test_purchase_refused, live_purchase_refused). A row that already carries a token is expired under lock, so the
     * reconcile command stops fetching it; an uncredited row without a token is left as it is. A credited row is never touched.
     *
     * @return array{purchase: ?CoinPurchase, outcome: string, consumed: bool}
     */
    private function refuseClosing(CoinPurchase $row, string $outcome, User $user): array
    {
        if ($row->play_purchase_token_hash !== null && ! $row->isCredited()) {
            $this->purchases->expireIfUncredited($row);
            $row = CoinPurchase::query()->findOrFail($row->getKey());
        }

        return $this->result($row, $outcome, false, $user, $row);
    }

    /** Attach token and hash and mark the row processing, without touching amounts. Used for pending purchases. */
    private function attachOnly(CoinPurchase $row, #[\SensitiveParameter] string $token, string $hash, User $user, string $outcome): array
    {
        try {
            $state = DB::transaction(function () use ($row, $token, $hash): string {
                $locked = CoinPurchase::query()->lockForUpdate()->findOrFail($row->getKey());
                if ($locked->isCredited()) {
                    return $locked->play_purchase_token_hash !== null && hash_equals((string) $locked->play_purchase_token_hash, $hash) ? 'credited' : 'mismatch';
                }
                if ($locked->play_purchase_token_hash !== null && ! hash_equals((string) $locked->play_purchase_token_hash, $hash)) {
                    return 'mismatch';
                }
                $locked->forceFill(['play_purchase_token' => $token, 'play_purchase_token_hash' => $hash])->save();
                $this->purchases->markProcessingIfOpen($locked);

                return 'ok';
            });
        } catch (QueryException $exception) {
            if (! CoinPurchase::query()->where('play_purchase_token_hash', $hash)->whereKeyNot($row->getKey())->exists()) {
                throw $exception;
            }
            $state = 'mismatch';
        }

        $fresh = CoinPurchase::query()->findOrFail($row->getKey());

        return match ($state) {
            'credited' => $this->result($fresh, 'credited', $this->consumeIfNeeded($fresh), $user, $fresh),
            'mismatch' => $this->result($fresh, 'mismatch', false, $user, $fresh, true),
            default => $this->result($fresh, $outcome, false, $user, $fresh),
        };
    }

    /**
     * @return array<string,mixed>|string Google's answer, or `not_found` / `unavailable`.
     */
    private function fetch(#[\SensitiveParameter] string $token): array|string
    {
        try {
            return $this->client->getProductPurchase($token);
        } catch (GooglePlayApiException $exception) {
            if ($exception->isDefinitiveNotFound()) {
                return 'not_found'; // 400, 404 or 410: Google has no such purchase.
            }

            // Network, 429, 5xx and 401/403 (credentials or permissions, alerted by the client): no verdict, nothing is credited.
            return 'unavailable';
        }
    }

    /**
     * @param  array<string,mixed>  $order
     * @return array{minor: int, currency: string}|null
     */
    private function orderAmount(array $order): ?array
    {
        $total = $order['total'] ?? null;
        if (! is_array($total)) {
            return null;
        }
        $currency = $total['currencyCode'] ?? null;
        $units = $total['units'] ?? 0;
        $nanos = $total['nanos'] ?? 0;
        if (! is_string($currency) || preg_match('/\A[A-Z]{3}\z/', $currency) !== 1 || ! is_numeric($units) || ! is_numeric($nanos)) {
            return null;
        }
        $minor = (int) $units * 100 + (int) round((int) $nanos / 10_000_000);

        return $minor > 0 ? ['minor' => $minor, 'currency' => $currency] : null;
    }

    /** @param array<string,mixed> $google */
    private function consumptionState(array $google): string
    {
        $state = $google['productLineItem'][0]['productOfferDetails']['consumptionState'] ?? '';

        return is_string($state) ? $state : '';
    }

    /**
     * @return array{purchase: ?CoinPurchase, outcome: string, consumed: bool}
     */
    private function result(?CoinPurchase $purchase, string $outcome, bool $consumed, User $user, ?CoinPurchase $row, bool $log = false): array
    {
        if ($log) {
            $this->flagMismatch($user, $row);
        }

        return ['purchase' => $purchase, 'outcome' => $outcome, 'consumed' => $consumed];
    }

    /** Security log and deduplicated admin alert for a real mismatch. Never carries the token. Runs outside any money transaction. */
    private function flagMismatch(User $user, ?CoinPurchase $row): void
    {
        $context = ['user_id' => (int) $user->getKey(), 'purchase_id' => $row?->getKey(), 'rule' => 'play_mismatch'];
        PaymentSecurityLog::warning('A Google Play purchase did not match its coin purchase.', $context);

        PlayAlerts::mismatch((int) $user->getKey(), $row?->getKey());
    }
}
