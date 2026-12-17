<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_analytics_sync_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 20);
            // scheduled | manual | command
            $table->string('trigger', 12);
            // queued | running | succeeded | partial | failed | skipped
            $table->string('status', 12);
            $table->foreignId('requested_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->date('window_from')->nullable();
            $table->date('window_to')->nullable();
            $table->unsignedInteger('records_fetched')->default(0);
            $table->unsignedInteger('api_calls')->default(0);
            $table->unsignedInteger('snapshots_written')->default(0);
            $table->string('error_code', 60)->nullable();
            $table->string('error_message', 300)->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['provider', 'created_at']);
            $table->index(['provider', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_analytics_sync_logs');
    }
};
