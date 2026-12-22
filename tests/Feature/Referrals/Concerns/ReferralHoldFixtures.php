<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals\Concerns;

use App\Models\CoinPurchase;
use App\Models\Referral;
use App\Models\ReferralEarningHold;
use App\Models\ReferralReward;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Wallet\HostEarningsCreditService;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Support\Facades\DB;

/** Builds referral reward scenarios with real wallet postings (same idempotency keys the money services write) and direct hold rows. */
trait ReferralHoldFixtures
{
    use ReferralFixtures;

    private int $spendSequence = 0;

    protected function wallets(): MemberWalletService
    {
        return app(MemberWalletService::class);
    }

    protected function seedCoins(User $user, int $coins): void
    {
        $this->wallets()->credit($this->wallets()->coinWallet($user), $coins, 'seed-'.$user->id.'-'.(++$this->spendSequence), 'seed', (string) $this->spendSequence, 'Seed');
    }

    /** Referrer with $start coins, a friend who paid Rs 500 and the 500-coin reward credited. @return array{0: Referral, 1: CoinPurchase} */
    protected function rewardedReferrer(int $start): array
    {
        $referral = $this->referral();
        if ($start > 0) {
            $this->seedCoins($referral->referrer, $start);
        }
        $purchase = $this->paid($referral->referred, 50000);
        $this->assertSame('credited', $this->evaluate($referral));

        return [$referral, $purchase];
    }

    protected function refundPurchase(CoinPurchase $purchase, int $amountMinor): void
    {
        $purchase->forceFill(['refunded_minor' => $purchase->refunded_minor + $amountMinor, 'status' => CoinPurchase::REFUNDED])->save();
    }

    /** Call minute: the coin debit and the host's earning (30 paise per coin), keys as CallBillingService writes them. */
    protected function minute(User $referrer, User $host, int $callId, int $minute, int $coins): void
    {
        $key = "call:{$callId}:minute:{$minute}";
        $this->wallets()->debit($this->wallets()->coinWallet($referrer), $coins, $key, 'call_minute', (string) $callId, 'Call minute');
        app(HostEarningsCreditService::class)->credit($host, $coins * 30, $key.':earning', 'call_minute_earning', (string) $callId, 'Minute share');
    }

    protected function gift(User $referrer, User $host, int $callId, int $giftId, int $coins): void
    {
        $key = "call:{$callId}:gift:{$giftId}";
        $this->wallets()->debit($this->wallets()->coinWallet($referrer), $coins, $key, 'call_gift', (string) $callId, 'Gift');
        app(HostEarningsCreditService::class)->credit($host, $coins * 30, $key.':earning', 'call_gift_earning', (string) $callId, 'Gift share');
    }

    protected function chatPack(User $referrer, User $host, int $grantId, int $coins): void
    {
        $this->wallets()->debit($this->wallets()->coinWallet($referrer), $coins, 'chat-pack-'.$grantId, 'chat_message_allowance', (string) $grantId, 'Chat pack');
        app(HostEarningsCreditService::class)->credit($host, $coins * 30, 'chat-extension:'.$grantId.':earning', 'chat_extension_earning', (string) $grantId, 'Chat share');
    }

    protected function spotlight(User $referrer, int $coins): void
    {
        $this->wallets()->debit($this->wallets()->coinWallet($referrer), $coins, 'spotlight-'.(++$this->spendSequence), 'spotlight_booking', (string) $this->spendSequence, 'Spotlight');
    }

    protected function topUp(User $user, int $coins): void
    {
        $this->wallets()->credit($this->wallets()->coinWallet($user), $coins, 'topup-'.(++$this->spendSequence), 'coin_purchase', (string) $this->spendSequence, 'Top up');
    }

    /** The worked example of the design: host plan 30%, referrer 300 coins, reward 500. @return array{0: Referral, 1: CoinPurchase, 2: array<string, User>} */
    protected function workedExample(bool $withTopUpBeforeReversal = false): array
    {
        [$referral, $purchase] = $this->rewardedReferrer(300);
        $hosts = ['h1' => $this->girl('H1'), 'h2' => $this->girl('H2'), 'h3' => $this->girl('H3')];
        $boy = $referral->referrer;
        $this->gift($boy, $hosts['h1'], 1, 1, 200);
        foreach ([1, 2, 3, 4] as $minute) {
            $this->minute($boy, $hosts['h2'], 2, $minute, 100);
        }
        $this->topUp($boy, 1000);
        $this->chatPack($boy, $hosts['h3'], 9, 150);
        $this->gift($boy, $hosts['h1'], 3, 2, 950);
        if ($withTopUpBeforeReversal) {
            $this->topUp($boy, 200);
        }

        return [$referral, $purchase, $hosts];
    }

    /** @return array<int, int> host id => active held paise */
    protected function heldByHost(?ReferralReward $reward = null, string $status = ReferralEarningHold::ACTIVE): array
    {
        return ReferralEarningHold::query()->where('status', $status)->when($reward !== null, fn ($query) => $query->where('referral_reward_id', $reward->id))
            ->selectRaw('host_user_id, SUM(held_paise) as held')->groupBy('host_user_id')->pluck('held', 'host_user_id')->map(fn ($v): int => (int) $v)->all();
    }

    /** @return array{wallets: array<int, int>, ledger: int} money snapshot: every wallet balance and the ledger size */
    protected function moneySnapshot(): array
    {
        return ['wallets' => WalletAccount::query()->orderBy('id')->pluck('balance_units', 'id')->map(fn ($v): int => (int) $v)->all(), 'ledger' => WalletLedgerEntry::query()->count()];
    }

    /** A direct active hold of $paise for $host, on a fresh reversed reward with an open case (for withdrawal and page tests). */
    protected function makeHold(User $host, int $paise, ?ReferralReward $reward = null, string $status = ReferralEarningHold::ACTIVE): ReferralEarningHold
    {
        if ($reward === null) {
            $referral = $this->referral();
            $reward = (new ReferralReward)->forceFill([
                'referral_id' => $referral->id, 'referrer_user_id' => $referral->referrer_user_id, 'coins' => 500, 'threshold_minor' => 50000,
                'qualifying_minor' => 50000, 'status' => ReferralReward::REVERSED, 'credited_at' => now(), 'reversed_units' => 100,
                'reversal_shortfall' => 400, 'reversal_reason' => 'refund', 'reversed_at' => now(), 'case_status' => ReferralReward::CASE_OPEN,
                'case_reason' => ReferralReward::CASE_REASON_REVERSAL,
            ]);
            $reward->save();
        }
        $n = ++$this->spendSequence;
        $debit = $this->ledgerEntry(User::query()->findOrFail($reward->referrer_user_id), 'coins', 'debit', 100, 'call_minute', '77');
        DB::table('wallet_ledger_entries')->where('id', $debit->id)->update(['idempotency_key' => "call:77:minute:{$n}"]);
        $earning = $this->ledgerEntry($host, 'earnings', 'credit', $paise, 'call_minute_earning', '77');

        $hold = (new ReferralEarningHold)->forceFill([
            'referral_reward_id' => $reward->id, 'host_user_id' => $host->id, 'basis' => ReferralEarningHold::BASIS_REVERSAL,
            'debit_ledger_entry_id' => $debit->id, 'earning_ledger_entry_id' => $earning->id, 'attributed_coins' => 100, 'held_paise' => $paise,
            'status' => $status, 'released_at' => $status === ReferralEarningHold::RELEASED ? now() : null,
            'release_reason' => $status === ReferralEarningHold::RELEASED ? ReferralEarningHold::REASON_CASE_RESOLVED : null,
        ]);
        $hold->save();

        return $hold;
    }
}
