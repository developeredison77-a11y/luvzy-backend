<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics\Razorpay;

use App\Models\AdminUser;
use App\Models\CoinPurchase;
use App\Models\User;
use App\Services\Admin\AccountsAnalytics\Support\Period;
use App\Services\Admin\AccountsAnalytics\Support\ProviderNotConfigured;
use App\Services\Admin\AccountsAnalytics\Support\ProviderSyncException;
use App\Services\Admin\PhoneMask;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The live payment table. Payments are read from the Razorpay API (GET only), reduced to masked rows and cached for a few
 * minutes; filtering and paging happen in PHP on the cached rows. Raw email and phone never leave this class.
 */
final class RazorpayTransactionsService
{
    public const STATUSES = ['created', 'authorized', 'captured', 'refunded', 'failed'];

    public const METHODS = ['card', 'netbanking', 'wallet', 'emi', 'upi', 'other'];

    public function __construct(private readonly RazorpayAnalyticsClient $client) {}

    public static function maxDays(): int
    {
        return max(1, (int) config('accounts_analytics.razorpay.transactions_max_days', 31));
    }

    public static function cap(): int
    {
        return max(1, (int) config('accounts_analytics.razorpay.transactions_cap', 1000));
    }

    /**
     * @param  array<string, mixed>  $filters  status, method, min_amount, max_amount, search, page, per_page
     * @return array<string, mixed>
     *
     * @throws ProviderSyncException
     */
    public function page(Period $period, array $filters, AdminUser $admin): array
    {
        $payload = $this->load($period);

        $rows = array_values(array_filter($payload['rows'], fn (array $row): bool => $this->matches($row, $filters)));
        $perPage = in_array((int) ($filters['per_page'] ?? 25), [25, 50, 100], true) ? (int) ($filters['per_page'] ?? 25) : 25;
        $total = count($rows);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, (int) ($filters['page'] ?? 1)), $lastPage);
        $slice = array_slice($rows, ($page - 1) * $perPage, $perPage);

        $joins = $this->joins($slice, $admin);
        $data = array_map(function (array $row) use ($joins): array {
            $join = $joins[$row['id']] ?? null;
            unset($row['createdUnix']);

            return $row + ['customer' => $join['customer'] ?? null, 'localPurchase' => $join['localPurchase'] ?? null];
        }, $slice);

        return [
            'data' => $data,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
                'from' => $total === 0 ? null : ($page - 1) * $perPage + 1,
                'to' => $total === 0 ? null : ($page - 1) * $perPage + count($slice),
            ],
            'source' => 'razorpay_api',
            'mode' => $payload['mode'],
            'fetchedAt' => $payload['fetchedAt'],
            'cachedUntil' => CarbonImmutable::parse($payload['fetchedAt'])->addSeconds($this->ttl())->toIso8601String(),
            'truncated' => $payload['truncated'],
            'cap' => self::cap(),
            'range' => ['from' => $period->fromDate(), 'to' => $period->toDate(), 'timezone' => Period::TIMEZONE],
        ];
    }

    /**
     * Every cached (masked) row of the period, newest first. Used by the CSV export too.
     *
     * @return array{rows: list<array<string, mixed>>, truncated: bool, fetchedAt: string, mode: string}
     *
     * @throws ProviderSyncException
     */
    public function load(Period $period): array
    {
        if ($period->days() > self::maxDays()) {
            throw new ProviderSyncException('range_too_large', 'Transactions can be loaded for at most '.self::maxDays().' days at a time.');
        }
        $issues = $this->client->configurationIssues();
        $mode = $this->client->mode();
        if ($issues !== [] || $mode === null) {
            throw new ProviderNotConfigured('Razorpay is not configured.');
        }

        $key = 'accounts-analytics:rzp-tx:'.$mode.':'.$period->fromDate().':'.$period->toDate();

        /** @var array{rows: list<array<string, mixed>>, truncated: bool, fetchedAt: string, mode: string}|null $cached */
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        // A cache miss goes to Razorpay. One fetch per key at a time (the others wait and then hit the cache), and a global
        // cap of live fetches per minute across all admins, so a burst of different ranges cannot flood the API.
        try {
            /** @var array{rows: list<array<string, mixed>>, truncated: bool, fetchedAt: string, mode: string} */
            return Cache::lock('aa:rzp-tx:'.$key, $this->lockSeconds())->block(20, function () use ($key, $period, $mode): array {
                $cached = Cache::get($key);
                if (is_array($cached)) {
                    return $cached;
                }
                $limiterKey = 'aa:rzp-tx-live';
                $limit = max(1, (int) config('accounts_analytics.razorpay.transactions_live_per_minute', 20));
                if (RateLimiter::tooManyAttempts($limiterKey, $limit)) {
                    throw new ProviderSyncException('rate_limited', 'Too many live Razorpay requests right now. Try again in a minute.', true, RateLimiter::availableIn($limiterKey));
                }
                RateLimiter::hit($limiterKey, 60);

                $fresh = $this->fetch($period, $mode);
                Cache::put($key, $fresh, $this->ttl());

                return $fresh;
            });
        } catch (LockTimeoutException) {
            throw new ProviderSyncException('rate_limited', 'Razorpay transactions are being loaded by another request. Try again shortly.', true, 5);
        }
    }

    /** Lock lifetime: the worst-case fetch (every page at the HTTP timeout) plus a margin, so the lock outlives the fetch. */
    private function lockSeconds(): int
    {
        $pages = (int) ceil(self::cap() / RazorpayAnalyticsClient::PAGE_SIZE);

        return $pages * max(1, (int) config('accounts_analytics.http_timeout', 10)) + 10;
    }

    private function ttl(): int
    {
        return max(1, (int) config('accounts_analytics.razorpay.transactions_cache_seconds', 300));
    }

    /** @return array{rows: list<array<string, mixed>>, truncated: bool, fetchedAt: string, mode: string} */
    private function fetch(Period $period, string $mode): array
    {
        $cap = self::cap();
        $from = $period->from->timestamp;
        $to = $period->to->timestamp;
        $rows = [];
        $skip = 0;
        $truncated = false;
        $currency = $this->client->currency();

        while (true) {
            $want = min(RazorpayAnalyticsClient::PAGE_SIZE, $cap - count($rows));
            $items = $this->client->listPayments($from, $to, $skip, $want);
            foreach ($items as $item) {
                $rows[] = $this->slim($item, $currency);
            }
            if (count($items) < $want) {
                break;
            }
            $skip += count($items);
            if (count($rows) >= $cap) {
                // The last page was full, so Razorpay may hold more payments than the cap allows.
                $truncated = true;
                break;
            }
        }
        if (count($rows) > $cap) {
            $rows = array_slice($rows, 0, $cap);
            $truncated = true;
        }
        usort($rows, static fn (array $a, array $b): int => $b['createdUnix'] <=> $a['createdUnix']);

        return ['rows' => $rows, 'truncated' => $truncated, 'fetchedAt' => now()->toIso8601String(), 'mode' => $mode];
    }

    /**
     * Keeps only what the table shows, with email and phone masked. The raw payment is dropped here.
     *
     * @param  array<string, mixed>  $payment
     * @return array<string, mixed>
     */
    private function slim(array $payment, string $fallbackCurrency): array
    {
        $status = strtolower(is_string($payment['status'] ?? null) ? $payment['status'] : 'unknown');
        $method = is_string($payment['method'] ?? null) && $payment['method'] !== '' ? strtolower($payment['method']) : null;
        $amount = $this->int($payment['amount'] ?? 0) ?? 0;
        $refunded = $this->int($payment['amount_refunded'] ?? 0) ?? 0;
        $createdUnix = $this->int($payment['created_at'] ?? null) ?? 0;
        $refundStatus = is_string($payment['refund_status'] ?? null) ? strtolower($payment['refund_status']) : null;

        return [
            'id' => (string) ($payment['id'] ?? ''),
            'orderId' => is_string($payment['order_id'] ?? null) && $payment['order_id'] !== '' ? $payment['order_id'] : null,
            'createdAt' => CarbonImmutable::createFromTimestampUTC($createdUnix)->toIso8601String(),
            'createdUnix' => $createdUnix,
            'amountPaise' => $amount,
            'currency' => is_string($payment['currency'] ?? null) && $payment['currency'] !== '' ? strtoupper($payment['currency']) : $fallbackCurrency,
            'status' => $status,
            'method' => $method,
            'captured' => ($payment['captured'] ?? false) === true || in_array($status, ['captured', 'refunded'], true),
            'amountRefundedPaise' => $refunded,
            'refundStatus' => in_array($refundStatus, ['partial', 'full'], true) ? $refundStatus : ($refunded > 0 ? ($refunded >= $amount ? 'full' : 'partial') : null),
            'feePaise' => $this->int($payment['fee'] ?? null),
            'taxPaise' => $this->int($payment['tax'] ?? null),
            'errorCode' => $this->text($payment['error_code'] ?? null, 80),
            'errorDescription' => $this->text($payment['error_description'] ?? null, 200),
            'emailMasked' => $this->maskEmail($payment['email'] ?? null),
            'contactMasked' => PhoneMask::mask(is_string($payment['contact'] ?? null) ? $payment['contact'] : null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $filters
     */
    private function matches(array $row, array $filters): bool
    {
        $status = $filters['status'] ?? null;
        if (is_string($status) && $status !== '' && $row['status'] !== $status) {
            return false;
        }
        $method = $filters['method'] ?? null;
        if (is_string($method) && $method !== '') {
            $rowMethod = $row['method'] ?? null;
            $matches = $method === 'other' ? ($rowMethod === null || ! in_array($rowMethod, self::METHODS, true)) : $rowMethod === $method;
            if (! $matches) {
                return false;
            }
        }
        $min = $filters['min_amount'] ?? null;
        if ($min !== null && $min !== '' && $row['amountPaise'] < (int) $min) {
            return false;
        }
        $max = $filters['max_amount'] ?? null;
        if ($max !== null && $max !== '' && $row['amountPaise'] > (int) $max) {
            return false;
        }
        $search = $filters['search'] ?? null;
        if (is_string($search) && $search !== '') {
            $needle = strtolower($search);
            if (! str_starts_with(strtolower($row['id']), $needle) && ! str_starts_with(strtolower((string) ($row['orderId'] ?? '')), $needle)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The member and local purchase behind each payment, for the visible page only. Names need `users.view`, the purchase
     * id needs `payments.view`.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, array{customer: array<string, mixed>|null, localPurchase: array<string, mixed>|null}>
     */
    private function joins(array $rows, AdminUser $admin): array
    {
        $canUsers = $admin->hasPermission('users.view');
        $canPurchases = $admin->hasPermission('payments.view');
        $ids = array_values(array_filter(array_column($rows, 'id')));
        if ($ids === [] || (! $canUsers && ! $canPurchases)) {
            return [];
        }

        $purchases = CoinPurchase::query()->whereIn('provider_payment_id', $ids)->get(['id', 'user_id', 'status', 'provider_payment_id']);
        $users = $canUsers
            ? User::query()->whereIn('id', $purchases->pluck('user_id')->unique()->all())->get(['id', 'name', 'public_id'])->keyBy('id')
            : collect();

        $joins = [];
        foreach ($purchases as $purchase) {
            $user = $users->get($purchase->user_id);
            $joins[(string) $purchase->provider_payment_id] = [
                'customer' => $user === null ? null : ['userId' => (int) $user->id, 'name' => (string) $user->name, 'publicId' => $user->public_id === null ? null : (string) $user->public_id],
                'localPurchase' => $canPurchases ? ['id' => (int) $purchase->id, 'status' => (string) $purchase->status] : null,
            ];
        }

        return $joins;
    }

    private function maskEmail(mixed $email): ?string
    {
        if (! is_string($email) || ! str_contains($email, '@')) {
            return null;
        }
        [$local, $domain] = explode('@', trim($email), 2);
        if ($local === '' || $domain === '') {
            return null;
        }

        return mb_substr($local, 0, 1).'***@'.$domain;
    }

    private function text(mixed $value, int $max): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return mb_substr(trim(strip_tags($value)), 0, $max);
    }

    private function int(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) ? (int) $value : null;
    }
}
