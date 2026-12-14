<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const SLUG = 'gifts.settings.manage';

    public function up(): void
    {
        $this->rename('Manage gift catalog and daily caps');
    }

    public function down(): void
    {
        $this->rename('Manage daily gift caps');
    }

    /** The slug and its role assignments stay; only the display name changes. */
    private function rename(string $name): void
    {
        $now = now();
        DB::table('admin_permissions')->updateOrInsert(
            ['slug' => self::SLUG],
            ['name' => $name, 'module' => 'finance', 'updated_at' => $now] + (DB::table('admin_permissions')->where('slug', self::SLUG)->exists() ? [] : ['created_at' => $now]),
        );
    }
};
