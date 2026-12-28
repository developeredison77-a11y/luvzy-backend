<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AccountDeletion;
use App\Models\User;
use App\Services\Account\AccountDeletionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Accounts the old "delete account" flow only suspended. A dry run (the default) only counts them; --execute deletes
 * and erases them like a new request. Prints counts only, never personal data.
 */
final class EraseLegacyClosures extends Command
{
    private const LEGACY_REASON = 'Member requested account deletion';

    protected $signature = 'accounts:erase-legacy-closures {--dry-run : Only count (default)} {--execute : Delete and erase the accounts}';

    protected $description = 'Erase accounts that the old deletion flow only suspended (dry run unless --execute)';

    public function handle(AccountDeletionService $deletion): int
    {
        $execute = $this->option('execute') && ! $this->option('dry-run');
        $found = $erased = $skipped = 0;

        User::query()->where('status', 'suspended')->chunkById(200, function ($users) use ($deletion, $execute, &$found, &$erased, &$skipped): void {
            foreach ($users as $user) {
                $latest = DB::table('user_status_histories')->where('user_id', $user->getKey())
                    ->orderByDesc('created_at')->orderByDesc('id')->first(['admin_user_id', 'reason']);
                if ($latest === null || $latest->admin_user_id !== null || ! str_starts_with((string) $latest->reason, self::LEGACY_REASON)) {
                    continue;
                }
                $found++;
                if (! $execute) {
                    continue;
                }
                try {
                    $deletion->close($user, '', AccountDeletion::SOURCE_LEGACY);
                } catch (ValidationException) {
                    // A pending withdrawal or call: run again once it is settled.
                    $skipped++;

                    continue;
                }
                // The old rows hold the member's own words.
                DB::table('user_status_histories')->where('user_id', $user->getKey())->whereNull('admin_user_id')
                    ->where('reason', 'like', self::LEGACY_REASON.':%')->update(['reason' => self::LEGACY_REASON.'.']);
                $erased++;
            }
        });

        $this->info($execute
            ? "Legacy closures: {$found} found, {$erased} deleted, {$skipped} skipped."
            : "Dry run: {$found} legacy closures found. Run with --execute to erase them.");

        return self::SUCCESS;
    }
}
