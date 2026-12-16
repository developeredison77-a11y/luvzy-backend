<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\NotificationDelivery;
use App\Models\UserNotification;
use App\Services\Notifications\MemberNotificationService;
use App\Services\Notifications\NotificationCategories;
use App\Services\Notifications\NotificationPeople;
use App\Services\Notifications\NotificationPushPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class UserNotificationController extends Controller
{
    /**
     * The member's inbox, newest first. `category` limits it to one Notifications page tab; `meta.counts` gives every
     * tab's total, and each item carries its `category` and, when the viewer may see them, the `person` it is about.
     * A notification past its `expires_at` is hidden everywhere (list, counts, unread).
     */
    public function index(Request $request, NotificationPeople $people): JsonResponse
    {
        $filters = $request->validate([
            'category' => ['sometimes', 'string', Rule::in(NotificationCategories::tabs())],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $user = $request->user();
        $category = $filters['category'] ?? NotificationCategories::ALL;
        $page = NotificationCategories::scope($user->notifications()->unexpired(), $category)->latest('created_at')->latest('id')->paginate(20);

        $personIds = $page->getCollection()->map(fn (UserNotification $notification): ?int => NotificationPeople::personId($notification->data))->filter()->values()->all();
        $cards = $people->cards($user, $personIds);

        // One aggregate for the "all" total, every tab total and the unread count (instead of one COUNT per figure).
        $selects = ['COUNT(*) as total_all', 'SUM(CASE WHEN read_at IS NULL THEN 1 ELSE 0 END) as total_unread'];
        $bindings = [];
        foreach (array_slice(NotificationCategories::tabs(), 1) as $tab) {
            if ($tab === NotificationCategories::SYSTEM) {
                $known = array_merge(...array_values(NotificationCategories::TYPES));
                $selects[] = 'SUM(CASE WHEN type IS NULL OR type NOT IN ('.implode(',', array_fill(0, count($known), '?')).') THEN 1 ELSE 0 END) as total_'.$tab;
                array_push($bindings, ...$known);
            } else {
                $types = NotificationCategories::TYPES[$tab];
                $selects[] = 'SUM(CASE WHEN type IN ('.implode(',', array_fill(0, count($types), '?')).') THEN 1 ELSE 0 END) as total_'.$tab;
                array_push($bindings, ...$types);
            }
        }
        $totals = $user->notifications()->unexpired()->toBase()->selectRaw(implode(', ', $selects), $bindings)->first();
        $counts = [NotificationCategories::ALL => (int) $totals->total_all];
        foreach (array_slice(NotificationCategories::tabs(), 1) as $tab) {
            $counts[$tab] = (int) $totals->{'total_'.$tab};
        }

        return response()->json([
            'data' => $page->getCollection()->map(fn (UserNotification $notification): array => $this->payload($notification, $cards))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'unread_count' => (int) $totals->total_unread,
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

    /**
     * The client reports that the member opened the notification (from the push or the inbox) or tapped it. Owner only.
     * Each timestamp on the delivery is set once; a repeat changes nothing. A notification without a delivery row
     * (written before delivery tracking) is accepted and recorded as nothing.
     */
    public function engagement(Request $request, UserNotification $notification): JsonResponse
    {
        abort_unless($notification->user_id === $request->user()->id, 404);
        $data = $request->validate([
            'event' => ['required', 'string', Rule::in(['opened', 'clicked'])],
            'source' => ['sometimes', 'nullable', 'string', Rule::in(['push', 'inbox'])],
        ]);
        $column = $data['event'] === 'opened' ? 'opened_at' : 'clicked_at';

        $recorded = NotificationDelivery::query()
            ->where('user_notification_id', $notification->id)
            ->where('user_id', $notification->user_id)
            ->whereNull($column)
            ->update([$column => now(), 'updated_at' => now()]) > 0;

        return response()->json(['data' => ['event' => $data['event'], 'recorded' => $recorded]]);
    }

    /** The member's notification switches: all in-app notifications, and promotional offers. */
    public function showPreferences(Request $request): JsonResponse
    {
        return response()->json($this->preferencesPayload($request));
    }

    /**
     * Any of the switches, or several. The offers switch (`promotional_notifications_enabled`) never changes
     * `notifications_enabled`: transactional notifications follow only the latter. `offline_alerts_enabled` (the "you are
     * offline" push) exists for hosts only: boys get it in neither answer nor request (422).
     */
    public function preferences(Request $request): JsonResponse
    {
        $isGirl = $request->user()->profile()->value('account_type') === 'girl';
        $data = $request->validate([
            'notifications_enabled' => ['required_without_all:promotional_notifications_enabled,offline_alerts_enabled', 'boolean'],
            'promotional_notifications_enabled' => ['required_without_all:notifications_enabled,offline_alerts_enabled', 'boolean'],
            'offline_alerts_enabled' => [$isGirl ? 'required_without_all:notifications_enabled,promotional_notifications_enabled' : 'prohibited', 'boolean'],
        ]);
        // Created only now that the input is valid.
        $profile = $request->user()->profile()->firstOrCreate([], ['account_type' => null]);
        $profile->forceFill(array_intersect_key($data, array_flip(['notifications_enabled', 'promotional_notifications_enabled', 'offline_alerts_enabled'])))->save();

        return response()->json($this->preferencesPayload($request));
    }

    /** @return array{notifications_enabled: bool, promotional_notifications_enabled: bool, offline_alerts_enabled?: bool} */
    private function preferencesPayload(Request $request): array
    {
        $profile = $request->user()->profile()->first();
        $payload = [
            'notifications_enabled' => $profile === null ? true : (bool) $profile->notifications_enabled,
            'promotional_notifications_enabled' => $profile === null ? true : (bool) $profile->promotional_notifications_enabled,
        ];
        if ($profile?->account_type === 'girl') {
            $payload['offline_alerts_enabled'] = (bool) $profile->offline_alerts_enabled;
        }

        return $payload;
    }

    /** @param array<int, array<string, mixed>> $cards */
    private function payload(UserNotification $notification, array $cards = []): array
    {
        $personId = NotificationPeople::personId($notification->data);
        $text = MemberNotificationService::render($notification);
        $data = is_array($notification->data) ? $notification->data : [];

        return [
            'id' => $notification->id,
            'title' => $text['title'],
            'message' => $text['message'],
            'type' => $notification->type,
            'category' => NotificationCategories::of($notification->type),
            'data' => $notification->data,
            'image' => is_string($data['image_url'] ?? null) ? $data['image_url'] : null,
            'link' => NotificationPushPayload::safeLink(is_string($data['link'] ?? null) ? $data['link'] : null),
            'template_key' => $notification->template_key,
            'expires_at' => $notification->expires_at?->toISOString(),
            'person' => $personId !== null ? ($cards[$personId] ?? null) : null,
            'read_at' => $notification->read_at?->toISOString(),
            'created_at' => $notification->created_at?->toISOString(),
        ];
    }
}
