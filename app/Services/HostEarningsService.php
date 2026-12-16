<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class HostEarningsService
{
    public const REPORTING_TIMEZONE = 'Asia/Kolkata';

    /** Earnings-wallet reference types that are interaction earnings (finalized when credited). */
    public const CALL_EARNING = 'call_minute_earning';

    public const CHAT_EARNING = 'chat_extension_earning';

    public const GIFT_EARNING = 'call_gift_earning';

    public const ADJUSTMENT = 'admin_adjustment';

    public function eligibleHost(User $user): User
    {
        $host = User::query()->with('profile')->find($user->getKey());
        abort_unless(
            $host?->is_paid_host === true
                && $host->status === 'active'
                && strtolower(trim((string) $host->profile?->account_type)) === 'girl',
            403,
        );

        return $host;
    }

    /** @var array<int|string, WalletAccount|null> Wallet per host, read once per service instance (one request). */
    private array $earningsWallets = [];

    /** Read-only paths only: a caller that changes the balance must read the wallet itself (locked) or use a fresh instance. */
    public function earningsWallet(User $host): ?WalletAccount
    {
        $key = $host->getKey();
        if (! array_key_exists($key, $this->earningsWallets)) {
            $this->earningsWallets[$key] = WalletAccount::query()->where('user_id', $key)
                ->where('asset_type', 'earnings')->where('unit_code', 'INR_PAISE')
                ->where('is_active', true)->first();
        }

        return $this->earningsWallets[$key];
    }

    public function balanceRupees(?int $paise): ?string
    {
        if ($paise === null) {
            return null;
        }

        $absolute = abs($paise);

        return ($paise < 0 ? '-' : '').intdiv($absolute, 100).'.'.str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Return timestamp bounds stored by Laravel in UTC for a local reporting day range. */
    public function utcBounds(string $from, string $to): array
    {
        $start = Carbon::parse($from, self::REPORTING_TIMEZONE)->startOfDay()->utc();
        $end = Carbon::parse($to, self::REPORTING_TIMEZONE)->endOfDay()->utc();

        return [$start, $end];
    }

    /** Ledger entries of the host's earnings wallet restricted to interaction earnings (calls, chat extensions and call gifts). */
    public function interactionEntries(User $host): Builder
    {
        $wallet = $this->earningsWallet($host);

        return WalletLedgerEntry::query()
            ->where('wallet_account_id', $wallet?->getKey() ?? 0)
            ->whereIn('reference_type', [self::CALL_EARNING, self::CHAT_EARNING, self::GIFT_EARNING]);
    }

    /**
     * Net interaction earnings in paise (credits minus clawbacks) within [from, to), or lifetime when both are null.
     * Bounds must be UTC instants, which is how ledger timestamps are stored.
     */
    public function interactionPaise(User $host, ?Carbon $from = null, ?Carbon $to = null): int
    {
        $query = $this->interactionEntries($host)
            ->when($from, fn (Builder $builder, Carbon $start) => $builder->where('created_at', '>=', $start))
            ->when($to, fn (Builder $builder, Carbon $end) => $builder->where('created_at', '<', $end));

        $gross = (int) $query->selectRaw("COALESCE(SUM(CASE WHEN direction = 'credit' THEN units ELSE -units END), 0) as total")->value('total');
        $reversed = (int) DB::table('call_minute_reversals')->where('host_user_id', $host->getKey())
            ->when($from, fn ($builder, Carbon $start) => $builder->where('created_at', '>=', $start))
            ->when($to, fn ($builder, Carbon $end) => $builder->where('created_at', '<', $end))->sum('host_paise');

        return $gross - $reversed;
    }

    /**
     * Net interaction earnings per local (Asia/Kolkata) calendar date for the inclusive local date range.
     *
     * @return array<string,int> date (Y-m-d) => paise
     */
    public function dailyInteractionPaise(User $host, Carbon $fromLocalDay, Carbon $toLocalDay): array
    {
        $start = $fromLocalDay->copy()->startOfDay()->utc();
        $end = $toLocalDay->copy()->endOfDay()->utc();
        $totals = [];

        $entries = $this->interactionEntries($host)
            ->where('created_at', '>=', $start)->where('created_at', '<=', $end)
            ->toBase()->select(['created_at', 'direction', 'units'])->cursor();
        foreach ($entries as $entry) {
            $date = Carbon::parse($entry->created_at, 'UTC')->setTimezone(self::REPORTING_TIMEZONE)->toDateString();
            $totals[$date] = ($totals[$date] ?? 0) + ($entry->direction === 'credit' ? (int) $entry->units : -(int) $entry->units);
        }

        $reversals = DB::table('call_minute_reversals')->where('host_user_id', $host->getKey())
            ->where('created_at', '>=', $start)->where('created_at', '<=', $end)->get(['created_at', 'host_paise']);
        foreach ($reversals as $reversal) {
            $date = Carbon::parse($reversal->created_at, 'UTC')->setTimezone(self::REPORTING_TIMEZONE)->toDateString();
            $totals[$date] = ($totals[$date] ?? 0) - (int) $reversal->host_paise;
        }

        return $totals;
    }

    /** Percentage change versus the previous period, or null when there is no previous amount to compare with. */
    public function growthPercentage(int $current, int $previous): ?float
    {
        return $previous > 0 ? round((($current - $previous) / $previous) * 100, 1) : null;
    }
}
