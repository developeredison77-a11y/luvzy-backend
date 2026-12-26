<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Additive only: Google Play Billing (in-app product) purchase token, its lookup hash and the consume marker.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coin_purchases', function (Blueprint $table): void {
            if (! Schema::hasColumn('coin_purchases', 'play_purchase_token')) {
                // Encrypted by the model cast; sha256 of the plain token below is the unique lookup key.
                $table->text('play_purchase_token')->nullable();
            }
            if (! Schema::hasColumn('coin_purchases', 'play_purchase_token_hash')) {
                $table->char('play_purchase_token_hash', 64)->nullable()->unique();
            }
            if (! Schema::hasColumn('coin_purchases', 'play_consumed_at')) {
                $table->timestamp('play_consumed_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('coin_purchases', 'play_purchase_token_hash')) {
            Schema::table('coin_purchases', function (Blueprint $table): void {
                $table->dropUnique(['play_purchase_token_hash']);
            });
        }

        $columns = array_values(array_filter(
            ['play_purchase_token', 'play_purchase_token_hash', 'play_consumed_at'],
            fn (string $column): bool => Schema::hasColumn('coin_purchases', $column),
        ));

        if ($columns !== []) {
            Schema::table('coin_purchases', function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }
    }
};
