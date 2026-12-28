<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AccountDeletion;
use App\Models\AccountReregistrationBlock;
use App\Models\Story;
use App\Models\StoryReport;
use App\Models\UserReport;
use App\Services\Stories\StoryPurger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Ends the retention period of deleted accounts: removes reports against the member, moderation history, kept stories,
 * risk signals, payout fingerprints and retained chat text, and expired re-registration blocks. A legal hold or an
 * escalated report keeps the whole account's records; an unresolved child safety report defers them.
 */
final class PurgeDeletionRetention extends Command
{
    protected $signature = 'accounts:purge-deletion-retention';

    protected $description = 'Remove retained records of deleted accounts whose retention period has ended';

    public function handle(StoryPurger $purger): int
    {
        $blocks = AccountReregistrationBlock::query()->where('blocked_until', '<=', now())->delete();

        $purged = 0;
        $held = 0;
        $underReview = 0;
        AccountDeletion::query()
            ->where('status', AccountDeletion::STATUS_COMPLETED)
            ->whereNull('retention_purged_at')
            ->where('retain_until', '<=', now())
            ->chunkById(100, function ($deletions) use ($purger, &$purged, &$held, &$underReview): void {
                foreach ($deletions as $deletion) {
                    if ($this->onLegalHold((int) $deletion->user_id)) {
                        $held++;

                        continue;
                    }
                    // Not a hold: it is purged on a later run, once a reviewer has decided.
                    if ($this->hasOpenSensitiveReport((int) $deletion->user_id)) {
                        $underReview++;

                        continue;
                    }
                    $this->purge($deletion, $purger);
                    $purged++;
                }
            });
        $this->info("Purged {$purged} accounts, {$held} on legal hold, {$underReview} under review, {$blocks} expired blocks.");

        return self::SUCCESS;
    }

    private function onLegalHold(int $userId): bool
    {
        return DB::table('user_reports')->where('reported_user_id', $userId)
            ->where(fn ($query) => $query->where('legal_hold', true)->orWhereIn('escalation_status', [UserReport::ESCALATION_ESCALATED, UserReport::ESCALATION_AUTHORITY_REPORTED]))->exists()
            || DB::table('story_reports')->join('stories', 'stories.id', '=', 'story_reports.story_id')
                ->where('stories.user_id', $userId)->where('story_reports.legal_hold', true)->exists();
    }

    private function hasOpenSensitiveReport(int $userId): bool
    {
        return UserReport::query()->openSensitive()->where('reported_user_id', $userId)->exists()
            || StoryReport::query()->openSensitive()->whereHas('story', fn ($story) => $story->where('user_id', $userId))->exists();
    }

    private function purge(AccountDeletion $deletion, StoryPurger $purger): void
    {
        $userId = (int) $deletion->user_id;

        // Stories first: each purge commits on its own and deletes its media after commit.
        foreach (Story::withTrashed()->where('user_id', $userId)->get() as $story) {
            $purger->purge($story, evenIfProtected: true);
        }

        DB::transaction(function () use ($deletion, $userId): void {
            // Their messages and status history go with them (cascading keys).
            DB::table('user_reports')->where('reported_user_id', $userId)->delete();
            // Chat text kept as report evidence; the messages are already marked removed.
            DB::table('chat_messages')->where('sender_id', $userId)->whereNotNull('removed_at')->where('body', '<>', '')
                ->update(['body' => '']);
            DB::table('user_status_histories')->where('user_id', $userId)->delete();
            DB::table('user_risk_signals')->where('user_id', $userId)->delete();
            $fingerprints = ['account_fingerprint' => null, 'bank_fingerprint' => null];
            DB::table('host_payout_accounts')->where('user_id', $userId)->update($fingerprints);
            DB::table('withdrawal_payout_details')
                ->whereIn('withdrawal_request_id', DB::table('withdrawal_requests')->where('user_id', $userId)->select('id'))
                ->update($fingerprints);
            $deletion->forceFill(['retention_purged_at' => now()])->save();
        });
    }
}
