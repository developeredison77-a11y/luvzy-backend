<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\AdminUsersUpdated;
use App\Events\MemberPresenceChanged;
use App\Models\AdminUser;
use App\Models\User;
use App\Services\Auth\MemberSessionTerminator;
use App\Services\Presence\PresenceRecorder;
use App\Services\Presence\SessionEndPresence;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** Every real change of `users.presence_status` goes through the recorder: one history row, one event, no-ops are silent. */
final class PresenceRecorderTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_change_updates_the_status_writes_history_and_dispatches_the_event_once(): void
    {
        $girl = $this->member('girl', 'online');
        Event::fake([MemberPresenceChanged::class, AdminUsersUpdated::class]);

        $changed = app(PresenceRecorder::class)->change($girl, 'offline', MemberPresenceChanged::SOURCE_MEMBER);

        $this->assertTrue($changed);
        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertSame('offline', $girl->presence_status);
        $this->assertDatabaseHas('member_presence_changes', ['user_id' => $girl->id, 'from_status' => 'online', 'to_status' => 'offline', 'source' => 'member', 'admin_user_id' => null]);
        $this->assertDatabaseCount('member_presence_changes', 1);
        Event::assertDispatchedTimes(MemberPresenceChanged::class, 1);
        Event::assertDispatched(MemberPresenceChanged::class, fn (MemberPresenceChanged $e): bool => $e->userId === $girl->id && $e->from === 'online' && $e->to === 'offline' && $e->source === 'member');
        Event::assertDispatched(AdminUsersUpdated::class, fn (AdminUsersUpdated $e): bool => $e->userIds === [$girl->id] && $e->fields === ['presence_status']);
        $this->assertTrue($girl->wasChanged('presence_status'));
    }

    public function test_the_same_status_is_a_no_op_with_no_row_and_no_event(): void
    {
        $girl = $this->member('girl', 'online');
        Event::fake([MemberPresenceChanged::class, AdminUsersUpdated::class]);

        $this->assertFalse(app(PresenceRecorder::class)->change($girl, 'online', MemberPresenceChanged::SOURCE_MEMBER));

        $this->assertDatabaseCount('member_presence_changes', 0);
        Event::assertNotDispatched(MemberPresenceChanged::class);
        Event::assertNotDispatched(AdminUsersUpdated::class);
    }

    public function test_a_stale_in_memory_model_cannot_record_a_change_that_already_happened(): void
    {
        $girl = $this->member('girl', 'online');
        $stale = User::query()->find($girl->id);
        DB::table('users')->where('id', $girl->id)->update(['presence_status' => 'offline']);
        Event::fake([MemberPresenceChanged::class]);

        // The stored value is already offline: nothing changes, even though the loaded model still says online.
        $this->assertFalse(app(PresenceRecorder::class)->change($stale, 'offline', MemberPresenceChanged::SOURCE_MEMBER));
        $this->assertDatabaseCount('member_presence_changes', 0);

        // A stale `from` is corrected from the stored value: the history shows what really changed.
        $stale = User::query()->find($girl->id);
        DB::table('users')->where('id', $girl->id)->update(['presence_status' => 'unknown']);
        $this->assertTrue(app(PresenceRecorder::class)->change($stale, 'online', MemberPresenceChanged::SOURCE_MEMBER));
        $this->assertDatabaseHas('member_presence_changes', ['user_id' => $girl->id, 'from_status' => 'unknown', 'to_status' => 'online']);
        Event::assertDispatchedTimes(MemberPresenceChanged::class, 1);
    }

    public function test_an_unknown_status_can_be_changed_and_an_admin_is_stored_on_the_row(): void
    {
        $girl = $this->member('girl', 'unknown');
        $admin = AdminUser::query()->create(['name' => 'Ops', 'email' => 'ops@presence.example.test', 'password' => 'x-password-123']);

        $this->assertTrue(app(PresenceRecorder::class)->change($girl, 'online', MemberPresenceChanged::SOURCE_ADMIN, $admin));

        $this->assertDatabaseHas('member_presence_changes', ['user_id' => $girl->id, 'from_status' => 'unknown', 'to_status' => 'online', 'source' => 'admin', 'admin_user_id' => $admin->id]);
    }

    public function test_the_member_switch_is_recorded_with_the_member_source_and_repeats_are_silent(): void
    {
        $girl = $this->member('girl', 'online');
        Event::fake([MemberPresenceChanged::class]);

        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => false])->assertOk();
        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => false])->assertOk();
        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();

        $this->assertSame('online', $girl->fresh()->presence_status);
        $this->assertSame(
            [['online', 'offline', 'member'], ['offline', 'online', 'member']],
            DB::table('member_presence_changes')->where('user_id', $girl->id)->orderBy('id')->get()->map(fn ($r): array => [$r->from_status, $r->to_status, $r->source])->all(),
        );
        Event::assertDispatchedTimes(MemberPresenceChanged::class, 2);
        $this->assertNotNull($girl->fresh()->last_seen_at);
    }

    public function test_a_boy_never_gets_a_presence_change(): void
    {
        $boy = $this->member('boy', 'online');

        $this->actingAs($boy)->patchJson('/api/v1/home/presence', ['online' => false])->assertOk()->assertJsonPath('online', true);

        $this->assertSame('online', $boy->fresh()->presence_status);
        $this->assertDatabaseCount('member_presence_changes', 0);
    }

    public function test_the_last_token_logging_out_sets_a_girl_offline_with_the_session_ended_source(): void
    {
        $girl = $this->member('girl', 'online');
        $token = $girl->createToken('luvzy-mobile')->plainTextToken;
        Event::fake([MemberPresenceChanged::class]);

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertDatabaseHas('member_presence_changes', ['user_id' => $girl->id, 'from_status' => 'online', 'to_status' => 'offline', 'source' => 'session_ended']);
        Event::assertDispatched(MemberPresenceChanged::class, fn (MemberPresenceChanged $e): bool => $e->source === 'session_ended');
    }

    public function test_logging_out_one_of_two_devices_keeps_her_online(): void
    {
        $girl = $this->member('girl', 'online');
        $first = $girl->createToken('luvzy-mobile')->plainTextToken;
        $girl->createToken('luvzy-mobile');

        $this->withToken($first)->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertSame('online', $girl->fresh()->presence_status);
        $this->assertDatabaseCount('member_presence_changes', 0);
    }

    public function test_an_expired_other_token_does_not_keep_her_online(): void
    {
        $girl = $this->member('girl', 'online');
        $first = $girl->createToken('luvzy-mobile')->plainTextToken;
        $girl->createToken('luvzy-mobile')->accessToken->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->withToken($first)->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertSame('offline', $girl->fresh()->presence_status);
    }

    public function test_logging_out_while_already_offline_or_as_a_boy_records_nothing(): void
    {
        $offlineGirl = $this->member('girl', 'offline');
        $boy = $this->member('boy', 'online');

        $this->withToken($offlineGirl->createToken('luvzy-mobile')->plainTextToken)->postJson('/api/v1/auth/logout')->assertOk();
        $this->withToken($boy->createToken('luvzy-mobile')->plainTextToken)->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertDatabaseCount('member_presence_changes', 0);
        $this->assertSame('online', $boy->fresh()->presence_status);
    }

    public function test_revoking_every_credential_sets_an_online_girl_offline_but_not_a_boy(): void
    {
        $girl = $this->member('girl', 'online');
        $girl->createToken('a');
        $girl->createToken('b');
        $boy = $this->member('boy', 'online');
        $boy->createToken('a');

        app(MemberSessionTerminator::class)->revoke($girl->fresh());
        app(MemberSessionTerminator::class)->revoke($boy->fresh());

        $this->assertSame(0, $girl->tokens()->count());
        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertDatabaseHas('member_presence_changes', ['user_id' => $girl->id, 'source' => 'session_ended']);
        $this->assertSame('online', $boy->fresh()->presence_status);
        $this->assertDatabaseMissing('member_presence_changes', ['user_id' => $boy->id]);
    }

    public function test_a_suspended_girls_request_ends_her_token_and_sets_her_offline(): void
    {
        $girl = $this->member('girl', 'online');
        $token = $girl->createToken('luvzy-mobile')->plainTextToken;
        $girl->forceFill(['status' => 'suspended'])->save();

        $this->withToken($token)->getJson('/api/v1/home/explore')->assertUnauthorized();

        $this->assertSame('offline', $girl->fresh()->presence_status);
        $this->assertDatabaseHas('member_presence_changes', ['user_id' => $girl->id, 'source' => 'session_ended']);
    }

    public function test_the_sweep_sets_only_online_girls_without_a_live_token_offline(): void
    {
        $live = $this->member('girl', 'online');
        $live->createToken('luvzy-mobile');
        $expired = $this->member('girl', 'online');
        $expired->createToken('luvzy-mobile')->accessToken->forceFill(['expires_at' => now()->subMinute()])->save();
        $pruned = $this->member('girl', 'online');
        $alreadyOffline = $this->member('girl', 'offline');
        $boy = $this->member('boy', 'online');
        Event::fake([MemberPresenceChanged::class]);

        $this->artisan('presence:sweep-ended-sessions')->expectsOutputToContain('Set 2 girls offline')->assertSuccessful();

        $this->assertSame('online', $live->fresh()->presence_status);
        $this->assertSame('offline', $expired->fresh()->presence_status);
        $this->assertSame('offline', $pruned->fresh()->presence_status);
        $this->assertSame('online', $boy->fresh()->presence_status);
        $this->assertSame(2, DB::table('member_presence_changes')->where('source', 'session_ended')->count());
        $this->assertDatabaseMissing('member_presence_changes', ['user_id' => $alreadyOffline->id]);
        Event::assertDispatchedTimes(MemberPresenceChanged::class, 2);
    }

    public function test_the_sweep_checks_tokens_in_one_query_per_chunk_not_per_girl(): void
    {
        foreach (range(1, 6) as $i) {
            $this->member('girl', 'online')->createToken('luvzy-mobile');
        }
        $tokenQueries = 0;
        DB::listen(function ($query) use (&$tokenQueries): void {
            if (str_contains($query->sql, 'personal_access_tokens')) {
                $tokenQueries++;
            }
        });

        app(SessionEndPresence::class)->sweepWithoutSession();

        $this->assertSame(1, $tokenQueries);
    }

    public function test_the_history_prune_deletes_only_rows_older_than_ninety_days(): void
    {
        $girl = $this->member('girl', 'online');
        DB::table('member_presence_changes')->insert([
            ['user_id' => $girl->id, 'from_status' => 'online', 'to_status' => 'offline', 'source' => 'member', 'created_at' => now()->subDays(91)],
            ['user_id' => $girl->id, 'from_status' => 'offline', 'to_status' => 'online', 'source' => 'member', 'created_at' => now()->subDays(89)],
        ]);

        $this->artisan('presence:prune-history')->expectsOutputToContain('Deleted 1 presence changes')->assertSuccessful();

        $this->assertDatabaseCount('member_presence_changes', 1);
        $this->assertDatabaseHas('member_presence_changes', ['to_status' => 'online']);
    }

    public function test_the_new_commands_are_scheduled(): void
    {
        $scheduled = collect(app(Schedule::class)->events())->map(fn ($event): string => (string) $event->command);
        foreach (['presence:sweep-ended-sessions', 'presence:prune-history', 'host-plans:enforce-eligibility'] as $command) {
            $this->assertTrue($scheduled->contains(fn (string $line): bool => str_contains($line, $command)), $command.' is not scheduled.');
        }
    }

    private function member(string $type, string $presence): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create();
        $user->forceFill(['status' => 'active', 'is_verified' => true, 'presence_status' => $presence, 'last_seen_at' => now()])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $user->fresh(['profile']);
    }
}
