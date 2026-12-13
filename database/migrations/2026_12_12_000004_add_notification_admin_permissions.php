<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const AUTOMATIC = 'notifications.automatic.manage';

    private const TEMPLATES = 'notifications.templates.manage';

    public function up(): void
    {
        $now = now();
        DB::table('admin_permissions')->updateOrInsert(
            ['slug' => self::AUTOMATIC],
            ['name' => 'Manage automatic notifications', 'module' => 'notifications', 'created_at' => $now, 'updated_at' => $now],
        );
        $permissionId = DB::table('admin_permissions')->where('slug', self::AUTOMATIC)->value('id');
        foreach (DB::table('admin_roles')->where('slug', 'super-admin')->pluck('id') as $roleId) {
            DB::table('admin_permission_role')->insertOrIgnore([
                'admin_permission_id' => $permissionId, 'admin_role_id' => $roleId, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        DB::table('admin_permissions')->where('slug', self::TEMPLATES)
            ->update(['name' => 'Manage notification templates and campaigns', 'updated_at' => $now]);
    }

    public function down(): void
    {
        $permissionId = DB::table('admin_permissions')->where('slug', self::AUTOMATIC)->value('id');
        if ($permissionId !== null) {
            DB::table('admin_permission_role')->where('admin_permission_id', $permissionId)->delete();
            DB::table('admin_permissions')->where('id', $permissionId)->delete();
        }
        DB::table('admin_permissions')->where('slug', self::TEMPLATES)
            ->update(['name' => 'Manage in-app notification drafts', 'updated_at' => now()]);
    }
};
