<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Lifetime completed withdrawals (paise) a host needs before she may use the plan. */
    private const THRESHOLDS = ['standard' => 2000000, 'premium' => 5000000];

    public function up(): void
    {
        Schema::table('host_call_plans', function (Blueprint $table): void {
            $table->unsignedBigInteger('minimum_lifetime_withdrawal_minor')->default(0)->after('commission_percentage');
        });

        // History rows written by the system (eligibility move-down) are told apart from her own choices and the admin's.
        Schema::table('host_call_plan_selections', function (Blueprint $table): void {
            $table->string('source', 24)->nullable()->after('selected_at');
        });

        foreach (self::THRESHOLDS as $key => $minimum) {
            // The sign-up default must stay open to every new host, so it never gets a minimum.
            $plans = DB::table('host_call_plans')
                ->where(fn ($query) => $query->where('slug', $key)->orWhereRaw('LOWER(name) = ?', [$key]));
            foreach ((clone $plans)->where('is_default', true)->pluck('name') as $name) {
                echo "  Skipped the withdrawal minimum for the default plan \"{$name}\".".PHP_EOL;
            }
            $plans->where('is_default', false)->update(['minimum_lifetime_withdrawal_minor' => $minimum]);
        }
    }

    public function down(): void
    {
        Schema::table('host_call_plan_selections', function (Blueprint $table): void {
            $table->dropColumn('source');
        });
        Schema::table('host_call_plans', function (Blueprint $table): void {
            $table->dropColumn('minimum_lifetime_withdrawal_minor');
        });
    }
};
