<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $unassignedHosts = DB::table('users')->where('is_paid_host', true)->whereNull('host_call_plan_id')->count();
        if ($unassignedHosts > 0) {
            throw new RuntimeException("Cannot remove user pricing: {$unassignedHosts} paid host account(s) still need an approved plan. Run host-plans:legacy-pricing-report, review the report, assign plans in Admin, then retry.");
        }

        $ordinaryPlanAssignments = DB::table('users')
            ->where('is_paid_host', false)
            ->whereNotNull('host_call_plan_id')
            ->count();
        if ($ordinaryPlanAssignments > 0) {
            throw new RuntimeException("Cannot remove user pricing: {$ordinaryPlanAssignments} ordinary account(s) have host-only plan assignments.");
        }

        $ineligibleHosts = DB::table('users')
            ->leftJoin('user_profiles', 'user_profiles.user_id', '=', 'users.id')
            ->where('users.is_paid_host', true)
            ->where(function ($query): void {
                $query->whereNull('user_profiles.id')->orWhere('user_profiles.account_type', '!=', 'girl');
            })
            ->count();
        if ($ineligibleHosts > 0) {
            throw new RuntimeException("Cannot remove user pricing: {$ineligibleHosts} paid host account(s) are not associated with female profiles.");
        }

        $columns = array_values(array_filter(
            ['coins_per_minute_video', 'coins_per_minute_audio', 'coins_per_minute_chat'],
            static fn (string $column): bool => Schema::hasColumn('users', $column),
        ));

        if ($columns !== []) {
            Schema::table('users', function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('This migration is irreversible: dropped user pricing cannot be reconstructed. Restore the approved database backup to recover it.');
    }
};
