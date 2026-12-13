<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX = 'notification_deliveries_run_user_unique';

    /**
     * One delivery per member per campaign run, so a retried or duplicated run cannot insert (or push) twice.
     * NULL `campaign_run_id` (automatic rows) never collides on MySQL or SQLite. Existing duplicates, which only a
     * past double run can have produced, are reduced to the oldest row first so the index can always be created.
     * `call_session_id` lets MissedCallPresenceGuard find the incoming-call delivery of a call.
     */
    public function up(): void
    {
        if (! Schema::hasTable('notification_deliveries')) {
            return;
        }

        if (! Schema::hasColumn('notification_deliveries', 'call_session_id')) {
            Schema::table('notification_deliveries', function (Blueprint $table): void {
                $table->unsignedBigInteger('call_session_id')->nullable();
                $table->index('call_session_id', 'notification_deliveries_call_session_idx');
            });
        }

        if (Schema::hasIndex('notification_deliveries', self::INDEX)) {
            return;
        }

        $duplicates = DB::table('notification_deliveries')->whereNotNull('campaign_run_id')
            ->select('campaign_run_id', 'user_id', DB::raw('MIN(id) AS keep_id'))
            ->groupBy('campaign_run_id', 'user_id')->havingRaw('COUNT(*) > 1')->get();
        foreach ($duplicates as $row) {
            DB::table('notification_deliveries')
                ->where('campaign_run_id', $row->campaign_run_id)->where('user_id', $row->user_id)
                ->where('id', '!=', $row->keep_id)->delete();
        }

        Schema::table('notification_deliveries', function (Blueprint $table): void {
            $table->unique(['campaign_run_id', 'user_id'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('notification_deliveries')) {
            return;
        }
        if (Schema::hasIndex('notification_deliveries', self::INDEX)) {
            // MySQL (errno 1553): the campaign_run_id foreign key needs an index of its own once the unique one goes.
            if (! Schema::hasIndex('notification_deliveries', ['campaign_run_id'])) {
                Schema::table('notification_deliveries', fn (Blueprint $table) => $table->index('campaign_run_id', 'notification_deliveries_campaign_run_idx'));
            }
            Schema::table('notification_deliveries', fn (Blueprint $table) => $table->dropUnique(self::INDEX));
        }
        if (Schema::hasColumn('notification_deliveries', 'call_session_id')) {
            Schema::table('notification_deliveries', function (Blueprint $table): void {
                $table->dropIndex('notification_deliveries_call_session_idx');
                $table->dropColumn('call_session_id');
            });
        }
    }
};
