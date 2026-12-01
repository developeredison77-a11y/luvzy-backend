<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_alerts', function (Blueprint $table): void {
            // Review workflow: open -> acknowledged -> resolved (a note is required to resolve).
            $table->string('status', 16)->default('open')->after('window_minutes');
            $table->foreignId('acknowledged_by_admin_id')->nullable()->after('last_seen_at')->constrained('admin_users')->nullOnDelete();
            $table->timestamp('acknowledged_at')->nullable()->after('acknowledged_by_admin_id');
            $table->foreignId('resolved_by_admin_id')->nullable()->after('acknowledged_at')->constrained('admin_users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable()->after('resolved_by_admin_id');
            $table->string('resolution_note', 1000)->nullable()->after('resolved_at');
            // Admin-financial alerts record the acting administrator; the member is then the adjusted wallet's owner (or null).
            $table->foreignId('admin_user_id')->nullable()->after('coin_purchase_id')->constrained('admin_users')->nullOnDelete();

            $table->index(['status', 'last_seen_at']);
        });

        // Whole-admin volume alerts span several members, so the member is optional.
        Schema::table('payment_alerts', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('payment_alerts', function (Blueprint $table): void {
            $table->dropIndex(['status', 'last_seen_at']);
            $table->dropConstrainedForeignId('admin_user_id');
            $table->dropConstrainedForeignId('resolved_by_admin_id');
            $table->dropConstrainedForeignId('acknowledged_by_admin_id');
            $table->dropColumn(['status', 'acknowledged_at', 'resolved_at', 'resolution_note']);
        });
    }
};
