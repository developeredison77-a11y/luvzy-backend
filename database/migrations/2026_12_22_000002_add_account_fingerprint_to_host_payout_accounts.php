<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('host_payout_accounts', 'account_fingerprint')) {
            return;
        }

        // Keyed hash (HMAC) of account number + IFSC, so a bank account shared by several hosts can be found although the
        // columns are encrypted. Not unique on purpose: sharing is a review signal, never a block. Filled by the save path
        // and by `php artisan payouts:fingerprint-backfill`.
        Schema::table('host_payout_accounts', function (Blueprint $table): void {
            $table->string('account_fingerprint', 64)->nullable()->index('hpa_account_fingerprint_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('host_payout_accounts', 'account_fingerprint')) {
            return;
        }

        Schema::table('host_payout_accounts', function (Blueprint $table): void {
            $table->dropIndex('hpa_account_fingerprint_idx');
            $table->dropColumn('account_fingerprint');
        });
    }
};
