<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AdminUser;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\AdminMfaService;
use Illuminate\Console\Command;
use Illuminate\Http\Request;

/**
 * Break-glass reset of an administrator's two-factor authentication. Needs server access, so it works even when every
 * super admin is locked out. The administrator enrols again at the next sign in and all their sessions end.
 */
final class ResetAdminMfa extends Command
{
    protected $signature = 'admin:mfa-reset {email : Email of the administrator} {--force : Skip the confirmation prompt}';

    protected $description = 'Reset an administrator two-factor authentication (break-glass, server access only)';

    public function handle(AdminMfaService $mfa, AdminAuditService $audit): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $admin = AdminUser::query()->where('email', $email)->first();
        if ($admin === null) {
            $this->components->error('No administrator with that email.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm("Reset two-factor authentication for {$admin->email}? They must enrol again and all their sessions end.")) {
            $this->components->warn('Cancelled. Nothing changed.');

            return self::FAILURE;
        }

        $wasEnrolled = $admin->hasConfirmedTwoFactor();
        $mfa->reset($admin);
        $audit->record(
            Request::create('/', 'GET', server: ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'artisan admin:mfa-reset']),
            'admin.mfa.reset',
            'succeeded',
            null,
            AdminUser::class,
            $admin->getKey(),
            'Break-glass reset from the server command line.',
            ['enrolled' => $wasEnrolled],
            ['enrolled' => false, 'via' => 'cli'],
        );

        $this->components->info("Two-factor authentication reset for {$admin->email}. They will enrol again at the next sign in.");

        return self::SUCCESS;
    }
}
