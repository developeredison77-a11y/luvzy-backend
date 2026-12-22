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
        // `host_message`: optional note the admin writes for the host when a request is rejected or its payout fails.
        // `cancelled_at`: when the host cancelled her own pending request.
        if (! Schema::hasColumn('withdrawal_requests', 'host_message')) {
            Schema::table('withdrawal_requests', function (Blueprint $table): void {
                $table->string('host_message', 500)->nullable();
            });
        }
        if (! Schema::hasColumn('withdrawal_requests', 'cancelled_at')) {
            Schema::table('withdrawal_requests', function (Blueprint $table): void {
                $table->timestamp('cancelled_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        $columns = array_values(array_filter(
            ['host_message', 'cancelled_at'],
            static fn (string $column): bool => Schema::hasColumn('withdrawal_requests', $column),
        ));
        if ($columns === []) {
            return;
        }

        $query = DB::table('withdrawal_requests');
        foreach ($columns as $index => $column) {
            $index === 0 ? $query->whereNotNull($column) : $query->orWhereNotNull($column);
        }
        if ($query->exists()) {
            throw new RuntimeException('Withdrawal requests hold host messages or cancel dates; back up before rollback; host messages/cancel dates would be lost.');
        }

        Schema::table('withdrawal_requests', function (Blueprint $table) use ($columns): void {
            $table->dropColumn($columns);
        });
    }
};
