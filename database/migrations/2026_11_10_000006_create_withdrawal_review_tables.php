<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('withdrawal_requests')) {
            Schema::create('withdrawal_requests', function (Blueprint $table): void {
                $table->id();
                $table->uuid('request_reference')->unique();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->unsignedBigInteger('amount_minor');
                $table->char('currency', 3)->default('INR');
                $table->string('status', 16)->default('pending');
                $table->timestamp('requested_at')->useCurrent();
                $table->foreignId('reviewed_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->text('review_reason')->nullable();
                $table->timestamps();
                $table->index(['status', 'requested_at']);
                $table->index(['user_id', 'requested_at']);
            });
        }

        if (! Schema::hasTable('withdrawal_status_histories')) {
            Schema::create('withdrawal_status_histories', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('withdrawal_request_id')->constrained()->restrictOnDelete();
                $table->foreignId('admin_user_id')->nullable()->constrained()->nullOnDelete();
                $table->string('from_status', 16)->nullable();
                $table->string('to_status', 16);
                $table->text('reason');
                $table->timestamp('created_at')->useCurrent();
            });
        }

        if (! Schema::hasIndex('withdrawal_status_histories', 'withdrawal_hist_req_created_idx')) {
            Schema::table('withdrawal_status_histories', function (Blueprint $table): void {
                $table->index(['withdrawal_request_id', 'created_at'], 'withdrawal_hist_req_created_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('withdrawal_status_histories');
        Schema::dropIfExists('withdrawal_requests');
    }
};
