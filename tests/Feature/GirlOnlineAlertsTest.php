<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\User;
use App\Services\Notifications\GirlOnlineAlerts;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class GirlOnlineAlertsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_girl_coming_online_notifies_every_eligible_boy_at_once_and_nobody_else(): void
    {
        $girl = $this->member('girl', 'Meera Shah', 'offline');
        $boys = [$this->member('boy', 'Arjun'), $this->member('boy', 'Rahul'), $this->member('boy', 'Kiran')];
        $otherGirl = $this->member('girl', 'Tara');
        $suspendedBoy = $this->member('boy', 'Suspended Boy', status: 'suspended');
        $minorBoy = $this->member('boy', 'Too Young', birthDate: now()->subYears(16)->toDateString());
        $blockedBySheBoy = $this->member('boy', 'Blocked By Her');
        $blockerBoy = $this->member('boy', 'Blocked Her');
        DB::table('user_interactions')->insert([
            ['user_id' => $girl->id, 'target_user_id' => $blockedBySheBoy->id, 'type' => 'block', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $blockerBoy->id, 'target_user_id' => $girl->id, 'type' => 'block', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $broadcaster = \Mockery::mock(Broadcaster::class);
        $broadcaster->shouldReceive('broadcast')->once()->withArgs(fn (array $channels, string $event, array $payload): bool => count($channels) === 1
            && $channels[0]->name === 'private-App.Members.boy'
            && $event === 'member.page.updated'
            && $payload === ['resources' => ['notifications']]);
        Broadcast::shouldReceive('connection')->andReturn($broadcaster);

        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();

        $notified = DB::table('user_notifications')->where('type', GirlOnlineAlerts::TYPE)->orderBy('user_id')->get();
        $this->assertSame(array_map(fn (User $boy): int => $boy->id, $boys), $notified->pluck('user_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame('Meera Shah is online now', $notified->first()->title);
        $this->assertSame(['member_id' => $girl->id], json_decode($notified->first()->data, true));
        foreach ([$otherGirl, $suspendedBoy, $minorBoy, $blockedBySheBoy, $blockerBoy, $girl] as $skipped) {
            $this->assertSame(0, DB::table('user_notifications')->where('user_id', $skipped->id)->count(), $skipped->name.' should not be notified');
        }
        // The mock above checks that one realtime hint went to the boys' channel only.
    }

    public function test_every_boy_is_notified_when_there_are_more_than_one_batch(): void
    {
        $girl = $this->member('girl', 'Meera Shah', 'offline');
        $now = now();
        $boyIds = [];
        foreach (array_chunk(range(1, 1203), 400) as $batch) {
            foreach ($batch as $number) {
                $boyIds[] = DB::table('users')->insertGetId(['name' => 'Boy '.$number, 'password' => 'x', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        DB::table('user_profiles')->insert(array_map(fn (int $id): array => ['user_id' => $id, 'account_type' => 'boy', 'date_of_birth' => '1995-01-01', 'date_of_birth_confirmed_at' => $now, 'created_at' => $now, 'updated_at' => $now], $boyIds));

        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();

        $this->assertSame(1203, DB::table('user_notifications')->where('type', GirlOnlineAlerts::TYPE)->distinct()->count('user_id'));
    }

    public function test_boys_whose_verification_an_admin_removed_are_not_notified(): void
    {
        $girl = $this->member('girl', 'Meera Shah', 'offline');
        $ok = $this->member('boy', 'Arjun');
        $removed = $this->member('boy', 'Removed', verified: false);
        DB::table('admin_audit_logs')->insert([
            'action' => 'users.verification_changed', 'subject_type' => User::class, 'subject_id' => (string) $removed->id, 'result' => 'succeeded',
            'before_values' => json_encode(['is_verified' => true]), 'after_values' => json_encode(['is_verified' => false]), 'created_at' => now(),
        ]);
        // Never verified and never touched by an admin: still a recipient.
        $legacy = $this->member('boy', 'Legacy', verified: false);

        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();

        $notified = DB::table('user_notifications')->where('type', GirlOnlineAlerts::TYPE)->pluck('user_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $this->assertSame(collect([$ok->id, $legacy->id])->sort()->values()->all(), $notified);
    }

    public function test_boys_who_switched_notifications_off_are_skipped(): void
    {
        $girl = $this->member('girl', 'Meera Shah', 'offline');
        $listening = $this->member('boy', 'Arjun');
        $muted = $this->member('boy', 'Rahul');
        $muted->profile->forceFill(['notifications_enabled' => false])->save();

        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();

        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $listening->id)->count());
        $this->assertSame(0, DB::table('user_notifications')->where('user_id', $muted->id)->count());
    }

    public function test_going_offline_or_a_boy_coming_online_sends_nothing(): void
    {
        $girl = $this->member('girl', 'Meera Shah', 'online');
        $this->member('boy', 'Arjun');
        $boy = $this->member('boy', 'Rahul', 'offline');

        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => false])->assertOk();
        $this->actingAs($boy)->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();

        $this->assertSame(0, DB::table('user_notifications')->count());
    }

    public function test_each_time_she_comes_online_every_boy_gets_a_new_notification_and_staying_online_sends_nothing(): void
    {
        $girl = $this->member('girl', 'Meera Shah', 'offline');
        $boy = $this->member('boy', 'Arjun');

        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();
        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $boy->id)->count());

        // Saving "online" again while already online is not a new arrival.
        $this->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();
        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $boy->id)->count());

        // Off and on again, straight away and with the first one still unread: a new notification each time.
        $this->patchJson('/api/v1/home/presence', ['online' => false])->assertOk();
        $this->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();
        $this->patchJson('/api/v1/home/presence', ['online' => false])->assertOk();
        $this->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();
        $this->assertSame(3, DB::table('user_notifications')->where('user_id', $boy->id)->whereNull('read_at')->count());

        // His unread count in the inbox API goes up with each one.
        $this->actingAs($boy)->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('meta.unread_count', 3);
    }

    public function test_an_unlisted_girl_coming_online_sends_nothing(): void
    {
        $girl = $this->member('girl', 'Unverified Girl', 'offline', verified: false);
        $this->member('boy', 'Arjun');

        // She is waiting for verification, so the member app (presence included) is closed to her.
        $this->actingAs($girl)->patchJson('/api/v1/home/presence', ['online' => true])
            ->assertForbidden()->assertJsonPath('code', 'verification_pending');

        $this->assertSame(0, DB::table('user_notifications')->count());
    }

    public function test_an_admin_setting_a_girl_online_notifies_boys(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $girl = $this->member('girl', 'Meera Shah', 'offline');
        $boy = $this->member('boy', 'Arjun');
        $admin = AdminUser::query()->create(['name' => 'Ops', 'email' => 'ops@alerts.example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'operations-admin')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        $this->patch('/admin/users/'.$girl->id.'/presence', ['presence' => 'online', 'reason' => 'She asked to be shown online.'])->assertRedirect();
        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $boy->id)->where('type', GirlOnlineAlerts::TYPE)->count());

        $this->patch('/admin/users/'.$girl->id.'/presence', ['presence' => 'offline', 'reason' => 'She asked to be hidden now.'])->assertRedirect();
        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $boy->id)->count());
    }

    private function member(string $type, string $name, string $presence = 'online', string $status = 'active', bool $verified = true, ?string $birthDate = null): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['name' => $name]);
        $user->forceFill(['status' => $status, 'is_verified' => $verified, 'presence_status' => $presence])->save();
        $user->profile()->create([
            'account_type' => $type,
            'date_of_birth' => $birthDate ?? now()->subYears(25)->toDateString(),
            'city' => 'Test City',
        ]);

        return $user->refresh();
    }
}
