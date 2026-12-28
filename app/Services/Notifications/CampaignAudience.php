<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\NotificationCampaign;
use App\Models\NotificationTemplate;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who a campaign reaches. The admin picks one of AUDIENCES (all, boys, girls, verified, unverified, active, inactive,
 * individual) plus optional filters; normalize() turns that into the columns stored on the campaign:
 * audience_type (all | profile_type | individual), profile_type (boy | girl), target_user_ids and audience_filters
 * {verification: verified|unverified, activity: active|inactive}. Existing rows with audience_type all, profile_type
 * or individual and a single target_user_id keep working.
 *
 * "Active" means last seen within config('notifications.active_days', 7) days. Only active accounts are ever targeted.
 */
final class CampaignAudience
{
    public const AUDIENCES = ['all', 'boys', 'girls', 'verified', 'unverified', 'active', 'inactive', 'individual', 'profile_type'];

    /**
     * @param  array<string, mixed>  $input  audience_type, profile_type, target_user_id, target_user_ids, audience_filters
     * @return array{audience_type: string, profile_type: ?string, target_user_id: ?int, target_user_ids: ?list<int>, audience_filters: ?array{verification?: string, activity?: string}}
     */
    public static function normalize(array $input): array
    {
        $type = (string) ($input['audience_type'] ?? 'all');
        $profileType = isset($input['profile_type']) ? (string) $input['profile_type'] : null;
        $filters = is_array($input['audience_filters'] ?? null) ? $input['audience_filters'] : [];
        $filters = array_filter([
            'verification' => in_array($filters['verification'] ?? null, ['verified', 'unverified'], true) ? $filters['verification'] : null,
            'activity' => in_array($filters['activity'] ?? null, ['active', 'inactive'], true) ? $filters['activity'] : null,
        ]);

        $ids = [];
        if ($type === 'individual') {
            $ids = array_map('intval', is_array($input['target_user_ids'] ?? null) ? $input['target_user_ids'] : []);
            if (isset($input['target_user_id'])) {
                $ids[] = (int) $input['target_user_id'];
            }
            $ids = array_values(array_unique(array_filter($ids)));
        }

        switch ($type) {
            case 'boys':
                $type = 'profile_type';
                $profileType = 'boy';
                break;
            case 'girls':
                $type = 'profile_type';
                $profileType = 'girl';
                break;
            case 'verified':
            case 'unverified':
                $filters['verification'] = $type;
                $type = 'all';
                break;
            case 'active':
            case 'inactive':
                $filters['activity'] = $type;
                $type = 'all';
                break;
        }

        return [
            'audience_type' => $type,
            'profile_type' => $type === 'profile_type' ? $profileType : null,
            'target_user_id' => $type === 'individual' ? ($ids[0] ?? null) : null,
            'target_user_ids' => $type === 'individual' ? $ids : null,
            'audience_filters' => $filters === [] ? null : $filters,
        ];
    }

    /** The normalized audience columns of a saved campaign. */
    public static function specOf(NotificationCampaign $campaign): array
    {
        $ids = is_array($campaign->target_user_ids) ? $campaign->target_user_ids : [];
        if ($campaign->target_user_id !== null) {
            $ids[] = (int) $campaign->target_user_id;
        }

        return [
            'audience_type' => $campaign->audience_type,
            'profile_type' => $campaign->profile_type,
            'target_user_ids' => array_values(array_unique(array_map('intval', $ids))),
            'audience_filters' => $campaign->audience_filters,
        ];
    }

    /**
     * Active accounts in the audience; a promotional purpose also leaves out members who fail the age rule. With `$optedInOnly` the members who switched in-app notifications off (and, for a
     * promotional purpose, offers off) are left out: that is the count of members who can actually receive it.
     *
     * @param  array<string, mixed>  $spec  a normalized spec (see normalize())
     * @return Builder<User>
     */
    public function query(array $spec, bool $optedInOnly = false, string $purpose = NotificationTemplate::PURPOSE_PROMOTIONAL): Builder
    {
        $query = User::query()->where('users.status', 'active');
        $type = (string) ($spec['audience_type'] ?? 'all');
        $filters = is_array($spec['audience_filters'] ?? null) ? $spec['audience_filters'] : [];

        if ($type === 'individual') {
            $query->whereIn('users.id', array_map('intval', (array) ($spec['target_user_ids'] ?? [])) ?: [0]);
        }
        if ($type === 'profile_type') {
            $query->whereHas('profile', fn ($profile) => $profile->where('account_type', $spec['profile_type'] ?? null));
        }
        if (($filters['verification'] ?? null) === 'verified') {
            $query->where('users.is_verified', true);
        } elseif (($filters['verification'] ?? null) === 'unverified') {
            $query->where('users.is_verified', false);
        }
        $cutoff = now()->subDays((int) config('notifications.active_days', 7));
        if (($filters['activity'] ?? null) === 'active') {
            $query->where('users.last_seen_at', '>=', $cutoff);
        } elseif (($filters['activity'] ?? null) === 'inactive') {
            $query->where(fn ($inactive) => $inactive->whereNull('users.last_seen_at')->orWhere('users.last_seen_at', '<', $cutoff));
        }
        if ($purpose !== NotificationTemplate::PURPOSE_TRANSACTIONAL) {
            $query->whereHas('profile', fn ($profile) => UserProfile::whereAgeAllowed($profile));
        }
        if ($optedInOnly) {
            $query->whereHas('profile', function ($profile) use ($purpose): void {
                $profile->where('notifications_enabled', true)
                    ->when($purpose === NotificationTemplate::PURPOSE_PROMOTIONAL, fn ($p) => $p->where('promotional_notifications_enabled', true));
            });
        }

        return $query;
    }

    public function forCampaign(NotificationCampaign $campaign): Builder
    {
        return $this->query(self::specOf($campaign), purpose: (string) $campaign->purpose);
    }
}
