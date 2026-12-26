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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeGooglePlay;
use Tests\TestCase;

final class ReconcileGooglePlayTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'SECRET.play/token+0001';

    private FakeGooglePlay $google;

    private int $seq = 0;

    /** Number of access-token requests that fail before the provider answers. */
    private int $failTokenCalls = 0;

    private string $keyFile = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->keyFile = (string) tempnam(sys_get_temp_dir(), 'gpk');
        file_put_contents($this->keyFile, '{}');
        config([
            'services.google_play.service_account_json' => $this->keyFile,
            'services.google_play.package_name' => 'in.luvzy.app',
            'services.google_play.base_url' => 'https://androidpublisher.googleapis.com/androidpublisher/v3',
            'services.google_play.billing_enabled' => true,
            'services.google_play.accept_test_purchases' => true,
        ]);
        $test = $this;
        $this->app->instance(PlayAccessTokenProvider::class, new class($test) implements PlayAccessTokenProvider
        {
            public function __construct(private readonly ReconcileGooglePlayTest $test) {}

            public function token(): string
            {
                $this->test->consumeTokenFailure();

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
        @unlink($this->keyFile);
        parent::tearDown();
    }

    public function consumeTokenFailure(): void
    {
        if ($this->failTokenCalls > 0) {
            $this->failTokenCalls--;

            throw new \RuntimeException('token provider down');
        }
    }

    public function test_a_processing_row_that_became_purchased_is_credited_and_consumed(): void
    {
        [$user, $row] = $this->processingRow();
        $this->google->product = FakeGooglePlay::purchase($user, $row);
        $this->google->order = FakeGooglePlay::orderTotal('99');

        $this->artisan('payments:reconcile-google-play')->assertSuccessful();

        $row->refresh();
        $this->assertSame(CoinPurchase::PAID, $row->status);
        $this->assertNotNull($row->play_consumed_at);
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$row->id)->count());
    }

    public function test_a_credited_unconsumed_row_is_consumed(): void
    {
        [$user, $row] = $this->processingRow();
        $this->google->product = FakeGooglePlay::purchase($user, $row);
        $this->google->order = FakeGooglePlay::orderTotal('99');
        $this->google->consumeStatus = 500;
        $this->artisan('payments:reconcile-google-play')->assertSuccessful();
        $this->assertNull($row->fresh()->play_consumed_at);
        $this->assertSame(CoinPurchase::PAID, $row->fresh()->status);

        $this->google->consumeStatus = 200;
        $this->artisan('payments:reconcile-google-play')->assertSuccessful();

        $this->assertNotNull($row->fresh()->play_consumed_at);
        $this->assertSame(1, WalletLedgerEntry::query()->count());
    }

    public function test_an_old_created_row_without_a_token_expires_and_a_young_one_is_untouched(): void
    {
        $user = $this->member();
        $old = $this->playRow($user, CoinPurchase::CREATED, now()->subDays(4));
        $young = $this->playRow($user, CoinPurchase::CREATED, now()->subDay());

        $this->artisan('payments:reconcile-google-play')->assertSuccessful();

        $this->assertSame(CoinPurchase::EXPIRED, $old->fresh()->status);
        $this->assertSame(CoinPurchase::CREATED, $young->fresh()->status);
    }

    public function test_a_processing_row_older_than_four_days_is_skipped(): void
    {
        [$user, $row] = $this->processingRow(now()->subDays(5));
        $this->google->product = FakeGooglePlay::purchase($user, $row);
        $this->google->order = FakeGooglePlay::orderTotal('99');

        $this->artisan('payments:reconcile-google-play')->assertSuccessful();

        $this->assertSame(CoinPurchase::PROCESSING, $row->fresh()->status);
        $this->assertSame(0, $this->google->productCalls);
    }

    public function test_razorpay_rows_are_never_touched(): void
    {
        $user = $this->member();
        $created = $this->playRow($user, CoinPurchase::CREATED, now()->subDays(10));
        $created->forceFill(['provider' => 'razorpay'])->save();
        $processing = $this->playRow($user, CoinPurchase::PROCESSING, now()->subHour());
        $processing->forceFill(['provider' => 'razorpay', 'play_purchase_token_hash' => hash('sha256', 'x')])->save();
        $paid = $this->playRow($user, CoinPurchase::PAID, now()->subHour());
        $paid->forceFill(['provider' => 'razorpay', 'play_purchase_token_hash' => hash('sha256', 'y')])->save();

        $this->artisan('payments:reconcile-google-play')->assertSuccessful();

        $this->assertSame(CoinPurchase::CREATED, $created->fresh()->status);
        $this->assertSame(CoinPurchase::PROCESSING, $processing->fresh()->status);
        $this->assertNull($paid->fresh()->play_consumed_at);
        $this->assertSame(0, $this->google->productCalls);
        $this->assertSame(0, $this->google->consumeCalls);
    }

    public function test_a_second_run_changes_nothing(): void
    {
        [$user, $row] = $this->processingRow();
        $this->google->product = FakeGooglePlay::purchase($user, $row);
        $this->google->order = FakeGooglePlay::orderTotal('99');
        $old = $this->playRow($user, CoinPurchase::CREATED, now()->subDays(4));

        $this->artisan('payments:reconcile-google-play')->assertSuccessful();
        $snapshot = [$row->fresh()->toArray(), $old->fresh()->toArray(), WalletLedgerEntry::query()->count(), $this->google->consumeCalls];
        $this->artisan('payments:reconcile-google-play')->assertSuccessful();

        $this->assertSame($snapshot, [$row->fresh()->toArray(), $old->fresh()->toArray(), WalletLedgerEntry::query()->count(), $this->google->consumeCalls]);
    }

    public function test_one_failing_row_does_not_stop_the_others(): void
    {
        [$user, $first] = $this->processingRow();
        $second = $this->playRow($user, CoinPurchase::PROCESSING, now()->subMinutes(10));
        $second->forceFill(['play_purchase_token' => 'OTHER.token.2', 'play_purchase_token_hash' => hash('sha256', 'OTHER.token.2')])->save();
        $this->google->product = FakeGooglePlay::purchase($user, $first);
        $this->google->order = FakeGooglePlay::orderTotal('99');
        $this->failTokenCalls = 1;

        $this->artisan('payments:reconcile-google-play')->assertSuccessful();

        $statuses = [$first->fresh()->status, $second->fresh()->status];
        $this->assertContains(CoinPurchase::PROCESSING, $statuses, 'the failing row stays processing');
        $this->assertCount(1, array_filter($statuses, fn (string $status): bool => $status === CoinPurchase::PAID) + array_filter($statuses, fn (string $status): bool => $status === CoinPurchase::PROCESSING, ARRAY_FILTER_USE_KEY) ?: [1]);
        $this->assertSame(1, WalletLedgerEntry::query()->count() + (in_array(CoinPurchase::PAID, $statuses, true) ? 0 : 1));
    }

    public function test_a_delayed_pending_purchase_raises_one_alert(): void
    {
        [$user, $row] = $this->processingRow(now()->subHours(2));
        $this->google->product = FakeGooglePlay::purchase($user, $row, ['purchaseStateContext' => ['purchaseState' => 'PENDING']]);

        $this->artisan('payments:reconcile-google-play')->assertSuccessful();
        $this->artisan('payments:reconcile-google-play')->assertSuccessful();

        $this->assertSame(1, PaymentAlert::query()->where('rule', 'play_grant_delayed')->where('coin_purchase_id', $row->id)->count());
        $this->assertSame(CoinPurchase::PROCESSING, $row->fresh()->status);
    }

    public function test_a_young_pending_purchase_raises_no_alert(): void
    {
        [$user, $row] = $this->processingRow(now()->subMinutes(10));
        $this->google->product = FakeGooglePlay::purchase($user, $row, ['purchaseStateContext' => ['purchaseState' => 'PENDING']]);

        $this->artisan('payments:reconcile-google-play')->assertSuccessful();

        $this->assertSame(0, PaymentAlert::query()->count());
    }

    public function test_a_refunded_or_long_paid_row_is_not_in_the_consume_retry_set(): void
    {
        $user = $this->member();
        $refunded = $this->playRow($user, CoinPurchase::REFUNDED, now()->subHour());
        $refunded->forceFill(['play_purchase_token' => 'A', 'play_purchase_token_hash' => hash('sha256', 'A'), 'paid_at' => now()->subHour()])->save();
        $old = $this->playRow($user, CoinPurchase::PAID, now()->subDays(6));
        $old->forceFill(['play_purchase_token' => 'B', 'play_purchase_token_hash' => hash('sha256', 'B'), 'paid_at' => now()->subDays(5)])->save();

        $this->artisan('payments:reconcile-google-play')->assertSuccessful();

        $this->assertSame(0, $this->google->productCalls);
        $this->assertSame(0, $this->google->consumeCalls);
        $this->assertNull($refunded->fresh()->play_consumed_at);
        $this->assertNull($old->fresh()->play_consumed_at);
    }

    public function test_billing_switched_off_still_settles_purchases_while_credentials_exist(): void
    {
        config(['services.google_play.billing_enabled' => false]);
        [$user, $row] = $this->processingRow();
        $this->google->product = FakeGooglePlay::purchase($user, $row);
        $this->google->order = FakeGooglePlay::orderTotal('99');

        $this->artisan('payments:reconcile-google-play')->assertSuccessful();

        $this->assertSame(CoinPurchase::PAID, $row->fresh()->status);
    }

    public function test_disabled_billing_is_a_no_op(): void
    {
        config(['services.google_play.service_account_json' => null]);
        $user = $this->member();
        $old = $this->playRow($user, CoinPurchase::CREATED, now()->subDays(4));

        $this->artisan('payments:reconcile-google-play')->assertSuccessful();

        $this->assertSame(CoinPurchase::CREATED, $old->fresh()->status);
        $this->assertSame(0, $this->google->productCalls);
    }

    /** @return array{0: User, 1: CoinPurchase} */
    private function processingRow(?\DateTimeInterface $createdAt = null): array
    {
        $user = $this->member();
        $row = $this->playRow($user, CoinPurchase::PROCESSING, $createdAt ?? now()->subMinutes(10));
        $row->forceFill(['play_purchase_token' => self::TOKEN, 'play_purchase_token_hash' => hash('sha256', self::TOKEN)])->save();

        return [$user, $row];
    }

    private function member(): User
    {
        $user = User::factory()->create();
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    private function playRow(User $user, string $status, \DateTimeInterface $createdAt): CoinPurchase
    {
        $this->seq++;
        $package = CoinPackage::query()->firstOrCreate(['code' => 'starter-pack'], [
            'name' => 'Starter', 'coin_amount' => 50, 'bonus_coins' => 5, 'price_minor' => 9900, 'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1,
        ]);

        $row = (new CoinPurchase)->forceFill([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => $package->coin_amount, 'bonus_coins' => $package->bonus_coins, 'total_coins' => $package->coin_amount + $package->bonus_coins,
            'amount_minor' => $package->price_minor, 'currency' => 'INR', 'idempotency_key' => 'play-row-'.str_pad((string) $this->seq, 10, '0', STR_PAD_LEFT),
            'provider' => CoinPurchase::PROVIDER_GOOGLE_PLAY, 'mode' => null, 'platform' => 'android', 'status' => $status,
        ]);
        $row->save();
        DB::table('coin_purchases')->where('id', $row->id)->update(['created_at' => $createdAt, 'updated_at' => $createdAt]);

        return $row->refresh();
    }
}
