<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX = 'user_notifications_user_template_created_idx';

    /** Serves the per-boy window check of the "host is online" broadcast. */
    public function up(): void
    {
        if (Schema::hasIndex('user_notifications', self::INDEX)) {
            return;
        }

        Schema::table('user_notifications', function (Blueprint $table): void {
            $table->index(['user_id', 'template_key', 'created_at'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasIndex('user_notifications', self::INDEX)) {
            return;
        }

        Schema::table('user_notifications', function (Blueprint $table): void {
            $table->dropIndex(self::INDEX);
        });
    }
};
