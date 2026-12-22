<?php

declare(strict_types=1);

use App\Services\Wallet\EarningsMaturationService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // `suggested_payout_at`: informational payout date fixed when the request is created (requested_at + payout days then).
        if (! Schema::hasColumn('withdrawal_requests', 'suggested_payout_at')) {
            Schema::table('withdrawal_requests', function (Blueprint $table): void {
                $table->timestamp('suggested_payout_at')->nullable()->after('requested_at');
            });
        }

        // Existing requests get the date the screens showed so far (requested_at + the payout days read once, now).
        $missing = fn () => DB::table('withdrawal_requests')->whereNull('suggested_payout_at')->whereNotNull('requested_at');
        if (! $missing()->exists()) {
            return;
        }
        $days = app(EarningsMaturationService::class)->holdDays();
        $missing()->orderBy('id')->chunkById(500, function ($rows) use ($days): void {
            foreach ($rows as $row) {
                DB::table('withdrawal_requests')->where('id', $row->id)->update([
                    'suggested_payout_at' => Carbon::parse($row->requested_at)->addDays($days),
                ]);
            }
        });
    }

    public function down(): void
    {
        // Derived, informational column: the live setting can recompute it, so nothing is lost by dropping it.
        if (Schema::hasColumn('withdrawal_requests', 'suggested_payout_at')) {
            Schema::table('withdrawal_requests', function (Blueprint $table): void {
                $table->dropColumn('suggested_payout_at');
            });
        }
    }
};
