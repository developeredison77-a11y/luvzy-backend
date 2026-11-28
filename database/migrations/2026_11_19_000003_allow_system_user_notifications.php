<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * System notifications (for example a missed call) are not part of an admin campaign run.
     * The (campaign_run_id, user_id) unique index still holds: NULL values never collide.
     */
    public function up(): void
    {
        Schema::table('user_notifications', function (Blueprint $table): void {
            $table->unsignedBigInteger('campaign_run_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('user_notifications')->whereNull('campaign_run_id')->delete();
        Schema::table('user_notifications', function (Blueprint $table): void {
            $table->unsignedBigInteger('campaign_run_id')->nullable(false)->change();
        });
    }
};
