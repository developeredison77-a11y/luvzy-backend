<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class UserNotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $page = $user->notifications()->latest('created_at')->paginate(20);

        return response()->json([
            'data' => $page->getCollection()->map(fn (UserNotification $notification): array => $this->payload($notification)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'unread_count' => $user->notifications()->whereNull('read_at')->count()],
        ]);
    }

    public function read(Request $request, UserNotification $notification): JsonResponse
    {
        abort_unless($notification->user_id === $request->user()->id, 404);
        $notification->forceFill(['read_at' => $notification->read_at ?? now()])->save();

        return response()->json(['data' => $this->payload($notification->refresh())]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $request->user()->notifications()->whereNull('read_at')->update(['read_at' => now(), 'updated_at' => now()]);

        return response()->json(['message' => 'All notifications marked as read.']);
    }

    public function preferences(Request $request): JsonResponse
    {
        $data = $request->validate(['notifications_enabled' => ['required', 'boolean']]);
        $profile = $request->user()->profile()->firstOrCreate([], ['account_type' => null]);
        $profile->forceFill(['notifications_enabled' => $data['notifications_enabled']])->save();

        return response()->json(['notifications_enabled' => $profile->notifications_enabled]);
    }

    private function payload(UserNotification $notification): array
    {
        return ['id' => $notification->id, 'title' => $notification->title, 'message' => $notification->message, 'read_at' => $notification->read_at?->toISOString(), 'created_at' => $notification->created_at?->toISOString()];
    }
}
