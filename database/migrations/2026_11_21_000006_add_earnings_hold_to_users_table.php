<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Earnings hold: when coins a host was paid with are refunded or charged back, her withdrawals pause until an
 * administrator reviews and releases them (EarningsHoldService).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('earnings_held_at')->nullable()->after('is_paid_host');
            $table->string('earnings_hold_reason', 255)->nullable()->after('earnings_held_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['earnings_held_at', 'earnings_hold_reason']);
        });
    }
};
