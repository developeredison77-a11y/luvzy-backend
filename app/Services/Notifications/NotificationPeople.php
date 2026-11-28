<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\User;
use App\Services\HostCallPricingService;
use App\Services\Legal\HostTermsService;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The member a notification is about (who came online, liked you, messaged or called you), as the same card the
 * Explore list returns, so the Notifications page can show their photo and offer Message / Call. A card is only
 * given when GET /home/profiles/{id} would open for this viewer (active, verified, eligible counterpart, adult, not
 * blocked either way); otherwise the notification shows without a person.
 */
final class NotificationPeople
{
    /** Keys in a notification's `data` that name the member it is about. */
    public const PERSON_KEYS = ['member_id', 'actor_id', 'caller_id'];

    public function __construct(
        private readonly HostCallPricingService $pricing,
        private readonly HostTermsService $hostTerms,
    ) {}

    public static function personId(?array $data): ?int
    {
        foreach (self::PERSON_KEYS as $key) {
            if (isset($data[$key]) && is_numeric($data[$key]) && (int) $data[$key] > 0) {
                return (int) $data[$key];
            }
        }

        return null;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>> cards keyed by member id, only for members the viewer may see
     */
    public function cards(User $viewer, array $ids): array
    {
        $viewer->loadMissing('profile');
        $ids = array_values(array_unique(array_filter($ids, fn (int $id): bool => $id > 0 && $id !== (int) $viewer->id)));
        if ($ids === [] || ! $this->mayBrowse($viewer)) {
            return [];
        }

        $blocked = DB::table('user_interactions')
            ->where('type', 'block')
            ->where(fn ($pair) => $pair
                ->where(fn ($q) => $q->where('user_id', $viewer->id)->whereIn('target_user_id', $ids))
                ->orWhere(fn ($q) => $q->whereIn('user_id', $ids)->where('target_user_id', $viewer->id)))
            ->get(['user_id', 'target_user_id'])
            ->flatMap(fn ($row): array => [(int) $row->user_id, (int) $row->target_user_id])
            ->unique()
            ->all();

        $people = User::query()->with(['profile', 'hostCallPlan'])->whereIn('id', $ids)->get();
        // Hosts who have not accepted the current Host Terms (one query): no chat or call is offered on their card.
        $locked = $this->hostTerms->lockedAmong($people->filter(fn (User $person): bool => $person->isGirlAccount())->modelKeys());

        $cards = [];
        foreach ($people as $person) {
            if (in_array((int) $person->id, $blocked, true) || ! $this->opensFor($viewer, $person)) {
                continue;
            }
            $cards[(int) $person->id] = $this->card($person, in_array((int) $person->id, $locked, true));
        }

        return $cards;
    }

    /** Same rules as HomeController::profile (status, verification, counterpart type, age, host plan). */
    private function opensFor(User $viewer, User $person): bool
    {
        $viewerType = $viewer->profile?->account_type;
        $profile = $person->profile;

        return $person->status === 'active'
            && $person->is_verified
            && in_array($viewerType, ['boy', 'girl'], true)
            && $profile?->account_type === ($viewerType === 'boy' ? 'girl' : 'boy')
            && (! $person->is_paid_host || $person->hostCallPlan !== null)
            && $person->meetsAgeRule();
    }

    private function mayBrowse(User $viewer): bool
    {
        return $viewer->status === 'active'
            && in_array($viewer->profile?->account_type, ['boy', 'girl'], true)
            && $viewer->meetsAgeRule();
    }

    /** @return array<string, mixed> */
    private function card(User $person, bool $hostTermsLocked = false): array
    {
        $profile = $person->profile;
        $plan = null;
        if ($person->is_paid_host) {
            try {
                $plan = $this->pricing->getHostPlan($person);
            } catch (Throwable) {
                $plan = null;
            }
        }

        return [
            'id' => (int) $person->id,
            'handle' => $person->handle(),
            'name' => $person->name,
            'age' => $person->displayAge(),
            'city' => $profile?->city ?? '',
            'bio' => $profile?->bio ?? '',
            'work' => $profile?->occupation ?? '',
            'interests' => $profile?->interests ?? [],
            'photo' => $person->profile_image_path ? route('api.website.home.profile-photo', ['user' => $person->id]) : null,
            'role' => $profile?->account_type,
            'online' => $profile?->account_type === 'boy' || (! $hostTermsLocked && $person->presence_status === 'online'),
            'verified' => true,
            'available_actions' => array_values(array_filter([
                ! $hostTermsLocked && $person->video_call_enabled ? 'video' : null,
                ! $hostTermsLocked && $person->audio_call_enabled ? 'audio' : null,
                ! $hostTermsLocked && $person->canChat() ? 'chat' : null,
            ])),
            'video_coins_per_minute' => $plan ? $this->pricing->getVideoRate($person) : 0,
            'audio_coins_per_minute' => $plan ? $this->pricing->getAudioRate($person) : 0,
            'host_call_plan' => $plan ? $this->pricing->toPublicSnapshot($plan) : null,
        ];
    }
}
