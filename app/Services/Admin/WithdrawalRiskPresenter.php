<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\HostPayoutAccount;
use App\Models\PaymentAlert;
use App\Models\ReferralReward;
use App\Models\WithdrawalPayoutDetails;
use App\Models\WithdrawalRequest;
use App\Services\HostWithdrawalService;
use App\Services\Referrals\ReferralEarningsHoldService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Funding-risk panel for a host's withdrawal review: who paid the earnings that are still in her balance (or requested),
 * how risky each payer looks, and the flags an administrator must acknowledge before approving. It shows kinds, ids and
 * counts only (never a signal value or hash). Also compares a withdrawal's payout snapshot with the current payout account.
 *
 * Window: earning credits (call minutes, call gifts, chat extensions; never a refunded call minute, a withdrawal release or a
 * manual adjustment credit, which only move money around; a manual debit counts down) are walked back from the newest until
 * they add up to what is still at risk (her balance plus her open requests), at most 90 days. Splitting, cancelling and
 * re-requesting a withdrawal therefore cannot move older payers out of view.
 * Payer-level link, refund/dispute and open-alert flags are checked for every payer in the window (a payer's share does not
 * matter, so a bad payer cannot hide among many small ones); only the age-based flags keep share thresholds, plus an
 * aggregate flag for the share of accounts younger than 7 days. The cost is bounded: at most MAX_PAYERS payers, a capped
 * ledger walk for the reward-coin attribution, and a `partial` marker and a `review_partial` flag when a bound was hit.
 */
final class WithdrawalRiskPresenter
{
    /** Longest window, and the window when nothing is at risk and the host has no completed withdrawal yet. */
    private const DEFAULT_DAYS = 90;

    /** Ledger reference types of money a payer paid this host. Nothing else counts as funding. */
    private const CALL_EARNING_TYPES = ['call_minute_earning', 'call_gift_earning'];

    private const CHAT_EARNING_TYPE = 'chat_extension_earning';

    /** An alert still counts as a flag once acknowledged; only a resolved one is cleared. */
    private const ALERT_STATUSES = [PaymentAlert::OPEN, PaymentAlert::ACKNOWLEDGED];

    private const TOP = 5;

    private const REWARD_DAYS = 90;

    /** Age-based payer flags only count for a payer that funded at least this share of the earnings. */
    private const MIN_SHARE_PERCENT = 10.0;

    private const NEW_ACCOUNT_DAYS = 7;

    private const RECENT_PURCHASE_DAYS = 7;

    private const RECENT_PURCHASE_MIN_SHARE_PERCENT = 30.0;

    private const NEW_ACCOUNT_MIN_SHARE_PERCENT = 20.0;

    /** Together, payers younger than a week funding this share of the window is itself a flag. */
    private const YOUNG_PAYERS_AGGREGATE_PERCENT = 30.0;

    /** Payers evaluated for the flags, the largest first; more than this marks the panel partial. */
    private const MAX_PAYERS = 1000;

    private const CHUNK = 200;

    /** Earnings credits read per step and steps at most, when walking the window back. */
    private const CREDIT_CHUNK = 500;

    private const CREDIT_STEPS = 20;

    /** Ledger entries of the referrer's coin wallet the reward-coin attribution may walk, and rewards it may walk per panel. */
    private const WALK_ENTRIES = 5000;

    private const WALK_REWARDS = 20;

    /** One flag code is listed per payer up to this many payers, then summarised. */
    private const FLAGS_PER_CODE = 10;

    /** Human wording of each flag code (shown to the administrator). */
    private const FLAG_TEXT = [
        'payer_open_alert' => 'has an open payment alert',
        'payer_new_account' => 'has a new account',
        'payer_recent_purchase' => 'funded most of this with a very recent coin purchase',
        'payer_refund_history' => 'has refunded or disputed coin purchases',
        'payer_linked_to_host' => 'shares a device, network or contact with this host',
        'payer_referral_reward_coins' => 'paid this host with referral reward coins',
        'payers_new_accounts' => 'Payers with accounts younger than a week funded a large share of this host\'s earnings',
        'host_open_alert' => 'This host has an open payment alert',
        'host_shared_payout_account' => 'This host shares a payout account with other hosts',
        'review_partial' => 'The funding review was cut short by a size limit, so some payers were not checked. Review this host\'s payers by hand',
    ];

    /** @var array<string, array<string, mixed>> */
    private array $memo = [];

    /** Instance limits (default to the constants); a test lowers them to reach the partial paths cheaply. */
    private int $maxPayers = self::MAX_PAYERS;

    private int $walkRewards = self::WALK_REWARDS;

    private int $walkEntries = self::WALK_ENTRIES;

    /**
     * $full false is the cheap form for lists: no reward-coin attribution (no ledger walks). Cached per host for this object.
     *
     * @return array{
     *     sinceAt: string, sinceLastPayout: bool, windowDays: int, totalPaise: int, partial: bool, flagsHash: string,
     *     host: array{openAlerts: list<string>, sharedPayoutHostIds: list<int>},
     *     flags: list<array{code: string, payerUserId: int|null, text: string, hashDetail?: string}>,
     *     payers: list<array<string, mixed>>
     * }
     */
    public function panel(int $hostId, bool $full = true): array
    {
        return $this->memo[$hostId.'|'.(int) $full] ??= $this->buildPanel($hostId, $full);
    }

    /**
     * Stable hash of the warnings an administrator saw: the approval must be made on the same warnings. Each flag counts by its
     * code, payer id and `hashDetail` (stable facts only: alert rule names, shared host ids, link kinds, ids behind a summary flag).
     * The wording is never hashed (it carries numbers and percentages that move while the host keeps earning).
     */
    public static function flagsHash(array $flags): string
    {
        $keys = array_values(array_unique(array_map(static fn (array $flag): string => $flag['code'].'|'.($flag['payerUserId'] ?? '-').'|'.($flag['hashDetail'] ?? ''), $flags)));
        sort($keys);

        return hash('sha256', implode("\n", $keys));
    }

    /** @return array<string, mixed> */
    private function buildPanel(int $hostId, bool $full): array
    {
        [$since, $lastPayout] = $this->windowSince($hostId);
        $hostPanel = [
            'openAlerts' => $this->openAlertRules($hostId),
            'sharedPayoutHostIds' => $this->sharedPayoutHostIds($hostId),
        ];
        $base = [
            'sinceAt' => $since->toISOString(), 'sinceLastPayout' => $lastPayout,
            'windowDays' => max(1, (int) round($since->diffInDays(now(), true))), 'totalPaise' => 0, 'partial' => false, 'flagsHash' => '',
            'host' => $hostPanel, 'flags' => [], 'payers' => [],
        ];
        $base['flags'] = $this->hostFlags($hostPanel);
        $base['flagsHash'] = self::flagsHash($base['flags']);

        $totals = $this->payerTotals($hostId, $since);
        $totalPaise = (int) array_sum(array_column($totals, 'paise'));
        uasort($totals, static fn (array $a, array $b): int => $b['paise'] <=> $a['paise']);
        if ($totals === []) {
            return $base;
        }
        $partial = count($totals) > $this->maxPayers;
        $evaluated = array_slice($totals, 0, $this->maxPayers, true);
        $allIds = array_map('intval', array_keys($evaluated));
        $share = static fn (int $paise): float => $totalPaise > 0 ? round($paise * 100 / $totalPaise, 1) : 0.0;
        $detailIds = array_values(array_unique(array_merge(
            array_slice($allIds, 0, self::TOP),
            array_values(array_filter($allIds, static fn (int $id): bool => $share($evaluated[$id]['paise']) >= self::MIN_SHARE_PERCENT)),
        )));

        $shared = collect();
        $createdAt = collect();
        $alerts = collect();
        $reversals = collect();
        foreach (array_chunk($allIds, self::CHUNK) as $chunk) {
            $shared = $shared->union(DB::table('user_risk_signals as payer')
                ->join('user_risk_signals as host', fn ($join) => $join->on('host.kind', '=', 'payer.kind')->on('host.value_hmac', '=', 'payer.value_hmac'))
                ->where('host.user_id', $hostId)->whereIn('payer.user_id', $chunk)
                ->select('payer.user_id', 'payer.kind')->distinct()->get()->groupBy('user_id'));
            $createdAt = $createdAt->union(DB::table('users')->whereIn('id', $chunk)->pluck('created_at', 'id'));
            $alerts = $alerts->union(PaymentAlert::query()->whereIn('user_id', $chunk)->whereIn('status', self::ALERT_STATUSES)->get(['user_id', 'rule'])->groupBy('user_id'));
            $reversals = $reversals->union(DB::table('coin_purchases')->whereIn('user_id', $chunk)->groupBy('user_id')
                ->selectRaw('user_id, SUM(CASE WHEN refunded_minor > 0 THEN 1 ELSE 0 END) as refunds, SUM(CASE WHEN dispute_status IS NOT NULL THEN 1 ELSE 0 END) as disputes')->get()->keyBy('user_id'));
        }
        $links = $this->linksFor($hostId, $allIds);
        $youngest = DB::table('coin_purchases')->whereIn('user_id', $detailIds)->whereNotNull('paid_at')->groupBy('user_id')->selectRaw('user_id, MAX(paid_at) as last_paid')->pluck('last_paid', 'user_id');
        $rewarded = DB::table('referral_rewards')->whereIn('referrer_user_id', $allIds)->whereNotNull('credited_at')
            ->where('credited_at', '>=', now()->subDays(self::REWARD_DAYS))->distinct()->pluck('referrer_user_id')->flip();

        $walkBudget = $this->walkRewards;
        $payers = [];
        $flagged = [];
        $youngPaise = 0;
        $youngIds = [];
        $details = [];
        foreach ($allIds as $payerId) {
            $paise = (int) $evaluated[$payerId]['paise'];
            $payerShare = $share($paise);
            $kinds = $shared->get($payerId, collect())->pluck('kind')->sort()->values()->all();
            $linkKinds = array_values(array_unique($links[$payerId] ?? []));
            sort($linkKinds);
            $accountAge = isset($createdAt[$payerId]) ? (int) Carbon::parse($createdAt[$payerId])->diffInDays(now(), true) : null;
            if ($accountAge !== null && $accountAge < self::NEW_ACCOUNT_DAYS) {
                $youngPaise += $paise;
                $youngIds[] = $payerId;
            }
            $openAlerts = $alerts->get($payerId, collect())->pluck('rule')->unique()->sort()->values()->all();
            $refunds = (int) ($reversals[$payerId]->refunds ?? 0);
            $disputes = (int) ($reversals[$payerId]->disputes ?? 0);
            $inDetail = in_array($payerId, $detailIds, true);
            $purchaseAge = $inDetail && isset($youngest[$payerId]) ? (int) Carbon::parse($youngest[$payerId])->diffInDays(now(), true) : null;
            $rewardCoins = 0;
            if ($full && $rewarded->has($payerId)) {
                if ($walkBudget > 0) {
                    $rewardCoins = $this->referralRewardCoinsOnHost($payerId, $hostId, $walkBudget, $partial);
                } else {
                    // A rewarded payer the budget could not reach: unchecked, so the panel says so.
                    $partial = true;
                }
            }
            // Link, refund/dispute and open-alert flags: every payer. Age flags: only a payer with a real share.
            $codes = array_keys(array_filter([
                'payer_open_alert' => $openAlerts !== [],
                'payer_new_account' => $payerShare >= self::MIN_SHARE_PERCENT && $accountAge !== null && $accountAge < self::NEW_ACCOUNT_DAYS && $payerShare >= self::NEW_ACCOUNT_MIN_SHARE_PERCENT,
                'payer_recent_purchase' => $payerShare >= self::MIN_SHARE_PERCENT && $purchaseAge !== null && $purchaseAge < self::RECENT_PURCHASE_DAYS && $payerShare >= self::RECENT_PURCHASE_MIN_SHARE_PERCENT,
                'payer_refund_history' => $refunds + $disputes > 0,
                'payer_linked_to_host' => $kinds !== [] || $linkKinds !== [],
                'payer_referral_reward_coins' => $rewardCoins > 0,
            ]));
            foreach ($codes as $code) {
                $flagged[$code][] = $payerId;
            }
            // Stable facts behind a payer flag (no counts, no percentages): they change the hash when they change.
            $details[$payerId] = ['payer_open_alert' => implode(',', $openAlerts), 'payer_linked_to_host' => implode(',', $kinds).'/'.implode(',', $linkKinds)];
            if (in_array($payerId, array_slice($allIds, 0, self::TOP), true)) {
                $payers[] = [
                    'userId' => $payerId,
                    'paise' => $paise,
                    'sharePercent' => $payerShare,
                    'sharedSignalKinds' => $kinds,
                    'referralRewardLast90Days' => $rewarded->has($payerId),
                    'referralRewardCoinsOnHost' => $rewardCoins,
                    'accountAgeDays' => $accountAge,
                    'youngestPurchaseAgeDays' => $purchaseAge,
                    'openAlerts' => $openAlerts,
                    'refundCount' => $refunds,
                    'disputeCount' => $disputes,
                    'linkKinds' => $linkKinds,
                    'flags' => $codes,
                ];
            }
        }

        $flags = $base['flags'];
        foreach ($flagged as $code => $ids) {
            foreach (array_slice($ids, 0, self::FLAGS_PER_CODE) as $payerId) {
                $flags[] = ['code' => $code, 'payerUserId' => $payerId, 'text' => 'Payer #'.$payerId.' '.self::FLAG_TEXT[$code].'.', 'hashDetail' => $details[$payerId][$code] ?? ''];
            }
            if (count($ids) > self::FLAGS_PER_CODE) {
                $sorted = $ids;
                sort($sorted);
                $flags[] = ['code' => $code, 'payerUserId' => null, 'text' => count($ids) - self::FLAGS_PER_CODE.' more payers '.self::FLAG_TEXT[$code].'.', 'hashDetail' => implode(',', $sorted)];
            }
        }
        if ($totalPaise > 0 && $youngPaise * 100 >= $totalPaise * self::YOUNG_PAYERS_AGGREGATE_PERCENT) {
            sort($youngIds);
            $flags[] = ['code' => 'payers_new_accounts', 'payerUserId' => null, 'text' => self::FLAG_TEXT['payers_new_accounts'].' ('.round($youngPaise * 100 / $totalPaise, 1).'%).', 'hashDetail' => implode(',', $youngIds)];
        }

        if ($partial) {
            $flags[] = ['code' => 'review_partial', 'payerUserId' => null, 'text' => self::FLAG_TEXT['review_partial'].'.'];
        }

        return ['totalPaise' => $totalPaise, 'flags' => $flags, 'flagsHash' => self::flagsHash($flags), 'partial' => $partial, 'payers' => $payers] + $base;
    }

    /**
     * Start of the funding window: the earnings credits walked back (newest first) until they cover what is still at risk
     * (the balance plus open requests), at most 90 days. Nothing at risk: since her last completed withdrawal.
     *
     * @return array{0: Carbon, 1: bool} the start and whether it is the last-payout fallback
     */
    private function windowSince(int $hostId): array
    {
        $cap = now()->subDays(self::DEFAULT_DAYS);
        $wallet = DB::table('wallet_accounts')->where('user_id', $hostId)->where('asset_type', 'earnings')->first(['id', 'balance_units']);
        $open = (int) DB::table('withdrawal_requests')->where('user_id', $hostId)->whereIn('status', HostWithdrawalService::RESERVED_STATUSES)->sum('amount_minor');
        $target = ($wallet !== null ? (int) $wallet->balance_units : 0) + $open;
        if ($wallet !== null && $target > 0) {
            $sum = 0;
            $after = PHP_INT_MAX;
            for ($step = 0; $step < self::CREDIT_STEPS; $step++) {
                // Earning credits (minutes refunded to the payer excluded) count up; a manual debit of the earnings wallet counts down,
                // so it cannot shorten the window (the balance it lowered must still be covered further back).
                $rows = DB::table('wallet_ledger_entries as e')->where('e.wallet_account_id', $wallet->id)->where('e.created_at', '>=', $cap)->where('e.id', '<', $after)
                    ->where(function ($query): void {
                        $query->where(function ($credit): void {
                            $credit->where('e.direction', 'credit')->whereIn('e.reference_type', [...self::CALL_EARNING_TYPES, self::CHAT_EARNING_TYPE])
                                ->whereRaw(self::notRefundedMinuteSql());
                        })->orWhere(function ($debit): void {
                            $debit->where('e.direction', 'debit')->where('e.reference_type', 'admin_adjustment');
                        });
                    })
                    ->orderByDesc('e.id')->limit(self::CREDIT_CHUNK)->get(['e.id', 'e.units', 'e.created_at', 'e.direction']);
                foreach ($rows as $row) {
                    $sum += $row->direction === 'debit' ? -(int) $row->units : (int) $row->units;
                    $after = (int) $row->id;
                    if ($sum >= $target) {
                        return [Carbon::parse($row->created_at), false];
                    }
                }
                if ($rows->count() < self::CREDIT_CHUNK) {
                    break;
                }
            }

            return [$cap, false];
        }

        $lastPayout = WithdrawalRequest::query()->where('user_id', $hostId)->where('status', 'completed')->whereNotNull('completed_at')->max('completed_at');

        return $lastPayout !== null ? [Carbon::parse($lastPayout), true] : [$cap, false];
    }

    /**
     * SQL (alias `e` = wallet_ledger_entries): the entry is not a call-minute earning whose minute was refunded to the caller.
     * The reversals table covers both the recovered and the receivable case; its row is matched by the earning's key.
     */
    private static function notRefundedMinuteSql(): string
    {
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        $id = $sqlite ? 'CAST(e.reference_id AS INTEGER)' : 'CAST(e.reference_id AS UNSIGNED)';
        $key = $sqlite ? "'call:' || r.call_session_id || ':minute:' || r.minute || ':earning'" : "CONCAT('call:', r.call_session_id, ':minute:', r.minute, ':earning')";

        return "(e.reference_type <> 'call_minute_earning' OR NOT EXISTS (SELECT 1 FROM call_minute_reversals r WHERE r.call_session_id = {$id} AND e.idempotency_key = {$key}))";
    }

    /**
     * Earnings paid by each payer since $since: paise and the time of the latest payment.
     *
     * @return array<int, array{paise: int, last: string}>
     */
    public function payerTotals(int $hostId, CarbonInterface $since): array
    {
        // Minutes refunded to the payer (a call_minute_reversals row) paid nobody and do not count as funding.
        $earnings = fn () => DB::table('wallet_ledger_entries as e')
            ->join('wallet_accounts as w', 'w.id', '=', 'e.wallet_account_id')
            ->where('w.user_id', $hostId)->where('w.asset_type', 'earnings')->where('e.direction', 'credit')->where('e.created_at', '>=', $since)
            ->whereRaw(self::notRefundedMinuteSql());

        $totals = [];
        $add = static function ($rows) use (&$totals): void {
            foreach ($rows as $row) {
                $payer = (int) $row->payer;
                $totals[$payer] = [
                    'paise' => ($totals[$payer]['paise'] ?? 0) + (int) $row->paise,
                    'last' => max((string) ($totals[$payer]['last'] ?? ''), (string) $row->last_at),
                ];
            }
        };
        $add($earnings()->whereIn('e.reference_type', self::CALL_EARNING_TYPES)
            ->join('call_sessions as c', 'c.id', '=', 'e.reference_id')
            ->selectRaw('c.caller_id as payer, SUM(e.units) as paise, MAX(e.created_at) as last_at')->groupBy('c.caller_id')->get());
        $add($earnings()->where('e.reference_type', self::CHAT_EARNING_TYPE)
            ->join('chat_message_allowance_grants as g', 'g.id', '=', 'e.reference_id')
            ->join('chat_conversations as v', 'v.id', '=', 'g.conversation_id')
            ->selectRaw('v.boy_user_id as payer, SUM(e.units) as paise, MAX(e.created_at) as last_at')->groupBy('v.boy_user_id')->get());

        return $totals;
    }

    /**
     * Times of the earning credits each of the given payers paid this host since $since.
     *
     * @param  list<int>  $payerIds
     * @return array<int, list<string>>
     */
    public function paymentTimes(int $hostId, CarbonInterface $since, array $payerIds): array
    {
        $earnings = fn () => DB::table('wallet_ledger_entries as e')
            ->join('wallet_accounts as w', 'w.id', '=', 'e.wallet_account_id')
            ->where('w.user_id', $hostId)->where('w.asset_type', 'earnings')->where('e.direction', 'credit')->where('e.created_at', '>=', $since);
        $times = [];
        $add = static function ($rows) use (&$times): void {
            foreach ($rows as $row) {
                $times[(int) $row->payer][] = (string) $row->at;
            }
        };
        $add($earnings()->whereIn('e.reference_type', self::CALL_EARNING_TYPES)->join('call_sessions as c', 'c.id', '=', 'e.reference_id')
            ->whereIn('c.caller_id', $payerIds)->get(['c.caller_id as payer', 'e.created_at as at']));
        $add($earnings()->where('e.reference_type', self::CHAT_EARNING_TYPE)->join('chat_message_allowance_grants as g', 'g.id', '=', 'e.reference_id')
            ->join('chat_conversations as v', 'v.id', '=', 'g.conversation_id')->whereIn('v.boy_user_id', $payerIds)->get(['v.boy_user_id as payer', 'e.created_at as at']));

        return $times;
    }

    /**
     * Open disputes (chargebacks) on coin purchases of anyone who paid this host in the last 90 days. Ids and amounts only.
     *
     * @return list<array{purchaseId: int, payerUserId: int, status: string, amountMinor: int, disputedAt: string|null}>
     */
    public function openPayerDisputes(int $hostId): array
    {
        $payerIds = array_keys($this->payerTotals($hostId, now()->subDays(self::DEFAULT_DAYS)));
        if ($payerIds === []) {
            return [];
        }

        return DB::table('coin_purchases')->whereIn('user_id', $payerIds)->whereIn('dispute_status', ['open', 'under_review', 'action_required'])
            ->orderBy('id')->get(['id', 'user_id', 'dispute_status', 'amount_minor', 'disputed_at'])
            ->map(static fn ($row): array => [
                'purchaseId' => (int) $row->id, 'payerUserId' => (int) $row->user_id, 'status' => (string) $row->dispute_status,
                'amountMinor' => (int) $row->amount_minor, 'disputedAt' => $row->disputed_at !== null ? Carbon::parse($row->disputed_at)->toISOString() : null,
            ])->all();
    }

    /**
     * Compare the payout snapshot of a withdrawal (what the money is sent to) with the host's current payout account.
     * Returns null when they match. Only masked values (last four digits, IFSC) leave this method.
     *
     * @return array{fields: list<string>, snapshotLast4: string|null, currentLast4: string|null, snapshotIfsc: string|null, currentIfsc: string|null}|null
     */
    public function payoutMismatch(WithdrawalRequest $withdrawal, ?HostPayoutAccount $current): ?array
    {
        $snapshot = WithdrawalPayoutDetails::query()->where('withdrawal_request_id', $withdrawal->getKey())->first();
        // No snapshot (an older request): there is nothing to compare, and without one no bank details can be shown for payment either.
        if ($snapshot === null) {
            return null;
        }
        $digits = static fn (?string $value): string => preg_replace('/\s+/', '', (string) $value) ?? '';
        $last4 = static fn (string $number): ?string => $number === '' ? null : substr($number, -4);
        $snapNumber = $digits($snapshot->account_number);
        $currentNumber = $current === null ? '' : $digits($this->safe(fn () => $current->account_number));
        $snapIfsc = strtoupper(trim((string) $snapshot->ifsc_code));
        $currentIfsc = $current === null ? '' : strtoupper(trim((string) $this->safe(fn () => $current->ifsc_code)));

        $fields = [];
        if ($snapNumber !== $currentNumber) {
            $fields[] = 'account_number';
        }
        if ($snapIfsc !== $currentIfsc) {
            $fields[] = 'ifsc';
        }
        if ($fields === []) {
            return null;
        }

        return [
            'fields' => $fields, 'snapshotLast4' => $last4($snapNumber), 'currentLast4' => $last4($currentNumber),
            'snapshotIfsc' => $snapIfsc === '' ? null : $snapIfsc, 'currentIfsc' => $currentIfsc === '' ? null : $currentIfsc,
        ];
    }

    /** @return list<array{code: string, payerUserId: int|null, text: string, hashDetail: string}> */
    private function hostFlags(array $host): array
    {
        $flags = [];
        $sharedIds = $host['sharedPayoutHostIds'];
        sort($sharedIds);
        if ($host['openAlerts'] !== []) {
            $flags[] = ['code' => 'host_open_alert', 'payerUserId' => null, 'text' => self::FLAG_TEXT['host_open_alert'].' ('.implode(', ', $host['openAlerts']).').', 'hashDetail' => implode(',', $host['openAlerts'])];
        }
        if ($host['sharedPayoutHostIds'] !== []) {
            $flags[] = ['code' => 'host_shared_payout_account', 'payerUserId' => null, 'text' => self::FLAG_TEXT['host_shared_payout_account'].' (hosts #'.implode(', #', $host['sharedPayoutHostIds']).').', 'hashDetail' => implode(',', $sharedIds)];
        }

        return $flags;
    }

    /** @return list<string> */
    private function openAlertRules(int $userId): array
    {
        return PaymentAlert::query()->where('user_id', $userId)->whereIn('status', self::ALERT_STATUSES)->pluck('rule')->unique()->sort()->values()->all();
    }

    /** @return list<int> hosts that saved the same payout account (empty until the fingerprint service exists) */
    private function sharedPayoutHostIds(int $hostId): array
    {
        $class = 'App\\Services\\Fraud\\PayoutAccountFingerprintService';
        if (! class_exists($class) || ! method_exists($class, 'sharedHostIds')) {
            return [];
        }

        return array_values(array_map('intval', app($class)->sharedHostIds($hostId)));
    }

    /**
     * @param  list<int>  $payerIds
     * @return array<int, list<string>>
     */
    private function linksFor(int $hostId, array $payerIds): array
    {
        $class = 'App\\Services\\Fraud\\HostPayerLinkService';
        if (! class_exists($class) || ! method_exists($class, 'linksFor')) {
            return [];
        }

        return app($class)->linksFor($hostId, $payerIds);
    }

    /**
     * Referral reward coins of this payer that were spent on this host (own-coins-first attribution of each credited reward).
     * The ledger walk of each reward is capped at WALK_ENTRIES entries and the panel walks at most WALK_REWARDS rewards;
     * when a cap is hit $partial is set.
     */
    private function referralRewardCoinsOnHost(int $payerId, int $hostId, int &$budget, bool &$partial): int
    {
        $total = 0;
        $holds = app(ReferralEarningsHoldService::class);
        $rewards = ReferralReward::query()->where('referrer_user_id', $payerId)->whereNotNull('credit_ledger_entry_id')
            ->where('credited_at', '>=', now()->subDays(self::REWARD_DAYS))->orderBy('id')->get();
        foreach ($rewards as $reward) {
            if ($budget <= 0) {
                $partial = true;

                break;
            }
            $budget--;
            $creditId = (int) $reward->credit_ledger_entry_id;
            $walletId = (int) DB::table('wallet_ledger_entries')->where('id', $creditId)->value('wallet_account_id');
            if ($walletId < 1) {
                continue;
            }
            $max = (int) DB::table('wallet_ledger_entries')->where('wallet_account_id', $walletId)->max('id');
            $capId = DB::table('wallet_ledger_entries')->where('wallet_account_id', $walletId)->where('id', '>', $creditId)->orderBy('id')->offset($this->walkEntries - 1)->limit(1)->value('id');
            $bound = $capId !== null ? min($max, (int) $capId) : $max;
            $taintLeft = false;
            $attribution = $holds->attribute($reward, $bound, false, $taintLeft);
            // Cut short only when the walk stopped at the bound with reward coins still unattributed.
            if ($bound < $max && $taintLeft) {
                $partial = true;
            }
            foreach ($attribution['spends'] as $spend) {
                if ((int) $spend['host_id'] === $hostId) {
                    $total += $spend['consumed'];
                }
            }
        }

        return $total;
    }

    private function safe(callable $read): ?string
    {
        try {
            return $read();
        } catch (Throwable) {
            return null;
        }
    }
}
