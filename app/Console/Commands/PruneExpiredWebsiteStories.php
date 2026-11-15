<?php

declare(strict_types=1);

namespace App\Console\Commands;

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
        $deleted = 0;
        Story::query()
            ->whereNotNull('media_path')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '<=', now()))
            ->chunkById(100, function ($stories) use (&$deleted): void {
                foreach ($stories as $story) {
                    $disk = Storage::disk('local');
                    if (! $disk->delete($story->media_path) && $disk->exists($story->media_path)) {
                        $this->warn("Could not remove media for expired story {$story->id}; it will be retried.");

                        continue;
                    }
                    $story->forceFill(['media_path' => null])->save();
                    $deleted++;
                }
            });
        $orphaned = $this->pruneUnreferencedFiles();

        $this->info("Removed media for {$deleted} expired stories and {$orphaned} stale uploads; moderation records were retained.");

        return self::SUCCESS;
    }

    private function pruneUnreferencedFiles(): int
    {
        $disk = Storage::disk('local');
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
