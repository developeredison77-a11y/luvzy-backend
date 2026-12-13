<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\NotificationCampaign;
use App\Models\NotificationTemplate;
use App\Services\Notifications\NotificationDeliveryStats;
use Illuminate\Support\Facades\Storage;

/** Array shapes the notification admin pages and JSON endpoints share (camelCase, like the other admin props). */
final class NotificationAdminPresenter
{
    public static function imageUrl(?string $path): ?string
    {
        return $path === null || $path === '' ? null : Storage::disk('public')->url($path);
    }

    /**
     * @param  array<string, int>|null  $stats
     * @return array<string, mixed>
     */
    public static function template(NotificationTemplate $template, ?array $stats = null): array
    {
        return [
            'id' => $template->id,
            'key' => $template->key,
            'kind' => $template->kind,
            'category' => $template->category,
            'purpose' => $template->purpose,
            'enabled' => $template->enabled,
            'boysEnabled' => $template->boys_enabled,
            'girlsEnabled' => $template->girls_enabled,
            'channel' => $template->channel,
            'title' => $template->title,
            'message' => $template->message,
            'titleBoys' => $template->title_boys,
            'messageBoys' => $template->message_boys,
            'titleGirls' => $template->title_girls,
            'messageGirls' => $template->message_girls,
            'imagePath' => $template->image_path,
            'imageUrl' => self::imageUrl($template->image_path),
            'deepLink' => $template->deep_link,
            'placeholders' => $template->placeholders ?? [],
            'sortOrder' => $template->sort_order,
            'deletable' => $template->kind !== NotificationTemplate::KIND_AUTOMATIC,
            'createdAt' => $template->created_at?->toISOString(),
            'updatedAt' => $template->updated_at?->toISOString(),
            'stats' => $stats ?? NotificationDeliveryStats::empty(),
        ];
    }

    /**
     * @param  array<string, int>|null  $stats
     * @return array<string, mixed>
     */
    public static function campaign(NotificationCampaign $campaign, ?array $stats = null): array
    {
        $ids = is_array($campaign->target_user_ids) ? $campaign->target_user_ids : [];
        if ($campaign->target_user_id !== null) {
            $ids[] = (int) $campaign->target_user_id;
        }

        return [
            'id' => $campaign->id,
            'templateId' => $campaign->template_id,
            'title' => $campaign->title,
            'purpose' => $campaign->purpose,
            'audienceType' => $campaign->audience_type,
            'profileType' => $campaign->profile_type,
            'audienceFilters' => $campaign->audience_filters ?? [],
            'targetCount' => count(array_unique($ids)),
            'scheduleType' => $campaign->schedule_type,
            'scheduledAt' => $campaign->scheduled_at?->toISOString(),
            'startsOn' => $campaign->starts_on?->toDateString(),
            'endsOn' => $campaign->ends_on?->toDateString(),
            'dailySendTime' => $campaign->daily_send_time === null ? null : substr((string) $campaign->daily_send_time, 0, 5),
            'nextRunAt' => $campaign->next_run_at?->toISOString(),
            'expiresAt' => $campaign->expires_at?->toISOString(),
            'quietHoursStart' => $campaign->quiet_hours_start === null ? null : substr((string) $campaign->quiet_hours_start, 0, 5),
            'quietHoursEnd' => $campaign->quiet_hours_end === null ? null : substr((string) $campaign->quiet_hours_end, 0, 5),
            'frequencyCapPerDay' => $campaign->frequency_cap_per_day,
            'dedupeHours' => $campaign->dedupe_hours,
            'imageUrl' => self::imageUrl($campaign->image_path),
            'deepLink' => $campaign->deep_link,
            'status' => $campaign->status,
            'deliveredCount' => $campaign->delivered_count,
            'runsCount' => $campaign->runs_count ?? $campaign->runs()->count(),
            'createdAt' => $campaign->created_at?->toISOString(),
            'stats' => $stats ?? NotificationDeliveryStats::empty(),
        ];
    }
}
