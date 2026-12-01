<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Permission to reconcile coin purchases against Razorpay and replay stored webhook events, granted to Super Admin and
 * Finance Manager. Mirrored in database/seeders/AdminAccessSeeder.php.
 */
return new class extends Migration
{
    private const SLUG = 'payments.reconcile';

    private const NAME = 'Reconcile payments and replay Razorpay webhooks';

    /** @var list<string> */
    private const ROLES = ['super-admin', 'finance-manager'];

    public function up(): void
    {
        $now = now();
        DB::table('admin_permissions')->updateOrInsert(
            ['slug' => self::SLUG],
            ['name' => self::NAME, 'module' => 'finance', 'created_at' => $now, 'updated_at' => $now],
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
        $id = DB::table('admin_permissions')->where('slug', self::SLUG)->value('id');
        if ($id === null) {
            return;
        }
        DB::table('admin_permission_role')->where('admin_permission_id', $id)->delete();
        DB::table('admin_permissions')->where('id', $id)->delete();
    }
};
