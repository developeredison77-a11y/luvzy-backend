<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Referrals;

use App\Models\AdminAuditLog;
use App\Models\CoinPurchase;
use App\Models\Referral;
use App\Models\ReferralCode;
use App\Models\ReferralEvent;
use App\Models\ReferralReward;
use App\Models\ReferralSetting;
use App\Models\UserRiskSignal;
use App\Models\WalletLedgerEntry;
use App\Services\Referrals\ReferralRewardService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Referrals\Concerns\ReferralFixtures;
use Tests\TestCase;

/** Admin referral pages and actions: lists, detail, approve / void / resolve case / review / note / code switch / settings. */
final class ReferralAdminActionsTest extends TestCase
{
    use ReferralFixtures;
    use RefreshDatabase;

    private const NOTE = 'Checked the payments and the friend; decision recorded.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->setUpReferrals();
    }

    /** A reward held for review (monthly cap 0) for a friend who paid exactly Rs 500. @return array{0: Referral, 1: ReferralReward, 2: CoinPurchase} */
    private function held(): array
    {
        $this->settings(['monthly_cap' => 0]);
        $referral = $this->referral();
        $purchase = $this->paid($referral->referred, 50000);
        $this->assertSame(ReferralRewardService::HELD, $this->evaluate($referral));

        return [$referral, $this->reward($referral), $purchase];
    }

    /** A credited reward whose friend then got a refund: reversed, case open. @return array{0: Referral, 1: ReferralReward} */
    private function reversed(): array
    {
        $referral = $this->referral();
        $purchase = $this->paid($referral->referred, 50000);
        $this->evaluateAndApprove($referral);
        $purchase->forceFill(['refunded_minor' => 100, 'status' => CoinPurchase::PARTIALLY_REFUNDED])->save();
        $this->assertSame(ReferralRewardService::REVERSED, $this->evaluate($referral));

        return [$referral, $this->reward($referral)];
    }

    public function test_index_lists_referrals_with_masked_phones_progress_metrics_and_risk(): void
    {
        [$referral] = $this->held();
        $referral->forceFill(['risk_level' => 'strong', 'risk_flags' => ['shared_device'], 'suspicious' => true])->save();
        $this->loginAs('finance-manager');

        $response = $this->get('/admin/referrals')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Referrals/Index')
            ->where('metrics.invited', 1)->where('metrics.qualified', 1)->where('metrics.pendingReview', 1)->where('metrics.openCases', 0)->where('metrics.coinsCredited', 0)
            ->where('settings.threshold_minor', 50000)->where('settings.reward_coins', 500)->where('settings.monthly_cap', 0)
            ->where('can.settings', true)
            ->where('referrals.total', 1)
            ->where('referrals.data.0.id', $referral->id)
            ->where('referrals.data.0.code', ReferralCode::query()->value('code'))
            ->where('referrals.data.0.qualifyingMinor', 50000)->where('referrals.data.0.thresholdMinor', 50000)
            ->where('referrals.data.0.rewardStatus', 'pending_review')
            ->where('referrals.data.0.riskLevel', 'strong')->where('referrals.data.0.riskFlags', ['shared_device'])->where('referrals.data.0.suspicious', true)
            ->where('referrals.data.0.referrer.phone', fn ($phone) => str_ends_with($phone, substr((string) $referral->referrer->phone_number, -4)) && ! str_contains($phone, '+91900')));
        $content = (string) $response->getContent();
        $this->assertStringNotContainsString((string) $referral->referrer->phone_number, $content);
        $this->assertStringNotContainsString((string) $referral->referred->phone_number, $content);
    }

    public function test_index_filters_by_status_reward_case_suspicious_search_and_dates(): void
    {
        [$held] = $this->held();
        $this->settings(['monthly_cap' => 20]);
        [$reversed] = $this->reversed();
        $plain = $this->referral();
        $held->forceFill(['suspicious' => true])->save();
        $this->loginAs('finance-manager');

        $ids = fn (string $query): array => collect($this->get('/admin/referrals?'.$query)->assertOk()->viewData('page')['props']['referrals']['data'])->pluck('id')->sort()->values()->all();

        $this->assertSame([$held->id, $reversed->id, $plain->id], $ids('sort=created_at&direction=asc'));
        $this->assertSame([$plain->id], $ids('status=pending'));
        $this->assertEqualsCanonicalizing([$held->id, $reversed->id], $ids('status=qualified'));
        $this->assertSame([$held->id], $ids('reward_status=pending_review'));
        $this->assertSame([$reversed->id], $ids('reward_status=reversed'));
        $this->assertSame([$plain->id], $ids('reward_status=none'));
        $this->assertSame([$reversed->id], $ids('open_case=1'));
        $this->assertSame([$held->id], $ids('suspicious=1'));
        $this->assertSame([$plain->id], $ids('search='.urlencode((string) $plain->referrer->phone_number)));
        $this->assertSame([$plain->id], $ids('search='.$plain->code->code));
        $this->assertSame([], $ids('search='.urlencode('%')));
        $this->assertSame([], $ids('from='.now()->addDay()->toDateString()));
    }

    public function test_play_qualified_flag_is_listed_filtered_shown_and_audited_on_approve(): void
    {
        config(['referrals.play_qualified_review_after' => 0]);
        $referrer = $this->boy('Referrer');
        $play = $this->referral($referrer, $this->boy('Play friend'));
        $this->paid($play->referred, 50000, ['provider' => CoinPurchase::PROVIDER_GOOGLE_PLAY]);
        $this->assertSame(ReferralRewardService::HELD, $this->evaluate($play));
        $plain = $this->referral($referrer, $this->boy('Razorpay friend'));
        $this->paid($plain->referred, 50000);
        $this->assertSame(ReferralRewardService::HELD, $this->evaluate($plain));
        $this->approveReward($plain);
        $admin = $this->loginAs('finance-manager');

        $rows = collect($this->get('/admin/referrals')->assertOk()->viewData('page')['props']['referrals']['data'])->keyBy('id');
        $this->assertTrue($rows[$play->id]['playQualified']);
        $this->assertFalse($rows[$plain->id]['playQualified']);
        $filtered = collect($this->get('/admin/referrals?play_qualified=1')->assertOk()->viewData('page')['props']['referrals']['data'])->pluck('id')->all();
        $this->assertSame([$play->id], $filtered);

        $this->get('/admin/referrals/'.$play->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('reward.playQualified', true)->where('reward.holdReasons', [ReferralReward::HOLD_ADMIN_APPROVAL, ReferralReward::HOLD_PLAY_QUALIFIED_LIMIT])
            ->where('events', fn ($events) => collect($events)->contains(fn ($event) => $event['type'] === ReferralEvent::REWARD_HELD && ($event['data']['play_qualified_count'] ?? null) === 0)));

        $reward = $this->reward($play);
        $this->post('/admin/referrals/rewards/'.$reward->id.'/approve', ['note' => self::NOTE])->assertRedirect()->assertSessionHas('success');
        $audit = AdminAuditLog::query()->where('action', 'referrals.reward.approved')->sole();
        $this->assertSame($admin->id, $audit->admin_user_id);
        $this->assertTrue($audit->after_values['play_qualified']);
        $this->assertSame(ReferralReward::CREDITED, $reward->fresh()->status);
        $this->assertSame(1000, $this->coins($referrer));
    }

    public function test_index_rejects_unknown_filters_and_page_sizes(): void
    {
        $this->loginAs('finance-manager');

        foreach (['per_page=25', 'sort=password', 'status=other', 'reward_status=x', 'direction=up', 'play_qualified=maybe'] as $query) {
            $this->getJson('/admin/referrals?'.$query)->assertStatus(422);
        }
        $this->get('/admin/referrals?per_page=50&sort=qualifying_minor&direction=asc')->assertOk();
    }

    public function test_index_query_count_does_not_grow_with_the_number_of_referrals(): void
    {
        $this->referral();
        $this->loginAs('finance-manager');
        $this->get('/admin/referrals')->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/admin/referrals')->assertOk();
        $few = count(DB::getQueryLog());

        for ($i = 0; $i < 6; $i++) {
            $referral = $this->referral();
            $this->paid($referral->referred, 50000);
            $this->evaluate($referral);
        }
        DB::flushQueryLog();
        $this->get('/admin/referrals')->assertOk();

        $this->assertSame($few, count(DB::getQueryLog()));
    }

    public function test_detail_shows_counted_and_excluded_purchases_ledger_events_and_flag_codes_only(): void
    {
        [$referral, , $counted] = $this->held();
        $friend = $referral->referred;
        $demo = $this->purchase($friend, ['provider' => 'demo', 'provider_payment_id' => null, 'amount_minor' => 9900]);
        $legacy = $this->purchase($friend, ['mode' => null, 'amount_minor' => 7700]);
        $sideload = $this->purchase($friend, ['mode' => 'test', 'play_report_status' => CoinPurchase::PLAY_REPORT_SIDELOAD_TEST, 'amount_minor' => 6600]);
        $lost = $this->purchase($friend, ['mode' => 'test', 'dispute_status' => 'lost', 'amount_minor' => 5500]);
        $referral->forceFill(['risk_level' => 'strong', 'risk_flags' => ['shared_device', 'shared_upi']])->save();
        (new UserRiskSignal)->forceFill(['user_id' => $friend->id, 'kind' => 'device', 'value_hmac' => str_repeat('ab', 32), 'first_seen_at' => now(), 'last_seen_at' => now()])->save();
        $this->loginAs('finance-manager');

        $response = $this->get('/admin/referrals/'.$referral->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Referrals/Show')
            ->where('referral.riskFlags', ['shared_device', 'shared_upi'])
            ->where('referral.thresholdMinor', 50000)
            ->where('cumulative.qualifyingMinor', 50000)->where('cumulative.deferred', false)
            ->where('reward.status', 'pending_review')->where('reward.holdReasons', ['admin_approval_required', 'monthly_cap'])
            ->where('reward.noLongerQualifies', false)
            ->where('reward.capUsage', ['month' => 0, 'monthlyCap' => 0, 'lifetime' => 0, 'lifetimeCap' => null, 'approvalReachesCap' => true, 'approvalExceedsCap' => true])
            ->where('reward.canApprove', true)->where('reward.canVoid', true)->where('reward.canResolveCase', false)
            ->where('code.isActive', true)
            ->where('can.manage', true)
            ->where('purchases', function ($purchases) use ($counted, $demo, $legacy, $sideload, $lost): bool {
                $byId = collect($purchases)->keyBy('id');

                return $byId[$counted->id]['counted'] === true && $byId[$counted->id]['reason'] === null
                    && $byId[$demo->id]['counted'] === false && str_contains($byId[$demo->id]['reason'], 'Razorpay')
                    && $byId[$legacy->id]['counted'] === false && str_contains($byId[$legacy->id]['reason'], 'mode')
                    && $byId[$sideload->id]['counted'] === false && str_contains($byId[$sideload->id]['reason'], 'Sideload')
                    && $byId[$lost->id]['counted'] === false && str_contains($byId[$lost->id]['reason'], 'Dispute lost');
            })
            ->where('events', fn ($events) => collect($events)->pluck('type')->contains('reward_held')));
        $content = (string) $response->getContent();
        $this->assertStringNotContainsString(str_repeat('ab', 32), $content);
        $this->assertStringNotContainsString('value_hmac', $content);
        $this->assertStringNotContainsString((string) $friend->phone_number, $content);
        $this->assertStringNotContainsString((string) $referral->referrer->phone_number, $content);
    }

    public function test_detail_of_a_reversed_reward_shows_ledger_entries_and_the_shortfall(): void
    {
        [$referral, $reward] = $this->reversed();
        $this->loginAs('finance-manager');

        $this->get('/admin/referrals/'.$referral->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('reward.status', 'reversed')->where('reward.caseStatus', 'open')->where('reward.reversedUnits', 500)->where('reward.reversalShortfall', 0)
            ->where('reward.canResolveCase', true)->where('reward.canApprove', false)
            ->where('ledger', fn ($ledger) => collect($ledger)->pluck('direction')->all() === ['credit', 'debit'])
            ->where('cumulative.qualifyingMinor', 49900));
        $this->assertSame(2, WalletLedgerEntry::query()->whereIn('idempotency_key', ['referral-reward:'.$reward->id, 'referral-reward:'.$reward->id.':reversal'])->count());
    }

    public function test_approve_credits_once_is_audited_and_a_second_approve_is_refused(): void
    {
        [$referral, $reward] = $this->held();
        $admin = $this->loginAs('finance-manager');

        $this->post('/admin/referrals/rewards/'.$reward->id.'/approve', ['note' => self::NOTE])->assertRedirect()->assertSessionHas('success');

        $reward->refresh();
        $this->assertSame(ReferralReward::CREDITED, $reward->status);
        $this->assertSame(500, $this->coins($referral->referrer));
        $this->assertSame(1, WalletLedgerEntry::query()->where('idempotency_key', 'referral-reward:'.$reward->id)->count());
        $event = ReferralEvent::query()->where('referral_id', $referral->id)->where('type', ReferralEvent::REWARD_APPROVED)->sole();
        $this->assertSame($admin->id, $event->actor_admin_id);
        $this->assertSame(self::NOTE, $event->note);
        $audit = AdminAuditLog::query()->where('action', 'referrals.reward.approved')->sole();
        $this->assertSame($admin->id, $audit->admin_user_id);
        $this->assertSame('succeeded', $audit->result);
        $this->assertSame((string) $reward->id, $audit->subject_id);
        $this->assertSame(self::NOTE, $audit->reason);
        $this->assertSame('pending_review', $audit->before_values['status']);
        $this->assertSame('credited', $audit->after_values['status']);
        $this->assertSame($referral->id, $audit->before_values['referral_id']);
        $this->assertSame($referral->referrer_user_id, $audit->before_values['referrer_user_id']);
        $this->assertSame(['admin_approval_required', 'monthly_cap'], $audit->before_values['hold_reasons']);
        $this->assertFalse($audit->before_values['play_qualified']);
        $this->assertSame(50000, $audit->before_values['qualifying_minor']);
        $this->assertSame(500, $audit->after_values['coins']);
        $this->assertSame($reward->credit_ledger_entry_id, $audit->after_values['credit_ledger_entry_id']);
        $this->assertNotNull($audit->after_values['credited_at']);

        $this->postJson('/admin/referrals/rewards/'.$reward->id.'/approve', ['note' => self::NOTE])
            ->assertStatus(422)->assertJsonValidationErrors('referral');
        $this->assertSame(500, $this->coins($referral->referrer));
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'referrals.reward.approved')->where('result', 'succeeded')->count());
        $refused = AdminAuditLog::query()->where('action', 'referrals.reward.approved')->where('result', 'failed')->sole();
        $this->assertSame(['refused' => 'not_pending_review'], $refused->after_values);
        $this->assertSame($admin->id, $refused->admin_user_id);
        $this->assertSame(self::NOTE, $refused->reason);
    }

    public function test_approve_is_refused_with_a_clear_message_when_the_friend_no_longer_qualifies(): void
    {
        [$referral, $reward, $purchase] = $this->held();
        $purchase->forceFill(['refunded_minor' => 1000, 'status' => CoinPurchase::PARTIALLY_REFUNDED])->save();
        $this->loginAs('finance-manager');

        $response = $this->postJson('/admin/referrals/rewards/'.$reward->id.'/approve', ['note' => self::NOTE])->assertStatus(422);

        $this->assertStringContainsString('no longer has enough counted payments', $response->json('errors.referral.0'));
        $this->assertSame(ReferralReward::PENDING_REVIEW, $reward->fresh()->status);
        $this->assertSame(0, $this->coins($referral->referrer));
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'referrals.reward.approved')->where('result', 'succeeded')->count());
        $this->assertSame(['refused' => 'no_longer_qualifies'], AdminAuditLog::query()->where('action', 'referrals.reward.approved')->where('result', 'failed')->sole()->after_values);
    }

    public function test_approve_void_and_resolve_need_a_note_of_at_least_three_characters(): void
    {
        [, $reward] = $this->held();
        $this->loginAs('finance-manager');

        foreach (['approve', 'void', 'resolve-case'] as $verb) {
            $this->postJson('/admin/referrals/rewards/'.$reward->id.'/'.$verb, [])->assertStatus(422)->assertJsonValidationErrors('note');
            $this->postJson('/admin/referrals/rewards/'.$reward->id.'/'.$verb, ['note' => 'ab'])->assertStatus(422)->assertJsonValidationErrors('note');
        }
        $this->assertSame(ReferralReward::PENDING_REVIEW, $reward->fresh()->status);
    }

    public function test_void_is_final_audited_and_never_credits(): void
    {
        [$referral, $reward] = $this->held();
        $admin = $this->loginAs('finance-manager');

        $this->post('/admin/referrals/rewards/'.$reward->id.'/void', ['note' => self::NOTE])->assertRedirect()->assertSessionHas('success');

        $reward->refresh();
        $this->assertSame(ReferralReward::VOIDED, $reward->status);
        $this->assertSame($admin->id, $reward->voided_by_admin_id);
        $this->assertSame(0, $this->coins($referral->referrer));
        $audit = AdminAuditLog::query()->where('action', 'referrals.reward.voided')->sole();
        $this->assertSame(self::NOTE, $audit->reason);
        $this->assertSame('voided', $audit->after_values['status']);
        $this->assertSame('pending_review', $audit->before_values['status']);
        $this->assertSame($referral->id, $audit->before_values['referral_id']);
        $this->assertNotNull($audit->after_values['voided_at']);

        $this->postJson('/admin/referrals/rewards/'.$reward->id.'/void', ['note' => self::NOTE])->assertStatus(422);
        $this->assertSame(['refused' => 'not_pending_review'], AdminAuditLog::query()->where('action', 'referrals.reward.voided')->where('result', 'failed')->sole()->after_values);
        $this->postJson('/admin/referrals/rewards/'.$reward->id.'/approve', ['note' => self::NOTE])->assertStatus(422);
        $this->assertSame(0, $this->coins($referral->referrer));
        $this->assertSame(ReferralRewardService::UNCHANGED, $this->evaluate($referral));
    }

    public function test_resolve_case_closes_it_without_moving_coins_and_only_once(): void
    {
        [$referral, $reward] = $this->reversed();
        $balance = $this->coins($referral->referrer);
        $entries = WalletLedgerEntry::query()->count();
        $admin = $this->loginAs('finance-manager');

        $this->post('/admin/referrals/rewards/'.$reward->id.'/resolve-case', ['note' => self::NOTE])->assertRedirect()->assertSessionHas('success');

        $reward->refresh();
        $this->assertSame(ReferralReward::CASE_RESOLVED, $reward->case_status);
        $this->assertSame($admin->id, $reward->case_resolved_by_admin_id);
        $this->assertSame($balance, $this->coins($referral->referrer));
        $this->assertSame($entries, WalletLedgerEntry::query()->count());
        $audit = AdminAuditLog::query()->where('action', 'referrals.case.resolved')->sole();
        $this->assertSame('open', $audit->before_values['case_status']);
        $this->assertSame('resolved', $audit->after_values['case_status']);
        $this->postJson('/admin/referrals/rewards/'.$reward->id.'/resolve-case', ['note' => self::NOTE])->assertStatus(422);
    }

    public function test_mark_reviewed_and_notes_are_recorded_and_audited(): void
    {
        $referral = $this->referral();
        $referral->forceFill(['risk_level' => 'weak', 'risk_flags' => ['shared_signup_network'], 'suspicious' => true])->save();
        $admin = $this->loginAs('finance-manager');

        $this->post('/admin/referrals/'.$referral->id.'/review')->assertRedirect()->assertSessionHas('success');
        $this->post('/admin/referrals/'.$referral->id.'/notes', ['note' => self::NOTE])->assertRedirect()->assertSessionHas('success');

        $referral->refresh();
        $this->assertFalse($referral->suspicious);
        $this->assertSame($admin->id, $referral->reviewed_by_admin_id);
        $this->assertSame(1, ReferralEvent::query()->where('referral_id', $referral->id)->where('type', ReferralEvent::REVIEWED)->count());
        $this->assertSame(self::NOTE, ReferralEvent::query()->where('referral_id', $referral->id)->where('type', ReferralEvent::NOTE)->value('note'));
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'referrals.reviewed')->count());
        $this->assertSame(self::NOTE, AdminAuditLog::query()->where('action', 'referrals.note.added')->value('reason'));
        $this->postJson('/admin/referrals/'.$referral->id.'/notes', [])->assertStatus(422)->assertJsonValidationErrors('note');
    }

    public function test_a_code_can_be_disabled_with_a_reason_and_enabled_again(): void
    {
        $referral = $this->referral();
        $code = $referral->code;
        $this->loginAs('finance-manager');

        $this->postJson('/admin/referrals/codes/'.$code->id.'/active', ['active' => false])->assertStatus(422)->assertJsonValidationErrors('note');
        $this->post('/admin/referrals/codes/'.$code->id.'/active', ['active' => false, 'note' => self::NOTE])->assertRedirect()->assertSessionHas('success');

        $code->refresh();
        $this->assertFalse($code->is_active);
        $this->assertSame(self::NOTE, $code->disabled_reason);
        $this->assertSame(1, Referral::query()->count());
        $audit = AdminAuditLog::query()->where('action', 'referrals.code.disabled')->sole();
        $this->assertTrue($audit->before_values['is_active']);
        $this->assertFalse($audit->after_values['is_active']);

        $this->post('/admin/referrals/codes/'.$code->id.'/active', ['active' => true])->assertRedirect();
        $this->assertTrue($code->fresh()->is_active);
        $this->assertNull($code->fresh()->disabled_reason);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'referrals.code.enabled')->count());
    }

    public function test_settings_update_is_validated_audited_with_before_and_after_and_keeps_the_fixed_values(): void
    {
        $admin = $this->loginAs('finance-manager');

        $this->patch('/admin/referrals/settings', ['rewards_enabled' => false, 'monthly_cap' => 5, 'lifetime_cap' => 40, 'hold_on_strong_risk' => false, 'threshold_minor' => 1, 'reward_coins' => 1])->assertRedirect()->assertSessionHas('success');

        $settings = ReferralSetting::current();
        $this->assertFalse($settings->rewards_enabled);
        $this->assertSame(5, $settings->monthly_cap);
        $this->assertSame(40, $settings->lifetime_cap);
        $this->assertFalse($settings->hold_on_strong_risk);
        $this->assertSame(50000, $settings->threshold_minor);
        $this->assertSame(500, $settings->reward_coins);
        $this->assertSame($admin->id, (int) $settings->updated_by_admin_id);
        $audit = AdminAuditLog::query()->where('action', 'referrals.settings.updated')->sole();
        $this->assertSame(20, $audit->before_values['monthly_cap']);
        $this->assertSame(5, $audit->after_values['monthly_cap']);
        $this->assertNull($audit->before_values['lifetime_cap']);
        $this->assertSame(40, $audit->after_values['lifetime_cap']);

        $this->patch('/admin/referrals/settings', ['rewards_enabled' => true, 'monthly_cap' => 0, 'lifetime_cap' => null, 'hold_on_strong_risk' => true])->assertRedirect();
        $this->assertNull(ReferralSetting::current()->lifetime_cap);
        $this->assertSame(0, ReferralSetting::current()->monthly_cap);

        foreach ([['monthly_cap' => 1001], ['monthly_cap' => -1], ['lifetime_cap' => 0], ['lifetime_cap' => 100001], ['rewards_enabled' => 'maybe']] as $bad) {
            $payload = $bad + ['rewards_enabled' => true, 'monthly_cap' => 5, 'lifetime_cap' => null, 'hold_on_strong_risk' => true];
            $this->patchJson('/admin/referrals/settings', $payload)->assertStatus(422);
        }
        $this->patchJson('/admin/referrals/settings', ['rewards_enabled' => true, 'monthly_cap' => 5, 'hold_on_strong_risk' => true])->assertStatus(422)->assertJsonValidationErrors('lifetime_cap');
        $this->assertSame(2, AdminAuditLog::query()->where('action', 'referrals.settings.updated')->count());
    }
}
