<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberSessionEnded;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CallSession;
use App\Models\User;
use App\Services\Auth\MemberSessionTerminator;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AdminForcedLogoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        config(['session.driver' => 'database']);
        $this->loginAsAdmin();
    }

    public function test_suspending_a_member_revokes_every_credential_and_pushes_a_logout(): void
    {
        $member = $this->member();
        $oldToken = $member->createToken('a')->plainTextToken;
        $member->createToken('b');
        $this->sessionRow($member);
        Event::fake([MemberSessionEnded::class]);

        $this->patch('/admin/users/'.$member->id.'/status', ['status' => 'suspended', 'reason' => 'Repeated abuse reports confirmed.'])->assertRedirect();

        $this->assertSame(0, $member->tokens()->count());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $member->id)->count());
        Event::assertDispatched(MemberSessionEnded::class, fn (MemberSessionEnded $e): bool => $e->userId === $member->id
            && $e->code === 'account_inactive'
            && $e->message === 'Your account is not active.');

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$oldToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_suspending_ends_an_active_call(): void
    {
        $member = $this->member();
        $peer = $this->member(['account_type' => 'boy']);
        $call = CallSession::query()->create([
            'caller_id' => $peer->id, 'callee_id' => $member->id, 'type' => 'audio', 'mode' => 'direct', 'status' => CallSession::STATUS_RINGING,
            'channel_name' => 'ch_'.Str::random(20), 'idempotency_key' => Str::random(20),
            'ring_expires_at' => now()->addSeconds(45), 'caller_last_seen_at' => now(), 'callee_last_seen_at' => now(),
        ]);

        $this->patch('/admin/users/'.$member->id.'/status', ['status' => 'suspended', 'reason' => 'Repeated abuse reports confirmed.'])->assertRedirect();

        $this->assertNotContains($call->fresh()->status, CallSession::ACTIVE_STATUSES);
    }

    public function test_suspending_a_boy_revokes_every_credential_and_pushes_a_logout(): void
    {
        $member = $this->member(['account_type' => 'boy']);
        $oldToken = $member->createToken('a')->plainTextToken;
        $member->createToken('b');
        $this->sessionRow($member);
        Event::fake([MemberSessionEnded::class]);

        $this->patch('/admin/users/'.$member->id.'/status', ['status' => 'suspended', 'reason' => 'Repeated abuse reports confirmed.'])->assertRedirect();

        $this->assertSame(0, $member->tokens()->count());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $member->id)->count());
        Event::assertDispatched(MemberSessionEnded::class, fn (MemberSessionEnded $e): bool => $e->userId === $member->id && $e->code === 'account_inactive');

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$oldToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_suspending_a_boy_ends_his_active_call(): void
    {
        $member = $this->member(['account_type' => 'boy']);
        $peer = $this->member(['account_type' => 'girl']);
        $call = CallSession::query()->create([
            'caller_id' => $member->id, 'callee_id' => $peer->id, 'type' => 'audio', 'mode' => 'direct', 'status' => CallSession::STATUS_RINGING,
            'channel_name' => 'ch_'.Str::random(20), 'idempotency_key' => Str::random(20),
            'ring_expires_at' => now()->addSeconds(45), 'caller_last_seen_at' => now(), 'callee_last_seen_at' => now(),
        ]);

        $this->patch('/admin/users/'.$member->id.'/status', ['status' => 'suspended', 'reason' => 'Repeated abuse reports confirmed.'])->assertRedirect();

        $this->assertNotContains($call->fresh()->status, CallSession::ACTIVE_STATUSES);
    }

    public function test_removing_a_boys_verification_logs_him_out(): void
    {
        $member = $this->member(['account_type' => 'boy']);
        $member->createToken('a');
        $this->sessionRow($member);
        Event::fake([MemberSessionEnded::class]);

        $this->patch('/admin/users/'.$member->id.'/verification', ['is_verified' => false, 'reason' => 'Photo needs a fresh check.'])->assertRedirect();

        $this->assertSame(0, $member->tokens()->count());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $member->id)->count());
        Event::assertDispatched(MemberSessionEnded::class, fn (MemberSessionEnded $e): bool => $e->userId === $member->id && $e->code === 'verification_removed');
    }

    public function test_removing_a_boys_verification_ends_his_active_call(): void
    {
        $member = $this->member(['account_type' => 'boy']);
        $call = $this->ringingCall($member, $this->member(['account_type' => 'girl']));

        $this->patch('/admin/users/'.$member->id.'/verification', ['is_verified' => false, 'reason' => 'Photo needs a fresh check.'])->assertRedirect();

        $this->assertNotContains($call->fresh()->status, CallSession::ACTIVE_STATUSES);
    }

    public function test_removing_a_girls_verification_ends_her_active_call(): void
    {
        $member = $this->member(['account_type' => 'girl']);
        $call = $this->ringingCall($this->member(['account_type' => 'boy']), $member);

        $this->patch('/admin/users/'.$member->id.'/verification', ['is_verified' => false, 'reason' => 'Photo needs a fresh check.'])->assertRedirect();

        $this->assertNotContains($call->fresh()->status, CallSession::ACTIVE_STATUSES);
    }

    public function test_reactivating_dispatches_nothing(): void
    {
        $member = $this->member(['status' => 'suspended']);
        Event::fake([MemberSessionEnded::class]);

        $this->patch('/admin/users/'.$member->id.'/status', ['status' => 'active', 'reason' => 'Support review finished, access restored.'])->assertRedirect();

        Event::assertNotDispatched(MemberSessionEnded::class);
    }

    public function test_removing_verification_logs_the_member_out_but_verifying_does_not(): void
    {
        $member = $this->member();
        $member->createToken('a');
        $this->sessionRow($member);
        Event::fake([MemberSessionEnded::class]);

        $this->patch('/admin/users/'.$member->id.'/verification', ['is_verified' => false, 'reason' => 'Photo needs a fresh check.'])->assertRedirect();

        $this->assertSame(0, $member->tokens()->count());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $member->id)->count());
        Event::assertDispatched(MemberSessionEnded::class, fn (MemberSessionEnded $e): bool => $e->userId === $member->id
            && $e->code === 'verification_removed'
            && $e->message === 'Your account is no longer verified. Please sign in again.');

        $member->createToken('again');
        Event::fake([MemberSessionEnded::class]);
        $this->patch('/admin/users/'.$member->id.'/verification', ['is_verified' => true, 'reason' => 'Photo checked and approved.'])->assertRedirect();

        Event::assertNotDispatched(MemberSessionEnded::class);
        $this->assertSame(1, $member->tokens()->count());
    }

    public function test_only_the_members_web_session_is_deleted_not_an_admin_session_with_the_same_id(): void
    {
        $member = $this->member();
        $adminId = (int) AdminUser::query()->value('id');
        $this->assertSame($adminId, $member->id, 'the fixture needs an admin and a member sharing one id');

        $this->sessionRow($member, 'member-web', Auth::guard('web')->getName());
        $this->sessionRow($member, 'admin-guard', Auth::guard('admin')->getName());
        $this->sessionRow($member, 'unreadable', null);

        $this->patch('/admin/users/'.$member->id.'/status', ['status' => 'suspended', 'reason' => 'Repeated abuse reports confirmed.'])->assertRedirect();

        $this->assertDatabaseMissing('sessions', ['id' => 'member-web']);
        $this->assertDatabaseHas('sessions', ['id' => 'admin-guard']);
        $this->assertDatabaseHas('sessions', ['id' => 'unreadable']);
        $this->get('/admin/users/'.$member->id)->assertOk();
    }

    public function test_a_change_reverted_before_commit_signs_nobody_out(): void
    {
        $member = $this->member();
        $member->createToken('a');
        Event::fake([MemberSessionEnded::class]);

        DB::transaction(function () use ($member): void {
            app(MemberSessionTerminator::class)->terminateAfterCommit($member, MemberSessionEnded::CODE_ACCOUNT_INACTIVE);
            app(MemberSessionTerminator::class)->terminateAfterCommit($member, MemberSessionEnded::CODE_VERIFICATION_REMOVED);
        });

        $this->assertSame(1, $member->tokens()->count());
        Event::assertNotDispatched(MemberSessionEnded::class);
    }

    public function test_the_event_goes_to_the_members_private_channel_instantly(): void
    {
        $event = new MemberSessionEnded(7, 'account_inactive', 'msg');

        $this->assertInstanceOf(ShouldBroadcastNow::class, $event);
        $this->assertSame('private-App.Models.User.7', $event->broadcastOn()[0]->name);
        $this->assertSame('member.session.ended', $event->broadcastAs());
        $this->assertSame(['code' => 'account_inactive', 'message' => 'msg'], $event->broadcastWith());
    }

    private function member(array $attributes = []): User
    {
        $type = $attributes['account_type'] ?? 'girl';
        unset($attributes['account_type']);
        $user = User::factory()->create();
        $user->forceFill(['status' => 'active', 'is_verified' => true, ...$attributes])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    private function ringingCall(User $caller, User $callee): CallSession
    {
        return CallSession::query()->create([
            'caller_id' => $caller->id, 'callee_id' => $callee->id, 'type' => 'audio', 'mode' => 'direct', 'status' => CallSession::STATUS_RINGING,
            'channel_name' => 'ch_'.Str::random(20), 'idempotency_key' => Str::random(20),
            'ring_expires_at' => now()->addSeconds(45), 'caller_last_seen_at' => now(), 'callee_last_seen_at' => now(),
        ]);
    }

    private function sessionRow(User $user, ?string $id = null, ?string $loginKey = 'web'): void
    {
        $loginKey = $loginKey === 'web' ? Auth::guard('web')->getName() : $loginKey;
        DB::table('sessions')->insert([
            'id' => $id ?? Str::random(40), 'user_id' => $user->id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'test', 'payload' => base64_encode($loginKey === null ? 'garbage' : serialize([$loginKey => $user->id])), 'last_activity' => time(),
        ]);
    }

    private function loginAsAdmin(): void
    {
        $admin = AdminUser::query()->create([
            'name' => 'Admin Test', 'email' => 'operations-admin@example.test', 'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'operations-admin')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);
    }
}
