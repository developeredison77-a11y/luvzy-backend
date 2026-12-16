<?php

declare(strict_types=1);

namespace App\Services\HostPlans;

use App\Models\HostCallPlan;
use App\Models\User;
use App\Models\WithdrawalRequest;
use Illuminate\Validation\ValidationException;

/**
 * Which host plans a host may use: a plan unlocks once her lifetime COMPLETED (paid) withdrawals reach the plan's
 * minimum. Computed live from withdrawal rows, so it reflects a withdrawal the moment it is completed.
 */
final class HostPlanEligibility
{
    /** Sum of paise of her completed withdrawals (one aggregate query). */
    public function lifetimeWithdrawnMinor(User $host): int
    {
        return (int) WithdrawalRequest::query()
            ->where('user_id', $host->getKey())
            ->where('status', 'completed')
            ->sum('amount_minor');
    }

    public function isEligible(HostCallPlan $plan, User $host, ?int $lifetimeMinor = null): bool
    {
        return $this->meets($plan, $lifetimeMinor ?? $this->lifetimeWithdrawnMinor($host));
    }

    public function meets(HostCallPlan $plan, int $lifetimeMinor): bool
    {
        return $lifetimeMinor >= (int) $plan->minimum_lifetime_withdrawal_minor;
    }

    /** The best active plan she qualifies for: the highest minimum, then the later sort position. */
    public function highestEligiblePlan(User $host, ?int $lifetimeMinor = null): ?HostCallPlan
    {
        $lifetime = $lifetimeMinor ?? $this->lifetimeWithdrawnMinor($host);

        return HostCallPlan::query()
            ->where('is_active', true)
            ->where('minimum_lifetime_withdrawal_minor', '<=', $lifetime)
            ->orderByDesc('minimum_lifetime_withdrawal_minor')
            ->orderByDesc('sort_order')
            ->orderByDesc('id')
            ->first();
    }

    /** Throws a validation error on $field when she does not qualify for the plan. */
    public function assertEligible(HostCallPlan $plan, User $host, string $field = 'plan_id'): void
    {
        $lifetime = $this->lifetimeWithdrawnMinor($host);
        if (! $this->meets($plan, $lifetime)) {
            throw ValidationException::withMessages([$field => $this->notEligibleMessage($plan, $lifetime)]);
        }
    }

    public function notEligibleMessage(HostCallPlan $plan, int $lifetimeMinor): string
    {
        return __('errors.host_plans.not_eligible', [
            'plan' => $plan->name,
            'required' => self::rupees((int) $plan->minimum_lifetime_withdrawal_minor),
            'withdrawn' => self::rupees($lifetimeMinor),
        ]);
    }

    public static function rupees(int $minor): string
    {
        $whole = intdiv($minor, 100);
        $paise = $minor % 100;

        return '₹'.number_format($whole).($paise > 0 ? sprintf('.%02d', $paise) : '');
    }
}
