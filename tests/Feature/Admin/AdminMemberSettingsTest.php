<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Events\MemberPageUpdated;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\User;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class AdminMemberSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
    }

    public function test_an_admin_turns_a_members_in_app_notifications_off_and_on_and_it_is_recorded_and_pushed(): void
    {
        $this->loginAs('operations-admin');
        $boy = $this->member('boy', 'Arjun');
        Event::fake([MemberPageUpdated::class]);

        $this->get('/admin/users/'.$boy->id)->assertOk()->assertInertia(fn ($page) => $page
            ->where('details.account.notificationsEnabled', true)
            ->where('can.manageNotifications', true));

        $this->from('/admin/users/'.$boy->id)
            ->patch('/admin/users/'.$boy->id.'/notifications', ['notifications_enabled' => false, 'reason' => 'Member asked support to mute alerts.'])
            ->assertRedirect('/admin/users/'.$boy->id);

        $this->assertFalse((bool) $boy->profile()->value('notifications_enabled'));
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'users.notifications_changed', 'subject_id' => (string) $boy->id, 'reason' => 'Member asked support to mute alerts.']);
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $boy->id && in_array('account', $event->resources, true));
        $this->get('/admin/users/'.$boy->id)->assertInertia(fn ($page) => $page->where('details.account.notificationsEnabled', false));

        // The member's own account now says notifications are off.
        Sanctum::actingAs($boy);
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.notifications_enabled', false);

        $this->patch('/admin/users/'.$boy->id.'/notifications', ['notifications_enabled' => true, 'reason' => 'Member asked to get alerts again.'])->assertRedirect();
        $this->assertTrue((bool) $boy->profile()->value('notifications_enabled'));
    }

    public function test_hiding_a_member_removes_them_from_explore_and_the_active_list_and_stops_online_alerts(): void
    {
        $this->loginAs('operations-admin');
        $girl = $this->member('girl', 'Meera', 'offline');
        $viewer = $this->member('boy', 'Arjun');
        Event::fake([MemberPageUpdated::class]);

        $this->patch('/admin/users/'.$girl->id.'/explore-visibility', ['explore_visible' => false, 'reason' => 'Profile under review by support.'])->assertRedirect();

        $girl->refresh();
        $this->assertFalse((bool) $girl->explore_visible);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'users.explore_visibility_changed', 'subject_id' => (string) $girl->id]);
        // Boys' open Explore / Home lists refresh, and the girl's own Settings page too.
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->audienceRole === 'boy' && in_array('profiles', $event->resources, true));
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $event): bool => $event->userId === $girl->id && in_array('account', $event->resources, true));

        $girl->forceFill(['presence_status' => 'online'])->save();
        Sanctum::actingAs($viewer);
        $this->getJson('/api/v1/home/explore')->assertOk()->assertJsonPath('meta.total', 0);
        $this->assertSame([], $this->getJson('/api/v1/home/active-profiles')->assertOk()->json('data'));
        Sanctum::actingAs($girl);
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.explore_visible', false);

        // A hidden girl coming online sends no alerts.
        $girl->forceFill(['presence_status' => 'offline'])->save();
        Sanctum::actingAs($girl);
        $this->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();
        $this->assertSame(0, DB::table('user_notifications')->where('user_id', $viewer->id)->count());

        // Shown again: back in Explore.
        $this->loginAs('super-admin');
        $this->patch('/admin/users/'.$girl->id.'/explore-visibility', ['explore_visible' => true, 'reason' => 'Review finished, profile is fine.'])->assertRedirect();
        Sanctum::actingAs($viewer);
        $this->getJson('/api/v1/home/explore')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $girl->id);
    }

    public function test_a_reason_and_the_users_update_permission_are_required(): void
    {
        $girl = $this->member('girl', 'Meera');

        $this->loginAs('operations-admin');
        $this->patch('/admin/users/'.$girl->id.'/explore-visibility', ['explore_visible' => false, 'reason' => 'short'])->assertSessionHasErrors('reason');
        $this->patch('/admin/users/'.$girl->id.'/notifications', ['notifications_enabled' => false])->assertSessionHasErrors('reason');

        $this->loginAs('content-moderator');
        $this->get('/admin/users/'.$girl->id)->assertOk()->assertInertia(fn ($page) => $page
            ->where('can.manageNotifications', false)
            ->where('can.manageExploreVisibility', false));
        $this->patch('/admin/users/'.$girl->id.'/explore-visibility', ['explore_visible' => false, 'reason' => 'Not allowed for this role.'])->assertForbidden();
        $this->patch('/admin/users/'.$girl->id.'/notifications', ['notifications_enabled' => false, 'reason' => 'Not allowed for this role.'])->assertForbidden();
        $this->assertTrue((bool) $girl->fresh()->explore_visible);
    }

    private function member(string $type, string $name, string $presence = 'online'): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['name' => $name]);
        $user->forceFill(['status' => 'active', 'is_verified' => true, 'presence_status' => $presence])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);

        return $user->refresh();
    }

    private function loginAs(string $roleSlug): AdminUser
    {
        $this->post('/admin/logout');
        $admin = AdminUser::query()->create([
            'name' => 'Settings Admin '.$roleSlug,
            'email' => $roleSlug.'@member-settings.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
