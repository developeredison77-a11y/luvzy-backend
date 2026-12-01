<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // subject_key ("p:{purchase id}" or "w:{wallet id}") is never NULL, so unique(type, subject_key) really is one row per
        // finding (the older unique index cannot be, because NULLs are distinct). details_hash lets the audit tell an unchanged
        // finding from a changed one; resolution_history keeps what earlier resolutions said when a finding is reopened.
        Schema::table('payment_discrepancies', function (Blueprint $table): void {
            $table->string('subject_key', 40)->default('');
            $table->string('details_hash', 40)->nullable();
            $table->timestamp('reopened_at')->nullable();
            $table->json('resolution_history')->nullable();
        });

        DB::table('payment_discrepancies')->orderBy('id')->each(function (object $row): void {
            $key = $row->coin_purchase_id !== null ? 'p:'.$row->coin_purchase_id : ($row->wallet_account_id !== null ? 'w:'.$row->wallet_account_id : 'x:'.$row->id);
            DB::table('payment_discrepancies')->where('id', $row->id)->update(['subject_key' => $key]);
        });

        $this->removeDuplicates();

        Schema::table('payment_discrepancies', function (Blueprint $table): void {
            $table->unique(['type', 'subject_key'], 'payment_discrepancies_subject_unique');
        });
    }

    /** Keeps the lowest id per (type, subject_key) so the unique index can always be created. Safe to run again. */
    public function removeDuplicates(): void
    {
        // The ids are read first: MySQL does not allow a DELETE whose subquery reads the same table.
        $extra = DB::table('payment_discrepancies as d')
            ->join('payment_discrepancies as k', function ($join): void {
                $join->on('d.type', '=', 'k.type')->on('d.subject_key', '=', 'k.subject_key')->whereColumn('k.id', '<', 'd.id');
            })
            ->distinct()->pluck('d.id');
        foreach ($extra->chunk(500) as $ids) {
            DB::table('payment_discrepancies')->whereIn('id', $ids->all())->delete();
        }
    }

    public function down(): void
    {
        Schema::table('payment_discrepancies', function (Blueprint $table): void {
            $table->dropUnique('payment_discrepancies_subject_unique');
        });
        Schema::table('payment_discrepancies', function (Blueprint $table): void {
            $table->dropColumn(['subject_key', 'details_hash', 'reopened_at', 'resolution_history']);
        });
    }
};
