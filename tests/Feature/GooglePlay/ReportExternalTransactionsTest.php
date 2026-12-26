<?php

declare(strict_types=1);

namespace Tests\Feature\GooglePlay;

use App\Models\AdminUser;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\PaymentAlert;
use App\Models\User;
use App\Services\Admin\CoinRevenueSettingsService;
use App\Services\Payments\CoinPurchaseService;
use App\Services\Payments\GooglePlay\Contracts\PlayAccessTokenProvider;
use App\Services\Payments\GooglePlay\ExternalTransactionReporter;
use App\Services\Payments\GooglePlay\GooglePlayClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeGooglePlay;
use Tests\TestCase;

final class ReportExternalTransactionsTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'SECRET-ext-token-0001';

    private FakeGooglePlay $google;

    private int $seq = 0;

    private string $keyFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keyFile = (string) tempnam(sys_get_temp_dir(), 'gpk');
        file_put_contents($this->keyFile, '{}');
        config([
            'services.google_play.package_name' => 'in.luvzy.app',
            'services.google_play.service_account_json' => $this->keyFile,
            'services.google_play.base_url' => 'https://androidpublisher.googleapis.com/androidpublisher/v3',
            'services.google_play.billing_enabled' => true,
            'services.google_play.alternative_billing_enrolled' => true,
            'services.google_play.external_tx_admin_area_fallback' => 'Kerala',
            'services.google_play.report_max_attempts' => 3,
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
        @unlink($this->keyFile);
        parent::tearDown();
    }

    public function test_settle_marks_live_android_pending_and_test_mode_never_reported(): void
    {
        $this->setTax('18.00', 'inclusive');
        $live = $this->row(['status' => CoinPurchase::CREATED, 'paid_at' => null, 'play_report_status' => null]);
        $test = $this->row(['status' => CoinPurchase::CREATED, 'paid_at' => null, 'play_report_status' => null, 'mode' => 'test']);
        $website = $this->row(['status' => CoinPurchase::CREATED, 'paid_at' => null, 'play_report_status' => null, 'platform' => 'website', 'play_external_transaction_token' => null]);

        $service = app(CoinPurchaseService::class);
        $service->settle($live, 'pay_live_1');
        $service->settle($test, 'pay_test_1');
        $service->settle($website, 'pay_web_1');

        $this->assertSame('pending', $live->fresh()->play_report_status);
        $this->assertSame(CoinPurchase::PLAY_REPORT_TEST_MODE, $test->fresh()->play_report_status);
        $this->assertNull($website->fresh()->play_report_status);

        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();
        $this->assertCount(1, $this->google->externalCreates);
        $this->assertSame('lvz_cp_'.$live->id, $this->google->externalCreates[0]['id']);
        $this->assertSame(CoinPurchase::PLAY_REPORT_TEST_MODE, $test->fresh()->play_report_status);
    }

    public function test_body_shape_and_18_percent_split_sum_exactly(): void
    {
        $this->setTax('18.00', 'inclusive');
        $row = $this->row(['amount_minor' => 49900]);

        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();

        $call = $this->google->externalCreates[0];
        $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_-]{1,63}$/', $call['id']);
        $body = $call['body'];
        $pre = (int) $body['originalPreTaxAmount']['priceMicros'];
        $tax = (int) $body['originalTaxAmount']['priceMicros'];
        $this->assertSame(499_000_000, $pre + $tax);
        $this->assertSame(422_881_356, $pre); // 499 / 1.18 = 422.881356...
        $this->assertSame('INR', $body['originalPreTaxAmount']['currency']);
        $this->assertSame(self::TOKEN, $body['oneTimeTransaction']['externalTransactionToken']);
        $this->assertSame(['regionCode' => 'IN', 'administrativeArea' => 'Kerala'], $body['userTaxAddress']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $body['transactionTime']);
        $fresh = $row->fresh();
        $this->assertSame('reported', $fresh->play_report_status);
        $this->assertNotNull($fresh->play_reported_at);
        $this->assertSame('lvz_cp_'.$row->id, $fresh->play_external_transaction_id);
    }

    public function test_missing_tax_percent_sends_nothing_alerts_once_and_is_retried_once_configured(): void
    {
        $row = $this->row(['amount_minor' => 49900]);

        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();
        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();

        $this->assertCount(0, $this->google->externalCreates);
        $fresh = $row->fresh();
        $this->assertSame('failed', $fresh->play_report_status);
        $this->assertSame('missing_tax_settings', $fresh->play_report_error);
        $this->assertSame(0, (int) $fresh->play_report_attempts);
        $this->assertSame(1, PaymentAlert::query()->where('rule', 'play_report_failed')->count());

        $this->setTax('18.00', 'inclusive');
        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();

        $this->assertCount(1, $this->google->externalCreates);
        $this->assertSame('reported', $row->fresh()->play_report_status);
    }

    public function test_an_unset_basis_blocks_reporting_like_a_missing_percent_until_it_is_configured(): void
    {
        $admin = AdminUser::query()->firstOrCreate(['email' => 'a@example.test'], ['name' => 'A', 'password' => bcrypt('x')]);
        $settings = app(CoinRevenueSettingsService::class);
        $settings->record('tax.customer_sale_percent', 'tax', '18.00', 'decimal', now()->subDays(2), true, $admin->id, 'test');
        $row = $this->row(['amount_minor' => 49900]);

        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();

        $this->assertCount(0, $this->google->externalCreates);
        $fresh = $row->fresh();
        $this->assertSame('failed', $fresh->play_report_status);
        $this->assertSame('missing_tax_settings', $fresh->play_report_error);
        $this->assertSame(0, (int) $fresh->play_report_attempts);

        $settings->record('tax.customer_sale_basis', 'tax', 'inclusive', 'string', now()->subDays(2), true, $admin->id, 'test');
        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();

        $body = $this->google->externalCreates[0]['body'];
        $this->assertSame(499_000_000, (int) $body['originalPreTaxAmount']['priceMicros'] + (int) $body['originalTaxAmount']['priceMicros']);
        $this->assertSame('422881356', $body['originalPreTaxAmount']['priceMicros']);
        $this->assertSame('reported', $row->fresh()->play_report_status);
    }

    public function test_hundreds_of_blocked_rows_never_starve_a_pending_row(): void
    {
        // Blocked: no tax settings yet, 350 older rows already failed with missing_tax_settings.
        for ($i = 0; $i < 350; $i++) {
            $this->row(['play_report_status' => 'failed', 'play_report_error' => 'missing_tax_settings']);
        }
        $this->setTax('18.00', 'inclusive');
        // Settings now exist, but a newer pending row sits behind all the old blocked ids.
        $pending = $this->row();
        config(['services.google_play.external_tx_admin_area_fallback' => 'Kerala']);

        $this->artisan('payments:report-play-external-transactions', ['--limit' => 1])->assertSuccessful();

        $this->assertCount(1, $this->google->externalCreates);
        $this->assertSame('lvz_cp_'.$pending->id, $this->google->externalCreates[0]['id']);
        $this->assertSame('reported', $pending->fresh()->play_report_status);
    }

    public function test_blocked_rows_that_stay_blocked_cannot_hide_a_pending_one_without_any_tax_settings(): void
    {
        for ($i = 0; $i < 350; $i++) {
            $this->row(['play_report_status' => 'failed', 'play_report_error' => 'missing_tax_settings']);
        }
        $pending = $this->row();

        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();

        // Nothing can be sent without tax settings, but the pending row WAS looked at (and parked as blocked).
        $this->assertCount(0, $this->google->externalCreates);
        $this->assertSame('missing_tax_settings', $pending->fresh()->play_report_error);
    }

    public function test_a_permanently_failed_row_is_never_picked_again(): void
    {
        $this->setTax('18.00', 'inclusive');
        $this->row(['play_report_status' => 'failed', 'play_report_error' => 'INVALID_ARGUMENT']);

        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();

        $this->assertCount(0, $this->google->externalCreates);
    }

    public function test_conflict_is_confirmed_with_get_and_marked_reported(): void
    {
        $this->setTax('18.00', 'inclusive');
        $row = $this->row();
        $this->google->externalCreate = 409;
        $this->google->externalGet = ['externalTransactionId' => 'lvz_cp_'.$row->id];

        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();

        $this->assertSame(1, $this->google->externalGetCalls);
        $this->assertSame('reported', $row->fresh()->play_report_status);
    }

    public function test_retryable_error_counts_attempts_then_fails_once_with_one_alert(): void
    {
        $this->setTax('18.00', 'inclusive');
        $row = $this->row();
        $this->google->externalCreate = 503;

        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();
        $fresh = $row->fresh();
        $this->assertSame('pending', $fresh->play_report_status);
        $this->assertSame(1, $fresh->play_report_attempts);
        $this->assertSame('INTERNAL', $fresh->play_report_error);
        $this->assertStringNotContainsString(self::TOKEN, (string) $fresh->play_report_error);

        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();
        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();
        $fresh = $row->fresh();
        $this->assertSame('failed', $fresh->play_report_status);
        $this->assertSame(3, $fresh->play_report_attempts);
        $this->assertSame(1, PaymentAlert::query()->where('rule', 'play_report_failed')->count());

        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();
        $this->assertSame(3, $this->google->externalGetCalls + count($this->google->externalCreates));
        $this->assertSame(1, PaymentAlert::query()->where('rule', 'play_report_failed')->count());
    }

    public function test_non_retryable_error_fails_with_alert(): void
    {
        $this->setTax('18.00', 'inclusive');
        $row = $this->row();
        $this->google->externalCreate = 400;

        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();

        $this->assertSame('failed', $row->fresh()->play_report_status);
        $this->assertSame(1, PaymentAlert::query()->where('rule', 'play_report_failed')->count());
    }

    public function test_missing_region_blocks_without_calling_google(): void
    {
        $this->setTax('18.00', 'inclusive');
        config(['services.google_play.external_tx_admin_area_fallback' => null]);
        $row = $this->row();

        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();
        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();

        $this->assertCount(0, $this->google->externalCreates);
        $fresh = $row->fresh();
        $this->assertSame('failed', $fresh->play_report_status);
        $this->assertSame('missing_tax_region', $fresh->play_report_error);
        $this->assertSame(0, $fresh->play_report_attempts);
        $this->assertSame(1, PaymentAlert::query()->where('rule', 'play_report_failed')->count());

        // Owner sets the fallback: the blocked row is picked up again.
        config(['services.google_play.external_tx_admin_area_fallback' => 'Kerala']);
        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();
        $this->assertSame('reported', $row->fresh()->play_report_status);
    }

    public function test_website_test_google_play_and_sideload_rows_are_ignored(): void
    {
        $this->row(['platform' => 'website']);
        $this->row(['mode' => 'test']);
        $this->row(['provider' => CoinPurchase::PROVIDER_GOOGLE_PLAY]);
        $this->row(['play_report_status' => 'sideload_test']);
        $this->row(['play_report_status' => CoinPurchase::PLAY_REPORT_TEST_MODE]);

        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();

        $this->assertCount(0, $this->google->externalCreates);
        $reporter = app(ExternalTransactionReporter::class);
        foreach (CoinPurchase::query()->get() as $row) {
            $this->assertFalse($reporter->shouldReport($row));
        }
    }

    public function test_command_skips_when_not_enrolled(): void
    {
        config(['services.google_play.alternative_billing_enrolled' => false]);
        $row = $this->row();

        $this->artisan('payments:report-play-external-transactions')->assertSuccessful();

        $this->assertCount(0, $this->google->externalCreates);
        $this->assertSame('pending', $row->fresh()->play_report_status);
    }

    private function setTax(string $percent, string $basis): void
    {
        $admin = AdminUser::query()->firstOrCreate(['email' => 'a@example.test'], ['name' => 'A', 'password' => bcrypt('x')]);
        $settings = app(CoinRevenueSettingsService::class);
        $settings->record('tax.customer_sale_percent', 'tax', $percent, 'decimal', now()->subDays(2), true, $admin->id, 'test');
        $settings->record('tax.customer_sale_basis', 'tax', $basis, 'string', now()->subDays(2), true, $admin->id, 'test');
    }

    /** @param array<string,mixed> $attributes */
    private function row(array $attributes = []): CoinPurchase
    {
        $this->seq++;
        $user = User::factory()->create();
        $package = CoinPackage::query()->firstOrCreate(['code' => 'starter-pack'], [
            'name' => 'Starter', 'coin_amount' => 100, 'bonus_coins' => 10, 'price_minor' => 49900, 'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1,
        ]);

        $row = (new CoinPurchase)->forceFill(array_replace([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110, 'amount_minor' => 49900, 'currency' => 'INR',
            'idempotency_key' => 'ext-row-'.str_pad((string) $this->seq, 10, '0', STR_PAD_LEFT),
            'provider' => 'razorpay', 'mode' => 'live', 'platform' => 'android', 'status' => CoinPurchase::PAID, 'paid_at' => now()->subMinutes(5),
            'play_external_transaction_token' => self::TOKEN, 'play_report_status' => 'pending',
            'provider_order_id' => 'order_ext_'.$this->seq,
        ], $attributes));
        $row->save();

        return $row;
    }
}
