<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Events\StoryApproved;
use App\Events\StoryRejected;
use App\Models\AdminUser;
use App\Models\Story;
use App\Models\StorySetting;
use App\Models\StoryStatusHistory;
use App\Services\Stories\StoryPageUpdates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class StoryModerationService
{
    public function remove(Request $request, AdminUser $actor, Story $story, string $reason): Story
    {
        return $this->transition($request, $actor, $story, 'removed', $reason);
    }

    /** Hide a story from every member except its owner, or show it again. Repeating the current state is a no-op. */
    public function setVisibility(Request $request, AdminUser $actor, Story $story, bool $hidden, ?string $reason): Story
    {
        return DB::transaction(function () use ($request, $actor, $story, $hidden, $reason): Story {
            $locked = Story::query()->lockForUpdate()->findOrFail($story->getKey());
            if ($locked->status === 'removed') {
                throw ValidationException::withMessages(['hidden' => 'A removed story cannot be hidden or shown.']);
            }
            if ($locked->isHidden() === $hidden) {
                return $locked;
            }
            // Sent once the transaction commits (MemberPageUpdated dispatches after commit).
            app(StoryPageUpdates::class)->storyChanged($locked);

            $locked->forceFill([
                'hidden_at' => $hidden ? now('UTC') : null,
                'hidden_by' => $hidden ? $actor->getKey() : null,
                'hidden_reason' => $hidden && $reason !== null && $reason !== '' ? $reason : null,
            ])->save();
            // The history shows both directions with the administrator as actor (e.g. approved -> hidden -> approved).
            // An admin "show" row also tells AutoHideReportedStory that a person has reviewed the story.
            StoryStatusHistory::query()->create([
                'story_id' => $locked->getKey(),
                'admin_user_id' => $actor->getKey(),
                'from_status' => $hidden ? $locked->status : StoryStatusHistory::HIDDEN,
                'to_status' => $hidden ? StoryStatusHistory::HIDDEN : $locked->status,
                'reason' => $reason !== null && $reason !== '' ? $reason : ($hidden ? 'Hidden by an administrator.' : 'Shown again by an administrator.'),
            ]);
            app(AdminAuditService::class)->record(
                $request,
                $hidden ? 'stories.hidden' : 'stories.shown',
                'succeeded',
                $actor,
                Story::class,
                $locked->getKey(),
                $reason !== null && $reason !== '' ? $reason : null,
                ['hidden' => ! $hidden],
                ['hidden' => $hidden],
            );

            return $locked;
        });
    }

    /** Soft delete: the row, its moderation history and its media file are kept; members can no longer reach it. */
    public function softDelete(Request $request, AdminUser $actor, Story $story, string $reason): Story
    {
        return DB::transaction(function () use ($request, $actor, $story, $reason): Story {
            $locked = Story::query()->lockForUpdate()->findOrFail($story->getKey());
            $locked->forceFill(['deleted_by' => $actor->getKey()])->save();
            $locked->delete();
            app(StoryPageUpdates::class)->storyChanged($locked);
            app(AdminAuditService::class)->record(
                $request,
                'stories.deleted',
                'succeeded',
                $actor,
                Story::class,
                $locked->getKey(),
                $reason,
                ['deleted' => false, 'status' => $locked->status],
                ['deleted' => true, 'status' => $locked->status],
            );

            return $locked;
        });
    }

    public function transition(Request $request, AdminUser $actor, Story $story, string $status, string $reason): Story
    {
        $updated = DB::transaction(function () use ($request, $actor, $story, $status, $reason): Story {
            $locked = Story::query()->lockForUpdate()->findOrFail($story->getKey());
            $before = $locked->status;
            $allowed = match ($status) {
                'approved', 'rejected' => $before === 'pending',
                'removed' => in_array($before, ['pending', 'approved', 'active'], true),
                default => false,
            };
            if (! $allowed) {
                throw ValidationException::withMessages(['status' => 'This story cannot move to the selected moderation status.']);
            }

            $now = now('UTC');
            $changes = ['status' => $status];
            if ($status === 'approved') {
                $changes += [
                    'approved_by' => $actor->getKey(),
                    'approved_at' => $now,
                    'published_at' => $now,
                    'expires_at' => $now->copy()->addDays(StorySetting::current()->expiration_days),
                    'rejection_reason' => null,
                ];
            } elseif ($status === 'rejected') {
                $changes += ['rejection_reason' => $reason];
            }
            $locked->forceFill($changes)->save();
            StoryStatusHistory::query()->create([
                'story_id' => $locked->getKey(),
                'admin_user_id' => $actor->getKey(),
                'from_status' => $before,
                'to_status' => $status,
                'reason' => $reason,
            ]);
            app(AdminAuditService::class)->record(
                $request,
                'stories.'.$status,
                'succeeded',
                $actor,
                Story::class,
                $locked->getKey(),
                $reason,
                ['status' => $before],
                ['status' => $status],
            );

            app(StoryPageUpdates::class)->storyChanged($locked);
            if ($status === 'approved') {
                event(new StoryApproved($locked));
            } elseif ($status === 'rejected') {
                event(new StoryRejected($locked));
            }

            return $locked;
        });
        if ($status === 'removed' && $updated->media_path !== null) {
            $disk = Storage::disk('local');
            if ($disk->delete($updated->media_path) || ! $disk->exists($updated->media_path)) {
                $updated->forceFill(['media_path' => null])->save();
            }
        }

        return $updated->fresh() ?? $updated;
    }
}
