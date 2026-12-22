<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Events\MemberPageUpdated;
use App\Models\AdminUser;
use App\Models\Referral;
use App\Models\ReferralCode;
use App\Models\ReferralEarningHold;
use App\Models\ReferralEvent;
use App\Models\ReferralReward;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Holds part of a host's earnings while referral reward coins that paid them are under review (rule own_coins_first_v1).
 *
 * A hold is a row, never money: no wallet balance and no ledger entry is written here. The attribution walks the
 * referrer's coin ledger after the reward credit and tracks the "lowest intermediate balance": reward coins are assumed
 * spent only once the balance falls below what is left of them. Every posting stores balance_after under the wallet lock,
 * so the walk is deterministic and needs no coin-lot tracking.
 *
 * Lock order (callers hold the first three, the coin wallet when it applies): referral code, referral, reward, referrer
 * coin wallet; then this service locks every affected host's earnings wallet in ascending id BEFORE any locking read or
 * update of hold rows (lockHostWallets), on every path: reversal, pending-dispute sync, release and backfill. A hold is
 * written only while that host's earnings wallet is locked, so a withdrawal (which reads the held sum under the same
 * wallet lock) can never miss it and never waits on a hold row while holding the wallet the engine needs.
 * A release from an admin resolve has no coin wallet lock: it goes reward -> host wallets -> hold rows and never inserts.
 */
final class ReferralEarningsHoldService
{
    public const RULE = 'own_coins_first_v1';

    private const CHUNK = 500;

    /** Safety cap of cases one host refresh walks; hitting it is reported. */
    private const REFRESH_CANDIDATE_CAP = 200;

    public function __construct(private readonly MemberWalletService $wallets) {}

    /**
     * Pure read: which host earnings were paid with the reward's coins, up to $boundEntryId (inclusive, a ledger entry id
     * of the referrer's coin wallet). With $lock the ledger walk is a locking read (latest committed rows under MySQL
     * REPEATABLE READ); the caller then holds the coin wallet lock, so no row can appear behind the walk.
     * $rewardCoinsLeft (out) is true when the walk ended with reward coins still unattributed (it ran out of entries up to the bound).
     *
     * @return array{consumed: int, bound: int, spends: list<array{debit_id: int, earning_id: int, host_id: int, consumed: int, debit_units: int, earning_paise: int}>}
     */
    public function attribute(ReferralReward $reward, int $boundEntryId, bool $lock = false, ?bool &$rewardCoinsLeft = null): array
    {
        $rewardCoinsLeft = false;
        $result = ['consumed' => 0, 'bound' => $boundEntryId, 'spends' => []];
        $creditId = (int) $reward->credit_ledger_entry_id;
        if ($creditId < 1 || $boundEntryId <= $creditId) {
            return $result;
        }
        $walletId = (int) WalletLedgerEntry::query()->whereKey($creditId)->value('wallet_account_id');
        if ($walletId < 1) {
            return $result;
        }

        $taint = (int) $reward->coins;
        $after = $creditId;
        /** @var list<array{id: int, key: string, type: string, ref: string, units: int, consumed: int}> $debits */
        $debits = [];
        while ($taint > 0) {
            $query = WalletLedgerEntry::query()->where('wallet_account_id', $walletId)
                ->where('id', '>', $after)->where('id', '<=', $boundEntryId)->orderBy('id')->limit(self::CHUNK);
            $rows = ($lock ? $query->lockForUpdate() : $query)->get(['id', 'direction', 'units', 'balance_after', 'idempotency_key', 'reference_type', 'reference_id']);
            if ($rows->isEmpty()) {
                break;
            }
            foreach ($rows as $row) {
                $after = (int) $row->id;
                $next = min($taint, (int) $row->balance_after);
                $consumed = $taint - $next;
                $taint = $next;
                if ($row->direction === 'debit' && $consumed > 0) {
                    $debits[] = ['id' => (int) $row->id, 'key' => (string) $row->idempotency_key, 'type' => (string) $row->reference_type, 'ref' => (string) $row->reference_id, 'units' => (int) $row->units, 'consumed' => $consumed];
                }
                if ($taint === 0) {
                    break 2;
                }
            }
        }
        $rewardCoinsLeft = $taint > 0;
        // A call minute refunded to the referrer paid nobody: it neither counts toward T nor becomes a hold. Its taint is not
        // handed back (the balance walk only lowers it), so held <= shortfall x host share still holds.
        $debits = $this->withoutRefundedMinutes($debits);
        $result['consumed'] = (int) array_sum(array_column($debits, 'consumed'));
        $result['spends'] = $this->pairWithEarnings($debits);

        return $result;
    }

    /**
     * Drop call-minute debits whose `:reversal` credit exists (the minute was refunded to the referrer).
     *
     * @param  list<array{id: int, key: string, type: string, ref: string, units: int, consumed: int}>  $debits
     * @return list<array{id: int, key: string, type: string, ref: string, units: int, consumed: int}>
     */
    private function withoutRefundedMinutes(array $debits): array
    {
        $kept = [];
        foreach (array_chunk($debits, self::CHUNK) as $chunk) {
            $reversalKeys = [];
            foreach ($chunk as $debit) {
                if ($debit['type'] === 'call_minute') {
                    $reversalKeys[] = $debit['key'].':reversal';
                }
            }
            $reversed = $reversalKeys === [] ? collect() : DB::table('wallet_ledger_entries')->whereIn('idempotency_key', $reversalKeys)->pluck('idempotency_key')->flip();
            foreach ($chunk as $debit) {
                if ($debit['type'] === 'call_minute' && $reversed->has($debit['key'].':reversal')) {
                    continue;
                }
                $kept[] = $debit;
            }
        }

        return $kept;
    }

    /**
     * Keep only debits that paid a host: the earning entry exists. The earning lookup is a shared locking read by the
     * unique idempotency key, so a spend committed between the snapshot and the coin wallet lock is still seen (the wallet
     * rows are read plain: taking row locks on host wallets here would break the ascending lock order).
     *
     * @param  list<array{id: int, key: string, type: string, ref: string, units: int, consumed: int}>  $debits
     * @return list<array{debit_id: int, earning_id: int, host_id: int, consumed: int, debit_units: int, earning_paise: int}>
     */
    private function pairWithEarnings(array $debits): array
    {
        $spends = [];
        foreach (array_chunk($debits, self::CHUNK) as $chunk) {
            $earningKeys = [];
            foreach ($chunk as $debit) {
                $key = $this->earningKey($debit);
                if ($key !== null) {
                    $earningKeys[$debit['id']] = $key;
                }
            }
            if ($earningKeys === []) {
                continue;
            }
            $entries = WalletLedgerEntry::query()->whereIn('idempotency_key', array_values($earningKeys))->where('direction', 'credit')
                ->sharedLock()->get(['id', 'idempotency_key', 'units', 'wallet_account_id'])->keyBy('idempotency_key');
            $hostOf = DB::table('wallet_accounts')->whereIn('id', $entries->pluck('wallet_account_id')->unique()->all())
                ->where('asset_type', 'earnings')->whereNotNull('user_id')->pluck('user_id', 'id');
            foreach ($chunk as $debit) {
                $earning = isset($earningKeys[$debit['id']]) ? $entries->get($earningKeys[$debit['id']]) : null;
                if ($earning === null || ! $hostOf->has($earning->wallet_account_id) || (int) $earning->units < 1) {
                    continue;
                }
                $spends[] = [
                    'debit_id' => $debit['id'], 'earning_id' => (int) $earning->id, 'host_id' => (int) $hostOf->get($earning->wallet_account_id),
                    'consumed' => $debit['consumed'], 'debit_units' => $debit['units'], 'earning_paise' => (int) $earning->units,
                ];
            }
        }

        return $spends;
    }

    /** @param array{key: string, type: string, ref: string} $debit */
    private function earningKey(array $debit): ?string
    {
        return match ($debit['type']) {
            'call_minute', 'call_gift' => $debit['key'].':earning',
            'chat_message_allowance' => 'chat-extension:'.$debit['ref'].':earning',
            default => null, // Spotlight, admin and any other debit absorb taint but pay no host.
        };
    }

    /**
     * A credited reward under a pending dispute: hold what the referrer's remaining balance cannot cover. Caller holds the
     * code, referral and reward locks. Locks the referrer's coin wallet itself (before any earnings wallet).
     */
    public function syncPendingDispute(Referral $referral, ReferralReward $reward): void
    {
        $wallet = $this->wallets->coinWallet((int) $reward->referrer_user_id, lock: true);
        $coins = (int) $reward->coins;
        $shortfallNow = $coins - min($coins, (int) $wallet->balance_units);
        $rows = [];
        $context = null;
        $bound = $shortfallNow > 0 ? $this->maxEntryId((int) $wallet->getKey()) : null;
        if ($bound !== null) {
            $attribution = $this->attribute($reward, $bound, true);
            foreach ($attribution['spends'] as $spend) {
                $held = intdiv($spend['earning_paise'] * $spend['consumed'], $spend['debit_units']);
                if ($held > 0) {
                    $rows[] = $spend + ['held' => $held];
                }
            }
            $context = ['bound_ledger_entry_id' => $bound, 'consumed' => $attribution['consumed'], 'shortfall' => $shortfallNow];
        }
        // Every affected host wallet (existing holds and new ones) before the first hold row is touched.
        $this->lockHostWallets([...$this->activeHoldHostIds($reward), ...array_column($rows, 'host_id')]);
        $this->releaseReversedSources($reward);
        if ($rows === [] || $context === null) {
            return;
        }
        $this->insertHolds($referral, $reward, ReferralEarningHold::BASIS_DISPUTE_PENDING, $rows, $context);
    }

    /**
     * The reward was just reversed (or is being backfilled). Pending holds end: superseded by the reversal, or recovered
     * when the referrer's balance covered the whole reward. A shortfall creates reversal holds. Caller holds the code,
     * referral, reward and coin wallet locks. Safe to repeat.
     *
     * @param  bool  $atReversal  True inside reverse(): without a reversal ledger entry the bound is the wallet's last entry now. False for a backfill: the last entry at or before reversed_at.
     */
    public function applyReversal(Referral $referral, ReferralReward $reward, bool $atReversal = true): void
    {
        $shortfall = (int) $reward->reversal_shortfall;
        $rows = [];
        $context = null;
        $walletId = $shortfall > 0 ? $this->coinWalletId($reward) : null;
        if ($walletId !== null) {
            if ($reward->reversal_ledger_entry_id !== null) {
                $bound = (int) $reward->reversal_ledger_entry_id - 1;
            } elseif ($atReversal) {
                $bound = $this->maxEntryId($walletId) ?? 0;
            } else {
                $bound = (int) WalletLedgerEntry::query()->where('wallet_account_id', $walletId)
                    ->where('created_at', '<=', $reward->reversed_at ?? now())->max('id');
            }
            $attribution = $this->attribute($reward, $bound, true);
            $total = $attribution['consumed'];
            if ($total > 0) {
                $capped = min($shortfall, $total);
                foreach ($attribution['spends'] as $spend) {
                    $held = intdiv($spend['earning_paise'] * $spend['consumed'] * $capped, $spend['debit_units'] * $total);
                    if ($held > 0) {
                        $rows[] = $spend + ['held' => $held];
                    }
                }
                $context = ['bound_ledger_entry_id' => $bound, 'consumed' => $total, 'shortfall' => $shortfall];
            }
        }

        // Every affected host wallet (holds to end and holds to create) in ascending id before the first hold row is touched.
        $this->lockHostWallets([...$this->activeHoldHostIds($reward), ...array_column($rows, 'host_id')]);
        $this->release($reward, ReferralEarningHold::BASIS_DISPUTE_PENDING, $shortfall > 0 ? ReferralEarningHold::REASON_SUPERSEDED : ReferralEarningHold::REASON_RECOVERED);
        $this->releaseReversedSources($reward);
        if ($rows === [] || $context === null) {
            return;
        }
        $this->insertHolds($referral, $reward, ReferralEarningHold::BASIS_REVERSAL, $rows, $context);
    }

    /** Correlated subquery base: a credit on the host's earnings wallet after the reward credit. */
    private static function hostEarningBase(Builder $sub, int $hostId): Builder
    {
        return $sub->selectRaw('1')->from('wallet_ledger_entries as earning')
            ->join('wallet_accounts as host_wallet', 'host_wallet.id', '=', 'earning.wallet_account_id')
            ->where('host_wallet.user_id', $hostId)->where('host_wallet.asset_type', 'earnings')
            ->where('earning.direction', 'credit')
            ->whereColumn('earning.id', '>', 'referral_rewards.credit_ledger_entry_id');
    }

    /** Correlated subquery base: a debit on the referrer's coin wallet after the reward credit. */
    private static function referrerDebitBase(Builder $debit): Builder
    {
        return $debit->selectRaw('1')->from('wallet_ledger_entries as debit')
            ->join('wallet_accounts as coin_wallet', 'coin_wallet.id', '=', 'debit.wallet_account_id')
            ->whereColumn('coin_wallet.user_id', 'referral_rewards.referrer_user_id')
            ->where('coin_wallet.asset_type', MemberWalletService::COINS)
            ->where('debit.direction', 'debit')
            ->whereColumn('debit.id', '>', 'referral_rewards.credit_ledger_entry_id');
    }

    /**
     * Withdrawal create and approval call this before they take their own locks: open pending-dispute cases whose referrer
     * cannot cover the reward any more get their holds re-synced, so the hold set is not a stale snapshot. Only cases that can
     * touch THIS host are looked at: the referrer paid this host (an earning of the host paired with a coin debit of the
     * referrer after the reward credit, the same pairing attribute() uses) or the reward already holds this host's earnings.
     * Own transaction per reward, engine lock order (code, referral, reward, coin wallet, host wallets). A failure is
     * reported and never blocks the caller or the next candidate: the holds that already exist still apply. Moves no money.
     */
    public function refreshPendingForHost(int $hostId): void
    {
        if ($hostId < 1) {
            return;
        }
        try {
            // Cheap pre-filter: an open dispute_pending case whose referrer holds fewer coins than the reward, or that already has active holds.
            $candidates = ReferralReward::query()
                ->join('referrals', 'referrals.id', '=', 'referral_rewards.referral_id')
                ->where('referral_rewards.status', ReferralReward::CREDITED)
                ->where('referral_rewards.case_status', ReferralReward::CASE_OPEN)
                ->where('referral_rewards.case_reason', ReferralReward::CASE_REASON_DISPUTE_PENDING)
                ->where(function ($query): void {
                    $query->whereExists(static function ($sub): void {
                        $sub->selectRaw('1')->from('wallet_accounts')
                            ->whereColumn('wallet_accounts.user_id', 'referral_rewards.referrer_user_id')
                            ->where('wallet_accounts.asset_type', MemberWalletService::COINS)
                            ->whereColumn('wallet_accounts.balance_units', '<', 'referral_rewards.coins');
                    })->orWhereExists(static function ($sub): void {
                        $sub->selectRaw('1')->from('referral_earning_holds')
                            ->whereColumn('referral_earning_holds.referral_reward_id', 'referral_rewards.id')
                            ->where('referral_earning_holds.status', ReferralEarningHold::ACTIVE);
                    });
                })
                ->where(function ($query) use ($hostId): void {
                    $query->whereExists(static function ($sub) use ($hostId): void {
                        $sub->selectRaw('1')->from('referral_earning_holds')
                            ->whereColumn('referral_earning_holds.referral_reward_id', 'referral_rewards.id')
                            ->where('referral_earning_holds.status', ReferralEarningHold::ACTIVE)
                            ->where('referral_earning_holds.host_user_id', $hostId);
                    })->orWhereExists(static function ($sub) use ($hostId): void {
                        // Call branch: no OR inside the correlated subquery, so the unique idempotency_key index serves debit.idempotency_key = substr(...).
                        self::hostEarningBase($sub, $hostId)->whereIn('earning.reference_type', ['call_minute_earning', 'call_gift_earning'])
                            ->whereExists(static function ($debit): void {
                                self::referrerDebitBase($debit)->whereIn('debit.reference_type', ['call_minute', 'call_gift'])
                                    // call minute / gift: earning key = debit key + ':earning'.
                                    ->whereRaw('substr(earning.idempotency_key, 1, length(earning.idempotency_key) - 8) = debit.idempotency_key');
                            });
                    })->orWhereExists(static function ($sub) use ($hostId): void {
                        // Chat branch: the earning of grant N pairs the debit with reference N (reference indexes).
                        self::hostEarningBase($sub, $hostId)->where('earning.reference_type', 'chat_extension_earning')
                            ->whereExists(static function ($debit): void {
                                self::referrerDebitBase($debit)->where('debit.reference_type', 'chat_message_allowance')
                                    ->whereColumn('debit.reference_id', 'earning.reference_id');
                            });
                    });
                })
                ->orderBy('referral_rewards.id')->limit(self::REFRESH_CANDIDATE_CAP)
                ->get(['referral_rewards.id as reward_id', 'referrals.id as referral_id', 'referrals.referral_code_id as code_id']);
        } catch (Throwable $exception) {
            report($exception);

            return;
        }
        if ($candidates->count() >= self::REFRESH_CANDIDATE_CAP) {
            report(new \RuntimeException('Referral hold refresh hit its candidate cap; remaining cases are not refreshed for host '.$hostId.'.'));
        }
        foreach ($candidates as $candidate) {
            try {
                DB::transaction(function () use ($candidate): void {
                    ReferralCode::query()->lockForUpdate()->find((int) $candidate->code_id);
                    $referral = Referral::query()->lockForUpdate()->find((int) $candidate->referral_id);
                    $reward = $referral === null ? null : ReferralReward::query()->lockForUpdate()->find((int) $candidate->reward_id);
                    if ($referral === null || $reward === null || $reward->status !== ReferralReward::CREDITED
                        || $reward->case_status !== ReferralReward::CASE_OPEN || $reward->case_reason !== ReferralReward::CASE_REASON_DISPUTE_PENDING) {
                        return;
                    }
                    $this->syncPendingDispute($referral, $reward);
                }, 3);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /**
     * Reconcile backfill for one referral: full lock order, then applyReversal. Idempotent. Returns holds inserted.
     */
    public function backfillReversal(int $referralId): int
    {
        $codeId = (int) Referral::query()->whereKey($referralId)->value('referral_code_id');
        if ($codeId < 1) {
            return 0;
        }

        return DB::transaction(function () use ($referralId, $codeId): int {
            ReferralCode::query()->lockForUpdate()->find($codeId);
            $referral = Referral::query()->lockForUpdate()->find($referralId);
            $reward = $referral === null ? null : ReferralReward::query()->where('referral_id', $referralId)->lockForUpdate()->first();
            if ($referral === null || $reward === null || $reward->status !== ReferralReward::REVERSED || $reward->case_status !== ReferralReward::CASE_OPEN) {
                return 0;
            }
            $this->wallets->coinWallet((int) $reward->referrer_user_id, lock: true);
            $before = ReferralEarningHold::query()->where('referral_reward_id', $reward->getKey())->count();
            $this->applyReversal($referral, $reward, false);

            return ReferralEarningHold::query()->where('referral_reward_id', $reward->getKey())->count() - $before;
        }, 3);
    }

    /**
     * Release active holds of a reward (all, or one basis). The reward lock is held by the caller; the affected hosts'
     * earnings wallets are locked here (ascending) before the hold rows. An event is written only when something changed.
     * Moves no money. Returns the ids of the holds it really released.
     *
     * @return list<int>
     */
    public function release(ReferralReward $reward, ?string $basis, string $reason, ?AdminUser $admin = null): array
    {
        $rows = $this->lockActiveHoldRows($reward, $basis, ['id', 'host_user_id', 'held_paise']);

        return $this->releaseRows($reward, $rows, $reason, $admin);
    }

    /** Active pending or reversal holds whose call minute was refunded to the referrer meanwhile: nobody lost that money. */
    private function releaseReversedSources(ReferralReward $reward): void
    {
        $active = $this->lockActiveHoldRows($reward, null, ['id', 'host_user_id', 'held_paise', 'debit_ledger_entry_id']);
        if ($active->isEmpty()) {
            return;
        }
        $debits = WalletLedgerEntry::query()->whereIn('id', $active->pluck('debit_ledger_entry_id')->all())->where('reference_type', 'call_minute')->pluck('idempotency_key', 'id');
        if ($debits->isEmpty()) {
            return;
        }
        $reversed = DB::table('wallet_ledger_entries')->whereIn('idempotency_key', $debits->map(static fn (string $key): string => $key.':reversal')->values()->all())->pluck('idempotency_key')->flip();
        $due = $active->filter(fn ($row): bool => $debits->has($row->debit_ledger_entry_id) && $reversed->has($debits->get($row->debit_ledger_entry_id).':reversal'))->values();
        $this->releaseRows($reward, $due, ReferralEarningHold::REASON_SOURCE_REVERSED, null);
    }

    /**
     * Active hold rows of a reward as a locking read, after the affected hosts' earnings wallets are locked. The host set
     * comes from a plain read; if a hold appeared meanwhile for another host, that wallet is locked too (rare, MySQL
     * resolves any resulting wait by deadlock detection and the transaction retries).
     *
     * @param  list<string>  $columns
     * @return Collection<int, ReferralEarningHold>
     */
    private function lockActiveHoldRows(ReferralReward $reward, ?string $basis, array $columns): Collection
    {
        $hosts = $this->activeHoldHostIds($reward, $basis);
        $this->lockHostWallets($hosts);
        $rows = ReferralEarningHold::query()->where('referral_reward_id', $reward->getKey())->where('status', ReferralEarningHold::ACTIVE)
            ->when($basis !== null, fn ($query) => $query->where('basis', $basis))->orderBy('id')->lockForUpdate()->get($columns);
        $extra = array_values(array_diff($rows->pluck('host_user_id')->map(static fn ($id): int => (int) $id)->unique()->all(), $hosts));
        if ($extra !== []) {
            $this->lockHostWallets($extra);
        }

        return $rows;
    }

    /** @return list<int> Hosts with an active hold of the reward (plain read, ascending). */
    private function activeHoldHostIds(ReferralReward $reward, ?string $basis = null): array
    {
        return DB::table('referral_earning_holds')->where('referral_reward_id', $reward->getKey())->where('status', ReferralEarningHold::ACTIVE)
            ->when($basis !== null, fn ($query) => $query->where('basis', $basis))
            ->distinct()->orderBy('host_user_id')->pluck('host_user_id')->map(static fn ($id): int => (int) $id)->all();
    }

    /** Lock these hosts' earnings wallets in ascending id. Re-locking a wallet this transaction already holds is a no-op. @param list<int> $hostIds */
    private function lockHostWallets(array $hostIds): void
    {
        $hostIds = array_values(array_unique(array_map('intval', $hostIds)));
        if ($hostIds === []) {
            return;
        }
        WalletAccount::query()->whereIn('user_id', $hostIds)->where('asset_type', 'earnings')->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /**
     * @param  Collection<int, ReferralEarningHold>  $rows
     * @return list<int>
     */
    private function releaseRows(ReferralReward $reward, Collection $rows, string $reason, ?AdminUser $admin): array
    {
        if ($rows->isEmpty()) {
            return [];
        }
        $ids = $rows->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $affected = ReferralEarningHold::query()->whereIn('id', $ids)->where('status', ReferralEarningHold::ACTIVE)->update([
            'status' => ReferralEarningHold::RELEASED, 'released_at' => now(), 'release_reason' => $reason,
            'released_by_admin_id' => $admin?->getKey(), 'updated_at' => now(),
        ]);
        if ($affected <= 0) {
            return [];
        }

        $perHost = [];
        foreach ($rows as $row) {
            $perHost[(int) $row->host_user_id] = ($perHost[(int) $row->host_user_id] ?? 0) + (int) $row->held_paise;
        }
        $this->event($reward, ReferralEvent::EARNINGS_RELEASED, [
            'reason' => $reason, 'hold_ids' => $ids, 'per_host' => $perHost, 'total' => array_sum($perHost),
        ], $admin);
        $this->broadcast(array_keys($perHost));

        return $ids;
    }

    /**
     * @param  list<array{debit_id: int, earning_id: int, host_id: int, consumed: int, debit_units: int, earning_paise: int, held: int}>  $rows
     * @param  array{bound_ledger_entry_id: int, consumed: int, shortfall: int}  $context
     */
    private function insertHolds(Referral $referral, ReferralReward $reward, string $basis, array $rows, array $context): void
    {
        if ($rows === []) {
            return;
        }
        // The callers locked every host wallet in $rows already (lockHostWallets); locking again is a no-op and keeps this safe alone.
        $this->lockHostWallets(array_column($rows, 'host_id'));

        // An earning that ever had a hold on this basis (active or released) is never held again.
        $known = ReferralEarningHold::query()->where('referral_reward_id', $reward->getKey())->where('basis', $basis)
            ->whereIn('earning_ledger_entry_id', array_column($rows, 'earning_id'))->lockForUpdate()->pluck('earning_ledger_entry_id')->flip();

        // Never hold more than the earning is worth, summed over every reward's active holds of that earning.
        $heldNow = [];
        foreach (ReferralEarningHold::query()->whereIn('earning_ledger_entry_id', array_column($rows, 'earning_id'))->where('status', ReferralEarningHold::ACTIVE)
            ->lockForUpdate()->get(['earning_ledger_entry_id', 'held_paise']) as $active) {
            $heldNow[(int) $active->earning_ledger_entry_id] = ($heldNow[(int) $active->earning_ledger_entry_id] ?? 0) + (int) $active->held_paise;
        }

        $ids = [];
        $perHost = [];
        foreach ($rows as $row) {
            if ($known->has($row['earning_id'])) {
                continue;
            }
            $row['held'] = min($row['held'], $row['earning_paise'] - ($heldNow[$row['earning_id']] ?? 0));
            if ($row['held'] <= 0) {
                continue;
            }
            $heldNow[$row['earning_id']] = ($heldNow[$row['earning_id']] ?? 0) + $row['held'];
            $hold = (new ReferralEarningHold)->forceFill([
                'referral_reward_id' => $reward->getKey(), 'host_user_id' => $row['host_id'], 'basis' => $basis,
                'debit_ledger_entry_id' => $row['debit_id'], 'earning_ledger_entry_id' => $row['earning_id'],
                'attributed_coins' => $row['consumed'], 'held_paise' => $row['held'], 'status' => ReferralEarningHold::ACTIVE,
            ]);
            $hold->save();
            $ids[] = (int) $hold->getKey();
            $perHost[$row['host_id']] = ($perHost[$row['host_id']] ?? 0) + $row['held'];
        }
        if ($ids === []) {
            return;
        }

        $this->event($reward, ReferralEvent::EARNINGS_HELD, [
            'basis' => $basis, 'rule' => self::RULE, 'bound_ledger_entry_id' => $context['bound_ledger_entry_id'],
            'consumed' => $context['consumed'], 'shortfall' => $context['shortfall'],
            'hold_ids' => $ids, 'per_host' => $perHost, 'total' => array_sum($perHost),
        ]);
        $this->broadcast(array_keys($perHost));
        Log::warning('Host earnings held for a referral reward review.', ['reward_id' => $reward->getKey(), 'basis' => $basis, 'host_ids' => array_keys($perHost), 'total_paise' => array_sum($perHost)]);
    }

    /** Sum of this host's active holds. With $lock a shared locking read; the caller holds the host's earnings wallet lock. */
    public function activeHeldPaise(int $hostId, bool $lock = false): int
    {
        $query = ReferralEarningHold::query()->where('host_user_id', $hostId)->where('status', ReferralEarningHold::ACTIVE);

        return (int) ($lock ? $query->sharedLock() : $query)->sum('held_paise');
    }

    /** @return Collection<int, ReferralEarningHold> */
    public function activeForHost(int $hostId): Collection
    {
        return ReferralEarningHold::query()->where('host_user_id', $hostId)->where('status', ReferralEarningHold::ACTIVE)->orderBy('id')->get();
    }

    /** @return Collection<int, ReferralEarningHold> */
    public function forReward(int $rewardId): Collection
    {
        return ReferralEarningHold::query()->where('referral_reward_id', $rewardId)->orderBy('id')->get();
    }

    public function hasActive(ReferralReward $reward): bool
    {
        return ReferralEarningHold::query()->where('referral_reward_id', $reward->getKey())->where('status', ReferralEarningHold::ACTIVE)->exists();
    }

    private function coinWalletId(ReferralReward $reward): ?int
    {
        $id = WalletLedgerEntry::query()->whereKey((int) $reward->credit_ledger_entry_id)->value('wallet_account_id');

        return $id === null ? null : (int) $id;
    }

    private function maxEntryId(int $walletId): ?int
    {
        $id = WalletLedgerEntry::query()->where('wallet_account_id', $walletId)->orderByDesc('id')->lockForUpdate()->value('id');

        return $id === null ? null : (int) $id;
    }

    /** @param array<string, mixed> $data */
    private function event(ReferralReward $reward, string $type, array $data, ?AdminUser $admin = null): void
    {
        (new ReferralEvent)->forceFill([
            'referral_id' => $reward->referral_id, 'referral_reward_id' => $reward->getKey(), 'type' => $type,
            'actor_admin_id' => $admin?->getKey(), 'data' => $data,
        ])->save();
    }

    /** @param list<int> $hostIds */
    private function broadcast(array $hostIds): void
    {
        DB::afterCommit(static function () use ($hostIds): void {
            foreach ($hostIds as $hostId) {
                try {
                    event(new MemberPageUpdated((int) $hostId, ['earnings']));
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        });
    }
}
