<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const FEE_COLUMNS = ['service_fee_bps', 'service_fee_minor', 'handling_charge_minor', 'net_payable_minor'];

    public function up(): void
    {
        // Fee snapshot taken when the request is created; NULL on older rows means no fee was recorded.
        if (! Schema::hasColumn('withdrawal_requests', 'service_fee_bps')) {
            Schema::table('withdrawal_requests', function (Blueprint $table): void {
                $table->unsignedSmallInteger('service_fee_bps')->nullable();
                $table->unsignedBigInteger('service_fee_minor')->nullable();
                $table->unsignedBigInteger('handling_charge_minor')->nullable();
                $table->unsignedBigInteger('net_payable_minor')->nullable();
            });
        }
        // The same snapshot in the append-only trail.
        if (! Schema::hasColumn('withdrawal_status_histories', 'metadata')) {
            Schema::table('withdrawal_status_histories', function (Blueprint $table): void {
                $table->json('metadata')->nullable();
            });
        }
        // The proof the payout was recorded with. No foreign key: the proofs table already points back here.
        if (! Schema::hasColumn('withdrawal_requests', 'payment_proof_id')) {
            Schema::table('withdrawal_requests', function (Blueprint $table): void {
                $table->unsignedBigInteger('payment_proof_id')->nullable()->index();
            });
        }
        if (! Schema::hasTable('withdrawal_payment_proofs')) {
            Schema::create('withdrawal_payment_proofs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('withdrawal_request_id')->index()->constrained('withdrawal_requests')->restrictOnDelete();
                $table->foreignId('uploaded_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
                $table->string('disk', 16);
                $table->string('path', 255)->unique();
                $table->string('mime', 32);
                $table->string('extension', 8);
                $table->unsignedInteger('size_bytes');
                $table->unsignedInteger('width');
                $table->unsignedInteger('height');
                $table->char('original_sha256', 64)->index();
                $table->char('stored_sha256', 64);
                $table->string('note', 1000);
                $table->timestamp('created_at')->useCurrent();
            });
        }
    }

    public function down(): void
    {
        $columns = array_values(array_filter(
            [...self::FEE_COLUMNS, 'payment_proof_id'],
            static fn (string $column): bool => Schema::hasColumn('withdrawal_requests', $column),
        ));
        $recorded = false;
        if ($columns !== []) {
            $query = DB::table('withdrawal_requests');
            foreach ($columns as $index => $column) {
                $index === 0 ? $query->whereNotNull($column) : $query->orWhereNotNull($column);
            }
            $recorded = $query->exists();
        }
        $recorded = $recorded || (Schema::hasColumn('withdrawal_status_histories', 'metadata')
            && DB::table('withdrawal_status_histories')->whereNotNull('metadata')->exists());
        if ($recorded || (Schema::hasTable('withdrawal_payment_proofs') && DB::table('withdrawal_payment_proofs')->exists())) {
            throw new RuntimeException('Withdrawals hold fee snapshots or payment proofs; back up before rollback; these financial records would be lost.');
        }

        Schema::dropIfExists('withdrawal_payment_proofs');
        if (Schema::hasColumn('withdrawal_status_histories', 'metadata')) {
            Schema::table('withdrawal_status_histories', function (Blueprint $table): void {
                $table->dropColumn('metadata');
            });
        }
        if (in_array('payment_proof_id', $columns, true)) {
            Schema::table('withdrawal_requests', function (Blueprint $table): void {
                $table->dropIndex(['payment_proof_id']);
            });
        }
        if ($columns !== []) {
            Schema::table('withdrawal_requests', function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }
    }
};
