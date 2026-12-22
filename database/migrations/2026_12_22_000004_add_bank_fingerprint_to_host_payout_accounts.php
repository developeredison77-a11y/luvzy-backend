<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Additive: keyed hash of account number + bank code (first 4 IFSC chars), so the same account at another branch still matches. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('host_payout_accounts', 'bank_fingerprint')) {
            return;
        }
        Schema::table('host_payout_accounts', function (Blueprint $table): void {
            $table->string('bank_fingerprint', 64)->nullable()->index('hpa_bank_fingerprint_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('host_payout_accounts', 'bank_fingerprint')) {
            return;
        }
        Schema::table('host_payout_accounts', function (Blueprint $table): void {
            $table->dropIndex('hpa_bank_fingerprint_idx');
            $table->dropColumn('bank_fingerprint');
        });
    }
};
