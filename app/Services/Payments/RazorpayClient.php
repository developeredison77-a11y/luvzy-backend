<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Support\DevHost;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin Razorpay REST client (orders and payments only). Amounts are integer minor units (paise).
 * Credentials are read from config at call time and are never logged.
 * Stays on Laravel Http (not the razorpay/razorpay SDK) so calls are Http::fake-testable and share timeouts and logging.
 */
final class RazorpayClient
{
    /**
     * The server may talk to Razorpay: keys present, mode valid, key prefix matching the mode, live mode only in
     * production and test mode never in production (unless explicitly allowed). It does not check `enabled`, so an order paid while purchases were switched off still verifies.
     */
    public function isConfigured(): bool
    {
        return $this->configurationIssues() === [];
    }

    /** Configured mode (`test` or `live`) when the server may talk to Razorpay, otherwise null. */
    public function mode(): ?string
    {
        return $this->isConfigured() ? $this->configuredMode() : null;
    }

    public function currency(): string
    {
        return strtoupper(trim((string) config('services.razorpay.currency', 'INR')));
    }

    /**
     * Human-readable configuration problems. Never contains key values.
     *
     * @return list<string>
     */
    public function configurationIssues(): array
    {
        $issues = [];
        if ($this->keyId() === '') {
            $issues[] = 'RAZORPAY_KEY_ID is missing';
        }
        if ($this->keySecret() === '') {
            $issues[] = 'RAZORPAY_KEY_SECRET is missing';
        }

        $mode = $this->configuredMode();
        if (! in_array($mode, ['test', 'live'], true)) {
            $issues[] = 'RAZORPAY_MODE must be test or live';

            return $issues;
        }
        if ($this->keyId() !== '' && ! str_starts_with($this->keyId(), 'rzp_'.$mode.'_')) {
            $issues[] = 'RAZORPAY_KEY_ID does not match RAZORPAY_MODE';
        }
        if (app()->environment('production') && ! str_starts_with(strtolower(trim((string) config('services.razorpay.base_url', 'https://api.razorpay.com/v1'))), 'https://')) {
            $issues[] = 'RAZORPAY_BASE_URL must use https in production';
        }
        if ($mode === 'live' && ! app()->environment('production')) {
            $issues[] = 'Live mode is refused outside production';
        }
        if ($mode === 'test' && app()->environment('production') && ! (bool) config('services.razorpay.allow_test_in_production', false)) {
            $issues[] = 'Test mode is refused in production (set RAZORPAY_ALLOW_TEST_IN_PRODUCTION=true to allow it)';
        }

        return $issues;
    }

    /**
     * Whether a new coin purchase may start on this channel. `website` is a session request; `android` and `ios`
     * both mean "the mobile app" (a bearer-token request): see unavailableReason().
     */
    public function acceptsNewPayments(string $platform): bool
    {
        return $this->unavailableReason($platform) === null;
    }

    /**
     * Why a new purchase cannot start on this channel (SEC-04). The `X-Client-Platform` header is client-declared and
     * never a security boundary, so every app (token) request is ONE channel: it needs the Android gate (enabled and
     * Play alternative billing enrolled) AND the iOS gate open, whatever the header says. Changing the header can
     * never widen access. Only per-platform enablement with a non-spoofable signal (Play Integrity / App Attest
     * bound to the token) could split them, which is a separate future workstream.
     *
     * @return 'disabled'|'not_configured'|'platform_disabled'|'billing_not_enrolled'|null
     */
    public function unavailableReason(string $platform): ?string
    {
        if (! (bool) config('services.razorpay.enabled', false)) {
            return 'disabled';
        }
        if (! $this->isConfigured()) {
            return 'not_configured';
        }

        if ($platform === 'website') {
            return config('services.razorpay.platforms.website') === true ? null : 'platform_disabled';
        }
        if (! in_array($platform, ['android', 'ios'], true)) {
            return 'platform_disabled';
        }
        // Test-only sideload path: skips just the mobile platform gates and the Play enrolment gate (everything above still applies).
        if ($this->sideloadTestCheckoutActive()) {
            return null;
        }
        if (config('services.razorpay.platforms.android') !== true || config('services.razorpay.platforms.ios') !== true) {
            return 'platform_disabled';
        }
        if (config('services.google_play.alternative_billing_enrolled') !== true) {
            return 'billing_not_enrolled';
        }

        return null;
    }

    /**
     * The one authoritative predicate for the debug-APK Razorpay test checkout ("Sideload Test Mode"). True only when ALL hold:
     * 1. the switch `services.razorpay.sideload_test_checkout` is exactly boolean true,
     * 2. APP_ENV is `local` or `testing` (staging and production never),
     * 3. APP_URL is a development host (localhost, loopback, *.test, *.localhost),
     * 4. the server is configured in TEST mode (isConfigured, mode `test`),
     * 5. the key id starts with `rzp_test_`.
     * RAZORPAY_ALLOW_TEST_IN_PRODUCTION never affects it. Orders made this way carry no Google Play external transaction
     * token (a token sent by the client is discarded) and are marked `play_report_status = sideload_test`, so they are
     * never reported to Google Play.
     */
    public function sideloadTestCheckoutActive(): bool
    {
        return config('services.razorpay.sideload_test_checkout') === true
            && app()->environment(['local', 'testing'])
            && DevHost::appUrlIsDevHost()
            && $this->isConfigured()
            && $this->configuredMode() === 'test'
            && str_starts_with($this->keyId(), 'rzp_test_');
    }

    private function configuredMode(): string
    {
        return strtolower(trim((string) config('services.razorpay.mode', 'test')));
    }

    public function keyId(): string
    {
        return trim((string) config('services.razorpay.key_id'));
    }

    public function keySecret(): string
    {
        return trim((string) config('services.razorpay.key_secret'));
    }

    public function webhookSecret(): string
    {
        return trim((string) config('services.razorpay.webhook_secret'));
    }

    public function businessName(): string
    {
        return (string) config('services.razorpay.business_name', 'Luvzy');
    }

    /**
     * @param  array<string, string>  $notes
     * @return array<string, mixed>
     */
    public function createOrder(int $amountMinor, string $currency, string $receipt, array $notes): array
    {
        return $this->send('create order', fn (PendingRequest $http): Response => $http->post('/orders', [
            'amount' => $amountMinor,
            'currency' => $currency,
            'receipt' => $receipt,
            'notes' => $notes,
        ]));
    }

    /** @return array<string, mixed> */
    public function fetchPayment(string $paymentId): array
    {
        return $this->send('fetch payment', fn (PendingRequest $http): Response => $http->get('/payments/'.rawurlencode($paymentId)));
    }

    /**
     * All payment attempts of an order (GET /orders/{id}/payments, a `collection` with `items`).
     *
     * @return list<array<string, mixed>>
     */
    public function fetchOrderPayments(string $orderId): array
    {
        $collection = $this->send('fetch order payments', fn (PendingRequest $http): Response => $http->get('/orders/'.rawurlencode($orderId).'/payments'));

        return $this->collectionItems($collection, 'payment');
    }

    /** @return array<string, mixed> */
    public function fetchRefund(string $paymentId, string $refundId): array
    {
        return $this->send('fetch refund', fn (PendingRequest $http): Response => $http->get('/payments/'.rawurlencode($paymentId).'/refunds/'.rawurlencode($refundId)));
    }

    /**
     * All refunds of a payment (GET /payments/{id}/refunds, a `collection` with `items`).
     *
     * @return list<array<string, mixed>>
     */
    public function fetchPaymentRefunds(string $paymentId): array
    {
        $collection = $this->send('fetch payment refunds', fn (PendingRequest $http): Response => $http->get('/payments/'.rawurlencode($paymentId).'/refunds', ['count' => 100]));

        return $this->collectionItems($collection, 'refund');
    }

    /**
     * One page of disputes created in a time window (GET /disputes?from&to&count&skip, a `collection` with `items`;
     * `from` / `to` are unix seconds on the dispute's creation time, `count` is at most 100).
     *
     * @return list<array<string, mixed>>
     */
    public function fetchDisputes(int $fromUnix, int $toUnix, int $count = 100, int $skip = 0): array
    {
        $query = ['from' => max(0, $fromUnix), 'to' => max(0, $toUnix), 'count' => min(100, max(1, $count)), 'skip' => max(0, $skip)];
        $collection = $this->send('fetch disputes', fn (PendingRequest $http): Response => $http->get('/disputes', $query));

        return $this->collectionItems($collection, 'dispute');
    }

    /**
     * The `items` of a Razorpay `collection`. An empty collection can omit `items` entirely (seen on GET /disputes in
     * test mode: `{"entity":"collection","has_more":false}`), which is an empty list, not an error.
     *
     * @param  array<string, mixed>  $collection
     * @return list<array<string, mixed>>
     *
     * @throws RazorpayGatewayException When the response is not a collection.
     */
    private function collectionItems(array $collection, string $what): array
    {
        $items = $collection['items'] ?? null;
        if ($items === null && ($collection['entity'] ?? null) === 'collection') {
            return [];
        }
        if (! is_array($items)) {
            throw new RazorpayGatewayException('Razorpay returned an unexpected '.$what.' list.');
        }

        return array_values(array_filter($items, 'is_array'));
    }

    /** @return array<string, mixed> */
    public function capturePayment(string $paymentId, int $amountMinor, string $currency): array
    {
        return $this->send('capture payment', fn (PendingRequest $http): Response => $http->post('/payments/'.rawurlencode($paymentId).'/capture', [
            'amount' => $amountMinor,
            'currency' => $currency,
        ]));
    }

    /**
     * Create a refund for a captured payment. `X-Refund-Idempotency` makes a retry of the same local refund
     * request return the original refund at Razorpay; the local refund row is the primary double-refund guard.
     *
     * @param  array<string, string>  $notes
     * @return array<string, mixed>
     *
     * @throws PaymentsNotConfigured
     * @throws RazorpayGatewayException When Razorpay definitively rejected the request (nothing was refunded).
     * @throws RazorpayRefundOutcomeUnknown When the outcome could not be determined.
     */
    public function createRefund(string $paymentId, int $amountMinor, array $notes, string $idempotencyKey): array
    {
        if (! $this->isConfigured()) {
            throw new PaymentsNotConfigured;
        }

        try {
            $response = Http::withBasicAuth($this->keyId(), $this->keySecret())
                ->baseUrl((string) config('services.razorpay.base_url', 'https://api.razorpay.com/v1'))
                ->acceptJson()
                ->asJson()
                ->withHeaders(['X-Refund-Idempotency' => $idempotencyKey])
                ->connectTimeout(5)
                ->timeout(max(1, (int) config('services.razorpay.timeout', 15)))
                ->post('/payments/'.rawurlencode($paymentId).'/refund', ['amount' => $amountMinor, 'notes' => $notes]);
        } catch (ConnectionException) {
            Log::warning('Razorpay refund request outcome unknown.', ['operation' => 'create refund']);

            throw new RazorpayRefundOutcomeUnknown('Razorpay did not answer the refund request.');
        }

        if ($response->serverError()) {
            Log::warning('Razorpay refund request failed on the gateway.', ['operation' => 'create refund', 'status' => $response->status()]);

            throw new RazorpayRefundOutcomeUnknown('Razorpay could not confirm the refund request.');
        }
        if (! $response->successful() || ! is_array($response->json())) {
            Log::warning('Razorpay rejected a refund request.', [
                'operation' => 'create refund',
                'status' => $response->status(),
                'code' => $response->json('error.code'),
            ]);

            throw new RazorpayGatewayException($this->clientErrorMessage($response));
        }

        return $response->json();
    }

    /** A short, safe reason from Razorpay's error description (never credentials or payloads). */
    private function clientErrorMessage(Response $response): string
    {
        $description = trim(strip_tags((string) $response->json('error.description')));

        return $description === '' ? 'Razorpay rejected the refund request.' : mb_substr($description, 0, 200);
    }

    /**
     * @param  callable(PendingRequest): Response  $request
     * @return array<string, mixed>
     */
    private function send(string $operation, callable $request): array
    {
        if (! $this->isConfigured()) {
            throw new PaymentsNotConfigured;
        }

        try {
            $response = $request(
                Http::withBasicAuth($this->keyId(), $this->keySecret())
                    ->baseUrl((string) config('services.razorpay.base_url', 'https://api.razorpay.com/v1'))
                    ->acceptJson()
                    ->asJson()
                    ->connectTimeout(5)
                    ->timeout(max(1, (int) config('services.razorpay.timeout', 15)))
            );
        } catch (ConnectionException) {
            Log::warning('Razorpay request failed to connect.', ['operation' => $operation]);

            throw new RazorpayGatewayException('Razorpay is unreachable.');
        }

        if (! $response->successful() || ! is_array($response->json())) {
            Log::warning('Razorpay rejected a request.', [
                'operation' => $operation,
                'status' => $response->status(),
                'code' => $response->json('error.code'),
            ]);

            throw new RazorpayGatewayException('Razorpay could not complete the request.');
        }

        return $response->json();
    }
}
