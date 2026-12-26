<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Admin\CoinPurchaseReportService;
use App\Services\Auth\CustomerRegistrationService;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class WalletApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_wallet_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/wallet')->assertUnauthorized();
        $this->getJson('/api/v1/wallet/packages')->assertUnauthorized();
        $this->getJson('/api/v1/wallet/transactions')->assertUnauthorized();
    }

    public function test_wallet_is_created_on_first_access_and_reports_disabled_payments(): void
    {
        config(['services.razorpay.key_id' => '', 'services.razorpay.key_secret' => '']);
        config(['services.coin_purchases.dummy_enabled' => false]);
        $user = $this->member();
        $this->assertDatabaseCount('wallet_accounts', 0);

        $this->actingAs($user)->getJson('/api/v1/wallet')->assertOk()
            ->assertExactJson(['data' => ['balance' => 0, 'unit' => 'COIN', 'payments' => ['enabled' => false, 'provider' => null, 'mode' => null, 'dummy_enabled' => false, 'platform' => 'website', 'play_billing' => ['enabled' => false, 'alternative_billing' => false, 'obfuscated_account_id' => null], 'unavailable_reason' => 'disabled']]]);

        $this->assertDatabaseHas('wallet_accounts', ['user_id' => $user->id, 'asset_type' => 'coins', 'unit_code' => 'COIN', 'balance_units' => 0, 'is_active' => true]);
        $this->getJson('/api/v1/wallet')->assertOk();
        $this->assertSame(1, WalletAccount::query()->where('user_id', $user->id)->count());
    }

    public function test_demo_package_purchase_credits_the_wallet_once_and_replays_idempotently(): void
    {
        config(['services.coin_purchases.dummy_enabled' => true]);
        $user = $this->member();
        $package = $this->package();
        $payload = ['package_id' => $package->id, 'idempotency_key' => 'demo-purchase-key-001'];

        $first = $this->actingAs($user)->postJson('/api/v1/wallet/demo-purchases', $payload)
            ->assertOk()
            ->assertJsonPath('data.order.status', 'paid')
            ->assertJsonPath('data.order.coins', 100)
            ->assertJsonPath('data.wallet.balance', 100)
            ->json('data.order.id');
        $this->postJson('/api/v1/wallet/demo-purchases', $payload)
            ->assertOk()
            ->assertJsonPath('data.order.id', $first)
            ->assertJsonPath('data.wallet.balance', 100);

        $this->assertDatabaseHas('coin_purchases', ['id' => $first, 'provider' => 'demo', 'status' => 'paid', 'provider_payment_id' => 'demo-'.$first]);
        $this->assertSame(100, (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units'));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'coin_purchase')->where('reference_id', (string) $first)->count());
        $this->assertSame(0, app(CoinPurchaseReportService::class)->summary([])['grossMinor']);
    }

    public function test_demo_package_purchase_is_disabled_by_default_outside_local_demo_configuration(): void
    {
        config(['services.coin_purchases.dummy_enabled' => false]);
        $user = $this->member();
        $package = $this->package();

        $this->actingAs($user)->postJson('/api/v1/wallet/demo-purchases', [
            'package_id' => $package->id,
            'idempotency_key' => 'demo-purchase-key-002',
        ])->assertStatus(503)->assertJsonPath('message', 'Demo purchases are unavailable.');

        $this->assertDatabaseCount('coin_purchases', 0);
        $this->assertDatabaseCount('wallet_accounts', 0);
    }

    public function test_wallet_reports_the_payment_mode_from_the_key_prefix_and_never_leaks_secrets(): void
    {
        config(['services.razorpay.key_id' => 'rzp_test_abc', 'services.razorpay.key_secret' => 'super_secret_value', 'services.razorpay.enabled' => true]);
        $user = $this->member();
        WalletAccount::query()->forceCreate(['user_id' => $user->id, 'asset_type' => 'coins', 'unit_code' => 'COIN', 'balance_units' => 610, 'is_active' => true]);

        $response = $this->actingAs($user)->getJson('/api/v1/wallet')->assertOk()
            ->assertJsonPath('data.balance', 610)
            ->assertJsonPath('data.payments.enabled', true)
            ->assertJsonPath('data.payments.mode', 'test');
        $this->assertStringNotContainsString('super_secret_value', $response->getContent());

        config(['services.razorpay.key_id' => 'rzp_live_abc', 'services.razorpay.mode' => 'live']);
        $this->app['env'] = 'production';
        $this->getJson('/api/v1/wallet')->assertJsonPath('data.payments.mode', 'live');
    }

    public function test_packages_list_only_active_packages_inside_their_window_in_display_order(): void
    {
        $this->package(['code' => 'B', 'name' => 'Second', 'display_order' => 2]);
        $this->package(['code' => 'A', 'name' => 'First', 'display_order' => 1, 'promotional_label' => 'Popular', 'bonus_coins' => 10]);
        $this->package(['code' => 'OFF', 'is_active' => false]);
        $this->package(['code' => 'FUTURE', 'available_from' => now()->addDay()->toDateString()]);
        $this->package(['code' => 'OLD', 'available_until' => now()->subDay()->toDateString()]);
        $this->package(['code' => 'TODAY', 'name' => 'Window', 'display_order' => 3, 'available_from' => now()->toDateString(), 'available_until' => now()->toDateString()]);

        $response = $this->actingAs($this->member())->getJson('/api/v1/wallet/packages')->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.code', 'A')
            ->assertJsonPath('data.0.coins', 100)
            ->assertJsonPath('data.0.bonus_coins', 10)
            ->assertJsonPath('data.0.total_coins', 110)
            ->assertJsonPath('data.0.price_minor', 2000)
            ->assertJsonPath('data.0.price', '20.00')
            ->assertJsonPath('data.0.currency', 'INR')
            ->assertJsonPath('data.0.label', 'Popular')
            ->assertJsonPath('data.1.code', 'B')
            ->assertJsonPath('data.2.code', 'TODAY');
        $this->assertSame(['id', 'code', 'name', 'coins', 'bonus_coins', 'total_coins', 'price_minor', 'price', 'currency', 'label', 'image_url', 'play_product_id'], array_keys($response->json('data.0')));
    }

    public function test_transactions_map_reference_types_describe_entries_and_paginate_for_the_coin_wallet_only(): void
    {
        $user = $this->member();
        $coins = $this->coinWallet($user, 0);
        $earnings = WalletAccount::query()->forceCreate(['user_id' => $user->id, 'asset_type' => 'earnings', 'unit_code' => 'INR_PAISE', 'balance_units' => 0, 'is_active' => true]);
        $purchase = CoinPurchase::query()->forceCreate([
            'user_id' => $user->id, 'package_name' => 'Starter', 'package_code' => 'STARTER', 'coin_amount' => 100, 'bonus_coins' => 10, 'total_coins' => 110,
            'amount_minor' => 2000, 'currency' => 'INR', 'idempotency_key' => 'tx-purchase-0000001', 'status' => 'paid',
        ]);

        $cases = [
            ['coin_purchase', 'credit', 'purchase', 'Coin purchase · Starter', (string) $purchase->id],
            ['coin_purchase_refund', 'debit', 'refund', 'Refund adjustment · Starter', (string) $purchase->id],
            ['spotlight_refund', 'credit', 'refund', 'Spotlight refund', '1'],
            ['call_minute', 'debit', 'call', 'Call minute', '1'],
            ['chat_message_allowance', 'debit', 'chat', 'Chat messages', '1'],
            ['spotlight_booking', 'debit', 'spotlight', 'Spotlight booking', '1'],
            ['admin_adjustment', 'credit', 'adjustment', 'Balance adjustment', '1'],
            ['something_new', 'credit', 'other', 'Coins added', '1'],
        ];
        foreach ($cases as $index => [$reference, $direction, , , $referenceId]) {
            $this->ledger($coins, $direction, 5, 'tx-key-'.$index, $reference, $referenceId, 'Internal admin note '.$index);
        }
        $this->ledger($earnings, 'credit', 60, 'tx-earnings-1', 'chat_extension_earning', '1', 'Earnings');

        $page = $this->actingAs($user)->getJson('/api/v1/wallet/transactions?per_page=5')->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('meta.total', 8)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.per_page', 5)
            ->assertJsonPath('meta.current_page', 1);
        $this->assertStringNotContainsString('Internal admin note', $page->getContent());
        $this->assertStringNotContainsString('admin_user_id', $page->getContent());
        $this->assertSame(['id', 'direction', 'coins', 'balance_after', 'type', 'description', 'created_at'], array_keys($page->json('data.0')));
        $this->assertIsString($page->json('data.0.id'));

        $all = collect($this->getJson('/api/v1/wallet/transactions?per_page=5')->json('data'))
            ->merge($this->getJson('/api/v1/wallet/transactions?per_page=5&page=2')->json('data'));
        $this->assertCount(8, $all);
        $byDescription = $all->keyBy('description');
        foreach ($cases as [, , $type, $description]) {
            $this->assertSame($type, $byDescription[$description]['type'], $description);
        }
        $this->getJson('/api/v1/wallet/transactions?per_page=51')->assertUnprocessable()->assertJsonValidationErrors('per_page');
    }

    public function test_transactions_include_whole_wallet_totals_for_the_insights_row(): void
    {
        $user = $this->member();
        $wallet = $this->coinWallet($user, 0);
        $this->ledger($wallet, 'credit', 100, 'summary-1', 'coin_purchase', '1', 'Credit');
        $this->ledger($wallet, 'credit', 50, 'summary-2', 'coin_purchase', '2', 'Credit');
        $this->ledger($wallet, 'debit', 30, 'summary-3', 'call_session', '3', 'Debit');

        $this->actingAs($user)->getJson('/api/v1/wallet/transactions?per_page=1')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('summary', ['total_added' => 150, 'total_spent' => 30, 'transactions' => 3]);
        $this->actingAs($this->member())->getJson('/api/v1/wallet/transactions')->assertOk()
            ->assertJsonPath('summary', ['total_added' => 0, 'total_spent' => 0, 'transactions' => 0]);
    }

    public function test_transactions_never_show_another_members_ledger(): void
    {
        $owner = $this->member();
        $this->ledger($this->coinWallet($owner, 0), 'credit', 50, 'owner-entry-1', 'coin_purchase', '1', 'Credit');

        $this->actingAs($this->member())->getJson('/api/v1/wallet/transactions')->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
    }

    public function test_registration_creates_a_coin_wallet_on_both_paths(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $registration = app(CustomerRegistrationService::class);

        $user = $registration->register([
            'name' => 'Asha', 'email' => 'asha@example.test', 'password' => 'secret-password-1', 'account_type' => 'boy',
            'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Pune',
        ]);

        $this->assertDatabaseHas('wallet_accounts', ['user_id' => $user->id, 'asset_type' => 'coins', 'unit_code' => 'COIN', 'balance_units' => 0, 'is_active' => true]);

        $phone = '+919876543299';
        $challengeId = $this->postJson('/api/v1/app/auth/otp/request', ['phone' => $phone])->assertAccepted()->json('challenge_id');
        $handoff = $this->postJson('/api/v1/app/auth/otp/verify', ['phone' => $phone, 'challenge_id' => $challengeId, 'otp' => '123456'])->assertAccepted()->json();
        $this->postJson('/api/v1/app/auth/register', [
            'phone' => $phone, 'challenge_id' => $challengeId, 'registration_token' => $handoff['registration_token'],
            'name' => 'Phone Member', 'city' => 'Mysuru', 'account_type' => 'boy', 'adult_consent' => true, 'date_of_birth' => '1995-01-01',
        ])->assertCreated();
        $phoneUser = User::query()->where('phone_number', $phone)->firstOrFail();

        $this->assertDatabaseHas('wallet_accounts', ['user_id' => $phoneUser->id, 'asset_type' => 'coins', 'unit_code' => 'COIN']);
    }

    public function test_chat_extension_credits_a_paid_hosts_earnings_with_the_plan_commission(): void
    {
        $this->seed([HostCallPlanSeeder::class, CoinRevenueSettingsSeeder::class]);
        $boy = $this->chatMember('boy');
        $girl = $this->host(paid: true, messages: 1, coins: 10);
        $conversation = $this->openConversation($boy, $girl);
        $this->coinWallet($boy, 40);
        // The first message pays for its 1-message package automatically (10 coins, 60 paise to her).
        $this->sendMessage($boy, $conversation, 'consume-allowance-0001');

        $this->actingAs($boy)->postJson("/api/v1/chat/conversations/{$conversation}/extensions", ['idempotency_key' => 'extension-earn-00001'])->assertOk();
        $this->postJson("/api/v1/chat/conversations/{$conversation}/extensions", ['idempotency_key' => 'extension-earn-00001'])->assertOk();

        $grantId = (int) ChatConversation::query()->findOrFail($conversation)->allowanceGrants()->where('idempotency_key', 'extension-earn-00001')->value('id');
        // 10 coins x INR 0.20 x 30% = INR 0.60 = 60 paise per package, credited once for the manual purchase (replay adds nothing).
        $this->assertSame(120, (int) WalletAccount::query()->where('user_id', $girl->id)->where('asset_type', 'earnings')->value('balance_units'));
        $this->assertDatabaseHas('wallet_ledger_entries', [
            'idempotency_key' => 'chat-extension:'.$grantId.':earning', 'reference_type' => 'chat_extension_earning',
            'reference_id' => (string) $grantId, 'direction' => 'credit', 'units' => 60,
        ]);
        $this->assertSame(20, (int) WalletAccount::query()->where('user_id', $boy->id)->where('asset_type', 'coins')->value('balance_units'));
        $this->assertSame(2, WalletLedgerEntry::query()->where('reference_type', 'chat_extension_earning')->count());
    }

    public function test_chat_extension_does_not_credit_a_host_who_is_not_paid(): void
    {
        $this->seed([HostCallPlanSeeder::class, CoinRevenueSettingsSeeder::class]);
        $boy = $this->chatMember('boy');
        $girl = $this->host(paid: false, messages: 1, coins: 10);
        $conversation = $this->openConversation($boy, $girl);
        $this->coinWallet($boy, 40);
        $this->sendMessage($boy, $conversation, 'consume-allowance-0002');

        $this->actingAs($boy)->postJson("/api/v1/chat/conversations/{$conversation}/extensions", ['idempotency_key' => 'extension-free-0001'])->assertOk();

        $this->assertSame(20, (int) WalletAccount::query()->where('user_id', $boy->id)->where('asset_type', 'coins')->value('balance_units'));
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'chat_extension_earning')->count());
        $this->assertSame(0, WalletAccount::query()->where('user_id', $girl->id)->where('asset_type', 'earnings')->count());
    }

    public function test_chat_extension_without_a_wallet_reports_insufficient_coins_instead_of_a_missing_wallet(): void
    {
        $this->seed(HostCallPlanSeeder::class);
        $boy = $this->chatMember('boy');
        $girl = $this->host(paid: true, messages: 1, coins: 10);
        $conversation = $this->openConversation($boy, $girl);
        $this->actingAs($boy)->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => 'Hello there', 'idempotency_key' => 'consume-allowance-0003'])->assertConflict();

        $this->actingAs($boy)->postJson("/api/v1/chat/conversations/{$conversation}/extensions", ['idempotency_key' => 'extension-nowallet-1'])
            ->assertUnprocessable()->assertJsonValidationErrors('coins');

        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }

    private function member(): User
    {
        $user = User::factory()->create();
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    private function chatMember(string $type): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['status' => 'active', 'is_verified' => true, 'chat_enabled' => true]);
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    private function host(bool $paid, int $messages, int $coins): User
    {
        $girl = $this->chatMember('girl');
        $plan = HostCallPlan::query()->where('slug', 'friendly')->firstOrFail();
        $plan->update(['chat_message_limit' => $messages, 'chat_coins_per_package' => $coins, 'commission_percentage' => '30.00']);
        $girl->forceFill(['host_call_plan_id' => $plan->id, 'is_paid_host' => $paid])->save();

        return $girl->fresh(['hostCallPlan']);
    }

    private function openConversation(User $boy, User $girl): int
    {
        return (int) $this->actingAs($boy)->postJson('/api/v1/chat/conversations', ['participant_id' => $girl->id])->assertOk()->json('data.id');
    }

    private function sendMessage(User $sender, int $conversation, string $key): void
    {
        $this->actingAs($sender)->postJson("/api/v1/chat/conversations/{$conversation}/messages", ['body' => 'Hello there', 'idempotency_key' => $key])->assertCreated();
    }

    private function package(array $attributes = []): CoinPackage
    {
        return CoinPackage::query()->create([
            'code' => 'STARTER', 'name' => 'Starter', 'coin_amount' => 100, 'bonus_coins' => 0, 'price_minor' => 2000,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1,
            ...$attributes,
        ]);
    }

    private function coinWallet(User $user, int $balance): WalletAccount
    {
        return WalletAccount::query()->forceCreate(['user_id' => $user->id, 'asset_type' => 'coins', 'unit_code' => 'COIN', 'balance_units' => $balance, 'is_active' => true]);
    }

    private function ledger(WalletAccount $wallet, string $direction, int $units, string $key, string $reference, string $referenceId, string $reason): WalletLedgerEntry
    {
        return WalletLedgerEntry::query()->create([
            'wallet_account_id' => $wallet->id, 'direction' => $direction, 'units' => $units, 'balance_after' => $units,
            'idempotency_key' => $key, 'reference_type' => $reference, 'reference_id' => $referenceId, 'reason' => $reason,
        ]);
    }
}
