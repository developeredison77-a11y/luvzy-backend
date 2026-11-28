<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive metadata for system notifications: a machine-readable type, a small JSON payload for
     * deep links, and a dedupe key so an event is never turned into more than one inbox row.
     * Existing campaign rows keep NULL in all three columns.
     */
    public function up(): void
    {
        Schema::table('user_notifications', function (Blueprint $table): void {
            $table->string('type', 40)->nullable()->after('message');
            $table->json('data')->nullable()->after('type');
            $table->string('dedupe_key', 120)->nullable()->after('data');
            $table->index(['user_id', 'dedupe_key'], 'user_notifications_dedupe_idx');
        });
    }

    public function down(): void
    {
        Schema::table('user_notifications', function (Blueprint $table): void {
            $table->dropIndex('user_notifications_dedupe_idx');
            $table->dropColumn(['type', 'data', 'dedupe_key']);
        });
    }
};
