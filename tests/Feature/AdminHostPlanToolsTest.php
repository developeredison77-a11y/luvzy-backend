<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\MemberPageUpdated;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\HostCallPlan;
use App\Models\User;
use App\Services\HostCallPlanSelectionService;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\HostCallPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CompletesWithdrawals;
use Tests\TestCase;

/** Admin tools on a host's plan (from a contact request): move her to another plan, or lift her plan-change wait. */
final class AdminHostPlanToolsTest extends TestCase
{
    use CompletesWithdrawals;
    use RefreshDatabase;

    private const PASSWORD = 'correct-horse-battery-staple';

    private const REASON = 'Requested through Contact us';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        $this->seed(HostCallPlanSeeder::class);
    }

    // ---------------------------------------------------------------- permission

    public function test_users_update_is_required_for_both_tools(): void
    {
        $girl = $this->girl(waiting: true);
        $premium = $this->plan('premium');
        $this->login('customer-support'); // has support.manage but not users.update

        $this->patch("/admin/users/{$girl->id}/host-plan", ['plan_id' => $premium->id, 'reason' => self::REASON])->assertForbidden();
        $this->patch("/admin/users/{$girl->id}/host-plan-wait", ['reason' => self::REASON])->assertForbidden();

        $fresh = $girl->fresh();
        $this->assertSame($this->plan('friendly')->id, $fresh->host_call_plan_id);
        $this->assertNull($fresh->host_plan_wait_reset_at);
        $this->assertSame(0, DB::table('host_call_plan_selections')->count());
        $this->assertSame(0, DB::table('admin_audit_logs')->whereIn('action', ['users.host_plan_changed', 'users.host_plan_wait_reset'])->count());
    }

    public function test_a_super_admin_can_use_both_tools(): void
    {
        $girl = $this->girl(waiting: true);
        $this->login('super-admin');

        $this->patch("/admin/users/{$girl->id}/host-plan-wait", ['reason' => self::REASON])->assertRedirect()->assertSessionHasNoErrors();
        $this->patch("/admin/users/{$girl->id}/host-plan", ['plan_id' => $this->plan('premium')->id, 'reason' => self::REASON])->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_guests_are_sent_to_the_admin_login(): void
    {
        $girl = $this->girl();

        $this->patch("/admin/users/{$girl->id}/host-plan", ['plan_id' => $this->plan('premium')->id, 'reason' => self::REASON])->assertRedirect('/admin/login');
        $this->patch("/admin/users/{$girl->id}/host-plan-wait", ['reason' => self::REASON])->assertRedirect('/admin/login');
    }

    // ---------------------------------------------------------------- change plan

    public function test_changing_a_plan_snapshots_it_starts_a_new_wait_audits_notifies_and_announces(): void
    {
        $girl = $this->girl(); // no wait running
        $friendly = $this->plan('friendly');
        $premium = $this->plan('premium');
        $admin = $this->login('super-admin');
        Event::fake([MemberPageUpdated::class]);

        $this->patch("/admin/users/{$girl->id}/host-plan", ['plan_id' => $premium->id, 'reason' => self::REASON])
            ->assertRedirect()->assertSessionHas('success', 'Her plan is now '.$premium->name.'.');

        $fresh = $girl->fresh();
        $this->assertSame($premium->id, $fresh->host_call_plan_id);
        $this->assertTrue($fresh->host_plan_selected_at->greaterThan(now()->subMinute()));

        $snapshot = DB::table('host_call_plan_selections')->where('host_user_id', $girl->id)->first();
        $this->assertNotNull($snapshot);
        $this->assertSame($premium->id, (int) $snapshot->host_call_plan_id);
        $this->assertSame($premium->name, $snapshot->plan_name);
        $this->assertSame($premium->slug, $snapshot->plan_slug);
        $this->assertSame($premium->audio_coins_per_minute, (int) $snapshot->audio_coins_per_minute);
        $this->assertSame($premium->video_coins_per_minute, (int) $snapshot->video_coins_per_minute);
        $this->assertSame($premium->chat_coins_per_package, (int) $snapshot->chat_coins_per_package);

        $audit = DB::table('admin_audit_logs')->where('action', 'users.host_plan_changed')->first();
        $this->assertNotNull($audit);
        $this->assertSame($admin->id, (int) $audit->admin_user_id);
        $this->assertSame((string) $girl->id, $audit->subject_id);
        $this->assertSame(self::REASON, $audit->reason);
        $this->assertSame(['host_call_plan_id' => $friendly->id], json_decode((string) $audit->before_values, true));
        $this->assertSame(['host_call_plan_id' => $premium->id], json_decode((string) $audit->after_values, true));

        $notification = DB::table('user_notifications')->where('user_id', $girl->id)->where('type', 'host_plan.changed')->first();
        $this->assertNotNull($notification);
        $this->assertStringContainsString($premium->name, $notification->message);
        $this->assertSame('Your host plan was changed', $notification->title);
        $this->assertSame(['path' => '/host-plans'], json_decode($notification->data, true));

        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === $girl->id && in_array('earnings', $e->resources, true) && in_array('profile', $e->resources, true));

        // A new wait started: she sees it and cannot switch herself.
        Sanctum::actingAs($fresh);
        $this->getJson('/api/v1/host/plans/current')->assertOk()->assertJsonPath('data.plan.slug', 'premium')
            ->assertJsonPath('data.next_change_at', fn ($value): bool => is_string($value));
        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => $this->plan('standard')->id])->assertUnprocessable()->assertJsonValidationErrors('plan_id');
    }

    public function test_the_admin_change_works_while_her_own_wait_is_running(): void
    {
        $girl = $this->girl(waiting: true);
        $this->login('super-admin');

        $this->patch("/admin/users/{$girl->id}/host-plan", ['plan_id' => $this->plan('standard')->id, 'reason' => self::REASON])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($this->plan('standard')->id, $girl->fresh()->host_call_plan_id);
    }

    public function test_the_plan_change_is_refused_for_an_inactive_plan(): void
    {
        $girl = $this->girl();
        $premium = $this->plan('premium');
        $premium->update(['is_active' => false]);
        $this->login('super-admin');

        $this->patchJson("/admin/users/{$girl->id}/host-plan", ['plan_id' => $premium->id, 'reason' => self::REASON])->assertUnprocessable()->assertJsonValidationErrors('plan_id');
        $this->patchJson("/admin/users/{$girl->id}/host-plan", ['plan_id' => 999999, 'reason' => self::REASON])->assertUnprocessable()->assertJsonValidationErrors('plan_id');
        $this->assertNothingChanged($girl);
    }

    public function test_the_plan_change_is_refused_for_the_plan_she_already_has(): void
    {
        $girl = $this->girl();
        $this->login('super-admin');

        $this->patchJson("/admin/users/{$girl->id}/host-plan", ['plan_id' => $this->plan('friendly')->id, 'reason' => self::REASON])->assertUnprocessable()->assertJsonValidationErrors('plan_id');
        $this->assertNothingChanged($girl);
    }

    public function test_the_plan_change_is_refused_for_boys_and_for_girls_who_are_not_paid_hosts(): void
    {
        $boy = $this->member('boy');
        $unpaid = $this->girl();
        $unpaid->forceFill(['is_paid_host' => false])->save();
        $this->login('super-admin');

        $this->patchJson("/admin/users/{$boy->id}/host-plan", ['plan_id' => $this->plan('premium')->id, 'reason' => self::REASON])->assertUnprocessable()->assertJsonValidationErrors('plan_id');
        $this->patchJson("/admin/users/{$unpaid->id}/host-plan", ['plan_id' => $this->plan('premium')->id, 'reason' => self::REASON])->assertUnprocessable()->assertJsonValidationErrors('plan_id');

        $this->assertNull($boy->fresh()->host_call_plan_id);
        $this->assertSame($this->plan('friendly')->id, $unpaid->fresh()->host_call_plan_id);
        $this->assertSame(0, DB::table('host_call_plan_selections')->count());
        $this->assertSame(0, DB::table('admin_audit_logs')->where('action', 'users.host_plan_changed')->count());
    }

    public function test_the_plan_change_needs_a_plan_and_a_reason(): void
    {
        $girl = $this->girl();
        $premium = $this->plan('premium');
        $this->login('super-admin');

        $this->patchJson("/admin/users/{$girl->id}/host-plan", ['reason' => self::REASON])->assertUnprocessable()->assertJsonValidationErrors('plan_id');
        $this->patchJson("/admin/users/{$girl->id}/host-plan", ['plan_id' => $premium->id])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->patchJson("/admin/users/{$girl->id}/host-plan", ['plan_id' => $premium->id, 'reason' => ''])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->patchJson("/admin/users/{$girl->id}/host-plan", ['plan_id' => $premium->id, 'reason' => str_repeat('r', 501)])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->patchJson("/admin/users/{$girl->id}/host-plan", ['plan_id' => 'abc', 'reason' => self::REASON])->assertUnprocessable()->assertJsonValidationErrors('plan_id');
        $this->assertNothingChanged($girl);
    }

    public function test_an_unknown_or_non_numeric_user_is_404(): void
    {
        $this->login('super-admin');

        $this->patch('/admin/users/999999/host-plan', ['plan_id' => $this->plan('premium')->id, 'reason' => self::REASON])->assertNotFound();
        $this->patch('/admin/users/abc/host-plan-wait', ['reason' => self::REASON])->assertNotFound();
    }

    // ---------------------------------------------------------------- reset wait

    public function test_resetting_the_wait_lets_her_change_at_once_and_her_own_change_starts_a_new_wait(): void
    {
        $girl = $this->girl(waiting: true);
        $admin = $this->login('super-admin');
        Event::fake([MemberPageUpdated::class]);

        Sanctum::actingAs($girl);
        $this->getJson('/api/v1/host/plans/current')->assertOk()->assertJsonPath('data.next_change_at', fn ($value): bool => is_string($value));
        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => $this->plan('premium')->id])->assertUnprocessable();

        $this->patch("/admin/users/{$girl->id}/host-plan-wait", ['reason' => self::REASON])
            ->assertRedirect()->assertSessionHas('success', 'Plan-change wait reset. She can switch plans now.');

        $this->assertNotNull($girl->fresh()->host_plan_wait_reset_at);
        $audit = DB::table('admin_audit_logs')->where('action', 'users.host_plan_wait_reset')->first();
        $this->assertNotNull($audit);
        $this->assertSame($admin->id, (int) $audit->admin_user_id);
        $this->assertSame(self::REASON, $audit->reason);
        $this->assertSame((string) $girl->id, $audit->subject_id);
        $notification = DB::table('user_notifications')->where('user_id', $girl->id)->where('type', 'host_plan.wait_reset')->first();
        $this->assertNotNull($notification);
        $this->assertSame('The LUVZY team lifted your plan-change wait. Choose a new plan any time.', $notification->message);
        $this->assertSame(['path' => '/host-plans'], json_decode($notification->data, true));
        Event::assertDispatched(MemberPageUpdated::class, fn (MemberPageUpdated $e): bool => $e->userId === $girl->id);

        // Time moves on before she acts (timestamps have one-second resolution, and a reset at the same second as her
        // own change counts as "not after" it).
        $this->travel(5)->seconds();
        Sanctum::actingAs($girl->fresh());
        $this->getJson('/api/v1/host/plans/current')->assertOk()->assertJsonPath('data.next_change_at', null);
        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => $this->plan('premium')->id])->assertOk()->assertJsonPath('data.plan.slug', 'premium')
            ->assertJsonPath('data.next_change_at', fn ($value): bool => is_string($value));

        // The reset was used up by her own change: the wait is back.
        $this->getJson('/api/v1/host/plans/current')->assertOk()->assertJsonPath('data.next_change_at', fn ($value): bool => is_string($value));
        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => $this->plan('standard')->id])->assertUnprocessable()->assertJsonValidationErrors('plan_id');
    }

    public function test_her_own_change_in_the_same_second_as_a_reset_still_starts_a_new_wait(): void
    {
        $girl = $this->girl(waiting: true);
        $this->freezeSecond();
        app(HostCallPlanSelectionService::class)->resetWait($girl);
        Sanctum::actingAs($girl->fresh());

        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => $this->plan('premium')->id])->assertOk()
            ->assertJsonPath('data.next_change_at', fn ($value): bool => is_string($value));
        $this->assertNull($girl->fresh()->host_plan_wait_reset_at);
    }

    public function test_a_new_wait_after_a_reset_also_follows_an_admin_plan_change(): void
    {
        $girl = $this->girl(waiting: true);
        $this->login('super-admin');

        $this->patch("/admin/users/{$girl->id}/host-plan-wait", ['reason' => self::REASON])->assertRedirect()->assertSessionHasNoErrors();
        $this->travel(5)->seconds();
        $this->patch("/admin/users/{$girl->id}/host-plan", ['plan_id' => $this->plan('premium')->id, 'reason' => self::REASON])->assertRedirect()->assertSessionHasNoErrors();

        Sanctum::actingAs($girl->fresh());
        $this->getJson('/api/v1/host/plans/current')->assertOk()->assertJsonPath('data.next_change_at', fn ($value): bool => is_string($value));
    }

    public function test_the_wait_resets_to_null_after_the_interval_passes_anyway(): void
    {
        $girl = $this->girl(waiting: true);
        $this->travel(8)->days();

        Sanctum::actingAs($girl->fresh());
        $this->getJson('/api/v1/host/plans/current')->assertOk()->assertJsonPath('data.next_change_at', null);
    }

    public function test_resetting_when_no_wait_is_running_is_422_on_reason(): void
    {
        $girl = $this->girl(); // selected 30 days ago
        $noSelection = $this->girl(waiting: false, selectedAt: null);
        $this->login('super-admin');

        $this->patchJson("/admin/users/{$girl->id}/host-plan-wait", ['reason' => self::REASON])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->patchJson("/admin/users/{$noSelection->id}/host-plan-wait", ['reason' => self::REASON])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assertNull($girl->fresh()->host_plan_wait_reset_at);
        $this->assertSame(0, DB::table('admin_audit_logs')->where('action', 'users.host_plan_wait_reset')->count());
        $this->assertSame(0, DB::table('user_notifications')->where('type', 'host_plan.wait_reset')->count());
    }

    public function test_resetting_twice_is_refused_the_second_time(): void
    {
        $girl = $this->girl(waiting: true);
        $this->login('super-admin');

        $this->patchJson("/admin/users/{$girl->id}/host-plan-wait", ['reason' => self::REASON])->assertRedirect();
        $this->patchJson("/admin/users/{$girl->id}/host-plan-wait", ['reason' => self::REASON])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assertSame(1, DB::table('admin_audit_logs')->where('action', 'users.host_plan_wait_reset')->count());
    }

    public function test_the_wait_reset_needs_a_reason(): void
    {
        $girl = $this->girl(waiting: true);
        $this->login('super-admin');

        $this->patchJson("/admin/users/{$girl->id}/host-plan-wait", [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->patchJson("/admin/users/{$girl->id}/host-plan-wait", ['reason' => ''])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->patchJson("/admin/users/{$girl->id}/host-plan-wait", ['reason' => str_repeat('r', 501)])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assertNull($girl->fresh()->host_plan_wait_reset_at);
    }

    public function test_the_early_change_error_points_to_contact_us(): void
    {
        $girl = $this->girl(waiting: true);

        Sanctum::actingAs($girl);
        $this->putJson('/api/v1/host/plans/selection', ['plan_id' => $this->plan('premium')->id])->assertUnprocessable()
            ->assertJsonPath('errors.plan_id.0', fn (string $message): bool => str_contains($message, 'To change it sooner, send us a request from Contact us.'));
    }

    // ---------------------------------------------------------------- helpers

    private function assertNothingChanged(User $girl): void
    {
        $fresh = $girl->fresh();
        $this->assertSame($this->plan('friendly')->id, $fresh->host_call_plan_id);
        $this->assertSame(0, DB::table('host_call_plan_selections')->count());
        $this->assertSame(0, DB::table('admin_audit_logs')->where('action', 'users.host_plan_changed')->count());
        $this->assertSame(0, DB::table('user_notifications')->where('type', 'host_plan.changed')->count());
    }

    private function plan(string $slug): HostCallPlan
    {
        return HostCallPlan::query()->where('slug', $slug)->firstOrFail();
    }

    /** A paid host on the Friendly plan. `waiting` = she chose it a moment ago, so her plan-change wait is running. */
    private function girl(bool $waiting = false, ?\DateTimeInterface $selectedAt = null): User
    {
        $selected = func_num_args() >= 2 ? $selectedAt : ($waiting ? now()->subHour() : now()->subDays(30));
        $girl = $this->member('girl', [
            'is_paid_host' => true,
            'host_call_plan_id' => $this->plan('friendly')->id,
            'host_plan_selected_at' => $selected,
        ]);

        // Enough withdrawn to unlock every plan: these tests are about changes, not eligibility.
        $this->withdrawal($girl, 5_000_000);

        return $girl->refresh();
    }

    /** @param array<string, mixed> $extra */
    private function member(string $type, array $extra = []): User
    {
        $user = User::factory()->acceptedHostTermsIf($type === 'girl')->create();
        $user->forceFill(['status' => 'active', 'is_verified' => true, ...$extra])->save();
        $user->profile()->create(['account_type' => $type, 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Kochi']);

        return $user->refresh();
    }

    private function login(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Plan Admin',
            'email' => $roleSlug.'@host-plan-tools.example.test',
            'password' => Hash::make(self::PASSWORD),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD])->assertRedirect();

        return $admin;
    }
}
