<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('call_sessions', function (Blueprint $table): void {
            // Gifts sent on this call. Kept on the call row (locked by every gift) so the per-call limit needs no locking count over call_gifts.
            $table->unsignedInteger('gift_count')->default(0)->after('gift_coins');
        });

        // Set-based backfill; plain correlated subqueries work on both MySQL and SQLite.
        DB::statement('UPDATE call_sessions SET gift_count = (SELECT COUNT(*) FROM call_gifts WHERE call_gifts.call_session_id = call_sessions.id) WHERE EXISTS (SELECT 1 FROM call_gifts WHERE call_gifts.call_session_id = call_sessions.id)');
    }

    public function down(): void
    {
        Schema::table('call_sessions', function (Blueprint $table): void {
            $table->dropColumn('gift_count');
        });
    }
};
