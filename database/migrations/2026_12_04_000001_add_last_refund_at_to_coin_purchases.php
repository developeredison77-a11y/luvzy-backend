<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // When a processed refund was last applied to the purchase, whoever started it (admin panel or Razorpay Dashboard).
        // The refund-and-dispute anomaly rule counts by it, because a Dashboard refund has no local refund row.
        Schema::table('coin_purchases', function (Blueprint $table): void {
            $table->timestamp('last_refund_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('coin_purchases', function (Blueprint $table): void {
            $table->dropColumn('last_refund_at');
        });
    }
};
