<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\RefusesDeletedMembers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateAutomaticNotificationRequest;
use App\Models\AdminUser;
use App\Models\NotificationAutomaticSetting;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\User;
use App\Models\UserNotificationOverride;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\NotificationAdminPresenter;
use App\Services\Notifications\AutomaticNotificationKeys;
use App\Services\Notifications\AutomaticNotificationPolicy;
use App\Services\Notifications\NotificationDeliveryStats;
use App\Services\Notifications\NotificationTemplateCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin control of the six automatic notifications. The switches are real: AutomaticNotificationPolicy reads them for
 * every trigger. The master switch is its own column, so turning it off and on again restores the per-type and
 * per-audience state exactly as it was (nothing here ever rewrites a per-type flag when the master changes).
 */
final class AutomaticNotificationController extends Controller
{
    use RefusesDeletedMembers;

    /** Types only a girl can receive: calls go from a boy to a girl. */
    private const GIRLS_ONLY = [AutomaticNotificationKeys::INCOMING_CALL, AutomaticNotificationKeys::MISSED_CALL, AutomaticNotificationKeys::HOST_OFFLINE_ALERT, AutomaticNotificationKeys::HOST_AUTO_OFFLINE];

    /** Types only a boy can receive. */
    private const BOYS_ONLY = [AutomaticNotificationKeys::HOST_ONLINE_BROADCAST];

    private const ESSENTIAL_MESSAGE = 'Essential call alert. Always sent to girls when a call rings, whatever the master, audience, type and member switches say. It is not a marketing notification.';

    public function index(Request $request, NotificationDeliveryStats $stats): Response
    {
        $setting = NotificationAutomaticSetting::current();
        $templates = NotificationTemplate::query()->automatic()->get()->keyBy('key');
        $week = $stats->forAutomatic(AutomaticNotificationKeys::all(), now()->subDays(7));

        $types = [];
        $enabled = 0;
        $totals = NotificationDeliveryStats::empty();
        foreach (AutomaticNotificationKeys::all() as $key) {
            $template = $templates->get($key);
            // A type that was never seeded behaves as enabled for everyone (see AutomaticNotificationPolicy), so it is shown that way, flagged `seeded: false`.
            $typeEnabled = $template === null || $template->enabled;
            $enabled += $typeEnabled ? 1 : 0;
            foreach ($week[$key] as $name => $count) {
                $totals[$name] += $count;
            }
            $types[] = [
                'key' => $key,
                'label' => NotificationTemplateCatalog::find($key)['title'] ?? $key,
                'seeded' => $template !== null,
                'templateId' => $template?->id,
                'enabled' => $typeEnabled,
                'boysEnabled' => $template === null || $template->boys_enabled,
                'girlsEnabled' => $template === null || $template->girls_enabled,
                'boysApplicable' => ! in_array($key, self::GIRLS_ONLY, true),
                'girlsApplicable' => ! in_array($key, self::BOYS_ONLY, true),
                // On now = the master switch and the type switch are both on.
                'essential' => AutomaticNotificationKeys::isEssential($key),
                'effective' => AutomaticNotificationKeys::isEssential($key) || ($setting->master_enabled && $typeEnabled),
                'warning' => AutomaticNotificationKeys::isEssential($key) ? self::ESSENTIAL_MESSAGE : null,
                'content' => $template === null ? null : NotificationAdminPresenter::template($template, $week[$key]),
                'stats7d' => $week[$key],
            ];
        }

        $activity = NotificationDelivery::query()->where('source', NotificationDelivery::SOURCE_AUTOMATIC)
            ->with('user:id,name', 'user.profile:id,user_id,account_type')->latest('id')->limit(50)->get();
        $admin = $request->user('admin');
        $userId = $request->integer('user') ?: null;
        $selected = $userId === null ? null : User::query()->with('profile:id,user_id,account_type')->find($userId);

        return Inertia::render('Admin/Notifications/Automatic/Index', [
            'master' => [
                'enabled' => $setting->master_enabled,
                'status' => $setting->master_enabled ? 'on' : 'off',
                'updatedAt' => $setting->updated_at?->toISOString(),
                'updatedBy' => $setting->updated_by_admin_id === null ? null : AdminUser::query()->whereKey($setting->updated_by_admin_id)->value('name'),
            ],
            'audiences' => ['boys' => $setting->boys_enabled, 'girls' => $setting->girls_enabled],
            'summary' => [
                'total' => count(AutomaticNotificationKeys::all()),
                'enabled' => $enabled,
                'disabled' => count(AutomaticNotificationKeys::all()) - $enabled,
                'last7Days' => $totals,
            ],
            'types' => $types,
            'recentActivity' => $activity->map(static fn (NotificationDelivery $row): array => [
                'id' => $row->id,
                'at' => $row->created_at?->toISOString(),
                'type' => $row->template_key,
                'typeLabel' => NotificationTemplateCatalog::find((string) $row->template_key)['title'] ?? $row->template_key,
                'userId' => $row->user_id,
                'userName' => $row->user?->name,
                'accountType' => $row->user?->profile?->account_type,
                'inApp' => $row->in_app_status,
                'push' => $row->push_status,
                'skipReason' => $row->skip_reason,
            ])->values(),
            'selectedUser' => $selected === null ? null : $this->userPayload($selected),
            'canEditContent' => $admin instanceof AdminUser && $admin->hasPermission('notifications.templates.manage'),
            'options' => ['reasonMinLength' => 10, 'reasonMaxLength' => 1000, 'keys' => AutomaticNotificationKeys::all()],
        ]);
    }

    /** Master switch and the global boys and girls switches. Only the fields sent change; the per-type flags are never touched. */
    public function updateSettings(UpdateAutomaticNotificationRequest $request, AdminAuditService $audit): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof AdminUser, 403);
        $fields = $request->safe()->only(['master_enabled', 'boys_enabled', 'girls_enabled']);
        $reason = (string) $request->validated('reason');

        DB::transaction(function () use ($request, $audit, $admin, $fields, $reason): void {
            NotificationAutomaticSetting::current();
            $setting = NotificationAutomaticSetting::query()->lockForUpdate()->firstOrFail();
            $before = $setting->only(array_keys($fields));
            $setting->fill($fields + ['updated_by_admin_id' => $admin->id])->save();
            $audit->record($request, 'notifications.automatic_settings_updated', 'succeeded', $admin, NotificationAutomaticSetting::class, $setting->id, $reason, $before, $setting->only(array_keys($fields)));
        });
        AutomaticNotificationPolicy::flush();

        return back()->with('success', 'Automatic notification settings saved.');
    }

    /** One type: its own on/off and the boys and girls flags. */
    public function updateType(UpdateAutomaticNotificationRequest $request, string $key, AdminAuditService $audit): RedirectResponse
    {
        abort_unless(AutomaticNotificationKeys::isAutomatic($key), 404);
        abort_if(AutomaticNotificationKeys::isEssential($key), 422, self::ESSENTIAL_MESSAGE);
        $admin = $request->user('admin');
        abort_unless($admin instanceof AdminUser, 403);
        $input = $request->safe()->only(['enabled', 'boys_enabled', 'girls_enabled']);
        $reason = (string) $request->validated('reason');

        DB::transaction(function () use ($request, $audit, $admin, $key, $input, $reason): void {
            $template = NotificationTemplate::query()->automatic()->where('key', $key)->lockForUpdate()->first();
            if ($template === null) {
                // Never seeded: create this one row from the catalog (what the seeder would have written), then apply the change.
                abort_if(NotificationTemplate::withTrashed()->where('key', $key)->exists(), 404, 'This automatic notification was deleted.');
                $template = $this->seedFromCatalog($key);
            }
            $before = $template->only(array_keys($input));
            $template->fill($input + ['updated_by_admin_id' => $admin->id])->save();
            $audit->record($request, 'notifications.automatic_type_updated', 'succeeded', $admin, NotificationTemplate::class, $template->id, $reason, $before + ['template_key' => $key], $template->only(array_keys($input)) + ['template_key' => $key]);
        });
        AutomaticNotificationPolicy::flush();

        return back()->with('success', 'Automatic notification updated.');
    }

    private function seedFromCatalog(string $key): NotificationTemplate
    {
        $entry = NotificationTemplateCatalog::find($key);
        abort_if($entry === null, 404);

        return NotificationTemplate::query()->create([
            'key' => $entry['key'], 'channel' => 'in_app', 'title' => $entry['title'], 'message' => $entry['message'],
            'category' => $entry['category'], 'kind' => $entry['kind'], 'purpose' => $entry['purpose'],
            'enabled' => true, 'boys_enabled' => true, 'girls_enabled' => true,
            'deep_link' => $entry['deep_link'], 'placeholders' => $entry['placeholders'], 'sort_order' => $entry['sort_order'],
        ]);
    }

    /** Finds members by name or id (email too, for admins who may see contact data). */
    public function searchUsers(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => ['required', 'string', 'min:1', 'max:120']]);
        $canSeeEmail = $request->user('admin')?->hasPermission('users.contact.view') === true;
        $search = trim($data['search']);
        $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
        $users = User::query()->with('profile:id,user_id,account_type,notifications_enabled')
            ->where(function ($query) use ($pattern, $search, $canSeeEmail): void {
                $query->where('name', 'like', $pattern);
                if ($canSeeEmail) {
                    $query->orWhere('email', 'like', $pattern);
                }
                if (ctype_digit($search)) {
                    $query->orWhere('id', (int) $search);
                }
            })->orderBy('name')->limit(15)->get(['id', 'name', 'email', 'status']);

        return response()->json(['data' => $users->map(fn (User $user): array => [
            'id' => $user->id, 'name' => $user->name, 'email' => $canSeeEmail ? $user->email : null,
            'status' => $user->status, 'profile_type' => $user->profile?->account_type,
            'notifications_enabled' => $user->profile?->notifications_enabled,
        ])]);
    }

    /** What one member gets: the effective setting of each type with the reason, and any override. */
    public function showUser(User $user): JsonResponse
    {
        return response()->json(['data' => $this->userPayload($user)]);
    }

    /** Sets (true/false) or removes (null) one member's override for one type. */
    public function setOverride(UpdateAutomaticNotificationRequest $request, User $user, AdminAuditService $audit): JsonResponse|RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof AdminUser, 403);
        $this->refuseDeleted($user);
        $key = (string) $request->validated('template_key');
        abort_if(AutomaticNotificationKeys::isEssential($key), 422, self::ESSENTIAL_MESSAGE);
        $enabled = $request->validated('enabled');
        $reason = (string) $request->validated('reason');

        DB::transaction(function () use ($request, $audit, $admin, $user, $key, $enabled, $reason): void {
            $existing = UserNotificationOverride::query()->where('user_id', $user->id)->where('template_key', $key)->lockForUpdate()->first();
            $before = ['template_key' => $key, 'override' => $existing === null ? null : (bool) $existing->enabled];
            if ($enabled === null) {
                $existing?->delete();
            } else {
                UserNotificationOverride::query()->updateOrCreate(
                    ['user_id' => $user->id, 'template_key' => $key],
                    ['enabled' => (bool) $enabled, 'admin_user_id' => $admin->id, 'reason' => $reason],
                );
            }
            $audit->record($request, 'notifications.automatic_override_set', 'succeeded', $admin, User::class, $user->id, $reason, $before, ['template_key' => $key, 'override' => $enabled === null ? null : (bool) $enabled]);
        });
        AutomaticNotificationPolicy::flush();

        return $this->respond($request, $user, 'Override saved.');
    }

    /** Removes all of one member's overrides: every type is inherited again. */
    public function resetOverrides(UpdateAutomaticNotificationRequest $request, User $user, AdminAuditService $audit): JsonResponse|RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof AdminUser, 403);
        $this->refuseDeleted($user);
        $reason = (string) $request->validated('reason');

        DB::transaction(function () use ($request, $audit, $admin, $user, $reason): void {
            $before = UserNotificationOverride::query()->where('user_id', $user->id)->pluck('enabled', 'template_key')
                ->map(fn ($value): bool => (bool) $value)->all();
            UserNotificationOverride::query()->where('user_id', $user->id)->delete();
            $audit->record($request, 'notifications.automatic_overrides_reset', 'succeeded', $admin, User::class, $user->id, $reason, ['overrides' => $before], ['overrides' => []]);
        });
        AutomaticNotificationPolicy::flush();

        return $this->respond($request, $user, 'Member reset to the default settings.');
    }

    private function respond(Request $request, User $user, string $message): JsonResponse|RedirectResponse
    {
        return $request->expectsJson()
            ? response()->json(['data' => $this->userPayload($user->refresh())])
            : back()->with('success', $message);
    }

    /** @return array<string, mixed> */
    private function userPayload(User $user): array
    {
        $user->loadMissing('profile:id,user_id,account_type,notifications_enabled');
        $effective = app(AutomaticNotificationPolicy::class)->effectiveFor($user);
        $types = [];
        foreach ($effective as $key => $state) {
            $types[] = [
                'key' => $key,
                'label' => NotificationTemplateCatalog::find($key)['title'] ?? $key,
                'essential' => AutomaticNotificationKeys::isEssential($key),
                'allowed' => $state['allowed'],
                'reason' => $state['reason'],
                'override' => $state['override'],
            ];
        }

        return [
            'id' => $user->id,
            'name' => $user->name,
            'status' => $user->status,
            'profileType' => $user->profile?->account_type,
            'notificationsEnabled' => $user->profile === null ? true : (bool) $user->profile->notifications_enabled,
            'overrideCount' => count(array_filter($types, fn (array $type): bool => $type['override'] !== null)),
            'types' => $types,
        ];
    }
}
