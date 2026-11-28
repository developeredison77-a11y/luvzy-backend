<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Why a story is hidden, shown to admins in the story list. hidden_by stays null when the system hid it
        // (automatic hide after repeated reports).
        Schema::table('stories', function (Blueprint $table): void {
            $table->string('hidden_reason', 1000)->nullable()->after('hidden_by');
        });
    }

    public function down(): void
    {
        Schema::table('stories', function (Blueprint $table): void {
            $table->dropColumn('hidden_reason');
        });
    }
};
