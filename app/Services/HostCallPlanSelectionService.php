<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\HostCallPlan;
use App\Models\HostCallPlanSelection;
use App\Models\HostCallPlanSetting;
use App\Models\User;
use App\Services\HostPlans\HostPlanEligibility;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class HostCallPlanSelectionService
{
    public function __construct(private readonly HostPlanEligibility $eligibility) {}

    /** Members are in India: dates in messages are shown in IST (the server stores UTC). */
    private const MEMBER_TIMEZONE = 'Asia/Kolkata';

    /**
     * When she may change her plan herself again; null = now. The wait runs from her own last choice (none for the
     * default plan given at sign-up) and does not apply when her plan was taken away (deactivated or deleted by the
     * admin), because she cannot be called on it, or after an admin reset the wait. The plan page, the admin
     * Contact Requests module and select() all use this.
     */
    public static function nextChangeAt(User $host, int $intervalDays): ?Carbon
    {
        $selectedAt = $host->host_plan_selected_at;
        if ($selectedAt === null) {
            return null;
        }
        $resetAt = $host->host_plan_wait_reset_at;
        if ($resetAt !== null && Carbon::parse($resetAt)->greaterThanOrEqualTo($selectedAt)) {
            return null;
        }
        $next = Carbon::parse($selectedAt)->addDays($intervalDays);
        if (! $next->isFuture()) {
            return null;
        }
        $currentPlanUsable = $host->host_call_plan_id !== null
            && HostCallPlan::query()->whereKey($host->host_call_plan_id)->where('is_active', true)->exists();

        return $currentPlanUsable ? $next : null;
    }

    public function select(User $host, int $planId): User
    {
        return DB::transaction(function () use ($host, $planId): User {
            $lockedHost = User::query()->with('profile')->lockForUpdate()->findOrFail($host->getKey());
            if (! $lockedHost->is_paid_host || strtolower(trim((string) $lockedHost->profile?->account_type)) !== 'girl' || $lockedHost->status !== 'active') {
                throw ValidationException::withMessages(['host' => __('errors.host_plans.select_designated_hosts_only')]);
            }

            // Match the admin catalog lock order: settings before plan rows.
            $settings = HostCallPlanSetting::query()->lockForUpdate()->findOrFail(1);
            $plan = HostCallPlan::query()->where('is_active', true)->lockForUpdate()->find($planId);
            if (! $plan) {
                throw ValidationException::withMessages(['plan_id' => __('errors.host_plans.plan_unavailable')]);
            }
            if ((int) $lockedHost->host_call_plan_id === $plan->id) {
                return $lockedHost->load('hostCallPlan');
            }

            $this->eligibility->assertEligible($plan, $lockedHost);

            $nextChange = self::nextChangeAt($lockedHost, (int) $settings->minimum_change_interval_days);
            if ($nextChange !== null) {
                throw ValidationException::withMessages([
                    'plan_id' => __('errors.host_plans.change_wait', ['date' => $nextChange->timezone(self::MEMBER_TIMEZONE)->format('j M Y, g:i A')]),
                ]);
            }

            $this->apply($lockedHost, $plan);

            return $lockedHost->load('hostCallPlan');
        });
    }

    /**
     * An admin moves a host to another active plan (e.g. on her contact request). It counts as a plan change: a new
     * wait starts from now, which the admin can lift with resetWait().
     *
     * @return array{0: User, 1: int|null} the host and her previous plan id
     */
    public function assignByAdmin(User $host, int $planId): array
    {
        return DB::transaction(function () use ($host, $planId): array {
            $lockedHost = User::query()->with('profile')->lockForUpdate()->findOrFail($host->getKey());
            if (strtolower(trim((string) $lockedHost->profile?->account_type)) !== 'girl' || ! $lockedHost->is_paid_host) {
                throw ValidationException::withMessages(['plan_id' => 'Earning is not active for this member. Turn on paid hosting from her user page first.']);
            }
            HostCallPlanSetting::query()->lockForUpdate()->find(1);
            $plan = HostCallPlan::query()->where('is_active', true)->lockForUpdate()->find($planId);
            if (! $plan) {
                throw ValidationException::withMessages(['plan_id' => 'Choose an active host plan.']);
            }
            $previous = $lockedHost->host_call_plan_id === null ? null : (int) $lockedHost->host_call_plan_id;
            if ($previous === (int) $plan->getKey()) {
                throw ValidationException::withMessages(['plan_id' => 'She is already on the '.$plan->name.' plan.']);
            }

            $this->eligibility->assertEligible($plan, $lockedHost);
            $this->apply($lockedHost, $plan);

            return [$lockedHost->load('hostCallPlan'), $previous];
        });
    }

    /** Lets the host change her plan herself right away. Her next own change starts a new wait. */
    public function resetWait(User $host): User
    {
        return DB::transaction(function () use ($host): User {
            $lockedHost = User::query()->lockForUpdate()->findOrFail($host->getKey());
            $interval = (int) (HostCallPlanSetting::query()->find(1)?->minimum_change_interval_days ?? 7);
            if (self::nextChangeAt($lockedHost, $interval) === null) {
                throw ValidationException::withMessages(['reason' => 'She can already change her plan; there is no wait to reset.']);
            }
            $lockedHost->forceFill(['host_plan_wait_reset_at' => now()])->save();

            return $lockedHost;
        });
    }

    private function apply(User $lockedHost, HostCallPlan $plan): void
    {
        $now = now();
        HostCallPlanSelection::query()->create([
            'host_user_id' => $lockedHost->getKey(),
            'host_call_plan_id' => $plan->getKey(),
            'plan_name' => $plan->name,
            'plan_slug' => $plan->slug,
            'chat_message_limit' => $plan->chat_message_limit,
            'chat_coins_per_package' => $plan->chat_coins_per_package,
            'audio_coins_per_minute' => $plan->audio_coins_per_minute,
            'video_coins_per_minute' => $plan->video_coins_per_minute,
            'commission_percentage' => $plan->commission_percentage,
            'selected_at' => $now,
        ]);
        // A new change starts a new wait: an earlier reset no longer applies (also when both fall in the same second).
        $lockedHost->forceFill(['host_call_plan_id' => $plan->getKey(), 'host_plan_selected_at' => $now, 'host_plan_wait_reset_at' => null])->save();
    }
}
