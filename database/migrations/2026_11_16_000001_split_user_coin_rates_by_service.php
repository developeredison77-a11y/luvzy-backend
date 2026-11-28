<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->renameColumn('coins_per_minute', 'coins_per_minute_video');
            $table->unsignedInteger('coins_per_minute_audio')->default(50);
            $table->unsignedInteger('coins_per_minute_chat')->default(10);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['coins_per_minute_audio', 'coins_per_minute_chat']);
            $table->renameColumn('coins_per_minute_video', 'coins_per_minute');
        });
    }
};
