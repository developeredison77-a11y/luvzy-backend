<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Events\MemberSessionEnded;
use App\Models\CallSession;
use App\Models\User;
use App\Models\UserStatusHistory;
use App\Models\WithdrawalRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.legacy_email_auth_enabled' => true]);
    }

    private const PHONE = '+919876543210';

    public function test_account_deletion_requires_authentication(): void
    {
        $this->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])->assertUnauthorized();
    }

    public function test_confirmation_must_be_the_exact_word_and_reason_is_bounded(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $this->postJson('/api/v1/account/deletion', [])->assertUnprocessable()->assertJsonValidationErrors('confirmation');
        $this->postJson('/api/v1/account/deletion', ['confirmation' => 'delete'])->assertUnprocessable()->assertJsonValidationErrors('confirmation');
        $this->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE', 'reason' => str_repeat('x', 501)])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assertSame('active', $user->fresh()->status);
        $this->assertSame(0, UserStatusHistory::query()->count());
    }

    public function test_an_account_that_is_not_active_cannot_use_the_endpoint(): void
    {
        $user = $this->member(['status' => 'suspended']);

        $this->actingAs($user)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])->assertUnauthorized();
        $this->assertSame(0, UserStatusHistory::query()->count());
    }

    public function test_deletion_closes_the_account_records_history_revokes_tokens_and_keeps_all_rows(): void
    {
        $user = $this->member();
        $other = $this->member();
        $token = $user->createToken('luvzy-mobile')->plainTextToken;
        $otherToken = $user->createToken('second-device')->plainTextToken;
        $strangerToken = $other->createToken('luvzy-mobile')->plainTextToken;
        $this->assertSame(2, $user->tokens()->count());

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();
        $this->withToken($token)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE', 'reason' => 'Moving <b>on</b>'])
            ->assertOk()
            ->assertJsonPath('message', 'Your account has been closed.')
            ->assertJsonStructure(['data' => ['closed_at']]);

        $fresh = $user->fresh();
        $this->assertSame('suspended', $fresh->status);
        $this->assertNotNull($fresh);
        $this->assertNotNull($fresh->profile);
        $history = UserStatusHistory::query()->where('user_id', $user->id)->sole();
        $this->assertSame('active', $history->from_status);
        $this->assertSame('suspended', $history->to_status);
        $this->assertNull($history->admin_user_id);
        $this->assertSame('Member requested account deletion: Moving on', $history->reason);
        $this->assertSame(0, $user->tokens()->count());

        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
        Auth::forgetGuards();
        $this->withToken($otherToken)->getJson('/api/v1/notifications')->assertUnauthorized();
        Auth::forgetGuards();
        $this->withToken($strangerToken)->getJson('/api/v1/auth/me')->assertOk();
        $this->assertSame('active', $other->fresh()->status);
    }

    public function test_deletion_ends_the_website_session(): void
    {
        $user = $this->member();
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);

        $this->actingAs($user)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])->assertOk();

        $this->assertGuest('web');
        $this->assertSame('suspended', $user->fresh()->status);
        $this->assertSame('Member requested account deletion.', UserStatusHistory::query()->where('user_id', $user->id)->value('reason'));
    }

    public function test_closed_account_signs_in_again_by_otp_only_into_the_deactivated_lock_and_never_by_password(): void
    {
        $user = $this->member(['phone_number' => self::PHONE, 'email' => 'closed@example.test']);
        $this->actingAs($user)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])->assertOk();
        Auth::forgetGuards();
        $this->app['session']->flush();
        $web = ['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/'];

        foreach (['website' => $web, 'app' => []] as $client => $headers) {
            $challenge = $this->withHeaders($headers)->postJson("/api/v1/{$client}/auth/otp/request", ['phone' => self::PHONE])->assertAccepted()->json('challenge_id');
            $verified = $this->withHeaders($headers)->postJson("/api/v1/{$client}/auth/otp/verify", ['phone' => self::PHONE, 'challenge_id' => $challenge, 'otp' => '123456'])
                ->assertOk()
                ->assertJsonPath('user.id', $user->id)
                ->assertJsonPath('user.account_lock', 'deactivated')
                ->assertJsonMissingPath('registration_required');

            if ($client === 'app') {
                $this->assertNotEmpty($verified->json('token'));
            } else {
                $this->assertAuthenticatedAs($user, 'web');
                Auth::forgetGuards();
                $this->app['session']->flush();
            }
        }

        // It is never re-registered: the number still belongs to the closed account.
        $this->assertSame(1, User::query()->where('phone_number', self::PHONE)->count());
        // The legacy password login still refuses a closed account.
        $this->postJson('/api/v1/auth/login', ['email' => 'closed@example.test', 'password' => 'password'])->assertUnprocessable();
        $this->assertSame('suspended', $user->fresh()->status);
    }

    public function test_an_active_call_blocks_deletion(): void
    {
        foreach ([CallSession::STATUS_ONGOING, CallSession::STATUS_RINGING] as $status) {
            $user = $this->member();
            $peer = $this->member();
            $this->makeCall($peer, $user, $status);

            $this->actingAs($user)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('account');
            $this->assertSame('active', $user->fresh()->status);
            $this->assertSame(0, UserStatusHistory::query()->where('user_id', $user->id)->count());
        }
    }

    public function test_a_stale_ringing_call_and_finished_calls_do_not_block_deletion(): void
    {
        $user = $this->member();
        $peer = $this->member();
        $this->makeCall($user, $peer, CallSession::STATUS_ENDED);
        $this->makeCall($peer, $user, CallSession::STATUS_RINGING, now()->subMinutes(5));

        $this->actingAs($user)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])->assertOk();
        $this->assertSame('suspended', $user->fresh()->status);
        $this->assertSame('missed', CallSession::query()->where('status', '!=', 'ended')->sole()->status);
    }

    public function test_a_withdrawal_in_progress_blocks_deletion_but_a_settled_one_does_not(): void
    {
        $user = $this->member();
        $this->withdrawal($user, 'rejected');
        $pending = $this->withdrawal($user, 'pending');

        $this->actingAs($user)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('account');
        $this->assertSame('active', $user->fresh()->status);

        DB::table('withdrawal_requests')->where('id', $pending)->update(['status' => 'completed']);
        $this->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])->assertOk();
        $this->assertSame(2, WithdrawalRequest::query()->where('user_id', $user->id)->count());
    }

    public static function memberTypes(): array
    {
        return ['boy' => ['boy', 'girl'], 'girl' => ['girl', 'boy']];
    }

    #[DataProvider('memberTypes')]
    public function test_deletion_signs_out_every_other_device_and_tells_the_opposite_role(string $type, string $audience): void
    {
        config(['session.driver' => 'database']);
        $user = $this->member([], $type);
        $user->createToken('this-device');
        $user->createToken('other-device');
        $this->sessionRow($user);
        Event::fake([MemberSessionEnded::class, MemberPageUpdated::class]);

        $this->actingAs($user)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])->assertOk();

        $this->assertSame('suspended', $user->fresh()->status);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        Event::assertDispatchedTimes(MemberSessionEnded::class, 1);
        Event::assertDispatched(MemberSessionEnded::class, fn (MemberSessionEnded $e): bool => $e->userId === $user->id && $e->code === MemberSessionEnded::CODE_ACCOUNT_INACTIVE);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->audienceRole === $audience && in_array('stories', $e->resources, true));
    }

    public function test_a_deletion_refused_because_of_a_call_pushes_no_logout(): void
    {
        $user = $this->member();
        $user->createToken('other-device');
        $this->makeCall($this->member(), $user, CallSession::STATUS_ONGOING);
        Event::fake([MemberSessionEnded::class]);

        $this->actingAs($user)->postJson('/api/v1/account/deletion', ['confirmation' => 'DELETE'])->assertUnprocessable();

        Event::assertNotDispatched(MemberSessionEnded::class);
        $this->assertSame(1, $user->tokens()->count());
    }

    private function sessionRow(User $user): void
    {
        DB::table('sessions')->insert([
            'id' => Str::random(40), 'user_id' => $user->id, 'ip_address' => '127.0.0.1', 'user_agent' => 'test',
            'payload' => base64_encode(serialize([Auth::guard('web')->getName() => $user->id])), 'last_activity' => time(),
        ]);
    }

    private function member(array $attributes = [], string $type = 'girl'): User
    {
        $user = User::factory()->create();
        $user->forceFill(['status' => 'active', 'is_verified' => true, ...$attributes])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user;
    }

    private function makeCall(User $caller, User $callee, string $status, $ringExpiresAt = null): CallSession
    {
        return CallSession::query()->create([
            'caller_id' => $caller->id, 'callee_id' => $callee->id, 'type' => 'audio', 'mode' => 'direct', 'status' => $status,
            'channel_name' => 'ch_'.Str::random(20), 'idempotency_key' => Str::random(20),
            'ring_expires_at' => $ringExpiresAt ?? now()->addSeconds(45), 'answered_at' => $status === 'ongoing' ? now() : null,
            'caller_last_seen_at' => now(), 'callee_last_seen_at' => now(),
        ]);
    }

    private function withdrawal(User $user, string $status): int
    {
        return DB::table('withdrawal_requests')->insertGetId([
            'request_reference' => (string) Str::uuid(), 'user_id' => $user->id, 'amount_minor' => 50_000, 'currency' => 'INR',
            'status' => $status, 'requested_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
