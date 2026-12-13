<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\NotificationCampaign;
use App\Models\NotificationTemplate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The rules a campaign send must pass. Campaigns never consult AutomaticNotificationPolicy: the automatic switches
 * are not theirs. Per member: an active account, the in-app notifications switch on, offers switch on (promotional
 * campaigns only), the same template not sent within the dedupe window, and the promotional frequency cap.
 * Per run: not expired, and not inside the quiet hours (the run waits for the window to end).
 */
final class CampaignDeliveryGuard
{
    public const USER_INACTIVE = 'user_inactive';

    /** True when the campaign expired: nothing may be sent for it any more. */
    public function expired(NotificationCampaign $campaign, ?CarbonInterface $now = null): bool
    {
        return $campaign->expires_at !== null && $campaign->expires_at->lessThanOrEqualTo($now ?? now());
    }

    /**
     * Seconds to wait until the quiet hours end, 0 when not inside them. The window is wall-clock time in
     * config('notifications.quiet_hours_timezone', 'Asia/Kolkata') and may cross midnight (22:00 to 08:00).
     */
    public function quietHoursDelaySeconds(NotificationCampaign $campaign, ?CarbonInterface $now = null): int
    {
        $start = $this->minutes($campaign->quiet_hours_start);
        $end = $this->minutes($campaign->quiet_hours_end);
        if ($start === null || $end === null || $start === $end) {
            return 0;
        }

        $timezone = (string) config('notifications.quiet_hours_timezone', 'Asia/Kolkata');
        $local = CarbonImmutable::instance($now ?? now())->setTimezone($timezone);
        $minute = $local->hour * 60 + $local->minute;
        $inside = $start < $end ? ($minute >= $start && $minute < $end) : ($minute >= $start || $minute < $end);
        if (! $inside) {
            return 0;
        }

        $windowEnd = $local->setTime(intdiv($end, 60), $end % 60);
        if ($windowEnd->lessThanOrEqualTo($local)) {
            $windowEnd = $windowEnd->addDay();
        }

        return max(1, (int) $local->diffInSeconds($windowEnd));
    }

    /** The promotional cap per member per 24 hours. */
    public function frequencyCap(NotificationCampaign $campaign): int
    {
        return max(1, (int) ($campaign->frequency_cap_per_day ?? config('notifications.promotional_frequency_cap', 3)));
    }

    /** Hours within which the same template is not sent to the same member again; 0 means no window. */
    public function dedupeHours(NotificationCampaign $campaign): int
    {
        return max(0, (int) ($campaign->dedupe_hours ?? config('notifications.campaign_dedupe_hours', 12)));
    }

    /**
     * The members of one batch who must be skipped, each with the reason. Members missing from the result may be sent.
     *
     * @param  list<int>  $userIds
     * @return array<int, string> user id => skip reason
     */
    public function denied(NotificationCampaign $campaign, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $promotional = $campaign->purpose !== NotificationTemplate::PURPOSE_TRANSACTIONAL;
        $denied = [];

        $members = DB::table('users')->leftJoin('user_profiles as p', 'p.user_id', '=', 'users.id')
            ->whereIn('users.id', $userIds)
            ->get(['users.id', 'users.status', 'p.notifications_enabled', 'p.promotional_notifications_enabled']);
        foreach ($members as $member) {
            $id = (int) $member->id;
            if ($member->status !== 'active') {
                $denied[$id] = self::USER_INACTIVE;
            } elseif (! (bool) $member->notifications_enabled) {
                $denied[$id] = PolicyDecision::USER_OPTED_OUT;
            } elseif ($promotional && ! (bool) ($member->promotional_notifications_enabled ?? true)) {
                $denied[$id] = 'promo_opt_out';
            }
        }

        $open = array_values(array_diff($userIds, array_keys($denied)));
        if ($open === []) {
            return $denied;
        }

        $dedupeHours = $this->dedupeHours($campaign);
        if ($dedupeHours > 0) {
            foreach ($this->recentlySentSameTemplate($campaign, $open, $dedupeHours) as $id) {
                $denied[$id] = 'duplicate';
            }
        }

        if ($promotional) {
            $cap = $this->frequencyCap($campaign);
            $sent = DB::table('notification_deliveries as d')
                ->join('notification_campaigns as c', 'c.id', '=', 'd.campaign_id')
                ->whereIn('d.user_id', array_values(array_diff($open, array_keys($denied))))
                ->where('d.in_app_status', 'stored')
                ->where('c.purpose', NotificationTemplate::PURPOSE_PROMOTIONAL)
                ->where('d.created_at', '>=', now()->subDay())
                ->selectRaw('d.user_id, COUNT(*) AS n')->groupBy('d.user_id')->pluck('n', 'user_id');
            foreach ($sent as $id => $count) {
                if ((int) $count >= $cap) {
                    $denied[(int) $id] = 'frequency_cap';
                }
            }
        }

        return $denied;
    }

    /**
     * @param  list<int>  $userIds
     * @return list<int>
     */
    private function recentlySentSameTemplate(NotificationCampaign $campaign, array $userIds, int $hours): array
    {
        return DB::table('notification_deliveries as d')
            ->join('notification_campaigns as c', 'c.id', '=', 'd.campaign_id')
            ->whereIn('d.user_id', $userIds)
            ->where('d.in_app_status', 'stored')
            ->where('d.created_at', '>=', now()->subHours($hours))
            ->where(function ($same) use ($campaign): void {
                $campaign->template_id !== null
                    ? $same->where('c.template_id', $campaign->template_id)
                    : $same->where('c.id', $campaign->id);
            })
            ->distinct()->pluck('d.user_id')->map(fn ($id): int => (int) $id)->all();
    }

    /** Minutes after midnight of an "HH:MM[:SS]" time, or null. */
    private function minutes(mixed $time): ?int
    {
        if (! is_string($time) || preg_match('/^(\d{1,2}):(\d{2})/', $time, $m) !== 1) {
            return null;
        }

        return ((int) $m[1]) * 60 + (int) $m[2];
    }
}
