<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\EraseDeletedAccount;
use App\Models\AccountDeletion;
use Illuminate\Console\Command;
use Throwable;

final class ResumeAccountErasures extends Command
{
    protected $signature = 'accounts:resume-erasures';

    protected $description = 'Queue the erasure again for deleted accounts whose erasure has not finished';

    public function handle(): int
    {
        $queued = 0;
        AccountDeletion::query()
            ->where(fn ($query) => $query
                ->whereIn('status', [AccountDeletion::STATUS_PENDING, AccountDeletion::STATUS_FAILED])
                ->orWhere(fn ($stuck) => $stuck->where('status', AccountDeletion::STATUS_ERASING)->where('updated_at', '<', now()->subMinutes(30))))
            ->chunkById(200, function ($deletions) use (&$queued): void {
                foreach ($deletions as $deletion) {
                    try {
                        EraseDeletedAccount::dispatch((int) $deletion->user_id);
                        $queued++;
                    } catch (Throwable $exception) {
                        // Already logged by the erasure itself (sync queue); one account never stops the others.
                        $this->warn('Erasure '.$deletion->getKey().' failed again.');
                    }
                }
            });
        $this->info("Queued {$queued} account erasures.");

        return self::SUCCESS;
    }
}
