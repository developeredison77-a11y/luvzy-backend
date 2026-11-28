<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Wallet\MemberWalletService;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
        DB::table('host_payout_accounts')->insert(['user_id' => $this->girl->id, 'account_holder_name' => 'Asha Menon', 'bank_name' => 'Test Bank', 'account_number' => 'FULL-ACCOUNT-123456789', 'account_number_last4' => '6789', 'ifsc_code' => 'TEST0000001', 'verification_status' => 'verified', 'created_at' => now(), 'updated_at' => now()]);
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
            ->where('details.payments.count', 0)
            ->where('details.withdrawals.payoutAccount.last4', '6789')
            ->where('details.calls.count', 1)
            ->where('details.calls.earningsPaise', 1680)
            ->where('details.calls.recent.0.direction', 'incoming')
            ->where('details.calls.recent.0.otherUser.name', 'Ravi Kumar')
            ->where('details.chats.messagesReceived', 1)
            ->where('details.reports.against', 1)
            ->where('details.reports.openAgainst', 1)
            ->where('details.stories.count', 0)
            ->where('details.spotlight.count', 0));

        // Message text and full bank account numbers never reach the page.
        $this->assertStringNotContainsString('SECRET-MESSAGE-TEXT', $response->getContent());
        $this->assertStringNotContainsString('FULL-ACCOUNT-123456789', $response->getContent());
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
