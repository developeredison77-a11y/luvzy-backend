<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Admin permissions of the Languages & Translations module, granted to Super Admin only. Mirrored in
 * database/seeders/AdminAccessSeeder.php. (000007 and 000008 belong to other localization packages.)
 */
return new class extends Migration
{
    /** @var array<string, string> */
    private const PERMISSIONS = [
        'languages.view' => 'View languages and translations',
        'languages.manage' => 'Manage languages',
        'translations.edit' => 'Edit translations',
        'translations.review' => 'Review translations',
        'translations.legal.review' => 'Review legal and financial translations',
        'translations.publish' => 'Publish and roll back translations',
    ];

    public function up(): void
    {
        $now = now();
        $roleIds = DB::table('admin_roles')->where('slug', 'super-admin')->pluck('id');

        foreach (self::PERMISSIONS as $slug => $name) {
            DB::table('admin_permissions')->updateOrInsert(
                ['slug' => $slug],
                ['name' => $name, 'module' => 'localization', 'created_at' => $now, 'updated_at' => $now],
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
        $ids = DB::table('admin_permissions')->whereIn('slug', array_keys(self::PERMISSIONS))->pluck('id');
        DB::table('admin_permission_role')->whereIn('admin_permission_id', $ids)->delete();
        DB::table('admin_permissions')->whereIn('id', $ids)->delete();
    }
};
