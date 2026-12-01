<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\CoinPurchase;
use App\Models\PaymentAlert;
use App\Support\PaymentSecurityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Fraud and anomaly monitoring for Razorpay coin purchases. Alerts only: nothing here blocks a member or a payment
 * (the order and verify throttles are the only limits). Thresholds come from `services.razorpay.alerts.*`.
 */
final class PaymentAnomalyService
{
    public const RULE_FAILED_ORDERS = 'failed_orders_24h';

    public const RULE_ORDERS = 'orders_1h';

    public const RULE_AMOUNT = 'credited_amount_24h';

    public const RULE_SIGNATURE = 'signature_failures_1h';

    /** Rule => [config key, default threshold, window in minutes]. */
    private const RULES = [
        self::RULE_FAILED_ORDERS => ['failed_orders_24h', 5, 1440],
        self::RULE_ORDERS => ['orders_1h', 10, 60],
        self::RULE_AMOUNT => ['amount_24h_minor', 1000000, 1440],
        self::RULE_SIGNATURE => ['signature_failures_1h', 3, 60],
    ];

    /** Record (and log) a checkout signature verification failure. Never affects the request. */
    public function signatureFailed(CoinPurchase $purchase): void
    {
        // Bounded writes: once a user has reached the rule's threshold this hour the alert is already certain, so
        // further failures add neither rows nor log lines (a member cannot grow the table or the log by retrying).
        if ($purchase->user_id !== null && ! $this->signatureFailureBudgetLeft((int) $purchase->user_id)) {
            return;
        }

        PaymentSecurityLog::warning('Checkout signature verification failed.', ['user_id' => $purchase->user_id, 'purchase_id' => $purchase->getKey()]);

        try {
            DB::table('payment_signature_failures')->insert([
                'user_id' => $purchase->user_id,
                'coin_purchase_id' => $purchase->getKey(),
                'created_at' => now(),
            ]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** Counts this failure in the user's hourly bucket; false once the bucket is past the signature threshold. */
    private function signatureFailureBudgetLeft(int $userId): bool
    {
        $threshold = max(1, (int) config('services.razorpay.alerts.signature_failures_1h', 3));
        $key = 'payments:signature-failures:'.$userId.':'.now()->format('YmdH');
        try {
            Cache::add($key, 0, now()->addHours(2));

            return (int) Cache::increment($key) <= $threshold;
        } catch (Throwable $exception) {
            report($exception);

            return true;
        }
    }

    /**
     * Evaluate every rule and record alerts. A user already alerted for a rule inside its window gets the existing
     * alert refreshed (no second log line). Returns the alerts that are new in this run.
     *
     * @return list<array{user_id: int, rule: string, count: int, window_minutes: int}>
     */
    public function detect(): array
    {
        $new = [];
        foreach (self::RULES as $rule => [, , $window]) {
            foreach ($this->offenders($rule) as $userId => $count) {
                if ($this->record($userId, $rule, $count, $window)) {
                    $new[] = ['user_id' => $userId, 'rule' => $rule, 'count' => $count, 'window_minutes' => $window];
                    PaymentSecurityLog::warning('Payment anomaly detected.', ['user_id' => $userId, 'rule' => $rule, 'count' => $count, 'window' => $window]);
                }
            }
        }

        // Monitoring data only: keep a week of signature failures and a month of alerts.
        DB::table('payment_signature_failures')->where('created_at', '<', now()->subDays(7))->delete();
        PaymentAlert::query()->where('last_seen_at', '<', now()->subDays(30))->delete();

        return $new;
    }

    /** @return array<int, int> user id => observed value, for users at or above the rule's threshold */
    private function offenders(string $rule): array
    {
        [$key, $default, $window] = self::RULES[$rule];
        $threshold = max(1, (int) config('services.razorpay.alerts.'.$key, $default));
        $since = now()->subMinutes($window);
        $purchases = CoinPurchase::query()->where('provider', 'razorpay')->whereNotNull('user_id');

        $rows = match ($rule) {
            self::RULE_FAILED_ORDERS => $purchases->where('created_at', '>=', $since)
                ->whereNotIn('status', CoinPurchase::CREDITED_STATUSES)
                ->where(fn (Builder $failed) => $failed->where('status', CoinPurchase::FAILED)->orWhere(fn (Builder $member) => $member->where('failure_source', 'member')->whereNotNull('failure_code')))
                ->selectRaw('user_id, COUNT(*) as total')->groupBy('user_id')->havingRaw('COUNT(*) >= ?', [$threshold])->pluck('total', 'user_id'),
            self::RULE_ORDERS => $purchases->where('created_at', '>=', $since)
                ->selectRaw('user_id, COUNT(*) as total')->groupBy('user_id')->havingRaw('COUNT(*) >= ?', [$threshold])->pluck('total', 'user_id'),
            self::RULE_AMOUNT => $purchases->whereIn('status', CoinPurchase::CREDITED_STATUSES)->where('paid_at', '>=', $since)
                ->selectRaw('user_id, SUM(amount_minor) as total')->groupBy('user_id')->havingRaw('SUM(amount_minor) >= ?', [$threshold])->pluck('total', 'user_id'),
            default => DB::table('payment_signature_failures')->whereNotNull('user_id')->where('created_at', '>=', $since)
                ->selectRaw('user_id, COUNT(*) as total')->groupBy('user_id')->havingRaw('COUNT(*) >= ?', [$threshold])->pluck('total', 'user_id'),
        };

        return $rows->map(static fn (mixed $value): int => (int) $value)->all();
    }

    /** @return bool True when a new alert was created, false when an open one was refreshed. */
    private function record(int $userId, string $rule, int $count, int $window): bool
    {
        $open = PaymentAlert::query()->where('user_id', $userId)->where('rule', $rule)
            ->where('last_seen_at', '>=', now()->subMinutes($window))->orderByDesc('id')->first();
        if ($open !== null) {
            $open->forceFill(['count' => max($count, $open->count), 'last_seen_at' => now()])->save();

            return false;
        }

        PaymentAlert::query()->create([
            'user_id' => $userId, 'rule' => $rule, 'count' => $count, 'window_minutes' => $window,
            'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);

        return true;
    }
}
