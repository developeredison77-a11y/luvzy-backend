<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per admin-initiated Razorpay refund. The row is written (status `creating`) before the
        // gateway call so a double submit or retry can never create a second refund for the same request.
        Schema::create('coin_purchase_refunds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('coin_purchase_id')->constrained('coin_purchases')->restrictOnDelete();
            $table->foreignId('admin_user_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->string('idempotency_key', 100);
            $table->unsignedBigInteger('amount_minor');
            $table->string('reason', 1000);
            $table->string('status', 16)->default('creating');
            $table->string('provider_refund_id', 64)->nullable()->unique();
            $table->string('provider_status', 24)->nullable();
            $table->string('failure_message', 255)->nullable();
            $table->timestamps();

            $table->unique(['coin_purchase_id', 'idempotency_key']);
            $table->index(['coin_purchase_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coin_purchase_refunds');
    }
};
