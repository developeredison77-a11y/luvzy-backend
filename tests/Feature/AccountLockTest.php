<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Events\MemberSessionEnded;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\User;
use App\Services\Auth\MemberAccountLock;
use App\Services\Wallet\MemberWalletService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A deactivated member (suspended by an admin, or self-closed) and a member whose verification an admin removed can
 * still sign in, but only to a locked state: every member API answers 403 except the support chat and the account
 * basics. Sessions that predate the deactivation keep the old behaviour (401 and revoked).
 */
final class AccountLockTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+919876543299';

    private const WEB = ['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        RateLimiter::clear('support-request');
    }

    // ---------------------------------------------------------------- sign-in

    public function test_a_suspended_member_signs_in_by_website_otp_into_a_lock_session(): void
    {
        $user = $this->member('boy', ['status' => 'suspended', 'phone_number' => self::PHONE]);

        $this->signInWebsite()
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.account_lock', 'deactivated');

        $this->assertAuthenticatedAs($user, 'web');
        $this->assertSame($user->id, session(MemberAccountLock::SESSION_KEY));
    }

    public function test_a_lock_marker_from_another_members_sign_in_does_not_carry_over(): void
    {
        $suspended = $this->member('boy', ['status' => 'suspended', 'phone_number' => self::PHONE]);
        $this->signInWebsite()->assertOk()->assertJsonPath('user.account_lock', 'deactivated');
        $this->assertSame($suspended->id, session(MemberAccountLock::SESSION_KEY));

        // Same browser session: an active member signs in by another path (registration-style login without markSession).
        $active = $this->member('boy');
        $this->app['auth']->forgetGuards();
        Auth::guard('web')->login($active);
        $this->assertSame($suspended->id, session(MemberAccountLock::SESSION_KEY));

        // The marker still names member A, so it must not make B a lock session once B is suspended later.
        $active->forceFill(['status' => 'suspended'])->save();
        $this->app['auth']->forgetGuards();
        $this->withHeaders(self::WEB)->withSession([MemberAccountLock::SESSION_KEY => $suspended->id])->actingAs($active->fresh())
            ->getJson('/api/v1/support/requests')->assertUnauthorized()->assertJsonPath('code', 'account_inactive');
    }

    public function test_an_active_member_signing_in_gets_no_lock_and_no_marker(): void
    {
        $this->member('boy', ['phone_number' => self::PHONE]);

        $this->signInWebsite()->assertOk()->assertJsonPath('user.account_lock', null);
        $this->assertNull(session(MemberAccountLock::SESSION_KEY));
    }

    public function test_a_suspended_member_signs_in_by_app_otp_with_a_locked_token(): void
    {
        $user = $this->member('girl', ['status' => 'suspended', 'phone_number' => self::PHONE]);

        $response = $this->postJson('/api/mobile/v1/auth/otp/request', ['phone' => self::PHONE])->assertAccepted();
        $verified = $this->postJson('/api/mobile/v1/auth/otp/verify', ['phone' => self::PHONE, 'challenge_id' => $response->json('challenge_id'), 'otp' => '123456'])
            ->assertOk()
            ->assertJsonPath('user.account_lock', 'deactivated');

        $this->assertSame(MemberAccountLock::LOCKED_TOKEN_NAME, $user->tokens()->sole()->name);
        Auth::forgetGuards();

        $this->withToken($verified->json('token'))->getJson('/api/mobile/v1/auth/me')->assertOk()->assertJsonPath('user.account_lock', 'deactivated');
    }

    public function test_an_active_app_member_gets_the_normal_token_name(): void
    {
        $user = $this->member('boy', ['phone_number' => self::PHONE]);

        $response = $this->postJson('/api/mobile/v1/auth/otp/request', ['phone' => self::PHONE])->assertAccepted();
        $this->postJson('/api/mobile/v1/auth/otp/verify', ['phone' => self::PHONE, 'challenge_id' => $response->json('challenge_id'), 'otp' => '123456'])
            ->assertOk()->assertJsonPath('user.account_lock', null);

        $this->assertSame('luvzy-mobile', $user->tokens()->sole()->name);
    }

    public function test_legacy_password_login_still_refuses_a_suspended_member(): void
    {
        config(['auth.legacy_email_auth_enabled' => true]);
        $this->member('boy', ['status' => 'suspended', 'email' => 'locked@example.test']);

        $this->postJson('/api/v1/auth/login', ['email' => 'locked@example.test', 'password' => 'password'])->assertUnprocessable();
    }

    // ---------------------------------------------------------------- deactivated: allowlist

    public function test_a_deactivated_app_member_reaches_only_the_support_chat_and_account_basics(): void
    {
        $user = $this->member('girl', ['status' => 'suspended']);
        $token = $user->createToken(MemberAccountLock::LOCKED_TOKEN_NAME)->plainTextToken;

        foreach (['/api/mobile/v1/wallet', '/api/mobile/v1/home', '/api/mobile/v1/chat/conversations', '/api/mobile/v1/calls', '/api/mobile/v1/notifications', '/api/mobile/v1/safety/blocked'] as $path) {
            Auth::forgetGuards();
            $this->withToken($token)->getJson($path)->assertForbidden()->assertJsonPath('code', 'account_deactivated')
                ->assertJsonPath('message', 'Your account has been deactivated.');
        }

        // Not on the list: closing the account, accepting Host Terms.
        Auth::forgetGuards();
        $this->withToken($token)->postJson('/api/mobile/v1/account/deletion', ['confirmation' => 'DELETE'])->assertForbidden()->assertJsonPath('code', 'account_deactivated');
        Auth::forgetGuards();
        $this->withToken($token)->postJson('/api/mobile/v1/host-terms/acceptance', [])->assertForbidden()->assertJsonPath('code', 'account_deactivated');

        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/mobile/v1/auth/me')->assertOk()->assertJsonPath('user.account_lock', 'deactivated');
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/mobile/v1/support/requests')->assertOk();
        Auth::forgetGuards();
        $created = $this->withToken($token)->postJson('/api/mobile/v1/support/requests', ['topic' => 'coins', 'subject' => 'Please reactivate my account', 'message' => 'I closed it by mistake, please help.'])
            ->assertCreated();
        $reference = $created->json('data.reference') ?? $created->json('reference');
        $this->assertNotEmpty($reference);
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/mobile/v1/support/requests/'.$reference)->assertOk();
        Auth::forgetGuards();
        $this->withToken($token)->postJson('/api/mobile/v1/support/requests/'.$reference.'/messages', ['body' => 'Any news on this please?'])->assertSuccessful();
        Auth::forgetGuards();
        $this->withToken($token)->patchJson('/api/mobile/v1/support/requests/'.$reference.'/read')->assertSuccessful();

        // Nothing was revoked: the member stays signed in on the lock page.
        $this->assertSame(1, $user->tokens()->count());
        Auth::forgetGuards();
        $this->withToken($token)->postJson('/api/mobile/v1/auth/logout')->assertSuccessful();
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_a_deactivated_website_member_is_limited_to_the_account_basics(): void
    {
        $user = $this->member('boy', ['status' => 'suspended']);
        $other = $this->member('girl');
        $this->lockSession($user);

        $this->getJson('/api/v1/home/profiles/'.$user->id.'/photo')->assertForbidden()->assertJsonPath('code', 'account_deactivated');
        $this->getJson('/api/v1/home/profiles/'.$other->id.'/photo')->assertForbidden()->assertJsonPath('code', 'account_deactivated');
        $this->getJson('/api/v1/support/requests')->assertOk();
        $this->getJson('/api/v1/wallet')->assertForbidden()->assertJsonPath('code', 'account_deactivated');
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.account_lock', 'deactivated');
    }

    // ---------------------------------------------------------------- deactivated: unchanged behaviour

    public function test_a_session_that_predates_the_deactivation_still_gets_401_and_is_revoked(): void
    {
        $user = $this->member('boy');
        $token = $user->createToken('luvzy-mobile')->plainTextToken;
        $user->forceFill(['status' => 'suspended'])->save();
        Auth::forgetGuards();

        $this->withToken($token)->getJson('/api/mobile/v1/support/requests')->assertUnauthorized()->assertJsonPath('code', 'account_inactive');
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_a_client_cannot_forge_the_lock_marker(): void
    {
        $user = $this->member('boy');
        $token = $user->createToken('luvzy-mobile')->plainTextToken;
        $user->forceFill(['status' => 'suspended'])->save();
        Auth::forgetGuards();

        $this->withToken($token)->withHeaders(['X-Member-Lock-Session' => '1'])->getJson('/api/mobile/v1/auth/me?member_lock_session=1')->assertUnauthorized();
    }

    public function test_an_admin_suspending_a_member_still_signs_her_out_everywhere(): void
    {
        Event::fake([MemberSessionEnded::class, MemberPageUpdated::class]);
        $user = $this->member('boy');
        $user->createToken('luvzy-mobile');
        $this->loginAdmin('super-admin');

        $this->patch('/admin/users/'.$user->id.'/status', ['status' => 'suspended', 'reason' => 'Breaking the community rules.'])->assertRedirect();

        $this->assertSame(0, $user->tokens()->count());
        Event::assertDispatched(MemberSessionEnded::class);
        // No "account" hint for the member herself: the sign-out push is the only signal, and it carries no toast.
        Event::assertNotDispatched(MemberPageUpdated::class, static fn (MemberPageUpdated $event): bool => $event->userId === $user->id);
    }

    public function test_re_activating_a_member_sends_an_account_hint_on_her_own_channel(): void
    {
        $user = $this->member('boy', ['status' => 'suspended']);
        $this->loginAdmin('super-admin');
        Event::fake([MemberPageUpdated::class]);

        $this->patch('/admin/users/'.$user->id.'/status', ['status' => 'active', 'reason' => 'Mistake corrected after review.'])->assertRedirect();

        $this->assertSame('active', $user->fresh()->status);
        Event::assertDispatched(MemberPageUpdated::class, static fn (MemberPageUpdated $event): bool => $event->userId === $user->id
            && $event->resources === ['account']
            && $event->audienceRole === null);
    }

    // ---------------------------------------------------------------- unverified (removed by an admin)

    public function test_a_boy_whose_verification_an_admin_removed_is_locked_as_unverified(): void
    {
        $boy = $this->member('boy');
        $this->asMember($boy)->getJson('/api/v1/home')->assertOk();

        $this->loginAdmin('super-admin');
        $this->patch('/admin/users/'.$boy->id.'/verification', ['is_verified' => false, 'reason' => 'Photos did not match the profile.'])->assertRedirect();

        $this->asMember($boy)->getJson('/api/v1/home')->assertForbidden()
            ->assertJsonPath('code', 'account_unverified')
            ->assertJsonPath('message', 'Your account is no longer verified.');
        $this->asMember($boy)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.account_lock', 'unverified');
        $this->asMember($boy)->getJson('/api/v1/support/requests')->assertOk();
        $this->asMember($boy)->getJson('/api/v1/wallet')->assertForbidden()->assertJsonPath('code', 'account_unverified');
    }

    public function test_a_girl_whose_verification_was_removed_is_unverified_not_waiting(): void
    {
        $girl = $this->member('girl');
        $this->loginAdmin('super-admin');
        $this->patch('/admin/users/'.$girl->id.'/verification', ['is_verified' => false, 'reason' => 'Photos did not match the profile.'])->assertRedirect();

        $this->asMember($girl)->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('user.account_lock', 'unverified')
            ->assertJsonPath('user.verification_status', 'pending');
        $this->asMember($girl)->getJson('/api/v1/home')->assertForbidden()->assertJsonPath('code', 'account_unverified');
        $this->asMember($girl)->getJson('/api/v1/support/requests')->assertOk();
    }

    public function test_a_new_girl_who_was_never_verified_still_sees_the_waiting_state(): void
    {
        $girl = $this->member('girl', ['is_verified' => false]);

        $this->asMember($girl)->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('user.account_lock', null)
            ->assertJsonPath('user.verification_status', 'pending');
        $this->asMember($girl)->getJson('/api/v1/home')->assertForbidden()->assertJsonPath('code', 'verification_pending');
    }

    public function test_a_member_with_the_flag_unset_and_no_audit_row_is_not_locked(): void
    {
        $boy = $this->member('boy', ['is_verified' => false]);

        $this->assertFalse($boy->verificationRemovedByAdmin());
        $this->asMember($boy)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.account_lock', null);
        $this->asMember($boy)->getJson('/api/v1/home')->assertOk();
    }

    public function test_re_verifying_clears_the_unverified_lock(): void
    {
        $boy = $this->member('boy');
        $this->loginAdmin('super-admin');
        $this->patch('/admin/users/'.$boy->id.'/verification', ['is_verified' => false, 'reason' => 'Photos did not match the profile.'])->assertRedirect();
        $this->assertTrue($boy->fresh()->verificationRemovedByAdmin());

        $this->patch('/admin/users/'.$boy->id.'/verification', ['is_verified' => true, 'reason' => 'Checked the photos again.'])->assertRedirect();

        $this->assertFalse($boy->fresh()->verificationRemovedByAdmin());
        $this->asMember($boy)->getJson('/api/v1/home')->assertOk();
        $this->asMember($boy)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.account_lock', null);
    }

    public function test_deactivated_wins_over_unverified(): void
    {
        $boy = $this->member('boy', ['is_verified' => false, 'status' => 'suspended']);
        $this->audit($boy);

        $this->assertSame('deactivated', app(MemberAccountLock::class)->lockFor($boy));
    }

    public function test_the_audit_row_must_be_a_verification_change_for_this_user(): void
    {
        $boy = $this->member('boy', ['is_verified' => false]);
        $other = $this->member('boy', ['is_verified' => false]);
        $this->audit($other);
        $this->audit($boy, 'users.updated');

        $this->assertFalse($boy->fresh()->verificationRemovedByAdmin());
        $this->assertTrue($other->fresh()->verificationRemovedByAdmin());
    }

    // ---------------------------------------------------------------- broadcasting

    public function test_locked_members_get_their_own_channel_but_never_the_role_channel(): void
    {
        config(['broadcasting.default' => 'reverb']);
        require base_path('routes/channels.php');
        $auth = ['socket_id' => '1234.5678'];

        $active = $this->member('girl');
        $removed = $this->member('girl', ['is_verified' => false]);
        $this->audit($removed);
        $suspended = $this->member('girl', ['status' => 'suspended']);

        $this->asMember($active)->postJson('/api/broadcasting/auth', $auth + ['channel_name' => 'private-App.Members.girl'])->assertOk();
        $this->asMember($removed)->postJson('/api/broadcasting/auth', $auth + ['channel_name' => 'private-App.Members.girl'])->assertForbidden();
        $this->asMember($removed)->postJson('/api/broadcasting/auth', $auth + ['channel_name' => 'private-App.Models.User.'.$removed->id])->assertOk();

        $token = $suspended->createToken(MemberAccountLock::LOCKED_TOKEN_NAME)->plainTextToken;
        Auth::forgetGuards();
        $this->withToken($token)->postJson('/api/broadcasting/auth', $auth + ['channel_name' => 'private-App.Members.girl'])->assertForbidden();
        Auth::forgetGuards();
        $this->withToken($token)->postJson('/api/broadcasting/auth', $auth + ['channel_name' => 'private-App.Models.User.'.$suspended->id])->assertOk();
    }

    // ---------------------------------------------------------------- helpers

    /** @param array<string, mixed> $attributes */
    private function member(string $type, array $attributes = []): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create();
        $user->forceFill(['status' => 'active', 'is_verified' => true, ...$attributes])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);
        app(MemberWalletService::class)->coinWallet($user);

        return $user->fresh();
    }

    private function signInWebsite(): TestResponse
    {
        $challenge = $this->withHeaders(self::WEB)->postJson('/api/v1/website/auth/otp/request', ['phone' => self::PHONE])->assertAccepted()->json('challenge_id');

        return $this->withHeaders(self::WEB)->postJson('/api/v1/website/auth/otp/verify', ['phone' => self::PHONE, 'challenge_id' => $challenge, 'otp' => '123456']);
    }

    /** A stateful website request carrying the server-written lock marker. */
    private function lockSession(User $user): void
    {
        $this->withHeaders(self::WEB)->withSession([MemberAccountLock::SESSION_KEY => $user->id])->actingAs($user);
    }

    /** Fresh guard state per "request", as in production (the test guards cache the acting user). */
    private function asMember(User $user): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user->fresh());

        return $this;
    }

    private function audit(User $user, string $action = 'users.verification_changed'): void
    {
        DB::table('admin_audit_logs')->insert([
            'action' => $action, 'subject_type' => User::class, 'subject_id' => (string) $user->id, 'result' => 'succeeded',
            'before_values' => json_encode(['is_verified' => true]), 'after_values' => json_encode(['is_verified' => false]), 'created_at' => now(),
        ]);
    }

    private function loginAdmin(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Lock Admin', 'email' => $roleSlug.'@account-lock.example.test', 'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
