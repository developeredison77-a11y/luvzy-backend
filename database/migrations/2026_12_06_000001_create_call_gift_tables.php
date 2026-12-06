<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A host's ask for a gift during a paid call. One pending request per call; rows are never deleted.
        Schema::create('call_gift_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('call_session_id')->constrained('call_sessions')->cascadeOnDelete();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('coins');
            $table->enum('status', ['pending', 'accepted', 'declined', 'expired', 'cancelled'])->default('pending');
            $table->timestamp('expires_at', 6);
            $table->timestamp('responded_at', 6)->nullable();
            $table->unsignedBigInteger('call_gift_id')->nullable();
            $table->timestamps(6);
            $table->index(['call_session_id', 'status']);
        });

        // A gift sent during a call. host_paise is the host's share frozen at send time from the call's own snapshots.
        Schema::create('call_gifts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('call_session_id')->constrained('call_sessions')->cascadeOnDelete();
            $table->foreignId('sender_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('recipient_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('call_gift_request_id')->nullable()->unique()->constrained('call_gift_requests')->nullOnDelete();
            $table->unsignedInteger('coins');
            $table->unsignedBigInteger('host_paise')->default(0);
            $table->string('idempotency_key', 64);
            $table->unsignedBigInteger('debit_ledger_entry_id')->nullable();
            $table->unsignedBigInteger('earning_ledger_entry_id')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['sender_user_id', 'idempotency_key']);
            $table->index(['sender_user_id', 'created_at']);
        });

        Schema::table('call_sessions', function (Blueprint $table): void {
            $table->unsignedInteger('gift_coins')->default(0)->after('host_earnings_paise');
            $table->unsignedBigInteger('gift_host_earnings_paise')->default(0)->after('gift_coins');
        });
    }

    public function down(): void
    {
        Schema::table('call_sessions', function (Blueprint $table): void {
            $table->dropColumn(['gift_coins', 'gift_host_earnings_paise']);
        });
        Schema::dropIfExists('call_gifts');
        Schema::dropIfExists('call_gift_requests');
    }
};
