<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Models\ReferralEarningHold;
use App\Services\Calls\CallBillingService;
use App\Services\Referrals\ReferralEarningsHoldService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Referrals\Concerns\ReferralHoldFixtures;
use Tests\TestCase;

/** A call minute refunded by the short call grace refund (key :reversal, type call_grace_refund) paid nobody: no referral hold. */
final class ReferralGraceRefundHoldTest extends TestCase
{
    use ReferralHoldFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->setUpReferrals();
    }

    public function test_a_grace_refunded_minute_is_not_held_like_an_unstarted_minute_reversal(): void
    {
        [$referral, $purchase] = $this->rewardedReferrer(0);
        $host = $this->girl();
        $boy = $referral->referrer;
        $this->minute($boy, $host, 5, 1, 100);
        $this->minute($boy, $host, 5, 2, 100);
        $this->wallets()->credit($this->wallets()->coinWallet($boy), 100, 'call:5:minute:1:reversal', CallBillingService::GRACE_REFUND, '5', 'Refund of call minute 1: call ended within 10 seconds.');
        $this->refundPurchase($purchase, 50000);

        $this->evaluate($referral);

        $this->assertSame(100, $this->reward($referral)->reversal_shortfall);
        $hold = ReferralEarningHold::query()->sole();
        $this->assertSame(3000, (int) $hold->held_paise);
        $this->assertStringContainsString(':minute:2', (string) DB::table('wallet_ledger_entries')->where('id', $hold->debit_ledger_entry_id)->value('idempotency_key'));
        $this->assertInstanceOf(ReferralEarningsHoldService::class, $this->holds());
    }

    private function holds(): ReferralEarningsHoldService
    {
        return app(ReferralEarningsHoldService::class);
    }
}
