<?php

declare(strict_types=1);

namespace Tests\Feature\GooglePlay;

use App\Models\PaymentAlert;
use App\Services\Payments\GooglePlay\Contracts\PlayAccessTokenProvider;
use App\Services\Payments\GooglePlay\GooglePlayAccessTokenProvider;
use App\Services\Payments\GooglePlay\GooglePlayApiException;
use App\Services\Payments\GooglePlay\GooglePlayClient;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class GooglePlayClientTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://androidpublisher.googleapis.com/androidpublisher/v3/applications/in.luvzy.app';

    private const SECRET_TOKEN = 'SECRET.purchase/token+1';

    private object $tokens;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.google_play.package_name' => 'in.luvzy.app',
            'services.google_play.base_url' => 'https://androidpublisher.googleapis.com/androidpublisher/v3',
            'services.google_play.timeout' => 15,
            'services.google_play.billing_enabled' => true,
        ]);
        Http::preventStrayRequests();
        $this->tokens = new class implements PlayAccessTokenProvider
        {
            public int $forgotten = 0;

            public function token(): string
            {
                return 'bearer-abc';
            }

            public function forget(): void
            {
                $this->forgotten++;
            }
        };
        $this->app->instance(PlayAccessTokenProvider::class, $this->tokens);
        $this->app->forgetInstance(GooglePlayClient::class);
    }

    private function client(): GooglePlayClient
    {
        return $this->app->make(GooglePlayClient::class);
    }

    public function test_get_product_purchase_url_method_and_decode(): void
    {
        Http::fake(['*' => Http::response(['orderId' => 'GPA.1'], 200)]);

        $this->assertSame(['orderId' => 'GPA.1'], $this->client()->getProductPurchase(self::SECRET_TOKEN));

        Http::assertSent(fn (Request $r) => $r->method() === 'GET'
            && $r->url() === self::BASE.'/purchases/productsv2/tokens/'.rawurlencode(self::SECRET_TOKEN)
            && $r->hasHeader('Authorization', 'Bearer bearer-abc'));
    }

    public function test_consume_product_url_and_method(): void
    {
        Http::fake(['*' => Http::response('', 204)]);

        $this->assertSame([], $this->client()->consumeProduct('coins_pack_1', 'tok/en'));

        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r->url() === self::BASE.'/purchases/products/coins_pack_1/tokens/tok%2Fen:consume');
    }

    public function test_get_order_url(): void
    {
        Http::fake(['*' => Http::response(['orderId' => 'GPA.1'], 200)]);

        $this->client()->getOrder('GPA.1234-5678');

        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->url() === self::BASE.'/orders/GPA.1234-5678');
    }

    public function test_list_voided_purchases_query(): void
    {
        Http::fake(['*' => Http::response(['voidedPurchases' => []], 200)]);

        $this->assertSame(['voidedPurchases' => []], $this->client()->listVoidedPurchases(['type' => 0, 'startTime' => 1700000000000, 'token' => 'next']));

        Http::assertSent(fn (Request $r) => $r->method() === 'GET'
            && $r->url() === self::BASE.'/purchases/voidedpurchases?type=0&startTime=1700000000000&token=next');
    }

    public function test_create_external_transaction_url_and_body(): void
    {
        Http::fake(['*' => Http::response(['externalTransactionId' => 'lvz_cp_9'], 200)]);

        $this->client()->createExternalTransaction('lvz_cp_9', ['originalPreTaxAmount' => ['priceMicros' => '1000000', 'currency' => 'INR']]);

        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r->url() === self::BASE.'/externalTransactions?externalTransactionId=lvz_cp_9'
            && $r->data() === ['originalPreTaxAmount' => ['priceMicros' => '1000000', 'currency' => 'INR']]);
    }

    public function test_get_external_transaction_url(): void
    {
        Http::fake(['*' => Http::response(['externalTransactionId' => 'lvz_cp_9'], 200)]);

        $this->client()->getExternalTransaction('lvz_cp_9');

        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->url() === self::BASE.'/externalTransactions/lvz_cp_9');
    }

    /** @return array<string,array{0:int,1:string,2:string}> */
    public static function errorProvider(): array
    {
        return [
            'not found' => [404, 'NOT_FOUND', 'NOT_FOUND'],
            'conflict' => [409, 'ABORTED', 'ABORTED'],
            'server' => [500, 'INTERNAL', 'INTERNAL'],
            'no google status' => [503, '', 'http_503'],
        ];
    }

    #[DataProvider('errorProvider')]
    public function test_error_responses_map_to_exception_without_secrets(int $status, string $googleStatus, string $code): void
    {
        $body = ['error' => ['code' => $status, 'message' => 'bad '.self::SECRET_TOKEN, 'status' => $googleStatus]];
        Http::fake(['*' => Http::response($body, $status)]);

        try {
            $this->client()->getProductPurchase(self::SECRET_TOKEN);
            $this->fail('Expected GooglePlayApiException.');
        } catch (GooglePlayApiException $e) {
            $this->assertSame($status, $e->httpStatus);
            $this->assertSame($googleStatus, $e->googleStatus);
            $this->assertSame($code, $e->errorCode);
            $this->assertStringNotContainsString('SECRET', $e->getMessage());
            $this->assertStringNotContainsString('SECRET', (string) $e);
        }
    }

    public function test_status_helpers(): void
    {
        Http::fake(['*' => Http::response([], 404)]);
        try {
            $this->client()->getOrder('x');
        } catch (GooglePlayApiException $e) {
            $this->assertTrue($e->isNotFound());
            $this->assertFalse($e->isRetryable());
        }
    }

    public function test_connection_failure_maps_to_network_exception_without_url(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28 for https://x/'.self::SECRET_TOKEN));

        try {
            $this->client()->getProductPurchase(self::SECRET_TOKEN);
            $this->fail('Expected GooglePlayApiException.');
        } catch (GooglePlayApiException $e) {
            $this->assertNull($e->httpStatus);
            $this->assertSame('network', $e->errorCode);
            $this->assertTrue($e->isRetryable());
            $this->assertStringNotContainsString('SECRET', $e->getMessage());
        }
    }

    public function test_401_forgets_cached_token(): void
    {
        Http::fake(['*' => Http::response(['error' => ['status' => 'UNAUTHENTICATED']], 401)]);

        try {
            $this->client()->getOrder('x');
            $this->fail('Expected GooglePlayApiException.');
        } catch (GooglePlayApiException $e) {
            $this->assertSame(401, $e->httpStatus);
        }
        $this->assertSame(1, $this->tokens->forgotten);
    }

    public function test_token_provider_failure_maps_to_exception(): void
    {
        $this->app->instance(PlayAccessTokenProvider::class, new class implements PlayAccessTokenProvider
        {
            public function token(): string
            {
                throw new RuntimeException('credentials at /secret/path');
            }

            public function forget(): void {}
        });
        $this->app->forgetInstance(GooglePlayClient::class);
        Http::fake();

        try {
            $this->client()->getOrder('x');
            $this->fail('Expected GooglePlayApiException.');
        } catch (GooglePlayApiException $e) {
            $this->assertStringNotContainsString('/secret', $e->getMessage());
        }
        Http::assertNothingSent();
        $this->assertSame(1, PaymentAlert::query()->where('rule', 'play_api_auth')->count());
    }

    public function test_token_failures_raise_one_auth_alert_but_a_connection_error_does_not(): void
    {
        $this->app->instance(PlayAccessTokenProvider::class, new class implements PlayAccessTokenProvider
        {
            public function token(): string
            {
                throw new RuntimeException('invalid_grant');
            }

            public function forget(): void {}
        });
        $this->app->forgetInstance(GooglePlayClient::class);
        Http::fake();

        for ($i = 0; $i < 3; $i++) {
            try {
                $this->client()->getOrder('x');
                $this->fail('Expected GooglePlayApiException.');
            } catch (GooglePlayApiException) {
            }
        }
        $this->assertSame(1, PaymentAlert::query()->where('rule', 'play_api_auth')->count());

        PaymentAlert::query()->delete();
        $this->app->instance(PlayAccessTokenProvider::class, new class implements PlayAccessTokenProvider
        {
            public function token(): string
            {
                throw new ConnectionException('cURL error 6');
            }

            public function forget(): void {}
        });
        $this->app->forgetInstance(GooglePlayClient::class);
        try {
            $this->client()->getOrder('x');
            $this->fail('Expected GooglePlayApiException.');
        } catch (GooglePlayApiException $e) {
            $this->assertSame('network', $e->errorCode);
        }
        $this->assertSame(0, PaymentAlert::query()->count());
    }

    public function test_token_provider_reuses_cache_and_forgets(): void
    {
        $cache = new Repository(new ArrayStore);
        $provider = new GooglePlayAccessTokenProvider($cache, null);
        $cache->put(GooglePlayAccessTokenProvider::CACHE_KEY, 'cached-token', 600);

        $this->assertSame('cached-token', $provider->token());
        $this->assertSame('cached-token', $provider->token());

        $provider->forget();
        $this->assertNull($cache->get(GooglePlayAccessTokenProvider::CACHE_KEY));
        $this->assertNotSame('fcm:access-token', GooglePlayAccessTokenProvider::CACHE_KEY);

        $this->expectException(RuntimeException::class);
        $provider->token();
    }

    public function test_has_credentials_ignores_the_billing_switch(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'gp');
        file_put_contents($file, '{}');
        try {
            config(['services.google_play.service_account_json' => $file, 'services.google_play.package_name' => 'in.luvzy.app', 'services.google_play.billing_enabled' => false]);
            $this->assertTrue($this->client()->hasCredentials());
            $this->assertFalse($this->client()->isConfigured());

            config(['services.google_play.package_name' => '']);
            $this->assertFalse($this->client()->hasCredentials());
        } finally {
            @unlink($file);
        }
    }

    public function test_is_configured_matrix(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'gp');
        file_put_contents($file, '{}');
        try {
            config(['services.google_play.service_account_json' => $file]);
            $this->assertTrue($this->client()->isConfigured());

            config(['services.google_play.billing_enabled' => false]);
            $this->assertFalse($this->client()->isConfigured());

            config(['services.google_play.billing_enabled' => true, 'services.google_play.package_name' => '  ']);
            $this->assertFalse($this->client()->isConfigured());

            config(['services.google_play.package_name' => 'in.luvzy.app', 'services.google_play.service_account_json' => $file.'.missing']);
            $this->assertFalse($this->client()->isConfigured());

            config(['services.google_play.service_account_json' => null]);
            $this->assertFalse($this->client()->isConfigured());
        } finally {
            @unlink($file);
        }
    }
}
