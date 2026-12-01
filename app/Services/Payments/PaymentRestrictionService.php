<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\AdminUser;
use App\Models\CoinPurchase;
use App\Models\PaymentRestriction;
use App\Models\User;
use App\Support\PaymentSecurityLog;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Temporary pauses on NEW coin orders for a member who trips a high-confidence fraud rule. A restriction is short,
 * configurable (`services.razorpay.fraud.*`), reversible by an admin and enforced only when an order is created: it never
 * blocks verify, webhooks, reconciliation or the crediting of an existing order, and never touches a balance or spending.
 *
 * Rules are evaluated when the member tries to create an order. After a restriction ends or is lifted, only events
 * that happen afterwards count again, so a lifted member is not immediately re-restricted by the same history.
 */
final class PaymentRestrictionService
{
    public const RULE_SIGNATURE = 'signature_failures';

    public const RULE_FAILED_PAYMENTS = 'failed_payments';

    public const RULE_ORDER_BURST = 'order_burst';

    /** Rule => defaults; the window is fixed per rule, the rest comes from `services.razorpay.fraud.<rule>.*`. */
    public const DEFAULTS = [
        self::RULE_SIGNATURE => ['enabled' => true, 'threshold' => 5, 'cooldown_minutes' => 60, 'window_minutes' => 60],
        self::RULE_FAILED_PAYMENTS => ['enabled' => false, 'threshold' => 8, 'cooldown_minutes' => 30, 'window_minutes' => 1440],
        self::RULE_ORDER_BURST => ['enabled' => true, 'threshold' => 15, 'cooldown_minutes' => 30, 'window_minutes' => 60],
    ];

    /** Restriction rule => the monitoring alert rule it raises (same window). */
    private const ALERT_RULES = [
        self::RULE_SIGNATURE => PaymentAnomalyService::RULE_SIGNATURE,
        self::RULE_FAILED_PAYMENTS => PaymentAnomalyService::RULE_FAILED_ORDERS,
        self::RULE_ORDER_BURST => PaymentAnomalyService::RULE_ORDERS,
    ];

    public function __construct(private readonly PaymentAnomalyService $monitor) {}

    /** @return array{enabled: bool, threshold: int, cooldown_minutes: int, window_minutes: int} */
    public static function settings(string $rule): array
    {
        $defaults = self::DEFAULTS[$rule];

        return [
            'enabled' => (bool) config('services.razorpay.fraud.'.$rule.'.enabled', $defaults['enabled']),
            'threshold' => max(1, (int) config('services.razorpay.fraud.'.$rule.'.threshold', $defaults['threshold'])),
            'cooldown_minutes' => max(1, (int) config('services.razorpay.fraud.'.$rule.'.cooldown_minutes', $defaults['cooldown_minutes'])),
            'window_minutes' => $defaults['window_minutes'],
        ];
    }

    /** Failure rows the signature rule needs to see (0 when the rule is off); the anomaly service bounds its writes by it. */
    public static function signatureThreshold(): int
    {
        $settings = self::settings(self::RULE_SIGNATURE);

        return $settings['enabled'] ? $settings['threshold'] : 0;
    }

    /**
     * Throw when the member may not create a new order right now.
     *
     * @throws PaymentsRestricted
     */
    public function assertCanCreateOrder(User $user): void
    {
        $restriction = $this->current($user);
        if ($restriction !== null) {
            throw new PaymentsRestricted(max(1, (int) now()->diffInSeconds($restriction->ends_at, false)));
        }
    }

    /** The active restriction, imposing one first when an enabled rule is at its threshold. */
    public function current(User $user): ?PaymentRestriction
    {
        $userId = (int) $user->getKey();
        $active = PaymentRestriction::query()->active()->where('user_id', $userId)->orderByDesc('ends_at')->first();
        if ($active !== null) {
            return $active;
        }

        foreach (array_keys(self::DEFAULTS) as $rule) {
            $settings = self::settings($rule);
            if (! $settings['enabled']) {
                continue;
            }
            $count = $this->observed($rule, $userId, $this->since($rule, $userId, $settings['window_minutes']));
            if ($count >= $settings['threshold']) {
                return $this->impose($userId, $rule, $count, $settings);
            }
        }

        return null;
    }

    /** Lift an active restriction. Returns false when it was not active (already ended or lifted). */
    public function lift(PaymentRestriction $restriction, AdminUser $admin, string $reason): bool
    {
        return DB::transaction(function () use ($restriction, $admin, $reason): bool {
            $locked = PaymentRestriction::query()->lockForUpdate()->find($restriction->getKey());
            if ($locked === null || $locked->lifted_at !== null || $locked->ends_at->lte(now())) {
                return false;
            }

            $locked->forceFill(['lifted_at' => now(), 'lifted_by_admin_id' => $admin->getKey(), 'lift_reason' => mb_substr($reason, 0, 1000)])->save();

            return true;
        });
    }

    /**
     * Events count from the later of the rule window and the end (or lift) of the member's latest restriction under ANY rule, so
     * lifting or finishing one pause never lets another rule fire at once from the very same history.
     */
    private function since(string $rule, int $userId, int $windowMinutes): CarbonInterface
    {
        $since = now()->subMinutes($windowMinutes);
        $recent = PaymentRestriction::query()->where('user_id', $userId)->where('ends_at', '>', $since)->get(['lifted_at', 'ends_at']);
        foreach ($recent as $restriction) {
            $ended = $restriction->lifted_at !== null && $restriction->lifted_at->lt($restriction->ends_at) ? $restriction->lifted_at : $restriction->ends_at;
            if ($ended->gt($since)) {
                $since = $ended;
            }
        }

        return $since;
    }

    private function observed(string $rule, int $userId, CarbonInterface $since): int
    {
        if ($rule === self::RULE_SIGNATURE) {
            return DB::table('payment_signature_failures')->where('user_id', $userId)->where('created_at', '>', $since)->count();
        }

        $orders = CoinPurchase::query()->where('provider', 'razorpay')->where('user_id', $userId)->where('created_at', '>', $since);

        return $rule === self::RULE_FAILED_PAYMENTS
            ? PaymentAnomalyService::onlyFailedOrders($orders)->count()
            : $orders->count();
    }

    /** @param array{enabled: bool, threshold: int, cooldown_minutes: int, window_minutes: int} $settings */
    private function impose(int $userId, string $rule, int $count, array $settings): PaymentRestriction
    {
        $alert = $this->monitor->raise($userId, self::ALERT_RULES[$rule], $count, $settings['window_minutes']);
        $restriction = PaymentRestriction::query()->create([
            'user_id' => $userId,
            'rule' => $rule,
            'reason' => $rule.': '.$count.' events, threshold '.$settings['threshold'],
            'starts_at' => now(),
            'ends_at' => now()->addMinutes($settings['cooldown_minutes']),
            'payment_alert_id' => $alert?->getKey(),
        ]);
        PaymentSecurityLog::warning('Coin order creation paused for a member.', ['user_id' => $userId, 'rule' => $rule, 'count' => $count, 'cooldown_minutes' => $settings['cooldown_minutes']]);

        return $restriction;
    }
}
