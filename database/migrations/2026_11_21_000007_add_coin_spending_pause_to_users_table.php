<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chargeback protection for buyers: spending coins (chat packs, Spotlight, calls) pauses while a chargeback on one of
 * their purchases is open. Unlike switching the wallet off, purchases, refund clawbacks and admin corrections still work.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('coin_spending_paused_at')->nullable()->after('earnings_hold_reason');
            $table->string('coin_spending_pause_reason', 255)->nullable()->after('coin_spending_paused_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['coin_spending_paused_at', 'coin_spending_pause_reason']);
        });
    }
};
