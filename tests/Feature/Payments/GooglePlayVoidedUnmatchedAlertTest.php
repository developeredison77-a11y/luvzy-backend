<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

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

final class GooglePlayVoidedUnmatchedAlertTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'SECRET.play/token+0001';

    private FakeGooglePlay $google;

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

    public function test_two_unmatched_voids_create_one_open_alert_and_a_later_sweep_bumps_its_count(): void
    {
        $this->google->voidedPages[''] = ['voidedPurchases' => [
            $this->void('unknown-token-1', 'GPA.1111-1111-1111-11111'),
            $this->void('unknown-token-2', 'GPA.2222-2222-2222-22222'),
        ]];

        $first = $this->sweeper()->sweep();

        $this->assertSame(2, $first['unmatched']);
        $alert = PaymentAlert::query()->where('rule', 'play_void_unmatched')->sole();
        $this->assertSame(1, PaymentAlert::query()->count());
        $this->assertSame(PaymentAlert::OPEN, $alert->status);
        $this->assertNull($alert->user_id);
        $this->assertNull($alert->coin_purchase_id);
        $this->assertSame(2, $alert->count);
        $this->assertSame(1440, $alert->window_minutes);
        $this->assertNotNull($alert->first_seen_at);
        $this->assertNotNull($alert->last_seen_at);
        $this->assertStringNotContainsString('unknown-token', json_encode($alert->getAttributes(), JSON_THROW_ON_ERROR));

        $this->google->voidedPages[''] = ['voidedPurchases' => [
            $this->void('unknown-token-3', 'GPA.3333-3333-3333-33333'),
        ]];

        $second = $this->sweeper()->sweep();

        $this->assertSame(1, $second['unmatched']);
        $this->assertSame(1, PaymentAlert::query()->where('rule', 'play_void_unmatched')->count());
        $this->assertSame(3, $alert->refresh()->count);
        $this->assertSame(PaymentAlert::OPEN, $alert->status);
    }

    public function test_an_unmatched_void_writes_no_ledger_entry_and_does_not_change_the_wallet_balance(): void
    {
        $user = $this->member();
        $wallet = app(MemberWalletService::class)->coinWallet($user);
        DB::table('wallet_accounts')->where('id', $wallet->id)->update(['balance_units' => 25]);
        $this->google->voidedPages[''] = ['voidedPurchases' => [
            $this->void('unknown-token', 'GPA.9999-9999-9999-99999'),
        ]];
        $ledgerBefore = WalletLedgerEntry::query()->count();

        $counts = $this->sweeper()->sweep();

        $this->assertSame(1, $counts['unmatched']);
        $this->assertSame($ledgerBefore, WalletLedgerEntry::query()->count());
        $this->assertSame(25, (int) $wallet->fresh()->balance_units);
    }

    public function test_a_resolved_alert_does_not_absorb_a_new_one(): void
    {
        $this->google->voidedPages[''] = ['voidedPurchases' => [
            $this->void(self::TOKEN, 'GPA.1111-1111-1111-11111'),
        ]];
        $this->sweeper()->sweep();
        $resolved = PaymentAlert::query()->where('rule', 'play_void_unmatched')->sole();
        $resolved->forceFill(['status' => PaymentAlert::RESOLVED, 'resolved_at' => now()])->save();

        $this->google->voidedPages[''] = ['voidedPurchases' => [
            $this->void('another-token', 'GPA.2222-2222-2222-22222'),
        ]];
        $this->sweeper()->sweep();

        $alerts = PaymentAlert::query()->where('rule', 'play_void_unmatched')->orderBy('id')->get();
        $this->assertCount(2, $alerts);
        $this->assertSame(PaymentAlert::RESOLVED, $alerts[0]->status);
        $this->assertSame(1, $alerts[0]->count);
        $this->assertSame(PaymentAlert::OPEN, $alerts[1]->status);
        $this->assertSame(1, $alerts[1]->count);
        $this->assertNotSame($alerts[0]->id, $alerts[1]->id);
    }

    public function test_the_same_void_returned_by_later_sweeps_is_counted_once_and_does_not_reopen_a_resolved_alert(): void
    {
        $this->google->voidedPages[''] = ['voidedPurchases' => [
            $this->void(self::TOKEN, 'GPA.1111-1111-1111-11111'),
        ]];

        $this->sweeper()->sweep();
        $second = $this->sweeper()->sweep();

        $this->assertSame(1, $second['unmatched']);
        $alert = PaymentAlert::query()->where('rule', 'play_void_unmatched')->sole();
        $this->assertSame(1, $alert->count);

        $alert->forceFill(['status' => PaymentAlert::RESOLVED, 'resolved_at' => now()])->save();
        $this->sweeper()->sweep();

        $this->assertSame(1, PaymentAlert::query()->where('rule', 'play_void_unmatched')->count());
        $this->assertSame(PaymentAlert::RESOLVED, $alert->refresh()->status);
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

    private function member(): User
    {
        $user = User::factory()->create();
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }
}
