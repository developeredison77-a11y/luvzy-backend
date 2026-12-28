<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_deletions', function (Blueprint $table): void {
            $table->id();
            // Accounts are tombstoned, never removed, so the erasure record always has its user row.
            $table->foreignId('user_id')->unique()->constrained('users')->restrictOnDelete();
            $table->string('source', 16);
            $table->string('reason', 500)->nullable();
            $table->boolean('violation')->default(false);
            $table->string('status', 16)->default('pending');
            $table->string('current_step', 32)->nullable();
            $table->json('completed_steps')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error_code', 64)->nullable();
            $table->dateTime('requested_at');
            $table->dateTime('erased_at')->nullable();
            $table->dateTime('retain_until');
            $table->dateTime('retention_purged_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'updated_at']);
            $table->index('retain_until');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_deletions');
    }
};
