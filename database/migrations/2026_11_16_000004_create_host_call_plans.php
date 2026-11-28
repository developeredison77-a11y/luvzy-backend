<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('host_call_plans', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 140)->unique();
            $table->text('description')->nullable();
            $table->unsignedInteger('chat_message_limit')->default(20);
            $table->unsignedBigInteger('chat_coins_per_package');
            $table->unsignedBigInteger('audio_coins_per_minute');
            $table->unsignedBigInteger('video_coins_per_minute');
            $table->decimal('commission_percentage', 5, 2);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_default')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();
            $table->index(['is_active', 'sort_order']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_paid_host')->default(false)->index();
            $table->foreignId('host_call_plan_id')->nullable()->constrained('host_call_plans')->nullOnDelete();
            $table->timestamp('host_plan_selected_at')->nullable();
            $table->index(['is_paid_host', 'host_call_plan_id']);
        });

        Schema::create('host_call_plan_selections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('host_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('host_call_plan_id')->constrained('host_call_plans')->restrictOnDelete();
            $table->string('plan_name', 120);
            $table->string('plan_slug', 140);
            $table->unsignedInteger('chat_message_limit');
            $table->unsignedBigInteger('chat_coins_per_package');
            $table->unsignedBigInteger('audio_coins_per_minute');
            $table->unsignedBigInteger('video_coins_per_minute');
            $table->decimal('commission_percentage', 5, 2);
            $table->timestamp('selected_at');
            $table->index(['host_user_id', 'selected_at']);
            $table->index(['host_call_plan_id', 'selected_at']);
        });

        Schema::create('host_call_plan_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedSmallInteger('minimum_change_interval_days')->default(7);
            $table->timestamps();
        });
        DB::table('host_call_plan_settings')->insert([
            'id' => 1,
            'minimum_change_interval_days' => 7,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('host_call_plan_settings');
        Schema::dropIfExists('host_call_plan_selections');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropForeign(['host_call_plan_id']);
            $table->dropIndex(['is_paid_host', 'host_call_plan_id']);
            $table->dropIndex(['is_paid_host']);
            $table->dropColumn(['is_paid_host', 'host_call_plan_id', 'host_plan_selected_at']);
        });
        Schema::dropIfExists('host_call_plans');
    }
};
