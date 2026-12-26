<?php

declare(strict_types=1);

namespace App\Services\Payments\GooglePlay;

use App\Services\Payments\GooglePlay\Contracts\PlayAccessTokenProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Thin Google Play Developer API (androidpublisher v3) client. Never logs or echoes purchase tokens or bodies. */
final class GooglePlayClient
{
    private const DEFAULT_BASE_URL = 'https://androidpublisher.googleapis.com/androidpublisher/v3';

    public function __construct(private readonly PlayAccessTokenProvider $tokens) {}

    /** Billing is switched on and credentials are usable: new orders, verification and the wallet payload need this. */
    public function isConfigured(): bool
    {
        return (bool) config('services.google_play.billing_enabled', false) && $this->hasCredentials();
    }

    /** Package name and a readable service account file, whatever the billing switch says. Reconcile and sweeps gate on this. */
    public function hasCredentials(): bool
    {
        if (trim((string) config('services.google_play.package_name', '')) === '') {
            return false;
        }
        $path = config('services.google_play.service_account_json');

        return is_string($path) && $path !== '' && is_file($path) && is_readable($path);
    }

    /** @return array<string,mixed> */
    public function getProductPurchase(#[\SensitiveParameter] string $purchaseToken): array
    {
        return $this->request('GET', '/purchases/productsv2/tokens/'.rawurlencode($purchaseToken));
    }

    /** @return array<string,mixed> */
    public function consumeProduct(string $productId, #[\SensitiveParameter] string $purchaseToken): array
    {
        return $this->request('POST', '/purchases/products/'.rawurlencode($productId).'/tokens/'.rawurlencode($purchaseToken).':consume');
    }

    /** @return array<string,mixed> */
    public function getOrder(string $orderId): array
    {
        return $this->request('GET', '/orders/'.rawurlencode($orderId));
    }

    /**
     * @param  array<string,scalar>  $query  type, startTime, endTime, maxResults, token
     * @return array<string,mixed>
     */
    public function listVoidedPurchases(array $query = []): array
    {
        return $this->request('GET', '/purchases/voidedpurchases', $query);
    }

    /**
     * @param  array<string,mixed>  $body
     * @return array<string,mixed>
     */
    public function createExternalTransaction(string $externalTransactionId, array $body): array
    {
        return $this->request('POST', '/externalTransactions', ['externalTransactionId' => $externalTransactionId], $body);
    }

    /** @return array<string,mixed> */
    public function getExternalTransaction(string $externalTransactionId): array
    {
        return $this->request('GET', '/externalTransactions/'.rawurlencode($externalTransactionId));
    }

    /**
     * @param  array<string,mixed>  $query
     * @param  array<string,mixed>|null  $body
     * @return array<string,mixed>
     */
    private function request(string $method, #[\SensitiveParameter] string $path, array $query = [], ?array $body = null): array
    {
        $url = $this->baseUrl().'/applications/'.rawurlencode(trim((string) config('services.google_play.package_name', ''))).$path;
        if ($query !== []) {
            $url .= '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        try {
            try {
                $bearer = $this->tokens->token();
            } catch (Throwable $exception) {
                if (! $exception instanceof ConnectionException) {
                    // Unreadable or invalid service account file, invalid_grant and the like: an operator problem, one open alert.
                    PlayAlerts::raiseOnce(PlayAlerts::API_AUTH);
                }

                throw $exception;
            }
            $pending = Http::withToken($bearer)
                ->acceptJson()
                ->timeout((int) config('services.google_play.timeout', 15));
            $response = $method === 'GET'
                ? $pending->get($url)
                : $pending->send($method, $url, $body === null ? [] : ['json' => $body]);
        } catch (Throwable $exception) {
            // Message is dropped on purpose: a connection error text can embed the request URL (and so the purchase token).
            throw new GooglePlayApiException(null, '', $exception instanceof ConnectionException ? 'network' : 'client_error');
        }

        if ($response->successful()) {
            $decoded = $response->json();

            return is_array($decoded) ? $decoded : [];
        }

        if ($response->status() === 401) {
            $this->tokens->forget(); // Expired or revoked bearer: the next call fetches a new one.
        }

        $failure = $this->failure($response);
        if ($failure->isAuthFailure()) {
            PlayAlerts::raiseOnce(PlayAlerts::API_AUTH); // Operator problem (credentials or permissions), one open alert at a time.
        }

        throw $failure;
    }

    private function failure(Response $response): GooglePlayApiException
    {
        $status = $response->status();
        $google = $response->json('error.status');
        $google = is_string($google) && preg_match('/^[A-Z_]{1,64}$/', $google) === 1 ? $google : '';

        return new GooglePlayApiException($status, $google, $google !== '' ? $google : 'http_'.$status);
    }

    private function baseUrl(): string
    {
        $base = trim((string) config('services.google_play.base_url', ''));

        return rtrim($base !== '' ? $base : self::DEFAULT_BASE_URL, '/');
    }
}
