<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\MemberAccountLock;
use App\Services\Wallet\MemberWalletService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Extra coverage for the account lock: the lock session cannot reach the member features (website and mobile twins),
 * the lock marker cannot be earned by an active member, and re-activation re-opens the very same credential.
 */
final class AccountLockCoverageTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+919876543298';

    private const WEB = ['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/'];

    /** Member features a locked member must never reach: [method, path suffix after /api/v1 or /api/mobile/v1, body]. */
    private const BLOCKED = [
        ['GET', '/home', []],
        ['GET', '/home/explore', []],
        ['GET', '/wallet', []],
        ['GET', '/calls', []],
        ['GET', '/calls/config', []],
        ['POST', '/calls', []],
        ['GET', '/chat/conversations', []],
        ['GET', '/chat/unread-count', []],
        ['GET', '/home/stories', []],
        ['GET', '/home/stories/mine', []],
        ['POST', '/account/deletion', ['confirmation' => 'DELETE']],
        ['POST', '/host-terms/acceptance', []],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        RateLimiter::clear('support-request');
    }

    public function test_a_deactivated_token_is_blocked_from_every_member_feature_on_both_api_prefixes(): void
    {
        $user = $this->member('girl', ['status' => 'suspended']);
        $token = $user->createToken(MemberAccountLock::LOCKED_TOKEN_NAME)->plainTextToken;

        foreach (['/api/mobile/v1', '/api/v1'] as $prefix) {
            foreach (self::BLOCKED as [$method, $path, $body]) {
                Auth::forgetGuards();
                $this->withToken($token)->json($method, $prefix.$path, $body)
                    ->assertForbidden("$method $prefix$path must be locked")
                    ->assertJsonPath('code', 'account_deactivated');
            }
        }

        $this->assertSame(1, $user->tokens()->count(), 'a lock token is never revoked by a blocked call');
    }

    public function test_a_deactivated_website_session_is_blocked_from_every_member_feature(): void
    {
        $user = $this->member('boy', ['status' => 'suspended']);
        $this->withHeaders(self::WEB)->withSession([MemberAccountLock::SESSION_KEY => $user->id])->actingAs($user);

        foreach (self::BLOCKED as [$method, $path, $body]) {
            $this->json($method, '/api/v1'.$path, $body)
                ->assertForbidden("$method $path must be locked")
                ->assertJsonPath('code', 'account_deactivated');
        }
    }

    public function test_an_unverified_member_is_blocked_from_member_features_but_keeps_support_and_account_basics(): void
    {
        $boy = $this->member('boy', ['is_verified' => false]);
        $this->audit($boy);
        $token = $boy->createToken('luvzy-mobile')->plainTextToken;

        foreach (['/api/mobile/v1', '/api/v1'] as $prefix) {
            foreach ([['GET', '/home'], ['GET', '/home/explore'], ['GET', '/wallet'], ['GET', '/calls'], ['GET', '/chat/conversations'], ['GET', '/home/stories']] as [$method, $path]) {
                Auth::forgetGuards();
                $this->withToken($token)->json($method, $prefix.$path)
                    ->assertForbidden("$method $prefix$path must be locked")
                    ->assertJsonPath('code', 'account_unverified');
            }
            Auth::forgetGuards();
            $this->withToken($token)->getJson($prefix.'/support/requests')->assertOk();
            Auth::forgetGuards();
            $this->withToken($token)->getJson($prefix.'/auth/me')->assertOk()->assertJsonPath('user.account_lock', 'unverified');
        }
    }

    public function test_a_lock_session_can_sign_out_on_the_website_and_use_support(): void
    {
        $user = $this->member('boy', ['status' => 'suspended']);
        $this->withHeaders(self::WEB)->withSession([MemberAccountLock::SESSION_KEY => $user->id])->actingAs($user);

        $this->getJson('/api/v1/support/requests')->assertOk();
        $this->postJson('/api/v1/support/requests', ['topic' => 'coins', 'subject' => 'Please reactivate my account', 'message' => 'I closed it by mistake, please help.'])->assertCreated();
        $this->postJson('/api/v1/auth/logout')->assertSuccessful();
    }

    // ---------------------------------------------------------------- the marker cannot be earned by an active member

    public function test_an_active_app_member_signs_in_normally_and_a_later_suspension_gives_401_not_a_lock(): void
    {
        $user = $this->member('boy', ['phone_number' => self::PHONE]);

        $challenge = $this->postJson('/api/mobile/v1/auth/otp/request', ['phone' => self::PHONE])->assertAccepted()->json('challenge_id');
        $token = $this->postJson('/api/mobile/v1/auth/otp/verify', ['phone' => self::PHONE, 'challenge_id' => $challenge, 'otp' => '123456'])
            ->assertOk()->json('token');
        $this->assertSame('luvzy-mobile', $user->tokens()->sole()->name);

        $user->forceFill(['status' => 'suspended'])->save();
        Auth::forgetGuards();

        // Even the routes a lock session may use answer 401 for this older credential, and it is revoked.
        $this->withToken($token)->getJson('/api/mobile/v1/auth/me')->assertUnauthorized()->assertJsonPath('code', 'account_inactive');
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_an_active_website_member_signs_in_without_a_marker_and_a_later_suspension_gives_401_not_a_lock(): void
    {
        $user = $this->member('boy', ['phone_number' => self::PHONE]);

        $challenge = $this->withHeaders(self::WEB)->postJson('/api/v1/website/auth/otp/request', ['phone' => self::PHONE])->assertAccepted()->json('challenge_id');
        $this->withHeaders(self::WEB)->postJson('/api/v1/website/auth/otp/verify', ['phone' => self::PHONE, 'challenge_id' => $challenge, 'otp' => '123456'])->assertOk();
        $this->assertNull(session(MemberAccountLock::SESSION_KEY));

        $user->forceFill(['status' => 'suspended'])->save();
        $this->app['auth']->forgetGuards();

        // A session without the marker, as the active sign-in produced.
        $this->withHeaders(self::WEB)->withSession([])->actingAs($user->fresh())
            ->getJson('/api/v1/support/requests')->assertUnauthorized()->assertJsonPath('code', 'account_inactive');
    }

    public function test_a_session_that_signed_in_active_loses_a_stale_lock_marker(): void
    {
        $member = $this->member('boy', ['phone_number' => self::PHONE]);

        $challenge = $this->withHeaders(self::WEB)->postJson('/api/v1/website/auth/otp/request', ['phone' => self::PHONE])->assertAccepted()->json('challenge_id');
        $this->withSession([MemberAccountLock::SESSION_KEY => $member->id + 1000])->withHeaders(self::WEB)
            ->postJson('/api/v1/website/auth/otp/verify', ['phone' => self::PHONE, 'challenge_id' => $challenge, 'otp' => '123456'])->assertOk();

        $this->assertNull(session(MemberAccountLock::SESSION_KEY));
    }

    // ---------------------------------------------------------------- re-activation

    public function test_a_member_who_signed_in_suspended_and_was_reactivated_keeps_using_the_same_token_fully(): void
    {
        $user = $this->member('girl', ['status' => 'suspended', 'phone_number' => self::PHONE]);

        $challenge = $this->postJson('/api/mobile/v1/auth/otp/request', ['phone' => self::PHONE])->assertAccepted()->json('challenge_id');
        $token = $this->postJson('/api/mobile/v1/auth/otp/verify', ['phone' => self::PHONE, 'challenge_id' => $challenge, 'otp' => '123456'])
            ->assertOk()->assertJsonPath('user.account_lock', 'deactivated')->json('token');

        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/mobile/v1/wallet')->assertForbidden()->assertJsonPath('code', 'account_deactivated');

        $user->forceFill(['status' => 'active'])->save();

        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/mobile/v1/auth/me')->assertOk()->assertJsonPath('user.account_lock', null);
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/mobile/v1/wallet')->assertOk();
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/mobile/v1/home')->assertOk();
    }

    public function test_a_lock_website_session_works_fully_once_the_member_is_reactivated(): void
    {
        $user = $this->member('boy', ['status' => 'suspended']);
        $this->withHeaders(self::WEB)->withSession([MemberAccountLock::SESSION_KEY => $user->id])->actingAs($user);

        $this->getJson('/api/v1/wallet')->assertForbidden()->assertJsonPath('code', 'account_deactivated');

        $user->forceFill(['status' => 'active'])->save();
        $this->getJson('/api/v1/wallet')->assertOk();
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.account_lock', null);
    }

    public function test_a_deactivated_token_cannot_register_a_push_device(): void
    {
        $user = $this->member('girl', ['status' => 'suspended']);
        $token = $user->createToken(MemberAccountLock::LOCKED_TOKEN_NAME)->plainTextToken;

        $this->withToken($token)->postJson('/api/mobile/v1/devices', ['token' => 'abc', 'platform' => 'android'])
            ->assertForbidden()->assertJsonPath('code', 'account_deactivated');
    }

    public function test_a_boy_whose_verification_was_removed_never_gets_the_role_channel(): void
    {
        config(['broadcasting.default' => 'reverb']);
        require base_path('routes/channels.php');
        $auth = ['socket_id' => '1234.5678'];
        $active = $this->member('boy');
        $removed = $this->member('boy', ['is_verified' => false]);
        $this->audit($removed);
        Sanctum::actingAs($active);
        $this->postJson('/api/broadcasting/auth', $auth + ['channel_name' => 'private-App.Members.boy'])->assertOk();
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($removed->fresh());
        $this->postJson('/api/broadcasting/auth', $auth + ['channel_name' => 'private-App.Members.boy'])->assertForbidden();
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

    private function audit(User $user): void
    {
        DB::table('admin_audit_logs')->insert([
            'action' => 'users.verification_changed', 'subject_type' => User::class, 'subject_id' => (string) $user->id, 'result' => 'succeeded',
            'before_values' => json_encode(['is_verified' => true]), 'after_values' => json_encode(['is_verified' => false]), 'created_at' => now(),
        ]);
    }
}
