<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\NotificationAutomaticSetting;
use App\Models\NotificationTemplate;
use App\Models\User;
use App\Models\UserNotificationOverride;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * One policy for the twelve automatic notification types. Essential types (AutomaticNotificationKeys::ESSENTIAL, the incoming-call alert)
 * are always allowed and skip every step below. Evaluation order for the rest:
 *  1. master switch off: deny (absolute);
 *  2. template soft-deleted or disabled: deny (absolute); a template that was never seeded counts as enabled for everyone;
 *  3. a per-user override decides (a disabled one denies; an enabled one skips the audience check);
 *  4. otherwise boys/girls: the global flag AND the template flag must both be on;
 *  5. the member's own `notifications_enabled` switch off: deny.
 *
 * The master switch lives in its own column, so it never changes any per-type or per-audience flag.
 * Settings and templates are cached for 60 s; the models flush the cache on save and delete, and admin
 * code that updates through the query builder must call flush().
 */
final class AutomaticNotificationPolicy
{
    private const TTL_SECONDS = 60;

    private const SETTINGS_CACHE_KEY = 'notifications:automatic:settings';

    private const TEMPLATE_CACHE_PREFIX = 'notifications:automatic:template:';

    public static function flush(): void
    {
        Cache::forget(self::SETTINGS_CACHE_KEY);
        foreach (AutomaticNotificationKeys::all() as $key) {
            Cache::forget(self::TEMPLATE_CACHE_PREFIX.$key);
        }
    }

    public function decide(User|int $user, string $key): PolicyDecision
    {
        if (AutomaticNotificationKeys::isEssential($key)) {
            return PolicyDecision::allow();
        }

        $settings = $this->settings();
        if (! $settings['master']) {
            return PolicyDecision::deny(PolicyDecision::MASTER_OFF);
        }

        $template = $this->template($key);
        if (! $template['enabled']) {
            return PolicyDecision::deny(PolicyDecision::TYPE_OFF);
        }

        $userId = $user instanceof User ? (int) $user->getKey() : $user;
        $override = UserNotificationOverride::query()->where('user_id', $userId)->where('template_key', $key)->value('enabled');
        if ($override !== null) {
            if (! (bool) $override) {
                return PolicyDecision::deny(PolicyDecision::USER_OVERRIDE);
            }
        } else {
            $audience = $this->audienceAllows($this->accountType($user), $settings, $template);
            if (! $audience) {
                return PolicyDecision::deny(PolicyDecision::AUDIENCE_OFF);
            }
        }

        if (! MemberNotificationService::wantsNotifications($userId)) {
            return PolicyDecision::deny(PolicyDecision::USER_OPTED_OUT);
        }

        return PolicyDecision::allow();
    }

    /**
     * The member-independent part of decide() for a bulk send (master switch, template, global and template audience flags
     * for `boy` or `girl`). Per-member rules (own switch, per-user override) are applied by the bulk query itself.
     */
    public function decideBulk(string $key, string $accountType): PolicyDecision
    {
        if (AutomaticNotificationKeys::isEssential($key)) {
            return PolicyDecision::allow();
        }

        $settings = $this->settings();
        if (! $settings['master']) {
            return PolicyDecision::deny(PolicyDecision::MASTER_OFF);
        }
        $template = $this->template($key);
        if (! $template['enabled']) {
            return PolicyDecision::deny(PolicyDecision::TYPE_OFF);
        }

        return $this->audienceAllows($accountType, $settings, $template) ? PolicyDecision::allow() : PolicyDecision::deny(PolicyDecision::AUDIENCE_OFF);
    }

    /**
     * Effective setting of every automatic type for one member (admin user view).
     *
     * @return array<string, array{allowed: bool, reason: ?string, override: ?bool}>
     */
    public function effectiveFor(User $user): array
    {
        $overrides = UserNotificationOverride::query()->where('user_id', $user->getKey())->pluck('enabled', 'template_key');
        $result = [];
        foreach (AutomaticNotificationKeys::all() as $key) {
            $decision = $this->decide($user, $key);
            $override = $overrides->has($key) ? (bool) $overrides->get($key) : null;
            $result[$key] = ['allowed' => $decision->allowed, 'reason' => $decision->reason, 'override' => $override];
        }

        return $result;
    }

    /**
     * @param  array{master: bool, boys: bool, girls: bool}  $settings
     * @param  array{exists: bool, enabled: bool, boys: bool, girls: bool}  $template
     */
    private function audienceAllows(string $accountType, array $settings, array $template): bool
    {
        return match ($accountType) {
            'boy' => $settings['boys'] && $template['boys'],
            'girl' => $settings['girls'] && $template['girls'],
            default => true,
        };
    }

    private function accountType(User|int $user): string
    {
        if ($user instanceof User && $user->relationLoaded('profile')) {
            return mb_strtolower(trim((string) $user->profile?->account_type));
        }
        $id = $user instanceof User ? $user->getKey() : $user;

        return mb_strtolower(trim((string) DB::table('user_profiles')->where('user_id', $id)->value('account_type')));
    }

    /** @return array{master: bool, boys: bool, girls: bool} */
    private function settings(): array
    {
        return Cache::remember(self::SETTINGS_CACHE_KEY, self::TTL_SECONDS, static function (): array {
            $row = NotificationAutomaticSetting::current();

            return ['master' => (bool) $row->master_enabled, 'boys' => (bool) $row->boys_enabled, 'girls' => (bool) $row->girls_enabled];
        });
    }

    /** @return array{exists: bool, enabled: bool, boys: bool, girls: bool} */
    private function template(string $key): array
    {
        return Cache::remember(self::TEMPLATE_CACHE_PREFIX.$key, self::TTL_SECONDS, static function () use ($key): array {
            $row = NotificationTemplate::withTrashed()->where('key', $key)->automatic()->first();
            if ($row === null) {
                // Never seeded: every type behaves as enabled for everyone (the admin controls need a row to switch anything off).
                return ['exists' => false, 'enabled' => true, 'boys' => true, 'girls' => true];
            }

            return [
                'exists' => true,
                'enabled' => ! $row->trashed() && $row->enabled,
                'boys' => $row->boys_enabled,
                'girls' => $row->girls_enabled,
            ];
        });
    }
}
