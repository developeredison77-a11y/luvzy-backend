<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Failed checkout signature verifications (ids only), counted in rolling windows by the anomaly detector.
        Schema::create('payment_signature_failures', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('coin_purchase_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'created_at']);
        });

        // One open alert per user and rule while it keeps firing inside its window. Monitoring only: nothing is blocked.
        Schema::create('payment_alerts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('rule', 40);
            $table->unsignedBigInteger('count');
            $table->unsignedInteger('window_minutes');
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');

            $table->index(['user_id', 'rule', 'last_seen_at']);
            $table->index('last_seen_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_alerts');
        Schema::dropIfExists('payment_signature_failures');
    }
};
