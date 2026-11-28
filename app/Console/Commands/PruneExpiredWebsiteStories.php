<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Events\StoryExpired;
use App\Models\Story;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class PruneExpiredWebsiteStories extends Command
{
    protected $signature = 'website:prune-expired-stories';

    protected $description = 'Remove expired website story media while preserving moderation history';

    public function handle(): int
    {
        $removedMedia = $this->pruneRemovedMedia();
        $deleted = 0;
        // Story::query() skips soft-deleted stories on purpose: an admin-deleted story keeps its media for audit and
        // recovery, even after it would have expired.
        Story::query()
            ->whereIn('status', ['approved', 'active'])
            ->whereNotNull('media_path')
            ->where(fn ($query) => $query->where(fn ($expired) => $expired->whereNotNull('expires_at')->where('expires_at', '<=', now()))
                ->orWhere(fn ($legacy) => $legacy->whereNull('expires_at')->whereNotNull('published_at')))
            ->chunkById(100, function ($stories) use (&$deleted): void {
                foreach ($stories as $story) {
                    $disk = Storage::disk('local');
                    if (! $disk->delete($story->media_path) && $disk->exists($story->media_path)) {
                        $this->warn("Could not remove media for expired story {$story->id}; it will be retried.");

                        continue;
                    }
                    $story->forceFill(['media_path' => null])->save();
                    if (! $story->trashed()) {
                        event(new StoryExpired($story));
                    }
                    $deleted++;
                }
            });
        $orphaned = $this->pruneUnreferencedFiles();
        $this->pruneStaleMediaTempFiles();

        $this->info("Removed media for {$deleted} expired and {$removedMedia} removed stories, plus {$orphaned} stale uploads; moderation records were retained.");

        return self::SUCCESS;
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
        Story::withTrashed()->where('status', 'removed')->whereNotNull('media_path')->chunkById(100, function ($stories) use (&$deleted): void {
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
        // Raw table read on purpose: it also returns soft-deleted rows, whose media is retained for recovery.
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
