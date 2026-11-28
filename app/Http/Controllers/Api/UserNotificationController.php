<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserNotification;
use App\Services\Notifications\MemberNotificationService;
use App\Services\Notifications\NotificationCategories;
use App\Services\Notifications\NotificationPeople;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class UserNotificationController extends Controller
{
    /**
     * The member's inbox, newest first. `category` limits it to one Notifications page tab; `meta.counts` gives every
     * tab's total, and each item carries its `category` and, when the viewer may see them, the `person` it is about.
     */
    public function index(Request $request, NotificationPeople $people): JsonResponse
    {
        $filters = $request->validate([
            'category' => ['sometimes', 'string', Rule::in(NotificationCategories::tabs())],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $user = $request->user();
        $category = $filters['category'] ?? NotificationCategories::ALL;
        $page = NotificationCategories::scope($user->notifications(), $category)->latest('created_at')->latest('id')->paginate(20);

        $personIds = $page->getCollection()->map(fn (UserNotification $notification): ?int => NotificationPeople::personId($notification->data))->filter()->values()->all();
        $cards = $people->cards($user, $personIds);

        $counts = [NotificationCategories::ALL => $user->notifications()->count()];
        foreach (array_slice(NotificationCategories::tabs(), 1) as $tab) {
            $counts[$tab] = NotificationCategories::scope($user->notifications(), $tab)->count();
        }

        return response()->json([
            'data' => $page->getCollection()->map(fn (UserNotification $notification): array => $this->payload($notification, $cards))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'unread_count' => $user->notifications()->whereNull('read_at')->count(),
                'counts' => $counts,
            ],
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

        return response()->json(['message' => __('notifications.toast.all_read')]);
    }

    public function preferences(Request $request): JsonResponse
    {
        $data = $request->validate(['notifications_enabled' => ['required', 'boolean']]);
        $profile = $request->user()->profile()->firstOrCreate([], ['account_type' => null]);
        $profile->forceFill(['notifications_enabled' => $data['notifications_enabled']])->save();

        return response()->json(['notifications_enabled' => $profile->notifications_enabled]);
    }

    /** @param array<int, array<string, mixed>> $cards */
    private function payload(UserNotification $notification, array $cards = []): array
    {
        $personId = NotificationPeople::personId($notification->data);
        $text = MemberNotificationService::render($notification);

        return [
            'id' => $notification->id,
            'title' => $text['title'],
            'message' => $text['message'],
            'type' => $notification->type,
            'category' => NotificationCategories::of($notification->type),
            'data' => $notification->data,
            'person' => $personId !== null ? ($cards[$personId] ?? null) : null,
            'read_at' => $notification->read_at?->toISOString(),
            'created_at' => $notification->created_at?->toISOString(),
        ];
    }
}
