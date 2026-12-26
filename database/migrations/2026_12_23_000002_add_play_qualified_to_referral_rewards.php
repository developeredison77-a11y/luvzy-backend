<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Additive only: marks rewards whose friend qualified through Google Play purchases (the Play review hold counts them).
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('referral_rewards', 'play_qualified')) {
            Schema::table('referral_rewards', function (Blueprint $table): void {
                $table->boolean('play_qualified')->default(false)->after('hold_reasons');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('referral_rewards', 'play_qualified')) {
            Schema::table('referral_rewards', function (Blueprint $table): void {
                $table->dropColumn('play_qualified');
            });
        }
    }
};
