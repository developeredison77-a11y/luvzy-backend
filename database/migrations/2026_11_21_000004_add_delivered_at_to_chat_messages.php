<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chat delivery receipts: `delivered_at` is set when the recipient's app or website receives the message
 * (two grey ticks); `read_at` when they open the chat (two blue ticks). A message already read counts as delivered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->timestamp('delivered_at')->nullable()->after('read_at');
            $table->index(['recipient_id', 'delivered_at'], 'chat_messages_undelivered_idx');
        });

        DB::table('chat_messages')->whereNotNull('read_at')->whereNull('delivered_at')->update(['delivered_at' => DB::raw('read_at')]);
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->dropIndex('chat_messages_undelivered_idx');
            $table->dropColumn('delivered_at');
        });
    }
};
