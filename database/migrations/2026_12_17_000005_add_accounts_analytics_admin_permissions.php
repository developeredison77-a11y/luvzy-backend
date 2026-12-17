<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var array<string, string> slug => name */
    private const PERMISSIONS = [
        'accounts_analytics.view' => 'View accounts analytics',
        'accounts_analytics.sync' => 'Sync provider analytics and acknowledge alerts',
        'accounts_analytics.manage' => 'Manage accounts analytics settings',
    ];

    private const MODULE = 'accounts_analytics';

    private const ROLES = ['super-admin', 'finance-manager'];

    public function up(): void
    {
        $now = now();
        $roleIds = DB::table('admin_roles')->whereIn('slug', self::ROLES)->pluck('id');
        foreach (self::PERMISSIONS as $slug => $name) {
            DB::table('admin_permissions')->updateOrInsert(
                ['slug' => $slug],
                ['name' => $name, 'module' => self::MODULE, 'created_at' => $now, 'updated_at' => $now],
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
