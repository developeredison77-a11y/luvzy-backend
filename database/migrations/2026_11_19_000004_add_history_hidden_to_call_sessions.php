<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Per-participant "remove from my history" marks. Rows are never deleted: billing, earnings and admin
        // reports keep reading every call, and the other participant's history is unaffected.
        Schema::table('call_sessions', function (Blueprint $table): void {
            $table->timestamp('caller_hidden_at')->nullable()->after('callee_last_seen_at');
            $table->timestamp('callee_hidden_at')->nullable()->after('caller_hidden_at');
        });
    }

    public function down(): void
    {
        Schema::table('call_sessions', function (Blueprint $table): void {
            $table->dropColumn(['caller_hidden_at', 'callee_hidden_at']);
        });
    }
};
