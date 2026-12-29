<?php

declare(strict_types=1);

namespace Tests\Feature\GooglePlay;

use App\Jobs\EvaluateReferral;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\PaymentAlert;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\GooglePlay\Contracts\PlayAccessTokenProvider;
use App\Services\Payments\GooglePlay\GooglePlayClient;
use App\Services\Payments\GooglePlay\GooglePlayIdentity;
use App\Services\Payments\GooglePlay\GooglePlayPurchaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeGooglePlay;
use Tests\TestCase;

final class PlayPurchaseVerificationTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'SECRET.play/token+0001';

    private FakeGooglePlay $google;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.google_play.package_name' => 'in.luvzy.app',
            'services.google_play.base_url' => 'https://androidpublisher.googleapis.com/androidpublisher/v3',
            'services.google_play.billing_enabled' => true,
            'services.google_play.accept_test_purchases' => true,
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

    public function test_happy_path_credits_once_from_the_orders_total_and_consumes(): void
    {
        [$user, $row] = $this->scenario();
        $this->google->order = FakeGooglePlay::orderTotal('49', 500_000_000);

        $result = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');

        $this->assertSame('credited', $result['outcome']);
        $this->assertTrue($result['consumed']);
        $row->refresh();
        $this->assertSame(CoinPurchase::PAID, $row->status);
        $this->assertSame(4950, $row->amount_minor);
        $this->assertSame('INR', $row->currency);
        $this->assertSame('live', $row->mode);
        $this->assertSame('GPA.3333-4444-5555-66666', $row->provider_payment_id);
        $this->assertSame(self::TOKEN, $row->play_purchase_token);
        $this->assertSame(hash('sha256', self::TOKEN), $row->play_purchase_token_hash);
        $this->assertNotNull($row->play_consumed_at);
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$row->id)->count());
        $this->assertSame(55, (int) WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$row->id)->value('units'));
        $this->assertSame(['coins_starter_pack'], $this->google->consumedProducts);
    }

    public function test_the_same_token_twice_credits_once(): void
    {
        [$user, $row] = $this->scenario();
        $this->google->order = FakeGooglePlay::orderTotal('99');

        $this->assertSame('credited', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        $second = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');

        $this->assertSame('credited', $second['outcome']);
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$row->id)->count());
        $this->assertSame(1, $this->google->consumeCalls);
    }

    public function test_another_members_token_is_a_mismatch(): void
    {
        [, $row] = $this->scenario();
        $thief = $this->member();
        $this->google->order = FakeGooglePlay::orderTotal('99');

        $result = $this->service()->verify($thief, self::TOKEN, 'coins_starter_pack');

        $this->assertSame('mismatch', $result['outcome']);
        $this->assertSame(CoinPurchase::CREATED, $row->fresh()->status);
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertSame(0, $this->google->consumeCalls);
        // The thief has no open Play order: refused before Google is called (log only, no alert).
        $this->assertSame(0, $this->google->productCalls);
        $this->assertSame(0, PaymentAlert::query()->where('rule', 'play_mismatch')->where('user_id', $thief->id)->count());
    }

    public function test_a_thief_with_an_open_order_of_their_own_is_a_mismatch_with_one_alert(): void
    {
        [, $row] = $this->scenario();
        $thief = $this->member();
        $this->playRow($thief, $this->package());
        $this->google->order = FakeGooglePlay::orderTotal('99');

        $result = $this->service()->verify($thief, self::TOKEN, 'coins_starter_pack');

        $this->assertSame('mismatch', $result['outcome']);
        $this->assertSame(1, $this->google->productCalls);
        $this->assertSame(CoinPurchase::CREATED, $row->fresh()->status);
        $this->assertSame(1, PaymentAlert::query()->where('rule', 'play_mismatch')->where('user_id', $thief->id)->count());
    }

    public function test_google_is_not_called_for_a_member_without_an_open_play_order(): void
    {
        $user = $this->member();
        $credited = $this->playRow($user, $this->package());
        $credited->forceFill(['status' => CoinPurchase::PAID])->save();
        $staleExpired = $this->playRow($user, $this->package());
        $staleExpired->forceFill(['status' => CoinPurchase::EXPIRED, 'created_at' => now()->subDays(4)])->save();
        $failed = $this->playRow($user, $this->package());
        $failed->forceFill(['status' => CoinPurchase::FAILED])->save();
        $withOtherToken = $this->playRow($user, $this->package());
        $withOtherToken->forceFill(['status' => CoinPurchase::PROCESSING, 'play_purchase_token_hash' => hash('sha256', 'another-token-0123456789')])->save();

        $result = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');

        $this->assertSame('mismatch', $result['outcome']);
        $this->assertSame(0, $this->google->productCalls);
        $this->assertSame(0, PaymentAlert::query()->count());
    }

    public function test_a_young_expired_row_without_a_token_or_a_row_holding_this_token_may_verify(): void
    {
        [$user, $row] = $this->scenario();
        $row->forceFill(['status' => CoinPurchase::EXPIRED, 'created_at' => now()->subDays(2)])->save();
        $this->google->order = FakeGooglePlay::orderTotal('99');

        $this->assertSame('credited', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        // The row now holds the token (and is credited): the same token still reaches Google (consume retry).
        $this->assertSame('credited', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        $this->assertSame(2, $this->google->productCalls);
    }

    public function test_a_wrong_account_hmac_is_a_mismatch(): void
    {
        [$user, $row] = $this->scenario(['obfuscatedExternalAccountId' => str_repeat('a', 64)]);

        $this->assertSame('mismatch', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        $this->assertSame(CoinPurchase::CREATED, $row->fresh()->status);
        $this->assertSame(0, $this->google->orderCalls);
    }

    public function test_a_profile_id_pointing_to_another_members_row_is_a_mismatch(): void
    {
        $user = $this->member();
        $other = $this->member();
        $package = $this->package(['code' => 'starter-pack']);
        $mine = $this->playRow($user, $package);
        $theirs = $this->playRow($other, $package);
        $this->google->product = FakeGooglePlay::purchase($user, $mine, ['obfuscatedExternalProfileId' => GooglePlayIdentity::profileId($theirs)]);

        $this->assertSame('mismatch', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        $this->assertSame(CoinPurchase::CREATED, $theirs->fresh()->status);
        $this->assertSame(CoinPurchase::CREATED, $mine->fresh()->status);
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_a_product_mismatch_is_refused(): void
    {
        [$user, $row] = $this->scenario();

        $this->assertSame('mismatch', $this->service()->verify($user, self::TOKEN, 'coins_other_pack')['outcome']);
        $this->assertSame(CoinPurchase::CREATED, $row->fresh()->status);
        $this->assertSame(0, $this->google->consumeCalls);
    }

    public function test_a_line_item_for_another_product_is_refused(): void
    {
        [$user, $row] = $this->scenario(['productLineItem' => [['productId' => 'coins_big_pack', 'productOfferDetails' => ['quantity' => 1]]]]);

        $this->assertSame('mismatch', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        $this->assertSame(CoinPurchase::CREATED, $row->fresh()->status);
    }

    public function test_a_token_already_on_another_row_is_a_mismatch(): void
    {
        [$user, $row] = $this->scenario();
        $other = $this->playRow($user, $this->package());
        $other->forceFill(['play_purchase_token_hash' => hash('sha256', self::TOKEN)])->save();

        $this->assertSame('mismatch', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        $this->assertSame(CoinPurchase::CREATED, $row->fresh()->status);
    }

    public function test_quantity_two_is_unsupported_and_not_consumed(): void
    {
        [$user, $row] = $this->scenario();
        $this->google->product = FakeGooglePlay::purchase($user, $row, ['productLineItem' => [[
            'productId' => 'coins_starter_pack', 'productOfferDetails' => ['quantity' => 2],
        ]]]);

        $this->assertSame('quantity_unsupported', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        $this->assertSame(0, $this->google->consumeCalls);
        $this->assertSame(CoinPurchase::CREATED, $row->fresh()->status);
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_pending_attaches_the_token_and_a_later_purchase_credits(): void
    {
        [$user, $row] = $this->scenario(['purchaseStateContext' => ['purchaseState' => 'PENDING']]);

        $pending = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');

        $this->assertSame('pending', $pending['outcome']);
        $row->refresh();
        $this->assertSame(CoinPurchase::PROCESSING, $row->status);
        $this->assertSame(self::TOKEN, $row->play_purchase_token);
        $this->assertSame(hash('sha256', self::TOKEN), $row->play_purchase_token_hash);
        $this->assertSame(0, WalletLedgerEntry::query()->count());

        $this->google->product = FakeGooglePlay::purchase($user, $row);
        $this->google->order = FakeGooglePlay::orderTotal('99');
        $done = $this->service()->reconcile($row);

        $this->assertSame('credited', $done['outcome']);
        $this->assertTrue($done['consumed']);
        $this->assertSame(CoinPurchase::PAID, $row->fresh()->status);
    }

    public function test_cancelled_fails_an_uncredited_row(): void
    {
        [$user, $row] = $this->scenario(['purchaseStateContext' => ['purchaseState' => 'CANCELLED']]);

        $this->assertSame('cancelled', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        $this->assertSame(CoinPurchase::FAILED, $row->fresh()->status);
        $this->assertSame(0, $this->google->consumeCalls);
    }

    public function test_unspecified_state_is_a_mismatch(): void
    {
        [$user] = $this->scenario(['purchaseStateContext' => ['purchaseState' => 'PURCHASE_STATE_UNSPECIFIED']]);

        $this->assertSame('mismatch', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
    }

    public function test_purchased_without_an_order_id_waits_for_reconcile(): void
    {
        [$user, $row] = $this->scenario();
        $body = FakeGooglePlay::purchase($user, $row);
        unset($body['orderId']);
        $this->google->product = $body;

        $this->assertSame('pending', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        $this->assertSame(CoinPurchase::PROCESSING, $row->fresh()->status);
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_orders_5xx_is_unavailable_then_a_retry_credits(): void
    {
        [$user, $row] = $this->scenario();
        $this->google->order = 503;

        $first = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');

        $this->assertSame('unavailable', $first['outcome']);
        // The token is attached before Orders is called, so reconcile can retry it.
        $this->assertSame(CoinPurchase::PROCESSING, $row->fresh()->status);
        $this->assertSame(hash('sha256', self::TOKEN), $row->fresh()->play_purchase_token_hash);
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertSame(0, $this->google->consumeCalls);

        $this->google->order = FakeGooglePlay::orderTotal('99');
        $this->assertSame('credited', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
    }

    public function test_products_5xx_is_unavailable(): void
    {
        [$user, $row] = $this->scenario();
        $this->google->product = 500;

        $this->assertSame('unavailable', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        $this->assertSame(CoinPurchase::CREATED, $row->fresh()->status);
    }

    public function test_products_404_is_a_mismatch(): void
    {
        [$user] = $this->scenario();
        $this->google->product = 404;

        $this->assertSame('mismatch', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
    }

    public function test_live_purchase_with_a_missing_order_is_unavailable(): void
    {
        [$user, $row] = $this->scenario();
        $this->google->order = 404;

        $this->assertSame('unavailable', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        $this->assertSame(CoinPurchase::PROCESSING, $row->fresh()->status);
        $this->assertSame(hash('sha256', self::TOKEN), $row->fresh()->play_purchase_token_hash);
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_test_purchase_is_refused_when_not_accepted(): void
    {
        config(['services.google_play.accept_test_purchases' => false]);
        [$user, $row] = $this->scenario(['testPurchaseContext' => ['fopType' => 'TEST']]);

        $this->assertSame('test_purchase_refused', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        $this->assertSame(0, $this->google->consumeCalls);
        $this->assertSame(CoinPurchase::CREATED, $row->fresh()->status);
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_test_purchase_is_credited_in_test_mode_with_the_package_price_when_no_order_exists(): void
    {
        [$user, $row] = $this->scenario(['testPurchaseContext' => ['fopType' => 'TEST']]);
        $this->google->order = 404;

        $result = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');

        $this->assertSame('credited', $result['outcome']);
        $row->refresh();
        $this->assertSame('test', $row->mode);
        $this->assertSame(9900, $row->amount_minor);
        $this->assertSame('INR', $row->currency);
        $this->assertSame(CoinPurchase::PLAY_REPORT_TEST_MODE, $row->play_report_status);
    }

    public function test_a_consume_failure_keeps_the_credit_and_leaves_consumed_unset(): void
    {
        [$user, $row] = $this->scenario();
        $this->google->order = FakeGooglePlay::orderTotal('99');
        $this->google->consumeStatus = 500;

        $result = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');

        $this->assertSame('credited', $result['outcome']);
        $this->assertFalse($result['consumed']);
        $row->refresh();
        $this->assertSame(CoinPurchase::PAID, $row->status);
        $this->assertNull($row->play_consumed_at);

        $this->google->consumeStatus = 200;
        $this->assertTrue($this->service()->consumeIfNeeded($row));
        $this->assertNotNull($row->fresh()->play_consumed_at);
    }

    public function test_already_consumed_at_google_only_sets_the_timestamp(): void
    {
        [$user, $row] = $this->scenario(['productLineItem' => [[
            'productId' => 'coins_starter_pack', 'productOfferDetails' => ['quantity' => 1, 'consumptionState' => 'CONSUMPTION_STATE_CONSUMED'],
        ]]]);
        $this->google->order = FakeGooglePlay::orderTotal('99');

        $result = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');

        $this->assertSame('credited', $result['outcome']);
        $this->assertTrue($result['consumed']);
        $this->assertSame(0, $this->google->consumeCalls);
        $this->assertNotNull($row->fresh()->play_consumed_at);
    }

    public function test_a_young_expired_row_is_still_credited(): void
    {
        [$user, $row] = $this->scenario();
        $row->forceFill(['status' => CoinPurchase::EXPIRED])->save();
        $this->google->order = FakeGooglePlay::orderTotal('99');

        $this->assertSame('credited', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        $this->assertSame(CoinPurchase::PAID, $row->fresh()->status);
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$row->id)->count());
    }

    public function test_a_stale_row_without_this_token_is_refused_closed(): void
    {
        [$user, $row] = $this->scenario();
        $row->forceFill(['status' => CoinPurchase::EXPIRED, 'created_at' => now()->subDays(4)])->save();
        $this->playRow($user, $this->package()); // A second, open order so the member passes the quota guard and Google answers.
        $this->google->order = FakeGooglePlay::orderTotal('99');

        $this->assertSame('order_closed', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);

        $row->refresh();
        $this->assertSame(CoinPurchase::EXPIRED, $row->status);
        $this->assertNull($row->play_purchase_token_hash);
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertSame(0, $this->google->consumeCalls);
        $this->assertSame(1, PaymentAlert::query()->where('rule', 'play_order_closed')->where('coin_purchase_id', $row->id)->count());
    }

    public function test_a_stale_row_that_already_carries_this_token_still_credits(): void
    {
        [$user, $row] = $this->scenario();
        $row->forceFill(['status' => CoinPurchase::PROCESSING, 'created_at' => now()->subDays(4), 'play_purchase_token' => self::TOKEN, 'play_purchase_token_hash' => hash('sha256', self::TOKEN)])->save();
        $this->google->order = FakeGooglePlay::orderTotal('99');

        $this->assertSame('credited', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
    }

    public function test_production_refuses_a_test_purchase_even_when_the_flag_is_true(): void
    {
        $this->app['env'] = 'production';
        config(['services.google_play.accept_test_purchases' => true]);
        [$user, $row] = $this->scenario(['testPurchaseContext' => ['fopType' => 'TEST']]);
        $this->google->order = FakeGooglePlay::orderTotal('99');

        $this->assertSame('test_purchase_refused', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);

        $row->refresh();
        $this->assertSame(CoinPurchase::CREATED, $row->status);
        $this->assertNull($row->play_purchase_token_hash);
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertSame(0, $this->google->consumeCalls);
    }

    public function test_production_still_credits_a_legitimate_live_purchase(): void
    {
        $this->app['env'] = 'production';
        [$user, $row] = $this->scenario();
        $this->google->order = FakeGooglePlay::orderTotal('49', 500_000_000);

        $result = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');

        $this->assertSame('credited', $result['outcome']);
        $this->assertTrue($result['consumed']);
        $row->refresh();
        $this->assertSame(CoinPurchase::PAID, $row->status);
        $this->assertSame(4950, $row->amount_minor);
        $this->assertSame('live', $row->mode);
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$row->id)->count());
    }

    public function test_non_production_accepts_a_test_purchase_as_mode_test(): void
    {
        config(['services.google_play.accept_test_purchases' => true]);
        [$user, $row] = $this->scenario(['testPurchaseContext' => ['fopType' => 'TEST']]);
        $this->google->order = 404;

        $this->assertSame('credited', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        $this->assertSame('test', $row->fresh()->mode);
    }

    public function test_a_403_from_google_is_unavailable_with_one_operator_alert_not_a_mismatch(): void
    {
        [$user, $row] = $this->scenario();
        $this->google->product = 403;

        $this->assertSame('unavailable', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        $this->assertSame('unavailable', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);

        $this->assertSame(1, PaymentAlert::query()->where('rule', 'play_api_auth')->count());
        $this->assertSame(0, PaymentAlert::query()->where('rule', 'play_mismatch')->count());
        $this->assertSame(CoinPurchase::CREATED, $row->fresh()->status);
    }

    public function test_a_not_found_token_logs_only_and_raises_no_alert_or_security_row(): void
    {
        [$user] = $this->scenario();
        $this->google->product = 404;

        $this->assertSame('mismatch', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);

        $this->assertSame(0, PaymentAlert::query()->count());
    }

    public function test_real_mismatches_fold_into_one_alert_per_member_per_hour(): void
    {
        [$user, $row] = $this->scenario(['obfuscatedExternalAccountId' => str_repeat('0', 64)]);

        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('mismatch', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        }

        $this->assertSame(1, PaymentAlert::query()->where('rule', 'play_mismatch')->count());
        $this->assertSame(3, (int) PaymentAlert::query()->where('rule', 'play_mismatch')->value('count'));
    }

    public function test_a_credited_row_never_takes_a_second_token(): void
    {
        [$user, $row] = $this->scenario();
        $this->google->order = FakeGooglePlay::orderTotal('99');
        $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');
        $this->google->order = FakeGooglePlay::orderTotal('1');

        $again = $this->service()->verify($user, 'OTHER.token.2', 'coins_starter_pack');

        $this->assertSame('mismatch', $again['outcome']);
        $this->assertSame(9900, $row->fresh()->amount_minor);
        $this->assertSame(hash('sha256', self::TOKEN), $row->fresh()->play_purchase_token_hash);
    }

    public function test_a_repeat_welcome_purchase_is_refused_closed_and_alerted(): void
    {
        $user = $this->member();
        $other = $this->package(['code' => 'other-pack']);
        $welcome = $this->package(['code' => 'welcome-pack', 'is_first_purchase_only' => true]);
        $this->playRow($user, $other)->forceFill(['status' => CoinPurchase::PAID])->save();
        $row = $this->playRow($user, $welcome);
        $this->google->product = FakeGooglePlay::purchase($user, $row);
        $this->google->order = FakeGooglePlay::orderTotal('9');

        $this->assertSame('order_closed', $this->service()->verify($user, self::TOKEN, 'coins_welcome_pack')['outcome']);
        $this->service()->verify($user, self::TOKEN, 'coins_welcome_pack');
        $row->refresh();
        $this->assertNull($row->play_purchase_token_hash);
        $this->assertSame(CoinPurchase::CREATED, $row->status);
        $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$row->id)->count());
        $this->assertSame(0, $this->google->consumeCalls);
        $this->assertSame(1, PaymentAlert::query()->where('rule', 'play_order_closed')->where('coin_purchase_id', $row->id)->count());
    }

    public function test_two_welcome_rows_verified_interleaved_credit_exactly_once(): void
    {
        $user = $this->member();
        $welcome = $this->package(['code' => 'welcome-pack', 'is_first_purchase_only' => true]);
        $rowA = $this->playRow($user, $welcome);
        $rowB = $this->playRow($user, $welcome);
        $tokenB = 'SECOND.play-token_0002';
        $this->google->product = FakeGooglePlay::purchase($user, $rowA);
        $this->google->order = FakeGooglePlay::orderTotal('9');
        // While A's Orders call is in flight (A already carries its token), B is verified end to end and credits first.
        $this->google->hooks['order'] = function () use ($user, $rowB, $tokenB): void {
            $this->google->product = FakeGooglePlay::purchase($user, $rowB, ['orderId' => 'GPA.9999-8888-7777-66666']);
            $this->assertSame('credited', $this->service()->verify($user, $tokenB, 'coins_welcome_pack')['outcome']);
        };

        $result = $this->service()->verify($user, self::TOKEN, 'coins_welcome_pack');

        $this->assertSame('order_closed', $result['outcome']);
        $this->assertFalse($result['consumed']);
        $this->assertSame(CoinPurchase::PAID, $rowB->fresh()->status);
        $a = $rowA->fresh();
        $this->assertSame(CoinPurchase::EXPIRED, $a->status);
        $this->assertSame(1, WalletLedgerEntry::query()->whereIn('idempotency_key', ['coin-purchase:'.$rowA->id, 'coin-purchase:'.$rowB->id])->count());
        $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$rowA->id)->count());
        $this->assertSame(1, $this->google->consumeCalls);
        $this->assertSame(1, PaymentAlert::query()->where('rule', 'play_order_closed')->where('coin_purchase_id', $rowA->id)->count());
        $this->assertSame(0, PaymentAlert::query()->where('rule', 'welcome_repeat')->count());
    }

    public function test_environments_outside_the_allowlist_refuse_test_purchases(): void
    {
        foreach (['prod', 'Production ', 'live', 'development', 'production'] as $env) {
            $this->resetOrders();
            $this->app['env'] = $env;
            config(['services.google_play.accept_test_purchases' => true]);
            [$user, $row] = $this->scenario(['testPurchaseContext' => ['fopType' => 'TEST']]);
            $this->google->order = FakeGooglePlay::orderTotal('99');

            $this->assertSame('test_purchase_refused', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome'], $env);
            $this->assertSame(CoinPurchase::CREATED, $row->fresh()->status);
        }
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_staging_and_local_accept_a_test_purchase_only_while_the_flag_is_on(): void
    {
        foreach (['staging', 'local'] as $env) {
            $this->resetOrders();
            $this->app['env'] = $env;
            config(['services.google_play.accept_test_purchases' => true]);
            [$user] = $this->scenario(['testPurchaseContext' => ['fopType' => 'TEST']]);
            $this->google->order = 404;
            $this->assertSame('credited', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome'], $env);
        }

        $this->resetOrders();
        $this->app['env'] = 'staging';
        config(['services.google_play.accept_test_purchases' => false]);
        [$user] = $this->scenario(['testPurchaseContext' => ['fopType' => 'TEST']]);
        $this->assertSame('test_purchase_refused', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
    }

    public function test_outside_production_and_testing_a_live_purchase_is_refused_before_any_effect(): void
    {
        foreach (['staging', 'local', 'development'] as $env) {
            foreach (['PURCHASED', 'PENDING'] as $state) {
                $this->resetOrders();
                $this->app['env'] = $env;
                [$user, $row] = $this->scenario(['purchaseStateContext' => ['purchaseState' => $state]]);
                $this->google->order = FakeGooglePlay::orderTotal('99');
                $logs = [];
                Log::listen(function (MessageLogged $log) use (&$logs): void {
                    $logs[] = $log->message.json_encode($log->context);
                });

                $result = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');

                $this->assertSame('live_purchase_refused', $result['outcome'], $env.' '.$state);
                $this->assertFalse($result['consumed']);
                $row->refresh();
                $this->assertSame(CoinPurchase::CREATED, $row->status);
                $this->assertNull($row->play_purchase_token_hash);
                $this->assertNull($row->mode);
                $this->assertStringContainsString('play_live_refused', implode("\n", $logs));
                $this->assertStringNotContainsString(self::TOKEN, implode("\n", $logs));
            }
        }
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertSame(0, $this->google->orderCalls);
        $this->assertSame(0, $this->google->consumeCalls);
    }

    public function test_on_staging_a_refused_live_row_that_carries_a_token_is_expired(): void
    {
        [$user, $row] = $this->scenario();
        $row->forceFill(['status' => CoinPurchase::PROCESSING, 'play_purchase_token' => self::TOKEN, 'play_purchase_token_hash' => hash('sha256', self::TOKEN)])->save();
        $this->google->order = FakeGooglePlay::orderTotal('99');
        $this->app['env'] = 'staging';

        $this->assertSame('live_purchase_refused', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);

        $this->assertSame(CoinPurchase::EXPIRED, $row->fresh()->status);
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertSame(0, $this->google->consumeCalls);
    }

    public function test_on_staging_reconcile_refuses_a_live_row_without_a_delayed_alert(): void
    {
        [, $row] = $this->scenario();
        $row->forceFill(['status' => CoinPurchase::PROCESSING, 'play_purchase_token' => self::TOKEN, 'play_purchase_token_hash' => hash('sha256', self::TOKEN), 'created_at' => now()->subHours(2)])->save();
        $this->google->order = FakeGooglePlay::orderTotal('99');
        $this->app['env'] = 'staging';

        $this->assertSame('live_purchase_refused', $this->service()->reconcile($row)['outcome']);

        $row->forceFill(['status' => CoinPurchase::PROCESSING])->save();
        $this->runReconcile();

        $this->assertSame(CoinPurchase::EXPIRED, $row->fresh()->status);
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertSame(0, $this->google->orderCalls);
        $this->assertSame(0, $this->google->consumeCalls);
        $this->assertSame(0, PaymentAlert::query()->where('rule', 'play_grant_delayed')->count());
    }

    public function test_on_staging_identity_and_token_checks_still_run_before_the_live_refusal(): void
    {
        $this->app['env'] = 'staging';
        [$user] = $this->scenario(['obfuscatedExternalAccountId' => 'wrong']);
        $this->assertSame('mismatch', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);

        $this->resetOrders();
        [$user, $row] = $this->scenario();
        $other = $this->playRow($this->member(), $this->package());
        $other->forceFill(['play_purchase_token_hash' => hash('sha256', self::TOKEN)])->save();
        $this->assertSame('mismatch', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        $this->assertSame(CoinPurchase::CREATED, $row->fresh()->status);
    }

    public function test_an_untouched_order_for_a_deactivated_or_deleted_package_is_closed(): void
    {
        [$user, $row] = $this->scenario();
        CoinPackage::query()->whereKey($row->coin_package_id)->update(['is_active' => false]);
        $this->google->order = FakeGooglePlay::orderTotal('99');

        $this->assertSame('order_closed', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        $this->assertSame(CoinPurchase::CREATED, $row->fresh()->status);
        $this->assertNull($row->fresh()->play_purchase_token_hash);
        $this->assertSame(0, WalletLedgerEntry::query()->count());

        CoinPackage::query()->whereKey($row->coin_package_id)->delete();
        $this->assertSame('order_closed', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_an_untouched_order_whose_package_terms_changed_is_closed(): void
    {
        foreach (['price_minor' => 19900, 'bonus_coins' => 50, 'currency_code' => 'USD'] as $column => $value) {
            $this->resetOrders();
            [$user, $row] = $this->scenario();
            CoinPackage::query()->whereKey($row->coin_package_id)->update([$column => $value]);
            $this->google->order = FakeGooglePlay::orderTotal('99');

            $this->assertSame('order_closed', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome'], $column);
            $this->assertSame(CoinPurchase::CREATED, $row->fresh()->status);
        }
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    public function test_a_row_already_carrying_this_token_or_already_credited_ignores_package_changes(): void
    {
        [$user, $row] = $this->scenario();
        $row->forceFill(['status' => CoinPurchase::PROCESSING, 'play_purchase_token' => self::TOKEN, 'play_purchase_token_hash' => hash('sha256', self::TOKEN)])->save();
        CoinPackage::query()->whereKey($row->coin_package_id)->update(['is_active' => false, 'price_minor' => 1]);
        $this->google->order = FakeGooglePlay::orderTotal('99');

        $this->assertSame('credited', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        $this->assertSame('credited', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        $this->assertSame(1, WalletLedgerEntry::query()->count());
    }

    public function test_a_refusal_for_good_expires_a_row_that_already_carries_a_token(): void
    {
        [$user, $row] = $this->scenario(['testPurchaseContext' => ['fopType' => 'TEST']]);
        $row->forceFill(['status' => CoinPurchase::PROCESSING, 'play_purchase_token' => self::TOKEN, 'play_purchase_token_hash' => hash('sha256', self::TOKEN), 'created_at' => now()->subHours(2)])->save();
        $this->app['env'] = 'production';

        $this->assertSame('test_purchase_refused', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);

        $this->assertSame(CoinPurchase::EXPIRED, $row->fresh()->status);
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        // Reconcile no longer re-fetches it and raises no play_grant_delayed alert.
        $this->google->productCalls = 0;
        $this->google->consumeCalls = 0;
        $this->runReconcile();
        $this->assertSame(0, $this->google->productCalls);
        $this->assertSame(0, PaymentAlert::query()->where('rule', 'play_grant_delayed')->count());
    }

    public function test_reconcile_expires_a_refused_row_in_the_same_run_without_a_delayed_alert(): void
    {
        [, $row] = $this->scenario(['testPurchaseContext' => ['fopType' => 'TEST']]);
        $row->forceFill(['status' => CoinPurchase::PROCESSING, 'play_purchase_token' => self::TOKEN, 'play_purchase_token_hash' => hash('sha256', self::TOKEN), 'created_at' => now()->subHours(2)])->save();
        $this->app['env'] = 'production';

        $this->runReconcile();

        $this->assertSame(CoinPurchase::EXPIRED, $row->fresh()->status);
        $this->assertSame(1, $this->google->productCalls);
        $this->assertSame(0, PaymentAlert::query()->where('rule', 'play_grant_delayed')->count());
    }

    public function test_an_order_closed_row_with_a_token_is_expired_and_never_credited_again(): void
    {
        $user = $this->member();
        $other = $this->package(['code' => 'other-pack']);
        $welcome = $this->package(['code' => 'welcome-pack', 'is_first_purchase_only' => true]);
        $this->playRow($user, $other)->forceFill(['status' => CoinPurchase::PAID])->save();
        $row = $this->playRow($user, $welcome);
        $row->forceFill(['status' => CoinPurchase::PROCESSING, 'play_purchase_token' => self::TOKEN, 'play_purchase_token_hash' => hash('sha256', self::TOKEN), 'created_at' => now()->subHours(2)])->save();
        $this->google->product = FakeGooglePlay::purchase($user, $row);

        $this->assertSame('order_closed', $this->service()->verify($user, self::TOKEN, 'coins_welcome_pack')['outcome']);
        $this->assertSame(CoinPurchase::EXPIRED, $row->fresh()->status);

        $this->google->productCalls = 0;
        $this->runReconcile();
        $this->assertSame(0, $this->google->productCalls);
        $this->assertSame(0, PaymentAlert::query()->where('rule', 'play_grant_delayed')->count());
    }

    public function test_a_resolved_mismatch_alert_does_not_swallow_a_new_one(): void
    {
        [$user] = $this->scenario(['obfuscatedExternalAccountId' => str_repeat('0', 64)]);
        $this->assertSame('mismatch', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        PaymentAlert::query()->where('rule', 'play_mismatch')->update(['status' => PaymentAlert::RESOLVED]);

        $this->assertSame('mismatch', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);

        $this->assertSame(2, PaymentAlert::query()->where('rule', 'play_mismatch')->count());
        $this->assertSame(1, PaymentAlert::query()->where('rule', 'play_mismatch')->where('status', PaymentAlert::OPEN)->count());
    }

    public function test_the_referral_hook_fires_on_credit(): void
    {
        [$user, $row] = $this->scenario();
        $this->google->order = FakeGooglePlay::orderTotal('99');
        $referrer = $this->member();
        $codeId = DB::table('referral_codes')->insertGetId(['user_id' => $referrer->id, 'code' => 'ABCD2345', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('referrals')->insert([
            'referral_code_id' => $codeId, 'referrer_user_id' => $referrer->id, 'referred_user_id' => $user->id,
            'referrer_account_type' => 'boy', 'referred_account_type' => 'boy', 'source' => 'app', 'created_at' => now(), 'updated_at' => now(),
        ]);
        Queue::fake();

        $this->assertSame('credited', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);
        Queue::assertPushed(EvaluateReferral::class);
    }

    public function test_the_token_never_reaches_the_logs(): void
    {
        $lines = [];
        Log::listen(function (MessageLogged $event) use (&$lines): void {
            $lines[] = $event->message.' '.json_encode($event->context);
        });
        [$user, $row] = $this->scenario();
        $this->google->order = FakeGooglePlay::orderTotal('99');
        $this->google->consumeStatus = 500;
        $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');
        $this->service()->verify($this->member(), self::TOKEN, 'coins_starter_pack');
        $this->google->product = 500;
        $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');

        $this->assertNotEmpty($lines);
        foreach ($lines as $line) {
            $this->assertStringNotContainsString(self::TOKEN, $line);
            $this->assertStringNotContainsString(rawurlencode(self::TOKEN), $line);
        }
        $this->assertArrayNotHasKey('play_purchase_token', $row->fresh()->toArray());
    }

    public function test_reconcile_retries_the_consume_of_a_credited_row(): void
    {
        [$user, $row] = $this->scenario();
        $this->google->order = FakeGooglePlay::orderTotal('99');
        $this->google->consumeStatus = 500;
        $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');
        $this->google->consumeStatus = 200;

        $result = $this->service()->reconcile($row);

        $this->assertSame('credited', $result['outcome']);
        $this->assertTrue($result['consumed']);
        $this->assertNotNull($row->fresh()->play_consumed_at);
    }

    /**
     * A member, a created Play order row for starter-pack and Google answering a PURCHASED token for it.
     *
     * @param  array<string,mixed>  $overrides
     * @return array{0: User, 1: CoinPurchase}
     */
    private function scenario(array $overrides = []): array
    {
        $user = $this->member();
        $row = $this->playRow($user, $this->package(['code' => 'starter-pack', 'price_minor' => 9900, 'coin_amount' => 50, 'bonus_coins' => 5]));
        $this->google->product = FakeGooglePlay::purchase($user, $row, $overrides);

        return [$user, $row];
    }

    /** Test database only: lets a test build the same scenario again in one run. */
    private function resetOrders(): void
    {
        CoinPurchase::query()->delete();
        CoinPackage::query()->delete();
    }

    private function runReconcile(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'gpk');
        file_put_contents($file, '{}');
        config(['services.google_play.service_account_json' => $file]);
        try {
            $this->artisan('payments:reconcile-google-play')->assertSuccessful();
        } finally {
            @unlink($file);
        }
    }

    private function service(): GooglePlayPurchaseService
    {
        return $this->app->make(GooglePlayPurchaseService::class);
    }

    /** @param array<string,mixed> $attributes */
    private function package(array $attributes = []): CoinPackage
    {
        $this->seq++;

        return CoinPackage::query()->create([
            'code' => 'pack-'.$this->seq, 'name' => 'Pack '.$this->seq,
            'coin_amount' => 100, 'bonus_coins' => 0, 'price_minor' => 9900, 'currency_code' => 'INR', 'is_active' => true, 'display_order' => $this->seq,
            ...$attributes,
        ]);
    }

    private function member(): User
    {
        $user = User::factory()->create();
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    private function playRow(User $user, CoinPackage $package): CoinPurchase
    {
        $this->seq++;

        $row = (new CoinPurchase)->forceFill([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => $package->coin_amount, 'bonus_coins' => $package->bonus_coins, 'total_coins' => $package->coin_amount + $package->bonus_coins,
            'amount_minor' => $package->price_minor, 'currency' => 'INR', 'idempotency_key' => 'play-row-'.str_pad((string) $this->seq, 10, '0', STR_PAD_LEFT),
            'provider' => CoinPurchase::PROVIDER_GOOGLE_PLAY, 'mode' => null, 'platform' => 'android', 'status' => CoinPurchase::CREATED,
        ]);
        $row->save();

        return $row;
    }
}
