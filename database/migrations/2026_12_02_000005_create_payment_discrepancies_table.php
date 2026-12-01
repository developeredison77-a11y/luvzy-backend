<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Findings of payments:audit-consistency, kept so an admin can review, resolve or repair them. Ids and amounts only.
        // coin_purchase_id has no foreign key: a ledger entry can point at a purchase that no longer exists.
        Schema::create('payment_discrepancies', function (Blueprint $table): void {
            $table->id();
            $table->string('type', 40);
            $table->unsignedBigInteger('coin_purchase_id')->nullable();
            $table->unsignedBigInteger('wallet_account_id')->nullable();
            $table->json('details')->nullable();
            $table->timestamp('detected_at');
            $table->timestamp('last_seen_at');
            $table->string('status', 16)->default('open');
            $table->string('resolution', 1000)->nullable();
            $table->foreignId('resolved_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            // NULL columns are distinct in a unique index, so the audit also looks a row up before inserting.
            $table->unique(['type', 'coin_purchase_id', 'wallet_account_id'], 'payment_discrepancies_unique');
            $table->index(['status', 'last_seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_discrepancies');
    }
};
