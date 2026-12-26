<?php

declare(strict_types=1);

namespace Tests\Feature\GooglePlay;

use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\PaymentAlert;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\GooglePlay\Contracts\PlayAccessTokenProvider;
use App\Services\Payments\GooglePlay\GooglePlayClient;
use App\Services\Payments\GooglePlay\GooglePlayVoidedPurchaseService;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeGooglePlay;
use Tests\TestCase;

final class SweepGooglePlayVoidedTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'SECRET.play/token+0001';

    private FakeGooglePlay $google;

    private int $seq = 0;

    private string $credentials = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->credentials = (string) tempnam(sys_get_temp_dir(), 'gpsa');
        config([
            'services.google_play.package_name' => 'in.luvzy.app',
            'services.google_play.base_url' => 'https://androidpublisher.googleapis.com/androidpublisher/v3',
            'services.google_play.billing_enabled' => true,
            'services.google_play.service_account_json' => $this->credentials,
        ]);
        $this->app->instance(PlayAccessTokenProvider::class, new class implements PlayAccessTokenProvider
        {
            public function token(): string
            {
                return 'bearer-abc';
            }

            public function forget(): void {}
        });
        $this->app->forgetInstance(GooglePlayClient::class);
        $this->google = new FakeGooglePlay;
        $this->google->register();
    }

    protected function tearDown(): void
    {
        if ($this->credentials !== '' && is_file($this->credentials)) {
            @unlink($this->credentials);
        }
        parent::tearDown();
    }

    public function test_a_voided_credited_purchase_is_clawed_back_once(): void
    {
        [$user, $row] = $this->creditedRow('GPA.1111-2222-3333-44444');
        $this->google->voidedPages[''] = ['voidedPurchases' => [$this->void(self::TOKEN, 'GPA.1111-2222-3333-44444')]];
        $ledgerBefore = WalletLedgerEntry::query()->count();

        $this->artisan('payments:sweep-google-play-voided')->assertSuccessful();

        $row->refresh();
        $this->assertSame(CoinPurchase::REFUNDED, $row->status);
        $this->assertSame(55, $row->coins_clawed_back);
        $this->assertSame(0, (int) app(MemberWalletService::class)->coinWallet($user)->balance_units);
        $this->assertSame(['gpv:GPA.1111-2222-3333-44444'], $row->applied_refund_ids);
        $this->assertSame($ledgerBefore + 1, WalletLedgerEntry::query()->count());

        $this->artisan('payments:sweep-google-play-voided')->assertSuccessful();

        $row->refresh();
        $this->assertSame(55, $row->coins_clawed_back);
        $this->assertSame($ledgerBefore + 1, WalletLedgerEntry::query()->count());
        $this->assertSame(['gpv:GPA.1111-2222-3333-44444'], $row->applied_refund_ids);
    }

    public function test_sweep_returns_counts_and_sends_the_window_params(): void
    {
        $this->creditedRow('GPA.1111-2222-3333-44444');
        $this->google->voidedPages[''] = ['voidedPurchases' => [$this->void(self::TOKEN, 'GPA.1111-2222-3333-44444')]];

        $first = $this->sweeper()->sweep(7);
        $second = $this->sweeper()->sweep(7);

        $this->assertSame(['seen' => 1, 'applied' => 1, 'deduped' => 0, 'unmatched' => 0, 'deferred' => 0, 'errors' => 0, 'api_failed' => false], $first);
        $this->assertSame(['seen' => 1, 'applied' => 0, 'deduped' => 1, 'unmatched' => 0, 'deferred' => 0, 'errors' => 0, 'api_failed' => false], $second);
        $query = $this->google->voidedQueries[0];
        $this->assertSame('0', $query['type']);
        $this->assertSame('1000', $query['pageSelection.maxResults']);
        $this->assertEqualsWithDelta(now()->subDays(7)->addMinutes(10)->getTimestampMs(), (int) $query['startTime'], 60000);
    }

    public function test_it_matches_by_order_id_when_the_token_hash_is_absent(): void
    {
        [, $row] = $this->creditedRow('GPA.5555-6666-7777-88888', withToken: false);
        $this->google->voidedPages[''] = ['voidedPurchases' => [$this->void('another-token', 'GPA.5555-6666-7777-88888')]];

        $counts = $this->sweeper()->sweep();

        $this->assertSame(1, $counts['applied']);
        $this->assertSame(CoinPurchase::REFUNDED, $row->refresh()->status);
    }

    public function test_a_void_for_an_unmatched_token_creates_nothing(): void
    {
        $this->creditedRow('GPA.1111-2222-3333-44444');
        $this->google->voidedPages[''] = ['voidedPurchases' => [$this->void('unknown-token', 'GPA.9999-9999-9999-99999')]];
        $rowsBefore = CoinPurchase::query()->count();

        $counts = $this->sweeper()->sweep();

        $this->assertSame(1, $counts['unmatched']);
        $this->assertSame(0, $counts['applied']);
        $this->assertSame($rowsBefore, CoinPurchase::query()->count());
        $this->assertSame(CoinPurchase::PAID, CoinPurchase::query()->first()->status);
    }

    public function test_a_void_for_an_uncredited_row_is_deferred(): void
    {
        $user = $this->member();
        $row = $this->playRow($user, CoinPurchase::PROCESSING, 'GPA.2222-3333-4444-55555');
        $row->forceFill(['play_purchase_token' => self::TOKEN, 'play_purchase_token_hash' => hash('sha256', self::TOKEN)])->save();
        $this->google->voidedPages[''] = ['voidedPurchases' => [$this->void(self::TOKEN, 'GPA.2222-3333-4444-55555')]];

        $counts = $this->sweeper()->sweep();

        $this->assertSame(1, $counts['deferred']);
        $this->assertSame(0, $counts['applied']);
        $row->refresh();
        $this->assertSame(CoinPurchase::PROCESSING, $row->status);
        $this->assertSame(0, $row->refunded_minor);
    }

    public function test_it_follows_pagination_with_the_page_selection_token(): void
    {
        $this->creditedRow('GPA.1111-2222-3333-44444');
        $this->google->voidedPages[''] = [
            'voidedPurchases' => [$this->void('unknown-1', 'GPA.A')],
            'tokenPagination' => ['nextPageToken' => 'page-two'],
        ];
        $this->google->voidedPages['page-two'] = ['voidedPurchases' => [$this->void(self::TOKEN, 'GPA.1111-2222-3333-44444')]];

        $counts = $this->sweeper()->sweep();

        $this->assertSame(2, $counts['seen']);
        $this->assertSame(1, $counts['applied']);
        $this->assertSame(1, $counts['unmatched']);
        $this->assertCount(2, $this->google->voidedQueries);
        $this->assertArrayNotHasKey('pageSelection.token', $this->google->voidedQueries[0]);
        $this->assertSame('page-two', $this->google->voidedQueries[1]['pageSelection.token']);
    }

    public function test_a_razorpay_row_with_the_same_payment_id_is_never_touched(): void
    {
        $user = $this->member();
        $row = $this->playRow($user, CoinPurchase::PAID, 'GPA.7777-7777-7777-77777');
        $row->forceFill(['provider' => 'razorpay'])->save();
        $this->google->voidedPages[''] = ['voidedPurchases' => [$this->void('unknown-token', 'GPA.7777-7777-7777-77777')]];

        $counts = $this->sweeper()->sweep();

        $this->assertSame(1, $counts['unmatched']);
        $row->refresh();
        $this->assertSame(CoinPurchase::PAID, $row->status);
        $this->assertSame(0, $row->refunded_minor);
    }

    public function test_the_command_still_sweeps_when_billing_is_switched_off_but_credentials_exist(): void
    {
        config(['services.google_play.billing_enabled' => false]);

        $this->artisan('payments:sweep-google-play-voided')->assertSuccessful();

        $this->assertCount(1, $this->google->voidedQueries);
    }

    public function test_the_window_never_exceeds_30_days_and_starts_10_minutes_inside_it(): void
    {
        $this->sweeper()->sweep(90);

        $this->assertEqualsWithDelta(now()->subDays(30)->addMinutes(10)->getTimestampMs(), (int) $this->google->voidedQueries[0]['startTime'], 60000);
    }

    public function test_an_api_error_raises_one_alert_and_the_command_fails(): void
    {
        $this->google->voidedPages[''] = 400;

        $this->artisan('payments:sweep-google-play-voided')->assertFailed();
        $this->artisan('payments:sweep-google-play-voided')->assertFailed();

        $this->assertSame(1, PaymentAlert::query()->where('rule', 'play_void_sweep_failed')->count());
    }

    public function test_the_command_is_a_no_op_when_the_client_is_not_configured(): void
    {
        config(['services.google_play.service_account_json' => null]);

        $this->artisan('payments:sweep-google-play-voided')->expectsOutputToContain('not configured')->assertSuccessful();

        $this->assertSame([], $this->google->voidedQueries);
    }

    public function test_a_retryable_error_stops_the_sweep_and_counts_an_error(): void
    {
        $this->creditedRow('GPA.1111-2222-3333-44444');
        $this->google->voidedPages[''] = 503;

        $counts = $this->sweeper()->sweep();

        $this->assertSame(1, $counts['errors']);
        $this->assertTrue($counts['api_failed']);
        $this->assertSame(0, $counts['seen']);
        $this->assertCount(1, $this->google->voidedQueries);
        $this->assertSame(CoinPurchase::PAID, CoinPurchase::query()->first()->status);
    }

    private function sweeper(): GooglePlayVoidedPurchaseService
    {
        return $this->app->make(GooglePlayVoidedPurchaseService::class);
    }

    /** @return array<string,mixed> */
    private function void(string $token, string $orderId): array
    {
        return ['purchaseToken' => $token, 'orderId' => $orderId, 'voidedTimeMillis' => (string) now()->getTimestampMs(), 'voidedSource' => 1, 'voidedReason' => 1, 'voidedQuantity' => 1];
    }

    /** @return array{0: User, 1: CoinPurchase} A PAID Google Play row whose 55 coins are in the wallet. */
    private function creditedRow(string $orderId, bool $withToken = true): array
    {
        $user = $this->member();
        $row = $this->playRow($user, CoinPurchase::PAID, $orderId);
        if ($withToken) {
            $row->forceFill(['play_purchase_token' => self::TOKEN, 'play_purchase_token_hash' => hash('sha256', self::TOKEN)])->save();
        }
        $wallets = app(MemberWalletService::class);
        $wallets->credit($wallets->coinWallet($user), 55, 'coin-purchase:'.$row->id, 'coin_purchase', (string) $row->id, 'Coin purchase');

        return [$user, $row->refresh()];
    }

    private function member(): User
    {
        $user = User::factory()->create();
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    private function playRow(User $user, string $status, string $orderId): CoinPurchase
    {
        $this->seq++;
        $package = CoinPackage::query()->firstOrCreate(['code' => 'starter-pack'], [
            'name' => 'Starter', 'coin_amount' => 50, 'bonus_coins' => 5, 'price_minor' => 9900, 'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1,
        ]);

        $row = (new CoinPurchase)->forceFill([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => $package->coin_amount, 'bonus_coins' => $package->bonus_coins, 'total_coins' => $package->coin_amount + $package->bonus_coins,
            'amount_minor' => $package->price_minor, 'currency' => 'INR', 'idempotency_key' => 'play-row-'.str_pad((string) $this->seq, 10, '0', STR_PAD_LEFT),
            'provider' => CoinPurchase::PROVIDER_GOOGLE_PLAY, 'provider_payment_id' => $orderId, 'mode' => null, 'platform' => 'android', 'status' => $status,
        ]);
        $row->save();
        DB::table('coin_purchases')->where('id', $row->id)->update(['created_at' => now()->subMinutes(10), 'updated_at' => now()->subMinutes(10)]);

        return $row->refresh();
    }
}
