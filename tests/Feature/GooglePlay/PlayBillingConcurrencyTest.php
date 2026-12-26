<?php

declare(strict_types=1);

namespace Tests\Feature\GooglePlay;

use App\Models\AdminUser;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\PaymentAlert;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\Admin\CoinRevenueSettingsService;
use App\Services\Payments\CoinPurchaseService;
use App\Services\Payments\GooglePlay\Contracts\PlayAccessTokenProvider;
use App\Services\Payments\GooglePlay\ExternalTransactionReporter;
use App\Services\Payments\GooglePlay\GooglePlayClient;
use App\Services\Payments\GooglePlay\GooglePlayPurchaseService;
use App\Services\Payments\GooglePlay\GooglePlayVoidedPurchaseService;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\FakeGooglePlay;
use Tests\TestCase;

/**
 * Races of the Google Play billing backend, run as SIMULATED interleavings on the default (SQLite in-memory) test
 * connection. There is no isolated MySQL test database in this environment (the FinancialMySql* harness needs
 * FINANCIAL_MYSQL_ENABLED plus a luvzy_financial_test_* database), so no real parallelism and no real row locks are
 * exercised here. Instead a second actor (another verify, reconcile, sweep, report, expiry) runs to completion inside
 * a gap of the first one: FakeGooglePlay hooks fire while a Google call is in flight, which is exactly where the code
 * holds no DB lock (after the Google read, before the locked attach, after the credit commit, before play_consumed_at).
 * The locked sections themselves rely on lockForUpdate(), the unique indexes and the ledger idempotency key; the unique
 * indexes are asserted directly, row locking can only be proven on MySQL.
 */
final class PlayBillingConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'SECRET.play/token+race01';

    private const ORDER = 'GPA.3333-4444-5555-66666';

    private FakeGooglePlay $google;

    private int $seq = 0;

    private string $keyFile = '';

    private bool $taxSet = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keyFile = (string) tempnam(sys_get_temp_dir(), 'gpk');
        file_put_contents($this->keyFile, '{}');
        config([
            'services.google_play.package_name' => 'in.luvzy.app',
            'services.google_play.base_url' => 'https://androidpublisher.googleapis.com/androidpublisher/v3',
            'services.google_play.billing_enabled' => true,
            'services.google_play.accept_test_purchases' => true,
            'services.google_play.service_account_json' => $this->keyFile,
            'services.google_play.alternative_billing_enrolled' => true,
            'services.google_play.external_tx_admin_area_fallback' => 'Kerala',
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
        $this->app->forgetInstance(ExternalTransactionReporter::class);
        $this->google = new FakeGooglePlay;
        $this->google->register();
    }

    protected function tearDown(): void
    {
        if ($this->keyFile !== '' && is_file($this->keyFile)) {
            @unlink($this->keyFile);
        }
        parent::tearDown();
    }

    // ---- 1. same token verified twice ------------------------------------------------------------------------------

    public function test_back_to_back_verifies_of_one_token_credit_once(): void
    {
        [$user, $row] = $this->scenario();

        $first = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');
        $second = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');

        $this->assertSame('credited', $first['outcome']);
        $this->assertSame('credited', $second['outcome']);
        $this->assertCreditedOnce($user, $row, 55);
        $this->assertSame(1, $this->google->consumeCalls);
    }

    public function test_second_verify_completing_inside_the_gap_of_the_first_credits_once(): void
    {
        [$user, $row] = $this->scenario();
        $inner = null;
        // The first verify has read Google and is about to take the row lock: a second verify runs entirely in that gap.
        $this->google->hooks['order'] = function () use ($user, &$inner): void {
            $inner = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');
        };

        $outer = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');

        $this->assertSame('credited', $inner['outcome']);
        $this->assertSame('credited', $outer['outcome']);
        $this->assertTrue($outer['consumed']);
        $this->assertCreditedOnce($user, $row, 55);
        $this->assertSame(1, $this->google->consumeCalls, 'The outer call sees play_consumed_at already set.');
        $this->assertSame(0, PaymentAlert::query()->where('rule', 'play_mismatch')->count());
    }

    public function test_second_verify_running_between_credit_commit_and_consume_credits_once(): void
    {
        [$user, $row] = $this->scenario();
        $inner = null;
        // The first verify committed the credit and is calling consume: a second verify finds a credited, unconsumed row.
        $this->google->hooks['consume'] = function () use ($user, &$inner): void {
            $inner = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');
        };

        $outer = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');

        $this->assertSame('credited', $inner['outcome']);
        $this->assertSame('credited', $outer['outcome']);
        $this->assertTrue($outer['consumed']);
        $this->assertCreditedOnce($user, $row, 55);
        // Both may call consume (Google answers the second with an error that consumeIfNeeded swallows); never more.
        $this->assertLessThanOrEqual(2, $this->google->consumeCalls);
        $this->assertNotNull($row->fresh()->play_consumed_at);
    }

    // ---- 2. same token on two different rows -----------------------------------------------------------------------

    public function test_a_token_replayed_on_another_order_of_the_same_user_is_a_mismatch(): void
    {
        [$user, $a] = $this->scenario();
        $b = $this->playRow($user, $this->package(['code' => 'starter-pack-b', 'price_minor' => 9900, 'coin_amount' => 50, 'bonus_coins' => 5]));
        $this->google->order = FakeGooglePlay::orderTotal('99');
        $this->assertSame('credited', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);

        // Google would answer the same token for B's order only if the client lied: replay it against B's identity.
        $this->google->product = FakeGooglePlay::purchase($user, $b, ['orderId' => 'GPA.9999-0000-0000-00001']);
        $result = $this->service()->verify($user, self::TOKEN, 'coins_'.str_replace('-', '_', (string) $b->package_code));

        $this->assertSame('mismatch', $result['outcome']);
        $this->assertCreditedOnce($user, $a, 55);
        $this->assertSame(CoinPurchase::CREATED, $b->fresh()->status);
        $this->assertNull($b->fresh()->play_purchase_token_hash);
        $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$b->id)->count());
        $this->assertSame(1, PaymentAlert::query()->where('rule', 'play_mismatch')->count());
    }

    public function test_two_rows_racing_to_attach_the_same_token_only_one_wins(): void
    {
        [$user, $a] = $this->scenario();
        $b = $this->playRow($user, CoinPackage::query()->findOrFail($a->coin_package_id));
        $bodyForA = FakeGooglePlay::purchase($user, $a);
        $bodyForB = FakeGooglePlay::purchase($user, $b, ['orderId' => 'GPA.9999-0000-0000-00002']);
        $this->google->order = FakeGooglePlay::orderTotal('99');
        $this->google->product = $bodyForB;
        // B passed the "token not on another row" check and read its order; then A (same token) completes in the gap.
        // The token is attached to B before its order is read, so A (same token) finds it taken and loses.
        $loser = null;
        $this->google->hooks['order'] = function () use ($user, $bodyForA, &$loser): void {
            $this->google->product = $bodyForA;
            $loser = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');
        };

        $result = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');

        $this->assertSame('mismatch', $loser['outcome'] ?? null, 'The loser of the unique token hash must not credit.');
        $this->assertSame('credited', $result['outcome']);
        $this->assertNull($a->fresh()->play_purchase_token_hash);
        $this->assertNotSame(CoinPurchase::PAID, $a->fresh()->status);
        $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$a->id)->count());
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$b->id)->count());
        $this->assertSame(hash('sha256', self::TOKEN), $b->fresh()->play_purchase_token_hash);
        $this->assertSame(55, $this->balance($user));
    }

    public function test_the_unique_token_hash_index_rejects_a_second_row(): void
    {
        [$user, $a] = $this->scenario();
        $b = $this->playRow($user, $this->package());
        $hash = hash('sha256', self::TOKEN);
        DB::table('coin_purchases')->where('id', $a->id)->update(['play_purchase_token_hash' => $hash]);

        $this->expectException(QueryException::class);
        DB::table('coin_purchases')->where('id', $b->id)->update(['play_purchase_token_hash' => $hash]);
    }

    public function test_the_same_google_order_id_on_two_rows_credits_only_the_first(): void
    {
        [$user, $a] = $this->scenario();
        $b = $this->playRow($user, $this->package(['code' => 'starter-pack-b', 'price_minor' => 9900, 'coin_amount' => 50, 'bonus_coins' => 5]));
        $this->google->order = FakeGooglePlay::orderTotal('99');
        $this->assertSame('credited', $this->service()->verify($user, self::TOKEN, 'coins_starter_pack')['outcome']);

        // A different token but the same Google order id (a replayed order) on the second row.
        $this->google->product = FakeGooglePlay::purchase($user, $b);
        $result = $this->service()->verify($user, 'OTHER.token.2', 'coins_starter_pack_b');

        $this->assertSame('mismatch', $result['outcome']);
        $this->assertCreditedOnce($user, $a, 55);
        $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$b->id)->count());
        $this->assertSame(55, $this->balance($user));
    }

    // ---- 3. reconcile concurrent with an app verify ----------------------------------------------------------------

    public function test_reconcile_running_inside_the_gap_of_an_app_verify_credits_once(): void
    {
        [$user, $row] = $this->scenario(pendingToken: true);
        $inner = null;
        $this->google->hooks['order'] = function () use ($row, &$inner): void {
            $inner = $this->service()->reconcile($row);
        };

        $outer = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');

        $this->assertSame('credited', $inner['outcome']);
        $this->assertSame('credited', $outer['outcome']);
        $this->assertCreditedOnce($user, $row, 55);
        $this->assertSame(1, $this->google->consumeCalls);
    }

    public function test_app_verify_running_inside_the_gap_of_a_reconcile_credits_once(): void
    {
        [$user, $row] = $this->scenario(pendingToken: true);
        $inner = null;
        $this->google->hooks['order'] = function () use ($user, &$inner): void {
            $inner = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');
        };

        $outer = $this->service()->reconcile($row);

        $this->assertSame('credited', $inner['outcome']);
        $this->assertSame('credited', $outer['outcome']);
        $this->assertCreditedOnce($user, $row, 55);
        $this->assertSame(1, $this->google->consumeCalls);
    }

    public function test_reconcile_command_inside_the_gap_of_an_app_verify_credits_once(): void
    {
        [$user, $row] = $this->scenario(pendingToken: true);
        $this->google->hooks['order'] = function (): void {
            $this->artisan('payments:reconcile-google-play')->assertSuccessful();
        };

        $outer = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');

        $this->assertSame('credited', $outer['outcome']);
        $this->assertCreditedOnce($user, $row, 55);
        $this->assertSame(1, $this->google->consumeCalls);
    }

    public function test_reconcile_command_run_twice_credits_and_consumes_once(): void
    {
        [, $row] = $this->scenario(pendingToken: true);

        $this->artisan('payments:reconcile-google-play')->assertSuccessful();
        $this->artisan('payments:reconcile-google-play')->assertSuccessful();

        $this->assertCreditedOnce(User::query()->findOrFail($row->user_id), $row, 55);
        $this->assertSame(1, $this->google->consumeCalls);
    }

    public function test_an_expiry_sweep_running_in_the_gap_of_a_verify_still_credits_once(): void
    {
        [$user, $row] = $this->scenario();
        $this->google->hooks['order'] = function () use ($row): void {
            app(CoinPurchaseService::class)->expireIfUncredited($row);
        };

        $result = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');

        // The money is taken at Google, so an expired order still credits (once), as the Razorpay path does.
        $this->assertSame('credited', $result['outcome']);
        $this->assertCreditedOnce($user, $row, 55);
    }

    // ---- 4. consume fails after credit -----------------------------------------------------------------------------

    public function test_a_failed_consume_keeps_the_credit_and_reconcile_consumes_later_without_a_second_credit(): void
    {
        [$user, $row] = $this->scenario();
        $this->google->consumeStatus = 500;

        $result = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');

        $this->assertSame('credited', $result['outcome']);
        $this->assertFalse($result['consumed']);
        $fresh = $row->fresh();
        $this->assertSame(CoinPurchase::PAID, $fresh->status);
        $this->assertNull($fresh->play_consumed_at);
        $this->assertSame(55, $this->balance($user));

        // A retry of the same verify while consume is still failing must neither credit again nor mark consumed.
        $again = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');
        $this->assertSame('credited', $again['outcome']);
        $this->assertFalse($again['consumed']);
        $this->assertNull($row->fresh()->play_consumed_at);

        $this->google->consumeStatus = 200;
        $this->artisan('payments:reconcile-google-play')->assertSuccessful();
        $this->artisan('payments:reconcile-google-play')->assertSuccessful();

        $this->assertNotNull($row->fresh()->play_consumed_at);
        $this->assertCreditedOnce($user, $row, 55);
        $this->assertSame(3, $this->google->consumeCalls, 'Two failed attempts, then exactly one successful consume.');
    }

    public function test_reconcile_skips_the_consume_when_google_already_reports_it_consumed(): void
    {
        [$user, $row] = $this->scenario();
        $this->google->consumeStatus = 500;
        $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');
        $this->google->consumeStatus = 200;
        $this->google->product = FakeGooglePlay::purchase($user, $row, ['productLineItem' => [[
            'productId' => 'coins_starter_pack',
            'productOfferDetails' => ['quantity' => 1, 'consumptionState' => 'CONSUMPTION_STATE_CONSUMED'],
        ]]]);
        $before = $this->google->consumeCalls;

        $this->artisan('payments:reconcile-google-play')->assertSuccessful();

        $this->assertSame($before, $this->google->consumeCalls);
        $this->assertNotNull($row->fresh()->play_consumed_at);
        $this->assertCreditedOnce($user, $row, 55);
    }

    // ---- 5. voided sweeps ------------------------------------------------------------------------------------------

    public function test_a_void_seen_while_the_row_is_still_being_credited_claws_back_once_after_the_credit(): void
    {
        [$user, $row] = $this->scenario(pendingToken: true);
        $this->google->voidedPages[''] = ['voidedPurchases' => [$this->void(self::TOKEN, self::ORDER)]];
        // The sweep lists the void while the row is uncredited (status processing): the refund is deferred, nothing is clawed back.
        $counts = app(GooglePlayVoidedPurchaseService::class)->sweep();
        $this->assertSame(1, $counts['deferred']);
        $this->assertSame(0, $this->balance($user));
        $this->assertSame([], (array) ($row->fresh()->applied_refund_ids ?? []));

        $this->service()->reconcile($row);
        $this->assertSame(55, $this->balance($user));

        $this->artisan('payments:sweep-google-play-voided')->assertSuccessful();
        $this->artisan('payments:sweep-google-play-voided')->assertSuccessful();

        $fresh = $row->fresh();
        $this->assertSame(55, (int) $fresh->coins_clawed_back);
        $this->assertSame(['gpv:'.self::ORDER], $fresh->applied_refund_ids);
        $this->assertSame(0, $this->balance($user));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$row->id)->count());
        $this->assertSame(1, $this->clawbackEntries($row), 'One clawback ledger entry, never two.');
    }

    public function test_a_sweep_running_between_credit_commit_and_consume_claws_back_once(): void
    {
        [$user, $row] = $this->scenario();
        $this->google->voidedPages[''] = ['voidedPurchases' => [$this->void(self::TOKEN, self::ORDER)]];
        $this->google->hooks['consume'] = function (): void {
            $this->artisan('payments:sweep-google-play-voided')->assertSuccessful();
        };

        $result = $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');
        $this->artisan('payments:sweep-google-play-voided')->assertSuccessful();

        $this->assertSame('credited', $result['outcome']);
        $fresh = $row->fresh();
        $this->assertSame(CoinPurchase::REFUNDED, $fresh->status);
        $this->assertSame(55, (int) $fresh->coins_clawed_back);
        $this->assertSame(0, $this->balance($user));
        $this->assertSame(1, $this->clawbackEntries($row));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$row->id)->count());
    }

    public function test_the_same_void_arriving_in_two_overlapping_sweeps_claws_back_once(): void
    {
        [$user, $row] = $this->scenario();
        $this->google->order = FakeGooglePlay::orderTotal('99');
        $this->service()->verify($user, self::TOKEN, 'coins_starter_pack');
        $this->google->voidedPages[''] = ['voidedPurchases' => [
            $this->void(self::TOKEN, self::ORDER),
            $this->void(self::TOKEN, self::ORDER), // also listed twice in one page
        ]];
        // A second sweep runs to completion while the first one waits for Google's answer.
        $this->google->hooks['voided'] = function (): void {
            $this->artisan('payments:sweep-google-play-voided')->assertSuccessful();
        };

        $this->artisan('payments:sweep-google-play-voided')->assertSuccessful();

        $fresh = $row->fresh();
        $this->assertSame(55, (int) $fresh->coins_clawed_back);
        $this->assertSame(['gpv:'.self::ORDER], $fresh->applied_refund_ids);
        $this->assertSame(0, $this->balance($user));
        $this->assertSame(1, $this->clawbackEntries($row));
    }

    // ---- 6. order creation -----------------------------------------------------------------------------------------

    public function test_the_same_idempotency_key_twice_creates_one_row(): void
    {
        $user = $this->member();
        $package = $this->package();

        $a = app(CoinPurchaseService::class)->createPlayOrder($user, $package->id, 'play-race-key-0001');
        $b = app(CoinPurchaseService::class)->createPlayOrder($user, $package->id, 'play-race-key-0001');

        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, CoinPurchase::query()->where('user_id', $user->id)->count());
    }

    public function test_losing_the_idempotency_insert_race_returns_the_winners_row(): void
    {
        $user = $this->member();
        $package = $this->package();
        $winner = null;
        $selects = 0;
        // The second lookup of the key (right before the insert transaction) finds nothing; then a competing request inserts the row.
        DB::listen(function ($query) use (&$selects, &$winner, $user, $package): void {
            if ($winner === null && str_contains($query->sql, 'from "coin_purchases"') && str_contains($query->sql, '"idempotency_key"') && str_starts_with(strtolower($query->sql), 'select')) {
                $selects++;
                if ($selects === 2) {
                    $winner = $this->playRow($user, $package, 'play-race-key-0002');
                }
            }
        });

        $result = app(CoinPurchaseService::class)->createPlayOrder($user, $package->id, 'play-race-key-0002');

        $this->assertNotNull($winner, 'The competing insert must have been simulated.');
        $this->assertSame($winner->id, $result->id);
        $this->assertSame(1, CoinPurchase::query()->where('user_id', $user->id)->count());
    }

    public function test_the_idempotency_key_is_unique_per_user_in_the_database(): void
    {
        $user = $this->member();
        $package = $this->package();
        $this->playRow($user, $package, 'play-race-key-0003');

        $this->expectException(QueryException::class);
        $this->playRow($user, $package, 'play-race-key-0003');
    }

    public function test_different_keys_for_the_welcome_pack_leave_only_one_open_welcome_order(): void
    {
        $user = $this->member();
        $welcome = $this->package(['code' => 'welcome-pack', 'is_first_purchase_only' => true]);
        $service = app(CoinPurchaseService::class);

        $one = $service->createPlayOrder($user, $welcome->id, 'play-race-welcome-1');
        $two = $service->createPlayOrder($user, $welcome->id, 'play-race-welcome-2');
        $three = $service->createPlayOrder($user, $welcome->id, 'play-race-welcome-3');

        $this->assertSame(CoinPurchase::EXPIRED, $one->fresh()->status);
        $this->assertSame(CoinPurchase::EXPIRED, $two->fresh()->status);
        $this->assertSame(CoinPurchase::CREATED, $three->fresh()->status);
        $this->assertSame(1, CoinPurchase::query()->where('user_id', $user->id)->where('status', CoinPurchase::CREATED)->count());
    }

    public function test_a_welcome_order_turning_processing_just_before_a_second_order_blocks_the_second(): void
    {
        $user = $this->member();
        $welcome = $this->package(['code' => 'welcome-pack', 'is_first_purchase_only' => true]);
        $service = app(CoinPurchaseService::class);
        $first = $service->createPlayOrder($user, $welcome->id, 'play-race-welcome-4');
        $armed = true;
        // The member's first order gets its token (PROCESSING) after the replay check but before the eligibility lock.
        DB::listen(function ($query) use (&$armed, $first): void {
            if ($armed && str_contains($query->sql, 'from "users"')) {
                $armed = false;
                DB::table('coin_purchases')->where('id', $first->id)->update(['status' => CoinPurchase::PROCESSING, 'created_at' => now()]);
            }
        });

        try {
            $service->createPlayOrder($user, $welcome->id, 'play-race-welcome-5');
            $this->fail('A second welcome order must be refused while the first is processing.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('package_id', $exception->errors());
        }

        $this->assertSame(0, CoinPurchase::query()->where('idempotency_key', 'play-race-welcome-5')->count());
    }

    public function test_a_second_paid_welcome_order_is_refused_closed_once_a_welcome_was_already_credited(): void
    {
        $user = $this->member();
        $welcome = $this->package(['code' => 'welcome-pack', 'is_first_purchase_only' => true, 'coin_amount' => 50, 'bonus_coins' => 5, 'price_minor' => 9900]);
        $service = app(CoinPurchaseService::class);
        $first = $service->createPlayOrder($user, $welcome->id, 'play-race-welcome-6');
        $second = $service->createPlayOrder($user, $welcome->id, 'play-race-welcome-7'); // expires $first
        $this->assertSame(CoinPurchase::EXPIRED, $first->fresh()->status);

        // Both are paid at Google (a double tap on a stale launch): the first credits, the second is refused closed (Google refunds it).
        $this->google->order = FakeGooglePlay::orderTotal('99');
        $this->google->product = FakeGooglePlay::purchase($user, $second, ['orderId' => 'GPA.1000-0000-0000-00001']);
        $this->assertSame('credited', $this->service()->verify($user, 'tok-second', 'coins_welcome_pack')['outcome']);
        $this->google->product = FakeGooglePlay::purchase($user, $first, ['orderId' => 'GPA.1000-0000-0000-00002']);
        $this->assertSame('order_closed', $this->service()->verify($user, 'tok-first', 'coins_welcome_pack')['outcome']);

        $this->assertSame(0, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$first->id)->count());
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$second->id)->count());
        $this->assertNull($first->fresh()->play_purchase_token_hash);
        $this->assertSame(1, PaymentAlert::query()->where('rule', 'play_order_closed')->where('coin_purchase_id', $first->id)->count());
        // Replaying either verify never adds a second credit.
        $this->service()->verify($user, 'tok-first', 'coins_welcome_pack');
        $this->service()->verify($user, 'tok-second', 'coins_welcome_pack');
        $this->assertSame(55, $this->balance($user));
    }

    // ---- 7. external transaction reporter --------------------------------------------------------------------------

    public function test_the_report_command_run_twice_posts_once(): void
    {
        $row = $this->razorpayRow();

        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();
        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();

        $this->assertCount(1, $this->google->externalCreates);
        $this->assertSame('lvz_cp_'.$row->id, $this->google->externalCreates[0]['id']);
        $this->assertSame('reported', $row->fresh()->play_report_status);
    }

    public function test_a_stale_row_reported_a_second_time_gets_a_409_resolved_to_reported(): void
    {
        $row = $this->razorpayRow();
        $stale = CoinPurchase::query()->findOrFail($row->id);
        $reporter = app(ExternalTransactionReporter::class);

        $reporter->report($row);
        // Another runner still holds the old (pending) copy: Google already has the id and answers 409.
        $this->google->externalCreate = 409;
        $this->google->externalGet = ['externalTransactionId' => 'lvz_cp_'.$row->id];
        $reporter->report($stale);

        $this->assertCount(2, $this->google->externalCreates);
        $this->assertSame($this->google->externalCreates[0]['id'], $this->google->externalCreates[1]['id'], 'Same externalTransactionId, so Google deduplicates.');
        $this->assertSame(1, $this->google->externalGetCalls);
        $fresh = $row->fresh();
        $this->assertSame('reported', $fresh->play_report_status);
        $this->assertSame(0, (int) $fresh->play_report_attempts);
        $this->assertNull($fresh->play_report_error);
        $this->assertSame(0, PaymentAlert::query()->where('rule', 'play_report_failed')->count());
    }

    public function test_two_reporters_overlapping_in_flight_use_one_external_id_and_end_reported(): void
    {
        $row = $this->razorpayRow();
        $other = CoinPurchase::query()->findOrFail($row->id);
        $reporter = app(ExternalTransactionReporter::class);
        // While the first POST is in flight, a second runner picks up the same pending row.
        $this->google->hooks['externalCreate'] = function () use ($reporter, $other): void {
            $this->google->externalCreate = 409;
            $this->google->externalGet = ['externalTransactionId' => 'lvz_cp_'.$other->id];
            $reporter->report($other);
            $this->google->externalCreate = [];
        };

        $reporter->report($row);

        $this->assertCount(2, $this->google->externalCreates);
        $this->assertSame('lvz_cp_'.$row->id, $this->google->externalCreates[0]['id']);
        $this->assertSame('lvz_cp_'.$row->id, $this->google->externalCreates[1]['id']);
        $this->assertSame('reported', $row->fresh()->play_report_status);
        $this->assertSame(0, PaymentAlert::query()->where('rule', 'play_report_failed')->count());
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    private function assertCreditedOnce(User $user, CoinPurchase $row, int $coins): void
    {
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$row->id)->count(), 'Exactly one credit ledger entry.');
        $this->assertSame($coins, (int) WalletLedgerEntry::query()->where('idempotency_key', 'coin-purchase:'.$row->id)->value('units'));
        $this->assertSame($coins, $this->balance($user), 'The wallet is credited once.');
        $fresh = $row->fresh();
        $this->assertSame(CoinPurchase::PAID, $fresh->status);
        $this->assertSame(self::ORDER, $fresh->provider_payment_id);
        $this->assertSame(hash('sha256', self::TOKEN), $fresh->play_purchase_token_hash);
        $this->assertSame(1, WalletLedgerEntry::query()->count() - $this->otherEntries($row), 'No other ledger rows besides the credit.');
    }

    /** Ledger rows that are not this row's credit (none expected in the single-row scenarios). */
    private function otherEntries(CoinPurchase $row): int
    {
        return WalletLedgerEntry::query()->where('idempotency_key', '!=', 'coin-purchase:'.$row->id)->count();
    }

    private function clawbackEntries(CoinPurchase $row): int
    {
        return WalletLedgerEntry::query()->where('idempotency_key', 'like', 'coin-purchase:'.$row->id.':refund:%')->count();
    }

    private function balance(User $user): int
    {
        return (int) app(MemberWalletService::class)->coinWallet($user)->fresh()->balance_units;
    }

    /**
     * A member, a created Play order row for starter-pack and Google answering a PURCHASED token for it.
     *
     * @return array{0: User, 1: CoinPurchase}
     */
    private function scenario(bool $pendingToken = false): array
    {
        $user = $this->member();
        $row = $this->playRow($user, $this->package(['code' => 'starter-pack', 'price_minor' => 9900, 'coin_amount' => 50, 'bonus_coins' => 5]));
        $this->google->product = FakeGooglePlay::purchase($user, $row);
        $this->google->order = FakeGooglePlay::orderTotal('99');
        if ($pendingToken) {
            // As left behind by a PENDING purchase: token attached, row processing, nothing credited.
            $row->forceFill(['play_purchase_token' => self::TOKEN, 'play_purchase_token_hash' => hash('sha256', self::TOKEN), 'status' => CoinPurchase::PROCESSING])->save();
        }

        return [$user, $row->fresh()];
    }

    private function service(): GooglePlayPurchaseService
    {
        return $this->app->make(GooglePlayPurchaseService::class);
    }

    /** @return array<string,mixed> */
    private function void(string $token, string $orderId): array
    {
        return ['purchaseToken' => $token, 'orderId' => $orderId, 'voidedTimeMillis' => (string) now()->getTimestampMs(), 'voidedSource' => 1, 'voidedReason' => 1, 'voidedQuantity' => 1];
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

    private function playRow(User $user, CoinPackage $package, ?string $key = null): CoinPurchase
    {
        $this->seq++;

        $row = (new CoinPurchase)->forceFill([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => $package->coin_amount, 'bonus_coins' => $package->bonus_coins, 'total_coins' => $package->coin_amount + $package->bonus_coins,
            'amount_minor' => $package->price_minor, 'currency' => 'INR', 'idempotency_key' => $key ?? 'play-row-'.str_pad((string) $this->seq, 10, '0', STR_PAD_LEFT),
            'provider' => CoinPurchase::PROVIDER_GOOGLE_PLAY, 'mode' => null, 'platform' => 'android', 'status' => CoinPurchase::CREATED,
        ]);
        $row->save();

        return $row;
    }

    private function razorpayRow(): CoinPurchase
    {
        $this->seq++;
        if (! $this->taxSet) {
            $this->taxSet = true;
            $admin = AdminUser::query()->create(['name' => 'A', 'email' => 'a@example.test', 'password' => bcrypt('x')]);
            app(CoinRevenueSettingsService::class)->record('tax.customer_sale_percent', 'tax', '18.00', 'decimal', now()->subDays(2), true, $admin->id, 'test');
            app(CoinRevenueSettingsService::class)->record('tax.customer_sale_basis', 'tax', 'inclusive', 'string', now()->subDays(2), true, $admin->id, 'test');
        }
        $user = User::factory()->create();
        $package = CoinPackage::query()->firstOrCreate(['code' => 'ext-pack'], [
            'name' => 'Ext', 'coin_amount' => 100, 'bonus_coins' => 10, 'price_minor' => 49900, 'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1,
        ]);
        $row = (new CoinPurchase)->forceFill([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 49900, 'currency' => 'INR',
            'idempotency_key' => 'ext-race-'.str_pad((string) $this->seq, 10, '0', STR_PAD_LEFT),
            'provider' => 'razorpay', 'mode' => 'live', 'platform' => 'android', 'status' => CoinPurchase::PAID, 'paid_at' => now()->subMinutes(5),
            'play_external_transaction_token' => 'SECRET-ext-token-race', 'play_report_status' => 'pending', 'provider_order_id' => 'order_ext_'.$this->seq,
        ]);
        $row->save();

        return $row;
    }
}
