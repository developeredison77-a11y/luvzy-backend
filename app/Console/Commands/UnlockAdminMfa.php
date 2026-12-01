<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AdminUser;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\AdminMfaService;
use Illuminate\Console\Command;
use Illuminate\Http\Request;

/**
 * Lifts the code-attempt lock of an administrator without touching their enrolment: for an admin locked out by failed
 * codes (their own typos or someone guessing). Needs server access and is audited.
 */
final class UnlockAdminMfa extends Command
{
    protected $signature = 'admin:mfa-unlock {email : Email of the administrator} {--force : Skip the confirmation prompt}';

    protected $description = 'Lift the two-factor attempt lock of an administrator (server access only)';

    public function handle(AdminMfaService $mfa, AdminAuditService $audit): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $admin = AdminUser::query()->where('email', $email)->first();
        if ($admin === null) {
            $this->components->error('No administrator with that email.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm("Lift the two-factor attempt lock for {$admin->email}? Their failed-attempt counters are cleared.")) {
            $this->components->warn('Cancelled. Nothing changed.');

            return self::FAILURE;
        }

        $mfa->unlock($admin);
        $audit->record(
            Request::create('/', 'GET', server: ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'artisan admin:mfa-unlock']),
            'admin.mfa.unlocked',
            'succeeded',
            null,
            AdminUser::class,
            $admin->getKey(),
            'Attempt lock lifted from the server command line.',
            null,
            ['via' => 'cli'],
        );

        $this->components->info("Two-factor attempt lock lifted for {$admin->email}.");

        return self::SUCCESS;
    }
}
