<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\AdminRole;
use App\Models\AdminUser;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = strtolower(trim((string) config('services.admin.email')));
        $password = config('services.admin.password');

        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || ! is_string($password) || $password === '') {
            throw new RuntimeException('Set valid ADMIN_MAIL and non-empty ADMIN_PASSWORD values before seeding the administrator.');
        }

        if (mb_strlen($password) < 14) {
            throw new RuntimeException('ADMIN_PASSWORD must be at least 14 characters long.');
        }

        $this->call(AdminAccessSeeder::class);

        DB::transaction(function () use ($email, $password): void {
            $admin = AdminUser::query()->firstOrCreate(
                ['email' => $email],
                [
                    'name' => 'Luvzy Admin',
                    'password' => $password,
                    'is_active' => true,
                ],
            );

            $role = AdminRole::query()->where('slug', 'super-admin')->firstOrFail();
            $admin->roles()->syncWithoutDetaching([$role->getKey()]);
        });

        $this->command?->info('Administrator account is ready.');
    }
}
