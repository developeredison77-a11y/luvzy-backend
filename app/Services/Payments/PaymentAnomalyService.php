<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Models\PaymentAlert;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Fraud\HostGiftAnomalyDetector;
use App\Support\PaymentSecurityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Fraud and anomaly monitoring for Razorpay coin purchases. Alerts only: nothing here blocks a member or a payment
 * (temporary order pauses are PaymentRestrictionService's job). The first four rules take thresholds from
 * `services.razorpay.alerts.*`; the later rules (recharge frequency, spend after a large credit, refunds and disputes,
 * admin adjustments) are individually switchable under `services.razorpay.fraud.<rule>.*`.
 */
final class PaymentAnomalyService
{
    public const RULE_FAILED_ORDERS = 'failed_orders_24h';

    public const RULE_ORDERS = 'orders_1h';

    public const RULE_AMOUNT = 'credited_amount_24h';

    public const RULE_SIGNATURE = 'signature_failures_1h';

    public const RULE_RECHARGE_FREQUENCY = 'recharge_frequency_24h';

    public const RULE_SPEND_AFTER_CREDIT = 'spend_after_large_credit';

    public const RULE_REFUNDS_DISPUTES = 'refunds_disputes_90d';

    public const RULE_ADMIN_VOLUME = 'admin_adjustment_volume';

    public const RULE_ADMIN_LARGE = 'admin_adjustment_large';

    /** Rule => [config key, default threshold, window in minutes]. */
    private const RULES = [
        self::RULE_FAILED_ORDERS => ['failed_orders_24h', 5, 1440],
        self::RULE_ORDERS => ['orders_1h', 10, 60],
        self::RULE_AMOUNT => ['amount_24h_minor', 1000000, 1440],
        self::RULE_SIGNATURE => ['signature_failures_1h', 3, 60],
    ];

    /** Rule => defaults of the later monitoring rules (`enabled` plus the rule's own knobs). */
    public const MONITORING_DEFAULTS = [
        self::RULE_RECHARGE_FREQUENCY => ['enabled' => true, 'threshold' => 6, 'window_minutes' => 1440],
        self::RULE_SPEND_AFTER_CREDIT => ['enabled' => true, 'large_credit_coins' => 5000, 'window_minutes' => 15, 'spend_percent' => 80],
        self::RULE_REFUNDS_DISPUTES => ['enabled' => true, 'threshold' => 3, 'window_minutes' => 129600],
        self::RULE_ADMIN_VOLUME => ['enabled' => true, 'threshold' => 10, 'window_minutes' => 1440],
        self::RULE_ADMIN_LARGE => ['enabled' => true, 'threshold_units' => 10000, 'window_minutes' => 1440],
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
        // Enough rows to reach both the alert threshold and the order-pause threshold.
        $threshold = max(1, (int) config('services.razorpay.alerts.signature_failures_1h', 3), PaymentRestrictionService::signatureThreshold());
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
     * @return list<array{user_id: int|null, rule: string, count: int, window_minutes: int, admin_user_id?: int}>
     */
    public function detect(): array
    {
        $new = [];
        foreach (self::RULES as $rule => [, , $window]) {
            foreach ($this->offenders($rule) as $userId => $count) {
                if ($this->record($userId, $rule, $count, $window)[1]) {
                    $new[] = ['user_id' => $userId, 'rule' => $rule, 'count' => $count, 'window_minutes' => $window];
                    PaymentSecurityLog::warning('Payment anomaly detected.', ['user_id' => $userId, 'rule' => $rule, 'count' => $count, 'window' => $window]);
                }
            }
        }

        foreach ($this->monitoringOffenders() as $found) {
            if ($this->record($found['user_id'], $found['rule'], $found['count'], $found['window'], $found['admin_user_id'], $found['coin_purchase_id'])[1]) {
                $new[] = ['user_id' => $found['user_id'], 'rule' => $found['rule'], 'count' => $found['count'], 'window_minutes' => $found['window']]
                    + ($found['admin_user_id'] === null ? [] : ['admin_user_id' => $found['admin_user_id']]);
                PaymentSecurityLog::warning('Payment anomaly detected.', ['user_id' => $found['user_id'], 'admin_user_id' => $found['admin_user_id'], 'rule' => $found['rule'], 'count' => $found['count'], 'window' => $found['window']]);
            }
        }

        // Monitoring data only: keep a week of signature failures and a month of alerts.
        DB::table('payment_signature_failures')->where('created_at', '<', now()->subDays(7))->delete();
        $this->pruneResolvedAlerts();

        return $new;
    }

    /**
     * Housekeeping for monitoring data: only RESOLVED alerts older than max(30 days, the rule's own window) are deleted. Open and
     * acknowledged alerts (including a pinned captured_after_expiry one) are never pruned, so nothing awaiting a person disappears.
     */
    private function pruneResolvedAlerts(): void
    {
        $windows = PaymentAlert::query()->where('status', PaymentAlert::RESOLVED)->distinct()->pluck('window_minutes');
        foreach ($windows as $window) {
            $cutoff = now()->subMinutes(max(30 * 1440, (int) $window));
            PaymentAlert::query()->where('status', PaymentAlert::RESOLVED)->where('window_minutes', $window)->where('last_seen_at', '<', $cutoff)->delete();
        }
    }

    /**
     * Raise (or refresh) an alert for a member on behalf of another service. Never throws: monitoring must not break a request.
     */
    public function raise(int $userId, string $rule, int $count, int $window): ?PaymentAlert
    {
        try {
            [$alert, $created] = $this->record($userId, $rule, $count, $window);
            if ($created) {
                PaymentSecurityLog::warning('Payment anomaly detected.', ['user_id' => $userId, 'rule' => $rule, 'count' => $count, 'window' => $window]);
            }

            return $alert;
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * The failed or member-cancelled orders of a purchases query (shared with PaymentRestrictionService).
     *
     * @param  Builder<CoinPurchase>  $purchases
     * @return Builder<CoinPurchase>
     */
    public static function onlyFailedOrders(Builder $purchases): Builder
    {
        return $purchases->whereNotIn('status', CoinPurchase::CREDITED_STATUSES)
            ->where(fn (Builder $failed) => $failed->where('status', CoinPurchase::FAILED)->orWhere(fn (Builder $member) => $member->where('failure_source', 'member')->whereNotNull('failure_code')));
    }

    /** @return array<int, int> user id => observed value, for users at or above the rule's threshold */
    private function offenders(string $rule): array
    {
        [$key, $default, $window] = self::RULES[$rule];
        $threshold = max(1, (int) config('services.razorpay.alerts.'.$key, $default));
        $since = now()->subMinutes($window);
        $purchases = CoinPurchase::query()->where('provider', 'razorpay')->whereNotNull('user_id');

        $rows = match ($rule) {
            self::RULE_FAILED_ORDERS => self::onlyFailedOrders($purchases->where('created_at', '>=', $since))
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

    private static function setting(string $rule, string $key): mixed
    {
        return config('services.razorpay.fraud.'.$rule.'.'.$key, self::MONITORING_DEFAULTS[$rule][$key]);
    }

    private static function ruleEnabled(string $rule): bool
    {
        return (bool) self::setting($rule, 'enabled');
    }

    /**
     * Findings of the later monitoring rules. Admin rules carry the acting administrator (and the member when one wallet is concerned).
     *
     * @return list<array{user_id: int|null, admin_user_id: int|null, coin_purchase_id: int|null, rule: string, count: int, window: int}>
     */
    private function monitoringOffenders(): array
    {
        $found = [];
        $push = static function (?int $userId, ?int $adminId, string $rule, int $count, ?int $purchaseId = null) use (&$found): void {
            $found[] = ['user_id' => $userId, 'admin_user_id' => $adminId, 'coin_purchase_id' => $purchaseId, 'rule' => $rule, 'count' => $count, 'window' => (int) self::setting($rule, 'window_minutes')];
        };

        if (self::ruleEnabled(self::RULE_RECHARGE_FREQUENCY)) {
            $threshold = max(1, (int) self::setting(self::RULE_RECHARGE_FREQUENCY, 'threshold'));
            $since = now()->subMinutes((int) self::setting(self::RULE_RECHARGE_FREQUENCY, 'window_minutes'));
            CoinPurchase::query()->where('provider', 'razorpay')->whereNotNull('user_id')->whereIn('status', CoinPurchase::CREDITED_STATUSES)->where('paid_at', '>=', $since)
                ->selectRaw('user_id, COUNT(*) as total')->groupBy('user_id')->havingRaw('COUNT(*) >= ?', [$threshold])->pluck('total', 'user_id')
                ->each(static fn ($total, $userId) => $push((int) $userId, null, self::RULE_RECHARGE_FREQUENCY, (int) $total));
        }

        if (self::ruleEnabled(self::RULE_REFUNDS_DISPUTES)) {
            $threshold = max(1, (int) self::setting(self::RULE_REFUNDS_DISPUTES, 'threshold'));
            $since = now()->subMinutes((int) self::setting(self::RULE_REFUNDS_DISPUTES, 'window_minutes'));
            // Counted by when the refund or dispute happened (a processed refund's row time, the dispute's own time), not by
            // the purchase's last update, which any later touch (a note, a sweep) would refresh.
            $refunded = CoinPurchaseRefund::query()->where('status', CoinPurchaseRefund::PROCESSED)->where('created_at', '>=', $since)->select('coin_purchase_id');
            // A refund made in the Razorpay Dashboard has no local refund row: it shows as the purchase's last_refund_at (set when
            // the refund is applied) and as the clawback debit it caused (absent when the whole clawback was a shortfall).
            $clawedBack = WalletLedgerEntry::query()->where('reference_type', 'coin_purchase_refund')->where('direction', 'debit')->where('created_at', '>=', $since)->select('reference_id');
            CoinPurchase::query()->where('provider', 'razorpay')->whereNotNull('user_id')
                ->where(fn (Builder $query) => $query->whereIn('id', $refunded)->orWhereIn('id', $clawedBack)->orWhere('last_refund_at', '>=', $since)->orWhere('disputed_at', '>=', $since))
                ->selectRaw('user_id, COUNT(*) as total')->groupBy('user_id')->havingRaw('COUNT(*) >= ?', [$threshold])->pluck('total', 'user_id')
                ->each(static fn ($total, $userId) => $push((int) $userId, null, self::RULE_REFUNDS_DISPUTES, (int) $total));
        }

        if (self::ruleEnabled(self::RULE_SPEND_AFTER_CREDIT)) {
            foreach ($this->spendAfterLargeCredit() as $case) {
                $push($case['user_id'], null, self::RULE_SPEND_AFTER_CREDIT, $case['spent'], $case['coin_purchase_id']);
            }
        }

        if (self::ruleEnabled(self::RULE_ADMIN_VOLUME)) {
            $threshold = max(1, (int) self::setting(self::RULE_ADMIN_VOLUME, 'threshold'));
            $since = now()->subMinutes((int) self::setting(self::RULE_ADMIN_VOLUME, 'window_minutes'));
            WalletLedgerEntry::query()->where('reference_type', 'admin_adjustment')->whereNotNull('admin_user_id')->where('created_at', '>=', $since)
                ->selectRaw('admin_user_id, COUNT(*) as total')->groupBy('admin_user_id')->havingRaw('COUNT(*) >= ?', [$threshold])->pluck('total', 'admin_user_id')
                ->each(static fn ($total, $adminId) => $push(null, (int) $adminId, self::RULE_ADMIN_VOLUME, (int) $total));
        }

        if (self::ruleEnabled(self::RULE_ADMIN_LARGE)) {
            $threshold = max(1, (int) self::setting(self::RULE_ADMIN_LARGE, 'threshold_units'));
            $since = now()->subMinutes((int) self::setting(self::RULE_ADMIN_LARGE, 'window_minutes'));
            $entries = WalletLedgerEntry::query()->where('reference_type', 'admin_adjustment')->whereNotNull('admin_user_id')->where('units', '>=', $threshold)->where('created_at', '>=', $since)
                ->orderByDesc('id')->limit(500)->get(['id', 'wallet_account_id', 'admin_user_id', 'units']);
            $owners = WalletAccount::query()->whereKey($entries->pluck('wallet_account_id')->unique()->all())->pluck('user_id', 'id');
            $largest = [];
            foreach ($entries as $entry) {
                $key = ((int) ($owners[$entry->wallet_account_id] ?? 0)).':'.$entry->admin_user_id;
                $largest[$key] = max($largest[$key] ?? 0, (int) $entry->units);
            }
            foreach ($largest as $key => $units) {
                [$userId, $adminId] = array_map('intval', explode(':', (string) $key));
                $push($userId > 0 ? $userId : null, $adminId, self::RULE_ADMIN_LARGE, $units);
            }
        }

        // Host gift velocity and concentration (alerts only; the alert's user is the host). Thresholds: config/fraud.php.
        foreach (app(HostGiftAnomalyDetector::class)->findings() as $gift) {
            $found[] = ['user_id' => $gift['user_id'], 'admin_user_id' => null, 'coin_purchase_id' => null, 'rule' => $gift['rule'], 'count' => $gift['count'], 'window' => $gift['window']];
        }

        return $found;
    }

    /**
     * Members who spent at least `spend_percent` of a large purchase credit within `window_minutes` of receiving it.
     * Refund clawbacks and admin adjustments are not spending.
     *
     * One entry per credit (keyed to its purchase), so a credit raises at most one alert however often the scan runs.
     *
     * @return list<array{user_id: int, coin_purchase_id: int|null, spent: int}>
     */
    private function spendAfterLargeCredit(): array
    {
        $large = max(1, (int) self::setting(self::RULE_SPEND_AFTER_CREDIT, 'large_credit_coins'));
        $minutes = max(1, (int) self::setting(self::RULE_SPEND_AFTER_CREDIT, 'window_minutes'));
        $percent = max(1, min(100, (int) self::setting(self::RULE_SPEND_AFTER_CREDIT, 'spend_percent')));

        $credits = WalletLedgerEntry::query()->where('direction', 'credit')->where('reference_type', 'coin_purchase')->where('units', '>=', $large)
            ->where('created_at', '>=', now()->subDay())->orderByDesc('id')->limit(500)->get(['id', 'wallet_account_id', 'units', 'created_at', 'reference_id']);
        $owners = WalletAccount::query()->whereKey($credits->pluck('wallet_account_id')->unique()->all())->pluck('user_id', 'id');

        $offenders = [];
        foreach ($credits as $credit) {
            $spent = (int) WalletLedgerEntry::query()->where('wallet_account_id', $credit->wallet_account_id)->where('direction', 'debit')
                ->where('id', '>', $credit->id)->where('created_at', '<=', $credit->created_at->addMinutes($minutes))
                ->whereNotIn('reference_type', ['coin_purchase_refund', 'admin_adjustment', 'referral_reward_reversal'])->sum('units');
            $userId = (int) ($owners[$credit->wallet_account_id] ?? 0);
            if ($userId > 0 && $spent * 100 >= (int) $credit->units * $percent) {
                $offenders[] = ['user_id' => $userId, 'coin_purchase_id' => ctype_digit((string) $credit->reference_id) ? (int) $credit->reference_id : null, 'spent' => $spent];
            }
        }

        return $offenders;
    }

    /**
     * An open or acknowledged alert inside its window is refreshed. A resolved alert stays resolved (no new alert) until
     * the situation gets worse than what was resolved, or its window has passed.
     *
     * @return array{0: PaymentAlert, 1: bool} The alert and whether it is new.
     */
    private function record(?int $userId, string $rule, int $count, int $window, ?int $adminId = null, ?int $purchaseId = null): array
    {
        if ($purchaseId !== null) {
            // Keyed to one purchase credit: at most one alert per credit for ever (not per scan window), and a resolved one stays resolved.
            $existing = PaymentAlert::query()->where('rule', $rule)->where('coin_purchase_id', $purchaseId)->orderByDesc('id')->first();
            if ($existing !== null) {
                if ($existing->status !== PaymentAlert::RESOLVED) {
                    $existing->forceFill(['count' => max($count, $existing->count), 'last_seen_at' => now()])->save();
                }

                return [$existing, false];
            }
        }

        $latest = PaymentAlert::query()->where('rule', $rule)
            ->when($userId === null, fn (Builder $query) => $query->whereNull('user_id'), fn (Builder $query) => $query->where('user_id', $userId))
            ->when($adminId === null, fn (Builder $query) => $query->whereNull('admin_user_id'), fn (Builder $query) => $query->where('admin_user_id', $adminId))
            ->where('last_seen_at', '>=', now()->subMinutes($window))->orderByDesc('id')->first();
        if ($latest !== null) {
            if ($latest->status !== PaymentAlert::RESOLVED) {
                $latest->forceFill(['count' => max($count, $latest->count), 'last_seen_at' => now()])->save();

                return [$latest, false];
            }
            if ($count <= $latest->count) {
                return [$latest, false];
            }
        }

        return [PaymentAlert::query()->create([
            'user_id' => $userId, 'admin_user_id' => $adminId, 'coin_purchase_id' => $purchaseId, 'rule' => $rule, 'count' => $count, 'window_minutes' => $window,
            'status' => PaymentAlert::OPEN, 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]), true];
    }
}
