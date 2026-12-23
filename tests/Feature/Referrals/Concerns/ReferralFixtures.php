<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals\Concerns;

use App\Models\AdminUser;
use App\Models\CoinPurchase;
use App\Models\CoinPurchaseRefund;
use App\Models\Referral;
use App\Models\ReferralCode;
use App\Models\ReferralReward;
use App\Models\ReferralSetting;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Referrals\ReferralRewardService;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\AdminFinanceFixtures;

/** Shared setup for the referral reward tests: boys, referrals, Razorpay purchases (test mode), wallet balances. */
trait ReferralFixtures
{
    use AdminFinanceFixtures;

    private int $phoneSequence = 0;

    protected function setUpReferrals(): void
    {
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => 'test_key_secret_value', 'webhook_secret' => 'test_webhook_secret_value',
            'business_name' => 'Luvzy', 'base_url' => 'https://api.razorpay.com/v1', 'timeout' => 5,
            'enabled' => true, 'mode' => 'test', 'currency' => 'INR', 'platforms' => ['website' => true, 'android' => false, 'ios' => false],
        ]]);
        // Payer data fetches never reach the network; a payment without payer data records nothing.
        Http::fake(['api.razorpay.com/*' => Http::response(['status' => 'captured'])]);
    }

    /** Replaces the default gateway stub (the first matching stub wins, so a second Http::fake would never be reached). @param array<string, mixed> $responses */
    protected function fakeGateway(array $responses): void
    {
        Http::swap($factory = new Factory);
        $factory->fake($responses);
    }

    protected function boy(string $name = 'Boy'): User
    {
        $this->phoneSequence++;
        $user = $this->member($name, '+91900000'.str_pad((string) $this->phoneSequence, 4, '0', STR_PAD_LEFT));
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    protected function girl(string $name = 'Girl'): User
    {
        $this->phoneSequence++;
        $user = $this->member($name, '+91800000'.str_pad((string) $this->phoneSequence, 4, '0', STR_PAD_LEFT));
        $user->profile()->create(['account_type' => 'girl', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    protected function referral(?User $referrer = null, ?User $friend = null): Referral
    {
        $referrer ??= $this->boy('Referrer');
        $friend ??= $this->boy('Friend');
        $code = ReferralCode::query()->where('user_id', $referrer->id)->first()
            ?? (new ReferralCode)->forceFill(['user_id' => $referrer->id, 'code' => $this->codeFor($referrer), 'is_active' => true]);
        $code->save();

        $referral = (new Referral)->forceFill([
            'referral_code_id' => $code->id, 'referrer_user_id' => $referrer->id, 'referred_user_id' => $friend->id,
            'referrer_account_type' => 'boy', 'referred_account_type' => 'boy', 'source' => Referral::SOURCE_APP,
        ]);
        $referral->save();

        return $referral->fresh();
    }

    private function codeFor(User $user): string
    {
        return strtoupper(substr(str_pad(dechex($user->id * 7919 + 1048576), 8, 'A', STR_PAD_LEFT), 0, 8));
    }

    /** A paid Razorpay purchase in the current (test) mode. @param array<string, mixed> $attributes */
    protected function paid(User $friend, int $amountMinor, array $attributes = []): CoinPurchase
    {
        return $this->purchase($friend, $attributes + ['amount_minor' => $amountMinor, 'mode' => 'test', 'total_coins' => (int) ($amountMinor / 20)]);
    }

    protected function evaluate(Referral $referral, string $trigger = 'test'): string
    {
        return app(ReferralRewardService::class)->evaluate($referral->id, $trigger);
    }

    /** Every reward is created pending_review; this is the admin approval that credits it (once). */
    protected function approveReward(Referral $referral, string $note = 'Approved after review.'): ReferralReward
    {
        $reward = $this->reward($referral);
        $this->assertNotNull($reward, 'A reward must exist before it can be approved.');

        return app(ReferralRewardService::class)->approve($reward, $this->admin(), $note);
    }

    /** Evaluate a referral that reached the threshold (new rewards are held), then approve the reward: the old "credited" outcome. */
    protected function evaluateAndApprove(Referral $referral, string $trigger = 'test'): ReferralReward
    {
        $this->assertSame(ReferralRewardService::HELD, $this->evaluate($referral, $trigger));

        return $this->approveReward($referral);
    }

    protected function reward(Referral $referral): ?ReferralReward
    {
        return ReferralReward::query()->where('referral_id', $referral->id)->first();
    }

    protected function coins(User $user): int
    {
        return (int) WalletAccount::query()->where('user_id', $user->id)->where('asset_type', 'coins')->value('balance_units');
    }

    /** @param array<string, mixed> $values */
    protected function settings(array $values): void
    {
        ReferralSetting::current()->fill($values)->save();
    }

    protected function admin(): AdminUser
    {
        return AdminUser::query()->create(['name' => 'Referral Admin', 'email' => 'referral-admin-'.uniqid().'@example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
    }

    protected function adminRefund(CoinPurchase $purchase, int $amountMinor, string $status = CoinPurchaseRefund::REQUESTED): CoinPurchaseRefund
    {
        return CoinPurchaseRefund::query()->forceCreate([
            'coin_purchase_id' => $purchase->id, 'idempotency_key' => 'refund-'.uniqid(), 'amount_minor' => $amountMinor,
            'reason' => 'Customer asked for a refund.', 'status' => $status, 'coins_held' => 0,
        ]);
    }
}
