<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\AccountsAnalytics;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

final class RazorpayTransactionsTest extends RazorpayTestCase
{
    private const RANGE = 'preset=custom&from=2026-12-01&to=2026-12-17';

    private function url(string $extra = '', string $range = self::RANGE): string
    {
        return '/admin/accounts-analytics/razorpay/transactions?'.$range.($extra === '' ? '' : '&'.$extra);
    }

    /** @return list<array<string, string>> */
    private function paymentQueries(): array
    {
        $queries = [];
        foreach (Http::recorded() as [$request]) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $queries[] = $query;
        }

        return $queries;
    }

    /** @return list<array<string, mixed>> */
    private function manyPayments(int $count): array
    {
        $payments = [];
        for ($i = 1; $i <= $count; $i++) {
            $payments[] = $this->payment('pay_N'.$i, '2026-12-10 10:00:00', 'captured', 1000 + $i);
        }

        return $payments;
    }

    public function test_the_response_matches_the_frontend_contract_and_masks_contact_details(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);
        $this->fakeRazorpay([
            $this->payment('pay_A1', '2026-12-10 10:00:00', 'captured', 10000, 'upi', ['fee' => 236, 'tax' => 36]),
            $this->payment('pay_F1', '2026-12-11 10:00:00', 'failed', 700, 'card'),
        ]);

        $response = $this->getJson($this->url());

        $response->assertOk()->assertJsonStructure([
            'data' => [['id', 'orderId', 'createdAt', 'amountPaise', 'currency', 'status', 'method', 'captured', 'amountRefundedPaise', 'refundStatus', 'feePaise', 'taxPaise', 'errorCode', 'errorDescription', 'emailMasked', 'contactMasked', 'customer', 'localPurchase']],
            'meta' => ['current_page', 'per_page', 'total', 'last_page', 'from', 'to'],
            'source', 'mode', 'fetchedAt', 'cachedUntil', 'truncated', 'cap', 'range' => ['from', 'to', 'timezone'],
        ]);
        $this->assertSame(['razorpay_api', 'test', false, 1000, ['from' => '2026-12-01', 'to' => '2026-12-17', 'timezone' => 'Asia/Kolkata']], [
            $response->json('source'), $response->json('mode'), $response->json('truncated'), $response->json('cap'), $response->json('range'),
        ]);
        // Newest first.
        $this->assertSame(['pay_F1', 'pay_A1'], array_column($response->json('data'), 'id'));
        $row = $response->json('data.1');
        $this->assertSame(['order_A1', 10000, 'INR', 'captured', 'upi', true, 236, 36, null, null], [
            $row['orderId'], $row['amountPaise'], $row['currency'], $row['status'], $row['method'], $row['captured'], $row['feePaise'], $row['taxPaise'], $row['customer'], $row['localPurchase'],
        ]);
        $failed = $response->json('data.0');
        $this->assertSame(['BAD_REQUEST_ERROR', 'Payment failed', null], [$failed['errorCode'], $failed['errorDescription'], $failed['feePaise']]);
        $this->assertSame(['j***@example.com', '••••••••3210'], [$row['emailMasked'], $row['contactMasked']]);
        $this->assertSame([1, 25, 2, 1, 1, 2], [
            $response->json('meta.current_page'), $response->json('meta.per_page'), $response->json('meta.total'), $response->json('meta.last_page'), $response->json('meta.from'), $response->json('meta.to'),
        ]);
        $this->assertEquals(300, CarbonImmutable::parse($response->json('fetchedAt'))->diffInSeconds(CarbonImmutable::parse($response->json('cachedUntil'))));

        $content = (string) $response->getContent();
        foreach (['jane.doe', '9876543210', self::SECRET, 'rzp_test_abc123'] as $secret) {
            $this->assertStringNotContainsString($secret, $content);
        }
        $this->assertOnlyReadRequests();
        $this->assertNoWriteRequests();
    }

    public function test_the_cache_holds_only_masked_rows(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);
        $this->fakeRazorpay([$this->payment('pay_A1', '2026-12-10 10:00:00')]);

        $this->getJson($this->url())->assertOk();

        $cached = serialize(Cache::get('accounts-analytics:rzp-tx:test:2026-12-01:2026-12-17'));
        $this->assertStringContainsString('pay_A1', $cached);
        $this->assertStringNotContainsString('jane.doe', $cached);
        $this->assertStringNotContainsString('9876543210', $cached);
    }

    public function test_the_second_request_is_served_from_the_cache_without_calling_razorpay(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);
        $this->fakeRazorpay($this->manyPayments(30));

        $this->getJson($this->url())->assertOk();
        Http::assertSentCount(1);

        $this->getJson($this->url())->assertOk();
        // Another page and other filters re-use the same cached range too.
        $this->getJson($this->url('page=2&per_page=25&status=captured&search=pay_N1'))->assertOk();
        Http::assertSentCount(1);

        // A different range is a different cache entry.
        $this->getJson($this->url('', 'preset=custom&from=2026-12-02&to=2026-12-17'))->assertOk();
        Http::assertSentCount(2);

        // After the 5 minutes the cache expires and Razorpay is asked again.
        $this->travel(301)->seconds();
        $this->getJson($this->url())->assertOk();
        Http::assertSentCount(3);
    }

    public function test_it_pages_through_razorpay_with_count_and_skip_and_paginates_locally(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);
        $this->fakeRazorpay($this->manyPayments(120));

        $response = $this->getJson($this->url('page=3&per_page=50'));

        $response->assertOk();
        $this->assertCount(20, $response->json('data'));
        $this->assertSame([3, 50, 120, 3, 101, 120], [
            $response->json('meta.current_page'), $response->json('meta.per_page'), $response->json('meta.total'), $response->json('meta.last_page'), $response->json('meta.from'), $response->json('meta.to'),
        ]);
        $this->assertFalse($response->json('truncated'));
        $paging = array_map(fn (array $q): array => [$q['skip'], $q['count']], $this->paymentQueries());
        $this->assertSame([['0', '100'], ['100', '100']], $paging);
        // The request window is the IST range, midnight to 23:59:59.
        $this->assertSame([$this->ist('2026-12-01 00:00:00'), $this->ist('2026-12-17 23:59:59')], [(int) $this->paymentQueries()[0]['from'], (int) $this->paymentQueries()[0]['to']]);
    }

    public function test_it_stops_at_the_cap_and_says_the_list_is_truncated(): void
    {
        config(['accounts_analytics.razorpay.transactions_cap' => 150]);
        $this->loginWithPermissions(['accounts_analytics.view']);
        $this->fakeRazorpay($this->manyPayments(200));

        $response = $this->getJson($this->url());

        $response->assertOk();
        $this->assertSame([150, true, 150], [$response->json('meta.total'), $response->json('truncated'), $response->json('cap')]);
        $paging = array_map(fn (array $q): array => [$q['skip'], $q['count']], $this->paymentQueries());
        $this->assertSame([['0', '100'], ['100', '50']], $paging);
    }

    public function test_the_default_cap_is_1000_rows_in_at_most_10_calls(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);
        $this->fakeRazorpay($this->manyPayments(1200));

        $response = $this->getJson($this->url());

        $this->assertSame([1000, true], [$response->json('meta.total'), $response->json('truncated')]);
        Http::assertSentCount(10);
    }

    public function test_filters_apply_to_the_cached_rows(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);
        $this->fakeRazorpay([
            $this->payment('pay_A1', '2026-12-10 10:00:00', 'captured', 10000, 'upi'),
            $this->payment('pay_B2', '2026-12-10 11:00:00', 'failed', 500, 'card'),
            $this->payment('pay_C3', '2026-12-10 12:00:00', 'captured', 25000, 'card'),
            $this->payment('pay_D4', '2026-12-10 13:00:00', 'authorized', 3000, 'wallet'),
            $this->payment('pay_E5', '2026-12-10 14:00:00', 'captured', 700, 'cardless_emi'),
        ]);
        $ids = fn (string $query): array => array_column($this->getJson($this->url($query))->assertOk()->json('data'), 'id');

        $this->assertEqualsCanonicalizing(['pay_B2'], $ids('status=failed'));
        $this->assertEqualsCanonicalizing(['pay_B2', 'pay_C3'], $ids('method=card'));
        $this->assertEqualsCanonicalizing(['pay_E5'], $ids('method=other'));
        $this->assertEqualsCanonicalizing(['pay_A1', 'pay_D4'], $ids('min_amount=1000&max_amount=10000'));
        $this->assertEqualsCanonicalizing(['pay_C3'], $ids('search=pay_c3'));
        $this->assertEqualsCanonicalizing(['pay_A1'], $ids('search=order_A'));
        $this->assertCount(5, $ids('search=pay_'));
        $this->assertSame([], $ids('search=nope'));
        Http::assertSentCount(1);
    }

    public function test_the_member_and_local_purchase_are_joined_by_permission(): void
    {
        $member = $this->member('Asha Member');
        $purchase = $this->purchase($member, ['provider_payment_id' => 'pay_A1', 'status' => 'paid']);
        $this->fakeRazorpay([$this->payment('pay_A1', '2026-12-10 10:00:00'), $this->payment('pay_Z9', '2026-12-10 11:00:00')]);

        $this->loginWithPermissions(['accounts_analytics.view', 'users.view', 'payments.view']);
        $both = $this->getJson($this->url())->assertOk()->json('data');
        $linked = collect($both)->firstWhere('id', 'pay_A1');
        $this->assertSame(['userId' => $member->id, 'name' => 'Asha Member', 'publicId' => $member->public_id], $linked['customer']);
        $this->assertSame(['id' => $purchase->id, 'status' => 'paid'], $linked['localPurchase']);
        $unlinked = collect($both)->firstWhere('id', 'pay_Z9');
        $this->assertSame([null, null], [$unlinked['customer'], $unlinked['localPurchase']]);
    }

    public function test_without_users_view_the_name_is_hidden_and_without_payments_view_the_purchase_is_hidden(): void
    {
        $member = $this->member('Asha Member');
        $this->purchase($member, ['provider_payment_id' => 'pay_A1', 'status' => 'paid']);
        $this->fakeRazorpay([$this->payment('pay_A1', '2026-12-10 10:00:00')]);

        $this->loginWithPermissions(['accounts_analytics.view']);
        $row = $this->getJson($this->url())->assertOk()->json('data.0');

        $this->assertSame([null, null], [$row['customer'], $row['localPurchase']]);
        $this->assertStringNotContainsString('Asha', (string) json_encode($row));
    }

    public function test_payments_view_alone_shows_the_purchase_but_not_the_member(): void
    {
        $member = $this->member('Asha Member');
        $purchase = $this->purchase($member, ['provider_payment_id' => 'pay_A1', 'status' => 'paid']);
        $this->fakeRazorpay([$this->payment('pay_A1', '2026-12-10 10:00:00')]);

        $this->loginWithPermissions(['accounts_analytics.view', 'payments.view']);
        $row = $this->getJson($this->url())->assertOk()->json('data.0');

        $this->assertNull($row['customer']);
        $this->assertSame(['id' => $purchase->id, 'status' => 'paid'], $row['localPurchase']);
    }

    /** @return array<string, array{string, string}> */
    public static function invalidQueries(): array
    {
        return [
            '32 day range' => ['preset=custom&from=2026-11-16&to=2026-12-17', 'to'],
            'long preset' => ['preset=this_year', 'preset'],
            'range in the future' => ['preset=custom&from=2026-12-10&to=2026-12-18', 'to'],
            'to before from' => ['preset=custom&from=2026-12-10&to=2026-12-01', 'to'],
            'custom without dates' => ['preset=custom', 'from'],
            'bad date format' => ['preset=custom&from=17-12-2026&to=2026-12-17', 'from'],
            'before 2020' => ['preset=custom&from=2019-12-30&to=2019-12-31', 'from'],
            'unknown status' => ['preset=last_7_days&status=bogus', 'status'],
            'unknown method' => ['preset=last_7_days&method=crypto', 'method'],
            'negative amount' => ['preset=last_7_days&min_amount=-1', 'min_amount'],
            'amount not integer' => ['preset=last_7_days&max_amount=10.5', 'max_amount'],
            'max below min' => ['preset=last_7_days&min_amount=500&max_amount=100', 'max_amount'],
            'search with spaces' => ['preset=last_7_days&search=a+b', 'search'],
            'search too long' => ['preset=last_7_days&search='.'a1234567890123456789012345678901234567890', 'search'],
            'bad page' => ['preset=last_7_days&page=0', 'page'],
            'bad per page' => ['preset=last_7_days&per_page=7', 'per_page'],
        ];
    }

    #[DataProvider('invalidQueries')]
    public function test_invalid_filters_return_422_without_calling_razorpay(string $query, string $errorKey): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);
        Http::fake();

        $response = $this->getJson('/admin/accounts-analytics/razorpay/transactions?'.$query);

        $response->assertStatus(422)->assertJsonValidationErrors([$errorKey]);
        Http::assertNothingSent();
    }

    public function test_exactly_31_days_and_the_presets_within_the_limit_are_accepted(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);
        $this->fakeRazorpay();

        $this->getJson($this->url('', 'preset=custom&from=2026-11-17&to=2026-12-17'))->assertOk()->assertJsonPath('range.from', '2026-11-17');
        $this->getJson($this->url('', 'preset=last_30_days'))->assertOk()->assertJsonPath('range.from', '2026-11-18');
        $this->getJson($this->url('', 'preset=today'))->assertOk()->assertJsonPath('range.to', '2026-12-17');
    }

    public function test_it_answers_503_when_razorpay_is_not_configured_and_sends_nothing(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);
        Http::fake();
        config(['services.razorpay.key_id' => '', 'services.razorpay.key_secret' => '']);

        $response = $this->getJson($this->url());

        $response->assertStatus(503)->assertJsonPath('code', 'not_configured')->assertJsonStructure(['message', 'code']);
        $this->assertStringNotContainsString(self::SECRET, (string) $response->getContent());
        Http::assertNothingSent();
    }

    /** @return array<string, array{int, string}> */
    public static function providerFailures(): array
    {
        return [
            'rate limited' => [429, 'rate_limited'],
            'bad credentials' => [401, 'auth_failed'],
            'server error' => [500, 'provider_error'],
            'rejected' => [400, 'provider_error'],
        ];
    }

    #[DataProvider('providerFailures')]
    public function test_provider_failures_return_503_with_a_code_and_no_secret(int $status, string $code): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);
        Http::fake(['*' => Http::response(['error' => ['description' => 'key rzp_test_abc123 secret '.self::SECRET]], $status)]);

        $response = $this->getJson($this->url());

        $response->assertStatus(503)->assertJsonPath('code', $code);
        foreach ([self::SECRET, 'rzp_test_abc123', 'razorpay.test'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $response->getContent());
        }
        $this->assertNull(Cache::get('accounts-analytics:rzp-tx:test:2026-12-01:2026-12-17'), 'A failure must not be cached.');
    }

    public function test_live_fetches_are_rate_limited_across_all_admins_but_cached_ranges_still_load(): void
    {
        config(['accounts_analytics.razorpay.transactions_live_per_minute' => 2]);
        $this->loginWithPermissions(['accounts_analytics.view']);
        $this->fakeRazorpay($this->manyPayments(3));

        $this->getJson($this->url('', 'preset=custom&from=2026-12-01&to=2026-12-17'))->assertOk();
        $this->getJson($this->url('', 'preset=custom&from=2026-12-02&to=2026-12-17'))->assertOk();
        Http::assertSentCount(2);

        $limited = $this->getJson($this->url('', 'preset=custom&from=2026-12-03&to=2026-12-17'));
        $limited->assertStatus(503)->assertJsonPath('code', 'rate_limited');
        Http::assertSentCount(2);
        $this->assertNull(Cache::get('accounts-analytics:rzp-tx:test:2026-12-03:2026-12-17'));

        // A cached range needs no live fetch, so it is not limited; a minute later new fetches work again.
        $this->getJson($this->url('', 'preset=custom&from=2026-12-01&to=2026-12-17'))->assertOk();
        Http::assertSentCount(2);
        $this->travel(61)->seconds();
        $this->getJson($this->url('', 'preset=custom&from=2026-12-03&to=2026-12-17'))->assertOk();
        Http::assertSentCount(3);
    }

    public function test_an_unreachable_provider_returns_503(): void
    {
        $this->loginWithPermissions(['accounts_analytics.view']);
        Http::fake(fn () => throw new ConnectionException('cURL error 28 for https://api.razorpay.test with '.self::SECRET));

        $response = $this->getJson($this->url());

        $response->assertStatus(503)->assertJsonPath('code', 'unreachable');
        $this->assertStringNotContainsString(self::SECRET, (string) $response->getContent());
    }

    public function test_the_view_permission_is_required(): void
    {
        Http::fake();
        $this->loginWithPermissions(['payments.view']);

        $this->getJson($this->url())->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_a_guest_is_not_served(): void
    {
        Http::fake();

        $this->getJson($this->url())->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_the_route_exists_under_the_documented_name(): void
    {
        $this->assertSame('/admin/accounts-analytics/razorpay/transactions', route('admin.accounts-analytics.razorpay.transactions', [], false));
    }
}
