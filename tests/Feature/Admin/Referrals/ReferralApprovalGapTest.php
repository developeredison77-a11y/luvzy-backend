<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Referrals;

use App\Jobs\SendNotificationPush;
use App\Models\AdminAuditLog;
use App\Models\ReferralEvent;
use App\Models\ReferralReward;
use App\Models\UserNotification;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Services\Referrals\ReferralRewardService;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Referrals\Concerns\ReferralFixtures;
use Tests\TestCase;

/** Extra proof for the "every referral reward needs admin approval" rule: reject moves no money, approve is once, rollback sends nothing, members cannot decide. */
final class ReferralApprovalGapTest extends TestCase
{
    use ReferralFixtures;
    use RefreshDatabase;

    private const NOTE = 'Checked the payments and the friend; decision recorded.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->seed(NotificationTemplateSeeder::class);
        $this->setUpReferrals();
    }

    private function walletSnapshot(int $userId): array
    {
        return WalletAccount::query()->where('user_id', $userId)->orderBy('id')->get(['id', 'asset_type', 'balance_units', 'updated_at'])->toArray();
    }

    public function test_a_rejected_reward_writes_no_ledger_entry_and_leaves_the_wallet_untouched(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 50000);
        $this->evaluate($referral);
        $reward = $this->reward($referral);
        $ledgerBefore = WalletLedgerEntry::query()->count();
        $walletBefore = $this->walletSnapshot($referral->referrer_user_id);

        $this->loginAs('finance-manager');
        $this->post('/admin/referrals/rewards/'.$reward->id.'/void', ['note' => self::NOTE])->assertRedirect()->assertSessionHas('success');

        $fresh = $reward->fresh();
        $this->assertSame(ReferralReward::VOIDED, $fresh->status);
        $this->assertNull($fresh->credit_ledger_entry_id);
        $this->assertNull($fresh->credited_at);
        $this->assertSame($ledgerBefore, WalletLedgerEntry::query()->count());
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'referral_reward')->count());
        $this->assertSame($walletBefore, $this->walletSnapshot($referral->referrer_user_id));
        $this->assertSame(0, $this->coins($referral->referrer));
        $this->assertSame(0, ReferralEvent::query()->where('type', ReferralEvent::REWARD_CREDITED)->count());

        // Final: a later approval is refused and still moves nothing.
        $this->postJson('/admin/referrals/rewards/'.$reward->id.'/approve', ['note' => self::NOTE])->assertStatus(422);
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'referral_reward')->count());
        $this->assertSame(0, $this->coins($referral->referrer));
    }

    public function test_approving_twice_over_http_credits_once_and_audits_the_refused_second_attempt(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 50000);
        $this->evaluate($referral);
        $reward = $this->reward($referral);
        $this->loginAs('finance-manager');

        $this->post('/admin/referrals/rewards/'.$reward->id.'/approve', ['note' => self::NOTE])->assertRedirect()->assertSessionHas('success');
        $this->postJson('/admin/referrals/rewards/'.$reward->id.'/approve', ['note' => self::NOTE])->assertStatus(422)->assertJsonValidationErrors('referral');

        $this->assertSame(500, $this->coins($referral->referrer));
        $this->assertSame(1, WalletLedgerEntry::query()->where('reference_type', 'referral_reward')->count());
        $this->assertSame(1, ReferralEvent::query()->where('type', ReferralEvent::REWARD_APPROVED)->count());
        $audits = AdminAuditLog::query()->where('action', 'referrals.reward.approved')->orderBy('id')->get();
        $this->assertSame(['succeeded', 'failed'], $audits->pluck('result')->all());
        $this->assertSame(['refused' => 'not_pending_review'], $audits->last()->after_values);
    }

    public function test_a_rolled_back_evaluation_sends_no_pending_notification_and_creates_no_reward(): void
    {
        Queue::fake();
        $referral = $this->referral();
        $this->paid($referral->referred, 50000);

        DB::beginTransaction();
        $this->assertSame(ReferralRewardService::HELD, $this->evaluate($referral));
        $this->assertSame(0, UserNotification::query()->where('template_key', 'referral_reward_pending')->count(), 'notified before commit');
        DB::rollBack();

        $this->assertNull($this->reward($referral));
        $this->assertSame(0, UserNotification::query()->where('template_key', 'referral_reward_pending')->count());
        Queue::assertNotPushed(SendNotificationPush::class);
    }

    public function test_guests_and_member_sessions_cannot_approve_or_reject(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 50000);
        $this->evaluate($referral);
        $reward = $this->reward($referral);
        $approve = '/admin/referrals/rewards/'.$reward->id.'/approve';
        $void = '/admin/referrals/rewards/'.$reward->id.'/void';

        // No session at all.
        $this->post($approve, ['note' => self::NOTE])->assertRedirect(route('admin.login'));
        $this->post($void, ['note' => self::NOTE])->assertRedirect(route('admin.login'));

        // A signed-in member (web guard and an API token) is not an admin.
        $member = $referral->referrer;
        $this->actingAs($member)->post($approve, ['note' => self::NOTE])->assertRedirect(route('admin.login'));
        $this->actingAs($member)->post($void, ['note' => self::NOTE])->assertRedirect(route('admin.login'));
        $token = $member->createToken('app')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)->postJson($approve, ['note' => self::NOTE])->assertStatus(401);
        $this->withHeader('Authorization', 'Bearer '.$token)->postJson($void, ['note' => self::NOTE])->assertStatus(401);

        $this->assertSame(ReferralReward::PENDING_REVIEW, $reward->fresh()->status);
        $this->assertSame(0, $this->coins($member));
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference_type', 'referral_reward')->count());
    }

    public function test_an_admin_without_the_manage_permission_cannot_approve_or_reject_even_with_view(): void
    {
        $referral = $this->referral();
        $this->paid($referral->referred, 50000);
        $this->evaluate($referral);
        $reward = $this->reward($referral);
        $this->loginWithPermissions(['referrals.view'], 'viewer-gap@referrals.example.test');

        $this->postJson('/admin/referrals/rewards/'.$reward->id.'/approve', ['note' => self::NOTE])->assertForbidden();
        $this->postJson('/admin/referrals/rewards/'.$reward->id.'/void', ['note' => self::NOTE])->assertForbidden();

        $this->assertSame(ReferralReward::PENDING_REVIEW, $reward->fresh()->status);
        $this->assertSame(0, $this->coins($referral->referrer));
    }
}
