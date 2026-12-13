<?php

declare(strict_types=1);

namespace App\Services\Stories;

use App\Models\Story;
use App\Models\StoryReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Removes a story for good: its row, report and status history rows, its story notifications and its media file.
 * Views, reactions and comments (with replies) go with the row through their cascading foreign keys.
 *
 * A reported or hidden story is protected: it is kept for administrator review until an administrator deletes it.
 */
final class StoryPurger
{
    public function isReported(Story $story): bool
    {
        return StoryReport::query()->where('story_id', $story->getKey())->exists();
    }

    /**
     * Deletes the story unless it is protected (reported or hidden) and $evenIfProtected is false. The row is locked and
     * the check repeated inside the transaction, so a report committed meanwhile is never lost. Returns whether it deleted.
     */
    public function purge(Story $story, bool $evenIfProtected = false): bool
    {
        $id = $story->getKey();

        $paths = DB::transaction(function () use ($id, $evenIfProtected): ?array {
            $locked = Story::withTrashed()->lockForUpdate()->find($id);
            if ($locked === null) {
                return [];
            }
            if (! $evenIfProtected && ($locked->hidden_at !== null || $this->isReported($locked))) {
                return null;
            }
            $reportIds = DB::table('story_reports')->where('story_id', $id)->pluck('id');
            if ($reportIds->isNotEmpty()) {
                DB::table('story_report_status_histories')->whereIn('story_report_id', $reportIds)->delete();
                DB::table('story_reports')->where('story_id', $id)->delete();
            }
            DB::table('story_status_histories')->where('story_id', $id)->delete();
            DB::table('user_notifications')->where('type', 'like', 'story.%')->where('data->story_id', $id)->delete();
            $locked->forceDelete();

            return array_values(array_filter([$locked->media_path, $locked->thumbnail_path]));
        });
        if ($paths === null) {
            return false;
        }

        // After the outermost commit (immediately when none is open). A failed delete is fine: the prune command
        // sweeps unreferenced files later.
        DB::afterCommit(function () use ($paths): void {
            foreach ($paths as $path) {
                $this->deleteFile($path);
            }
        });

        return true;
    }

    public function deleteFile(string $path): bool
    {
        try {
            $disk = Storage::disk('local');

            return $disk->delete($path) || ! $disk->exists($path);
        } catch (Throwable) {
            return false;
        }
    }
}
