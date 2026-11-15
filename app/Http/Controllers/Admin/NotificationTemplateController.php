<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminNotificationTemplateIndexRequest;
use App\Http\Requests\Admin\SaveNotificationTemplateRequest;
use App\Models\AdminUser;
use App\Models\NotificationCampaign;
use App\Models\NotificationTemplate;
use App\Models\User;
use App\Services\Admin\NotificationTemplateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

final class NotificationTemplateController extends Controller
{
    public function index(AdminNotificationTemplateIndexRequest $request): Response
    {
        $filters = $request->filters();
        $from = Carbon::parse($filters['from'] ?? now()->subDays(13)->toDateString())->startOfDay();
        $to = Carbon::parse($filters['to'] ?? now()->toDateString())->endOfDay();
        $query = NotificationTemplate::query()
            ->where('channel', 'in_app')
            ->when($filters['search'] ?? null, function ($builder, string $search): void {
                $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                $pattern = '%'.$term.'%';
                $builder->where(static fn ($nested) => $nested->where('title', 'like', $pattern)->orWhere('message', 'like', $pattern));
            })
            ->when($filters['from'] ?? null, fn ($builder) => $builder->where('created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($builder) => $builder->where('created_at', '<=', $to));
        $sortColumns = ['title' => 'title', 'created_at' => 'created_at', 'updated_at' => 'updated_at'];
        $sort = $filters['sort'] ?? 'updated_at';
        $direction = $filters['direction'] ?? 'desc';
        $templates = (clone $query)->orderBy($sortColumns[$sort], $direction)
            ->paginate((int) ($filters['per_page'] ?? 10))
            ->withQueryString()
            ->through(static fn (NotificationTemplate $template): array => [
                'id' => $template->id,
                'channel' => $template->channel,
                'title' => $template->title,
                'message' => $template->message,
                'createdAt' => $template->created_at?->toISOString(),
                'updatedAt' => $template->updated_at?->toISOString(),
            ]);

        return Inertia::render('Admin/Notifications/Templates/Index', [
            'templates' => $templates,
            'filters' => $filters,
            'analytics' => [
                'draftTemplates' => NotificationTemplate::query()->where('channel', 'in_app')->count(),
                'createdInRange' => NotificationTemplate::query()->where('channel', 'in_app')->whereBetween('created_at', [$from, $to])->count(),
                'updatedInRange' => NotificationTemplate::query()->where('channel', 'in_app')->whereBetween('updated_at', [$from, $to])->count(),
                'deliveryAnalyticsAvailable' => true,
                'eligibleRecipients' => User::query()->where('status', 'active')->whereHas('profile', fn ($q) => $q->where('notifications_enabled', true))->count(),
            ],
            'campaignTemplates' => NotificationTemplate::query()->where('channel', 'in_app')->orderBy('title')->get(['id', 'title']),
            'campaigns' => NotificationCampaign::query()->withCount('runs')->latest()->limit(30)->get()->map(static fn (NotificationCampaign $campaign): array => [
                'id' => $campaign->id, 'title' => $campaign->title, 'audienceType' => $campaign->audience_type,
                'profileType' => $campaign->profile_type, 'scheduleType' => $campaign->schedule_type,
                'scheduledAt' => $campaign->scheduled_at?->toISOString(), 'startsOn' => $campaign->starts_on?->toDateString(),
                'endsOn' => $campaign->ends_on?->toDateString(), 'nextRunAt' => $campaign->next_run_at?->toISOString(),
                'status' => $campaign->status, 'deliveredCount' => $campaign->delivered_count,
                'runsCount' => $campaign->runs_count,
            ]),
        ]);
    }

    public function store(SaveNotificationTemplateRequest $request, NotificationTemplateService $service): RedirectResponse
    {
        $actor = $request->user('admin');
        abort_unless($actor instanceof AdminUser, 403);
        $service->create($request, $actor, $request->validated());

        return back()->with('success', 'In-app notification template saved as a draft. No notification was sent.');
    }

    public function update(SaveNotificationTemplateRequest $request, NotificationTemplate $template, NotificationTemplateService $service): RedirectResponse
    {
        abort_unless($template->channel === 'in_app', 404);
        $actor = $request->user('admin');
        abort_unless($actor instanceof AdminUser, 403);
        $service->update($request, $actor, $template, $request->validated());

        return back()->with('success', 'In-app notification draft updated. No notification was sent.');
    }
}
