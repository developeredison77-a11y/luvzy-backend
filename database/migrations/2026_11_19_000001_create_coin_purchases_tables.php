<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coin_purchases', function (Blueprint $table): void {
            $table->id();
            // Financial history survives user or package removal; the snapshot below keeps what was bought.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('coin_package_id')->nullable()->constrained('coin_packages')->nullOnDelete();
            $table->string('package_name', 120);
            $table->string('package_code', 80);
            $table->unsignedBigInteger('coin_amount');
            $table->unsignedBigInteger('bonus_coins')->default(0);
            $table->unsignedBigInteger('total_coins');
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3)->default('INR');
            $table->string('idempotency_key', 100);
            $table->string('provider', 24)->default('razorpay');
            $table->string('provider_order_id', 64)->nullable()->unique();
            $table->string('provider_payment_id', 64)->nullable()->unique();
            $table->string('status', 24)->default('created');
            $table->string('failure_code', 80)->nullable();
            $table->string('failure_reason', 500)->nullable();
            $table->unsignedBigInteger('refunded_minor')->default(0);
            $table->unsignedBigInteger('coins_clawed_back')->default(0);
            $table->unsignedBigInteger('clawback_shortfall')->default(0);
            // Razorpay refund ids already applied, so a repeated refund event never claws back twice.
            $table->json('applied_refund_ids')->nullable();
            $table->foreignId('wallet_ledger_entry_id')->nullable()->constrained('wallet_ledger_entries')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['user_id', 'created_at']);
            $table->index('status');
        });

        Schema::create('payment_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 24);
            $table->string('event_id', 120);
            $table->string('event_type', 80);
            $table->json('payload')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->string('result', 120)->nullable();
            $table->timestamps();
            $table->unique(['provider', 'event_id']);
            $table->index('event_type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_webhook_events');
        Schema::dropIfExists('coin_purchases');
    }
};
