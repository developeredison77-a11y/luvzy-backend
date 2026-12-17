<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\AccountsAnalytics;

use App\Services\Admin\AccountsAnalytics\ProviderRegistry;
use App\Services\Admin\AccountsAnalytics\Razorpay\RazorpayAnalyticsProvider;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Shared setup: Razorpay in test mode on a fake host, "now" fixed at 2026-12-17 12:00 IST. Never touches the network. */
abstract class RazorpayTestCase extends AccountsAnalyticsTestCase
{
    protected const SECRET = 'rzp_secret_value_for_tests';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-17 12:00:00', 'Asia/Kolkata'));
        config([
            'accounts_analytics.providers' => ['razorpay' => RazorpayAnalyticsProvider::class],
            'services.razorpay.key_id' => 'rzp_test_abc123',
            'services.razorpay.key_secret' => self::SECRET,
            'services.razorpay.mode' => 'test',
            'services.razorpay.currency' => 'INR',
            'services.razorpay.base_url' => 'https://api.razorpay.test/v1',
        ]);
        app()->forgetInstance(ProviderRegistry::class);
        app()->forgetInstance(RazorpayAnalyticsProvider::class);
    }

    protected function ist(string $dateTime): int
    {
        return CarbonImmutable::parse($dateTime, 'Asia/Kolkata')->timestamp;
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    protected function payment(string $id, string $at, string $status = 'captured', int $amount = 10000, string $method = 'upi', array $extra = []): array
    {
        $captured = in_array($status, ['captured', 'refunded'], true);

        return $extra + [
            'id' => $id, 'entity' => 'payment', 'amount' => $amount, 'currency' => 'INR', 'status' => $status, 'method' => $method,
            'captured' => $captured, 'order_id' => 'order_'.substr($id, 4), 'amount_refunded' => 0, 'refund_status' => null,
            'fee' => $captured ? 236 : null, 'tax' => $captured ? 36 : null,
            'email' => 'jane.doe@example.com', 'contact' => '+919876543210',
            'error_code' => $status === 'failed' ? 'BAD_REQUEST_ERROR' : null, 'error_description' => $status === 'failed' ? 'Payment failed' : null,
            'created_at' => $this->ist($at),
        ];
    }

    /**
     * Fakes the three list endpoints with count/skip paging. Items are returned as given (the fake does not filter by
     * from/to), so a test can prove the provider buckets by created_at itself.
     *
     * @param  list<array<string, mixed>>  $payments
     * @param  list<array<string, mixed>>  $refunds
     * @param  list<array<string, mixed>>  $settlements
     */
    protected function fakeRazorpay(array $payments = [], array $refunds = [], array $settlements = []): void
    {
        Http::fake(function (Request $request) use ($payments, $refunds, $settlements) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $items = match (true) {
                str_ends_with($path, '/payments') => $payments,
                str_ends_with($path, '/refunds') => $refunds,
                str_ends_with($path, '/settlements') => $settlements,
                default => null,
            };
            if ($items === null) {
                return Http::response(['error' => ['code' => 'BAD_REQUEST_ERROR']], 404);
            }
            $slice = array_slice($items, (int) ($query['skip'] ?? 0), (int) ($query['count'] ?? 10));

            return Http::response(['entity' => 'collection', 'count' => count($slice), 'items' => $slice]);
        });
    }

    /** Every recorded request is a GET on a list endpoint: nothing can create an order, capture or refund. */
    protected function assertOnlyReadRequests(): void
    {
        $recorded = Http::recorded();
        $this->assertNotEmpty($recorded, 'No HTTP request was recorded.');
        foreach ($recorded as [$request]) {
            $this->assertSame('GET', $request->method(), 'A non-GET request was sent to '.$request->url());
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $this->assertMatchesRegularExpression('#^/v1/(payments|refunds|settlements)$#', $path);
        }
    }

    protected function assertNoWriteRequests(): void
    {
        Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
    }
}
