<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Additive: lets the admin Chat Monitoring list page by last activity (updated_at, id) without a filesort. */
    public function up(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table): void {
            $table->index(['updated_at', 'id'], 'chat_conversations_activity_idx');
        });
    }

    public function down(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table): void {
            $table->dropIndex('chat_conversations_activity_idx');
        });
    }
};
