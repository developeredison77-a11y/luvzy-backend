<?php

declare(strict_types=1);

namespace App\Services\HostPlans;

use App\Models\HostCallPlan;
use App\Models\HostCallPlanSelection;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moves hosts down to the highest plan their lifetime withdrawals allow, and gives paid hosts without a plan the
 * default. A plan is only ever chosen among active plans she qualifies for; if none qualifies she is left as she is and
 * counted as "unresolved". Idempotent. System moves write a history row (source "system") and clear
 * host_plan_selected_at, so no plan-change wait starts and she can switch up as soon as she is eligible. Past rows and
 * money tables are untouched.
 */
final class HostPlanEligibilityEnforcer
{
    public const SOURCE = 'system';

    public function __construct(private readonly HostPlanEligibility $eligibility) {}

    /**
     * @param  int|null  $onlyPlanId  limit the check to girls currently on this plan (e.g. right after its minimum was raised)
     * @return array{checked: int, moved_down: int, defaulted: int, unchanged: int, unresolved: int}
     */
    public function run(int $chunk = 200, ?int $onlyPlanId = null): array
    {
        $summary = ['checked' => 0, 'moved_down' => 0, 'defaulted' => 0, 'unchanged' => 0, 'unresolved' => 0];
        if (! Schema::hasTable('host_call_plans') || ! Schema::hasColumn('host_call_plans', 'minimum_lifetime_withdrawal_minor')) {
            return $summary;
        }

        User::query()
            ->whereHas('profile', fn ($query) => $query->whereRaw('LOWER(TRIM(account_type)) = ?', ['girl']))
            ->when($onlyPlanId !== null, fn ($query) => $query->where('host_call_plan_id', $onlyPlanId))
            ->select('users.id')
            ->chunkById($chunk, function ($hosts) use (&$summary): void {
                foreach ($hosts as $row) {
                    $summary['checked']++;
                    $outcome = DB::transaction(fn (): string => $this->enforce((int) $row->id));
                    $summary[$outcome]++;
                }
            }, 'users.id', 'id');

        return $summary;
    }

    /** @return 'moved_down'|'defaulted'|'unchanged'|'unresolved' */
    private function enforce(int $hostId): string
    {
        $host = User::query()->lockForUpdate()->find($hostId);
        if ($host === null) {
            return 'unchanged';
        }
        $current = $host->host_call_plan_id === null ? null : HostCallPlan::query()->find($host->host_call_plan_id);
        $lifetime = $this->eligibility->lifetimeWithdrawnMinor($host);

        if ($current === null) {
            // Only paid hosts get a plan: an admin may have cleared it on purpose for anyone else.
            if (! $host->is_paid_host) {
                return 'unchanged';
            }
            $plan = $this->defaultPlanFor($lifetime);
            if ($plan === null) {
                return 'unresolved';
            }
            $this->move($host, $plan);

            return 'defaulted';
        }

        if ($this->eligibility->meets($current, $lifetime)) {
            return 'unchanged';
        }
        $target = $this->eligibility->highestEligiblePlan($host, $lifetime);
        if ($target === null) {
            return 'unresolved';
        }
        if ($target->getKey() === $current->getKey()) {
            return 'unchanged';
        }
        $this->move($host, $target);

        return 'moved_down';
    }

    /** The default plan (else the first active one), only when she qualifies for it. */
    private function defaultPlanFor(int $lifetime): ?HostCallPlan
    {
        return HostCallPlan::query()
            ->where('is_active', true)
            ->where('minimum_lifetime_withdrawal_minor', '<=', $lifetime)
            ->orderByDesc('is_default')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->first();
    }

    private function move(User $host, HostCallPlan $plan): void
    {
        HostCallPlanSelection::query()->create([
            'host_user_id' => $host->getKey(),
            'host_call_plan_id' => $plan->getKey(),
            'plan_name' => $plan->name,
            'plan_slug' => $plan->slug,
            'chat_message_limit' => $plan->chat_message_limit,
            'chat_coins_per_package' => $plan->chat_coins_per_package,
            'audio_coins_per_minute' => $plan->audio_coins_per_minute,
            'video_coins_per_minute' => $plan->video_coins_per_minute,
            'commission_percentage' => $plan->commission_percentage,
            'selected_at' => now(),
            'source' => self::SOURCE,
        ]);
        $host->forceFill(['host_call_plan_id' => $plan->getKey(), 'host_plan_selected_at' => null, 'host_plan_wait_reset_at' => null])->save();
    }
}
