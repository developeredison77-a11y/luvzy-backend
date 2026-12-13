<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A settlement reference (bank/UTR number) can mark only one withdrawal as paid. NULLs stay allowed for unpaid rows.
        if (! Schema::hasIndex('withdrawal_requests', 'withdrawal_requests_settlement_reference_unique')) {
            Schema::table('withdrawal_requests', function (Blueprint $table): void {
                $table->unique('settlement_reference', 'withdrawal_requests_settlement_reference_unique');
            });
        }

        if (! Schema::hasColumn('host_payout_accounts', 'verified_by_admin_id')) {
            Schema::table('host_payout_accounts', function (Blueprint $table): void {
                $table->foreignId('verified_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('host_payout_account_audits', 'admin_user_id')) {
            Schema::table('host_payout_account_audits', function (Blueprint $table): void {
                $table->foreignId('admin_user_id')->nullable()->constrained('admin_users')->nullOnDelete();
                $table->string('reason', 1000)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('host_payout_account_audits', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('admin_user_id');
            $table->dropColumn('reason');
        });
        Schema::table('host_payout_accounts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('verified_by_admin_id');
        });
        Schema::table('withdrawal_requests', function (Blueprint $table): void {
            $table->dropUnique('withdrawal_requests_settlement_reference_unique');
        });
    }
};
