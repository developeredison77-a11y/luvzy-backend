<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Events\AdminUsersUpdated;
use App\Events\MemberPageUpdated;
use App\Models\CoinPurchase;
use App\Models\PaymentAlert;
use App\Models\User;
use App\Services\Calls\CallService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Protects host earnings from refund / chargeback fraud (one person paying with a boy account, cashing out with a girl
 * account, then reversing the payment):
 *
 * - When a coin purchase is refunded after its coins were spent, or the buyer opens a chargeback, every host paid with
 *   that buyer's coins since the purchase is put on hold: she cannot request a withdrawal and an administrator cannot
 *   approve one until an administrator reviews and releases the hold (audited).
 * - On a chargeback the buyer's coin spending pauses (chat packs, Spotlight, calls), so disputed coins cannot be spent
 *   further. Buying coins, refund clawbacks and admin corrections keep working. Winning the dispute lifts the pause
 *   when no other chargeback of theirs is open; an administrator can also lift it (audited).
 */
final class EarningsHoldService
{
    /** Reason stored when a chargeback pauses spending; only such pauses lift automatically when the dispute is won. */
    public const CHARGEBACK_PAUSE_REASON = 'A chargeback on one of your coin purchases is being reviewed.';

    /** Alert rule: a host was already paid out for money that was refunded or charged back afterwards (count = paise paid out). */
    public const RULE_REVERSAL_AFTER_PAYOUT = 'reversal_after_payout';

    /** @return list<int> */
    public function hostsPaidBy(CoinPurchase $purchase): array
    {
        $buyerId = $purchase->user_id === null ? null : (int) $purchase->user_id;
        if ($buyerId === null) {
            return [];
        }
        $since = $purchase->paid_at ?? $purchase->created_at;

        $chatHosts = DB::table('chat_message_allowance_grants')
            ->join('chat_conversations', 'chat_conversations.id', '=', 'chat_message_allowance_grants.conversation_id')
            ->where('chat_conversations.boy_user_id', $buyerId)
            ->where('chat_message_allowance_grants.coins_charged', '>', 0)
            // A pack opens before it is paid: what counts is when its coins were taken, not when it was opened.
            ->when($since !== null, fn ($query) => $query->whereRaw('COALESCE(chat_message_allowance_grants.paid_at, chat_message_allowance_grants.created_at) >= ?', [$since]))
            ->pluck('chat_message_allowance_grants.host_user_id');
        $callHosts = DB::table('call_sessions')
            ->where('caller_id', $buyerId)
            ->where('coins_charged', '>', 0)
            ->when($since !== null, fn ($query) => $query->where('created_at', '>=', $since))
            // Preserve legacy calls recorded without minute ledger entries. Once minute entries exist, use their
            // actual posting and reversal state instead of the aggregate call amount.
            ->whereNotExists(function ($query) use ($buyerId): void {
                $query->selectRaw('1')->from('wallet_ledger_entries as legacy_debit')
                    ->join('wallet_accounts as legacy_wallet', 'legacy_wallet.id', '=', 'legacy_debit.wallet_account_id')
                    ->where('legacy_wallet.user_id', $buyerId)->where('legacy_wallet.asset_type', 'coins')
                    ->where('legacy_debit.direction', 'debit')->where('legacy_debit.reference_type', 'call_minute')
                    ->whereColumn('legacy_debit.reference_id', 'call_sessions.id');
            })
            ->pluck('callee_id');
        // Calls can begin before the purchase and consume the new coins in a later minute. Match debit ledger entries
        // to the caller's own calls, excluding minutes which were subsequently reversed.
        $callIds = [];
        DB::table('wallet_ledger_entries as debit')
            ->join('wallet_accounts as wallet', 'wallet.id', '=', 'debit.wallet_account_id')
            ->where('wallet.user_id', $buyerId)->where('wallet.asset_type', 'coins')
            ->where('debit.direction', 'debit')->where('debit.reference_type', 'call_minute')->where('debit.units', '>', 0)
            ->when($since !== null, fn ($query) => $query->where('debit.created_at', '>=', $since))
            ->select('debit.id', 'debit.reference_id', 'debit.idempotency_key')->orderBy('debit.id')
            ->chunkById(500, function ($minutes) use (&$callIds): void {
                $reversals = DB::table('wallet_ledger_entries')->whereIn('idempotency_key', $minutes->map(fn ($entry) => $entry->idempotency_key.':reversal')->all())
                    ->pluck('idempotency_key')->flip();
                foreach ($minutes as $entry) {
                    if (! $reversals->has($entry->idempotency_key.':reversal') && is_string($entry->reference_id) && ctype_digit($entry->reference_id)) {
                        $callIds[$entry->reference_id] = $entry->reference_id;
                    }
                }
            }, 'debit.id', 'id');
        $minuteHosts = collect();
        foreach (array_chunk(array_values($callIds), 500) as $chunk) {
            $minuteHosts = $minuteHosts->merge(DB::table('call_sessions')->where('caller_id', $buyerId)->whereIn('id', $chunk)->pluck('callee_id'));
        }

        // Gifts carry their own sender, recipient and posting time, so no call-level lookup is needed.
        $giftHosts = DB::table('call_gifts')
            ->where('sender_user_id', $buyerId)
            ->when($since !== null, fn ($query) => $query->where('created_at', '>=', $since))
            ->pluck('recipient_user_id');

        return $chatHosts->merge($callHosts)->merge($minuteHosts)->merge($giftHosts)->filter()->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all();
    }

    /**
     * Stabilize recipients before taking a buyer wallet lock. A concurrent spend can add a host while we wait;
     * retry without writes so users are always locked before wallets. Caller supplies a locking purchase callback.
     *
     * @template T
     *
     * @param  callable(CoinPurchase): T  $settle
     * @return T
     */
    public function withProtectedPurchase(CoinPurchase $purchase, callable $settle): mixed
    {
        $known = $this->hostsPaidBy($purchase);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $missing = [];
            $result = DB::transaction(function () use ($purchase, $settle, $known, &$missing): mixed {
                $locked = CoinPurchase::query()->lockForUpdate()->findOrFail($purchase->getKey());
                $ids = $known;
                if ($locked->user_id !== null) {
                    $ids[] = (int) $locked->user_id;
                }
                $ids = array_values(array_unique($ids));
                sort($ids, SORT_NUMERIC);
                User::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
                if ($locked->user_id !== null) {
                    app(MemberWalletService::class)->coinWallet((int) $locked->user_id, lock: true);
                }
                $missing = array_values(array_diff($this->hostsPaidBy($locked), $known));
                if ($missing !== []) {
                    return null;
                }

                return $settle($locked);
            }, 3);
            if ($missing === []) {
                return $result;
            }
            $known = array_values(array_unique([...$known, ...$missing]));
        }

        throw new RuntimeException('Could not stabilize payment protection recipients; retry the event.');
    }

    /** @return list<int> hosts newly put on hold */
    public function holdHostsPaidBy(CoinPurchase $purchase, string $reason): array
    {
        $hostIds = $this->hostsPaidBy($purchase);
        if ($hostIds === []) {
            return [];
        }

        $this->recordRealizedLoss($purchase, $hostIds);

        $held = User::query()->whereIn('id', $hostIds)->whereNull('earnings_held_at')->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($held !== []) {
            User::query()->whereIn('id', $held)->update(['earnings_held_at' => now(), 'earnings_hold_reason' => mb_substr($reason, 0, 255)]);
            AdminUsersUpdated::dispatch($held, ['earnings_held_at']); // the query builder bypasses the User observer
            foreach ($held as $heldId) {
                event(new MemberPageUpdated($heldId, ['earnings']));
            }
            Log::warning('Host earnings put on hold after a payment reversal.', ['purchase_id' => $purchase->getKey(), 'host_ids' => $held]);
        }

        return $held;
    }

    /**
     * A reversal that arrives after a host was already paid cannot be held: record the loss that is already out of the door.
     * One alert per purchase and host (amount = paise of completed withdrawals paid since the purchase). Alerts only.
     *
     * @param  list<int>  $hostIds
     */
    private function recordRealizedLoss(CoinPurchase $purchase, array $hostIds): void
    {
        $paidAt = $purchase->paid_at ?? $purchase->created_at;
        if ($paidAt === null) {
            return;
        }
        $paidOut = DB::table('withdrawal_requests')->whereIn('user_id', $hostIds)->where('status', 'completed')->where('completed_at', '>=', $paidAt)
            ->selectRaw('user_id, SUM(COALESCE(net_payable_minor, amount_minor)) as paise')->groupBy('user_id')->pluck('paise', 'user_id');
        foreach ($paidOut as $hostId => $paise) {
            $exists = PaymentAlert::query()->where('rule', self::RULE_REVERSAL_AFTER_PAYOUT)->where('user_id', $hostId)->where('coin_purchase_id', $purchase->getKey())->exists();
            if ($exists || (int) $paise <= 0) {
                continue;
            }
            PaymentAlert::query()->create([
                'user_id' => (int) $hostId, 'coin_purchase_id' => $purchase->getKey(), 'rule' => self::RULE_REVERSAL_AFTER_PAYOUT,
                'count' => (int) $paise, 'window_minutes' => 0, 'status' => PaymentAlert::OPEN, 'first_seen_at' => now(), 'last_seen_at' => now(),
            ]);
            Log::warning('A payment reversal arrived after the host was paid.', ['purchase_id' => $purchase->getKey(), 'host_id' => (int) $hostId, 'paid_out_paise' => (int) $paise]);
        }
    }

    /** The buyer cannot spend coins while a chargeback is open. */
    public function pauseBuyerSpending(CoinPurchase $purchase): void
    {
        if ($purchase->user_id === null) {
            return;
        }
        $paused = User::query()->whereKey($purchase->user_id)->whereNull('coin_spending_paused_at')
            ->update(['coin_spending_paused_at' => now(), 'coin_spending_pause_reason' => self::CHARGEBACK_PAUSE_REASON]);
        if ($paused > 0) {
            AdminUsersUpdated::dispatch([$purchase->user_id], ['coin_spending_paused_at']);
            event(new MemberPageUpdated((int) $purchase->user_id, ['wallet', 'chat']));
            Log::warning('Coin spending paused after a chargeback.', ['purchase_id' => $purchase->getKey(), 'user_id' => $purchase->user_id]);
        }
    }

    /** A won dispute lifts the pause, unless another of the buyer's purchases still has an open or lost chargeback. */
    public function resumeBuyerSpendingIfClear(CoinPurchase $purchase): void
    {
        if ($purchase->user_id === null) {
            return;
        }
        $stillDisputed = CoinPurchase::query()->where('user_id', $purchase->user_id)->whereIn('dispute_status', ['open', 'under_review', 'action_required', 'lost'])->exists();
        if (! $stillDisputed) {
            // A pause an administrator set by hand (any other reason) stays until an administrator lifts it.
            $resumed = User::query()->whereKey($purchase->user_id)->where('coin_spending_pause_reason', self::CHARGEBACK_PAUSE_REASON)
                ->update(['coin_spending_paused_at' => null, 'coin_spending_pause_reason' => null]);
            if ($resumed > 0) {
                $userId = (int) $purchase->user_id;
                AdminUsersUpdated::dispatch([$userId], ['coin_spending_paused_at']);
                event(new MemberPageUpdated($userId, ['wallet', 'chat']));
                DB::afterCommit(static fn () => app(CallService::class)->refreshCallsAfterCoinsAvailable($userId));
            }
        }
    }

    /** Checked inside every coin-spending transaction (chat packs, Spotlight, starting and billing calls). */
    public function spendingPaused(User|int $user): bool
    {
        $id = $user instanceof User ? (int) $user->getKey() : $user;

        return User::query()->whereKey($id)->whereNotNull('coin_spending_paused_at')->exists();
    }

    /** Current MySQL read for a charge path that already locked this user before its wallet or other financial rows. */
    public function spendingPausedAfterUserLock(User|int $user): bool
    {
        $id = $user instanceof User ? (int) $user->getKey() : $user;
        $current = User::query()->whereKey($id)->lockForUpdate()->first(['coin_spending_paused_at']);

        return $current === null || $current->coin_spending_paused_at !== null;
    }

    public function isHeld(User $host): bool
    {
        return $host->earnings_held_at !== null;
    }
}
