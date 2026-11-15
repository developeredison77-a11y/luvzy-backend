<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\DeliverNotificationCampaign;
use App\Models\AdminUser;
use App\Models\NotificationCampaign;
use App\Models\NotificationTemplate;
use App\Models\User;
use App\Services\Admin\AdminAuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class NotificationCampaignController extends Controller
{
    public function recipients(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'min:2', 'max:120']]);
        $users = User::query()->where('status', 'active')->whereHas('profile', fn ($q) => $q->where('notifications_enabled', true))
            ->when($data['search'] ?? null, function ($query, string $search): void {
                $query->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%'));
            })
            ->with('profile:id,user_id,account_type')->orderBy('name')->limit(15)->get(['id', 'name', 'email']);

        return response()->json(['data' => $users->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'profile_type' => $user->profile?->account_type])]);
    }

    public function count(Request $request): JsonResponse
    {
        $data = $request->validate(['audience_type' => ['required', 'in:all,profile_type,individual'], 'profile_type' => ['required_if:audience_type,profile_type', 'nullable', 'in:boy,girl'], 'target_user_id' => ['required_if:audience_type,individual', 'nullable', 'integer', 'exists:users,id']]);

        return response()->json(['count' => $this->audience($data)->count()]);
    }

    public function store(Request $request, AdminAuditService $audit): RedirectResponse
    {
        $data = $request->validate([
            'template_id' => ['required', 'integer', 'exists:notification_templates,id'],
            'audience_type' => ['required', 'in:all,profile_type,individual'],
            'profile_type' => ['required_if:audience_type,profile_type', 'nullable', 'in:boy,girl'],
            'target_user_id' => ['required_if:audience_type,individual', 'nullable', 'integer', 'exists:users,id'],
            'schedule_type' => ['required', 'in:immediate,once,daily,daily_range'],
            'scheduled_at' => ['required_if:schedule_type,once', 'nullable', 'date', 'after:now'],
            'starts_on' => ['required_if:schedule_type,daily_range,daily', 'nullable', 'date', 'after_or_equal:today'],
            'ends_on' => ['required_if:schedule_type,daily_range', 'nullable', 'date', 'after_or_equal:starts_on'],
            'daily_send_time' => ['required_if:schedule_type,daily_range,daily', 'nullable', 'date_format:H:i'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);
        $template = NotificationTemplate::query()->where('channel', 'in_app')->findOrFail($data['template_id']);
        if (($data['schedule_type'] ?? null) === 'daily_range' && $data['starts_on'] === now('UTC')->toDateString()) {
            $todayRun = Carbon::parse($data['starts_on'].' '.$data['daily_send_time'], 'UTC');
            if ($todayRun->isPast()) {
                return back()->withErrors(['daily_send_time' => 'Choose a future UTC time for the first send today.']);
            }
        }
        if ($data['audience_type'] === 'individual' && ! $this->audience($data)->exists()) {
            return back()->withErrors(['target_user_id' => 'This user is inactive or has not enabled in-app notifications.']);
        }
        if ($this->audience($data)->doesntExist()) {
            return back()->withErrors(['audience_type' => 'There are no active users who have enabled in-app notifications in this audience.']);
        }

        $admin = $request->user('admin');
        abort_unless($admin instanceof AdminUser, 403);
        $now = now('UTC');
        $next = match ($data['schedule_type']) {
            'immediate' => $now,
            'once' => Carbon::parse($data['scheduled_at'], 'UTC'),
            'daily', 'daily_range' => $this->firstDailyRun($data['starts_on'], $data['daily_send_time']),
        };
        $campaignData = [
            'template_id' => $template->id, 'created_by_admin_id' => $admin->id,
            'title' => $template->title, 'message' => $template->message,
            'audience_type' => $data['audience_type'], 'profile_type' => $data['profile_type'] ?? null,
            'target_user_id' => $data['target_user_id'] ?? null, 'schedule_type' => $data['schedule_type'],
            'scheduled_at' => $data['scheduled_at'] ?? null, 'starts_on' => $data['starts_on'] ?? null,
            'ends_on' => $data['ends_on'] ?? null, 'daily_send_time' => $data['daily_send_time'] ?? null,
            'next_run_at' => $data['schedule_type'] === 'immediate' ? null : $next,
            'status' => $data['schedule_type'] === 'immediate' ? 'queued' : 'scheduled',
            'admin_reason' => $data['reason'],
        ];
        [$campaign, $run] = DB::transaction(function () use ($campaignData, $data, $now): array {
            $campaign = NotificationCampaign::query()->create($campaignData);
            $run = $data['schedule_type'] === 'immediate'
                ? $campaign->runs()->create(['scheduled_for' => $now, 'status' => 'queued'])
                : null;

            return [$campaign, $run];
        });
        if ($run) {
            DeliverNotificationCampaign::dispatch($run->id);
        }
        $audit->record($request, 'notification.campaign_created', 'succeeded', $admin, NotificationCampaign::class, $campaign->id, $data['reason'], null, [
            'template_id' => $template->id, 'audience_type' => $campaign->audience_type,
            'profile_type' => $campaign->profile_type, 'target_user_id' => $campaign->target_user_id,
            'schedule_type' => $campaign->schedule_type, 'scheduled_at' => $campaign->scheduled_at?->toISOString(),
            'starts_on' => $campaign->starts_on?->toDateString(), 'ends_on' => $campaign->ends_on?->toDateString(),
        ]);

        return back()->with('success', $data['schedule_type'] === 'immediate' ? 'Notification queued for in-app delivery.' : 'Notification campaign scheduled.');
    }

    public function cancel(Request $request, NotificationCampaign $campaign, AdminAuditService $audit): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']]);
        abort_unless(in_array($campaign->status, ['scheduled', 'queued'], true), 409);
        abort_unless(! $campaign->runs()->where('status', 'sending')->exists(), 409);
        $previousStatus = $campaign->status;
        $campaign->forceFill(['status' => 'cancelled', 'next_run_at' => null])->save();
        $admin = $request->user('admin');
        abort_unless($admin instanceof AdminUser, 403);
        $audit->record($request, 'notification.campaign_cancelled', 'succeeded', $admin, NotificationCampaign::class, $campaign->id, $data['reason'], ['status' => $previousStatus], ['status' => 'cancelled']);

        return back()->with('success', 'Notification campaign cancelled.');
    }

    private function audience(array $data)
    {
        return User::query()->where('users.status', 'active')->whereHas('profile', function ($query) use ($data): void {
            $query->where('notifications_enabled', true)->when(($data['audience_type'] ?? null) === 'profile_type', fn ($q) => $q->where('account_type', $data['profile_type']));
        })->when(($data['audience_type'] ?? null) === 'individual', fn ($query) => $query->whereKey($data['target_user_id']));
    }

    private function firstDailyRun(string $date, string $time): Carbon
    {
        $candidate = Carbon::parse($date.' '.$time, 'UTC');

        return $candidate->isPast() ? $candidate->addDay() : $candidate;
    }
}
