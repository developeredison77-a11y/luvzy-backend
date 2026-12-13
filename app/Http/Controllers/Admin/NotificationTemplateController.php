<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminNotificationTemplateIndexRequest;
use App\Http\Requests\Admin\SaveNotificationTemplateRequest;
use App\Models\AdminUser;
use App\Models\NotificationCampaign;
use App\Models\NotificationTemplate;
use App\Services\Admin\NotificationAdminPresenter;
use App\Services\Admin\NotificationTemplateService;
use App\Services\Notifications\CampaignAudience;
use App\Services\Notifications\NotificationDeliveryStats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

final class NotificationTemplateController extends Controller
{
    /**
     * Campaigns and templates page. `templates` lists campaign templates (automatic ones are managed on the Automatic
     * notifications page; `?kind=automatic` lists them here too). `automaticTemplates` is a short summary of the six.
     */
    public function index(AdminNotificationTemplateIndexRequest $request, NotificationDeliveryStats $stats): Response
    {
        $filters = $request->filters();
        $from = Carbon::parse($filters['from'] ?? now()->subDays(13)->toDateString())->startOfDay();
        $to = Carbon::parse($filters['to'] ?? now()->toDateString())->endOfDay();
        $kind = $filters['kind'] ?? NotificationTemplate::KIND_CAMPAIGN;
        $query = NotificationTemplate::query()
            ->where('channel', 'in_app')
            ->where('kind', $kind)
            ->when($filters['search'] ?? null, function ($builder, string $search): void {
                $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                $pattern = '%'.$term.'%';
                $builder->where(static fn ($nested) => $nested->where('title', 'like', $pattern)->orWhere('message', 'like', $pattern));
            })
            ->when($filters['category'] ?? null, fn ($builder, string $category) => $builder->where('category', $category))
            ->when($filters['purpose'] ?? null, fn ($builder, string $purpose) => $builder->where('purpose', $purpose))
            ->when(isset($filters['enabled']), fn ($builder) => $builder->where('enabled', $filters['enabled'] === '1'))
            ->when($filters['from'] ?? null, fn ($builder) => $builder->where('created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($builder) => $builder->where('created_at', '<=', $to));
        $sortColumns = ['title' => 'title', 'created_at' => 'created_at', 'updated_at' => 'updated_at'];
        $sort = $filters['sort'] ?? 'updated_at';
        $direction = $filters['direction'] ?? 'desc';
        $page = (clone $query)->orderBy($sortColumns[$sort], $direction)->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 10))
            ->withQueryString();
        $pageStats = $kind === NotificationTemplate::KIND_AUTOMATIC
            ? $stats->forAutomatic($page->getCollection()->pluck('key')->filter()->values()->all())
            : $stats->forTemplates($page->getCollection()->pluck('id')->all());
        $templates = $page->through(static fn (NotificationTemplate $template): array => NotificationAdminPresenter::template(
            $template,
            $kind === NotificationTemplate::KIND_AUTOMATIC ? ($pageStats[$template->key] ?? null) : ($pageStats[$template->id] ?? null),
        ));

        $campaigns = NotificationCampaign::query()->withCount('runs')->latest('id')->limit(30)->get();
        $campaignStats = $stats->forCampaigns($campaigns->pluck('id')->all());
        $admin = $request->user('admin');
        $automatic = NotificationTemplate::query()->automatic()->orderBy('sort_order')->get(['id', 'key', 'title', 'enabled', 'category']);

        return Inertia::render('Admin/Notifications/Templates/Index', [
            'templates' => $templates,
            'filters' => $filters,
            'analytics' => [
                'draftTemplates' => NotificationTemplate::query()->where('channel', 'in_app')->campaign()->count(),
                'createdInRange' => NotificationTemplate::query()->where('channel', 'in_app')->campaign()->whereBetween('created_at', [$from, $to])->count(),
                'updatedInRange' => NotificationTemplate::query()->where('channel', 'in_app')->campaign()->whereBetween('updated_at', [$from, $to])->count(),
                'deliveryAnalyticsAvailable' => true,
                'eligibleRecipients' => app(CampaignAudience::class)->query(['audience_type' => 'all'], true)->count(),
                'automaticTemplates' => $automatic->count(),
            ],
            'automaticTemplates' => $automatic->map(static fn (NotificationTemplate $template): array => [
                'id' => $template->id, 'key' => $template->key, 'title' => $template->title, 'enabled' => $template->enabled, 'category' => $template->category,
            ])->values(),
            'campaignTemplates' => NotificationTemplate::query()->where('channel', 'in_app')->campaign()->where('enabled', true)
                ->orderBy('sort_order')->orderBy('title')->get()
                ->map(static fn (NotificationTemplate $template): array => NotificationAdminPresenter::template($template))->values(),
            'campaigns' => $campaigns->map(static fn (NotificationCampaign $campaign): array => NotificationAdminPresenter::campaign($campaign, $campaignStats[$campaign->id] ?? null))->values(),
            'options' => [
                'categories' => NotificationTemplateService::CATEGORIES,
                'purposes' => [NotificationTemplate::PURPOSE_PROMOTIONAL, NotificationTemplate::PURPOSE_TRANSACTIONAL],
                'deepLinks' => NotificationTemplateService::DEEP_LINKS,
                'placeholders' => NotificationTemplateService::CAMPAIGN_PLACEHOLDERS,
                'audiences' => ['all', 'boys', 'girls', 'verified', 'unverified', 'active', 'inactive', 'individual'],
                'maxIndividualRecipients' => (int) config('notifications.max_individual_recipients', 50),
                'image' => ['maxKb' => NotificationTemplateService::IMAGE_MAX_KB, 'maxPixels' => NotificationTemplateService::IMAGE_MAX_PIXELS, 'types' => ['jpg', 'png', 'webp']],
                'quietHoursTimezone' => (string) config('notifications.quiet_hours_timezone', 'Asia/Kolkata'),
                'defaults' => [
                    'frequencyCapPerDay' => (int) config('notifications.promotional_frequency_cap', 3),
                    'dedupeHours' => (int) config('notifications.campaign_dedupe_hours', 12),
                    'activeDays' => (int) config('notifications.active_days', 7),
                ],
            ],
            'canManageAutomatic' => $admin instanceof AdminUser && $admin->hasPermission('notifications.automatic.manage'),
        ]);
    }

    public function store(SaveNotificationTemplateRequest $request, NotificationTemplateService $service): RedirectResponse
    {
        $actor = $request->user('admin');
        abort_unless($actor instanceof AdminUser, 403);
        $service->create($request, $actor, $request->validated());

        return back()->with('success', 'Notification template saved. No notification was sent.');
    }

    public function update(SaveNotificationTemplateRequest $request, NotificationTemplate $template, NotificationTemplateService $service): RedirectResponse
    {
        abort_unless($template->channel === 'in_app', 404);
        $actor = $request->user('admin');
        abort_unless($actor instanceof AdminUser, 403);
        $service->update($request, $actor, $template, $request->validated());

        return back()->with('success', 'Notification template updated. No notification was sent.');
    }

    public function duplicate(Request $request, NotificationTemplate $template, NotificationTemplateService $service): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        abort_unless($template->channel === 'in_app', 404);
        $actor = $request->user('admin');
        abort_unless($actor instanceof AdminUser, 403);
        $service->duplicate($request, $actor, $template, $data['reason']);

        return back()->with('success', 'Template duplicated. The copy is disabled until you switch it on.');
    }

    public function toggle(Request $request, NotificationTemplate $template, NotificationTemplateService $service): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        abort_unless($template->channel === 'in_app', 404);
        $actor = $request->user('admin');
        abort_unless($actor instanceof AdminUser, 403);
        $toggled = $service->toggle($request, $actor, $template, $data['reason']);

        return back()->with('success', $toggled->enabled ? 'Template enabled.' : 'Template disabled.');
    }

    public function destroy(Request $request, NotificationTemplate $template, NotificationTemplateService $service): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        abort_unless($template->channel === 'in_app', 404);
        $actor = $request->user('admin');
        abort_unless($actor instanceof AdminUser, 403);
        $service->delete($request, $actor, $template, $data['reason']);

        return back()->with('success', 'Template deleted.');
    }

    /** Stores a notification image (jpg, png or webp, at most 1 MB and 2048 px) and returns its path for a template or campaign. */
    public function uploadImage(Request $request, NotificationTemplateService $service): JsonResponse
    {
        $request->validate([
            'image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:'.NotificationTemplateService::IMAGE_MAX_KB, 'dimensions:max_width='.NotificationTemplateService::IMAGE_MAX_PIXELS.',max_height='.NotificationTemplateService::IMAGE_MAX_PIXELS],
        ]);
        $path = $service->storeImage($request->file('image'));

        return response()->json(['data' => ['path' => $path, 'url' => NotificationAdminPresenter::imageUrl($path)]], 201);
    }
}
