<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Deletes `member_presence_changes` rows older than --days (default 90), in small id-ordered batches. */
final class PruneMemberPresenceHistory extends Command
{
    protected $signature = 'presence:prune-history {--days=90 : Keep presence changes from this many most recent days}';

    protected $description = 'Delete member presence history older than the retention period (90 days)';

    private const BATCH = 1000;

    public function handle(): int
    {
        $days = (int) $this->option('days');
        if ($days < 1) {
            $this->error('--days must be 1 or more.');

            return self::INVALID;
        }

        $cutoff = now()->subDays($days);
        $deleted = 0;
        do {
            $ids = DB::table('member_presence_changes')->where('created_at', '<', $cutoff)->orderBy('id')->limit(self::BATCH)->pluck('id');
            if ($ids->isNotEmpty()) {
                $deleted += DB::table('member_presence_changes')->whereIn('id', $ids)->delete();
            }
        } while ($ids->count() === self::BATCH);

        $this->info("Deleted {$deleted} presence changes older than {$days} days.");

        return self::SUCCESS;
    }
}
