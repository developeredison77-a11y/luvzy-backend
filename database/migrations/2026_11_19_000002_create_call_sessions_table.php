<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('call_sessions', function (Blueprint $table): void {
            $table->id();
            // Participants are nulled (not cascaded) so billing history survives a user removal.
            $table->foreignId('caller_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('callee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 8);
            $table->string('mode', 8)->default('direct');
            $table->string('status', 16)->default('ringing');
            $table->string('channel_name', 64)->unique();
            $table->string('idempotency_key', 100);
            $table->unsignedInteger('rate_coins_per_minute')->default(0);
            $table->boolean('is_billable')->default(false);
            // Snapshots taken when the call is created so later plan or coin-value edits never change this call.
            $table->decimal('commission_percentage', 5, 2)->nullable();
            $table->unsignedBigInteger('coin_value_micro_inr')->nullable();
            $table->foreignId('host_call_plan_id')->nullable()->constrained('host_call_plans')->nullOnDelete();
            $table->unsignedInteger('billed_minutes')->default(0);
            $table->unsignedBigInteger('coins_charged')->default(0);
            $table->unsignedBigInteger('host_earnings_paise')->default(0);
            $table->timestamp('ring_expires_at')->nullable();
            // Microsecond precision: billing compares elapsed time with exact 60 s boundaries, so a 59.15 s call
            // must never round (or truncate) into a second minute.
            $table->timestamp('answered_at', 6)->nullable();
            $table->timestamp('ended_at', 6)->nullable();
            $table->timestamp('funded_until', 6)->nullable();
            $table->string('end_reason', 32)->nullable();
            $table->foreignId('ended_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('caller_last_seen_at', 6)->nullable();
            $table->timestamp('callee_last_seen_at', 6)->nullable();
            $table->timestamps();

            $table->unique(['caller_id', 'idempotency_key']);
            $table->index(['callee_id', 'status']);
            $table->index(['caller_id', 'status']);
            $table->index(['status', 'ring_expires_at']);
            $table->index(['caller_id', 'created_at']);
            $table->index(['callee_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('call_sessions');
    }
};
