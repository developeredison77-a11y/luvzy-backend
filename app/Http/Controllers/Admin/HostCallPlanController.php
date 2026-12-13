<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\HostCallPlanIndexRequest;
use App\Http\Requests\Admin\SaveHostCallPlanRequest;
use App\Http\Requests\Admin\UpdateHostPlanSettingsRequest;
use App\Models\ChatMessage;
use App\Models\ChatMessageAllowanceGrant;
use App\Models\HostCallPlan;
use App\Models\HostCallPlanSetting;
use App\Models\User;
use App\Services\Admin\AdminAuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class HostCallPlanController extends Controller
{
    public function index(HostCallPlanIndexRequest $request): Response
    {
        $filters = $request->validated();
        $sort = $filters['sort'] ?? 'sort_order';
        $direction = $filters['direction'] ?? 'asc';
        $plans = HostCallPlan::query()
            ->withCount('hosts')
            ->when($filters['search'] ?? null, function ($query, string $search): void {
                $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                $query->where(fn ($nested) => $nested->where('name', 'like', '%'.$term.'%')->orWhere('slug', 'like', '%'.$term.'%'));
            })
            ->when(isset($filters['status']), fn ($query) => $query->where('is_active', $filters['status'] === 'active'))
            ->orderBy($sort, $direction)->orderBy('id')->paginate((int) ($filters['per_page'] ?? 10))->withQueryString();

        return Inertia::render('Admin/HostPlans/Index', [
            'plans' => $plans->through(fn (HostCallPlan $plan): array => $this->serializePlan($plan)),
            'filters' => $filters,
            'settings' => HostCallPlanSetting::query()->findOrFail(1)->only('minimum_change_interval_days', 'chat_low_message_warning_threshold'),
            'summary' => [
                'activePlans' => HostCallPlan::query()->where('is_active', true)->count(),
                'assignedHosts' => User::query()->where('is_paid_host', true)->whereNotNull('host_call_plan_id')->count(),
            ],
            'messagingSummary' => [
                'messagesSent' => ChatMessage::query()->count(),
                'allowanceConsumed' => (int) ChatMessageAllowanceGrant::query()->sum('messages_used'),
                'extensionPurchases' => ChatMessageAllowanceGrant::query()->where('grant_type', 'extension')->whereNotNull('paid_at')->count(),
                'extensionCoins' => (int) ChatMessageAllowanceGrant::query()->where('grant_type', 'extension')->sum('coins_charged'),
            ],
        ]);
    }

    public function store(SaveHostCallPlanRequest $request, AdminAuditService $audit): RedirectResponse
    {
        $data = $request->safe()->except('reason');
        DB::transaction(function () use ($request, $audit, $data): void {
            HostCallPlanSetting::query()->lockForUpdate()->findOrFail(1);
            HostCallPlan::query()->orderBy('id')->lockForUpdate()->get(['id']);
            if ($data['is_default'] && ! $data['is_active']) {
                throw ValidationException::withMessages(['is_default' => 'The default plan must be active.']);
            }
            if ($data['is_default']) {
                HostCallPlan::query()->where('is_default', true)->update(['is_default' => false]);
            }
            $plan = HostCallPlan::query()->create($data);
            $audit->record($request, 'host_plans.created', 'succeeded', $request->user('admin'), HostCallPlan::class, $plan->id, $request->string('reason')->trim()->toString(), null, $this->safeValues($plan));
        });

        return back()->with('success', 'Host plan created. Existing selections and interaction terms are unchanged.');
    }

    public function update(SaveHostCallPlanRequest $request, HostCallPlan $plan, AdminAuditService $audit): RedirectResponse
    {
        $data = $request->safe()->except('reason');
        DB::transaction(function () use ($request, $plan, $audit, $data): void {
            HostCallPlanSetting::query()->lockForUpdate()->findOrFail(1);
            HostCallPlan::query()->orderBy('id')->lockForUpdate()->get(['id']);
            $locked = HostCallPlan::query()->lockForUpdate()->findOrFail($plan->getKey());
            if ($data['is_default'] && ! $data['is_active']) {
                throw ValidationException::withMessages(['is_default' => 'The default plan must be active.']);
            }
            $before = $this->safeValues($locked);
            if ($data['is_default']) {
                HostCallPlan::query()->where('id', '<>', $locked->id)->update(['is_default' => false]);
            }
            $locked->fill($data)->save();
            $audit->record($request, 'host_plans.updated', 'succeeded', $request->user('admin'), HostCallPlan::class, $locked->id, $request->string('reason')->trim()->toString(), $before, $this->safeValues($locked));
        });

        return back()->with('success', 'Host plan updated for future selections. Existing host and financial snapshots remain unchanged.');
    }

    public function destroy(HostCallPlan $plan, AdminAuditService $audit, Request $request): RedirectResponse
    {
        DB::transaction(function () use ($request, $plan, $audit): void {
            $locked = HostCallPlan::query()->lockForUpdate()->findOrFail($plan->getKey());
            if ($locked->hosts()->exists() || $locked->selections()->exists()) {
                throw ValidationException::withMessages(['plan' => 'This plan is assigned to hosts or has selection history and cannot be deleted. Deactivate it instead.']);
            }
            if ($locked->is_default) {
                throw ValidationException::withMessages(['plan' => 'Set another active plan as default before deleting this plan.']);
            }
            $locked->delete();
            $audit->record($request, 'host_plans.deleted', 'succeeded', $request->user('admin'), HostCallPlan::class, $locked->id, 'Deleted unused host plan.', $this->safeValues($locked), null);
        });

        return back()->with('success', 'Unused host plan deleted.');
    }

    public function updateSettings(UpdateHostPlanSettingsRequest $request, AdminAuditService $audit): RedirectResponse
    {
        DB::transaction(function () use ($request, $audit): void {
            $settings = HostCallPlanSetting::query()->lockForUpdate()->findOrFail(1);
            $before = $settings->only('minimum_change_interval_days', 'chat_low_message_warning_threshold');
            $settings->update($request->safe()->only('minimum_change_interval_days', 'chat_low_message_warning_threshold'));
            $audit->record($request, 'host_plans.settings_updated', 'succeeded', $request->user('admin'), HostCallPlanSetting::class, 1, $request->string('reason')->trim()->toString(), $before, $settings->only('minimum_change_interval_days', 'chat_low_message_warning_threshold'));
        });

        return back()->with('success', 'Host plan and chat warning settings updated.');
    }

    private function serializePlan(HostCallPlan $plan): array
    {
        return [...$this->safeValues($plan), 'hostsCount' => $plan->hosts_count, 'createdAt' => $plan->created_at?->toIso8601String(), 'updatedAt' => $plan->updated_at?->toIso8601String()];
    }

    private function safeValues(HostCallPlan $plan): array
    {
        return $plan->only(['id', 'name', 'slug', 'description', 'chat_message_limit', 'chat_coins_per_package', 'audio_coins_per_minute', 'video_coins_per_minute', 'commission_percentage', 'is_active', 'is_default', 'sort_order']);
    }
}
