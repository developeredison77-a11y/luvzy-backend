<?php

use App\Services\HostPlans\HostPlanEligibilityEnforcer;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** One-time data fix at deploy: hosts above what their withdrawals allow move down; girls without a plan get the default. */
    public function up(): void
    {
        app(HostPlanEligibilityEnforcer::class)->run();
    }

    public function down(): void
    {
        // Moves are recorded as history rows and are not reversed.
    }
};
