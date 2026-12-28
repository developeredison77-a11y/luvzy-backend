<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CallSession;
use App\Models\User;
use App\Models\WebsiteLoginOtpChallenge;
use App\Services\Wallet\MemberWalletService;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** A girl who registers cannot use the member app until an admin verifies her; boys are never held. */
final class MemberVerificationGateTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+919876543211';

    private const MESSAGE = 'Your profile is waiting for verification by the LUVZY team.';

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.legacy_email_auth_enabled' => true]);
        $this->seed(AdminAccessSeeder::class);
        $this->seed(NotificationTemplateSeeder::class);
        RateLimiter::clear('support-request');
    }

    // ---------------------------------------------------------------- payloads

    public function test_verification_status_is_pending_for_an_unverified_girl_and_verified_for_everyone_else(): void
    {
        $pending = $this->member('girl', false);
        $this->actingAs($pending)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.verification_status', 'pending');

        $verified = $this->member('girl', true);
        $this->actingAs($verified)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.verification_status', 'verified');

        // A boy is never held, even if the stored flag is false.
        $boy = $this->member('boy', false);
        $this->actingAs($boy)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.verification_status', 'verified');
    }

    public function test_app_auth_me_reports_the_same_status(): void
    {
        $this->actingAs($this->member('girl', false))->getJson('/api/v1/app/auth/me')->assertOk()
            ->assertJsonPath('user.verification_status', 'pending');
    }

    public function test_email_registration_returns_pending_for_a_girl_and_verified_for_a_boy(): void
    {
        $girl = $this->postJson('/api/v1/auth/register', $this->registration('girl', 'girl-reg@example.test'))->assertCreated();
        $girl->assertJsonPath('user.verification_status', 'pending');
        $this->assertFalse((bool) User::query()->where('email', 'girl-reg@example.test')->value('is_verified'));

        $this->postJson('/api/v1/auth/register', $this->registration('boy', 'boy-reg@example.test'))->assertCreated()
            ->assertJsonPath('user.verification_status', 'verified');
        $this->assertTrue((bool) User::query()->where('email', 'boy-reg@example.test')->value('is_verified'));
    }

    public function test_website_otp_registration_returns_pending_for_a_girl_and_verified_for_a_boy(): void
    {
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);

        $this->registerByOtp('+919876543211', 'girl')
            ->assertCreated()->assertJsonPath('user.profile_type', 'girl')->assertJsonPath('user.verification_status', 'pending');
        $this->assertFalse((bool) User::query()->where('phone_number', '+919876543211')->value('is_verified'));

        $this->registerByOtp('+919876543212', 'boy')
            ->assertCreated()->assertJsonPath('user.profile_type', 'boy')->assertJsonPath('user.verification_status', 'verified');
        $this->assertTrue((bool) User::query()->where('phone_number', '+919876543212')->value('is_verified'));
    }

    // ---------------------------------------------------------------- the gate

    public function test_a_pending_girl_is_refused_on_member_routes_across_every_group(): void
    {
        $girl = $this->member('girl', false);
        $this->actingAs($girl);

        foreach ([
            '/api/v1/home', '/api/v1/home/explore', '/api/v1/home/stories', '/api/v1/chat/conversations', '/api/v1/calls',
            '/api/v1/wallet', '/api/v1/wallet/transactions', '/api/v1/notifications', '/api/v1/host/plans', '/api/v1/host/earnings/overview',
        ] as $path) {
            $this->getJson($path)->assertForbidden()
                ->assertExactJson(['message' => self::MESSAGE, 'code' => 'verification_pending']);
        }

        // Writes are closed too, and nothing is created.
        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => 1])->assertForbidden()->assertJsonPath('code', 'verification_pending');
        $this->patchJson('/api/v1/home/presence', ['online' => true])->assertForbidden()->assertJsonPath('code', 'verification_pending');
        $this->postJson('/api/v1/calls', ['type' => 'audio', 'callee_id' => $this->member('boy', true)->id, 'idempotency_key' => 'call-key-gate-0001'])
            ->assertForbidden()->assertJsonPath('code', 'verification_pending');
        $this->assertSame(0, CallSession::query()->count());
    }

    public function test_a_pending_girl_can_still_read_her_account_sign_out_and_contact_support(): void
    {
        $girl = $this->member('girl', false);
        $this->actingAs($girl);

        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.verification_status', 'pending');
        $this->getJson('/api/v1/app/auth/me')->assertOk();

        $this->getJson('/api/v1/support/requests')->assertOk();
        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => 'Waiting for verification', 'message' => 'My profile is still being verified, please help.'])
            ->assertCreated();

        $this->postJson('/api/v1/auth/logout')->assertSuccessful();
    }

    public function test_app_logout_is_allowed_for_a_pending_girl(): void
    {
        $this->actingAs($this->member('girl', false))->postJson('/api/v1/app/auth/logout')->assertSuccessful();
    }

    public function test_a_pending_girl_can_load_her_own_photo_but_not_another_members(): void
    {
        $girl = $this->member('girl', false);
        $other = $this->member('boy', true);
        $this->actingAs($girl);

        $own = $this->get('/api/v1/home/profiles/'.$girl->id.'/photo');
        $this->assertNotSame(403, $own->getStatusCode());
        $this->assertNotSame('verification_pending', $own->json('code'));

        $this->getJson('/api/v1/home/profiles/'.$other->id.'/photo')->assertForbidden()->assertJsonPath('code', 'verification_pending');
    }

    public function test_a_verified_girl_and_a_boy_with_the_flag_unset_are_not_gated(): void
    {
        $this->actingAs($this->member('girl', true))->getJson('/api/v1/home')->assertOk();
        $this->actingAs($this->member('boy', false))->getJson('/api/v1/home')->assertOk();
        $this->getJson('/api/v1/wallet')->assertOk();
        $this->getJson('/api/v1/notifications')->assertOk();
    }

    public function test_the_gate_is_independent_of_a_stale_loaded_profile_relation(): void
    {
        // A user model loaded without the is_verified column falls back to the stored value.
        $girl = $this->member('girl', false);
        $partial = User::query()->select(['id'])->findOrFail($girl->id);
        $this->assertTrue($partial->isAwaitingVerification());

        $girl->forceFill(['is_verified' => true])->save();
        $this->assertFalse(User::query()->select(['id'])->findOrFail($girl->id)->isAwaitingVerification());
    }

    // ---------------------------------------------------------------- admin approve / revoke

    public function test_admin_approval_opens_the_app_notifies_once_and_updates_her_pages(): void
    {
        $girl = $this->member('girl', false);
        $this->actingAs($girl)->getJson('/api/v1/home')->assertForbidden();

        Event::fake([MemberPageUpdated::class]);
        $this->loginAdmin('operations-admin');
        $this->patch('/admin/users/'.$girl->id.'/verification', ['is_verified' => true, 'reason' => 'Documents were checked by the team.'])
            ->assertRedirect()->assertSessionHas('success');

        $this->assertTrue((bool) $girl->fresh()->is_verified);
        Event::assertDispatched(MemberPageUpdated::class, static fn (MemberPageUpdated $event): bool => $event->userId === $girl->id && $event->resources === ['account']);

        $this->asMember($girl)->getJson('/api/v1/home')->assertOk();
        $this->getJson('/api/v1/auth/me')->assertJsonPath('user.verification_status', 'verified');

        $rows = DB::table('user_notifications')->where('user_id', $girl->id)->where('type', 'account.verified')->get();
        $this->assertCount(1, $rows);
        $this->assertSame('Verification update', $rows->first()->title);
        $this->assertSame('Your verification status is now verified.', $rows->first()->message);
        $inbox = $this->getJson('/api/v1/notifications')->assertOk();
        $this->assertSame('Verification update', $inbox->json('data.0.title'));

        // Approving again changes nothing: no second notification and no extra page update.
        Event::fake([MemberPageUpdated::class]);
        $this->loginAdmin('super-admin');
        $this->patch('/admin/users/'.$girl->id.'/verification', ['is_verified' => true, 'reason' => 'Approving a second time by mistake.'])
            ->assertRedirect();
        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $girl->id)->where('type', 'account.verified')->count());
        Event::assertNotDispatched(MemberPageUpdated::class);
    }

    public function test_revoking_closes_the_app_again_and_records_a_not_verified_inbox_row(): void
    {
        $girl = $this->member('girl', true);
        $this->actingAs($girl)->getJson('/api/v1/home')->assertOk();

        Event::fake([MemberPageUpdated::class]);
        $this->loginAdmin('super-admin');
        $this->patch('/admin/users/'.$girl->id.'/verification', ['is_verified' => false, 'reason' => 'Photos did not match the profile.'])
            ->assertRedirect()->assertSessionHas('success');

        $this->assertFalse((bool) $girl->fresh()->is_verified);
        Event::assertDispatched(MemberPageUpdated::class, static fn (MemberPageUpdated $event): bool => $event->userId === $girl->id && $event->resources === ['account']);
        // Every verification change notifies (Automatic Notifications); the member was signed out, so only the inbox row exists.
        $this->assertSame(['Your verification status is now not verified.'], DB::table('user_notifications')->where('user_id', $girl->id)->pluck('message')->all());

        $this->asMember($girl)->getJson('/api/v1/home')->assertForbidden()->assertJsonPath('code', 'account_unverified');
    }

    public function test_revoking_ends_a_ringing_and_an_ongoing_call_of_hers(): void
    {
        $girl = $this->member('girl', true);
        $boy = $this->member('boy', true);
        $ringing = $this->makeCall($boy, $girl, CallSession::STATUS_RINGING, 'ringing-1');
        $ongoing = $this->makeCall($boy, $girl, CallSession::STATUS_ONGOING, 'ongoing-1', answered: true);

        $this->loginAdmin('operations-admin');
        $this->patch('/admin/users/'.$girl->id.'/verification', ['is_verified' => false, 'reason' => 'Verification was withdrawn by the team.'])
            ->assertRedirect();

        $this->assertNotContains($ringing->fresh()->status, CallSession::ACTIVE_STATUSES);
        $this->assertNotContains($ongoing->fresh()->status, CallSession::ACTIVE_STATUSES);
        $this->assertSame(0, CallSession::query()->whereIn('status', CallSession::ACTIVE_STATUSES)->count());
    }

    public function test_approving_or_revoking_a_boy_notifies_him(): void
    {
        $boy = $this->member('boy', false);
        $girl = $this->member('girl', true);
        $call = $this->makeCall($boy, $girl, CallSession::STATUS_RINGING, 'boy-ringing');
        $this->loginAdmin('super-admin');

        $this->patch('/admin/users/'.$boy->id.'/verification', ['is_verified' => true, 'reason' => 'Approving a boy account here.'])->assertRedirect();
        $this->patch('/admin/users/'.$boy->id.'/verification', ['is_verified' => false, 'reason' => 'Revoking a boy account here.'])->assertRedirect();

        $this->assertSame(2, DB::table('user_notifications')->where('user_id', $boy->id)->count());
        $this->assertSame(CallSession::STATUS_FAILED, $call->fresh()->status);
        $this->asMember($boy)->getJson('/api/v1/home')->assertForbidden()->assertJsonPath('code', 'account_unverified');
    }

    public function test_an_admin_without_the_users_update_permission_cannot_change_verification(): void
    {
        $girl = $this->member('girl', false);
        $this->assertFalse($this->loginAdmin('customer-support')->hasPermission('users.update'));

        $this->patch('/admin/users/'.$girl->id.'/verification', ['is_verified' => true, 'reason' => 'Trying without permission to do so.'])
            ->assertForbidden();
        $this->assertFalse((bool) $girl->fresh()->is_verified);
    }

    // ---------------------------------------------------------------- review fixes

    public function test_a_pending_girl_cannot_be_liked_followed_or_sent_interest_but_can_be_blocked(): void
    {
        $girl = $this->member('girl', false);
        $boy = $this->member('boy', true);

        foreach (['like', 'interest', 'follow'] as $type) {
            $this->asMember($boy)->putJson('/api/v1/home/interactions/'.$girl->id, ['type' => $type, 'active' => true])->assertNotFound();
        }
        $this->assertSame(0, DB::table('user_interactions')->where('target_user_id', $girl->id)->count());
        $this->assertSame(0, DB::table('interests')->where('target_user_id', $girl->id)->count());
        $this->assertSame(0, DB::table('user_notifications')->where('user_id', $girl->id)->count());

        // A pending girl the boy has never met stays hidden: blocking answers 404 like for an unknown id.
        $this->asMember($boy)->putJson('/api/v1/home/interactions/'.$girl->id, ['type' => 'block', 'active' => true])->assertNotFound();
        $this->assertSame(0, DB::table('user_interactions')->where('target_user_id', $girl->id)->count());

        // Once they have been in contact (here a chat), she can be blocked.
        DB::table('chat_conversations')->insert(['boy_user_id' => $boy->id, 'girl_user_id' => $girl->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->asMember($boy)->putJson('/api/v1/home/interactions/'.$girl->id, ['type' => 'block', 'active' => true])->assertOk();

        // Once verified, the usual interactions work again.
        $girl->forceFill(['is_verified' => true])->save();
        $this->asMember($boy)->putJson('/api/v1/home/interactions/'.$girl->id, ['type' => 'block', 'active' => false])->assertOk();
        $this->asMember($boy)->putJson('/api/v1/home/interactions/'.$girl->id, ['type' => 'like', 'active' => true])->assertOk();
    }

    public function test_a_ringing_call_cannot_be_accepted_once_the_caller_lost_verification(): void
    {
        config([
            'agora.app_id' => str_repeat('a', 32),
            'agora.app_certificate' => str_repeat('b', 32),
            'agora.paid_enforcement_verified' => true,
            'agora.rest.customer_id' => 'fixture-customer',
            'agora.rest.customer_secret' => 'fixture-secret',
            'agora.rest.base_url' => 'http://127.0.0.1:9',
            'agora.ncs_secret' => 'fixture-ncs',
        ]);
        $girl = $this->member('girl', true);
        $boy = $this->member('boy', true);
        $call = $this->makeCall($boy, $girl, CallSession::STATUS_RINGING, 'accept-after-revoke');
        // Changed outside the admin action (no after-commit sweep): accept itself must refuse.
        $boy->forceFill(['is_verified' => false])->save();

        $this->asMember($girl)->postJson('/api/v1/calls/'.$call->id.'/accept')->assertForbidden();
        $this->assertNotContains($call->fresh()->status, CallSession::ACTIVE_STATUSES);
    }

    public function test_changing_a_members_account_type_tells_her_pages_to_re_check_the_account(): void
    {
        $member = $this->member('boy', false);
        $this->loginAdmin('super-admin');
        Event::fake([MemberPageUpdated::class]);

        $this->patch('/admin/users/'.$member->id, [
            'name' => $member->name, 'video_call_enabled' => true, 'audio_call_enabled' => true, 'chat_enabled' => true,
            'account_type' => 'girl', 'reason' => 'Account type corrected by the team.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('girl', $member->fresh()->profile->account_type);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $member->id && $event->resources === ['account']);
        $this->asMember($member)->getJson('/api/v1/home')->assertForbidden()->assertJsonPath('code', 'verification_pending');
    }

    // ---------------------------------------------------------------- realtime channels

    public function test_the_shared_girl_channel_is_closed_to_a_pending_girl_but_her_own_channel_is_open(): void
    {
        config(['broadcasting.default' => 'reverb']);
        require base_path('routes/channels.php');
        $pending = $this->member('girl', false);
        $verified = $this->member('girl', true);
        $auth = ['socket_id' => '1234.5678'];

        $this->actingAs($pending)->postJson('/api/broadcasting/auth', $auth + ['channel_name' => 'private-App.Members.girl'])->assertForbidden();
        $this->actingAs($pending)->postJson('/api/broadcasting/auth', $auth + ['channel_name' => 'private-App.Models.User.'.$pending->id])->assertOk();
        $this->actingAs($verified)->postJson('/api/broadcasting/auth', $auth + ['channel_name' => 'private-App.Members.girl'])->assertOk();
    }

    // ---------------------------------------------------------------- helpers

    private function member(string $type, bool $verified): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create();
        $user->forceFill(['status' => 'active', 'is_verified' => $verified])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);
        app(MemberWalletService::class)->coinWallet($user);

        return $user->fresh();
    }

    /** Fresh guard state per "request", as in production (the test guards cache the acting user). */
    private function asMember(User $user): static
    {
        $this->app['auth']->forgetGuards();

        Sanctum::actingAs($user->fresh());

        return $this;
    }

    private function makeCall(User $caller, User $callee, string $status, string $key, bool $answered = false): CallSession
    {
        $id = DB::table('call_sessions')->insertGetId([
            'caller_id' => $caller->id, 'callee_id' => $callee->id, 'type' => 'audio', 'mode' => 'paid', 'status' => $status,
            'channel_name' => 'chan-'.$key, 'idempotency_key' => $key, 'rate_coins_per_minute' => 20, 'is_billable' => true,
            'billed_minutes' => 0, 'coins_charged' => 0, 'host_earnings_paise' => 0,
            'answered_at' => $answered ? now()->subSeconds(20) : null, 'created_at' => now()->subMinute(), 'updated_at' => now(),
        ]);

        return CallSession::query()->findOrFail($id);
    }

    private function loginAdmin(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Gate Admin', 'email' => $roleSlug.'@verification-gate.example.test', 'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }

    /** @return array<string, mixed> */
    private function registration(string $type, string $email): array
    {
        return [
            'name' => 'Gate Member', 'email' => $email, 'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123',
            'date_of_birth' => '1995-01-01', 'city' => 'Kochi', 'account_type' => $type, 'adult_consent' => true,
        ];
    }

    private function registerByOtp(string $phone, string $type): TestResponse
    {
        $challengeId = $this->postJson('/api/v1/website/auth/otp/request', ['phone' => $phone])->assertAccepted()->json('challenge_id');
        $handoff = $this->postJson('/api/v1/website/auth/otp/verify', ['phone' => $phone, 'challenge_id' => $challengeId, 'otp' => '123456'])->assertAccepted()->json();
        $this->assertNotNull(WebsiteLoginOtpChallenge::query()->findOrFail($challengeId)->verified_at);

        return $this->postJson('/api/v1/website/auth/register', [
            'phone' => $phone, 'challenge_id' => $challengeId, 'registration_token' => $handoff['registration_token'],
            'name' => 'Otp Member', 'account_type' => $type, 'adult_consent' => true, 'preferred_locale' => 'en', 'date_of_birth' => '1995-01-01',
        ]);
    }
}
