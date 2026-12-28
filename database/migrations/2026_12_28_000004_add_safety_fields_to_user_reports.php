<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_reports', function (Blueprint $table): void {
            $table->string('source', 24)->nullable();
            $table->unsignedBigInteger('source_reference_id')->nullable();
            $table->foreignId('call_session_id')->nullable()->constrained('call_sessions')->nullOnDelete();
            $table->text('content_snapshot')->nullable();
            $table->boolean('is_sensitive')->default(false);
            $table->string('escalation_status', 24)->nullable();
            $table->timestamp('escalated_at')->nullable();
            $table->foreignId('escalated_by_admin_user_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamp('authority_reported_at')->nullable();
            $table->text('authority_reference')->nullable();
            $table->boolean('legal_hold')->default(false);
            $table->index(['is_sensitive', 'status', 'priority']);
        });
    }

    public function down(): void
    {
        Schema::table('user_reports', function (Blueprint $table): void {
            $table->dropIndex(['is_sensitive', 'status', 'priority']);
            $table->dropConstrainedForeignId('call_session_id');
            $table->dropConstrainedForeignId('escalated_by_admin_user_id');
            $table->dropColumn([
                'source', 'source_reference_id', 'content_snapshot', 'is_sensitive', 'escalation_status',
                'escalated_at', 'authority_reported_at', 'authority_reference', 'legal_hold',
            ]);
        });
    }
};
