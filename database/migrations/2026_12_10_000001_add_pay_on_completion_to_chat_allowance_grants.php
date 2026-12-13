<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_message_allowance_grants', function (Blueprint $table): void {
            // Pack price fixed when the pack opens. The coins are debited only when the pack is completed (paid_at set).
            $table->unsignedBigInteger('price_coins')->default(0)->after('coins_charged');
            $table->timestamp('paid_at')->nullable()->after('price_coins');
        });

        // Every grant that exists today was charged up front (or is an old included grant): it is already paid. Safe to
        // re-run: an open pack (extension, nothing charged yet) is never touched.
        DB::table('chat_message_allowance_grants')->whereNull('paid_at')->where(function ($grants): void {
            $grants->where('coins_charged', '>', 0)->orWhere('grant_type', '<>', 'extension');
        })->update([
            'price_coins' => DB::raw('coins_charged'),
            'paid_at' => DB::raw('COALESCE(created_at, CURRENT_TIMESTAMP)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('chat_message_allowance_grants', function (Blueprint $table): void {
            $table->dropColumn(['price_coins', 'paid_at']);
        });
    }
};
