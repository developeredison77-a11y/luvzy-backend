<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\SelectHostCallPlanRequest;
use App\Models\HostCallPlan;
use App\Models\HostCallPlanSetting;
use App\Models\User;
use App\Services\Admin\CoinRevenueSettingsService;
use App\Services\HostCallPlanSelectionService;
use App\Services\HostPlans\HostPlanEligibility;
use App\Services\Wallet\RevenueShareCalculator;
use Illuminate\Http\JsonResponse;

final class HostCallPlanController extends Controller
{
    public function __construct(private readonly RevenueShareCalculator $revenue, private readonly HostPlanEligibility $eligibility) {}

    public function index(SelectHostCallPlanRequest $request): JsonResponse
    {
        $host = $this->eligibleHost($request);
        $lifetime = $this->eligibility->lifetimeWithdrawnMinor($host);

        return CoinRevenueSettingsService::memoized(fn (): JsonResponse => response()->json([
            'data' => HostCallPlan::query()->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get()->map(fn (HostCallPlan $plan): array => $this->serializePlan($plan, $lifetime)),
            'lifetime_withdrawn_minor' => $lifetime,
        ]));
    }

    public function current(SelectHostCallPlanRequest $request): JsonResponse
    {
        $host = $this->eligibleHost($request)->load('hostCallPlan');

        return CoinRevenueSettingsService::memoized(fn (): JsonResponse => response()->json(['data' => $this->currentPayload($host)]));
    }

    public function select(SelectHostCallPlanRequest $request, HostCallPlanSelectionService $service): JsonResponse
    {
        $host = $service->select($this->eligibleHost($request), (int) $request->validated('plan_id'));

        return response()->json(['data' => $this->currentPayload($host)]);
    }

    /**
     * Her plan, when she chose it (null = the default given at sign-up, not a choice of hers) and when she may change
     * it again: the admin's minimum interval applies between her own changes.
     *
     * @return array<string, mixed>
     */
    private function currentPayload(User $host): array
    {
        $interval = (int) (HostCallPlanSetting::query()->find(1)?->minimum_change_interval_days ?? 7);
        $nextChange = HostCallPlanSelectionService::nextChangeAt($host, $interval);
        $lifetime = $this->eligibility->lifetimeWithdrawnMinor($host);

        return [
            'plan' => $host->hostCallPlan ? $this->serializePlan($host->hostCallPlan, $lifetime) : null,
            'lifetime_withdrawn_minor' => $lifetime,
            'selected_at' => $host->host_plan_selected_at?->toIso8601String(),
            'change_interval_days' => $interval,
            'next_change_at' => $nextChange?->toIso8601String(),
        ];
    }

    private function serializePlan(HostCallPlan $plan, int $lifetime): array
    {
        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'slug' => $plan->slug,
            'description' => $plan->description,
            'chat_message_limit' => $plan->chat_message_limit,
            'chat_coins_per_package' => $plan->chat_coins_per_package,
            'audio_coins_per_minute' => $plan->audio_coins_per_minute,
            'video_coins_per_minute' => $plan->video_coins_per_minute,
            'is_default' => (bool) $plan->is_default,
            'minimum_lifetime_withdrawal_minor' => (int) $plan->minimum_lifetime_withdrawal_minor,
            'eligible' => $this->eligibility->meets($plan, $lifetime),
            // What she earns: her share (the plan's commission) of each unit's value, in paise.
            'commission_percentage' => (string) $plan->commission_percentage,
            'earnings_paise' => [
                'chat_package' => $this->share($plan, RevenueShareCalculator::CHAT),
                'audio_minute' => $this->share($plan, RevenueShareCalculator::AUDIO),
                'video_minute' => $this->share($plan, RevenueShareCalculator::VIDEO),
            ],
        ];
    }

    private function share(HostCallPlan $plan, string $service): int
    {
        return $this->revenue->split($this->revenue->price($plan, $service), (string) $plan->commission_percentage)->hostPaise;
    }

    private function eligibleHost(SelectHostCallPlanRequest $request): User
    {
        $authenticated = $request->user();
        $host = $authenticated instanceof User
            ? User::query()->with('profile')->find($authenticated->getKey())
            : null;
        abort_unless(
            $host?->is_paid_host === true
                && $host->status === 'active'
                && strtolower(trim((string) $host->profile?->account_type)) === 'girl',
            403,
        );

        return $host;
    }
}
