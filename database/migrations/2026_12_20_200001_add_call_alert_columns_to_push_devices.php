<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the phone reports about incoming-call alerts. `incoming_call_channel`: enabled|blocked|unknown (a blocked
        // channel cannot ring). `full_screen_intent`: granted|denied|unknown, stored for diagnostics only. Null = older app build.
        Schema::table('push_devices', function (Blueprint $table): void {
            $table->string('incoming_call_channel', 16)->nullable()->after('notifications_permission');
            $table->string('full_screen_intent', 16)->nullable()->after('incoming_call_channel');
        });
    }

    public function down(): void
    {
        Schema::table('push_devices', function (Blueprint $table): void {
            $table->dropColumn(['incoming_call_channel', 'full_screen_intent']);
        });
    }
};
