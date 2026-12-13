<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Events\StoryExpired;
use App\Models\Story;
use App\Services\Admin\StoryModerationService;
use App\Services\Stories\StoryPurger;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class PruneExpiredWebsiteStories extends Command
{
    protected $signature = 'website:prune-expired-stories';

    protected $description = 'Auto-reject unreviewed pending stories, then permanently remove expired, rejected, deleted and owner-removed website stories (reported ones are kept for admin review)';

    public function handle(StoryPurger $purger, StoryModerationService $moderation): int
    {
        $autoRejected = $this->rejectUnreviewedPending($moderation);
        $expired = $this->purgeMatching($purger, 'expired', fn ($query) => $query->where(fn ($expired) => $expired
            ->where(fn ($dated) => $dated->whereNotNull('expires_at')->where('expires_at', '<=', now()))
            ->orWhere(fn ($legacy) => $legacy->whereNull('expires_at')->whereNotNull('published_at')))
            ->whereNull('hidden_at')->whereDoesntHave('reports'));
        // Legacy rows: an administrator already deleted these (reported or not), so nothing is left to review.
        $trashed = $this->purgeMatching($purger, 'deleted', fn ($query) => $query->onlyTrashed(), true);
        // Legacy rows: the owner deleted these earlier and nobody reported them.
        $ownerRemoved = $this->purgeMatching($purger, 'owner-removed', fn ($query) => $query->where('status', 'removed')
            ->whereHas('statusHistories', fn ($history) => $history->where('to_status', 'removed')->whereNull('admin_user_id'))
            ->whereNull('hidden_at')->whereDoesntHave('reports'));
        $rejectedDays = (int) config('stories.rejected_retention_days', 30);
        $rejected = $rejectedDays > 0
            // Rejected stories were never public, so no member could report them; one an admin hid is still purged.
            ? $this->purgeMatching($purger, 'rejected', fn ($query) => $this->rejectedBefore($query, now('UTC')->subDays($rejectedDays)), true)
            : 0;
        $removedMedia = $this->pruneRemovedMedia();
        $orphaned = $this->pruneUnreferencedFiles();
        $this->pruneStaleMediaTempFiles();

        $this->info("Auto-rejected {$autoRejected} unreviewed pending stories. Permanently removed {$expired} expired, {$rejected} long-rejected, {$trashed} deleted and {$ownerRemoved} owner-removed stories, media of {$removedMedia} moderator-removed stories, plus {$orphaned} stale uploads; reported stories were kept.");

        return self::SUCCESS;
    }

    /** Pending stories nobody reviewed within stories.pending_max_age_days are rejected by the system (0 = never). */
    private function rejectUnreviewedPending(StoryModerationService $moderation): int
    {
        $days = (int) config('stories.pending_max_age_days', 7);
        if ($days <= 0) {
            return 0;
        }
        $rejected = 0;
        Story::query()->where('status', 'pending')->where('created_at', '<=', now('UTC')->subDays($days))
            ->chunkById(100, function ($stories) use ($moderation, $days, &$rejected): void {
                foreach ($stories as $story) {
                    try {
                        if ($moderation->rejectUnreviewed($story, "Not reviewed within {$days} days")) {
                            $rejected++;
                        }
                    } catch (Throwable $exception) {
                        $this->warn("Could not auto-reject pending story {$story->id}: {$exception->getMessage()}; it will be retried.");
                    }
                }
            });

        return $rejected;
    }

    /**
     * Rejected stories whose rejection is older than $cutoff. The rejection time is the latest "rejected" history
     * row; a story without one (legacy) falls back to its last update.
     *
     * @param  Builder<Story>  $query
     */
    private function rejectedBefore(Builder $query, \DateTimeInterface $cutoff): void
    {
        $query->where('status', 'rejected')->where(fn ($old) => $old
            ->whereIn('id', DB::table('story_status_histories')->where('to_status', 'rejected')
                ->groupBy('story_id')->havingRaw('MAX(created_at) <= ?', [$cutoff])->select('story_id'))
            ->orWhere(fn ($legacy) => $legacy->where('updated_at', '<=', $cutoff)
                ->whereNotIn('id', DB::table('story_status_histories')->where('to_status', 'rejected')->select('story_id'))));
    }

    /** @param  callable(Builder<Story>): mixed  $scope */
    private function purgeMatching(StoryPurger $purger, string $label, callable $scope, bool $evenIfProtected = false): int
    {
        $purged = 0;
        $query = Story::withTrashed();
        $scope($query);
        $query->chunkById(100, function ($stories) use ($purger, $label, $evenIfProtected, &$purged): void {
            foreach ($stories as $story) {
                try {
                    if ($label === 'expired' && ! $story->trashed() && in_array($story->status, ['approved', 'active'], true)) {
                        event(new StoryExpired($story));
                    }
                    if ($purger->purge($story, $evenIfProtected)) {
                        $purged++;
                    }
                } catch (Throwable $exception) {
                    $this->warn("Could not remove {$label} story {$story->id}: {$exception->getMessage()}; it will be retried.");
                }
            }
        });

        return $purged;
    }

    /** Leftover `luvzy-media-*` temp files from metadata stripping (e.g. after a crash) are removed after an hour. */
    private function pruneStaleMediaTempFiles(): int
    {
        $cutoff = now()->subHour()->timestamp;
        $removed = 0;
        foreach (glob(rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'luvzy-media-*') ?: [] as $file) {
            if (is_file($file) && (int) @filemtime($file) < $cutoff && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    private function pruneRemovedMedia(): int
    {
        $deleted = 0;
        Story::withTrashed()->where('status', 'removed')->whereNotNull('media_path')->whereNull('hidden_at')->whereDoesntHave('reports')->chunkById(100, function ($stories) use (&$deleted): void {
            $disk = Storage::disk('local');
            foreach ($stories as $story) {
                if (! $disk->delete($story->media_path) && $disk->exists($story->media_path)) {
                    $this->warn("Could not remove private media for removed story {$story->id}; it will be retried.");

                    continue;
                }
                $story->forceFill(['media_path' => null])->save();
                $deleted++;
            }
        });

        return $deleted;
    }

    private function pruneUnreferencedFiles(): int
    {
        $disk = Storage::disk('local');
        // Raw table read on purpose: it also returns soft-deleted rows, whose media must not be swept.
        $referencedPaths = DB::table('stories')->whereNotNull('media_path')->pluck('media_path')->flip();
        $cutoff = now()->subDay()->timestamp;
        $removed = 0;

        foreach ($disk->allFiles('website/stories') as $path) {
            if ($referencedPaths->has($path)) {
                continue;
            }

            try {
                if ($disk->lastModified($path) > $cutoff) {
                    continue;
                }

                if (! $disk->delete($path) && $disk->exists($path)) {
                    $this->warn('Could not remove a stale unreferenced story upload; it will be retried.');

                    continue;
                }
                $removed++;
            } catch (Throwable) {
                $this->warn('Could not inspect a stale unreferenced story upload; it will be retried.');
            }
        }

        return $removed;
    }
}
