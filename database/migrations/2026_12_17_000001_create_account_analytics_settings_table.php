<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_analytics_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 20)->unique();
            $table->boolean('enabled')->default(true);
            // Non-secret overrides merged over the provider's defaultConfig().
            $table->json('config')->nullable();
            // Non-secret sync state (resolved project, backfill cursor, last balance, webhook heartbeat).
            $table->json('state')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->string('last_error_code', 60)->nullable();
            $table->string('last_error_message', 300)->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->foreignId('updated_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_analytics_settings');
    }
};
