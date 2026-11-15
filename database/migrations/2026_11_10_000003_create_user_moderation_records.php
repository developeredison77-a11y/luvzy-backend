<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->index('created_at');
        });

        Schema::create('user_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('reporter_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reported_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('category', 80);
            $table->text('description')->nullable();
            $table->string('status', 24)->default('open');
            $table->string('priority', 24)->default('normal');
            $table->foreignId('assigned_admin_user_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'priority', 'created_at']);
            $table->index(['reported_user_id', 'created_at']);
            $table->index(['category', 'created_at']);
        });

        Schema::create('user_report_status_histories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_report_id')->constrained()->cascadeOnDelete();
            $table->foreignId('admin_user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('from_status', 24);
            $table->string('to_status', 24);
            $table->text('reason');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['user_report_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_report_status_histories');
        Schema::dropIfExists('user_reports');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['created_at']);
        });
    }
};
