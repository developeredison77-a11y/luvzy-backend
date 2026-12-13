<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Events\MemberPresencePatched;
use App\Jobs\BroadcastMemberPresence;
use App\Models\AdminUser;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Models\UserInteraction;
use App\Services\Admin\UserPresenceService;
use App\Services\Realtime\PresencePayload;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A listable girl's presence change reaches each eligible boy on his own channel; blocked pairs get nothing. */
final class MemberPresencePatchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['broadcasting.default' => 'reverb']);
    }

    public function test_a_listable_girl_going_offline_patches_each_eligible_boy_on_his_own_channel(): void
    {
        $girl = $this->member('girl');
        $boyA = $this->member('boy');
        $boyB = $this->member('boy');
        Event::fake([MemberPageUpdated::class, MemberPresencePatched::class]);

        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => false])->assertOk();

        $patches = Event::dispatched(MemberPresencePatched::class);
        $this->assertCount(1, $patches);
        $event = $patches->first()[0];
        $this->assertEqualsCanonicalizing([$boyA->id, $boyB->id], $event->recipientIds);
        $this->assertSame(['resources' => [], 'members' => [['id' => $girl->id, 'online' => false]]], $event->broadcastWith());
        $this->assertSame('member.page.updated', $event->broadcastAs());
        $channels = array_map(fn (PrivateChannel $channel): string => $channel->name, $event->broadcastOn());
        $this->assertEqualsCanonicalizing(['private-App.Models.User.'.$boyA->id, 'private-App.Models.User.'.$boyB->id], $channels);

        $this->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();
        $last = Event::dispatched(MemberPresencePatched::class)->last()[0];
        $this->assertSame([['id' => $girl->id, 'online' => true]], $last->members);
    }

    public function test_blocked_pairs_in_either_direction_and_unseen_or_inactive_members_get_nothing(): void
    {
        $girl = $this->member('girl');
        $eligible = $this->member('boy');
        $blockedHer = $this->member('boy');
        $blockedByHer = $this->member('boy');
        $stale = $this->member('boy');
        $stale->forceFill(['last_seen_at' => now()->subDays(3)])->save();
        $suspended = $this->member('boy');
        $suspended->forceFill(['status' => 'suspended'])->save();
        $otherGirl = $this->member('girl');
        UserInteraction::query()->create(['user_id' => $blockedHer->id, 'target_user_id' => $girl->id, 'type' => 'block']);
        UserInteraction::query()->create(['user_id' => $girl->id, 'target_user_id' => $blockedByHer->id, 'type' => 'block']);
        Event::fake([MemberPageUpdated::class, MemberPresencePatched::class]);

        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => false])->assertOk();

        $ids = Event::dispatched(MemberPresencePatched::class)->flatMap(fn (array $args): array => $args[0]->recipientIds)->all();
        $this->assertSame([$eligible->id], $ids);
        $this->assertNotContains($otherGirl->id, $ids);
    }

    public function test_recipients_are_split_into_chunks_of_the_channel_limit(): void
    {
        $girl = $this->member('girl');
        $count = PresencePayload::CHUNK + 5;
        $now = now();
        for ($i = 0; $i < $count; $i++) {
            $this->member('boy');
        }
        Event::fake([MemberPresencePatched::class]);

        (new BroadcastMemberPresence($girl->id))->handle();

        $sizes = Event::dispatched(MemberPresencePatched::class)->map(fn (array $args): int => count($args[0]->recipientIds))->all();
        $this->assertSame([PresencePayload::CHUNK, 5], $sizes);
        $this->assertNotNull($now);
    }

    public function test_the_shared_audience_and_own_channel_events_are_exactly_as_before(): void
    {
        $girl = $this->member('girl');
        $this->member('boy');
        Event::fake([MemberPageUpdated::class, MemberPresencePatched::class]);

        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => false])->assertOk();

        Event::assertDispatchedTimes(MemberPageUpdated::class, 2);
        foreach (Event::dispatched(MemberPageUpdated::class) as [$event]) {
            $this->assertSame(['resources' => ['presence', 'explore', 'calls', 'home']], $event->broadcastWith());
        }
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === 0 && $event->audienceRole === 'boy');
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $girl->id && $event->audienceRole === null);
    }

    /** @return array<string, array{0: callable(User): void}> */
    public static function unlistable(): array
    {
        return [
            'explore hidden' => [fn (User $girl) => $girl->forceFill(['explore_visible' => false])->save()],
            'unverified' => [fn (User $girl) => $girl->forceFill(['is_verified' => false])->save()],
            'paid host without a plan' => [fn (User $girl) => $girl->forceFill(['is_paid_host' => true, 'host_call_plan_id' => null])->save()],
            'host terms pending' => [fn (User $girl) => $girl->agreementAcceptances()->delete()],
            'age rule' => [fn (User $girl) => $girl->profile()->update(['date_of_birth' => now()->subYears(16)->toDateString()])],
            'no city' => [fn (User $girl) => $girl->profile()->update(['city' => ' '])],
            'inactive' => [fn (User $girl) => $girl->forceFill(['status' => 'suspended'])->save()],
        ];
    }

    #[DataProvider('unlistable')]
    public function test_an_unlistable_member_sends_no_members_payload(callable $hide): void
    {
        $girl = $this->member('girl');
        $this->member('boy');
        $hide($girl);
        $girl = User::query()->with('profile')->findOrFail($girl->id);
        Event::fake([MemberPresencePatched::class]);

        $this->assertSame([], PresencePayload::for($girl));
        PresencePayload::broadcast($girl);
        (new BroadcastMemberPresence($girl->id))->handle();

        Event::assertNotDispatched(MemberPresencePatched::class);
    }

    public function test_a_paid_host_with_a_plan_is_listable_and_an_online_boy_is_always_online(): void
    {
        $girl = $this->member('girl');
        $plan = HostCallPlan::query()->forceCreate(['name' => 'Friendly', 'slug' => 'friendly', 'chat_coins_per_package' => 10, 'audio_coins_per_minute' => 20, 'video_coins_per_minute' => 40, 'commission_percentage' => '30.00']);
        $girl->forceFill(['is_paid_host' => true, 'host_call_plan_id' => $plan->id, 'presence_status' => 'offline'])->save();
        $this->assertSame([['id' => $girl->id, 'online' => false]], PresencePayload::for(User::query()->findOrFail($girl->id)));

        $boy = $this->member('boy');
        $boy->forceFill(['presence_status' => 'offline'])->save();
        $this->assertSame([['id' => $boy->id, 'online' => true]], PresencePayload::for(User::query()->findOrFail($boy->id)));
    }

    public function test_an_admin_presence_change_patches_eligible_boys(): void
    {
        $girl = $this->member('girl');
        $boy = $this->member('boy');
        $blocker = $this->member('boy');
        $blockedByHer = $this->member('boy');
        UserInteraction::query()->create(['user_id' => $blocker->id, 'target_user_id' => $girl->id, 'type' => 'block']);
        UserInteraction::query()->create(['user_id' => $girl->id, 'target_user_id' => $blockedByHer->id, 'type' => 'block']);
        $admin = AdminUser::query()->create(['name' => 'Admin', 'email' => 'presence@admin.example.test', 'password' => 'x']);
        Event::fake([MemberPageUpdated::class, MemberPresencePatched::class]);

        app(UserPresenceService::class)->update(Request::create('/admin'), $admin, $girl, 'offline', 'Testing the presence patch.');

        $ids = Event::dispatched(MemberPresencePatched::class)->flatMap(fn (array $args): array => $args[0]->recipientIds)->all();
        $this->assertSame([$boy->id], $ids);
        $this->assertSame([['id' => $girl->id, 'online' => false]], Event::dispatched(MemberPresencePatched::class)->first()[0]->members);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->audienceRole === 'boy' && $event->resources === ['home', 'presence', 'profiles', 'profile', 'explore', 'favorites', 'likes', 'chat', 'calls', 'stories', 'spotlight']);
    }

    public function test_a_boys_presence_request_and_other_events_carry_no_members(): void
    {
        $boy = $this->member('boy');
        $this->member('girl');
        Event::fake([MemberPageUpdated::class, MemberPresencePatched::class]);

        $this->actingAs($boy)->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();

        Event::assertNotDispatched(MemberPresencePatched::class);
        $this->assertSame(['resources' => ['a']], (new MemberPageUpdated(0, ['a'], 'boy'))->broadcastWith());
    }

    public function test_saving_the_same_presence_again_dispatches_no_presence_job_but_keeps_the_hints(): void
    {
        $girl = $this->member('girl');
        $this->member('boy');
        $this->actingAs($girl);
        Queue::fake([BroadcastMemberPresence::class]);
        Event::fake([MemberPageUpdated::class]);

        $this->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();
        Queue::assertNothingPushed();
        Event::assertDispatchedTimes(MemberPageUpdated::class, 2);

        $this->patchJson('/api/v1/home/presence', ['online' => false])->assertOk();
        Queue::assertPushed(BroadcastMemberPresence::class, 1);
        Queue::assertPushed(BroadcastMemberPresence::class, fn (BroadcastMemberPresence $job): bool => $job->userId === $girl->id);
    }

    public function test_the_presence_endpoint_is_throttled_to_twenty_requests_a_minute(): void
    {
        $girl = $this->member('girl');
        $this->actingAs($girl);
        for ($i = 0; $i < 20; $i++) {
            $this->patchJson('/api/v1/home/presence', ['online' => $i % 2 === 0])->assertOk();
        }
        $this->patchJson('/api/v1/home/presence', ['online' => true])->assertStatus(429);
    }

    public function test_when_a_boy_changes_only_verified_girls_on_the_current_host_terms_are_recipients(): void
    {
        $boy = $this->member('boy');
        $ok = $this->member('girl');
        $unverified = $this->member('girl');
        $unverified->forceFill(['is_verified' => false])->save();
        $pending = $this->member('girl');
        $pending->agreementAcceptances()->delete();

        $ids = PresencePayload::recipients($boy)->pluck('users.id')->all();

        $this->assertSame([$ok->id], $ids);
    }

    public function test_a_girl_changing_reaches_boys_except_those_whose_verification_an_admin_removed(): void
    {
        $girl = $this->member('girl');
        $ok = $this->member('boy');
        $removed = $this->member('boy');
        $removed->forceFill(['is_verified' => false])->save();
        $this->auditVerificationRemoved($removed);
        $legacy = $this->member('boy');
        $legacy->forceFill(['is_verified' => false])->save();

        $ids = PresencePayload::recipients($girl)->pluck('users.id')->sort()->values()->all();

        $this->assertSame(collect([$ok->id, $legacy->id])->sort()->values()->all(), $ids);
    }

    private function auditVerificationRemoved(User $user): void
    {
        DB::table('admin_audit_logs')->insert([
            'action' => 'users.verification_changed', 'subject_type' => User::class, 'subject_id' => (string) $user->id, 'result' => 'succeeded',
            'before_values' => json_encode(['is_verified' => true]), 'after_values' => json_encode(['is_verified' => false]), 'created_at' => now(),
        ]);
    }

    public function test_the_job_reads_the_state_when_it_runs(): void
    {
        $girl = $this->member('girl');
        $this->member('boy');
        $job = new BroadcastMemberPresence($girl->id);
        $girl->forceFill(['presence_status' => 'offline'])->save();
        Event::fake([MemberPresencePatched::class]);

        $job->handle();

        $this->assertSame([['id' => $girl->id, 'online' => false]], Event::dispatched(MemberPresencePatched::class)->first()[0]->members);
        $this->assertInstanceOf(WithoutOverlapping::class, $job->middleware()[0]);
    }

    public function test_a_unicode_space_city_is_not_usable(): void
    {
        $this->assertFalse(PresencePayload::hasUsableCity("\u{00A0}\u{2003} "));
        $this->assertTrue(PresencePayload::hasUsableCity('Pune'));
    }

    private function member(string $type): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create();
        $user->forceFill(['status' => 'active', 'is_verified' => true, 'presence_status' => 'online', 'last_seen_at' => now()])->save();
        $user->profile()->create([
            'account_type' => $type,
            'date_of_birth' => now()->subYears(25)->toDateString(),
            'city' => 'Test City',
        ]);

        // As loaded from the database (column defaults such as explore_visible are not on the created model).
        return $user->fresh(['profile']);
    }
}
