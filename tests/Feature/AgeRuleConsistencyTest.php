<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Notifications\GirlOnlineAlerts;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Sign-up's 18+ confirmation is enough: a member without a saved birth date is treated the same on every path. */
final class AgeRuleConsistencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HostCallPlanSeeder::class);
    }

    public function test_a_verified_girl_without_a_birth_date_opens_takes_likes_and_sends_online_alerts(): void
    {
        $boy = $this->member('boy', 'Arjun');
        $girl = $this->member('girl', 'Meera Nair', presence: 'offline');
        Sanctum::actingAs($boy);

        $this->getJson('/api/v1/home/profiles/'.$girl->handle())->assertOk()->assertJsonPath('data.id', $girl->id);
        $this->putJson("/api/v1/home/interactions/{$girl->id}", ['type' => 'like', 'active' => true])->assertOk();

        Sanctum::actingAs($girl);
        $this->patchJson('/api/v1/home/presence', ['online' => true])->assertOk();
        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $boy->id)->where('type', GirlOnlineAlerts::TYPE)->count());
        // The notification card about her opens her profile.
        Sanctum::actingAs($boy);
        $this->getJson('/api/v1/notifications?category=matches')->assertOk()->assertJsonPath('data.0.person.id', $girl->id);
    }

    public function test_home_lists_only_reviewed_girls_and_a_saved_birth_date_under_18_is_still_refused(): void
    {
        $boy = $this->member('boy', 'Arjun');
        $this->member('girl', 'Reviewed Girl');
        $this->member('girl', 'New Signup', verified: false);
        $minor = $this->member('girl', 'Minor Girl', birthDate: now()->subYears(17)->toDateString());
        Sanctum::actingAs($boy);

        $names = collect($this->getJson('/api/v1/home')->assertOk()->json('people'))->pluck('name')->all();
        $this->assertSame(['Reviewed Girl'], $names);
        $this->getJson('/api/v1/home/profiles/'.$minor->id)->assertNotFound();
        $this->putJson("/api/v1/home/interactions/{$minor->id}", ['type' => 'like', 'active' => true])->assertNotFound();
    }

    public function test_admin_notifications_switch_works_for_a_member_without_a_profile_row(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $member = User::factory()->create(['name' => 'No Profile']);
        $admin = AdminUser::query()->create(['name' => 'Ops', 'email' => 'ops@age-rule.example.test', 'password' => Hash::make('correct-horse-battery-staple')]);
        $admin->roles()->attach(AdminRole::query()->where('slug', 'operations-admin')->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        $this->patch('/admin/users/'.$member->id.'/notifications', ['notifications_enabled' => false, 'reason' => 'Member asked support to mute alerts.'])->assertRedirect();
        $this->assertFalse((bool) $member->profile()->value('notifications_enabled'));
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'users.notifications_changed', 'subject_id' => (string) $member->id]);
    }

    public function test_boys_age_is_never_sent_to_other_members_while_girls_age_is(): void
    {
        $boy = $this->member('boy', 'Arjun', now()->subYears(26)->toDateString());
        $girl = $this->member('girl', 'Meera Nair', now()->subYears(24)->toDateString());

        Sanctum::actingAs($girl);
        $this->getJson('/api/v1/home/explore')->assertOk()->assertJsonPath('data.0.name', 'Arjun')->assertJsonPath('data.0.age', null);
        $this->getJson('/api/v1/home/profiles/'.$boy->handle())->assertOk()->assertJsonPath('data.age', null);
        $this->getJson('/api/v1/home/active-profiles')->assertOk()->assertJsonPath('data.0.age', null);
        $this->postJson('/api/v1/chat/conversations', ['participant' => $boy->handle()])->assertOk()->assertJsonPath('data.participant.age', null);

        Sanctum::actingAs($boy);
        $this->getJson('/api/v1/home/explore')->assertOk()->assertJsonPath('data.0.age', 24);
        $this->getJson('/api/v1/home/profiles/'.$girl->handle())->assertOk()->assertJsonPath('data.age', 24);
        // His own Home profile card does not carry his age either.
        $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('profile.age', null);
    }

    public function test_the_default_sign_up_birth_date_is_1_january_18_years_back_and_always_adult(): void
    {
        foreach (['2026-11-21' => '2008-01-01', '2026-01-01' => '2008-01-01', '2026-12-31' => '2008-01-01', '2028-02-29' => '2010-01-01'] as $signedUp => $expected) {
            $birthDate = UserProfile::defaultSignupBirthDate(Carbon::parse($signedUp));
            $this->assertSame($expected, $birthDate, 'sign-up on '.$signedUp);
            $this->assertGreaterThanOrEqual(18, Carbon::parse($birthDate)->diffInYears(Carbon::parse($signedUp)));
        }
    }

    private function member(string $type, string $name, ?string $birthDate = null, bool $verified = true, string $presence = 'online'): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create(['name' => $name]);
        $plan = $type === 'girl' ? ['host_call_plan_id' => HostCallPlan::query()->where('slug', 'friendly')->value('id')] : [];
        $user->forceFill(['status' => 'active', 'is_verified' => $verified, 'presence_status' => $presence, 'chat_enabled' => true, 'profile_image_path' => 'users/'.$name.'.webp', ...$plan])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => $birthDate, 'city' => 'Kochi']);

        return $user->refresh();
    }
}
