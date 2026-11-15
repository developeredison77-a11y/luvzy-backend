<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AdminRole;
use App\Models\AdminUser;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class CreateAdminUser extends Command
{
    protected $signature = 'admin:create';

    protected $description = 'Create an administrator interactively without a default password';

    public function handle(): int
    {
        $name = trim($this->ask('Administrator name'));
        $email = mb_strtolower(trim($this->ask('Administrator email')));
        $password = (string) $this->secret('Administrator password (minimum 14 characters)');
        $confirmation = (string) $this->secret('Confirm password');

        $validator = Validator::make(
            ['name' => $name, 'email' => $email, 'password' => $password, 'password_confirmation' => $confirmation],
            [
                'name' => ['required', 'string', 'max:120'],
                'email' => ['required', 'email', 'max:255', 'unique:admin_users,email'],
                'password' => ['required', 'string', 'min:14', 'confirmed'],
            ],
        );

        if ($validator->fails()) {
            $this->components->error($validator->errors()->first());

            return self::FAILURE;
        }

        if (AdminRole::query()->doesntExist()) {
            (new AdminAccessSeeder)->run();
        }

        DB::transaction(function () use ($name, $email, $password): void {
            $admin = AdminUser::query()->create(['name' => $name, 'email' => $email, 'password' => $password]);
            $superAdmin = AdminRole::query()->where('slug', 'super-admin')->firstOrFail();
            $admin->roles()->attach($superAdmin->getKey());
        });

        $this->components->info("Administrator {$email} created and assigned the initial Super Admin role.");

        return self::SUCCESS;
    }
}
