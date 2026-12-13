<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const SLUG = 'calls.end';

    private const ROLES = ['super-admin', 'operations-admin'];

    public function up(): void
    {
        $now = now();
        DB::table('admin_permissions')->updateOrInsert(
            ['slug' => self::SLUG],
            ['name' => 'End calls', 'module' => 'calls', 'created_at' => $now, 'updated_at' => $now],
        );
        $permissionId = DB::table('admin_permissions')->where('slug', self::SLUG)->value('id');
        foreach (DB::table('admin_roles')->whereIn('slug', self::ROLES)->pluck('id') as $roleId) {
            DB::table('admin_permission_role')->insertOrIgnore([
                'admin_permission_id' => $permissionId, 'admin_role_id' => $roleId, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        $permissionId = DB::table('admin_permissions')->where('slug', self::SLUG)->value('id');
        if ($permissionId !== null) {
            DB::table('admin_permission_role')->where('admin_permission_id', $permissionId)->delete();
            DB::table('admin_permissions')->where('id', $permissionId)->delete();
        }
    }
};
