<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_analytics_alerts', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 20);
            $table->string('rule', 60);
            $table->string('dedupe_key', 150)->unique();
            // info | warning | critical
            $table->string('severity', 10);
            // open | resolved
            $table->string('status', 12);
            $table->string('title', 160);
            $table->string('message', 500);
            // Numbers only.
            $table->json('context')->nullable();
            $table->unsignedInteger('occurrences')->default(1);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'last_seen_at']);
            $table->index(['provider', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_analytics_alerts');
    }
};
