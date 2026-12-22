<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateStorySettingsRequest;
use App\Models\StorySetting;
use App\Services\Admin\AdminAuditService;
use App\Services\Stories\StoryPageUpdates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class StorySettingsController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('Admin/Stories/Settings', ['settings' => StorySetting::current()->only([
            'enabled', 'media_review_required', 'expiration_days', 'max_image_size_kb', 'max_video_size_kb',
            'max_video_duration_seconds', 'daily_submission_limit', 'comments_enabled', 'reactions_enabled',
        ])]);
    }

    public function update(UpdateStorySettingsRequest $request, AdminAuditService $audit): RedirectResponse
    {
        $before = StorySetting::current()->only([
            'enabled', 'media_review_required', 'expiration_days', 'max_image_size_kb', 'max_video_size_kb',
            'max_video_duration_seconds', 'daily_submission_limit', 'comments_enabled', 'reactions_enabled',
        ]);
        $after = $request->validated();
        DB::transaction(function () use ($request, $after, $before, $audit): void {
            StorySetting::query()->lockForUpdate()->firstOrFail()->fill($after)->save();
            $audit->record($request, 'stories.settings_updated', 'succeeded', $request->user('admin'), StorySetting::class, 1, 'Story moderation and upload settings updated.', $before, $after);
        });
        // After the commit, so a member's page re-reading settings sees the saved values (and nothing is sent for a rolled-back save).
        // Members' open pages show or hide story comments/reactions (and the strip itself) right away.
        app(StoryPageUpdates::class)->settingsChanged();

        return back()->with('success', 'Story settings saved. Existing published stories keep their expiration time.');
    }
}
