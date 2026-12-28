<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreNotificationCampaignRequest;
use App\Jobs\DeliverNotificationCampaign;
use App\Models\AdminUser;
use App\Models\NotificationCampaign;
use App\Models\NotificationTemplate;
use App\Models\User;
use App\Rules\NotificationDeepLink;
use App\Rules\NotificationImagePath;
use App\Services\Admin\AdminAuditService;
use App\Services\Admin\NotificationAdminPresenter;
use App\Services\Notifications\CampaignAudience;
use App\Services\Notifications\NotificationDeliveryStats;
use App\Services\Notifications\NotificationTemplateRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class NotificationCampaignController extends Controller
{
    /** Content columns a campaign copies from its template unless the admin overrides them. */
    private const CONTENT = ['title', 'message', 'title_boys', 'message_boys', 'title_girls', 'message_girls', 'image_path', 'deep_link', 'purpose'];

    /** Campaign history, newest first, with the counts of each campaign. */
    public function index(Request $request, NotificationDeliveryStats $stats): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', 'in:scheduled,queued,completed,cancelled,failed,expired'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);
        $page = NotificationCampaign::query()->withCount('runs')
            ->when($data['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->latest('id')->paginate((int) ($data['per_page'] ?? 20))->withQueryString();
        $counts = $stats->forCampaigns($page->getCollection()->pluck('id')->all());

        return response()->json([
            'data' => $page->getCollection()->map(fn (NotificationCampaign $campaign): array => NotificationAdminPresenter::campaign($campaign, $counts[$campaign->id] ?? null))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** One campaign: its counts, the counts of every run, and why recipients were skipped. */
    public function show(NotificationCampaign $campaign, NotificationDeliveryStats $stats): JsonResponse
    {
        $campaign->loadCount('runs');
        $runs = $campaign->runs()->orderByDesc('id')->limit(50)->get();
        $runStats = $stats->forRuns($runs->pluck('id')->all());

        return response()->json(['data' => [
            'campaign' => NotificationAdminPresenter::campaign($campaign, $stats->forCampaigns([$campaign->id])[$campaign->id] ?? null),
            'runs' => $runs->map(fn ($run): array => [
                'id' => $run->id, 'status' => $run->status, 'scheduledFor' => $run->scheduled_for?->toISOString(),
                'startedAt' => $run->started_at?->toISOString(), 'completedAt' => $run->completed_at?->toISOString(),
                'recipientCount' => $run->recipient_count, 'failureSummary' => $run->failure_summary,
                'stats' => $runStats[$run->id] ?? NotificationDeliveryStats::empty(),
            ])->values(),
            'skipReasons' => $stats->skipReasons($campaign->id),
        ]]);
    }

    public function recipients(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'min:2', 'max:120']]);
        // Email is contact data: shown and searched only for admins who may see it on the Users pages.
        $canSeeEmail = $request->user('admin')?->hasPermission('users.contact.view') === true;
        $users = User::query()->where('status', 'active')->whereHas('profile', fn ($q) => $q->where('notifications_enabled', true))
            ->when($data['search'] ?? null, function ($query, string $search) use ($canSeeEmail): void {
                $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
                $query->where(fn ($q) => $canSeeEmail
                    ? $q->where('name', 'like', $pattern)->orWhere('email', 'like', $pattern)
                    : $q->where('name', 'like', $pattern));
            })
            ->with('profile:id,user_id,account_type')->orderBy('name')->limit(15)->get(['id', 'name', 'email']);

        return response()->json(['data' => $users->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name, 'email' => $canSeeEmail ? $user->email : null, 'profile_type' => $user->profile?->account_type])]);
    }

    /**
     * How many members an audience reaches: `targeted` active accounts, of whom `count` (eligible) have the in-app
     * switch on and, for a promotional purpose, the offers switch on. The send skips the others and records why.
     */
    public function count(Request $request, CampaignAudience $audience): JsonResponse
    {
        $data = $request->validate([
            'audience_type' => ['required', Rule::in(CampaignAudience::AUDIENCES)],
            'profile_type' => ['required_if:audience_type,profile_type', 'nullable', 'in:boy,girl'],
            'target_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'target_user_ids' => ['nullable', 'array', 'max:'.(int) config('notifications.max_individual_recipients', 50)],
            'target_user_ids.*' => ['integer', 'exists:users,id'],
            'audience_filters' => ['nullable', 'array'],
            'audience_filters.verification' => ['nullable', 'in:verified,unverified'],
            'audience_filters.activity' => ['nullable', 'in:active,inactive'],
            'purpose' => ['nullable', 'in:promotional,transactional'],
        ]);
        $spec = CampaignAudience::normalize($data);
        $purpose = $data['purpose'] ?? NotificationTemplate::PURPOSE_PROMOTIONAL;

        return response()->json([
            'count' => $audience->query($spec, true, $purpose)->count(),
            'targeted' => $audience->query($spec, purpose: $purpose)->count(),
        ]);
    }

    /**
     * What one member would receive: the template with the optional overrides, the boy or girl variant, `{name}` filled.
     * Read-only. Without `user_id` it renders the base text and both variants for a sample first name.
     */
    public function preview(Request $request, NotificationTemplateRenderer $renderer): JsonResponse
    {
        $data = $request->validate([
            'template_id' => ['required', 'integer', Rule::exists('notification_templates', 'id')->where('kind', NotificationTemplate::KIND_CAMPAIGN)->whereNull('deleted_at')],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'as' => ['nullable', 'in:boy,girl'],
            'title' => ['nullable', 'string', 'max:160'],
            'message' => ['nullable', 'string', 'max:1000'],
            'title_boys' => ['nullable', 'string', 'max:160'],
            'message_boys' => ['nullable', 'string', 'max:1000'],
            'title_girls' => ['nullable', 'string', 'max:160'],
            'message_girls' => ['nullable', 'string', 'max:1000'],
            'image_path' => ['nullable', 'string', 'max:255', new NotificationImagePath],
            'deep_link' => ['nullable', 'string', 'max:160', new NotificationDeepLink],
            'purpose' => ['nullable', 'in:promotional,transactional'],
        ]);
        $template = NotificationTemplate::query()->findOrFail($data['template_id']);
        $content = new NotificationCampaign($this->content($template, $data));

        $recipient = isset($data['user_id']) ? User::query()->with('profile:id,user_id,account_type')->find($data['user_id']) : null;
        $name = $recipient?->name ?? 'Riya';
        $type = $recipient?->profile?->account_type ?? ($data['as'] ?? null);
        $variants = [];
        foreach (['base' => null, 'boys' => 'boy', 'girls' => 'girl'] as $label => $accountType) {
            $variants[$label] = $renderer->renderFor($content, $accountType, $name);
        }

        return response()->json(['data' => [
            'preview' => $renderer->renderFor($content, $type, $name),
            'variants' => $variants,
            'purpose' => $content->purpose,
            'imageUrl' => NotificationAdminPresenter::imageUrl($content->image_path),
            'deepLink' => $content->deep_link,
            'recipient' => $recipient === null ? null : ['id' => $recipient->id, 'name' => $recipient->name, 'profile_type' => $recipient->profile?->account_type],
        ]]);
    }

    public function store(StoreNotificationCampaignRequest $request, AdminAuditService $audit, CampaignAudience $audience): RedirectResponse
    {
        $data = $request->validated();
        $template = NotificationTemplate::query()->findOrFail($data['template_id']);
        $spec = CampaignAudience::normalize($data);
        $purpose = $data['purpose'] ?? $template->purpose;

        if (($data['schedule_type'] ?? null) === 'daily_range' && $data['starts_on'] === now('UTC')->toDateString()) {
            $todayRun = Carbon::parse($data['starts_on'].' '.$data['daily_send_time'], 'UTC');
            if ($todayRun->isPast()) {
                return back()->withErrors(['daily_send_time' => 'Choose a future UTC time for the first send today.']);
            }
        }
        if ($audience->query($spec, true, $purpose)->doesntExist()) {
            return back()->withErrors(['audience_type' => 'There are no active members in this audience who can receive this notification (in-app notifications on'.($purpose === NotificationTemplate::PURPOSE_PROMOTIONAL ? ', offers on' : '').').']);
        }

        $admin = $request->user('admin');
        abort_unless($admin instanceof AdminUser, 403);
        $now = now('UTC');
        $next = match ($data['schedule_type']) {
            'immediate' => $now,
            'once' => Carbon::parse($data['scheduled_at'], 'UTC'),
            'daily', 'daily_range' => $this->firstDailyRun($data['starts_on'], $data['daily_send_time']),
        };
        $campaignData = $this->content($template, $data) + [
            'template_id' => $template->id, 'created_by_admin_id' => $admin->id,
            'audience_type' => $spec['audience_type'], 'profile_type' => $spec['profile_type'],
            'target_user_id' => $spec['target_user_id'], 'target_user_ids' => $spec['target_user_ids'], 'audience_filters' => $spec['audience_filters'],
            'schedule_type' => $data['schedule_type'],
            'scheduled_at' => $data['scheduled_at'] ?? null, 'starts_on' => $data['starts_on'] ?? null,
            'ends_on' => $data['ends_on'] ?? null, 'daily_send_time' => $data['daily_send_time'] ?? null,
            'next_run_at' => $data['schedule_type'] === 'immediate' ? null : $next,
            'status' => $data['schedule_type'] === 'immediate' ? 'queued' : 'scheduled',
            'expires_at' => $data['expires_at'] ?? null,
            'quiet_hours_start' => $data['quiet_hours_start'] ?? null, 'quiet_hours_end' => $data['quiet_hours_end'] ?? null,
            'frequency_cap_per_day' => $data['frequency_cap_per_day'] ?? null, 'dedupe_hours' => $data['dedupe_hours'] ?? null,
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
            'template_id' => $template->id, 'purpose' => $campaign->purpose, 'audience_type' => $campaign->audience_type,
            'profile_type' => $campaign->profile_type, 'target_user_ids' => $spec['target_user_ids'], 'audience_filters' => $spec['audience_filters'],
            'schedule_type' => $campaign->schedule_type, 'scheduled_at' => $campaign->scheduled_at?->toISOString(),
            'starts_on' => $campaign->starts_on?->toDateString(), 'ends_on' => $campaign->ends_on?->toDateString(),
            'expires_at' => $campaign->expires_at?->toISOString(), 'quiet_hours_start' => $data['quiet_hours_start'] ?? null,
            'quiet_hours_end' => $data['quiet_hours_end'] ?? null, 'frequency_cap_per_day' => $campaign->frequency_cap_per_day, 'dedupe_hours' => $campaign->dedupe_hours,
        ]);

        return back()->with('success', $data['schedule_type'] === 'immediate' ? 'Campaign started. Notifications are being sent.' : 'Notification campaign scheduled.');
    }

    public function cancel(Request $request, NotificationCampaign $campaign, AdminAuditService $audit): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        abort_unless(in_array($campaign->status, ['scheduled', 'queued'], true), 409);
        abort_unless(! $campaign->runs()->where('status', 'sending')->exists(), 409);
        $previousStatus = $campaign->status;
        $campaign->forceFill(['status' => 'cancelled', 'next_run_at' => null])->save();
        $admin = $request->user('admin');
        abort_unless($admin instanceof AdminUser, 403);
        $audit->record($request, 'notification.campaign_cancelled', 'succeeded', $admin, NotificationCampaign::class, $campaign->id, $data['reason'], ['status' => $previousStatus], ['status' => 'cancelled']);

        return back()->with('success', 'Notification campaign cancelled.');
    }

    /**
     * The campaign's own copy of the content: the admin's override where given, else the template's value.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function content(NotificationTemplate $template, array $data): array
    {
        $content = [];
        foreach (self::CONTENT as $field) {
            $override = $data[$field] ?? null;
            $content[$field] = ($override !== null && $override !== '') ? $override : $template->getAttribute($field);
        }

        return $content;
    }

    private function firstDailyRun(string $date, string $time): Carbon
    {
        $candidate = Carbon::parse($date.' '.$time, 'UTC');

        return $candidate->isPast() ? $candidate->addDay() : $candidate;
    }
}
