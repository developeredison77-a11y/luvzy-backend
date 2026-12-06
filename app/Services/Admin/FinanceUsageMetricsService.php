<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\CallSession;
use App\Models\CoinPurchase;
use App\Models\WalletLedgerEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Aggregates over the stored purchase, call and wallet-ledger records for the dashboard and Coin Economy pages.
 * All amounts are integer minor units (paise) or whole coins. Bounds are UTC instants (null = all time).
 *
 * Deliberately NOT derived here (still unavailable): Razorpay settlement/fee/tax reconciliation, Agora provider
 * invoices, payout execution, recognized revenue and profit.
 */
final class FinanceUsageMetricsService
{
    /**
     * Paid purchases by `paid_at`. Refunds are the cumulative refunded amount of purchases paid in the range.
     *
     * @return array<string, mixed>
     */
    public function payments(?Carbon $from, ?Carbon $to): array
    {
        $paid = CoinPurchase::query()->whereIn('status', CoinPurchase::CREDITED_STATUSES)
            ->when($from, fn (Builder $query, Carbon $bound) => $query->where('paid_at', '>=', $bound))
            ->when($to, fn (Builder $query, Carbon $bound) => $query->where('paid_at', '<=', $bound));

        $byCurrency = (clone $paid)->selectRaw('currency, COUNT(*) as purchases, SUM(amount_minor) as gross_minor, SUM(refunded_minor) as refunded_minor, SUM(total_coins) as coins_sold, SUM(coins_clawed_back) as coins_clawed_back, SUM(clawback_shortfall) as clawback_shortfall')
            ->groupBy('currency')->orderBy('currency')->get()
            ->map(static fn ($row): array => [
                'currency' => (string) $row->currency,
                'purchases' => (int) $row->purchases,
                'grossMinor' => (int) $row->gross_minor,
                'refundedMinor' => (int) $row->refunded_minor,
                'coinsSold' => (int) $row->coins_sold,
            ])->values();

        $totals = (clone $paid)->selectRaw('COUNT(*) as purchases, COALESCE(SUM(total_coins), 0) as coins_sold, COALESCE(SUM(coins_clawed_back), 0) as coins_clawed_back, COALESCE(SUM(clawback_shortfall), 0) as clawback_shortfall')->first();

        return [
            'purchases' => (int) ($totals->purchases ?? 0),
            'coinsSold' => (int) ($totals->coins_sold ?? 0),
            'coinsClawedBack' => (int) ($totals->coins_clawed_back ?? 0),
            'clawbackShortfall' => (int) ($totals->clawback_shortfall ?? 0),
            'refundedPurchases' => (int) (clone $paid)->where('refunded_minor', '>', 0)->count(),
            'byCurrency' => $byCurrency,
        ];
    }

    /**
     * Call sessions by creation time.
     *
     * @return array<string, mixed>
     */
    public function calls(?Carbon $from, ?Carbon $to): array
    {
        $calls = CallSession::query()
            ->when($from, fn (Builder $query, Carbon $bound) => $query->where('created_at', '>=', $bound))
            ->when($to, fn (Builder $query, Carbon $bound) => $query->where('created_at', '<=', $bound));

        $statuses = (clone $calls)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status')
            ->map(static fn ($count): int => (int) $count)->all();
        $totals = (clone $calls)->selectRaw('COALESCE(SUM(billed_minutes), 0) as minutes, COALESCE(SUM(coins_charged), 0) as coins, COALESCE(SUM(host_earnings_paise), 0) as earnings')->first();
        $types = (clone $calls)->selectRaw('type, COUNT(*) as total')->groupBy('type')->pluck('total', 'type')
            ->map(static fn ($count): int => (int) $count)->all();

        return [
            'total' => (int) array_sum($statuses),
            'statuses' => $statuses,
            'types' => $types,
            'billedMinutes' => (int) ($totals->minutes ?? 0),
            'coinsCharged' => (int) ($totals->coins ?? 0),
            'hostEarningsPaise' => (int) ($totals->earnings ?? 0),
        ];
    }

    /**
     * Wallet-ledger usage by posting time: coins consumed per product and host earnings accrued.
     *
     * @return array<string, int>
     */
    public function ledgerUsage(?Carbon $from, ?Carbon $to): array
    {
        $totals = WalletLedgerEntry::query()
            ->whereIn('reference_type', ['call_minute', 'chat_message_allowance', 'call_minute_earning', 'chat_extension_earning', 'call_gift', 'call_gift_earning'])
            ->when($from, fn (Builder $query, Carbon $bound) => $query->where('created_at', '>=', $bound))
            ->when($to, fn (Builder $query, Carbon $bound) => $query->where('created_at', '<=', $bound))
            ->selectRaw('reference_type, SUM(units) as units')->groupBy('reference_type')->pluck('units', 'reference_type');

        $reversals = DB::table('call_minute_reversals')
            ->when($from, fn ($query, Carbon $bound) => $query->where('created_at', '>=', $bound))
            ->when($to, fn ($query, Carbon $bound) => $query->where('created_at', '<=', $bound))
            ->selectRaw('COALESCE(SUM(coins), 0) as coins, COALESCE(SUM(host_paise), 0) as earnings')->first();
        $callEarnings = (int) ($totals['call_minute_earning'] ?? 0) - (int) $reversals->earnings;

        return [
            'coinsConsumedByCalls' => (int) ($totals['call_minute'] ?? 0) - (int) $reversals->coins,
            'coinsConsumedByGifts' => (int) ($totals['call_gift'] ?? 0),
            'coinsConsumedByChat' => (int) ($totals['chat_message_allowance'] ?? 0),
            'hostEarningsFromCallsPaise' => $callEarnings,
            'hostEarningsFromChatPaise' => (int) ($totals['chat_extension_earning'] ?? 0),
            'hostEarningsFromGiftsPaise' => (int) ($totals['call_gift_earning'] ?? 0),
            'hostEarningsAccruedPaise' => $callEarnings + (int) ($totals['chat_extension_earning'] ?? 0) + (int) ($totals['call_gift_earning'] ?? 0),
        ];
    }
}
