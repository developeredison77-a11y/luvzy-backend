<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * table => [index name => columns]. Additive only; an index is skipped when one with the same name or the same
     * column list already exists, and down() drops only the named indexes defined here.
     *
     * @return array<string, array<string, list<string>>>
     */
    private function indexes(): array
    {
        return [
            'users' => [
                'users_pending_profile_image_idx' => ['pending_profile_image_path'],
                'users_home_people_idx' => ['status', 'is_verified', 'explore_visible', 'presence_status', 'created_at'],
                'users_explore_order_idx' => ['status', 'is_verified', 'explore_visible', 'order_number', 'id'],
            ],
            'call_sessions' => [
                'call_sessions_created_id_idx' => ['created_at', 'id'],
                'call_sessions_caller_hidden_idx' => ['caller_id', 'caller_hidden_at'],
                'call_sessions_callee_hidden_idx' => ['callee_id', 'callee_hidden_at'],
            ],
            'call_gifts' => [
                'call_gifts_created_id_idx' => ['created_at', 'id'],
            ],
            'admin_audit_logs' => [
                'admin_audit_logs_created_at_idx' => ['created_at'],
            ],
            'call_minute_reversals' => [
                'call_minute_reversals_created_at_idx' => ['created_at'],
            ],
            'coin_purchases' => [
                'coin_purchases_paid_at_idx' => ['paid_at'],
            ],
            'user_notifications' => [
                'user_notifications_user_read_idx' => ['user_id', 'read_at'],
            ],
        ];
    }

    public function up(): void
    {
        // migrate --pretend cannot introspect (every check would read as missing), so it lists all statements.
        $pretending = DB::connection()->pretending();
        foreach ($this->indexes() as $table => $indexes) {
            if (! $pretending && ! Schema::hasTable($table)) {
                continue;
            }
            foreach ($indexes as $name => $columns) {
                if (! $pretending && (! Schema::hasColumns($table, $columns)
                    || Schema::hasIndex($table, $name)
                    || Schema::hasIndex($table, $columns))) {
                    continue;
                }
                Schema::table($table, static function (Blueprint $blueprint) use ($columns, $name): void {
                    $blueprint->index($columns, $name);
                });
            }
        }
    }

    public function down(): void
    {
        foreach ($this->indexes() as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach (array_keys($indexes) as $name) {
                if (! Schema::hasIndex($table, $name)) {
                    continue;
                }
                Schema::table($table, static function (Blueprint $blueprint) use ($name): void {
                    $blueprint->dropIndex($name);
                });
            }
        }
    }
};
