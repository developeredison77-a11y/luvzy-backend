<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\CoinPurchase;
use App\Models\User;
use App\Services\Payments\GooglePlay\GooglePlayIdentity;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Canned Google Play Developer API answers (productsv2, orders, consume) for Http::fake. Change the public properties
 * between calls to script a sequence: an int is an HTTP error status, an array is a 200 body.
 */
final class FakeGooglePlay
{
    /** @var array<string,mixed>|int */
    public array|int $product = [];

    /** @var array<string,mixed>|int */
    public array|int $order = [];

    public int $consumeStatus = 200;

    public int $productCalls = 0;

    public int $orderCalls = 0;

    public int $consumeCalls = 0;

    /** @var array<string,array<string,mixed>|int> voidedpurchases answers keyed by `pageSelection.token` ('' for the first page). */
    public array $voidedPages = [];

    /** @var list<array<string,string>> Decoded query of every voidedpurchases call. */
    public array $voidedQueries = [];

    /** @var list<string> */
    public array $consumedProducts = [];

    /** @var array<string,mixed>|int externalTransactions.create answer: an int is an HTTP error status. */
    public array|int $externalCreate = [];

    /** @var array<string,mixed>|int externalTransactions.get answer. */
    public array|int $externalGet = [];

    /** @var list<array{id: string, body: array<string,mixed>}> Every createexternaltransaction call. */
    public array $externalCreates = [];

    public int $externalGetCalls = 0;

    /** @var array<string,\Closure> One-shot hooks run at the start of the matching fake endpoint (keys: product, order, consume, voided, externalCreate). They model another process acting while a call is in flight; each hook is removed before it runs. */
    public array $hooks = [];

    /**
     * A productsv2 body for a PURCHASED, untested, quantity 1 purchase of the row's product.
     *
     * @param  array<string,mixed>  $overrides  Top-level keys replace the defaults (productLineItem is replaced whole).
     * @return array<string,mixed>
     */
    public static function purchase(User $user, CoinPurchase $row, array $overrides = []): array
    {
        return array_replace([
            'kind' => 'androidpublisher#productPurchaseV2',
            'orderId' => 'GPA.3333-4444-5555-66666',
            'obfuscatedExternalAccountId' => GooglePlayIdentity::accountId($user),
            'obfuscatedExternalProfileId' => GooglePlayIdentity::profileId($row),
            'purchaseStateContext' => ['purchaseState' => 'PURCHASED'],
            'productLineItem' => [[
                'productId' => GooglePlayIdentity::productIdFor((string) $row->package_code),
                'productOfferDetails' => ['quantity' => 1, 'consumptionState' => 'CONSUMPTION_STATE_YET_TO_BE_CONSUMED'],
            ]],
        ], $overrides);
    }

    /** @return array<string,mixed> An orders.get body whose total is $units whole units plus $nanos. */
    public static function orderTotal(string $units, int $nanos = 0, string $currency = 'INR'): array
    {
        return ['orderId' => 'GPA.3333-4444-5555-66666', 'state' => 'PROCESSED', 'total' => ['currencyCode' => $currency, 'units' => $units, 'nanos' => $nanos]];
    }

    private function fire(string $name): void
    {
        $hook = $this->hooks[$name] ?? null;
        unset($this->hooks[$name]);
        if ($hook !== null) {
            $hook();
        }
    }

    public function register(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            '*:consume' => function (Request $request) {
                $this->fire('consume');
                $this->consumeCalls++;
                if (preg_match('#/products/([^/]+)/tokens/#', $request->url(), $match) === 1) {
                    $this->consumedProducts[] = rawurldecode($match[1]);
                }

                return $this->consumeStatus === 200 ? Http::response('', 200) : Http::response(['error' => ['status' => 'INTERNAL']], $this->consumeStatus);
            },
            '*/externalTransactions*' => function (Request $request) {
                if ($request->method() === 'POST') {
                    $this->fire('externalCreate');
                    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                    $this->externalCreates[] = ['id' => (string) ($query['externalTransactionId'] ?? ''), 'body' => (array) $request->data()];
                    $answer = $this->externalCreate;
                } else {
                    $this->externalGetCalls++;
                    $answer = $this->externalGet;
                }

                return is_int($answer) ? Http::response(['error' => ['status' => $answer === 409 ? 'ALREADY_EXISTS' : 'INTERNAL']], $answer) : Http::response($answer, 200);
            },
            '*/purchases/voidedpurchases*' => function (Request $request) {
                $this->fire('voided');
                $query = [];
                foreach (explode('&', (string) parse_url($request->url(), PHP_URL_QUERY)) as $pair) {
                    [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
                    if ($key !== '') {
                        $query[rawurldecode($key)] = rawurldecode($value);
                    }
                }
                $this->voidedQueries[] = $query;
                $page = $this->voidedPages[$query['pageSelection.token'] ?? ''] ?? [];

                return is_int($page) ? Http::response(['error' => ['status' => 'INTERNAL']], $page) : Http::response($page, 200);
            },
            '*/purchases/productsv2/tokens/*' => function () {
                $this->fire('product');
                $this->productCalls++;

                return is_int($this->product) ? Http::response(['error' => ['status' => 'INTERNAL']], $this->product) : Http::response($this->product, 200);
            },
            '*/orders/*' => function () {
                $this->fire('order');
                $this->orderCalls++;

                return is_int($this->order) ? Http::response(['error' => ['status' => 'NOT_FOUND']], $this->order) : Http::response($this->order, 200);
            },
        ]);
    }
}
