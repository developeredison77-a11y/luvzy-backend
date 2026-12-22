<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            // Caller ids that already rang out on her in the current streak; each caller counts once per streak.
            $table->json('missed_call_streak_callers')->nullable()->after('missed_call_streak');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('missed_call_streak_callers');
        });
    }
};
