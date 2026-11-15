<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallet_accounts', function (Blueprint $table): void {
            $table->id();
            // Preserve the wallet and its ledger as financial history if the user is removed.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('asset_type', 24);
            $table->string('unit_code', 24);
            $table->unsignedBigInteger('balance_units')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['user_id', 'asset_type']);
            $table->index(['asset_type', 'is_active']);
        });

        Schema::create('wallet_ledger_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('wallet_account_id')->constrained()->restrictOnDelete();
            $table->string('direction', 8);
            $table->unsignedBigInteger('units');
            $table->unsignedBigInteger('balance_after');
            $table->string('idempotency_key', 100)->unique();
            $table->string('reference_type', 80)->nullable();
            $table->string('reference_id', 120)->nullable();
            $table->foreignId('admin_user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('reason');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['wallet_account_id', 'created_at']);
            $table->index(['reference_type', 'reference_id']);
            $table->index(['admin_user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_ledger_entries');
        Schema::dropIfExists('wallet_accounts');
    }
};
