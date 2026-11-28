<?php

declare(strict_types=1);

namespace App\Services\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin Razorpay REST client (orders and payments only). Amounts are integer minor units (paise).
 * Credentials are read from config at call time and are never logged.
 */
final class RazorpayClient
{
    public function isConfigured(): bool
    {
        return $this->keyId() !== '' && $this->keySecret() !== '';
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

    /** `test` or `live` from the key id prefix; null when payments are not configured. */
    public function mode(): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        return match (true) {
            str_starts_with($this->keyId(), 'rzp_test_') => 'test',
            str_starts_with($this->keyId(), 'rzp_live_') => 'live',
            default => null,
        };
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
