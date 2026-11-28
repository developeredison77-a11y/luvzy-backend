<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\HostCallPlan;
use App\Models\User;
use Illuminate\Validation\ValidationException;

final class HostCallPricingService
{
    /** Resolve the plan currently assigned to an eligible host, including an inactive plan retained for that host. */
    public function getHostPlan(User $host): HostCallPlan
    {
        $host->loadMissing(['profile', 'hostCallPlan']);

        if (! $host->is_paid_host
            || $host->status !== 'active'
            || strtolower(trim((string) $host->profile?->account_type)) !== 'girl') {
            throw ValidationException::withMessages(['host' => __('errors.host_plans.designated_hosts_only')]);
        }

        if (! $host->hostCallPlan) {
            throw ValidationException::withMessages(['host_call_plan' => __('errors.host_plans.no_plan_assigned')]);
        }

        return $host->hostCallPlan;
    }

    public function getVideoRate(User $host): int
    {
        return (int) $this->getHostPlan($host)->video_coins_per_minute;
    }

    public function getAudioRate(User $host): int
    {
        return (int) $this->getHostPlan($host)->audio_coins_per_minute;
    }

    /** @return array{message_limit:int,coins_per_package:int} */
    public function getChatPackage(User $host): array
    {
        $plan = $this->getHostPlan($host);

        return [
            'message_limit' => (int) $plan->chat_message_limit,
            'coins_per_package' => (int) $plan->chat_coins_per_package,
        ];
    }

    /** Public pricing snapshot; commission stays private to admin/financial services. */
    public function toPublicSnapshot(HostCallPlan $plan): array
    {
        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'chat_message_limit' => (int) $plan->chat_message_limit,
            'chat_coins_per_package' => (int) $plan->chat_coins_per_package,
            'audio_coins_per_minute' => (int) $plan->audio_coins_per_minute,
            'video_coins_per_minute' => (int) $plan->video_coins_per_minute,
        ];
    }
}
