<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Models\HostPayoutAccount;
use App\Models\ReferralEarningHold;
use App\Models\ReferralEvent;
use App\Models\ReferralReward;
use App\Models\User;
use App\Models\UserRiskSignal;
use App\Services\Referrals\ReferralActionRejected;
use App\Services\Referrals\ReferralEarningsHoldService;
use App\Services\Referrals\ReferralRewardService;
use App\Services\Referrals\UserRiskSignalRecorder;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CoinRevenueSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\Feature\Referrals\Concerns\ReferralHoldFixtures;
use Tests\TestCase;

/** Fix round 4, part A: scoped hold refresh, resolve messages, fingerprint backfill, shared device pruning. */
final class ReferralEarningHoldRound4Test extends TestCase
{
    use ReferralHoldFixtures;
    use RefreshDatabase;

    private const NOTE = 'Checked the case; closing it for the test.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->seed(CoinRevenueSettingsSeeder::class);
        $this->setUpReferrals();
    }

    private function openDispute($purchase): void
    {
        $purchase->forceFill(['dispute_status' => 'open', 'dispute_id' => 'disp_r4', 'disputed_at' => now()])->save();
    }

    /** An open pending-dispute case with a credited reward, no money movement afterwards. @return array{0: \App\Models\Referral, 1: \App\Models\CoinPurchase} */
    private function openCase(): array
    {
        [$referral, $purchase] = $this->rewardedReferrer(0);
        $this->openDispute($purchase);
        $this->assertSame(ReferralRewardService::CASE_OPENED, $this->evaluate($referral));

        return [$referral, $purchase];
    }

    /** Candidates that pass the coin-shortfall pre-filter but whose referrer never paid any host. */
    private function unrelatedCandidates(int $count): array
    {
        $creditEntry = $this->ledgerEntry($this->boy('Anchor'), 'coins', 'credit', 500, 'referral_reward', '0');
        $ids = [];
        foreach (range(1, $count) as $unused) {
            $referral = $this->referral();
            $this->wallets()->coinWallet($referral->referrer); // balance 0 < 500: shortfall
            $reward = (new ReferralReward)->forceFill([
                'referral_id' => $referral->id, 'referrer_user_id' => $referral->referrer_user_id, 'coins' => 500, 'threshold_minor' => 50000,
                'qualifying_minor' => 50000, 'status' => ReferralReward::CREDITED, 'credited_at' => now(), 'credit_ledger_entry_id' => $creditEntry->id,
                'case_status' => ReferralReward::CASE_OPEN, 'case_reason' => ReferralReward::CASE_REASON_DISPUTE_PENDING,
            ]);
            $reward->save();
            $ids[] = $reward->id;
        }

        return $ids;
    }

    // A1 -----------------------------------------------------------------------------------------------------------

    public function test_a1_refresh_holds_the_case_whose_referrer_paid_this_host_behind_many_unrelated_candidates(): void
    {
        $host = $this->girl('Host');
        $unrelated = $this->unrelatedCandidates(55);
        [$referral] = $this->openCase();
        $this->minute($referral->referrer, $host, 90, 1, 300);
        $this->assertSame(0, ReferralEarningHold::query()->count());

        app(ReferralEarningsHoldService::class)->refreshPendingForHost($host->id);

        $hold = ReferralEarningHold::query()->sole();
        $this->assertSame($host->id, (int) $hold->host_user_id);
        $this->assertSame($this->reward($referral)->id, (int) $hold->referral_reward_id);
        $this->assertSame(9_000, (int) $hold->held_paise);
        $this->assertSame([], array_values(array_intersect($unrelated, ReferralEvent::query()->pluck('referral_reward_id')->all())));
    }

    public function test_a1_gifts_and_chat_packs_also_count_as_paying_the_host(): void
    {
        $host = $this->girl('Host');
        [$giftReferral] = $this->openCase();
        $this->gift($giftReferral->referrer, $host, 91, 1, 300);
        [$chatReferral] = $this->openCase();
        $this->chatPack($chatReferral->referrer, $host, 5, 300);

        app(ReferralEarningsHoldService::class)->refreshPendingForHost($host->id);

        $this->assertEqualsCanonicalizing(
            [$this->reward($giftReferral)->id, $this->reward($chatReferral)->id],
            ReferralEarningHold::query()->pluck('referral_reward_id')->map(fn ($id): int => (int) $id)->all(),
        );
    }

    public function test_a1_unrelated_candidates_are_not_touched(): void
    {
        $host = $this->girl('Host');
        $otherHost = $this->girl('Other host');
        $unrelated = $this->unrelatedCandidates(3);
        [$referral] = $this->openCase();
        $this->minute($referral->referrer, $otherHost, 90, 1, 300); // paid another host, not this one
        $before = ['events' => ReferralEvent::query()->count(), 'holds' => ReferralEarningHold::query()->count(), 'money' => $this->moneySnapshot()];

        $sql = [];
        DB::listen(static function ($query) use (&$sql): void {
            $sql[] = $query->sql;
        });
        app(ReferralEarningsHoldService::class)->refreshPendingForHost($host->id);

        $this->assertSame($before, ['events' => ReferralEvent::query()->count(), 'holds' => ReferralEarningHold::query()->count(), 'money' => $this->moneySnapshot()]);
        $this->assertSame([], array_values(array_filter($sql, static fn (string $s): bool => str_contains($s, 'from "referral_codes"'))), 'no candidate is locked');
        $this->assertCount(3, $unrelated);
        // The other host does get the case.
        app(ReferralEarningsHoldService::class)->refreshPendingForHost($otherHost->id);
        $this->assertSame(1, ReferralEarningHold::query()->count());
    }

    public function test_a1_a_case_that_already_holds_earnings_of_this_host_is_refreshed_without_a_new_payment(): void
    {
        $host = $this->girl('Host');
        $otherHost = $this->girl('Other host');
        [$referral] = $this->openCase();
        // Holds exist for this host, but the referrer has no call, gift or chat purchase after the reward credit.
        $this->makeHold($host, 5_000, $this->reward($referral));

        $locked = function (int $hostId): bool {
            $sql = [];
            DB::listen(static function ($query) use (&$sql): void {
                $sql[] = str_replace('`', '"', $query->sql);
            });
            app(ReferralEarningsHoldService::class)->refreshPendingForHost($hostId);

            return array_filter($sql, static fn (string $s): bool => str_contains($s, 'from "referral_codes"')) !== [];
        };

        $this->assertFalse($locked($otherHost->id), 'a host with no hold and no payment is not a candidate');
        $this->assertTrue($locked($host->id), 'the active hold of this host makes the case a candidate');
    }

    public function test_a1_one_failing_candidate_does_not_stop_the_next(): void
    {
        $host = $this->girl('Host');
        [$first] = $this->openCase();
        [$second] = $this->openCase();
        $this->minute($first->referrer, $host, 90, 1, 300);
        $this->minute($second->referrer, $host, 91, 1, 300);
        $failing = $this->reward($first)->id;
        ReferralEvent::creating(static function (ReferralEvent $event) use ($failing): void {
            if ((int) $event->referral_reward_id === $failing) {
                throw new RuntimeException('boom');
            }
        });

        app(ReferralEarningsHoldService::class)->refreshPendingForHost($host->id);

        $hold = ReferralEarningHold::query()->sole();
        $this->assertSame($this->reward($second)->id, (int) $hold->referral_reward_id);
    }

    // A2 -----------------------------------------------------------------------------------------------------------

    public function test_a2_resolving_an_open_dispute_without_holds_names_the_dispute_not_released_earnings(): void
    {
        [$referral] = $this->openCase();
        $reward = $this->reward($referral);
        $this->loginWithPermissions(['referrals.view', 'referrals.manage']);

        $this->postJson('/admin/referrals/rewards/'.$reward->id.'/resolve-case', ['note' => self::NOTE])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['referral' => "This case's payment dispute is still open; resolving it needs a payout approver (withdrawals.approve)."]);

        $this->assertSame(ReferralActionRejected::RESOLVE_OPEN_DISPUTE_NEEDS_PAYOUT_APPROVER, 'resolve_open_dispute_needs_payout_approver');
        $this->assertSame(ReferralReward::CASE_OPEN, $reward->fresh()->case_status);
    }

    public function test_a2_resolving_a_case_with_holds_keeps_the_release_message(): void
    {
        $hold = $this->makeHold($this->girl('Host'), 5_000);
        $this->loginWithPermissions(['referrals.view', 'referrals.manage']);

        $response = $this->postJson('/admin/referrals/rewards/'.$hold->referral_reward_id.'/resolve-case', ['note' => self::NOTE]);

        $response->assertStatus(422)->assertJsonValidationErrors('referral');
        $this->assertStringContainsString('releases held host earnings', (string) $response->json('errors.referral.0'));
    }

    // A3 -----------------------------------------------------------------------------------------------------------

    public function test_a3_the_backfill_skips_a_row_with_corrupt_ciphertext_and_fills_the_rest(): void
    {
        $ids = [];
        foreach (['123456789012', '223456789012', '323456789012'] as $number) {
            $host = User::factory()->acceptedHostTerms()->create();
            $ids[] = HostPayoutAccount::query()->forceCreate([
                'user_id' => $host->id, 'account_holder_name' => 'Holder', 'bank_name' => 'Example Bank', 'account_number' => $number,
                'account_number_last4' => substr($number, -4), 'ifsc_code' => 'ABCD0123456', 'verification_status' => 'verified', 'verified_at' => now(),
            ])->id;
        }
        DB::table('host_payout_accounts')->where('id', $ids[0])->update(['account_number' => 'not-a-valid-ciphertext']);

        $this->artisan('payouts:fingerprint-backfill', ['--chunk' => 1])->expectsOutputToContain('2 account(s) fingerprinted, 1 skipped.')->assertSuccessful();

        $this->assertNull(DB::table('host_payout_accounts')->where('id', $ids[0])->value('account_fingerprint'));
        $this->assertNotNull(DB::table('host_payout_accounts')->where('id', $ids[1])->value('account_fingerprint'));
        $this->assertNotNull(DB::table('host_payout_accounts')->where('id', $ids[2])->value('account_fingerprint'));
    }

    // A4 -----------------------------------------------------------------------------------------------------------

    public function test_a4_fresh_shared_device_ids_cannot_push_out_the_oldest_shared_device(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $recorder = app(UserRiskSignalRecorder::class);
        $hash = static fn (string $raw): string => (string) UserRiskSignalRecorder::fingerprint(UserRiskSignal::DEVICE, $raw);
        $share = static function (string $raw) use ($other, $hash): void {
            DB::table('user_risk_signals')->insert(['user_id' => $other->id, 'kind' => UserRiskSignal::DEVICE, 'value_hmac' => $hash($raw), 'first_seen_at' => now(), 'last_seen_at' => now()]);
        };

        foreach (['first-1', 'first-2', 'first-3'] as $raw) {
            $this->travel(1)->minutes();
            $recorder->record($user->id, UserRiskSignal::DEVICE, $raw);
        }
        $this->travel(1)->minutes();
        $share('real-shared');
        $recorder->record($user->id, UserRiskSignal::DEVICE, 'real-shared');
        Log::spy();
        foreach (range(1, 50) as $i) {
            $this->travel(1)->minutes();
            $share("fresh-{$i}");
            $recorder->record($user->id, UserRiskSignal::DEVICE, "fresh-{$i}");
        }

        $kept = UserRiskSignal::query()->where('user_id', $user->id)->where('kind', UserRiskSignal::DEVICE)->pluck('value_hmac')->all();
        $this->assertContains($hash('real-shared'), $kept);
        $this->assertContains($hash('first-1'), $kept);
        $this->assertContains($hash('fresh-50'), $kept);
        $this->assertContains($hash('fresh-39'), $kept);
        $this->assertNotContains($hash('fresh-40'), $kept, 'a shared id beyond the 40 oldest shared and the newest ten is pruned');
        $this->assertCount(3 + 10 + UserRiskSignalRecorder::MAX_SHARED_DEVICES, $kept);
        Log::shouldHaveReceived('info')->withArgs(static fn (string $message, array $context = []): bool => $message === 'Shared device risk signals were pruned.' && ! str_contains(json_encode($context), 'fresh'))->atLeast()->once();
    }
}
