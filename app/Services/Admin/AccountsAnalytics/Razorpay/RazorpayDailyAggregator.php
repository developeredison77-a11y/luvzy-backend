<?php

declare(strict_types=1);

namespace App\Services\Admin\AccountsAnalytics\Razorpay;

/**
 * Turns one IST day of Razorpay payments, refunds and settlements into snapshot metrics. Pure: no I/O, integers only
 * (paise and counts). Nothing per payment is kept, only the totals.
 *
 * Metric keys:
 *  payments.captured_count|captured_paise|failed_count|attempted_count (captured + failed)|fee_paise|tax_paise|fee_known_count|amount_refunded_paise
 *  payments.status.{status}, payments.method.{method}.count|paise (paise = captured amount)
 *  refunds.{pending|processed|failed}.count|paise
 *  settlements.count|paise|fees_paise|tax_paise, settlements.status.{status}
 * Razorpay's `fee` already includes GST (`tax`), so tax is reported separately and never added on top.
 */
final class RazorpayDailyAggregator
{
    public const REFUND_STATUSES = ['pending', 'processed', 'failed'];

    /**
     * @param  list<array<string, mixed>>  $payments
     * @param  list<array<string, mixed>>  $refunds
     * @param  list<array<string, mixed>>  $settlements
     * @param  int|null  $fromUnix  Only items created in [fromUnix, toUnix] are counted (the IST day bucket), whatever the API returned.
     * @return array<string, array{value: int, unit: string}>
     */
    public function aggregate(array $payments, array $refunds, array $settlements, string $currency, ?int $fromUnix = null, ?int $toUnix = null): array
    {
        $m = [
            'payments.captured_count' => 0, 'payments.captured_paise' => 0, 'payments.failed_count' => 0, 'payments.attempted_count' => 0,
            'payments.fee_paise' => 0, 'payments.tax_paise' => 0, 'payments.fee_known_count' => 0, 'payments.amount_refunded_paise' => 0,
            'settlements.count' => 0, 'settlements.paise' => 0, 'settlements.fees_paise' => 0, 'settlements.tax_paise' => 0,
        ];
        foreach (self::REFUND_STATUSES as $status) {
            $m["refunds.{$status}.count"] = 0;
            $m["refunds.{$status}.paise"] = 0;
        }

        foreach ($payments as $payment) {
            if (! $this->inWindow($payment, $fromUnix, $toUnix) || $this->currencyOf($payment, $currency) !== $currency) {
                continue;
            }
            $status = $this->token($payment['status'] ?? null, 'unknown');
            $amount = $this->int($payment['amount'] ?? 0) ?? 0;
            $captured = ($payment['captured'] ?? false) === true || in_array($status, ['captured', 'refunded'], true);
            $method = $this->token($payment['method'] ?? null, 'unknown');

            $this->add($m, "payments.status.{$status}", 1);
            $this->add($m, "payments.method.{$method}.count", 1);
            $this->add($m, 'payments.amount_refunded_paise', $this->int($payment['amount_refunded'] ?? 0) ?? 0);

            if ($captured) {
                $m['payments.captured_count']++;
                $m['payments.captured_paise'] += $amount;
                $this->add($m, "payments.method.{$method}.paise", $amount);
                $fee = $this->int($payment['fee'] ?? null);
                if ($fee !== null) {
                    $m['payments.fee_known_count']++;
                    $m['payments.fee_paise'] += $fee;
                    $m['payments.tax_paise'] += $this->int($payment['tax'] ?? 0) ?? 0;
                }
            } elseif ($status === 'failed') {
                $m['payments.failed_count']++;
            }
        }
        $m['payments.attempted_count'] = $m['payments.captured_count'] + $m['payments.failed_count'];

        foreach ($refunds as $refund) {
            if (! $this->inWindow($refund, $fromUnix, $toUnix) || $this->currencyOf($refund, $currency) !== $currency) {
                continue;
            }
            $status = $this->token($refund['status'] ?? null, 'unknown');
            if (! in_array($status, self::REFUND_STATUSES, true)) {
                continue;
            }
            $m["refunds.{$status}.count"]++;
            $m["refunds.{$status}.paise"] += $this->int($refund['amount'] ?? 0) ?? 0;
        }

        foreach ($settlements as $settlement) {
            if (! $this->inWindow($settlement, $fromUnix, $toUnix)) {
                continue;
            }
            $m['settlements.count']++;
            $m['settlements.paise'] += $this->int($settlement['amount'] ?? 0) ?? 0;
            $m['settlements.fees_paise'] += $this->int($settlement['fees'] ?? 0) ?? 0;
            $m['settlements.tax_paise'] += $this->int($settlement['tax'] ?? 0) ?? 0;
            $this->add($m, 'settlements.status.'.$this->token($settlement['status'] ?? null, 'unknown'), 1);
        }

        ksort($m);

        $out = [];
        foreach ($m as $key => $value) {
            $out[$key] = ['value' => $value, 'unit' => str_ends_with($key, '_paise') || str_ends_with($key, '.paise') ? 'paise' : 'count'];
        }

        return $out;
    }

    /** @param  array<string, int>  $m */
    private function add(array &$m, string $key, int $by): void
    {
        $m[$key] = ($m[$key] ?? 0) + $by;
    }

    /** @param  array<string, mixed>  $item */
    private function inWindow(array $item, ?int $fromUnix, ?int $toUnix): bool
    {
        if ($fromUnix === null || $toUnix === null) {
            return true;
        }
        $at = $this->int($item['created_at'] ?? null);

        return $at !== null && $at >= $fromUnix && $at <= $toUnix;
    }

    /** @param  array<string, mixed>  $item */
    private function currencyOf(array $item, string $default): string
    {
        $currency = $item['currency'] ?? null;

        return is_string($currency) && $currency !== '' ? strtoupper($currency) : $default;
    }

    private function int(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) || (is_float($value) && floor($value) === $value) ? (int) $value : null;
    }

    /** A lower-case [a-z0-9_] token that is safe inside a snapshot metric key. */
    private function token(mixed $value, string $fallback): string
    {
        $token = is_string($value) ? trim(preg_replace('/[^a-z0-9_]+/', '_', strtolower($value)) ?? '', '_') : '';

        return $token === '' ? $fallback : substr($token, 0, 30);
    }
}
