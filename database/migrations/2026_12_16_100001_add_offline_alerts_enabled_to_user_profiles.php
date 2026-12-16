<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The host's own switch for the "you are offline" push. Default on, so every existing host gets it on. */
    public function up(): void
    {
        if (! Schema::hasColumn('user_profiles', 'offline_alerts_enabled')) {
            Schema::table('user_profiles', function (Blueprint $table): void {
                $table->boolean('offline_alerts_enabled')->default(true);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('user_profiles', 'offline_alerts_enabled')) {
            Schema::table('user_profiles', function (Blueprint $table): void {
                $table->dropColumn('offline_alerts_enabled');
            });
        }
    }
};
