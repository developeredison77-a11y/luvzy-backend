<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Models\CoinPurchase;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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

    /** @return list<int> hosts newly put on hold */
    public function holdHostsPaidBy(CoinPurchase $purchase, string $reason): array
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
            ->when($since !== null, fn ($query) => $query->where('chat_message_allowance_grants.created_at', '>=', $since))
            ->pluck('chat_message_allowance_grants.host_user_id');
        $callHosts = DB::table('call_sessions')
            ->where('caller_id', $buyerId)
            ->where('coins_charged', '>', 0)
            ->when($since !== null, fn ($query) => $query->where('created_at', '>=', $since))
            ->pluck('callee_id');
        $hostIds = $chatHosts->merge($callHosts)->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all();
        if ($hostIds === []) {
            return [];
        }

        $held = User::query()->whereIn('id', $hostIds)->whereNull('earnings_held_at')->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($held !== []) {
            User::query()->whereIn('id', $held)->update(['earnings_held_at' => now(), 'earnings_hold_reason' => mb_substr($reason, 0, 255)]);
            Log::warning('Host earnings put on hold after a payment reversal.', ['purchase_id' => $purchase->getKey(), 'host_ids' => $held]);
        }

        return $held;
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
            User::query()->whereKey($purchase->user_id)->where('coin_spending_pause_reason', self::CHARGEBACK_PAUSE_REASON)
                ->update(['coin_spending_paused_at' => null, 'coin_spending_pause_reason' => null]);
        }
    }

    /** Checked inside every coin-spending transaction (chat packs, Spotlight, starting and billing calls). */
    public function spendingPaused(User|int $user): bool
    {
        $id = $user instanceof User ? (int) $user->getKey() : $user;

        return User::query()->whereKey($id)->whereNotNull('coin_spending_paused_at')->exists();
    }

    public function isHeld(User $host): bool
    {
        return $host->earnings_held_at !== null;
    }
}
