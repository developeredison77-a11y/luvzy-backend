<?php

declare(strict_types=1);

namespace App\Services\Fraud;

use App\Models\CallGift;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Read-only velocity and concentration signals on what members pay a host (F5): gifts, call minutes and chat packs. Returns findings only; the alerts are
 * written (and deduplicated per host, rule and window) by PaymentAnomalyService. Nothing here blocks a gift or a host.
 * Gifts come from `call_gifts`; call-minute and chat-pack earnings come from the host's earnings ledger credits paired with
 * the paying member (call: the caller; chat pack: the conversation's member), the coins being what the member was charged
 * (the call's per-minute rate, the grant's coins_charged). Refunded call minutes are not netted out: these are review signals.
 * The short paid calls rule counts a host's answered billable calls of at most `max_seconds` in 24 hours (including the ones the
 * short call refund returned to the caller): an alert signal only, it never blocks a host or a call.
 * Thresholds: `config/fraud.php` > host_gift_alerts.
 */
final class HostGiftAnomalyDetector
{
    public const RULE_PAIR_COINS = 'pair_coins_24h';

    public const RULE_SINGLE_PAYER_SHARE = 'host_single_payer_share_7d';

    public const RULE_NEW_PAYER = 'new_payer_to_host';

    public const RULE_EARNINGS_SPIKE = 'host_earnings_spike';

    public const RULE_SHORT_PAID_CALLS = 'host_short_paid_calls_24h';

    public const RULES = [self::RULE_PAIR_COINS, self::RULE_SINGLE_PAYER_SHARE, self::RULE_NEW_PAYER, self::RULE_EARNINGS_SPIKE, self::RULE_SHORT_PAID_CALLS];

    /** @return list<array{user_id: int, rule: string, count: int, window: int}> user_id is the host */
    public function findings(): array
    {
        $found = [];
        foreach ([self::RULE_PAIR_COINS => 'pairCoins', self::RULE_SINGLE_PAYER_SHARE => 'singlePayerShare', self::RULE_NEW_PAYER => 'newPayer', self::RULE_EARNINGS_SPIKE => 'earningsSpike', self::RULE_SHORT_PAID_CALLS => 'shortPaidCalls'] as $rule => $method) {
            if (! (bool) $this->setting($rule, 'enabled')) {
                continue;
            }
            $window = (int) $this->setting($rule, 'window_minutes');
            foreach ($this->{$method}() as $hostId => $count) {
                $found[] = ['user_id' => (int) $hostId, 'rule' => $rule, 'count' => (int) $count, 'window' => $window];
            }
        }

        return $found;
    }

    private function setting(string $rule, string $key): mixed
    {
        return config('fraud.host_gift_alerts.'.$rule.'.'.$key);
    }

    /** @return array<int, int> host id => the largest coins one payer sent her in 24 hours */
    private function pairCoins(): array
    {
        $threshold = max(1, (int) $this->setting(self::RULE_PAIR_COINS, 'threshold'));
        $hosts = [];
        foreach ($this->pairTotals(now()->subDay()) as $hostId => $payers) {
            $largest = max($payers);
            if ($largest['coins'] >= $threshold) {
                $hosts[$hostId] = $largest['coins'];
            }
        }

        return $hosts;
    }

    /** @return array<int, int> host id => the top payer's percent (or the top two payers' combined percent) of her 7-day coins */
    private function singlePayerShare(): array
    {
        $minTotal = max(1, (int) $this->setting(self::RULE_SINGLE_PAYER_SHARE, 'min_total_coins'));
        $percent = max(1, min(100, (int) $this->setting(self::RULE_SINGLE_PAYER_SHARE, 'share_percent')));
        $topTwoConfigured = $this->setting(self::RULE_SINGLE_PAYER_SHARE, 'top_two_share_percent');
        // Off when the setting is absent (config/fraud.php sets 95 by default).
        $topTwoPercent = $topTwoConfigured === null ? null : max(1, min(100, (int) $topTwoConfigured));

        $hosts = [];
        foreach ($this->pairTotals(now()->subDays(7)) as $hostId => $payers) {
            $total = array_sum(array_column($payers, 'coins'));
            if ($total < $minTotal) {
                continue;
            }
            $coins = array_column($payers, 'coins');
            rsort($coins);
            $top = $coins[0] * 100;
            $topTwo = ($coins[0] + ($coins[1] ?? 0)) * 100;
            $single = $top >= $total * $percent;
            // The top two together catch a split between two accounts; with a single payer both are the same fact.
            $double = $topTwoPercent !== null && count($coins) > 1 && $topTwo >= $total * $topTwoPercent;
            if ($single || $double) {
                $hosts[$hostId] = intdiv(max($single ? $top : 0, $double ? $topTwo : 0), $total);
            }
        }

        return $hosts;
    }

    /** @return array<int, int> host id => the largest coins one new payer sent her in 24 hours */
    private function newPayer(): array
    {
        $threshold = max(1, (int) $this->setting(self::RULE_NEW_PAYER, 'threshold'));
        $ageDays = max(1, (int) $this->setting(self::RULE_NEW_PAYER, 'account_age_days'));
        $since = now()->subDay();

        $rows = [];
        foreach ($this->pairTotals($since) as $hostId => $payers) {
            foreach ($payers as $payerId => $row) {
                if ($row['coins'] >= $threshold) {
                    $rows[] = ['host' => $hostId, 'payer' => $payerId, 'coins' => $row['coins']];
                }
            }
        }
        if ($rows === []) {
            return [];
        }

        $young = User::query()->whereIn('id', array_values(array_unique(array_column($rows, 'payer'))))->where('created_at', '>=', now()->subDays($ageDays))->pluck('id')->flip();
        $hosts = [];
        foreach ($rows as $row) {
            if (! isset($young[$row['payer']])) {
                continue;
            }
            // "New to this host": no payment from this payer to this host before the 24-hour window.
            if (! $this->paidBefore($row['host'], $row['payer'], $since)) {
                $hosts[$row['host']] = max($hosts[$row['host']] ?? 0, $row['coins']);
            }
        }

        return $hosts;
    }

    /** @return array<int, int> host id => her last-24-hour earnings from gifts, call minutes and chat packs in rupees */
    private function earningsSpike(): array
    {
        $minPaise = max(1, (int) $this->setting(self::RULE_EARNINGS_SPIKE, 'min_paise'));
        $multiplier = max(1, (int) $this->setting(self::RULE_EARNINGS_SPIKE, 'multiplier'));
        $now = now();
        $dayAgo = $now->copy()->subDay();

        $current = [];
        foreach ($this->pairTotals($dayAgo) as $hostId => $payers) {
            $current[$hostId] = array_sum(array_column($payers, 'paise'));
        }
        $current = array_filter($current, static fn (int $paise): bool => $paise >= $minPaise);
        if ($current === []) {
            return [];
        }
        $before = [];
        foreach ($this->pairTotals($now->copy()->subDays(8), $dayAgo, array_keys($current)) as $hostId => $payers) {
            $before[$hostId] = array_sum(array_column($payers, 'paise'));
        }

        $hosts = [];
        foreach ($current as $hostId => $paise) {
            $dailyAverage = (int) ($before[$hostId] ?? 0) / 7;
            if ($paise >= $multiplier * $dailyAverage) {
                $hosts[(int) $hostId] = intdiv($paise, 100);
            }
        }

        return $hosts;
    }

    /** @return array<int, int> host id => her answered billable calls of at most `max_seconds` that started in the last 24 hours */
    private function shortPaidCalls(): array
    {
        $threshold = max(1, (int) $this->setting(self::RULE_SHORT_PAID_CALLS, 'threshold'));
        $maxSeconds = max(0, (int) $this->setting(self::RULE_SHORT_PAID_CALLS, 'max_seconds'));
        // SQLite julianday() is a float: round to milliseconds so a call of exactly max_seconds is not lost to drift.
        $seconds = DB::connection()->getDriverName() === 'sqlite'
            ? 'ROUND((julianday(ended_at) - julianday(answered_at)) * 86400.0, 3)'
            : '(TIMESTAMPDIFF(MICROSECOND, answered_at, ended_at) / 1000000)';

        return DB::table('call_sessions')
            ->where('is_billable', true)->whereNotNull('callee_id')->whereNotNull('answered_at')->whereNotNull('ended_at')
            ->where('created_at', '>=', now()->subDay())
            ->whereRaw($seconds.' <= ?', [$maxSeconds])
            ->selectRaw('callee_id as host, COUNT(*) as total')->groupBy('callee_id')->havingRaw('COUNT(*) >= ?', [$threshold])
            ->get()->mapWithKeys(static fn (object $row): array => [(int) $row->host => (int) $row->total])->all();
    }

    /**
     * Coins paid and host paise earned per host and payer in [$from, $to): gifts plus call-minute and chat-pack earnings.
     *
     * @param  list<int>|null  $hostIds  limit to these hosts
     * @return array<int, array<int, array{coins: int, paise: int}>> host id => payer id => totals
     */
    private function pairTotals(CarbonInterface $from, ?CarbonInterface $to = null, ?array $hostIds = null): array
    {
        $totals = [];
        $add = static function (int $host, int $payer, int $coins, int $paise) use (&$totals): void {
            $totals[$host][$payer] = [
                'coins' => ($totals[$host][$payer]['coins'] ?? 0) + $coins,
                'paise' => ($totals[$host][$payer]['paise'] ?? 0) + $paise,
            ];
        };

        $gifts = DB::table('call_gifts')->whereNotNull('recipient_user_id')->whereNotNull('sender_user_id')->where('created_at', '>=', $from)
            ->when($to !== null, fn ($query) => $query->where('created_at', '<', $to))
            ->when($hostIds !== null, fn ($query) => $query->whereIn('recipient_user_id', $hostIds))
            ->selectRaw('recipient_user_id as host, sender_user_id as payer, SUM(coins) as coins, SUM(host_paise) as paise')->groupBy('recipient_user_id', 'sender_user_id')->get();
        foreach ($gifts as $row) {
            $add((int) $row->host, (int) $row->payer, (int) $row->coins, (int) $row->paise);
        }

        $earnings = fn (string $type) => DB::table('wallet_ledger_entries as e')
            ->join('wallet_accounts as w', 'w.id', '=', 'e.wallet_account_id')
            ->where('w.asset_type', 'earnings')->whereNotNull('w.user_id')->where('e.direction', 'credit')->where('e.reference_type', $type)->where('e.created_at', '>=', $from)
            ->when($to !== null, fn ($query) => $query->where('e.created_at', '<', $to))
            ->when($hostIds !== null, fn ($query) => $query->whereIn('w.user_id', $hostIds));
        $calls = $earnings('call_minute_earning')->join('call_sessions as c', 'c.id', '=', 'e.reference_id')
            ->selectRaw('w.user_id as host, c.caller_id as payer, SUM(c.rate_coins_per_minute) as coins, SUM(e.units) as paise')->groupBy('w.user_id', 'c.caller_id')->get();
        foreach ($calls as $row) {
            $add((int) $row->host, (int) $row->payer, (int) $row->coins, (int) $row->paise);
        }
        $chats = $earnings('chat_extension_earning')->join('chat_message_allowance_grants as g', 'g.id', '=', 'e.reference_id')
            ->join('chat_conversations as v', 'v.id', '=', 'g.conversation_id')
            ->selectRaw('w.user_id as host, v.boy_user_id as payer, SUM(g.coins_charged) as coins, SUM(e.units) as paise')->groupBy('w.user_id', 'v.boy_user_id')->get();
        foreach ($chats as $row) {
            $add((int) $row->host, (int) $row->payer, (int) $row->coins, (int) $row->paise);
        }

        return $totals;
    }

    /** True when this payer paid this host (a gift, a call minute or a chat pack) before $before. */
    private function paidBefore(int $hostId, int $payerId, CarbonInterface $before): bool
    {
        if (CallGift::query()->where('recipient_user_id', $hostId)->where('sender_user_id', $payerId)->where('created_at', '<', $before)->exists()) {
            return true;
        }
        $earnings = fn (string $type) => DB::table('wallet_ledger_entries as e')->join('wallet_accounts as w', 'w.id', '=', 'e.wallet_account_id')
            ->where('w.user_id', $hostId)->where('w.asset_type', 'earnings')->where('e.direction', 'credit')->where('e.reference_type', $type)->where('e.created_at', '<', $before);
        if ($earnings('call_minute_earning')->join('call_sessions as c', 'c.id', '=', 'e.reference_id')->where('c.caller_id', $payerId)->exists()) {
            return true;
        }

        return $earnings('chat_extension_earning')->join('chat_message_allowance_grants as g', 'g.id', '=', 'e.reference_id')
            ->join('chat_conversations as v', 'v.id', '=', 'g.conversation_id')->where('v.boy_user_id', $payerId)->exists();
    }
}
