<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Temporary, reversible pauses on NEW coin orders for one member. Never touches balances, spending or crediting
        // of an order that already exists. A row is active while lifted_at is null and now() is before ends_at.
        Schema::create('payment_restrictions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('rule', 40);
            $table->string('reason', 255);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->timestamp('lifted_at')->nullable();
            $table->foreignId('lifted_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->string('lift_reason', 1000)->nullable();
            $table->foreignId('payment_alert_id')->nullable()->constrained('payment_alerts')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'rule', 'ends_at']);
            $table->index(['lifted_at', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_restrictions');
    }
};
