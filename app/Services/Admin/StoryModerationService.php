<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminUser;
use App\Models\Story;
use App\Models\StoryStatusHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class StoryModerationService
{
    public function remove(Request $request, AdminUser $actor, Story $story, string $reason): Story
    {
        return DB::transaction(function () use ($request, $actor, $story, $reason): Story {
            $locked = Story::query()->lockForUpdate()->findOrFail($story->getKey());
            $before = $locked->status;
            if ($before !== 'active') {
                throw ValidationException::withMessages(['status' => 'Only active stories can be removed.']);
            }

            $locked->forceFill(['status' => 'removed'])->save();
            StoryStatusHistory::query()->create([
                'story_id' => $locked->getKey(),
                'admin_user_id' => $actor->getKey(),
                'from_status' => $before,
                'to_status' => 'removed',
                'reason' => $reason,
            ]);
            app(AdminAuditService::class)->record(
                $request,
                'stories.removed',
                'succeeded',
                $actor,
                Story::class,
                $locked->getKey(),
                $reason,
                ['status' => $before],
                ['status' => 'removed'],
            );

            return $locked;
        });
    }
}
