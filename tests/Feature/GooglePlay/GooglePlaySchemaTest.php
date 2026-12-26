<?php

declare(strict_types=1);

namespace Tests\Feature\GooglePlay;

use App\Models\CoinPurchase;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class GooglePlaySchemaTest extends TestCase
{
    use RefreshDatabase;

    private const COLUMNS = ['play_purchase_token', 'play_purchase_token_hash', 'play_consumed_at'];

    private const MIGRATION = 'database/migrations/2026_12_23_000001_add_google_play_billing_columns_to_coin_purchases.php';

    public function test_migration_adds_the_columns_and_down_drops_only_them(): void
    {
        foreach (self::COLUMNS as $column) {
            $this->assertTrue(Schema::hasColumn('coin_purchases', $column), $column);
        }

        $migration = require base_path(self::MIGRATION);
        $migration->down();

        foreach (self::COLUMNS as $column) {
            $this->assertFalse(Schema::hasColumn('coin_purchases', $column), $column);
        }
        $this->assertTrue(Schema::hasColumn('coin_purchases', 'play_external_transaction_token'));
        $this->assertTrue(Schema::hasColumn('coin_purchases', 'play_report_status'));

        // Re-running up() (also on a partly migrated table) is safe.
        $migration->up();
        $migration->up();
        foreach (self::COLUMNS as $column) {
            $this->assertTrue(Schema::hasColumn('coin_purchases', $column), $column);
        }
    }

    public function test_the_purchase_token_is_hidden_and_stored_encrypted(): void
    {
        $purchase = $this->purchase('order-a', ['play_purchase_token' => 'plain-token-123', 'play_purchase_token_hash' => hash('sha256', 'plain-token-123')]);

        $this->assertArrayNotHasKey('play_purchase_token', $purchase->toArray());
        $this->assertStringNotContainsString('plain-token-123', $purchase->toJson());
        $this->assertStringNotContainsString('plain-token-123', CoinPurchase::query()->find($purchase->id)->toJson());

        $raw = DB::table('coin_purchases')->where('id', $purchase->id)->value('play_purchase_token');
        $this->assertNotSame('plain-token-123', $raw);
        $this->assertStringNotContainsString('plain-token-123', (string) $raw);
        $this->assertSame('plain-token-123', $purchase->fresh()->play_purchase_token);
    }

    public function test_consumed_at_is_an_immutable_datetime(): void
    {
        $purchase = $this->purchase('order-b');
        $purchase->forceFill(['play_consumed_at' => now()])->save();

        $this->assertInstanceOf(CarbonImmutable::class, $purchase->fresh()->play_consumed_at);
    }

    public function test_the_token_hash_is_unique_but_null_repeats(): void
    {
        $hash = hash('sha256', 'dup-token');
        $this->purchase('order-c', ['play_purchase_token_hash' => $hash]);

        $this->purchase('order-d');
        $this->purchase('order-e');

        $this->expectException(QueryException::class);
        $this->purchase('order-f', ['play_purchase_token_hash' => $hash]);
    }

    public function test_constants_and_config_defaults(): void
    {
        $this->assertSame('google_play', CoinPurchase::PROVIDER_GOOGLE_PLAY);
        $this->assertSame('test_mode', CoinPurchase::PLAY_REPORT_TEST_MODE);

        $this->assertFalse(config('services.google_play.billing_enabled'));
        $this->assertTrue(config('services.google_play.accept_test_purchases'));
        $this->assertFalse(config('services.google_play.alternative_billing_enrolled'));
        $this->assertSame('https://androidpublisher.googleapis.com/androidpublisher/v3', config('services.google_play.base_url'));
        $this->assertSame(15, config('services.google_play.timeout'));
        $this->assertSame(30, config('services.google_play.voided_lookback_days'));
        $this->assertSame(20, config('services.google_play.report_max_attempts'));
    }

    /** @param array<string, mixed> $attributes */
    private function purchase(string $key, array $attributes = []): CoinPurchase
    {
        $user = User::factory()->create();

        return CoinPurchase::query()->forceCreate($attributes + [
            'user_id' => $user->id, 'provider' => CoinPurchase::PROVIDER_GOOGLE_PLAY, 'package_name' => 'Pack', 'package_code' => 'pack',
            'coin_amount' => 100, 'bonus_coins' => 0, 'total_coins' => 100, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => $key.'-idempotency-key', 'status' => CoinPurchase::CREATED,
        ]);
    }
}
