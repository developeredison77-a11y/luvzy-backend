<?php

declare(strict_types=1);

namespace Tests\Feature\GooglePlay;

use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\PaymentRestriction;
use App\Models\User;
use App\Services\Payments\CoinPurchaseService;
use App\Services\Payments\GooglePlay\GooglePlayIdentity;
use App\Services\Payments\OrderExpired;
use App\Services\Payments\PaymentsRestricted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class PlayOrderServiceTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    public function test_creates_a_google_play_order_row(): void
    {
        $user = $this->member();
        $package = $this->package(['code' => 'starter-pack', 'price_minor' => 4900, 'coin_amount' => 50, 'bonus_coins' => 5]);

        $order = $this->service()->createPlayOrder($user, $package->id, 'play-key-000000001');

        $this->assertSame('google_play', $order->provider);
        $this->assertSame('android', $order->platform);
        $this->assertSame(CoinPurchase::CREATED, $order->status);
        $this->assertNull($order->mode);
        $this->assertNull($order->provider_order_id);
        $this->assertNull($order->play_purchase_token_hash);
        $this->assertSame(4900, $order->amount_minor);
        $this->assertSame('starter-pack', $order->package_code);
        $this->assertSame(55, $order->total_coins);
        $this->assertSame($user->id, (int) $order->user_id);
    }

    public function test_replay_returns_the_same_row(): void
    {
        $user = $this->member();
        $package = $this->package();

        $first = $this->service()->createPlayOrder($user, $package->id, 'play-key-000000002');
        $second = $this->service()->createPlayOrder($user, $package->id, 'play-key-000000002');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, CoinPurchase::query()->count());
    }

    public function test_replay_of_a_row_with_a_purchase_token_is_expired(): void
    {
        $user = $this->member();
        $package = $this->package();
        $order = $this->service()->createPlayOrder($user, $package->id, 'play-key-000000003');
        $order->forceFill(['play_purchase_token_hash' => hash('sha256', 'tok')])->save();

        $this->expectException(OrderExpired::class);
        $this->service()->createPlayOrder($user, $package->id, 'play-key-000000003');
    }

    public function test_replay_of_a_credited_row_is_expired(): void
    {
        $user = $this->member();
        $package = $this->package();
        $order = $this->service()->createPlayOrder($user, $package->id, 'play-key-000000004');
        $order->forceFill(['status' => CoinPurchase::PAID])->save();

        $this->expectException(OrderExpired::class);
        $this->service()->createPlayOrder($user, $package->id, 'play-key-000000004');
    }

    public function test_welcome_pack_is_refused_after_a_credited_purchase(): void
    {
        $user = $this->member();
        $welcome = $this->package(['code' => 'welcome-pack', 'is_first_purchase_only' => true]);
        $this->seedPurchase($user, $this->package(['code' => 'other']), CoinPurchase::PAID);

        try {
            $this->service()->createPlayOrder($user, $welcome->id, 'play-key-000000005');
            $this->fail('Expected a welcome pack refusal.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('package_id', $exception->errors());
        }
        $this->assertSame(0, CoinPurchase::query()->where('idempotency_key', 'play-key-000000005')->count());
    }

    public function test_welcome_pack_is_refused_while_a_processing_welcome_order_exists(): void
    {
        $user = $this->member();
        $welcome = $this->package(['code' => 'welcome-pack', 'is_first_purchase_only' => true]);
        $this->seedPurchase($user, $welcome, CoinPurchase::PROCESSING);

        try {
            $this->service()->createPlayOrder($user, $welcome->id, 'play-key-000000006');
            $this->fail('Expected a pending welcome order refusal.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('package_id', $exception->errors());
        }
    }

    public function test_a_new_welcome_order_expires_the_members_other_created_welcome_orders(): void
    {
        $user = $this->member();
        $welcome = $this->package(['code' => 'welcome-pack', 'is_first_purchase_only' => true]);
        $razorpay = $this->seedPurchase($user, $welcome, CoinPurchase::CREATED);
        $play = $this->service()->createPlayOrder($user, $welcome->id, 'play-key-000000007');
        $newer = $this->service()->createPlayOrder($user, $welcome->id, 'play-key-000000008');

        $this->assertSame(CoinPurchase::EXPIRED, $razorpay->fresh()->status);
        $this->assertSame(CoinPurchase::EXPIRED, $play->fresh()->status);
        $this->assertSame(CoinPurchase::CREATED, $newer->fresh()->status);
    }

    public function test_fraud_pause_blocks_new_orders_but_not_replay(): void
    {
        $user = $this->member();
        $package = $this->package();
        $order = $this->service()->createPlayOrder($user, $package->id, 'play-key-000000009');

        PaymentRestriction::query()->create([
            'user_id' => $user->id, 'rule' => 'signature_failures', 'reason' => 'test',
            'starts_at' => now()->subMinute(), 'ends_at' => now()->addHour(),
        ]);

        $this->assertSame($order->id, $this->service()->createPlayOrder($user, $package->id, 'play-key-000000009')->id);

        $this->expectException(PaymentsRestricted::class);
        $this->service()->createPlayOrder($user, $package->id, 'play-key-000000010');
    }

    public function test_expire_if_uncredited_expires_a_created_row_and_keeps_a_credited_one(): void
    {
        $user = $this->member();
        $package = $this->package();
        $created = $this->service()->createPlayOrder($user, $package->id, 'play-key-000000011');
        $paid = $this->seedPurchase($user, $package, CoinPurchase::PAID);

        $this->assertTrue($this->service()->expireIfUncredited($created));
        $this->assertSame(CoinPurchase::EXPIRED, $created->fresh()->status);

        $this->assertFalse($this->service()->expireIfUncredited($paid));
        $this->assertSame(CoinPurchase::PAID, $paid->fresh()->status);
    }

    public function test_package_payload_carries_the_play_product_id(): void
    {
        $package = $this->package(['code' => 'welcome-pack']);

        $this->assertSame('coins_welcome_pack', $this->service()->packagePayload($package)['play_product_id']);
    }

    public function test_account_id_is_deterministic_per_user_and_64_hex(): void
    {
        $a = $this->member();
        $b = $this->member();

        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', GooglePlayIdentity::accountId($a));
        $this->assertSame(GooglePlayIdentity::accountId($a), GooglePlayIdentity::accountId($a));
        $this->assertNotSame(GooglePlayIdentity::accountId($a), GooglePlayIdentity::accountId($b));
    }

    public function test_profile_id_round_trip_and_strict_parsing(): void
    {
        $user = $this->member();
        $order = $this->service()->createPlayOrder($user, $this->package()->id, 'play-key-000000012');

        $this->assertSame('lvz_cp_'.$order->id, GooglePlayIdentity::profileId($order));
        $this->assertSame($order->id, GooglePlayIdentity::purchaseIdFromProfile(GooglePlayIdentity::profileId($order)));
        $this->assertSame(123, GooglePlayIdentity::purchaseIdFromProfile('lvz_cp_123'));
        $this->assertSame(PHP_INT_MAX, GooglePlayIdentity::purchaseIdFromProfile('lvz_cp_'.PHP_INT_MAX));

        foreach ([null, '', 'lvz_cp_', 'lvz_cp_12a', 'lvz_cp_-1', 'lvz_cp_0', 'lvz_cp_1 ', "lvz_cp_1\n", 'LVZ_CP_1', 'x_lvz_cp_1', 'lvz_pc_1', 'lvz_cp_'.str_repeat('9', 20), 'lvz_cp_9999999999999999999'] as $bad) {
            $this->assertNull(GooglePlayIdentity::purchaseIdFromProfile($bad), var_export($bad, true));
        }
    }

    public function test_product_id_maps_the_package_code(): void
    {
        $this->assertSame('coins_welcome_pack', GooglePlayIdentity::productIdFor('welcome-pack'));
        $this->assertSame('coins_100', GooglePlayIdentity::productIdFor('100'));
    }

    private function service(): CoinPurchaseService
    {
        return app(CoinPurchaseService::class);
    }

    /** @param array<string, mixed> $attributes */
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

    private function seedPurchase(User $user, CoinPackage $package, string $status): CoinPurchase
    {
        $this->seq++;

        $purchase = (new CoinPurchase)->forceFill([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => $package->coin_amount, 'bonus_coins' => 0, 'total_coins' => $package->coin_amount, 'amount_minor' => $package->price_minor,
            'currency' => 'INR', 'idempotency_key' => 'seed-purchase-'.str_pad((string) $this->seq, 8, '0', STR_PAD_LEFT), 'provider' => 'razorpay',
            'mode' => 'test', 'platform' => 'website', 'status' => $status, 'provider_order_id' => 'order_seed_'.$this->seq,
        ]);
        $purchase->save();

        return $purchase;
    }
}
