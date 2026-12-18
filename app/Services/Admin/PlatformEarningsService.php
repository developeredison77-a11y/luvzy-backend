<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\CoinRevenueSettingRevision;
use App\Models\WalletLedgerEntry;
use App\Services\Wallet\RevenueShareCalculator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Platform-level earnings from paid chats and calls, in integer paise, for the admin dashboard.
 *
 *   totalPaise   = gross INR value of the coins members spent (RevenueShareCalculator: coins x coin value, per charge)
 *   hostPaise    = host shares actually credited to host earnings wallets for those charges
 *   companyPaise = totalPaise - hostPaise (LUVZY's share, before any gateway, Agora, tax or other cost)
 *
 * Source: the wallet ledger by posting time. Each paid minute / chat pack is one coin debit; its gross is priced with
 * the same coin value the host share was (calls: the value snapshotted on the call; chat packs: the value in force when
 * the pack opened, snapshotted on its grant; older grants without one use the value in force at the debit). Spending is not reversed by refunds or chargebacks, so these are
 * gross of them: a refund claws the member's coins back and a chargeback holds the host's payout, but neither removes
 * the charge or the credited host share from this ledger.
 */
final class PlatformEarningsService
{
    private const CALL_DEBIT = 'call_minute';

    private const GIFT_DEBIT = 'call_gift';

    private const CHAT_DEBIT = 'chat_message_allowance';

    private const HOST_CREDITS = ['call_minute_earning', 'chat_extension_earning', 'call_gift_earning'];

    public function __construct(private readonly RevenueShareCalculator $revenue) {}

    /** @return array{totalPaise: int, hostPaise: int, companyPaise: int} Bounds are UTC instants (null = all time). */
    public function summary(?Carbon $from, ?Carbon $to): array
    {
        $total = $this->callGrossPaise($from, $to) + $this->callGrossPaise($from, $to, self::GIFT_DEBIT) + $this->chatGrossPaise($from, $to);
        $reversals = DB::table('call_minute_reversals')->join('call_sessions', 'call_sessions.id', '=', 'call_minute_reversals.call_session_id')
            ->when($from, fn ($query, Carbon $bound) => $query->where('call_minute_reversals.created_at', '>=', $bound))
            ->when($to, fn ($query, Carbon $bound) => $query->where('call_minute_reversals.created_at', '<=', $bound))
            ->selectRaw('call_minute_reversals.coins as coins, call_sessions.coin_value_micro_inr as coin_value, COUNT(*) as reversal_count, SUM(call_minute_reversals.host_paise) as host_paise')
            ->groupBy('call_minute_reversals.coins', 'call_sessions.coin_value_micro_inr')
            ->get();
        $host = (int) $this->ledger($from, $to)->where('direction', 'credit')->whereIn('reference_type', self::HOST_CREDITS)->sum('units');
        foreach ($reversals as $reversal) {
            $host -= (int) $reversal->host_paise;
            if ($reversal->coin_value !== null) {
                $total -= (int) $reversal->reversal_count * $this->priced((int) $reversal->coins, (int) $reversal->coin_value);
            }
        }

        return ['totalPaise' => $total, 'hostPaise' => $host, 'companyPaise' => $total - $host];
    }

    /** Every paid call minute (and in-call gift) is priced with the coin value snapshotted on its call. */
    private function callGrossPaise(?Carbon $from, ?Carbon $to, string $debitType = self::CALL_DEBIT): int
    {
        $rows = $this->ledger($from, $to)
            ->where('wallet_ledger_entries.direction', 'debit')
            ->where('wallet_ledger_entries.reference_type', $debitType)
            ->join('call_sessions', 'call_sessions.id', '=', 'wallet_ledger_entries.reference_id')
            ->whereNotNull('call_sessions.coin_value_micro_inr')
            ->selectRaw('wallet_ledger_entries.units as coins, call_sessions.coin_value_micro_inr as coin_value, COUNT(*) as charges')
            ->groupBy('wallet_ledger_entries.units', 'call_sessions.coin_value_micro_inr')
            ->get();

        $gross = 0;
        foreach ($rows as $row) {
            $gross += (int) $row->charges * $this->revenue->split((int) $row->coins, '0', (int) $row->coin_value)->grossPaise;
        }

        return $gross;
    }

    /**
     * Chat packs are priced with the coin value snapshotted on the grant when the pack opened (the same value the host
     * share uses). Grants without a snapshot fall back to the value in force when the pack was debited.
     */
    private function chatGrossPaise(?Carbon $from, ?Carbon $to): int
    {
        $snapshotPath = 'grants.plan_snapshot->coin_value_micro_inr';
        $gross = 0;

        // Packs with a snapshot: aggregated in SQL per (coins, snapshotted coin value). The JSON selector compiles
        // portably (MySQL, SQLite, Postgres).
        $snapshotted = $this->chatDebits($from, $to)->whereNotNull($snapshotPath)
            ->select(['wallet_ledger_entries.units as coins', $snapshotPath.' as snapshot_value'])->selectRaw('COUNT(*) as charges')
            ->groupBy('wallet_ledger_entries.units', $snapshotPath)->get();
        foreach ($snapshotted as $row) {
            $value = (int) $row->snapshot_value;
            if ($value > 0) {
                $gross += (int) $row->charges * $this->priced((int) $row->coins, $value);
            }
        }

        // Packs without a snapshot: priced with the coin value in force when each pack was debited.
        $changes = CoinRevenueSettingRevision::query()->where('setting_key', 'coin.inr_per_coin')
            ->orderBy('effective_from')->pluck('effective_from')->map(static fn ($at): Carbon => Carbon::instance($at))
            ->unique(static fn (Carbon $at): string => $at->toIso8601String())->values();

        // Periods in which one coin value applied: [start, end), priced with the value in force at the period's start.
        $periods = [[null, $changes->first(), $changes->isEmpty() ? $this->revenue->coinValueMicroInr() : $this->revenue->coinValueMicroInr($changes->first()->copy()->subSecond())]];
        foreach ($changes as $index => $change) {
            $periods[] = [$change, $changes->get($index + 1), $this->revenue->coinValueMicroInr($change)];
        }

        foreach ($periods as [$start, $end, $coinValue]) {
            $rows = $this->chatDebits($from, $to)->whereNull($snapshotPath)
                ->when($start, fn ($query, Carbon $bound) => $query->where('wallet_ledger_entries.created_at', '>=', $bound))
                ->when($end, fn ($query, Carbon $bound) => $query->where('wallet_ledger_entries.created_at', '<', $bound))
                ->selectRaw('wallet_ledger_entries.units as coins, COUNT(*) as charges')->groupBy('wallet_ledger_entries.units')->get();
            foreach ($rows as $row) {
                $gross += (int) $row->charges * $this->priced((int) $row->coins, $coinValue);
            }
        }

        return $gross;
    }

    /** @return Builder<WalletLedgerEntry> Chat pack debits in range, left-joined to the grant they paid for. */
    private function chatDebits(?Carbon $from, ?Carbon $to): Builder
    {
        return $this->ledger($from, $to)
            ->where('wallet_ledger_entries.direction', 'debit')->where('wallet_ledger_entries.reference_type', self::CHAT_DEBIT)
            ->leftJoin('chat_message_allowance_grants as grants', 'grants.id', '=', 'wallet_ledger_entries.reference_id');
    }

    private function priced(int $coins, int $coinValueMicroInr): int
    {
        return $this->revenue->split($coins, '0', $coinValueMicroInr)->grossPaise;
    }

    /** @return Builder<WalletLedgerEntry> */
    private function ledger(?Carbon $from, ?Carbon $to): Builder
    {
        return WalletLedgerEntry::query()
            ->when($from, fn (Builder $query, Carbon $bound) => $query->where('wallet_ledger_entries.created_at', '>=', $bound))
            ->when($to, fn (Builder $query, Carbon $bound) => $query->where('wallet_ledger_entries.created_at', '<=', $bound));
    }
}
