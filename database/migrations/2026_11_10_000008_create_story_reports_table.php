<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('story_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('story_id')->constrained()->restrictOnDelete();
            $table->foreignId('reporter_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('category', 60);
            $table->text('description')->nullable();
            $table->string('status', 20)->default('open');
            $table->string('priority', 20)->default('normal');
            $table->foreignId('assigned_admin_user_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'priority', 'created_at'], 'story_reports_queue_idx');
            $table->index(['story_id', 'created_at'], 'story_reports_story_created_idx');
        });

        Schema::create('story_report_status_histories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('story_report_id')->constrained()->restrictOnDelete();
            $table->foreignId('admin_user_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->string('from_status', 20);
            $table->string('to_status', 20);
            $table->string('reason', 1000);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['story_report_id', 'created_at'], 'story_report_history_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('story_report_status_histories');
        Schema::dropIfExists('story_reports');
    }
};
