<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\CoinPurchase;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

/** Admin visibility of Google Play purchases: provider details, no token exposure, no Razorpay actions. */
final class AdminGooglePlayPaymentTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    private const TOKEN = 'play-token-PLAINTEXT-MARKER-5b21';

    private const TOKEN_HASH = 'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    protected function tearDown(): void
    {
        WalletAccount::clearBootedModels();
        WalletLedgerEntry::clearBootedModels();
        parent::tearDown();
    }

    private function playPurchase(): CoinPurchase
    {
        return $this->purchase($this->member(), [
            'provider' => CoinPurchase::PROVIDER_GOOGLE_PLAY, 'provider_order_id' => null, 'provider_payment_id' => 'GPA.1234-5678-9012-34567',
            'mode' => 'live', 'platform' => 'android', 'play_purchase_token' => self::TOKEN, 'play_purchase_token_hash' => self::TOKEN_HASH,
            'play_consumed_at' => now(),
        ]);
    }

    public function test_show_exposes_play_details_without_token_or_hash(): void
    {
        $purchase = $this->playPurchase();
        $this->loginAs('super-admin');

        $response = $this->get('/admin/payments/'.$purchase->id)->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Payments/Show')
            ->where('purchase.providerLabel', 'Google Play')
            ->where('purchase.isGooglePlay', true)
            ->where('purchase.paymentId', 'GPA.1234-5678-9012-34567')
            ->where('purchase.mode', 'live')
            ->where('purchase.purchaseTokenStored', true)
            ->whereNot('purchase.playConsumedAt', null)
            ->where('can.refund', false)
            ->where('can.reconcile', false)
            ->where('can.reconcileAvailable', false));

        $json = json_encode($response->viewData('page'), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(self::TOKEN, $json);
        $this->assertStringNotContainsString(self::TOKEN_HASH, $json);
        $this->assertStringNotContainsString(substr(self::TOKEN_HASH, 0, 12), $json);
        $this->assertStringNotContainsString('play_purchase_token', $json);
    }

    public function test_token_stored_is_false_without_hash(): void
    {
        $purchase = $this->playPurchase();
        $purchase->forceFill(['play_purchase_token_hash' => null, 'play_consumed_at' => null])->save();
        $this->loginAs('super-admin');

        $this->get('/admin/payments/'.$purchase->id)->assertInertia(fn (Assert $page) => $page
            ->where('purchase.purchaseTokenStored', false)
            ->where('purchase.playConsumedAt', null));
    }

    public function test_index_lists_play_row_without_token(): void
    {
        $this->playPurchase();
        $this->loginAs('super-admin');

        $response = $this->get('/admin/payments')->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Payments/Index')
            ->where('purchases.data.0.providerLabel', 'Google Play')
            ->where('purchases.data.0.isGooglePlay', true)
            ->where('purchases.data.0.paymentId', 'GPA.1234-5678-9012-34567'));

        $json = json_encode($response->viewData('page'), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(self::TOKEN, $json);
        $this->assertStringNotContainsString(self::TOKEN_HASH, $json);
    }

    public function test_refund_and_reconcile_refuse_play_rows(): void
    {
        $purchase = $this->playPurchase();
        $this->loginAs('super-admin');
        Http::fake();

        $this->post('/admin/payments/'.$purchase->id.'/refunds', ['amount' => 100, 'reason' => 'Customer asked for money back', 'idempotency_key' => (string) Str::uuid()])
            ->assertStatus(422);
        $this->post('/admin/payments/'.$purchase->id.'/reconcile')->assertStatus(422);

        Http::assertNothingSent();
        $purchase->refresh();
        $this->assertSame(CoinPurchase::PAID, $purchase->status);
        $this->assertSame(0, (int) $purchase->refunded_minor);
    }

    public function test_razorpay_row_keeps_razorpay_labels_and_actions(): void
    {
        $purchase = $this->purchase($this->member(), ['mode' => 'test']);
        $this->loginAs('super-admin');

        $this->get('/admin/payments/'.$purchase->id)->assertInertia(fn (Assert $page) => $page
            ->where('purchase.providerLabel', 'Razorpay')
            ->where('purchase.isGooglePlay', false)
            ->where('purchase.purchaseTokenStored', false)
            ->where('can.refund', true)
            ->where('can.reconcile', true));
    }
}
