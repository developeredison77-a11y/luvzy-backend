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
            // Host calls declined or left unanswered in a row; reset when she answers or goes online herself.
            $table->unsignedSmallInteger('missed_call_streak')->default(0)->after('presence_status');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('missed_call_streak');
        });
    }
};
