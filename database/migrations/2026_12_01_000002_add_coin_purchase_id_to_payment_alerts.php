<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The purchase an alert is about (captured_after_expiry); null for per-user rate alerts.
        Schema::table('payment_alerts', function (Blueprint $table): void {
            $table->foreignId('coin_purchase_id')->nullable()->after('user_id')->constrained('coin_purchases')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payment_alerts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('coin_purchase_id');
        });
    }
};
