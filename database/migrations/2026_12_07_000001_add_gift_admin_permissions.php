<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var array<string, string> slug => name */
    private const PERMISSIONS = [
        'gifts.view' => 'View gift transactions',
        'gifts.settings.manage' => 'Manage daily gift caps',
    ];

    public function up(): void
    {
        $now = now();
        $roleIds = DB::table('admin_roles')->whereIn('slug', ['super-admin', 'finance-manager'])->pluck('id');
        foreach (self::PERMISSIONS as $slug => $name) {
            DB::table('admin_permissions')->updateOrInsert(
                ['slug' => $slug],
                ['name' => $name, 'module' => 'finance', 'created_at' => $now, 'updated_at' => $now],
            );
            $permissionId = DB::table('admin_permissions')->where('slug', $slug)->value('id');
            foreach ($roleIds as $roleId) {
                DB::table('admin_permission_role')->insertOrIgnore([
                    'admin_permission_id' => $permissionId, 'admin_role_id' => $roleId, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::PERMISSIONS) as $slug) {
            $permissionId = DB::table('admin_permissions')->where('slug', $slug)->value('id');
            if ($permissionId !== null) {
                DB::table('admin_permission_role')->where('admin_permission_id', $permissionId)->delete();
                DB::table('admin_permissions')->where('id', $permissionId)->delete();
            }
        }
    }
};
