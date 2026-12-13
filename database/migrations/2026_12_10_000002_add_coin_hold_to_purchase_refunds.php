<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Coins taken out of the buyer's wallet when an admin refund is requested, so they cannot be spent before
        // Razorpay confirms. Settled into the clawback on refund.processed, or credited back on refund.failed.
        if (! Schema::hasColumn('coin_purchase_refunds', 'coins_held')) {
            Schema::table('coin_purchase_refunds', function (Blueprint $table): void {
                $table->unsignedBigInteger('coins_held')->default(0);
                $table->timestamp('hold_released_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('coin_purchase_refunds', function (Blueprint $table): void {
            $table->dropColumn(['coins_held', 'hold_released_at']);
        });
    }
};
