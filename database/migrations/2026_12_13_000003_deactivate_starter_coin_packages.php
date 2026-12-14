<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The three original starter packages were replaced by the owner's catalog. Switch them off where they exist;
 * never delete (past purchases reference them) and never touch any other row. A fresh database has none: no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        $query = DB::table('coin_packages')
            ->whereIn('code', ['starter-100', 'popular-500', 'value-1000'])
            ->where('is_active', true);
        $ids = (clone $query)->orderBy('id')->pluck('id')->all();
        if ($ids === []) {
            return;
        }

        $query->update(['is_active' => false, 'updated_at' => now()]);
        // A migration has no admin and no request, so the trail is the application log.
        Log::info('Starter coin packages deactivated by migration.', ['coin_package_ids' => $ids]);
    }

    public function down(): void
    {
        // Intentionally empty: re-activating retired packages would be a commercial decision, not a rollback.
    }
};
