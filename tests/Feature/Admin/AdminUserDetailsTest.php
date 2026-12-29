<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Events\MemberPresenceChanged;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\PushDevice;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Wallet\MemberWalletService;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class AdminUserDetailsTest extends TestCase
{
    use RefreshDatabase;

    private User $girl;

    private User $boy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([AdminAccessSeeder::class, HostCallPlanSeeder::class]);

        $plan = DB::table('host_call_plans')->where('slug', 'friendly')->first();
        $this->girl = $this->member('Asha Menon', 'girl', '+917000000501', ['host_call_plan_id' => $plan->id, 'host_plan_selected_at' => now()]);
        UserProfile::query()->where('user_id', $this->girl->id)->update(['bio' => 'Loves hiking.', 'interests' => json_encode(['Music', 'Travel']), 'occupation' => 'Designer']);
        $this->boy = $this->member('Ravi Kumar', 'boy', '+918000000501');

        // Activity between the two members.
        DB::table('user_interactions')->insert([
            ['user_id' => $this->boy->id, 'target_user_id' => $this->girl->id, 'type' => 'like', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $this->girl->id, 'target_user_id' => $this->boy->id, 'type' => 'block', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('interests')->insert(['user_id' => $this->girl->id, 'target_user_id' => $this->boy->id, 'created_at' => now(), 'updated_at' => now()]);
        $conversation = DB::table('chat_conversations')->insertGetId(['boy_user_id' => $this->boy->id, 'girl_user_id' => $this->girl->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('chat_messages')->insert(['conversation_id' => $conversation, 'sender_id' => $this->boy->id, 'recipient_id' => $this->girl->id, 'body' => 'SECRET-MESSAGE-TEXT', 'idempotency_key' => 'k1', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('call_sessions')->insert([
            'caller_id' => $this->boy->id, 'callee_id' => $this->girl->id, 'type' => 'video', 'mode' => 'paid', 'status' => 'ended', 'channel_name' => 'c1', 'idempotency_key' => 'call-1',
            'rate_coins_per_minute' => 40, 'is_billable' => true, 'billed_minutes' => 3, 'coins_charged' => 120, 'host_earnings_paise' => 1680,
            'answered_at' => now()->subMinutes(5), 'ended_at' => now(), 'created_at' => now()->subMinutes(6), 'updated_at' => now(),
        ]);
        DB::table('user_reports')->insert(['reporter_user_id' => $this->boy->id, 'reported_user_id' => $this->girl->id, 'category' => 'spam', 'description' => 'Test report', 'status' => 'open', 'priority' => 'normal', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('host_payout_accounts')->insert(['user_id' => $this->girl->id, 'account_holder_name' => 'Asha Menon', 'bank_name' => Crypt::encryptString('Test Bank'), 'account_number' => 'FULL-ACCOUNT-123456789', 'account_number_last4' => '6789', 'ifsc_code' => 'TEST0000001', 'verification_status' => 'verified', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_a_super_admin_sees_every_section_for_a_girl(): void
    {
        $this->loginAs('super-admin');

        $response = $this->get('/admin/users/'.$this->girl->id)->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Admin/Users/Show')
            ->where('details.account.isVerified', true)
            ->where('details.account.signInMethod', 'Mobile number (OTP)')
            ->where('details.contactDetails.phoneNumber', '+917000000501')
            ->where('details.profileDetails.bio', 'Loves hiking.')
            ->where('details.profileDetails.interests', ['Music', 'Travel'])
            ->where('details.profileDetails.dateOfBirth', '2000-05-10')
            ->where('details.communication.hostPlan.name', 'Friendly')
            ->where('details.activity.likesReceived', 1)
            ->where('details.activity.interestsSent', 1)
            ->where('details.activity.blockedByThem', 1)
            ->where('details.wallet.coins.balance', 0)
            ->where('details.payments', null)
            ->where('details.withdrawals.payoutAccount.last4', '6789')
            ->where('details.withdrawals.payoutAccount.bankName', 'Test Bank')
            ->where('details.calls.count', 1)
            ->where('details.calls.earningsPaise', 1680)
            ->where('details.calls.recent.0.direction', 'incoming')
            ->where('details.calls.recent.0.otherUser.name', 'Ravi Kumar')
            ->where('details.chats.messagesReceived', 1)
            ->where('details.reports.against', 1)
            ->where('details.reports.openAgainst', 1)
            ->where('details.stories.count', 0)
            ->where('details.spotlight', null));

        // Message text and full bank account numbers never reach the page.
        $this->assertStringNotContainsString('SECRET-MESSAGE-TEXT', $response->getContent());
        $this->assertStringNotContainsString('FULL-ACCOUNT-123456789', $response->getContent());
    }

    public function test_paid_out_is_the_net_amount_and_the_withdrawal_summary_carries_both(): void
    {
        $row = ['user_id' => $this->girl->id, 'currency' => 'INR', 'status' => 'completed', 'requested_at' => now(), 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now()];
        DB::table('withdrawal_requests')->insert($row + ['request_reference' => 'fee-applied', 'amount_minor' => 50_000, 'net_payable_minor' => 47_500]);
        DB::table('withdrawal_requests')->insert($row + ['request_reference' => 'before-the-fee', 'amount_minor' => 10_000]);
        $this->loginAs('super-admin');

        $this->get('/admin/users/'.$this->girl->id)->assertOk()->assertInertia(fn ($page) => $page->where('details.withdrawals.paidMinor', 57_500));
        $this->get('/admin/withdrawals')->assertOk()->assertInertia(fn ($page) => $page
            ->where('analytics.summary.0.amountMinor', 60_000)->where('analytics.summary.0.netMinor', 57_500));
    }

    public function test_sections_follow_the_admin_permissions(): void
    {
        $this->loginAs('customer-support');

        $this->get('/admin/users/'.$this->boy->id)->assertOk()->assertInertia(fn ($page) => $page
            ->where('details.contactDetails.phoneNumber', '+918000000501')
            ->where('details.chats.messagesSent', 1)
            ->where('details.activity.likesSent', 1)
            ->where('details.profileDetails', null)
            ->where('details.wallet', null)
            ->where('details.payments', null)
            ->where('details.withdrawals', null)
            ->where('details.calls', null)
            ->where('details.stories', null)
            ->where('details.reports', null)
            ->where('details.spotlight', null));
    }

    public function test_an_admin_without_users_view_cannot_open_the_page(): void
    {
        $this->loginAs('finance-manager');

        // Finance has no users.view, so it cannot open the page at all.
        $this->get('/admin/users/'.$this->girl->id)->assertForbidden();
    }

    public function test_the_page_offers_status_presence_and_verification_controls_by_permission(): void
    {
        $this->loginAs('operations-admin');
        $this->get('/admin/users/'.$this->girl->id)->assertOk()->assertInertia(fn ($page) => $page
            ->where('can.suspend', true)
            ->where('can.managePresence', true)
            ->where('can.manageVerification', true));

        // The controls use the existing endpoints; each change is saved and shows on the page afterwards.
        $this->from('/admin/users/'.$this->girl->id)
            ->patch('/admin/users/'.$this->girl->id.'/presence', ['presence' => 'offline', 'reason' => 'Member asked to be hidden for now.'])
            ->assertRedirect('/admin/users/'.$this->girl->id);
        $this->from('/admin/users/'.$this->girl->id)
            ->patch('/admin/users/'.$this->girl->id.'/verification', ['is_verified' => false, 'reason' => 'Photo needs a fresh check.'])
            ->assertRedirect('/admin/users/'.$this->girl->id);
        $this->from('/admin/users/'.$this->girl->id)
            ->patch('/admin/users/'.$this->girl->id.'/status', ['status' => 'suspended', 'reason' => 'Repeated spam reports confirmed.'])
            ->assertRedirect('/admin/users/'.$this->girl->id);

        $this->get('/admin/users/'.$this->girl->id)->assertInertia(fn ($page) => $page
            ->where('user.status', 'suspended')
            ->where('details.account.presenceStatus', 'offline')
            ->where('details.account.isVerified', false));
    }

    public function test_a_moderator_can_suspend_but_not_change_presence_or_verification(): void
    {
        $this->loginAs('content-moderator');

        $this->get('/admin/users/'.$this->girl->id)->assertOk()->assertInertia(fn ($page) => $page
            ->where('can.suspend', true)
            ->where('can.managePresence', false)
            ->where('can.manageVerification', false));
        $this->patch('/admin/users/'.$this->girl->id.'/verification', ['is_verified' => false, 'reason' => 'Not allowed for this role.'])->assertForbidden();
    }

    public function test_a_boy_gets_purchases_and_spotlight_but_never_withdrawals(): void
    {
        $this->loginAs('super-admin');
        DB::table('withdrawal_requests')->insert(['user_id' => $this->boy->id, 'request_reference' => 'WD-BOY-SECRET', 'amount_minor' => 500, 'currency' => 'INR', 'status' => 'pending', 'requested_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $response = $this->get('/admin/users/'.$this->boy->id)->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('details.payments.count', 0)
            ->where('details.spotlight.count', 0)
            ->where('details.withdrawals', null));
        $this->assertStringNotContainsString('WD-BOY-SECRET', $response->getContent());
    }

    public function test_a_girl_gets_no_purchase_or_spotlight_data_even_when_rows_exist(): void
    {
        $this->loginAs('super-admin');
        DB::table('spotlight_bookings')->insert([
            'reference' => 'SP-GIRL-SECRET', 'user_id' => $this->girl->id, 'user_name_snapshot' => 'Asha', 'gender_category' => 'girl', 'day_count' => 1,
            'package_code' => 'complimentary', 'pricing_snapshot' => '{}', 'debit_ledger_key' => 'sp-girl-debit-1', 'coins_charged' => 0, 'status' => 'confirmed', 'payment_status' => 'complimentary', 'idempotency_key' => 'sp-girl-1', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->get('/admin/users/'.$this->girl->id)->assertOk();
        $response->assertInertia(fn ($page) => $page->where('details.payments', null)->where('details.spotlight', null)->has('details.withdrawals'));
        $this->assertStringNotContainsString('SP-GIRL-SECRET', $response->getContent());
    }

    public function test_presence_display_data_and_history_load_in_one_query_with_the_admin_name(): void
    {
        $admin = $this->loginAs('super-admin');
        Carbon::setTestNow('2026-12-16 12:00:00');
        $this->girl->forceFill(['presence_status' => 'online', 'last_seen_at' => now()->subMinutes(40)])->save();
        $rows = [];
        foreach (range(1, 22) as $i) {
            $rows[] = ['user_id' => $this->girl->id, 'from_status' => 'offline', 'to_status' => 'online', 'source' => $i === 22 ? 'admin' : 'member', 'admin_user_id' => $i === 22 ? $admin->id : null, 'created_at' => now()->subMinutes(100 - $i)];
        }
        DB::table('member_presence_changes')->insert($rows);

        $queries = 0;
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains($query->sql, 'member_presence_changes')) {
                $queries++;
            }
        });
        $this->get('/admin/users/'.$this->girl->id)->assertOk()->assertInertia(fn ($page) => $page
            ->where('details.account.presenceStatus', 'online')
            ->where('details.account.lastSeenAt', fn ($value) => Carbon::parse($value)->equalTo(now()->subMinutes(40)))
            ->where('details.account.presenceStale', true)
            ->has('details.account.presenceHistory', 20)
            ->where('details.account.presenceHistory.0.source', 'admin')
            ->where('details.account.presenceHistory.0.admin', 'Details Admin')
            ->where('details.account.presenceHistory.0.from', 'offline')
            ->where('details.account.presenceHistory.0.to', 'online')
            ->where('details.account.presenceHistory.1.admin', null));
        $this->assertSame(1, $queries);

        // Seen a minute ago: not stale. A boy is never flagged.
        $this->girl->forceFill(['last_seen_at' => now()->subMinute()])->save();
        $this->get('/admin/users/'.$this->girl->id)->assertInertia(fn ($page) => $page->where('details.account.presenceStale', false));
        $this->boy->forceFill(['last_seen_at' => now()->subDay()])->save();
        $this->get('/admin/users/'.$this->boy->id)->assertInertia(fn ($page) => $page->where('details.account.presenceStale', false));
        Carbon::setTestNow();
    }

    public function test_an_admin_presence_change_is_recorded_with_the_admin_and_dispatches_the_event(): void
    {
        $admin = $this->loginAs('operations-admin');
        Event::fake([MemberPresenceChanged::class]);

        $this->from('/admin/users/'.$this->girl->id)
            ->patch('/admin/users/'.$this->girl->id.'/presence', ['presence' => 'offline', 'reason' => 'Member asked to be hidden for now.'])
            ->assertRedirect();

        $this->assertDatabaseHas('member_presence_changes', ['user_id' => $this->girl->id, 'from_status' => 'online', 'to_status' => 'offline', 'source' => 'admin', 'admin_user_id' => $admin->id]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'users.presence_changed']);
        Event::assertDispatched(MemberPresenceChanged::class, fn (MemberPresenceChanged $event): bool => $event->userId === $this->girl->id && $event->from === 'online' && $event->to === 'offline' && $event->source === 'admin');
    }

    public function test_a_girl_gets_call_readiness_from_her_phones_and_a_boy_gets_none(): void
    {
        config(['agora.require_ring_device' => true, 'agora.ring_device_fresh_days' => 30]);
        $this->loginAs('super-admin');
        $url = '/admin/users/'.$this->girl->id;

        $this->get($url)->assertInertia(fn ($page) => $page
            ->where('details.account.callReadiness.ready', false)
            ->where('details.account.callReadiness.reason', 'no_device'));

        $device = $this->ringDevice($this->girl, ['notifications_permission' => 'denied']);
        $this->get($url)->assertInertia(fn ($page) => $page
            ->where('details.account.callReadiness.ready', false)
            ->where('details.account.callReadiness.reason', 'notifications_denied'));

        $device->forceFill(['notifications_permission' => 'granted', 'incoming_call_channel' => 'blocked'])->save();
        $this->get($url)->assertInertia(fn ($page) => $page->where('details.account.callReadiness.reason', 'call_alerts_blocked'));

        $device->forceFill(['incoming_call_channel' => 'enabled'])->save();
        $this->get($url)->assertInertia(fn ($page) => $page
            ->where('details.account.callReadiness.ready', true)
            ->where('details.account.callReadiness.reason', null));

        $this->get('/admin/users/'.$this->boy->id)->assertInertia(fn ($page) => $page->where('details.account.callReadiness', null));
    }

    /** @param array<string, mixed> $extra */
    private function ringDevice(User $user, array $extra = []): PushDevice
    {
        $token = $user->createToken('app')->accessToken;

        return PushDevice::query()->create($extra + [
            'user_id' => $user->id, 'personal_access_token_id' => $token->id, 'fid' => 'fid_'.str_pad('1', 22, 'A'),
            'platform' => 'android', 'last_seen_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $extra */
    private function member(string $name, string $type, string $phone, array $extra = []): User
    {
        $user = User::factory()->create(['name' => $name, 'email' => null]);
        $user->forceFill(['phone_number' => $phone, 'phone_verified_at' => now(), 'is_verified' => true, 'presence_status' => 'online', ...$extra])->save();
        UserProfile::query()->create(['user_id' => $user->id, 'account_type' => $type, 'date_of_birth' => '2000-05-10', 'city' => 'Kochi']);
        app(MemberWalletService::class)->coinWallet($user);

        return $user->refresh();
    }

    private function loginAs(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Details Admin',
            'email' => $roleSlug.'@user-details.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
