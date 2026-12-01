<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Permission to reset another administrator's two-factor authentication, granted to Super Admin only.
 * Mirrored in database/seeders/AdminAccessSeeder.php.
 */
return new class extends Migration
{
    private const SLUG = 'admins.mfa.reset';

    public function up(): void
    {
        $now = now();
        DB::table('admin_permissions')->updateOrInsert(
            ['slug' => self::SLUG],
            ['name' => "Reset another administrator's two-factor authentication", 'module' => 'administration', 'created_at' => $now, 'updated_at' => $now],
        );
        $permissionId = DB::table('admin_permissions')->where('slug', self::SLUG)->value('id');
        foreach (DB::table('admin_roles')->where('slug', 'super-admin')->pluck('id') as $roleId) {
            DB::table('admin_permission_role')->insertOrIgnore([
                'admin_permission_id' => $permissionId, 'admin_role_id' => $roleId, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        $id = DB::table('admin_permissions')->where('slug', self::SLUG)->value('id');
        if ($id !== null) {
            DB::table('admin_permission_role')->where('admin_permission_id', $id)->delete();
            DB::table('admin_permissions')->where('id', $id)->delete();
        }
    }
};
