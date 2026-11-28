<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('host_payout_accounts')) {
            Schema::create('host_payout_accounts', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
                $table->text('account_holder_name');
                $table->text('bank_name');
                $table->text('account_number');
                $table->string('account_number_last4', 4);
                $table->text('ifsc_code');
                $table->string('verification_status', 16)->default('pending');
                $table->timestamp('verified_at')->nullable();
                $table->timestamps();
                $table->index(['verification_status', 'updated_at']);
            });
        }

        $auditIndexName = 'hpa_audits_account_created_idx';
        if (! Schema::hasTable('host_payout_account_audits')) {
            Schema::create('host_payout_account_audits', function (Blueprint $table) use ($auditIndexName): void {
                $table->id();
                $table->foreignId('host_payout_account_id')->constrained()->restrictOnDelete();
                $table->foreignId('user_id')->constrained()->restrictOnDelete();
                $table->string('action', 24);
                $table->json('changed_fields');
                $table->timestamp('created_at')->useCurrent();
                $table->index(['host_payout_account_id', 'created_at'], $auditIndexName);
            });
        } elseif (! collect(Schema::getIndexes('host_payout_account_audits'))->contains(fn (array $index): bool => $index['name'] === $auditIndexName)) {
            Schema::table('host_payout_account_audits', function (Blueprint $table) use ($auditIndexName): void {
                $table->index(['host_payout_account_id', 'created_at'], $auditIndexName);
            });
        }

        if (! Schema::hasColumn('withdrawal_requests', 'idempotency_key')) {
            Schema::table('withdrawal_requests', function (Blueprint $table): void {
                $table->string('idempotency_key', 100)->nullable()->unique();
            });
        }
        if (! Schema::hasColumn('withdrawal_requests', 'payout_account_id')) {
            Schema::table('withdrawal_requests', function (Blueprint $table): void {
                $table->foreignId('payout_account_id')->nullable()->constrained('host_payout_accounts')->nullOnDelete();
            });
        }
        if (! Schema::hasColumn('withdrawal_requests', 'completed_at')) {
            Schema::table('withdrawal_requests', function (Blueprint $table): void {
                $table->timestamp('completed_at')->nullable();
            });
        }
        if (! Schema::hasColumn('withdrawal_requests', 'settlement_reference')) {
            Schema::table('withdrawal_requests', function (Blueprint $table): void {
                $table->string('settlement_reference', 120)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (DB::table('host_payout_accounts')->exists() || DB::table('host_payout_account_audits')->exists()
            || DB::table('withdrawal_requests')->whereNotNull('idempotency_key')->exists()) {
            throw new RuntimeException('Host payout and withdrawal history is financial data. Export and archive it before rolling back this migration.');
        }

        Schema::table('withdrawal_requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('payout_account_id');
            $table->dropUnique(['idempotency_key']);
            $table->dropColumn(['idempotency_key', 'completed_at', 'settlement_reference']);
        });

        Schema::dropIfExists('host_payout_account_audits');
        Schema::dropIfExists('host_payout_accounts');
    }
};
