<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An admin can lift a host's plan-change wait (e.g. after a contact request). The wait is lifted when this time is
 * at or after her last own choice; her next own change starts a new wait.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('host_plan_wait_reset_at')->nullable()->after('host_plan_selected_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('host_plan_wait_reset_at');
        });
    }
};
