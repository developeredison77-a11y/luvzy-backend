<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The in-app notifications switch now stops every notification when off (not only admin announcements), so it
 * becomes opt-out: on for every existing member and on by default for new profiles. Agreed with the product owner
 * on 2026-11-21. Members can still switch it off in Settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_profiles', function (Blueprint $table): void {
            $table->boolean('notifications_enabled')->default(true)->change();
        });
        DB::table('user_profiles')->where('notifications_enabled', false)->update(['notifications_enabled' => true]);
    }

    public function down(): void
    {
        // Members' choices made after this migration cannot be told apart from the switch-on, so only the default
        // is put back.
        Schema::table('user_profiles', function (Blueprint $table): void {
            $table->boolean('notifications_enabled')->default(false)->change();
        });
    }
};
