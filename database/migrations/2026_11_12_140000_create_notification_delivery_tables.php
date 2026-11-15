<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_profiles', function (Blueprint $table): void {
            $table->boolean('notifications_enabled')->default(false)->index();
        });

        Schema::create('notification_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('template_id')->nullable()->constrained('notification_templates')->nullOnDelete();
            $table->foreignId('created_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->string('title', 160);
            $table->text('message');
            $table->string('audience_type', 24);
            $table->string('profile_type', 24)->nullable();
            $table->foreignId('target_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('schedule_type', 24);
            $table->timestamp('scheduled_at')->nullable();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->time('daily_send_time')->nullable();
            $table->timestamp('next_run_at')->nullable()->index();
            $table->string('status', 24)->default('scheduled')->index();
            $table->unsignedInteger('delivered_count')->default(0);
            $table->text('admin_reason');
            $table->timestamps();
            $table->index(['status', 'next_run_at']);
        });

        Schema::create('notification_campaign_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campaign_id')->constrained('notification_campaigns')->cascadeOnDelete();
            $table->timestamp('scheduled_for');
            $table->string('status', 24)->default('queued')->index();
            $table->unsignedInteger('recipient_count')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('failure_summary')->nullable();
            $table->timestamps();
            $table->unique(['campaign_id', 'scheduled_for']);
        });

        Schema::create('user_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campaign_run_id')->constrained('notification_campaign_runs')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 160);
            $table->text('message');
            $table->timestamp('read_at')->nullable()->index();
            $table->timestamps();
            $table->unique(['campaign_run_id', 'user_id']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_notifications');
        Schema::dropIfExists('notification_campaign_runs');
        Schema::dropIfExists('notification_campaigns');
        Schema::table('user_profiles', function (Blueprint $table): void {
            $table->dropIndex(['notifications_enabled']);
            $table->dropColumn('notifications_enabled');
        });
    }
};
